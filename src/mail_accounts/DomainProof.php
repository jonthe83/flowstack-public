<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/MailAccountsRepository.php';
require_once __DIR__ . '/MailRate.php';

/**
 * Domänbevis för mejlkonton (Mejlkonton PR3). Kunden bevisar att en Google Workspace-domän är hens med en DNS TXT-post
 * «_flowstack-verify.<domän>» = «flowstack-verify=<token>». Bara sha256(token) sparas (mail_provider_claims.proof_token_hash);
 * markVerified() jämför hashen atomärt i UPDATE (hashen läses aldrig ut). Verifierad claim är den globala spärren mellan kunder.
 * Vilande: inga anropare i befintliga flöden. Tenanten skickas alltid in av anroparen (flow_tenant_id()), aldrig ur $_GET/$_POST.
 * Databasen: valfri sista parameter $pdo, annars flow_tenant_config_pdo(). Inga nätanrop utom dns_get_record i riktig körning.
 *
 * PR7: flow_mail_domain_proof_begin_limited/_check_limited (högst 10 begin och 30 check per kund och timme, 'rate_limited'), DNS-fel ger
 * 'dns_error' (inte 'not_found'), och en annan kunds verifierade föräldradomän stänger underdomänen. 'claimed_by_other' avslöjar att en
 * domän redan är kund hos oss (check kräver därför begin först). Ingen DNS-timeout: dns_get_record har ingen egen.
 */

const FLOW_MAIL_PROOF_PREFIX = '_flowstack-verify.';
const FLOW_MAIL_PROOF_VALUE = 'flowstack-verify=';
/** Fria webbmejldomäner och Flowstacks egna (med underdomäner) kan aldrig bevisas av en kund. */
const FLOW_MAIL_DOMAIN_DENY = ['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'outlook.se', 'hotmail.se', 'live.se', 'msn.com', 'icloud.com', 'yahoo.com', 'flowstack.se'];

/** Domän i ASCII, gemener, utan avslutande punkt (punycode för IDN om ext-intl finns), FQDN utan IP/reserverad TLD. Annars null. */
function flow_mail_domain_normalize(string $raw): ?string
{
    $h = rtrim(strtolower(trim($raw)), '.');
    if ($h === '' || strlen($h) > 191) {
        return null;
    }
    if (preg_match('/[^\x00-\x7f]/', $h) === 1) {
        $a = function_exists('idn_to_ascii') ? idn_to_ascii($h, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;
        if (!is_string($a)) {
            return null; // utan ext-intl avvisas icke-ASCII
        }
        $h = strtolower($a);
    }
    // Sista etiketten är bokstäver eller punycode, aldrig siffror (inga IP-adresser). Samma regler som FlowMailProviderClaims::normKey.
    if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,24}|xn--[a-z0-9-]{1,58}[a-z0-9])$/D', $h) !== 1) {
        return null;
    }
    $tld = substr($h, (int) strrpos($h, '.') + 1);
    if (in_array($tld, ['local', 'localhost', 'internal', 'intranet', 'lan', 'corp', 'home', 'arpa', 'test', 'invalid', 'example'], true)) {
        return null;
    }
    foreach (FLOW_MAIL_DOMAIN_DENY as $d) {
        if ($h === $d || str_ends_with($h, '.' . $d)) {
            return null;
        }
    }

    return $h;
}

function flow_mail_proof_claims(?PDO $pdo): ?FlowMailProviderClaims
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;

    return $pdo instanceof PDO ? new FlowMailProviderClaims($pdo) : null;
}

/**
 * TXT-poster för värdnamnet. Tester (bara PHP_SAPI === 'cli') byter ut uppslaget med $GLOBALS['_FLOW_DNS_TXT_LOOKUP'] (callable(host, 'TXT') ger lista av
 * ['txt' => ..] eller ['entries' => [..]]). Riktig väg: dns_get_record(DNS_TXT) med avslutande punkt (absolut namn), så att resolverns
 * search-domäner aldrig provas efter NXDOMAIN (annars kunde en TXT i serverns search-domän ge ett falskt bevis). Rör inte flow_integ_dns (CNAME/A).
 *
 * @return list<string>
 */
function flow_mail_dns_txt(string $host): array
{
    return flow_mail_dns_txt_lookup($host) ?? [];
}

/**
 * Som flow_mail_dns_txt men null vid DNS-fel (tillfälligt serverfel; dns_get_record ger false, till skillnad från «inga poster» som ger tom lista).
 * Testkrokens svar false/null räknas som fel.
 *
 * @return list<string>|null
 */
function flow_mail_dns_txt_lookup(string $host): ?array
{
    $hook = PHP_SAPI === 'cli' ? ($GLOBALS['_FLOW_DNS_TXT_LOOKUP'] ?? null) : null;
    $rows = is_callable($hook) ? $hook($host, 'TXT') : (function_exists('dns_get_record') ? @dns_get_record(rtrim($host, '.') . '.', DNS_TXT) : false);
    if (!is_array($rows)) {
        return null;
    }
    $out = [];
    foreach ($rows as $r) {
        $v = is_array($r) ? ($r['txt'] ?? (is_array($r['entries'] ?? null) ? implode('', $r['entries']) : '')) : '';
        if (is_string($v) && $v !== '') {
            $out[] = trim($v);
        }
    }

    return $out;
}

/** Tenantens egen, ej frisläppta rad för (provider, domän), eller null. @return array<string, mixed>|null */
function flow_mail_proof_own_row(FlowMailProviderClaims $c, int $tenant, string $provider, string $domain): ?array
{
    foreach ($c->forTenant($tenant) as $r) {
        if ($r['provider'] === $provider && $r['external_key'] === $domain) {
            return $r;
        }
    }

    return null;
}

/**
 * Startar domänbeviset (bara 'google'; 'm365' ger 'not_dns': där är nyckeln Entra-GUID och inget DNS-bevis används).
 * Ny token vid varje anrop (rotation om egen pending finns). Token returneras en gång i record_value och sparas aldrig, bara dess hash.
 * Egen verifierad: ['ok' => true, 'verified' => true] utan ny token.
 *
 * @return array{ok: bool, verified?: bool, record_name?: string, record_value?: string, error?: string}
 */
function flow_mail_domain_proof_begin(int $tenant, string $provider, string $domain, ?PDO $pdo = null): array
{
    if ($tenant <= 0) {
        return ['ok' => false, 'error' => 'invalid_tenant'];
    }
    if ($provider === 'm365') {
        return ['ok' => false, 'error' => 'not_dns'];
    }
    $d = flow_mail_domain_normalize($domain);
    $c = flow_mail_proof_claims($pdo);
    if ($provider !== 'google' || $d === null || $c === null) {
        return ['ok' => false, 'error' => $c === null && $d !== null ? 'no_db' : 'invalid_domain'];
    }
    $token = bin2hex(random_bytes(32));
    $r = $c->claimPending($tenant, 'google', $d, hash('sha256', $token));
    if (!$r['ok']) {
        return ['ok' => false, 'error' => (string) ($r['error'] ?? 'invalid_domain')]; // claimed_by_other utan att säga vilken
    }
    if (!empty($r['already_verified'])) {
        return ['ok' => true, 'verified' => true];
    }

    return ['ok' => true, 'verified' => false, 'record_name' => FLOW_MAIL_PROOF_PREFIX . $d, 'record_value' => FLOW_MAIL_PROOF_VALUE . $token];
}

/**
 * Kontrollerar DNS och verifierar om en TXT-post har rätt token. ok=true med verified=false och error 'not_found' (ingen
 * flowstack-verify-post) eller 'mismatch' (poster men ingen träff) betyder att kontrollen gick bra men beviset saknas.
 * ok=false: 'not_dns' (m365), 'invalid_domain', 'no_db', 'not_started' (ingen egen rad), 'expired' (pending > 7 dygn, begin igen),
 * 'dns_error' (DNS svarade inte, försök igen), 'claimed_by_other'. Hashen jämförs atomärt i FlowMailProviderClaims::markVerified (tenant, status och utgång ingår i UPDATE).
 *
 * @return array{ok: bool, verified: bool, error?: string}
 */
function flow_mail_domain_proof_check(int $tenant, string $provider, string $domain, ?PDO $pdo = null): array
{
    $no = static fn (string $e, bool $ok = false): array => ['ok' => $ok, 'verified' => false, 'error' => $e];
    if ($tenant <= 0) {
        return $no('invalid_tenant');
    }
    if ($provider === 'm365') {
        return $no('not_dns');
    }
    $d = flow_mail_domain_normalize($domain);
    $c = flow_mail_proof_claims($pdo);
    if ($provider !== 'google' || $d === null || $c === null) {
        return $no($c === null && $d !== null ? 'no_db' : 'invalid_domain');
    }
    $row = flow_mail_proof_own_row($c, $tenant, 'google', $d);
    if ($row !== null && $row['status'] === 'verified') {
        return ['ok' => true, 'verified' => true];
    }
    if ($row === null) { // egen rad före claimed_by_other: oraklet kräver begin
        return $no('not_started');
    }
    if ($c->isClaimedByOther($tenant, 'google', $d)) {
        return $no('claimed_by_other');
    }
    if (strtotime((string) $row['created_at'] . ' UTC') < time() - FlowMailProviderClaims::PENDING_TTL) {
        return $no('expired');
    }
    $posts = 0;
    $all = flow_mail_dns_txt_lookup(FLOW_MAIL_PROOF_PREFIX . $d);
    if ($all === null) {
        return $no('dns_error'); // kunde inte kontrollera: inte samma sak som «finns inte»
    }
    $txts = array_filter($all, static fn (string $t): bool => str_starts_with($t, FLOW_MAIL_PROOF_VALUE));
    foreach (array_slice($txts, 0, 20) as $txt) {
        $posts++;
        $token = trim(substr($txt, strlen(FLOW_MAIL_PROOF_VALUE)));
        if (preg_match('/^[0-9a-f]{64}$/D', $token) === 1 && $c->markVerified($tenant, 'google', $d, hash('sha256', $token))) {
            return ['ok' => true, 'verified' => true];
        }
    }
    $row = flow_mail_proof_own_row($c, $tenant, 'google', $d); // lopp: kan ha verifierats eller förlorats under tiden
    if ($row !== null && $row['status'] === 'verified') {
        return ['ok' => true, 'verified' => true];
    }
    if ($c->isClaimedByOther($tenant, 'google', $d)) {
        return $no('claimed_by_other');
    }

    return $no($posts === 0 ? 'not_found' : 'mismatch', true);
}

/**
 * Har en ANNAN tenant verifierat en föräldradomän (x.example.se mot example.se)? DWD gäller hela Workspace-kontot, så den som äger
 * föräldradomänen kan ha underdomänen som alias. Ogiltig domän ger true (fail-closed). Bara föräldrar med minst två etiketter prövas.
 */
function flow_mail_parent_claimed_by_other(int $tenant, string $domain, ?PDO $pdo = null): bool
{
    $d = flow_mail_domain_normalize($domain);
    $c = flow_mail_proof_claims($pdo);
    if ($d === null || $c === null) {
        return true;
    }
    $labels = explode('.', $d);
    for ($i = 1; $i < count($labels) - 1; $i++) {
        if ($c->isClaimedByOther($tenant, 'google', implode('.', array_slice($labels, $i)))) {
            return true;
        }
    }

    return false;
}

/** Hastighetsgräns per kund och timme; false (och 'rate_limited') också när räknaren inte går att nå (fail-closed). */
function flow_mail_proof_rate_ok(int $tenant, string $key, int $limit, ?PDO $pdo = null): bool
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    try {
        return $pdo instanceof PDO && $tenant > 0 && (new FlowMailRate($pdo))->hit($tenant, $key, $limit);
    } catch (PDOException) {
        return false;
    }
}

/** UI-vägen för flow_mail_domain_proof_begin: högst 10 per kund och timme, annars ['ok' => false, 'error' => 'rate_limited']. @return array<string, mixed> */
function flow_mail_domain_proof_begin_limited(int $tenant, string $provider, string $domain, ?PDO $pdo = null): array
{
    return flow_mail_proof_rate_ok($tenant, 'proof_begin', 10, $pdo)
        ? flow_mail_domain_proof_begin($tenant, $provider, $domain, $pdo)
        : ['ok' => false, 'error' => 'rate_limited'];
}

/** UI-vägen för flow_mail_domain_proof_check: högst 30 per kund och timme, annars ['ok' => false, 'verified' => false, 'error' => 'rate_limited']. @return array<string, mixed> */
function flow_mail_domain_proof_check_limited(int $tenant, string $provider, string $domain, ?PDO $pdo = null): array
{
    return flow_mail_proof_rate_ok($tenant, 'proof_check', 30, $pdo)
        ? flow_mail_domain_proof_check($tenant, $provider, $domain, $pdo)
        : ['ok' => false, 'verified' => false, 'error' => 'rate_limited'];
}

/** Grinden (PR7): sant bara om tenanten själv har en verifierad, ej frisläppt claim för (provider, normaliserad nyckel). */
function flow_mail_domain_verified(int $tenant, string $provider, string $domain, ?PDO $pdo = null): bool
{
    $c = flow_mail_proof_claims($pdo);
    if ($c === null || $tenant <= 0) {
        return false;
    }
    if ($provider === 'm365') {
        $key = strtolower(trim($domain)); // Entra-GUID (sätts i PR4); FlowMailProviderClaims validerar formen
    } elseif ($provider === 'google') {
        $key = flow_mail_domain_normalize($domain);
    } else {
        return false;
    }
    $row = $key === null ? null : flow_mail_proof_own_row($c, $tenant, $provider, $key);

    return $row !== null && $row['status'] === 'verified';
}

/**
 * Får ett konto med den här adressen skapas? Google: adressens domän ska vara verifierad för tenanten och ingen annan tenant får ha verifierat en föräldradomän. M365 (v1): $m365Key
 * (Entra-GUID) ska vara tenantens verifierade m365-claim; utan nyckel stängd grind. M365-adressens domän bevisas inte i v1
 * (Entra-tenanten är beviset, PR4); adressen ska ändå vara giltig.
 */
function flow_mail_address_domain_allowed(int $tenant, string $provider, string $address, ?PDO $pdo = null, string $m365Key = ''): bool
{
    if ($provider === 'm365') {
        return $m365Key !== '' && filter_var(trim($address), FILTER_VALIDATE_EMAIL) !== false && flow_mail_domain_verified($tenant, 'm365', $m365Key, $pdo);
    }
    $a = trim($address);
    $at = strrpos($a, '@');
    if ($provider !== 'google' || $at === false || $at === 0 || filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }

    $dom = substr($a, $at + 1);

    return flow_mail_domain_verified($tenant, 'google', $dom, $pdo) && !flow_mail_parent_claimed_by_other($tenant, $dom, $pdo);
}
