<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/system_mail.php';
flow_deny_if_direct(__FILE__);

/**
 * Massutskick är av tills en admin sätter utskick_real_send till 1 i settings.
 * Ingen miljövariabel slår på det. Varje kampanj kräver dessutom en bekräftelse.
 */

function flow_utskick_now(): string
{
    $fixed = $GLOBALS['FLOW_UTSKICK_NOW'] ?? null;
    if (is_string($fixed) && $fixed !== '') {
        return $fixed;
    }

    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d H:i:s');
}

function flow_utskick_unix(): int
{
    $fixed = $GLOBALS['FLOW_UTSKICK_NOW'] ?? null;
    if (is_string($fixed) && $fixed !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $fixed, new DateTimeZone('Europe/Stockholm'));
        if ($dt instanceof DateTimeImmutable) {
            return $dt->getTimestamp();
        }
    }

    return time();
}

function flow_utskick_format_unix(int $unix): string
{
    return (new DateTimeImmutable('@' . $unix))
        ->setTimezone(new DateTimeZone('Europe/Stockholm'))
        ->format('Y-m-d H:i:s');
}

function flow_utskick_advance(int $seconds): void
{
    if ($seconds < 1) {
        $seconds = 1;
    }
    $GLOBALS['FLOW_UTSKICK_NOW'] = flow_utskick_format_unix(flow_utskick_unix() + $seconds);
}

function flow_utskick_setting(string $key, string $default): string
{
    if (!function_exists('flow_store') || !function_exists('flow_settings_value')) {
        return $default;
    }
    try {
        $pdo = flow_store()->pdo();
    } catch (Throwable) {
        return $default;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    // Per kund: tenant 1 behåller nyckeln, övriga får `.t{id}` och ser aldrig kund 1:s värde.
    $value = flow_settings_value($pdo, $driver, flow_tenant_settings_key($key));
    if ($value === null || $value === '') {
        return $default;
    }

    return $value;
}

function flow_utskick_real_send_enabled(): bool
{
    return flow_utskick_setting('utskick_real_send', '0') === '1';
}

/**
 * Nödstoppet i spärren, läst som mail.send_system gör (src/mail_system.php). '' = inget hinder.
 * Ett fel vid läsningen stoppar också, så kampanjen hellre väntar än skickar.
 * $snabb: bara en SELECT på samma rad. flow_send_guard_state kör CREATE TABLE IF NOT EXISTS, så den
 * anropas en gång per körning, inte före varje mejl. Tabellen finns då redan.
 */
function flow_utskick_nodstopp(bool $snabb = false): string
{
    try {
        $guardPdo = flow_send_guard_pdo();
        if (!$guardPdo instanceof PDO) {
            return 'spar_sql';
        }
        if ($snabb) {
            $stmt = $guardPdo->prepare('SELECT killed FROM send_guard_state WHERE tenant_id = ? ORDER BY id ASC LIMIT 1');
            $stmt->execute([flow_tenant_param()]);
            $killed = (int) $stmt->fetchColumn();
        } else {
            $killed = (int) flow_send_guard_state($guardPdo)['killed'];
        }

        return $killed === 1 ? 'nodstopp' : '';
    } catch (Throwable) {
        return 'spar_sql';
    }
}

/** Flashtexten när nödstoppet stoppar en testsändning, '' när den får gå. */
function flow_utskick_test_stop_flash(): string
{
    return flow_utskick_nodstopp() === '' ? '' : 'Utskick. Testsändning stoppades. Automatiska utskick är stoppade.';
}

/** Amazon SES är konfigurerat om kontot har nycklar, eller om ett test har injicerat transport/HTTP. */
function flow_utskick_ses_configured(): bool
{
    if (($GLOBALS['FLOW_UTSKICK_TRANSPORT'] ?? null) instanceof FlowMailTransport || isset($GLOBALS['FLOW_UTSKICK_HTTP'])) {
        return true;
    }
    if (flow_utskick_setting('utskick_transport', 'ses') === 'stub') {
        return true;
    }
    require_once __DIR__ . '/mail_transport/secrets.php';
    require_once __DIR__ . '/mail_transport/ses.php';
    [$access, $secret] = flow_ses_credentials();

    return $access !== '' && $secret !== '';
}

function flow_utskick_ses_missing_text(): string
{
    return 'Utskick. Amazon SES är inte konfigurerat för det här kontot. Inget har gått ut.';
}

function flow_utskick_cap(): int
{
    $n = (int) flow_utskick_setting('utskick_cap', '500');

    return $n > 0 ? $n : 500;
}

function flow_utskick_admin_threshold(): int
{
    $n = (int) flow_utskick_setting('utskick_admin_threshold', '50');

    return $n > 0 ? $n : 50;
}

function flow_utskick_test_default(): string
{
    return flow_test_recipient(null);
}

/**
 * Testsändning får bara gå till testmottagaren (flow_test_recipient: den inloggades e-post, annars
 * bolagets reserv) eller samma brevlåda med +NAMN. NAMN är 1–40 tecken ur a-z, 0-9, punkt,
 * understreck och bindestreck. Jämförelsen är skiftlägesokänslig och kräver
 * exakt lokaldel. Visningsnamn, andra domäner och andra punktvarianter nekas.
 */
function flow_utskick_is_test_recipient(string $raw): bool
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 80) {
        return false;
    }
    if (preg_match('/^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/', $raw) !== 1) {
        return false;
    }
    $at = strrpos($raw, '@');
    if ($at === false) {
        return false;
    }
    $local = strtolower(substr($raw, 0, $at));
    $domain = strtolower(substr($raw, $at + 1));
    foreach (flow_test_recipients(null) as $own) {
        [$ownLocal, $ownDomain] = explode('@', $own, 2);
        if ($domain !== $ownDomain) {
            continue;
        }
        if ($local === $ownLocal) {
            return true;
        }
        $prefix = $ownLocal . '+';
        if (str_starts_with($local, $prefix) && preg_match('/^[a-z0-9._-]{1,40}$/', substr($local, strlen($prefix))) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Flera tillåtna testadresser, åtskilda med komma, semikolon eller blanksteg.
 * En enda otillåten adress gör hela listan tom, så inget skickas.
 *
 * @return list<string>
 */
function flow_utskick_test_recipients(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    if (preg_match('/[<>"\'()\\\\]/', $raw) === 1) {
        return [];
    }
    $parts = preg_split('/[\s,;]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || $parts === []) {
        return [];
    }
    $out = [];
    foreach ($parts as $part) {
        if (!flow_utskick_is_test_recipient($part)) {
            return [];
        }
        $canon = strtolower(trim($part));
        $out[$canon] = $canon;
    }

    return array_values($out);
}

function flow_utskick_actor(): string
{
    if (function_exists('flow_nyhetsbrev_actor')) {
        return flow_nyhetsbrev_actor();
    }
    $email = function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';

    return $email !== '' ? $email : 'tick';
}

function flow_utskick_email(string $raw): string
{
    if (function_exists('flow_kontakt_email')) {
        return flow_kontakt_email($raw);
    }
    $raw = trim($raw);
    if (function_exists('flow_norm_email')) {
        $raw = flow_norm_email($raw);
    } else {
        $raw = strtolower($raw);
    }
    if (substr_count($raw, '@') !== 1 || preg_match('/\s/u', $raw) === 1) {
        return '';
    }

    return $raw;
}

function flow_utskick_driver_name(PDO $pdo): string
{
    return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

function flow_utskick_put_setting(string $key, string $value): bool
{
    if (!function_exists('flow_store') || !function_exists('flow_settings_put')) {
        return false;
    }
    $pdo = flow_store()->pdo();
    $driver = flow_utskick_driver_name($pdo);

    return flow_settings_put($pdo, $driver, flow_tenant_settings_key($key), $value);
}

/** $customer=true (avregistreringslänk till slutkund): kundens egen webbvärd när serves_web=1. Webhook-adressen anropar utan argument. */
function flow_utskick_public_base(bool $customer = false): string
{
    if (!empty($GLOBALS['FLOW_PUBLIC_BASE']) && is_string($GLOBALS['FLOW_PUBLIC_BASE'])) {
        return rtrim($GLOBALS['FLOW_PUBLIC_BASE'], '/');
    }
    if (!function_exists('flow_public_base_resolved')) {
        require_once __DIR__ . '/public_host.php';
    }
    if ($customer && ($w = flow_tenant_web_base(flow_tenant_param())) !== null) {
        return $w;
    }
    $configured = '';
    if (function_exists('flow_config')) {
        $cfg = flow_config();
        $configured = trim((string) ($cfg['public_base'] ?? $cfg['public_base_url'] ?? ''));
    }
    if ($configured !== '' && preg_match('#^https?://[^\s<>"\']+$#i', $configured) === 1) {
        return rtrim(flow_public_base_resolved($configured), '/');
    }
    // Utan public_base: bara en tillåten Host. Okänd Host ger platshållaren. base_path läggs till.
    $base = flow_public_base_for_host((string) ($_SERVER['HTTP_HOST'] ?? ''), 'https://flowstack.example.test');
    $sub = function_exists('flow_configured_base_path') ? (string) flow_configured_base_path() : '';

    return rtrim($base, '/') . $sub;
}

function flow_utskick_from_email(): string
{
    $email = flow_utskick_email(flow_utskick_setting('utskick_from_email', ''));

    if ($email !== '') {
        return $email;
    }
    // Inget sparat: kunder med mejlvärd <slug>.flowstack.se skickar utskick därifrån (eget avsändarrykte), se flow_mail_customer_flow_host.
    $host = function_exists('flow_mail_customer_flow_host') ? flow_mail_customer_flow_host() : '';

    return $host !== '' ? 'kontakt@' . $host : flow_utskick_default('from_email');
}

/**
 * Standardvärden när kunden inte sparat egna (utskick_from_email, utskick_from_name, utskick_postal). Kundens krok
 * mail_company.utskick_defaults vinner, annars kundens standardbolag (avsändare och namn ur companies).
 */
/** @return list<string> kundens bolag-id (målgrupp och avregistreringssida) */
function flow_utskick_company_ids(): array
{
    return flow_system_mail_company_ids();
}

/** @return array<string, string> kundens bolag: id => etikett */
function flow_utskick_company_labels(): array
{
    return flow_system_mail_company_labels();
}

function flow_utskick_default(string $key): string
{
    $ext = flow_system_mail_ext('utskick_defaults');
    if (is_callable($ext)) {
        return (string) (($ext())[$key] ?? '');
    }
    $identity = flow_system_mail_identity(null);

    return $key === 'from_email' ? $identity['email'] : $identity['name'];
}

function flow_utskick_from_name(): string
{
    $name = trim(flow_utskick_setting('utskick_from_name', ''));

    return $name !== '' ? $name : flow_utskick_default('from_name');
}

function flow_utskick_postal(): string
{
    $line = trim(flow_utskick_setting('utskick_postal', ''));

    return $line !== '' ? $line : flow_utskick_default('postal');
}
