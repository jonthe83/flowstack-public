<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/MailDomainPlan.php';
require_once __DIR__ . '/MailDomainRepository.php';
require_once __DIR__ . '/SesIdentityClient.php';
require_once __DIR__ . '/LoopiaDnsClient.php';

/**
 * Rutinen per avsändardomän. ensure() köar (ingen nätverkstrafik). step() gör nästa steg: SES-identitet och MAIL FROM, DNS i Loopia,
 * kontroll av status och DMARC quarantine först när DKIM och MAIL FROM är SUCCESS. Saknas åtkomst blir status needs_access.
 * Skickar aldrig mejl, raderar aldrig DNS, rör inte send_guard. Status och fel (korta, utan hemligheter) sparas i SQL.
 */
final class FlowMailDomainProvisioner
{
    public const SHARED_DOMAIN = 'app.example.com';

    public function __construct(
        private FlowMailDomainRepository $repo,
        private FlowSesIdentityClient $ses,
        private FlowLoopiaDnsClient $dns,
    ) {
    }

    public static function forStore(): self
    {
        $repo = new FlowMailDomainRepository(flow_store()->pdo());
        $repo->ensure();

        return new self($repo, FlowSesIdentityClient::fromSecrets(), FlowLoopiaDnsClient::fromSecrets());
    }

    public function repo(): FlowMailDomainRepository
    {
        return $this->repo;
    }

    public static function rua(): string
    {
        $r = trim((string) flow_mail_domain_cfg('mail_domain', 'dmarc_rua', ''));

        return $r !== '' ? $r : 'dmarc@example.com'; // åsidosätts med mail_domain.dmarc_rua
    }

    /** Köar domänen. Idempotent. Inget nät. */
    public function ensure(int $tenant, string $domain): bool
    {
        $d = strtolower(trim($domain));
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $d) !== 1) {
            return false;
        }

        return $this->repo->queue($tenant, $d);
    }

    /** @return array{ses:bool, dns:bool} vilken åtkomst som finns (aldrig värdena) */
    public function access(): array
    {
        return ['ses' => $this->ses->available(), 'dns' => $this->dns->available()];
    }

    /** @return list<string> */
    public function tokens(array $row): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($row['dkim_tokens'] ?? '')))));
    }

    /**
     * Ett steg för en köad domän.
     *
     * @return array{status:string, missing:list<string>, message:string}
     */
    public function step(int $tenant, string $domain): array
    {
        $row = $this->repo->find($tenant, $domain);
        if ($row === null) {
            return ['status' => 'error', 'missing' => [], 'message' => 'Domänen är inte köad.'];
        }
        if (FlowMailDomainPlan::isParentSub($domain)) {
            return $this->stepMxOnly($tenant, $domain);
        }
        $missing = [];
        $tokens = $this->tokens($row);
        $verified = false;
        $err = '';
        $step = 'identity';
        if (!$this->ses->available()) {
            $missing[] = 'SES (ses-admin.json: access_key_id, secret_access_key)';
        } else {
            $g = $this->ses->get($domain);
            if ($g['code'] === 404) {
                $c = $this->ses->create($domain);
                $g = $c['code'] === 200 ? $this->ses->get($domain) : $c;
            }
            if ($g['code'] !== 200) {
                $err = 'SES svarade ' . $g['code'] . ' vid identitet';
            } else {
                $mfHave = (string) ($g['json']['MailFromAttributes']['MailFromDomain'] ?? '');
                if ($mfHave !== 'mail.' . $domain) {
                    $p = $this->ses->putMailFrom($domain);
                    if ($p['code'] !== 200) {
                        $err = 'SES svarade ' . $p['code'] . ' vid MAIL FROM';
                    } else {
                        $g = $this->ses->get($domain);
                    }
                }
                $tokens = array_values(array_map('strval', (array) ($g['json']['DkimAttributes']['Tokens'] ?? $tokens)));
                $verified = ($g['json']['DkimAttributes']['Status'] ?? '') === 'SUCCESS'
                    && ($g['json']['MailFromAttributes']['MailFromDomainStatus'] ?? '') === 'SUCCESS';
            }
        }
        $dmarcDone = false;
        if ($err === '' && $tokens !== []) {
            $step = 'dns';
            $zone = $this->dns->zoneFor($domain);
            if (!$this->dns->available()) {
                $missing[] = 'Loopia DNS (loopia-dns.json: username, password)';
            } elseif ($zone === '') {
                $missing[] = 'DNS hos annan än Loopia eller zonen saknas i loopia_dns.zones: lägg posterna i checklistan för hand';
            } else {
                $w = $this->writeDns($domain, $zone, $tokens, $verified);
                $err = $w === null ? '' : $w;
                $dmarcDone = $err === '' && $verified;
            }
        }
        if ($err === '' && $missing === [] && $tokens === []) {
            $err = 'Inga DKIM-tokens ännu';
        }
        $status = $err !== '' ? 'error' : ($missing !== [] ? 'needs_access' : ($dmarcDone ? 'done' : 'verifying'));
        $this->repo->save($tenant, $domain, [
            'status' => $status, 'last_step' => $step, 'last_error' => $err !== '' ? $err : ($missing !== [] ? 'saknas: ' . implode('; ', $missing) : ''),
            // Behåll quarantine som redan gäller i DNS (planen mjukar aldrig upp en strängare policy)
            'dkim_tokens' => implode(',', $tokens), 'dmarc_policy' => ($dmarcDone || ($row['dmarc_policy'] ?? '') === 'quarantine') ? 'quarantine' : 'none',
        ]);

        return ['status' => $status, 'missing' => $missing, 'message' => $err];
    }

    /**
     * Underdomän av flowstack.se: inga SES-anrop. Bara MX <värd> 10 inbound-smtp.eu-west-1.amazonaws.com, och bara om värden saknar MX.
     * Aldrig radering och aldrig någon annan post (apex, _dmarc, autodiscover rörs inte).
     *
     * @return array{status:string, missing:list<string>, message:string}
     */
    private function stepMxOnly(int $tenant, string $domain): array
    {
        $missing = [];
        $err = '';
        $done = false;
        $zone = $this->dns->zoneFor($domain);
        if (!$this->dns->available()) {
            $missing[] = 'Loopia DNS (loopia-dns.json: username, password)';
        } elseif ($zone === '') {
            $missing[] = 'zonen saknas i loopia_dns.zones: lägg MX-posten i checklistan för hand';
        } else {
            $existing = $this->dns->records($zone, $domain);
            if ($existing === null) {
                $err = 'Loopia svarade inte vid läsning av ' . $domain;
            } else {
                foreach (FlowMailDomainPlan::records($domain, $this->ses->region(), [], $existing, false, self::rua()) as $rec) {
                    if ($rec['action'] === 'add' && !$this->dns->add($zone, $rec['name'], $rec)) {
                        $err = 'Loopia nekade skrivning av ' . $rec['type'] . ' ' . $rec['name'];
                    }
                }
                $done = $err === '';
            }
        }
        $status = $err !== '' ? 'error' : ($done ? 'done' : 'needs_access');
        $this->repo->save($tenant, $domain, [
            'status' => $status, 'last_step' => 'dns', 'last_error' => $err !== '' ? $err : ($missing !== [] ? 'saknas: ' . implode('; ', $missing) : ''),
            'dkim_tokens' => '', 'dmarc_policy' => 'none',
        ]);

        return ['status' => $status, 'missing' => $missing, 'message' => $err];
    }

    /** Skriver bara poster som saknas eller avviker. Aldrig radering. @return string|null felmening, null = ok */
    private function writeDns(string $domain, string $zone, array $tokens, bool $verified): ?string
    {
        $rua = self::rua();
        $names = array_unique(array_column(FlowMailDomainPlan::records($domain, $this->ses->region(), $tokens, [], $verified, $rua), 'name'));
        $existing = [];
        foreach ($names as $n) {
            $r = $this->dns->records($zone, $n);
            if ($r === null) {
                return 'Loopia svarade inte vid läsning av ' . $n;
            }
            array_push($existing, ...$r);
        }
        foreach (FlowMailDomainPlan::records($domain, $this->ses->region(), $tokens, $existing, $verified, $rua) as $rec) {
            if ($rec['action'] === 'ok') {
                continue;
            }
            $match = null; // en befintlig post vi uppdaterar i stället för att lägga till en andra
            foreach ($existing as $e) {
                if ($e['name'] !== $rec['name'] || $e['type'] !== $rec['type']) {
                    continue;
                }
                $v = strtolower($e['value']);
                $same = match (true) {
                    $rec['type'] === 'CNAME', $rec['type'] === 'MX' => true, // samma namn: uppdatera värdet
                    str_contains(strtolower($rec['value']), 'v=dmarc1') => str_starts_with($v, 'v=dmarc1'),
                    default => str_starts_with($v, 'v=spf1'),
                };
                $match = $same ? $e : $match;
            }
            if ($match === null && $this->dns->records($zone, $rec['name']) === []) {
                $this->dns->addSubdomain($zone, $rec['name']); // svaret ignoreras: finns den redan går add ändå
            }
            $ok = $match !== null ? $this->dns->update($zone, $rec['name'], $rec, (int) $match['id']) : $this->dns->add($zone, $rec['name'], $rec);
            if (!$ok) {
                return 'Loopia nekade skrivning av ' . $rec['type'] . ' ' . $rec['name'];
            }
        }

        return null;
    }
}
