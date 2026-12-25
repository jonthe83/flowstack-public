<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contract.php';
require_once dirname(__DIR__) . '/mail_google/gmail_send.php';
require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';

/**
 * Google-mejladapter (Mejlkonton PR7), för tenant ≥ 2 med Google Workspace. Vilande: bara resolvern (flow_mail_provider_for) kan ge den, och bara
 * när flow_google_dwd_enabled() och en mail_accounts-rad (provider 'google') finns. Tenanten är alltid flow_tenant_config_tenant() (aldrig $acct)
 * och kontot läses ur mail_accounts på adress: bara raden avgör brevlåda, bolag och utkastgrind. Domänen ska vara verifierad (flow_mail_address_domain_allowed,
 * som också stänger föräldradomän hos annan kund) innan något HTTP-anrop görs. Läsning: users.history.list / messages.get via flow_google_api (GET).
 * Utkast: drafts.create (tillåtlistad), bara när mail_accounts.drafts_enabled = 1 (av som standard). Utskick: bara efter send_guard och bara via
 * den privata transmit() (flaggan i gmail_send.php), som är av tills Jonathan slår på det. Ett misslyckat eller överhoppat intag stoppar cursorn (inget
 * tappas), men ett mejl som aldrig går att ta in blockerar brevlådan tills det åtgärdas: det larmas i felloggen (en gång per timme), inget hoppas över tyst.
 * Inget sparas utöver Inkorgen: bilagor hämtas on demand. shortcut: bilagor i utgående mejl stöds inte än ('attachments_not_supported').
 */
final class FlowGoogleMailProvider implements FlowMailProvider
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/';
    /** @var (callable(string, array<string, mixed>): array<string, mixed>)|null */
    private $ingest;
    private ?float $deadline;

    /** @param (callable(string, array<string, mixed>): array<string, mixed>)|null $ingest (bolag, normaliserat meddelande) → svar med ok; standard flow_graph_ingest_message */
    public function __construct(?callable $ingest = null, ?float $deadline = null)
    {
        $this->deadline = $deadline; // microtime(true); pollNew slutar mellan två mejl när den är nådd (cursorn flyttas bara över färdiga poster)
        $this->ingest = $ingest;
    }

    public function id(): string
    {
        return 'google';
    }

    public function capabilities(): array
    {
        return ['mail', 'send', 'draft'];
    }

    public function sendsNatively(): bool
    {
        return false;
    }

    /** Polling: ingen prenumeration att sköta. */
    public function ensureWatch(array $acct): array
    {
        return ['ok' => true, 'noop' => true];
    }

    /**
     * Kontoraden för $acct['address'] hos den aktiva tenanten, eller null. Kräver tenant ≥ 2, provider google, synligt konto (status ok), mejl på,
     * bolaget i $acct (om angivet) lika med radens, grinden på och en verifierad domän. Inget HTTP-anrop före detta.
     *
     * @param array<string, mixed> $acct
     * @return array<string, mixed>|null
     */
    private function account(array $acct): ?array
    {
        $tenant = flow_tenant_config_tenant();
        $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        if ($tenant <= 1 || !$pdo instanceof PDO || !flow_google_dwd_enabled()) {
            return null;
        }
        flow_secret_reopen_pdo();
        $row = (new FlowMailAccountsRepository($pdo))->findByAddress($tenant, (string) ($acct['address'] ?? ''));
        $co = (string) ($acct['company'] ?? $row['company_id'] ?? '');
        if ($row === null || $row['provider'] !== 'google' || $row['hidden_at'] !== null || $row['status'] !== 'ok' || empty($row['feat_mail']) || $co !== (string) $row['company_id']
            || !flow_mail_address_domain_allowed($tenant, 'google', (string) $row['address'], $pdo)) {
            return null;
        }

        return $row;
    }

    /** Jämför historyId som siffersträngar (upp till 20 siffror tappar precision som float): längd först, sedan strcmp. */
    private static function newer(string $a, string $b): bool
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return strlen($a) > strlen($b) || (strlen($a) === strlen($b) && strcmp($a, $b) > 0);
    }

    /** @param array<string, mixed> $row @return array{ok:bool, code:int, body:array<string, mixed>, error:?string} */
    private function get(array $row, string $path, string $query = ''): array
    {
        return flow_google_api((int) $row['tenant_id'], (string) $row['address'], 'GET', self::API . rawurlencode((string) $row['address']) . $path . ($query !== '' ? '?' . $query : ''));
    }

    /**
     * Nya mejl sedan sparad historyId. Första gången: sparar profilens historyId som golv och läser inget gammalt. 404 (för gammalt id):
     * golvet sätts om till aktuellt id och luckan loggas (reset). Varje nytt mejl hämtas och går till intaget; cursorn flyttas bara när allt gick
     * bra (intaget är idempotent), så inget tappas. Returnerar ['ok','ids','ingested','reset'], inte meddelandena.
     */
    public function pollNew(array $acct, int $maxPages): array
    {
        $row = $this->account($acct);
        if ($row === null) {
            return ['ok' => false, 'error' => 'okänt konto'];
        }
        $repo = new FlowMailAccountsRepository(flow_tenant_config_pdo());
        $tenant = (int) $row['tenant_id'];
        $cursor = trim((string) ($row['sync_cursor'] ?? ''));
        if (preg_match('/^[0-9]{1,20}$/D', $cursor) !== 1) {
            return $this->resetFloor($row, $repo, false);
        }
        $ids = [];
        $recs = []; // historyposter i ordning: [id, [meddelande-id]]
        $page = '';
        $last = $cursor;
        $more = false;
        for ($i = 0; $i < max(1, $maxPages); $i++) {
            $r = $this->get($row, '/history', http_build_query(['startHistoryId' => $cursor, 'historyTypes' => 'messageAdded', 'labelId' => 'INBOX', 'maxResults' => 100] + ($page !== '' ? ['pageToken' => $page] : []), '', '&', PHP_QUERY_RFC3986));
            if ($r['code'] === 404) {
                return $this->resetFloor($row, $repo, true);
            }
            if (!$r['ok']) {
                return ['ok' => false, 'error' => 'history_' . $r['code']];
            }
            foreach ((array) ($r['body']['history'] ?? []) as $h) {
                $hid = (string) ($h['id'] ?? '');
                $hidOk = preg_match('/^[0-9]{1,20}$/D', $hid) === 1;
                $last = $hidOk && self::newer($hid, $last) ? $hid : $last;
                $rec = [];
                foreach ((array) ($h['messagesAdded'] ?? []) as $a) {
                    $mid = (string) ($a['message']['id'] ?? '');
                    if ($mid !== '') {
                        $ids[$mid] = true;
                        $rec[] = $mid;
                    }
                }
                if ($hidOk) {
                    $recs[] = [$hid, $rec];
                }
            }
            $page = (string) ($r['body']['nextPageToken'] ?? '');
            $more = $page !== '';
            if (!$more) {
                $hist = (string) ($r['body']['historyId'] ?? '');
                $last = preg_match('/^[0-9]{1,20}$/D', $hist) === 1 && self::newer($hist, $last) ? $hist : $last;
                break;
            }
        }
        $ingest = $this->ingest ?? (function_exists('flow_graph_ingest_message') ? 'flow_graph_ingest_message' : null);
        $n = 0;
        $done = [];
        $partial = false;
        foreach (array_keys($ids) as $mid) {
            if ($this->deadline !== null && $this->deadline - microtime(true) < 0.5) {
                $partial = true;
                break;
            }
            $f = $this->fetchRow($row, (string) $mid); // raden hämtades en gång (account()), inte per mejl
            $err = '';
            if (!$f['ok']) {
                if (($f['code'] ?? 0) === 404) {
                    $done[(string) $mid] = true;
                    continue; // raderat sedan det kom
                }
                $err = 'fetch_' . (string) ($f['code'] ?? 0);
            } else {
                $res = $ingest === null ? [] : $ingest((string) $row['company_id'], $f['message']);
                // skipped 'draft' är ett riktigt hopp (utkast tas inte in). Annat skipped (t.ex. helpscout: bolaget saknas i flow_graph_poll_mailboxes) betyder att
                // mejlet INTE togs in: cursorn får inte flyttas, annars är det borta för alltid.
                if (empty($res['ok']) || (isset($res['skipped']) && $res['skipped'] !== 'draft')) {
                    $err = empty($res['ok']) ? 'ingest' : 'ingest_skipped';
                }
            }
            if ($err !== '') {
                // Larm i felloggen (en rad per timme): ett mejl som aldrig går att ta in (t.ex. över 2 MiB) blockerar brevlådan tills någon åtgärdar det. Inget hoppas över tyst.
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('inkorg', 'google poll: ' . $err . ' tenant=' . $tenant . ' brevlådan står still tills mejlet kan tas in', ['level' => 'error', 'dedupe_seconds' => 3600]);
                }

                $this->advance($repo, $row, $recs, $done, $cursor);

                return ['ok' => false, 'error' => $err, 'ids' => array_keys($ids), 'ingested' => $n];
            }
            $done[(string) $mid] = true;
            $n++;
        }
        if ($partial) {
            $this->advance($repo, $row, $recs, $done, $cursor);

            return ['ok' => true, 'ids' => array_keys($ids), 'ingested' => $n, 'reset' => false, 'more' => true, 'partial' => true];
        }
        $repo->setCursor($tenant, (string) $row['id'], $last);
        $repo->updateStatus($tenant, (string) $row['id'], 'ok', gmdate('Y-m-d H:i:s'));

        return ['ok' => true, 'ids' => array_keys($ids), 'ingested' => $n, 'reset' => false, 'more' => $more];
    }

    /**
     * Flyttar cursorn till senaste historypost där alla meddelanden är färdigbehandlade (ingen lucka framför). Tomma poster räknas som färdiga.
     * Posten kan komma igen vid nästa läsning (gränsen kan vara inklusiv): intaget är idempotent.
     *
     * @param array<string, mixed> $row
     * @param list<array{0: string, 1: list<string>}> $recs
     * @param array<string, true> $done
     */
    private function advance(FlowMailAccountsRepository $repo, array $row, array $recs, array $done, string $cursor): void
    {
        $to = $cursor;
        foreach ($recs as [$hid, $mids]) {
            foreach ($mids as $m) {
                if (!isset($done[$m])) {
                    break 2;
                }
            }
            $to = self::newer($hid, $to) ? $hid : $to;
        }
        if ($to !== $cursor) {
            $repo->setCursor((int) $row['tenant_id'], (string) $row['id'], $to);
        }
    }

    /** Golv: sparar brevlådans nuvarande historyId. Bara nya mejl från och med nu. @param array<string, mixed> $row @return array<string, mixed> */
    private function resetFloor(array $row, FlowMailAccountsRepository $repo, bool $gap): array
    {
        $r = $this->get($row, '/profile');
        $hid = (string) ($r['body']['historyId'] ?? '');
        if (!$r['ok'] || preg_match('/^[0-9]{1,20}$/D', $hid) !== 1) {
            return ['ok' => false, 'error' => 'profile_' . $r['code']];
        }
        $repo->setCursor((int) $row['tenant_id'], (string) $row['id'], $hid);
        if ($gap && function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'google history: för gammalt historyId, golv omsatt (lucka) tenant=' . (int) $row['tenant_id'], ['level' => 'info']);
        }

        return ['ok' => true, 'ids' => [], 'ingested' => 0, 'reset' => $gap, 'floor' => true];
    }

    /**
     * En sida id ur skräpposten (etiketten SPAM), nyast först. Egen läsning: inkorgens cursor läses eller flyttas aldrig här.
     *
     * @return array{ok: bool, ids: list<string>, next: string}
     */
    public function spamIds(array $acct, int $after, string $page, int $max): array
    {
        $row = $this->account($acct);
        $r = $row === null ? ['ok' => false, 'body' => []] : $this->get($row, '/messages', http_build_query(['labelIds' => 'SPAM', 'includeSpamTrash' => 'true', 'q' => 'after:' . $after, 'maxResults' => $max] + ($page !== '' ? ['pageToken' => $page] : []), '', '&', PHP_QUERY_RFC3986));
        $ids = array_values(array_filter(array_map(static fn ($m): string => is_array($m) ? (string) ($m['id'] ?? '') : '', (array) ($r['body']['messages'] ?? []))));

        return ['ok' => (bool) $r['ok'], 'ids' => $ids, 'next' => (string) ($r['body']['nextPageToken'] ?? ''), 'error' => $row === null ? 'okänt konto' : ''];
    }

    /** messages.get format=full → Graph-formen. ['ok'=>true,'message'=>…] eller ['ok'=>false,'code'=>?,'error'=>…]. */
    public function fetchMessage(array $acct, string $id): array
    {
        $row = $this->account($acct);

        return $row === null ? ['ok' => false, 'error' => 'okänd mejlbox'] : $this->fetchRow($row, $id);
    }

    /** @param array<string, mixed> $row redan kontrollerad kontorad (account()) @return array<string, mixed> */
    private function fetchRow(array $row, string $id): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            return ['ok' => false, 'error' => 'okänd mejlbox'];
        }
        $r = $this->get($row, '/messages/' . rawurlencode($id), 'format=full');
        if (!$r['ok']) {
            return ['ok' => false, 'code' => $r['code'], 'error' => 'gmail_get_' . $r['code']];
        }

        return ['ok' => true, 'message' => self::normalize($r['body'])];
    }

    /** Bilagan on demand (bytes), aldrig sparad. Null vid fel. */
    public function attachment(array $acct, string $id, string $attId): ?string
    {
        $row = $this->account($acct);
        if ($row === null || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1 || preg_match('/^[A-Za-z0-9_-]{1,2048}$/D', $attId) !== 1) {
            return null;
        }
        $r = $this->get($row, '/messages/' . rawurlencode($id) . '/attachments/' . rawurlencode($attId));
        $d = $r['ok'] && is_string($r['body']['data'] ?? null) ? base64_decode(strtr($r['body']['data'], '-_', '+/'), true) : false;

        return is_string($d) ? $d : null;
    }

    /** Kodade ord i rubriker (=?UTF-8?B?…?=, =?ISO-8859-1?Q?…?=) till UTF-8. Ogiltigt ger rubriken som den är, aldrig fel. */
    private static function decodeHeader(string $v): string
    {
        if (!str_contains($v, '=?')) {
            return $v;
        }
        $d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
        if (!is_string($d) && function_exists('mb_decode_mimeheader')) {
            $d = @mb_decode_mimeheader($v);
        }

        return is_string($d) && $d !== '' ? $d : $v;
    }

    /** Delens text till UTF-8 utifrån Content-Type-charset (svenska avsändare skickar ofta ISO-8859-1/windows-1252). Okänd eller felaktig charset: windows-1252, sist scrub. */
    private static function utf8(string $txt, string $charset): string
    {
        $cs = strtoupper(trim($charset)) ?: 'UTF-8';
        if (!function_exists('mb_convert_encoding')) {
            return $txt;
        }
        if ($cs !== 'UTF-8' && $cs !== 'US-ASCII') {
            try {
                return mb_scrub(mb_convert_encoding($txt, 'UTF-8', $cs), 'UTF-8');
            } catch (ValueError) {
                $cs = 'WINDOWS-1252'; // okänd charset
            }
            if (!mb_check_encoding($txt, 'UTF-8')) {
                return mb_scrub(mb_convert_encoding($txt, 'UTF-8', $cs), 'UTF-8');
            }
        }

        return mb_scrub($txt, 'UTF-8');
    }

    /** Gmail → Graph-formen som flow_graph_ingest_message äter. @param array<string, mixed> $g @return array<string, mixed> */
    public static function normalize(array $g): array
    {
        $h = [];
        $hdrs = [];
        foreach ((array) ($g['payload']['headers'] ?? []) as $x) {
            $n = (string) ($x['name'] ?? '');
            if ($n !== '') {
                $h[strtolower($n)] ??= (string) ($x['value'] ?? '');
                $hdrs[] = ['name' => $n, 'value' => (string) ($x['value'] ?? '')];
            }
        }
        $plain = $html = '';
        $att = false;
        $walk = static function (array $part) use (&$walk, &$plain, &$html, &$att): void {
            $type = strtolower((string) ($part['mimeType'] ?? ''));
            $data = $part['body']['data'] ?? null;
            $charset = '';
            foreach ((array) ($part['headers'] ?? []) as $ph) {
                if (strtolower((string) ($ph['name'] ?? '')) === 'content-type' && preg_match('/charset\s*=\s*"?([A-Za-z0-9_.:-]+)/i', (string) ($ph['value'] ?? ''), $cm) === 1) {
                    $charset = $cm[1];
                }
            }
            if ((string) ($part['filename'] ?? '') !== '' && !empty($part['body']['attachmentId'])) {
                $att = true;
            } elseif (is_string($data) && $data !== '') {
                $txt = self::utf8((string) base64_decode(strtr($data, '-_', '+/'), true), $charset);
                if ($type === 'text/plain' && $plain === '') {
                    $plain = $txt;
                } elseif ($type === 'text/html' && $html === '') {
                    $html = $txt;
                }
            }
            foreach ((array) ($part['parts'] ?? []) as $c) {
                if (is_array($c)) {
                    $walk($c);
                }
            }
        };
        $walk((array) ($g['payload'] ?? []));
        $addr = static function (string $v): array {
            preg_match_all('/(?:"?([^"<,]*?)"?\s*)?<([^>\s]+)>|([^\s,<>"]+@[^\s,<>"]+)/', $v, $m, PREG_SET_ORDER);
            $out = [];
            foreach ($m as $x) {
                $out[] = ['emailAddress' => ['address' => trim((string) (($x[2] ?? '') !== '' ? $x[2] : ($x[3] ?? ''))), 'name' => trim(self::decodeHeader((string) ($x[1] ?? '')))]];
            }

            return $out;
        };
        $from = $addr($h['from'] ?? '')[0] ?? ['emailAddress' => ['address' => '', 'name' => '']];

        return [
            'id' => (string) ($g['id'] ?? ''),
            'internetMessageId' => (string) ($h['message-id'] ?? ''),
            'conversationId' => (string) ($g['threadId'] ?? ''),
            'from' => $from,
            'toRecipients' => $addr($h['to'] ?? ''),
            'ccRecipients' => $addr($h['cc'] ?? ''),
            'subject' => self::decodeHeader((string) ($h['subject'] ?? '')),
            'receivedDateTime' => gmdate('Y-m-d\TH:i:s\Z', (int) round((float) ($g['internalDate'] ?? 0) / 1000)),
            'body' => ['contentType' => 'text', 'content' => $plain !== '' ? $plain : trim(html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))],
            'isDraft' => in_array('DRAFT', (array) ($g['labelIds'] ?? []), true),
            'internetMessageHeaders' => $hdrs,
            'hasAttachments' => $att,
        ];
    }

    /** RFC 822 (text eller html, UTF-8, base64). Mottagare och ämne får inga radbrytningar (headerinjektion). @param list<string> $to @param list<string> $cc @param array<string, string> $extra */
    private static function mime(string $from, array $to, array $cc, string $subject, string $body, bool $html, array $extra = []): string
    {
        $clean = static fn (string $s): string => trim((string) preg_replace('/[\r\n]+/', ' ', $s));
        $lines = ['From: ' . $clean($from), 'To: ' . implode(', ', array_map($clean, $to))];
        if ($cc !== []) {
            $lines[] = 'Cc: ' . implode(', ', array_map($clean, $cc));
        }
        $lines[] = 'Subject: =?UTF-8?B?' . base64_encode($clean($subject)) . '?=';
        foreach ($extra as $k => $v) {
            $lines[] = $k . ': ' . $clean($v);
        }
        array_push($lines, 'MIME-Version: 1.0', 'Content-Type: text/' . ($html ? 'html' : 'plain') . '; charset=UTF-8', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($body), 76, "\r\n"));

        return implode("\r\n", $lines);
    }

    /** @return list<string>|null giltiga adresser, null om någon är ogiltig eller listan är tom och $required */
    private static function addrs(mixed $v, bool $required): ?array
    {
        $out = [];
        foreach (is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]) as $a) {
            $a = trim((string) $a);
            if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }
            $out[] = $a;
        }

        return $required && $out === [] ? null : $out;
    }

    /** Trådens metadata (threadId, Message-Id, References, Subject) för svar. @param array<string, mixed> $row @return array<string, string>|null */
    private function thread(array $row, string $id): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            return null;
        }
        $r = $this->get($row, '/messages/' . rawurlencode($id), 'format=metadata&metadataHeaders=Message-Id&metadataHeaders=References&metadataHeaders=Subject');
        if (!$r['ok']) {
            return null;
        }
        $h = [];
        foreach ((array) ($r['body']['payload']['headers'] ?? []) as $x) {
            $h[strtolower((string) ($x['name'] ?? ''))] = (string) ($x['value'] ?? '');
        }

        return ['threadId' => (string) ($r['body']['threadId'] ?? ''), 'mid' => $h['message-id'] ?? '', 'refs' => $h['references'] ?? '', 'subject' => $h['subject'] ?? ''];
    }

    /** Spärrarna före gaten, som flow_graph_send/reply (omklassning, test-lead mot To och Cc, sammanslagning, Skicka av). Tom sträng = släpp igenom. @param list<string> $cc */
    private static function refuse(string $to, array $cc): string
    {
        if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
            return 'omklassning skickar inte';
        }
        if (function_exists('flow_lead_refuse_send')) {
            $why = flow_lead_refuse_send($to, $cc, 'gmail-send');
            if ($why !== '') {
                return $why;
            }
        }
        if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
            return 'Mejl är avstängt under sammanslagning och import.';
        }
        if (function_exists('flow_inkorg_send_enabled') && !flow_inkorg_send_enabled()) {
            return 'Skicka är avstängt.';
        }

        return '';
    }

    /**
     * Gemensam sändväg: flagga → konto → mottagare → spärrar → (svarstråd) → send_guard_gate → transmit. Fail-closed: utan send_guard
     * skickas inget. Gaten får samma handler-namn-mönster som Graph (gmail_send/gmail_reply); uppspelning av köade jobb kräver att handlern
     * läggs till i send_guard_brake.php (se PR-texten).
     *
     * @param array<string, mixed> $acct
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    private function deliver(array $acct, ?string $replyTo, array $out, string $handler): array
    {
        if (!flow_gmail_send_enabled()) {
            return ['ok' => false, 'error' => 'gmail_send_not_enabled', 'sent' => 0];
        }
        $row = $this->account($acct);
        $to = self::addrs($out['to'] ?? null, true);
        $cc = self::addrs($out['cc'] ?? null, false);
        if ($row === null || $to === null || $cc === null || count($to) !== 1) {
            return ['ok' => false, 'error' => $row === null ? 'okänt konto' : 'Fel mottagare.', 'sent' => 0];
        }
        if (!empty($out['attachments'])) {
            return ['ok' => false, 'error' => 'attachments_not_supported', 'sent' => 0];
        }
        $text = (string) ($out['text'] ?? '');
        // Som flow_graph_send/reply: testlead-spärren (To och Cc) och övriga spärrar på de ursprungliga mottagarna, sedan demogästens sink, sedan gaten.
        if (function_exists('flow_test_lead_take_mail')) {
            $mail = flow_test_lead_take_mail($to[0], $cc, $out);
            if (!empty($mail['block_to'])) {
                return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead', 'sent' => 0];
            }
            $cc = array_values(array_map('strval', (array) $mail['cc']));
        }
        $why = self::refuse($to[0], $cc);
        if ($why !== '') {
            return ['ok' => false, 'error' => $why, 'sent' => 0];
        }
        $to = [function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to[0]) : $to[0]]; // demogäst: sink, före gaten
        $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
        $th = ['threadId' => '', 'mid' => '', 'refs' => '', 'subject' => (string) ($out['subject'] ?? '')];
        if ($replyTo !== null) {
            $th = $this->thread($row, $replyTo);
            if ($th === null) {
                return ['ok' => false, 'error' => 'tråden hittades inte', 'sent' => 0];
            }
            $th['subject'] = preg_match('/^\s*(re|sv):/i', $th['subject']) === 1 ? $th['subject'] : 'Re: ' . $th['subject'];
        }
        if (!function_exists('send_guard_check') || !function_exists('flow_send_guard_gate')) {
            return ['ok' => false, 'error' => 'send_guard saknas', 'sent' => 0]; // fail-closed, till skillnad från Graph-vägen
        }
        $gate = flow_send_guard_gate('email', $to[0], $text, [
            'template' => (string) ($out['guard_template'] ?? 'svar'),
            'mode' => (string) ($out['guard_mode'] ?? 'auto'),
            'via' => (string) ($out['guard_via'] ?? ''),
            'actor' => (string) ($out['guard_actor'] ?? ''),
            'body_hash' => (string) ($out['guard_body_hash'] ?? ''),
            'handler' => $handler,
            'job' => ['address' => (string) $row['address'], 'company' => (string) $row['company_id'], 'reply_to' => (string) $replyTo, 'out' => ['to' => $to[0], 'cc' => $cc, 'subject' => (string) ($out['subject'] ?? ''), 'text' => $text]],
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;

            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.', 'sent' => 0];
        }
        try {
            $extra = $th['mid'] !== '' ? ['In-Reply-To' => $th['mid'], 'References' => trim($th['refs'] . ' ' . $th['mid'])] : [];
            $raw = self::mime((string) $row['address'], $to, $cc, $th['subject'], $text, false, $extra);
            $s = $this->transmit($row, $raw, $th['threadId']);
            $res = $s['ok'] ? ['ok' => true, 'via' => 'gmail', 'from' => (string) $row['address'], 'id' => $s['id']] : ['ok' => false, 'error' => (string) $s['error'], 'sent' => 0];

            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $res) : $res;
        } finally {
            if (function_exists('flow_send_guard_release')) {
                flow_send_guard_release($gate);
            }
        }
    }

    /**
     * HTTP-sändningen, enda stället, privat så att bara deliver() (efter gaten) når den. Nekar utan flagga, utan send_guard, för tenant 1 och för overifierad domän
     * (flow_google_dwd_token). gmail.send-token och transportens POST messages/send öppnas bara här, bara under anropet (grant stängs efter HTTP).
     *
     * @param array<string, mixed> $row kontoraden från account()
     * @return array{ok:bool, code:int, id:string, error:?string}
     */
    private function transmit(array $row, string $raw, string $threadId): array
    {
        $fail = static fn (string $e, int $code = 0): array => ['ok' => false, 'code' => $code, 'id' => '', 'error' => $e];
        $tenant = (int) $row['tenant_id'];
        $address = (string) $row['address'];
        if (!flow_gmail_send_enabled()) {
            return $fail('gmail_send_not_enabled');
        }
        if (!function_exists('send_guard_check') || $raw === '' || $tenant <= 1) {
            return $fail('gate_required');
        }
        $body = ['raw' => flow_google_b64url($raw)];
        if ($threadId !== '') {
            $body['threadId'] = $threadId;
        }
        flow_google_dwd_send_grant(true);
        try {
            $tok = flow_google_dwd_token($tenant, $address, [FLOW_GOOGLE_DWD_SCOPES[1]]);
            if ($tok === null) {
                return $fail('no_token');
            }
            $r = flow_google_http('POST', self::API . rawurlencode(strtolower($address)) . '/messages/send', (string) json_encode($body), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']);
        } finally {
            flow_google_dwd_send_grant(false);
        }
        $ok = $r['code'] >= 200 && $r['code'] < 300;

        return ['ok' => $ok, 'code' => $r['code'], 'id' => $ok && is_string($r['body']['id'] ?? null) ? $r['body']['id'] : '', 'error' => $ok ? null : ($r['code'] === 0 ? 'transport' : 'gmail_send_' . $r['code'])];
    }

    /** $out: to, subject, text, cc. Bilagor stöds inte än. */
    public function send(array $acct, array $out): array
    {
        return $this->deliver($acct, null, $out, 'gmail_send');
    }

    /** $out: to, cc, text. Svarar i tråden (In-Reply-To, References, threadId). */
    public function reply(array $acct, string $id, array $out): array
    {
        return $this->deliver($acct, $id, $out, 'gmail_reply');
    }

    /** Skapar bara ett utkast i brevlådan (drafts.create), inget skickas. Av som standard: kräver mail_accounts.drafts_enabled. $out: to, html. */
    public function createReplyDraft(array $acct, string $id, array $out): array
    {
        $row = $this->account($acct);
        if ($row === null) {
            return ['ok' => false, 'error' => 'okänt konto'];
        }
        if (empty($row['drafts_enabled'])) {
            return ['ok' => false, 'error' => 'drafts_disabled'];
        }
        $to = self::addrs($out['to'] ?? null, true);
        $th = $this->thread($row, $id);
        if ($to === null || $th === null) {
            return ['ok' => false, 'error' => $to === null ? 'Fel mottagare.' : 'tråden hittades inte'];
        }
        $subject = preg_match('/^\s*(re|sv):/i', $th['subject']) === 1 ? $th['subject'] : 'Re: ' . $th['subject'];
        $extra = $th['mid'] !== '' ? ['In-Reply-To' => $th['mid'], 'References' => trim($th['refs'] . ' ' . $th['mid'])] : [];
        $raw = self::mime((string) $row['address'], $to, [], $subject, (string) ($out['html'] ?? ''), true, $extra);
        $r = flow_google_api((int) $row['tenant_id'], (string) $row['address'], 'POST', self::API . rawurlencode((string) $row['address']) . '/drafts', ['message' => ['raw' => flow_google_b64url($raw), 'threadId' => $th['threadId']]]);

        return $r['ok'] ? ['ok' => true, 'via' => 'gmail-draft', 'id' => (string) ($r['body']['id'] ?? '')] : ['ok' => false, 'error' => 'gmail_draft_' . $r['code']];
    }
}
