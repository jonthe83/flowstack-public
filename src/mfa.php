<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/flow_only.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/qr.php';
require_once __DIR__ . '/login_settings.php';

/**
 * TOTP (autentiseringsapp) och reservkoder för e-postinloggningen (PR 2 delad värd, docs/multitenant-plan.md fas 3).
 *
 * - MFA är valfritt per kund (tenant_settings.mfa_policy: off standard, admin, all, se src/login_settings.php).
 *   Har kontot bekräftad TOTP, eller omfattas det av kravet, är man inte inne efter lösenordet. Ett väntande steg i sessionen (konto, kund,
 *   fingeravtryck av lösenordshashen, tio minuter) kräver en giltig TOTP-kod eller reservkod. Ingen kaka och ingen
 *   bindning till kunden förrän koden är godkänd. Saknar kontot MFA men omfattas av kravet tvingas registreringen (QR + nyckel + en kod).
 *   Saknar kontot TOTP och omfattas inte loggas man in direkt efter lösenordet (samma kakväg), även utan ext-sodium.
 * - Samma registrering finns i Inställningar, och i en pågående session tvingas den av flow_mfa_session_gate när kundens nivå kräver MFA.
 * - Hemligheten sparas bara krypterad (libsodium secretbox, delnyckel ur huvudnyckeln för tenant_secrets, bunden till kund
 *   och konto). Utan ext-sodium eller nyckel går MFA inte att använda: konton som har eller kräver MFA kan då inte logga in (stängt).
 * - Reservkoder: tio, engångs, bara HMAC (nyckel utanför databasen) sparas, visas en gång. Ny registrering ger nya koder.
 * - RFC 6238: SHA-1, 30 s, 6 siffror, ±1 steg. Ett använt steg godtas inte igen. IP-spärren och en spärr per konto.
 * - MFA återställs aldrig via e-post. Lösenordsåterställningen rör inte MFA. Ny app eller nya koder: Inställningar. Inga hemligheter, koder eller adresser i loggen. SQL ligger i src/users/MfaRepository.php.
 */

const FLOW_MFA_TTL = 600;
const FLOW_MFA_SESSION_FAILS = 5;
const FLOW_MFA_ACCOUNT_FREE = 5;
const FLOW_MFA_BACKUP_COUNT = 10;
const FLOW_MFA_PERIOD = 30;
const FLOW_MFA_GENERIC = 'Fel kod.';
const FLOW_MFA_BUSY = 'Tvåstegsverifieringen går inte att använda just nu. Försök igen senare.';
const FLOW_MFA_EXPIRED = 'Inloggningen har gått ut. Logga in igen.';
const FLOW_MFA_SESSION_KEY = 'flow_mfa';
const FLOW_MFA_ENROLL_KEY = 'flow_mfa_enroll';
/** Hur länge en väntande hemlighet återanvänds vid tvingad registrering (sekunder). */
const FLOW_MFA_PENDING_FRESH = 86400;

function flow_mfa_repo(): ?FlowMfaRepository
{
    $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    require_once __DIR__ . '/users/MfaRepository.php';
    $repo = new FlowMfaRepository($pdo);
    $memo = flow_pdo_cache('mfa_ready');
    if (!isset($memo[$pdo])) {
        $ok = $repo->ready();
        if (!$ok && !flow_pdo_tx_busy($pdo) && function_exists('flow_auth_sql_wanted') && flow_auth_sql_wanted()) {
            try {
                flow_ensure_auth_totp($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
            } catch (Throwable $e) {
                error_log('auth: MFA-tabellerna kunde inte skapas: ' . get_class($e));
            }
            $ok = $repo->ready();
        }
        $memo[$pdo] = $ok;
    }

    return $memo[$pdo] ? $repo : null;
}

/**
 * Delnyckel för MFA ur huvudnyckeln (samma fil som tenant_secrets, utanför webbroten). Null utan ext-sodium eller nyckel.
 * En ny huvudnyckel skapas bara på samma villkor som flow_secret_put: tenant_secrets har inga rader.
 */
function flow_mfa_key(string $purpose): ?string
{
    if (!function_exists('sodium_crypto_secretbox')) {
        return null;
    }
    require_once __DIR__ . '/tenant_secrets.php';
    $master = flow_secret_master_key_read();
    if ($master === null) {
        try {
            $probe = flow_secret_probe();
            if ($probe['sql'] && !$probe['has_rows'] && !$probe['master_key_exists']) {
                $master = flow_secret_master_key(true);
            }
        } catch (Throwable) {
            $master = null;
        }
    }

    return $master === null ? null : hash_hmac('sha256', 'flowstack-mfa-v1|' . $purpose, $master, true);
}

/** Krypterad hemlighet, bunden till kund och konto. Null när krypteringen inte går (stängt: aldrig klartext). */
function flow_mfa_seal(int $tenant, int $userId, string $secret, ?int $created = null): ?string
{
    $key = flow_mfa_key('totp');
    if ($key === null) {
        return null;
    }
    // 'c' = skapelsetid (unix) i kuvertet, så ingen kolumn behövs; äldre kuvert saknar den.
    $plain = (string) json_encode(['t' => $tenant, 'u' => $userId, 's' => base64_encode($secret), 'c' => $created ?? flow_auth_now()]);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $out = 'v1.' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    sodium_memzero($plain);

    return $out;
}

function flow_mfa_unseal(string $sealed, int $tenant, int $userId, ?int &$created = null): ?string
{
    $created = null;
    if (!str_starts_with($sealed, 'v1.')) {
        return null;
    }
    $key = flow_mfa_key('totp');
    $raw = base64_decode(substr($sealed, 3), true);
    if ($key === null || !is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
    if (!is_string($plain)) {
        return null;
    }
    $env = json_decode($plain, true);
    sodium_memzero($plain);
    // En rad som kopierats till ett annat konto eller en annan kund avvisas.
    if (!is_array($env) || ($env['t'] ?? null) !== $tenant || ($env['u'] ?? null) !== $userId) {
        return null;
    }
    $secret = base64_decode((string) ($env['s'] ?? ''), true);
    $created = isset($env['c']) && is_int($env['c']) ? $env['c'] : null;

    return is_string($secret) && $secret !== '' ? $secret : null;
}

/** RFC 4648 base32 utan utfyllnad (det autentiseringsappar läser). */
function flow_totp_base32(string $bytes): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    }

    return $out;
}

/** RFC 6238 / RFC 4226: HMAC-SHA1, sex siffror. */
function flow_totp_code(string $secret, int $step): string
{
    $h = hash_hmac('sha1', pack('J', $step), $secret, true);
    $o = ord($h[19]) & 0x0F;
    $bin = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);

    return str_pad((string) ($bin % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Tidssteget som koden hör till (±1 steg), och som är senare än $lastStep. Null när koden inte stämmer. */
function flow_totp_find_step(string $secret, string $code, int $now, ?int $lastStep): ?int
{
    if (preg_match('/\A\d{6}\z/', $code) !== 1) {
        return null;
    }
    $t = intdiv($now, FLOW_MFA_PERIOD);
    $hit = null;
    foreach ([$t - 1, $t, $t + 1] as $step) {
        // Alla tre jämförs, så svarstiden inte visar vilket steg som träffade.
        if (hash_equals(flow_totp_code($secret, $step), $code) && ($lastStep === null || $step > $lastStep) && $hit === null) {
            $hit = $step;
        }
    }

    return $hit;
}

/** Reservkoden utan bindestreck och mellanslag, gemener. */
function flow_mfa_backup_normalize(string $code): string
{
    return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $code));
}

/** HMAC av reservkoden med en nyckel utanför databasen. Null när nyckeln saknas. */
function flow_mfa_backup_hash(int $tenant, int $userId, string $normalized): ?string
{
    $key = flow_mfa_key('backup');

    return $key === null ? null : hash_hmac('sha256', $tenant . '|' . $userId . '|' . $normalized, $key);
}

/** @return list<string> Tio slumpade koder, xxxxx-xxxxx (cirka 49 bitar var). */
function flow_mfa_backup_generate(): array
{
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    while (count($codes) < FLOW_MFA_BACKUP_COUNT) {
        $c = '';
        for ($i = 0; $i < 10; $i++) {
            $c .= $alpha[random_int(0, strlen($alpha) - 1)];
        }
        $codes[$c] = substr($c, 0, 5) . '-' . substr($c, 5);
    }

    return array_values($codes);
}

/** Utfärdaren i appen är märkets namn (flow_brand(), samma uppslag som UI:t). Bara en ny uppsättning ser URI:n; redan uppsatta appar rörs inte. */
function flow_mfa_otpauth(string $base32, string $email): string
{
    $build = static function (string $name) use ($base32, $email): array {
        $issuer = rawurlencode($name);
        $tail = '?secret=' . $base32 . '&issuer=' . $issuer . '&algorithm=SHA1&digits=6&period=30';

        return ['otpauth://totp/' . $issuer . ':' . rawurlencode($email) . $tail, 'otpauth://totp/' . $issuer . $tail];
    };
    [$uri, $short] = $build(function_exists('flow_brand') ? flow_brand()['name'] : 'Flowstack');

    // QR-kodaren rymmer 213 byte: en mycket lång adress utelämnas i etiketten, och ett mycket långt märkesnamn ger Flowstack.
    if ($email !== '' && strlen($uri) <= 213) {
        return $uri;
    }

    return strlen($short) <= 213 ? $short : $build('Flowstack')[1];
}

/** @return array<string, mixed>|null Kontot med TOTP-läget. */
function flow_mfa_account(int $tenant, int $userId): ?array
{
    $repo = flow_mfa_repo();
    try {
        return $repo?->account($tenant, $userId);
    } catch (Throwable $e) {
        error_log('auth: MFA-kontot kunde inte läsas: ' . get_class($e));

        return null;
    }
}

/**
 * Sessionen äger en väntande hemlighet: sessionen har bara SHA-256 av hemligheten och kontot. Inställningar (flow_mfa_pending_secret,
 * mfa_start/mfa_confirm) visar och bekräftar bara en hemlighet som den egna sessionen äger; en annan session ser den inte och skapar
 * en egen som ersätter den. Undantag: tvingad registrering (flow_mfa_pending_reusable) återanvänder en färsk väntande hemlighet
 * oavsett vilken session som skapade den, och sessionen blir då ägare.
 */
function flow_mfa_enroll_owned(array $account, string $secret): bool
{
    $own = isset($_SESSION) && is_array($_SESSION) ? ($_SESSION[FLOW_MFA_ENROLL_KEY] ?? null) : null;

    return is_array($own) && ($own['k'] ?? '') === (int) $account['tenant_id'] . ':' . (int) $account['id']
        && is_string($own['h'] ?? null) && hash_equals($own['h'], hash('sha256', $secret));
}

/** Ny väntande hemlighet (ersätter en tidigare). Base32 för visning, eller null när krypteringen inte går. */
function flow_mfa_new_pending(array $account): ?string
{
    $secret = random_bytes(20);
    $sealed = flow_mfa_seal((int) $account['tenant_id'], (int) $account['id'], $secret);
    $repo = flow_mfa_repo();
    try {
        if ($sealed === null || $repo === null || !$repo->setPending((int) $account['tenant_id'], (int) $account['id'], $sealed)) {
            return null;
        }
    } catch (Throwable $e) {
        error_log('auth: MFA-registreringen kunde inte sparas: ' . get_class($e));

        return null;
    }
    flow_mfa_session_put(FLOW_MFA_ENROLL_KEY, ['k' => (int) $account['tenant_id'] . ':' . (int) $account['id'], 'h' => hash('sha256', $secret)]);

    return flow_totp_base32($secret);
}

/** Den väntande hemligheten (base32) när den finns, går att läsa och skapades av den här sessionen, annars null. */
function flow_mfa_pending_secret(array $account): ?string
{
    $pending = (string) ($account['totp_pending'] ?? '');
    $secret = $pending !== '' ? flow_mfa_unseal($pending, (int) $account['tenant_id'], (int) $account['id']) : null;

    return $secret === null || !flow_mfa_enroll_owned($account, $secret) ? null : flow_totp_base32($secret);
}

/**
 * Tvingad registrering (inloggningens enroll, sessionsgrinden): återanvänd kontots väntande hemlighet så länge den är färsk (högst 24 h,
 * kuvert utan skapelsetid räknas som inaktuella), går att läsa och hör till samma kund och konto. Då äger den här sessionen den (så att
 * flow_mfa_confirm fungerar) och en halvfärdig uppsättning låser aldrig ute kontot. Säkerhetsavvägning: sessionsägandet hindrar att en
 * annan session bekräftar en hemlighet den inte sett, men här har sessionen just bevisat kontot (rätt lösenord / inloggad) och
 * hemligheten är krypterad och bunden till kund+konto. Inställningar (mfa_start) använder flow_mfa_new_pending och startar alltid om.
 */
function flow_mfa_pending_reusable(array $account, ?int $now = null): ?string
{
    $now = $now ?? flow_auth_now();
    $pending = (string) ($account['totp_pending'] ?? '');
    $created = null;
    $secret = $pending !== '' ? flow_mfa_unseal($pending, (int) $account['tenant_id'], (int) $account['id'], $created) : null;
    // Inaktuell: för gammal, eller skapad i framtiden (mer än 5 min fel klocka tolereras).
    // Kuvert utan skapelsetid (äldre rader) räknas som inaktuella: de får ingen tidsgräns annars (Opus).
    if ($secret === null || $created === null || $now - $created > FLOW_MFA_PENDING_FRESH || $created - $now > 300) {
        return null;
    }
    flow_mfa_session_put(FLOW_MFA_ENROLL_KEY, ['k' => (int) $account['tenant_id'] . ':' . (int) $account['id'], 'h' => hash('sha256', $secret)]);

    return flow_totp_base32($secret);
}

/** Spärrnyckeln för kontot (TOTP-steget). Bara en kort HMAC. */
function flow_mfa_throttle_key(array $account): string
{
    return flow_pwlogin_key('mf', (int) $account['tenant_id'] . ':' . (int) $account['id']);
}

/**
 * Väntetiden när IP:n eller kontot är spärrat, annars null. Kontot räknas i förväg (samma lås som kontrollen);
 * $acctUntil får kontots until och anroparen ångrar med flow_pwlogin_soft_untake när koden inte prövades.
 *
 * @return array{ok:bool,error:?string,until:int}|null
 */
function flow_mfa_throttled(array $account, string $ip, int $now, ?int &$acctUntil = null): ?array
{
    $ipState = flow_auth_throttle_state($ip, $now);
    if (flow_auth_throttle_unavailable()) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BUSY, 'until' => $now + 1];
    }
    $ipWait = (int) $ipState['wait'];
    if ($ipWait > 0) {
        return ['ok' => false, 'error' => flow_pwlogin_wait_text($ipWait), 'until' => $now + $ipWait];
    }
    $take = flow_pwlogin_soft_take(flow_mfa_throttle_key($account), FLOW_MFA_ACCOUNT_FREE, $now);
    if (flow_auth_throttle_unavailable()) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BUSY, 'until' => $now + 1];
    }
    if (!$take['taken']) {
        return ['ok' => false, 'error' => flow_pwlogin_wait_text($take['wait']), 'until' => $now + $take['wait']];
    }
    $acctUntil = $take['until'];

    return null;
}

/** @return array{ok:bool,error:string,until:int} Kontot är redan räknat av flow_mfa_throttled. */
function flow_mfa_fail(string $ip, int $now, int $acctUntil): array
{
    $a = flow_auth_throttle_fail($ip, $now);

    return ['ok' => false, 'error' => FLOW_MFA_GENERIC, 'until' => max((int) $a['until'], $acctUntil)];
}

/**
 * Inloggningssteget för ett konto med MFA: TOTP-kod eller reservkod. Generiskt fel, spärr per IP och per konto.
 *
 * @return array{ok:bool,error:?string,until:int,via?:string}
 */
function flow_mfa_verify(array $account, string $code, ?string $ip = null, ?int $now = null): array
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    if (($account['totp_confirmed_at'] ?? null) === null) {
        return ['ok' => false, 'error' => FLOW_MFA_GENERIC, 'until' => 0];
    }
    $acctUntil = null;
    $blocked = flow_mfa_throttled($account, $ip, $now, $acctUntil);
    if ($blocked !== null) {
        return $blocked;
    }
    $counted = false;
    try {
        $res = flow_mfa_verify_counted($account, $code, $ip, $now, (int) $acctUntil, $counted);
    } finally {
        if (!$counted) {
            flow_pwlogin_soft_untake(flow_mfa_throttle_key($account), $now);
        }
    }

    return $res;
}

/** Själva kodkontrollen. $counted sätts när ett fel räknats (kontot är då redan räknat i förväg). */
function flow_mfa_verify_counted(array $account, string $code, string $ip, int $now, int $acctUntil, bool &$counted): array
{
    $tenant = (int) $account['tenant_id'];
    $uid = (int) $account['id'];
    $code = trim($code);
    $repo = flow_mfa_repo();
    if ($repo === null) {
        return ['ok' => false, 'error' => FLOW_MFA_BUSY, 'until' => $now + 1];
    }
    $ok = false;
    $via = 'totp';
    try {
        if (preg_match('/\A\d{3} ?\d{3}\z/', $code) === 1) {
            $secret = flow_mfa_unseal((string) $account['totp_secret'], $tenant, $uid);
            if ($secret === null) {
                return ['ok' => false, 'error' => FLOW_MFA_BUSY, 'until' => $now + 1];
            }
            $step = flow_totp_find_step($secret, str_replace(' ', '', $code), $now, $account['totp_last_step'] ?? null);
            $ok = $step !== null && $repo->useStep($tenant, $uid, $step);
        } else {
            $via = 'backup';
            $norm = flow_mfa_backup_normalize($code);
            $hash = strlen($norm) === 10 ? flow_mfa_backup_hash($tenant, $uid, $norm) : null;
            $ok = $hash !== null && $repo->useBackup($tenant, $uid, $hash, flow_pwlogin_sql_time($now));
        }
    } catch (Throwable $e) {
        error_log('auth: MFA-koden kunde inte kontrolleras: ' . get_class($e));

        return ['ok' => false, 'error' => FLOW_MFA_BUSY, 'until' => $now + 1];
    }
    if (!$ok) {
        $counted = true;

        return flow_mfa_fail($ip, $now, $acctUntil);
    }
    $counted = true; // rätt kod: raden nollställs nedan
    flow_auth_throttle_reset($ip, $now);
    flow_auth_throttle_reset(flow_mfa_throttle_key($account), $now);

    return ['ok' => true, 'error' => null, 'until' => 0, 'via' => $via];
}

/**
 * Bekräftar registreringen med en kod från appen. Den väntande hemligheten blir kontots och tio nya reservkoder
 * skapas (gamla slutar gälla). $replace: Inställningar får byta en befintlig app; inloggningen på flow får inte.
 *
 * @return array{ok:bool,error:?string,until:int,codes?:list<string>}
 */
function flow_mfa_confirm(array $account, string $code, bool $replace, ?string $ip = null, ?int $now = null): array
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    $acctUntil = null;
    $blocked = flow_mfa_throttled($account, $ip, $now, $acctUntil);
    if ($blocked !== null) {
        return $blocked;
    }
    $counted = false;
    try {
        $res = flow_mfa_confirm_counted($account, $code, $replace, $ip, $now, (int) $acctUntil, $counted);
    } finally {
        if (!$counted) {
            flow_pwlogin_soft_untake(flow_mfa_throttle_key($account), $now);
        }
    }

    return $res;
}

/** Själva bekräftelsen. $counted sätts när ett fel räknats eller koden var rätt. */
function flow_mfa_confirm_counted(array $account, string $code, bool $replace, string $ip, int $now, int $acctUntil, bool &$counted): array
{
    $tenant = (int) $account['tenant_id'];
    $uid = (int) $account['id'];
    $sealed = (string) ($account['totp_pending'] ?? '');
    $secret = $sealed !== '' ? flow_mfa_unseal($sealed, $tenant, $uid) : null;
    if ($secret === null) {
        return ['ok' => false, 'error' => FLOW_MFA_BUSY, 'until' => $now + 1];
    }
    if (!flow_mfa_enroll_owned($account, $secret)) {
        return ['ok' => false, 'error' => flow_copy('Registreringen har ändrats under tiden. Börja om.', 'Inställningen har ändrats under tiden. Börja om.'), 'until' => 0];
    }
    $step = flow_totp_find_step($secret, str_replace(' ', '', trim($code)), $now, null);
    if ($step === null) {
        $counted = true;

        return flow_mfa_fail($ip, $now, $acctUntil);
    }
    $codes = flow_mfa_backup_generate();
    $hashes = [];
    foreach ($codes as $c) {
        $h = flow_mfa_backup_hash($tenant, $uid, flow_mfa_backup_normalize($c));
        if ($h === null) {
            return ['ok' => false, 'error' => FLOW_MFA_BUSY, 'until' => $now + 1];
        }
        $hashes[] = $h;
    }
    $repo = flow_mfa_repo();
    try {
        $done = $repo !== null && $repo->confirm($tenant, $uid, $sealed, $step, $hashes, flow_pwlogin_sql_time($now), $replace);
    } catch (Throwable $e) {
        error_log('auth: MFA-registreringen kunde inte sparas: ' . get_class($e));
        $done = false;
    }
    if (!$done) {
        return ['ok' => false, 'error' => flow_copy('Registreringen har ändrats under tiden. Börja om.', 'Inställningen har ändrats under tiden. Börja om.'), 'until' => 0];
    }
    $counted = true;
    flow_mfa_session_put(FLOW_MFA_ENROLL_KEY, null);
    flow_auth_throttle_reset($ip, $now);
    flow_auth_throttle_reset(flow_mfa_throttle_key($account), $now);

    return ['ok' => true, 'error' => null, 'until' => 0, 'codes' => $codes];
}

// ---- Väntande inloggning i sessionen (bara konto, kund och fingeravtryck; inga hemligheter) ----

function flow_mfa_session_write(?array $pending): void
{
    flow_mfa_session_put(FLOW_MFA_SESSION_KEY, $pending);
}

function flow_mfa_session_put(string $key, ?array $value): void
{
    $write = static function () use ($key, $value): void {
        if ($value === null) {
            unset($_SESSION[$key]);
        } else {
            $_SESSION[$key] = $value;
        }
    };
    if (function_exists('flow_session_write_once') && flow_session_write_once($write)) {
        return;
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        $write();
    }
}

/** Det väntande steget när det finns, gäller den här värden och inte har gått ut. Ett utgånget steg tas bort. */
function flow_mfa_pending(?int $now = null): ?array
{
    $p = isset($_SESSION) && is_array($_SESSION) ? ($_SESSION[FLOW_MFA_SESSION_KEY] ?? null) : null;
    if (!is_array($p)) {
        return null;
    }
    $now = $now ?? flow_auth_now();
    if ((int) ($p['exp'] ?? 0) < $now || ($p['host'] ?? '') !== flow_login_host() || (int) ($p['fails'] ?? 0) >= FLOW_MFA_SESSION_FAILS
        || (int) ($p['u'] ?? 0) < 1 || (int) ($p['t'] ?? 0) < 1 || !is_string($p['p'] ?? null)) {
        flow_mfa_session_write(null);

        return null;
    }

    return $p;
}

/** Kontot för det väntande steget. Null om lösenordet har bytts sedan (t.ex. återställt): då börjar man om. */
function flow_mfa_pending_account(array $pending): ?array
{
    $acct = flow_mfa_account((int) $pending['t'], (int) $pending['u']);
    if ($acct === null || $acct['password_hash'] === '' || !hash_equals((string) $pending['p'], hash('sha256', $acct['password_hash']))) {
        return null;
    }

    return $acct;
}

/**
 * Efter rätt lösenord. Ingen kaka och ingen bindning till kunden här.
 * - 'pending': ett väntande steg (TOTP, eller tvingad registrering) skapades i sessionen. Saknar kontot MFA skapas en väntande
 *   hemlighet för den här sessionen, eller så återanvänds kontots färska (<24 h) väntande hemlighet även om en annan session skapade
 *   den (flow_mfa_pending_reusable), så att en halvfärdig registrering inte låser ute kontot.
 * - 'none': kontot saknar bekräftad TOTP och omfattas inte av kundens krav. Anroparen loggar in direkt (flow_mfa_login_direct).
 * - 'busy': MFA behövs men går inte att använda (ingen ext-sodium eller nyckel, konto utan lösenord): stängt.
 *
 * @param array<string, mixed> $row
 * @return 'pending'|'none'|'busy'
 */
function flow_mfa_begin(array $row, ?int $now = null, bool $villkor = false): string
{
    $now = $now ?? flow_auth_now();
    $acct = flow_mfa_account((int) ($row['tenant_id'] ?? 0), (int) ($row['id'] ?? 0));
    if ($acct === null || $acct['password_hash'] === '') {
        return 'busy';
    }
    if ($acct['totp_confirmed_at'] === null && !flow_mfa_required($acct)) {
        return 'none';
    }
    if (flow_mfa_key('totp') === null) {
        return 'busy';
    }
    if ($acct['totp_confirmed_at'] === null && flow_mfa_pending_reusable($acct) === null && flow_mfa_new_pending($acct) === null) {
        return 'busy';
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    flow_mfa_session_write([
        'u' => $acct['id'],
        't' => $acct['tenant_id'],
        'p' => hash('sha256', $acct['password_hash']),
        'exp' => $now + FLOW_MFA_TTL,
        'host' => flow_login_host(),
        'next' => flow_auth_next(),
        'fails' => 0,
        'villkor' => $villkor ? 1 : 0, // bara lösenordsformuläret med bock (CLA-157); beviset skrivs när inloggningen slutförs
    ]);

    return 'pending';
}

/**
 * Inloggning utan TOTP-steg ('none' från flow_mfa_begin): samma kakväg som efter godkänd MFA.
 * Returnerar sidan att gå till, eller null när inloggningen inte kunde slutföras.
 *
 * @param array<string, mixed> $row
 */
function flow_mfa_login_direct(array $row): ?string
{
    $acct = flow_mfa_account((int) ($row['tenant_id'] ?? 0), (int) ($row['id'] ?? 0));
    if ($acct === null || $acct['password_hash'] === '') {
        return null;
    }
    $next = flow_auth_next();

    return flow_pwlogin_complete($acct) ? ($GLOBALS['_FLOW_HANDOFF_URL'] ?? ($next !== '' ? $next : flow_url(''))) : null;
}

/** Inloggningsrutan för MFA-steget. $mode: verify, enroll eller codes. */
function flow_mfa_html(string $mode, ?string $error = null, string $base32 = '', string $email = '', array $codes = [], string $next = '', bool $session = false): string
{
    if (!function_exists('flow_error_html')) {
        require_once __DIR__ . '/layout.php';
    }
    if (!function_exists('flow_login_head')) {
        require_once __DIR__ . '/password_login.php';
    }
    $titles = ['codes' => 'Spara reservkoderna', 'enroll' => 'Tvåstegsverifiering'];
    $h = '<div class="login-box"><div class="card-text">' . flow_login_head($titles[$mode] ?? 'Bekräfta inloggningen') . flow_error_html($error);
    $base = e(flow_url('index.php'));
    if ($mode === 'codes') {
        $h .= '<p>Tvåstegsverifieringen är på. Spara reservkoderna nu, de visas bara den här gången. Varje kod fungerar en gång om du inte har telefonen.</p><ul class="mfa-codes">';
        foreach ($codes as $c) {
            $h .= '<li><code>' . e($c) . '</code></li>';
        }

        return $h . '</ul><p><a class="btn btn-primary" href="' . e($next !== '' ? $next : flow_url('')) . '">Fortsätt</a></p></div></div>';
    }
    // $session: tvingad registrering i en pågående session (flow_mfa_session_gate). Samma sida, egen åtgärd, utloggning i stället för Avbryt.
    $form = '<form method="post" action="' . $base . ($session ? '' : '?login=mfa') . '" autocomplete="off">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . ($session ? 'mfa_session_enroll' : ($mode === 'enroll' ? 'mfa_enroll' : 'mfa_verify')) . '">'
        . '<label class="login-label" for="code">' . ($mode === 'enroll' ? 'Kod från appen' : 'Kod från autentiseringsappen eller en reservkod') . '</label>'
        . '<input id="code" type="text" name="code" inputmode="' . ($mode === 'enroll' ? 'numeric' : 'text') . '" autocomplete="one-time-code" maxlength="20" required autofocus>'
        . '<button type="submit">' . ($mode === 'enroll' ? 'Bekräfta' : 'Logga in') . '</button></form>';
    if ($mode === 'enroll') {
        $h .= '<p>Tvåstegsverifiering krävs. Skanna koden med en autentiseringsapp (till exempel Microsoft Authenticator eller Google Authenticator) och skriv in den sexsiffriga koden.</p>'
            . '<div class="mfa-qr">' . flow_qr_svg(flow_mfa_otpauth($base32, $email)) . '</div>'
            . '<p class="ink-muted">Går det inte att skanna, ange nyckeln: <code>' . e(trim(chunk_split($base32, 4, ' '))) . '</code></p>';
    }

    if ($session) {
        return $h . $form . '<form method="post" action="' . $base . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="logout"><button type="submit" class="btn-link">Logga ut</button></form></div></div>';
    }

    return $h . $form . '<p><a href="' . $base . '?login=avbryt">Avbryt</a></p></div></div>';
}

/**
 * MFA-steget i grinden på en värd med e-postinloggning. Avslutar förfrågan när ett väntande steg hanteras.
 * Anropas av flow_pwlogin_gate efter CSRF-kontrollen.
 */
function flow_mfa_gate(string $post, array $pending): never
{
    $acct = flow_mfa_pending_account($pending);
    if ($acct === null) {
        flow_mfa_session_write(null);
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => FLOW_MFA_EXPIRED], 401);
        }
        http_response_code(401);
        flow_pwlogin_render('login', FLOW_MFA_EXPIRED);
        exit;
    }
    $mode = $acct['totp_confirmed_at'] !== null ? 'verify' : 'enroll';
    $error = null;
    $status = 200;
    if (($post === 'mfa_verify' && $mode === 'verify') || ($post === 'mfa_enroll' && $mode === 'enroll')) {
        $code = (string) ($_POST['code'] ?? '');
        $res = $mode === 'verify' ? flow_mfa_verify($acct, $code) : flow_mfa_confirm($acct, $code, false);
        if (!empty($res['ok'])) {
            flow_mfa_session_write(null);
            $next = (string) ($pending['next'] ?? '');
            if (flow_pwlogin_complete($acct, true)) { // koden är godkänd: kakan får MFA-märket
                if (!empty($pending['villkor'])) {
                    require_once __DIR__ . '/villkor.php';
                    flow_villkor_record($acct);
                }
                $next = (string) ($GLOBALS['_FLOW_HANDOFF_URL'] ?? $next); // överlämning till kundens egen värd (src/host_handoff.php)
                if (flow_wants_json()) {
                    flow_json(['ok' => true] + ($mode === 'enroll' ? ['backup_codes' => $res['codes'] ?? []] : []) + (isset($GLOBALS['_FLOW_HANDOFF_URL']) ? ['redirect' => $next] : []));
                }
                if ($mode === 'enroll') {
                    // Reservkoderna visas här en gång. Kakan är satt: «Fortsätt» går in i appen.
                    flow_pwlogin_render('login', null, null, 0, '', flow_mfa_html('codes', null, '', '', $res['codes'] ?? [], $next));
                    exit;
                }
                flow_login_redirect_after_post($next);
            }
            $error = FLOW_PWLOGIN_BUSY;
        } else {
            $error = (string) $res['error'];
            if ($error === FLOW_MFA_GENERIC) {
                $pending['fails'] = (int) ($pending['fails'] ?? 0) + 1;
                flow_mfa_session_write($pending['fails'] >= FLOW_MFA_SESSION_FAILS ? null : $pending);
                if ($pending['fails'] >= FLOW_MFA_SESSION_FAILS) {
                    $error = 'För många fel koder. Logga in igen.';
                }
            }
        }
        $status = 401;
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => $error, 'mfa' => $mode], 401);
        }
        if (($pending['fails'] ?? 0) >= FLOW_MFA_SESSION_FAILS) {
            http_response_code(401);
            flow_pwlogin_render('login', $error);
            exit;
        }
    } elseif (flow_wants_json()) {
        flow_json(['ok' => false, 'error' => 'Ange koden från autentiseringsappen.', 'mfa' => $mode], 401);
    }
    $base32 = '';
    if ($mode === 'enroll') {
        $acct = flow_mfa_account((int) $acct['tenant_id'], (int) $acct['id']) ?? $acct;
        $base32 = flow_mfa_pending_reusable($acct) ?? (string) flow_mfa_new_pending($acct);
        if ($base32 === '') {
            flow_mfa_session_write(null);
            http_response_code(503);
            flow_pwlogin_render('login', FLOW_MFA_BUSY);
            exit;
        }
    }
    http_response_code($status);
    flow_pwlogin_render('login', null, null, 0, '', flow_mfa_html($mode, $error, $base32, $acct['login_email']));
    exit;
}

const FLOW_MFA_SESSION_JSON = 'Tvåstegsverifiering krävs. Öppna Flowstack i webbläsaren och registrera en autentiseringsapp först.';
const FLOW_MFA_SESSION_EMAIL = 'Tvåstegsverifiering krävs för alla i den här kunden. Logga ut och logga in med e-post och lösenord.';

/**
 * Stoppar en redan inloggad session (även en flyttad före detta kodsession) tills kontot har bekräftad TOTP, när kundens nivå kräver MFA
 * för kontot. Anropas av flow_gate efter lyckad kakkontroll. Kunden och kontot kommer från kakan (aldrig från förfrågan).
 * - Kontot har eller omfattas inte av kravet: ingenting händer (en SELECT när nivån är av).
 * - Kontot saknar bekräftad TOTP: samma registrering som vid inloggning (QR, nyckel, kod, reservkoder). Allt utom registreringen och
 *   utloggningen (som hanteras före grinden) stoppas: json/ajax får 403 med text, övrigt registreringssidan. Ingen utloggning sker.
 * - Session utan e-postkonto (gammal delad kod) kan inte registrera TOTP: under nivån «alla» stoppas den med en uppmaning att logga in med e-post.
 * - Fel i databasen eller MFA-tabellerna släpper igenom sessionen (kravet stängde redan inloggningen). Går TOTP inte att registrera (ingen
 *   krypteringsnyckel) svarar spärren 503.
 */
function flow_mfa_session_gate(): void
{
    $fp = function_exists('flow_auth_user_fingerprint') ? flow_auth_user_fingerprint() : null;
    if ($fp === null || (function_exists('flow_auth_cookie_via_demo') && flow_auth_cookie_via_demo())) {
        return;
    }
    $tenant = flow_auth_tenant_id();
    $policy = flow_mfa_policy($tenant);
    if ($policy === 'off') {
        return;
    }
    // Infrastrukturfel (ingen databas, tabellerna går inte att läsa) stoppar inte en redan inloggad session: kravet prövades vid inloggningen
    // (stängt där) och prövas igen vid nästa sidvisning.
    $repo = flow_pwlogin_repo();
    if ($repo === null) {
        return;
    }
    $login = null;
    try {
        $login = $repo->accountByFingerprint($tenant, $fp);
    } catch (Throwable $e) {
        error_log('auth: MFA-grinden kunde inte läsa kontot: ' . get_class($e));

        return;
    }
    if (!is_array($login) || $login['login_email'] === '' || !$login['has_password']) {
        // Gammal delad kod utan e-postkonto: kan inte registrera TOTP och är inte admin, så bara nivån «alla» stoppar den.
        if ($policy === 'all') {
            flow_mfa_session_block(403, flow_copy(FLOW_MFA_SESSION_EMAIL, 'Tvåstegsverifiering krävs för alla i ditt företag. Logga ut och logga in med e-post och lösenord.'));
        }

        return;
    }
    $acct = flow_mfa_account($tenant, (int) $login['id']);
    if ($acct === null) {
        return;
    }
    if ($acct['totp_confirmed_at'] !== null || !flow_mfa_required($acct)) {
        return;
    }
    if (flow_mfa_key('totp') === null) {
        flow_mfa_session_block(503, FLOW_MFA_BUSY);
    }
    $error = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'mfa_session_enroll') {
        if (!flow_csrf_ok()) {
            $error = 'Ogiltig session. Ladda om sidan.';
        } else {
            $res = flow_mfa_confirm($acct, (string) ($_POST['code'] ?? ''), false);
            if (!empty($res['ok'])) {
                if (flow_wants_json()) {
                    flow_json(['ok' => true, 'backup_codes' => $res['codes'] ?? []]);
                }
                flow_mfa_session_block(200, null, flow_mfa_html('codes', null, '', '', $res['codes'] ?? [], flow_url('')));
            }
            $error = (string) $res['error'];
        }
    }
    $acct = flow_mfa_account($tenant, (int) $acct['id']) ?? $acct;
    $base32 = flow_mfa_pending_reusable($acct) ?? (string) flow_mfa_new_pending($acct);
    if ($base32 === '') {
        flow_mfa_session_block(503, FLOW_MFA_BUSY);
    }
    $isGet = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
    flow_mfa_session_block($isGet && $error === null ? 200 : 403, null, flow_mfa_html('enroll', $error, $base32, $acct['login_email'], [], '', true));
}

/** Avslutar förfrågan med MFA-spärren: json 403/503 med text, annars sidan ($body) eller meddelandet i inloggningsrutan. Aldrig kunddata. */
function flow_mfa_session_block(int $status, ?string $message = null, string $body = ''): never
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') { // tester: ingen exit, svaret läses ur GLOBALS
        $GLOBALS['_FLOW_MFA_SESSION_BLOCK'] = ['status' => flow_wants_json() ? ($status === 503 ? 503 : 403) : $status, 'json' => flow_wants_json(), 'message' => $message ?? FLOW_MFA_SESSION_JSON, 'body' => $body];
        throw new RuntimeException('mfa: sessionen stoppad (' . $status . ')');
    }
    if (flow_wants_json()) {
        flow_json(['ok' => false, 'mfa' => 'enroll', 'error' => $message ?? FLOW_MFA_SESSION_JSON], $status === 503 ? 503 : 403);
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($body === '') {
        $body = '<div class="login-box"><div class="card-text">' . flow_login_head('Tvåstegsverifiering') . '<p>' . e((string) $message) . '</p>'
            . '<form method="post" action="' . e(flow_url('index.php')) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="logout"><button type="submit">Logga ut</button></form></div></div>';
    }
    flow_pwlogin_render('login', null, null, 0, '', $body);
    exit;
}

// ---- Inställningar ----

/**
 * @param array<string, mixed> $post
 */
function flow_mfa_settings_action(array $post, bool $csrfOk): string
{
    if (!$csrfOk) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    $current = flow_pwlogin_current_account();
    if ($current === null || empty($current['has_password'])) {
        return flow_copy('MFA kan bara sättas upp när du är inloggad med e-post och lösenord.', 'Tvåstegsverifiering kan bara sättas upp när du är inloggad med e-post och lösenord.');
    }
    $acct = flow_mfa_account(flow_auth_tenant_id(), (int) $current['id']);
    if ($acct === null) {
        return FLOW_MFA_BUSY;
    }
    $action = (string) ($post['action'] ?? '');
    if ($action === 'installningar.mfa_start') {
        return flow_mfa_new_pending($acct) !== null
            ? 'Skanna QR-koden med appen och bekräfta med en kod.'
            : flow_copy('MFA kan inte sättas upp just nu (krypteringen är inte tillgänglig). Försök igen senare.', 'Tvåstegsverifiering kan inte sättas upp just nu. Försök igen senare.');
    }
    $res = flow_mfa_confirm($acct, (string) ($post['code'] ?? ''), true);
    if (empty($res['ok'])) {
        return (string) $res['error'];
    }
    $GLOBALS['_FLOW_MFA_SHOW_CODES'] = $res['codes'] ?? [];
    unset($GLOBALS['_FLOW_PA_TOTP']); // TOTP-läget har ändrats: plattformsadmin-kontrollen läser om
    $again = function_exists('flow_platform_admin_needs_mfa') && flow_platform_admin_needs_mfa() ? ' Logga ut och logga in igen med koden för att komma åt Super Flow Admin.' : ''; // sessionen uppgraderas inte mitt i

    return flow_copy('MFA är på. Spara reservkoderna nedan, de visas bara nu.', 'Tvåstegsverifiering är på. Spara reservkoderna nedan, de visas bara nu.') . $again;
}

/** Sektionen under lösenordet i Inställningar. Tom när kontot saknar lösenord. */
function flow_mfa_settings_html(array $current): string
{
    if (empty($current['has_password'])) {
        return '';
    }
    $acct = flow_mfa_account(flow_auth_tenant_id(), (int) $current['id']);
    if ($acct === null) {
        return '';
    }
    $url = e(flow_url('index.php?p=installningar')) . '#mfa';
    $mfaOn = $acct['totp_confirmed_at'] !== null;
    $h = '<div class="mfa-head"><h2 id="mfa">' . flow_copy('Tvåstegsverifiering (MFA)', 'Tvåstegsverifiering') . '</h2>'
        . '<span class="integ-pill ' . ($mfaOn ? 'is-on">På' : 'is-off">Av') . '</span></div>'
        . '<p class="u-lead">Tvåstegsverifiering är frivillig, men din kund kan kräva den (admin väljer under Användare). Har du satt upp den frågar '
        . 'inloggningen efter lösenordet en kod från en autentiseringsapp.</p>';
    $codes = $GLOBALS['_FLOW_MFA_SHOW_CODES'] ?? null;
    $noStore = static function (): void {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Cache-Control: no-store');
        }
    };
    if (is_array($codes) && $codes !== []) {
        unset($GLOBALS['_FLOW_MFA_SHOW_CODES']);
        $noStore();
        $h .= '<p><strong>Reservkoder</strong> (visas bara nu, varje kod fungerar en gång):</p><ul class="mfa-codes">';
        foreach ($codes as $c) {
            $h .= '<li><code>' . e((string) $c) . '</code></li>';
        }

        return $h . '</ul>';
    }
    $start = static fn (string $label, bool $primary = true): string => '<form method="post" action="' . $url . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="installningar.mfa_start"><p class="settings-actions"><button class="btn' . ($primary ? ' btn-primary' : '') . '" type="submit">' . e($label) . '</button></p></form>';
    $base32 = flow_mfa_pending_secret($acct);
    if ($base32 !== null) {
        $noStore();

        return $h . '<div class="mfa-qr">' . flow_qr_svg(flow_mfa_otpauth($base32, $acct['login_email'])) . '</div>'
            . '<p class="u-lead">Går det inte att skanna, ange nyckeln: <code>' . e(trim(chunk_split($base32, 4, ' '))) . '</code></p>'
            . '<form method="post" action="' . $url . '" autocomplete="off">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="installningar.mfa_confirm">'
            . '<p><label>Kod från appen <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required></label></p>'
            . '<p><button class="btn btn-primary" type="submit">Bekräfta</button></p></form>'
            . ($acct['totp_confirmed_at'] !== null ? '<p class="u-lead">Tills du bekräftar gäller appen du redan har.</p>' : '');
    }
    if ($acct['totp_confirmed_at'] !== null) {
        $left = 0;
        try {
            $left = (int) flow_mfa_repo()?->backupLeft((int) $acct['tenant_id'], (int) $acct['id']);
        } catch (Throwable) {
            $left = 0;
        }

        return $h . '<p>MFA är på sedan ' . e(substr($acct['totp_confirmed_at'], 0, 10)) . '. ' . $left . ' reservkoder kvar.</p>'
            . $start('Byt app och få nya reservkoder', false);
    }

    return $h . $start('Sätt upp MFA');
}
