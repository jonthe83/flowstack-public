<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/mfa.php';
require_once __DIR__ . '/platform_admin.php'; // spärren i flow_pwlogin_current_account måste alltid vara laddad (fail closed)
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/villkor.php';

/**
 * E-post + lösenord och inloggningsmetod per värd (PR 1 delad värd, docs/multitenant-plan.md fas 3).
 *
 * - Värdtyp och metod läses ur tenant_domains (is_shared, login_method). Delad värd har alltid e-postinloggning.
 *   Saknas kolumnerna eller tabellen gäller värdnamnen i FLOW_SHARED_HOSTS som delade.
 * - E-postinloggning: konto med satt lösenord slås upp över alla kunder via inloggningsadressen (auth_login_emails).
 *   Kampanjkodens hash (auth_users.hash) används aldrig som lösenord. Generiskt fel, IP- och e-postspärr, dummy-verify.
 * - Lösenordet sätts via aktiveringslänken (inbjudan), Glömt lösenord eller, för en flyttad före detta kod, redan i flytten (src/auth_kodflytt.php).
 * - Glömt lösenord: alltid samma svar; länk (engångs, en timme, bara hashen sparas) till kontots egen adress, bara via Graph
 *   (inget sparas i Inkorg, kö eller Skickat). I webben skickas mejlet efter svaret, så svarstiden inte avslöjar kontot.
 * - Efter rätt lösenord krävs TOTP eller reservkod (src/mfa.php) innan kakan utfärdas. Återställningen rör inte MFA.
 * - Glömt, återställning och aktivering tas emot på delad värd och på varje kunds egen värd (tenant_id > 1), inte på Flows värdar (app.example.com).
 *   Länkarna byggs ur kontots kund (flow_account_link_host: kundens värd med serves_web=1, annars app.example.com), aldrig ur Host.
 *   Kundvärden löser bara in sin egen kunds länkar (flow_flow_tenant_ok).
 * - Kodinloggningen är borttagen (Jonathan 5/12 2026): e-postadressen är identiteten på alla värdar, även app.example.com och kunddomäner.
 * Inga lösenord, token eller adresser i loggen. SQL ligger i src/users/PasswordLoginRepository.php.
 */

/** Plattformens delade värdar: kunden väljs av inloggningen. Reserv när tenant_domains saknar kolumnerna. */
const FLOW_SHARED_HOSTS = [];

/** Returns the instance's configured primary public host from config.php public_base/public_hosts (never raw HTTP_HOST). */
function flow_primary_public_host(): string
{
    if (!function_exists('flow_public_allowlist') && is_file(__DIR__ . '/public_host.php')) {
        require_once __DIR__ . '/public_host.php';
    }
    if (function_exists('flow_public_allowlist')) {
        $hosts = array_keys(flow_public_allowlist());
        if ($hosts !== []) {
            return (string) $hosts[0];
        }
    }
    return '';
}
const FLOW_PWLOGIN_MIN = 12;
const FLOW_PWLOGIN_MAX = 1000;
const FLOW_PWLOGIN_RESET_TTL = 3600;
const FLOW_PWLOGIN_RESET_PER_HOUR = 3;
/** Återställningsmejl per timme för hela plattformen. Spärren köar dem annars och en full kö stoppar alla flows utskick. */
const FLOW_PWLOGIN_RESET_GLOBAL_PER_HOUR = 3;
const FLOW_PWLOGIN_EMAIL_FREE = 5;
const FLOW_PWLOGIN_FORGOT_FREE = 3;
const FLOW_PWLOGIN_GENERIC = 'Fel e-post eller lösenord.';
const FLOW_PWLOGIN_FORGOT_SENT = 'Om adressen finns skickar vi en länk.';
const FLOW_PWLOGIN_BUSY = 'Inloggning går inte just nu. Försök igen strax.';
const FLOW_PWLOGIN_BAD_LINK = 'Länken är ogiltig eller har gått ut. Be om en ny.';

/** Värdnamnet utan port, gemener, utan avslutande punkt. Samma som flow_tenant_host(), men utan att tenant-koden laddas. */
function flow_login_host(): string
{
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $host = (string) preg_replace('/:\d+$/', '', $host);

    return rtrim($host, '.');
}

function flow_login_host_reset(): void
{
    unset($GLOBALS['_FLOW_LOGIN_HOST_ROWS']);
}

/**
 * Raden i tenant_domains för värdnamnet. ['found' => false] när värdnamnet saknas; null när tabellen eller kolumnerna
 * inte går att läsa (brytaren av, ingen databas, före migreringen). Minns per förfrågan.
 *
 * @return array{found:bool,tenant_id?:int,shared?:bool,method?:string}|null
 */
function flow_login_host_row(string $host, ?PDO $pdo = null): ?array
{
    $memo = $GLOBALS['_FLOW_LOGIN_HOST_ROWS'] ?? [];
    if (is_array($memo) && array_key_exists($host, $memo)) {
        return $memo[$host];
    }
    $row = null;
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        $pdo = $pdo ?? (function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null);
        if ($pdo instanceof PDO) {
            require_once __DIR__ . '/tenants/TenantsRepository.php';
            try {
                $hit = (new FlowTenantsRepository($pdo))->hostLogin($host);
                $row = $hit === null ? ['found' => false] : ['found' => true] + $hit;
            } catch (Throwable) {
                $row = null;
            }
        }
    }
    if (!is_array($GLOBALS['_FLOW_LOGIN_HOST_ROWS'] ?? null)) {
        $GLOBALS['_FLOW_LOGIN_HOST_ROWS'] = [];
    }
    if ($pdo instanceof PDO) {
        $GLOBALS['_FLOW_LOGIN_HOST_ROWS'][$host] = $row; // utan anslutning: fråga igen när den finns
    }

    return $row;
}

/** Delad värd: kunden väljs av inloggningen, inte av värdnamnet. */
function flow_host_is_shared(?string $host = null, ?PDO $pdo = null): bool
{
    $host = $host ?? flow_login_host();
    $row = flow_login_host_row($host, $pdo);
    if (is_array($row) && !empty($row['found'])) {
        return !empty($row['shared']);
    }

    $primary = flow_primary_public_host(); return ($primary !== '' && $host === $primary) || in_array($host, FLOW_SHARED_HOSTS, true);
}

/** Alltid 'email' (e-post + lösenord). Kodinloggningen finns inte längre; funktionen finns kvar för anropare som frågar. */
function flow_host_login_method(?string $host = null, ?PDO $pdo = null): string
{
    unset($host, $pdo);

    return 'email';
}

/**
 * Glömt lösenord, återställning och aktivering tas emot på en delad värd, på en värd med e-postmetod i tenant_domains
 * och på varje kunds egen värd (tenant_id > 1). Flows värdar (tenant 1: app.example.com, app.example.com) och okända värdar tar bara
 * emot inloggning och MFA; länkarna går då till den delade värden. Kundvärden löser bara in sin egen kunds länkar (flow_flow_tenant_ok).
 */
function flow_host_accepts_account_flows(?string $host = null, ?PDO $pdo = null): bool
{
    $host = $host ?? flow_login_host();
    if (flow_host_is_shared($host, $pdo)) {
        return true;
    }
    $row = flow_login_host_row($host, $pdo);
    if (!is_array($row) || empty($row['found'])) {
        return false;
    }

    return ($row['method'] ?? '') === 'email' || (int) ($row['tenant_id'] ?? 0) > 1;
}

/** Förfrågans inloggningsmetod: alltid 'email'. */
function flow_login_method(): string
{
    return 'email';
}

/** Normaliserad adress (gemener, trimmad) eller '' när den inte är en giltig e-postadress. */
function flow_pwlogin_email(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 191 || filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
        return '';
    }
    $norm = function_exists('flow_normalize_person_email') ? flow_normalize_person_email($raw) : strtolower($raw);

    return is_string($norm) && strlen($norm) <= 191 ? $norm : '';
}

function flow_pwlogin_repo(): ?FlowPasswordLoginRepository
{
    $pdo = function_exists('flow_auth_store_pdo') ? flow_auth_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    require_once __DIR__ . '/users/PasswordLoginRepository.php';
    $repo = new FlowPasswordLoginRepository($pdo);
    $memo = flow_pdo_cache('pwlogin_ready');
    if (!isset($memo[$pdo])) {
        $ok = $repo->ready();
        if (!$ok && !flow_pdo_tx_busy($pdo) && function_exists('flow_auth_sql_wanted') && flow_auth_sql_wanted()) {
            try {
                flow_ensure_auth_password_login($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
            } catch (Throwable $e) {
                error_log('auth: lösenordstabellerna kunde inte skapas: ' . get_class($e));
            }
            $ok = $repo->ready();
        }
        $memo[$pdo] = $ok;
    }

    return $memo[$pdo] ? $repo : null;
}

/** Bcrypt med samma kostnad som password_hash(PASSWORD_DEFAULT), så en miss tar lika lång tid som en träff. Inget lösenord. */
function flow_pwlogin_dummy_hash(): string
{
    return PHP_VERSION_ID >= 80400
        ? '$2y$12$Yvzn0q41dFrB18sI2RtDbOqO1apPa1V.31lDcqi6vLRDrXPYhBdWC'
        : '$2y$10$ogdqVEFTqVJSdencayEnReBUis1AZI1Gh4tcaeYfBhiQHanslm2NG';
}

/** Nyckel i inloggningsspärren. Bara en kort HMAC av värdet, aldrig adressen själv. */
function flow_pwlogin_key(string $prefix, string $value): string
{
    return $prefix . ':' . substr(hash_hmac('sha256', strtolower(trim($value)), 'flowstack-login-v1'), 0, 40);
}

/** Väntetid för e-post- och glömt-spärren: $free fria försök, sedan dubbling upp till 15 minuter. */
function flow_pwlogin_soft_wait(int $fails, int $free): int
{
    if ($fails <= $free) {
        return 0;
    }

    return min(900, 1 << min(10, $fails - $free - 1));
}

/** @return array{fails:int,until:int,wait:int} */
function flow_pwlogin_soft_fail(string $key, int $free, int $now): array
{
    $row = flow_auth_throttle_mutate(static function (array &$store) use ($key, $free, $now): array {
        $store = flow_auth_throttle_prune($store, $now);
        $fails = (int) ($store[$key]['fails'] ?? 0) + 1;
        $wait = flow_pwlogin_soft_wait($fails, $free);
        // until = now även utan väntan, så raden städas bort efter ett dygn.
        $store[$key] = ['fails' => $fails, 'until' => $now + $wait];

        return ['fails' => $fails, 'until' => $now + $wait, 'wait' => $wait];
    });

    return is_array($row) ? $row : ['fails' => 1, 'until' => $now, 'wait' => 0];
}

/**
 * Räknar ett försök på nyckeln i samma lås som kontrollen, så samtidiga försök inte alla ser fails = 0.
 * Samma värden som flow_pwlogin_soft_fail skriver, men före lösenordskontrollen. Spärrad rad räknas inte.
 *
 * @return array{taken:bool,wait:int,until:int}
 */
function flow_pwlogin_soft_take(string $key, int $free, int $now): array
{
    $res = flow_auth_throttle_mutate(static function (array &$store) use ($key, $free, $now): array {
        $store = flow_auth_throttle_prune($store, $now);
        $until = (int) ($store[$key]['until'] ?? 0);
        if ($until > $now) {
            return ['taken' => false, 'wait' => $until - $now, 'until' => $until];
        }
        $fails = (int) ($store[$key]['fails'] ?? 0) + 1;
        $until = $now + flow_pwlogin_soft_wait($fails, $free);
        $store[$key] = ['fails' => $fails, 'until' => $until];

        return ['taken' => true, 'wait' => 0, 'until' => $until];
    });

    return is_array($res) ? $res : ['taken' => true, 'wait' => 0, 'until' => $now];
}

/** Ångrar ett förräknat försök som aldrig prövades (databasen otillgänglig). until lämnas som den är. */
function flow_pwlogin_soft_untake(string $key, int $now): void
{
    flow_auth_throttle_mutate(static function (array &$store) use ($key, $now): void {
        $store = flow_auth_throttle_prune($store, $now);
        if (!isset($store[$key])) {
            return;
        }
        $fails = (int) $store[$key]['fails'] - 1;
        if ($fails < 1) {
            unset($store[$key]);
        } else {
            $store[$key]['fails'] = $fails;
        }
    });
}

function flow_pwlogin_wait_text(int $seconds): string
{
    $seconds = max(1, $seconds);
    $when = $seconds < 120 ? $seconds . ' sekunder' : (int) ceil($seconds / 60) . ' minuter';

    return 'För många försök. Försök igen om ' . $when . '.';
}

/** Kontot får logga in på den här värden (delad värd: varje aktiv kund; annars bara värdnamnets kund). */
function flow_pwlogin_tenant_ok(int $tenant): bool
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return $tenant === 1;
    }
    require_once __DIR__ . '/tenant.php';

    // Ett konto som hör till en annan kund kan loggas in här när sessionen lämnas över till kundens egen värd (src/host_handoff.php).
    return flow_tenant_login_allowed($tenant) || flow_handoff_target_host($tenant) !== null;
}

/**
 * Kontots kund får lösa in en länk (aktivering, återställning) på den här värden: delad värd = dagens regel (varje aktiv kund),
 * kundvärd = bara värdens egen kund (ingen handoff-genväg). Kunden tas ur tokenraden, aldrig ur värden.
 */
function flow_flow_tenant_ok(int $tenant): bool
{
    if (flow_host_is_shared() || !function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return flow_pwlogin_tenant_ok($tenant);
    }
    require_once __DIR__ . '/tenant.php';

    return flow_tenant_login_allowed($tenant);
}

/**
 * Ett inloggningsförsök med e-post och lösenord. Samma fel oavsett om adressen saknas, kontot saknar lösenord
 * eller lösenordet är fel. IP-spärren gäller som för koden, och en egen spärr per adress (även okända adresser).
 *
 * @return array{ok:bool,error:?string,until:int,row?:array<string,mixed>}
 */
function flow_pwlogin_attempt(string $email, string $password, ?string $ip = null, ?int $now = null): array
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    $norm = flow_pwlogin_email($email);
    $emailKey = flow_pwlogin_key('em', $norm !== '' ? $norm : $email);
    $ipState = flow_auth_throttle_state($ip, $now);
    if (flow_auth_throttle_unavailable()) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BUSY, 'until' => $now + 1];
    }
    if ((int) $ipState['wait'] > 0) {
        return ['ok' => false, 'error' => flow_pwlogin_wait_text((int) $ipState['wait']), 'until' => $now + (int) $ipState['wait']];
    }
    // Avsiktlig spärr per e-postadress: skyddar mot gissning från många IP-adresser. Beslut Jonathan 3/12 2026: behåll.
    $em = flow_pwlogin_soft_take($emailKey, FLOW_PWLOGIN_EMAIL_FREE, $now);
    if (flow_auth_throttle_unavailable()) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BUSY, 'until' => $now + 1];
    }
    if (!$em['taken']) {
        return ['ok' => false, 'error' => flow_pwlogin_wait_text($em['wait']), 'until' => $now + $em['wait']];
    }
    $row = null;
    $busy = false;
    if ($norm !== '' && $password !== '' && strlen($password) <= FLOW_PWLOGIN_MAX) {
        $repo = flow_pwlogin_repo();
        try {
            $row = $repo?->findByLoginEmail($norm);
        } catch (Throwable $e) {
            error_log('auth: e-postinloggningen kunde inte läsa kontot: ' . get_class($e));
            $busy = true;
        }
        $busy = $busy || $repo === null;
    }
    $verified = password_verify(substr($password, 0, FLOW_PWLOGIN_MAX), is_array($row) ? (string) $row['password_hash'] : flow_pwlogin_dummy_hash());
    if ($busy) {
        flow_pwlogin_soft_untake($emailKey, $now);

        return ['ok' => false, 'error' => FLOW_PWLOGIN_BUSY, 'until' => $now + 1];
    }
    $ok = $verified && is_array($row) && flow_pwlogin_tenant_ok((int) $row['tenant_id']);
    if (!$ok) {
        $ipFail = flow_auth_throttle_fail($ip, $now);

        return ['ok' => false, 'error' => FLOW_PWLOGIN_GENERIC, 'until' => max((int) $ipFail['until'], $em['until'])];
    }
    flow_auth_throttle_reset($ip, $now);
    flow_auth_throttle_reset($emailKey, $now);

    return ['ok' => true, 'error' => null, 'until' => 0, 'row' => $row];
}

/**
 * Efter lyckat försök: binder förfrågan och sessionen till kontots kund och utfärdar kakan med den kundens hemlighet.
 * Kakan bär kontots kod (fingeravtryck), så utloggning, logout_all och borttagen rad gäller för kakan.
 *
 * @param array<string, mixed> $row
 */
function flow_pwlogin_complete(array $row, bool $mfaPassed = false): bool
{
    $tenant = (int) ($row['tenant_id'] ?? 0);
    if (empty($GLOBALS['_FLOW_HANDOFF_REDEEMING'])) {
        // Tenanten har en egen webbvärd (src/host_handoff.php): ingen session här, anroparen skickar vidare till $_FLOW_HANDOFF_URL.
        $handoff = flow_handoff_issue($row, null, $mfaPassed); // MFA-utfallet följer med raden, aldrig i URL:en
        if ($handoff !== null) {
            $GLOBALS['_FLOW_HANDOFF_URL'] = $handoff ?: null;

            return $handoff !== false;
        }
    }
    $bound = function_exists('flow_tenant_mode') && flow_tenant_mode() ? flow_tenant_login_bind($tenant) : $tenant === 1;
    if (!$bound) {
        return false;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    flow_auth_session_tenant_check();
    if (session_status() === PHP_SESSION_ACTIVE || !empty($GLOBALS['_FLOW_SESSION_RELEASED'])) {
        $_SESSION['flow_tenant_id'] = flow_auth_tenant_id();
        $_SESSION['flow_login_via'] = 'email';
        // Gamla sessionsnycklar från kod- och användarvalet rensas.
        unset($_SESSION['flow_user'], $_SESSION['flow_user_via'], $_SESSION['flow_code_person'], $_SESSION['flow_code_head']);
    }
    $email = flow_normalize_person_email((string) ($row['email'] ?? ''));
    flow_auth_bind_user($email);
    return flow_auth_set_cookie($email, (string) ($row['hash'] ?? ''), $mfaPassed ? 'pwm' : 'pw'); // 'pwm' bara efter godkänd TOTP/reservkod (flow_mfa_gate)
}

/** Svar på glömt lösenord: alltid samma. Mejl bara till kontots egen adress och bara när kontot har lösenord. */
function flow_pwlogin_forgot(string $email, ?string $ip = null, ?int $now = null): void
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    $norm = flow_pwlogin_email($email);
    $keys = [flow_pwlogin_key('fi', $ip), flow_pwlogin_key('fe', $norm !== '' ? $norm : $email)];
    foreach ($keys as $key) {
        if ((int) flow_auth_throttle_state($key, $now)['wait'] > 0 || flow_auth_throttle_unavailable()) {
            return;
        }
    }
    foreach ($keys as $key) {
        flow_pwlogin_soft_fail($key, FLOW_PWLOGIN_FORGOT_FREE, $now);
    }
    if ($norm === '') {
        return;
    }
    $repo = flow_pwlogin_repo();
    if ($repo === null) {
        return;
    }
    try {
        $row = $repo->findByLoginEmail($norm);
        if ($row === null) {
            return;
        }
        $nowSql = flow_pwlogin_sql_time($now);
        $hourAgo = flow_pwlogin_sql_time($now - 3600);
        if ($repo->resetCountAllSince($hourAgo) >= FLOW_PWLOGIN_RESET_GLOBAL_PER_HOUR
            || $repo->resetCountSince($row['id'], $hourAgo) >= FLOW_PWLOGIN_RESET_PER_HOUR) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $repo->createReset($tokenHash, $row['id'], $row['tenant_id'], flow_pwlogin_sql_time($now + FLOW_PWLOGIN_RESET_TTL), $nowSql, flow_pwlogin_sql_time($now - 7 * 86400));
        // Samtidiga förfrågningar kan ha passerat kollen ovan: räkna om med den egna raden och backa vid tak.
        if ($repo->resetCountAllSince($hourAgo) > FLOW_PWLOGIN_RESET_GLOBAL_PER_HOUR) {
            $repo->deleteReset($tokenHash);

            return;
        }
    } catch (Throwable $e) {
        error_log('auth: återställningen kunde inte sparas: ' . get_class($e));

        return;
    }
    // Kontots märke (demoläget och okänd kund ger Flowstack) slås upp före att anslutningen släpps nedan.
    $brandName = flow_brand_for_tenant((int) $row['tenant_id'])['name'];
    $linkHost = flow_account_link_host((int) $row['tenant_id']); // kundens egen värd (serves_web=1), annars delade värden
    if (function_exists('flow_pdo_release')) {
        flow_pdo_release(); // ingen anslutning hålls under utskicket
    }
    $to = $row['login_email'];
    flow_pwlogin_after_response(static fn () => flow_pwlogin_send_reset($to, $token, $brandName, $linkHost));
}

/** I webben: efter att svaret har gått (samma svarstid med och utan konto). I CLI direkt, om inte testet ber om uppskjutning. */
function flow_pwlogin_after_response(callable $job): void
{
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_PWLOGIN_DEFER'])) {
        $job();

        return;
    }
    $GLOBALS['_FLOW_PWLOGIN_PENDING'][] = $job;
    if (empty($GLOBALS['_FLOW_PWLOGIN_SCHEDULED'])) {
        $GLOBALS['_FLOW_PWLOGIN_SCHEDULED'] = true;
        register_shutdown_function('flow_pwlogin_flush');
    }
}

/** Kör uppskjutna utskick. I webben avslutas svaret till klienten först. */
function flow_pwlogin_flush(): void
{
    $jobs = $GLOBALS['_FLOW_PWLOGIN_PENDING'] ?? [];
    $GLOBALS['_FLOW_PWLOGIN_PENDING'] = [];
    if (!is_array($jobs) || $jobs === []) {
        return;
    }
    if (PHP_SAPI !== 'cli') {
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }
    foreach ($jobs as $job) {
        try {
            $job();
        } catch (Throwable $e) {
            error_log('auth: återställningsmejlet gick inte iväg: ' . get_class($e));
        }
    }
}

function flow_pwlogin_sql_time(int $ts): string
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
}

/**
 * Bas (värdnamn) för konto-länkar (återställning, aktivering): kundens egen värd för tenant > 1 med serves_web=1, annars null
 * (= den delade värden, som förut). Läser aldrig Host; tenant 1 och brytaren av ger null före all DB-läsning.
 */
function flow_account_link_host(int $tenant): ?string
{
    if (!function_exists('flow_tenant_web_base')) {
        require_once __DIR__ . '/public_host.php';
    }
    $base = flow_tenant_web_base($tenant);

    $h = $base === null ? null : parse_url($base, PHP_URL_HOST);

    return is_string($h) && $h !== '' ? $h : null;
}

/**
 * Länken med token som query-parametern token. $host (kontots kunds värd, flow_account_link_host) vinner. Utan $host:
 * en delad värd ger länken till samma värd som förut; på en kundvärd utan egen webb blir det aldrig Host-värden utan den delade värden.
 */
function flow_pwlogin_reset_link(string $token, ?string $host = null): string
{
    $target = ($host !== null && $host !== '') ? $host : flow_primary_public_host();
    if ($target === '') {
        return '';
    }
    return 'https://' . $target . '/index.php?login=aterstall&token=' . rawurlencode($token);
}

/**
 * Skickar länken bara via Graph (systemmejlet med graph_only, genom src/send_guard*) som plattformen (tenant 1).
 * Ingen Inkorg, ingen kö och inget i Skickat. Köar spärren mejlet går det inte (stängt).
 * Ämne, text, adress och token loggas inte här.
 */
function flow_pwlogin_send_reset(string $to, string $token, string $brandName = 'Flowstack', ?string $linkHost = null): void
{
    // Utan inloggningskaka laddar bootstrap bara kärnan. Hela utskickskedjan (Graph, spärren) behövs här.
    if (function_exists('flow_bootstrap_load_files') && function_exists('flow_bootstrap_legacy_files')) {
        flow_bootstrap_load_files(flow_bootstrap_legacy_files());
    }
    if (!function_exists('flow_system_mail_send')) {
        require_once __DIR__ . '/system_mail.php';
    }
    // Märkets namn för kontots kund (uppslaget görs av anroparen före flow_pdo_release; utan det: Flowstack). Länken är orörd.
    $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $brandName)) ?: 'Flowstack';
    $shown = $linkHost ?? flow_primary_public_host();
    $link = flow_pwlogin_reset_link($token, $linkHost);
    $text = "Hej!\n\nNågon har bett om att återställa lösenordet för " . $name . " (" . $shown . ") för den här adressen.\n\n"
        . "Välj ett nytt lösenord här inom en timme:\n" . $link . "\n\n"
        . "Har du inte bett om det kan du strunta i mejlet. Lösenordet ändras inte.\n";
    // Riktig <a href> (inte rå länktext som klienter auto-länkar, ibland med &amp; kvar i queryn). Allt i HTML escapas.
    $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $href = $esc($link);
    $html = '<p>Hej!</p><p>Någon har bett om att återställa lösenordet för ' . $esc($name) . ' (' . $esc($shown) . ') för den här adressen.</p>'
        . '<p>Välj ett nytt lösenord inom en timme:</p>'
        . '<p style="margin:24px 0"><a href="' . $href . '" style="display:inline-block;padding:12px 20px;background:#1f4e79;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:bold">Välj nytt lösenord</a></p>'
        . '<p>Fungerar inte knappen, öppna länken:<br><a href="' . $href . '">' . $href . '</a></p>'
        . '<p>Har du inte bett om det kan du strunta i mejlet. Lösenordet ändras inte.</p>';
    $send = static fn (): array => flow_system_mail_send([
        'to' => $to,
        'subject' => 'Återställ lösenordet för ' . $name,
        'text' => $text,
        'html' => $html,
        'job_type' => 'password_reset',
        'tags' => ['systemmejl'],
        'guard_template' => 'password_reset',
        'guard_mode' => 'auto',
        'guard_via' => 'login',
        'guard_actor' => 'login:password_reset',
        'graph_only' => true,
    ]);
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once __DIR__ . '/tenant.php';
    }
    try {
        $res = function_exists('flow_tenant_mode') && flow_tenant_mode() && flow_tenant_id() !== 1
            ? flow_tenant_enter(1, $send)
            : $send();
        if (empty($res['ok'])) {
            error_log('auth: återställningsmejlet gick inte iväg');
        }
    } catch (Throwable $e) {
        error_log('auth: återställningsmejlet gick inte iväg: ' . get_class($e));
    }
}

/** @return array{auth_user_id:int,tenant_id:int,hash:string}|null */
function flow_pwlogin_reset_row(string $token, ?int $now = null): ?array
{
    if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
        return null;
    }
    $repo = flow_pwlogin_repo();
    try {
        $row = $repo?->findReset(hash('sha256', $token), flow_pwlogin_sql_time($now ?? flow_auth_now()));
    } catch (Throwable) {
        return null;
    }

    // Delad värd: som förut (ingen kundkoll, ingen statuskoll). Kundvärd: bara värdens egen kund.
    return $row !== null && (flow_host_is_shared() || flow_flow_tenant_ok((int) $row['tenant_id'])) ? $row : null;
}

/** Felet för ett nytt lösenord, eller null när det duger. */
function flow_pwlogin_password_error(string $password, string $confirm): ?string
{
    if (function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') < FLOW_PWLOGIN_MIN : strlen($password) < FLOW_PWLOGIN_MIN) {
        return 'Lösenordet måste ha minst ' . FLOW_PWLOGIN_MIN . ' tecken.';
    }
    if (strlen($password) > FLOW_PWLOGIN_MAX) {
        return 'Lösenordet är för långt.';
    }
    if (!hash_equals($password, $confirm)) {
        return 'Lösenorden är inte lika.';
    }

    return null;
}

/**
 * Nytt lösenord från återställningslänken. Token förbrukas. Kontots kod får en ny utloggningsgräns,
 * så kakor som utfärdats före bytet slutar gälla (på delad värd och på kunddomänen).
 *
 * @return array{ok:bool,error:?string,bad_link?:bool}
 */
function flow_pwlogin_reset(string $token, string $password, string $confirm, ?int $now = null): array
{
    $now = $now ?? flow_auth_now();
    $row = flow_pwlogin_reset_row($token, $now);
    if ($row === null) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BAD_LINK, 'bad_link' => true];
    }
    $error = flow_pwlogin_password_error($password, $confirm);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error];
    }
    $repo = flow_pwlogin_repo();
    try {
        $done = $repo !== null && $repo->consumeReset(hash('sha256', $token), $row['auth_user_id'], $row['tenant_id'], password_hash($password, PASSWORD_DEFAULT), flow_pwlogin_sql_time($now));
    } catch (Throwable $e) {
        error_log('auth: lösenordet kunde inte bytas: ' . get_class($e));
        $done = false;
    }
    if (!$done) {
        return ['ok' => false, 'error' => FLOW_PWLOGIN_BAD_LINK, 'bad_link' => true];
    }
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once __DIR__ . '/tenant.php';
    }
    $fp = flow_auth_hash_fingerprint($row['hash']);
    try {
        if (function_exists('flow_tenant_mode') && flow_tenant_mode() && flow_tenant_id() !== $row['tenant_id']) {
            flow_tenant_enter($row['tenant_id'], static fn () => flow_pwlogin_logout_before($fp, $now));
        } else {
            flow_pwlogin_logout_before($fp, $now);
        }
    } catch (Throwable $e) {
        error_log('auth: utloggningsgränsen kunde inte sparas efter bytet: ' . get_class($e));
    }

    return ['ok' => true, 'error' => null];
}

/** Ny utloggningsgräns för kontots kod (förfrågans kund): kakor utfärdade före bytet slutar gälla. */
function flow_pwlogin_logout_before(string $fp, int $now): void
{
    flow_auth_generation_put($fp, max($now + 1, flow_auth_generation_for($fp) + 1));
}

/**
 * Inställningar → MFA: det inloggade kontot (kakans fingeravtryck) inom förfrågans kund.
 *
 * @return array{id:int,email:string,has_password:bool,login_email:string}|null
 */
function flow_pwlogin_current_account(): ?array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return null;
    }
    $fp = flow_auth_user_fingerprint();
    if ($fp === null || flow_auth_resolve()['mode'] !== 'sql') {
        return null;
    }
    $repo = flow_pwlogin_repo();
    try {
        $acct = $repo?->accountByFingerprint(flow_auth_tenant_id(), $fp);
        // Ett konto i plattformsadmin-listan ändrar MFA bara från en lösenordssession (märket 'pw'). En flyttad före detta kodsession räcker inte.
        // Inga function_exists-vakter: saknas en funktion blir det ett fel, som catch nedan gör till null (fail closed).
        if ($acct !== null && flow_platform_admin_account_listed(flow_auth_tenant_id(), $acct) && !flow_auth_cookie_via_password()) {
            return null;
        }

        return $acct;
    } catch (Throwable) {
        return null;
    }
}

/** Sektionen i Inställningar: MFA för det inloggade kontot. Tom sträng när kontot saknar lösenord eller SQL saknas. */
function flow_pwlogin_settings_html(): string
{
    $account = flow_pwlogin_current_account();
    if ($account === null) {
        return '';
    }
    $mfa = flow_mfa_settings_html($account);

    return $mfa !== '' ? '<section class="u-card" id="mfa-kort">' . $mfa . '</section>' : '';
}

/** Delad värd (app.example.com) Flowstacks egen, fristående inloggningsskärm (ingen vänsterpanel). app.example.com och kunddomäner är oförändrade. */
function flow_login_solo(): bool
{
    return flow_host_is_shared();
}

/** Loggan överst på den fristående inloggningsskärmen: Flowstack-ikonen och ordet «Flow» (mörkt) + «stack» (blått). */
function flow_login_logo_html(): string
{
    return '<a class="login-logo" href="' . e(flow_url('index.php')) . '"><img src="' . e(flow_asset_url('assets/img/flowstack-logo.png')) . '" width="40" height="40" alt="">'
        . '<span><b>Flow</b><em>stack</em></span></a>';
}

/** Rubrik och undertext överst i inloggningsrutan (alla steg: logga in, glömt, återställ, MFA, aktivering). */
function flow_login_head(string $title, string $sub = ''): string
{
    return '<h1>' . e($title) . '</h1>' . ($sub !== '' ? '<p class="login-sub">' . e($sub) . '</p>' : '');
}

/** Inloggningsrutan med e-post (plattformens varumärke). $view: login, glomt, aterstall, lank. */
function flow_pwlogin_html(string $view, ?string $error = null, ?string $notice = null, int $waitUntil = 0, string $token = ''): string
{
    $titles = [
        'glomt' => ['Glömt lösenordet', 'Ange din e-post så skickar vi en länk.'],
        'aterstall' => ['Nytt lösenord', 'Välj ett nytt lösenord för ditt konto.'],
        'lank' => ['Länken fungerar inte', ''],
    ];
    $solo = flow_login_solo();
    [$title, $sub] = $titles[$view] ?? ['Logga in', $solo ? 'Logga in på ditt Flowstack-konto.' : 'Använd din e-post och ditt lösenord.'];
    $h = '<div class="login-box"><div class="card-text">' . flow_login_head($title, $sub) . flow_error_html($error);
    if ($notice !== null && $notice !== '') {
        $h .= '<p class="flash" role="status">' . e($notice) . '</p>';
    }
    $base = e(flow_url('index.php'));
    if ($view === 'glomt') {
        return $h . '<form method="post" action="' . $base . '?login=glomt" autocomplete="on">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="password_forgot">'
            . '<label class="login-label" for="email">E-post</label>'
            . '<input id="email" type="email" name="email" autocomplete="username" required>'
            . '<button type="submit">Skicka länk</button></form>'
            . '<p><a href="' . $base . '">Tillbaka till inloggningen</a></p></div></div>';
    }
    if ($view === 'aterstall') {
        return $h . '<form method="post" action="' . $base . '?login=aterstall" autocomplete="off">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="password_reset">'
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label class="login-label" for="password">Nytt lösenord (minst ' . FLOW_PWLOGIN_MIN . ' tecken)</label>'
            . '<input id="password" type="password" name="password" minlength="' . FLOW_PWLOGIN_MIN . '" autocomplete="new-password" required>'
            . '<label class="login-label" for="password2">Bekräfta lösenordet</label>'
            . '<input id="password2" type="password" name="password2" minlength="' . FLOW_PWLOGIN_MIN . '" autocomplete="new-password" required>'
            . '<button type="submit">Spara lösenord</button></form></div></div>';
    }
    if ($view === 'lank') {
        return $h . '<p><a href="' . $base . '?login=glomt">Be om en ny länk</a></p></div></div>';
    }

    $extras = ['google' => '', 'link' => ''];
    if ($solo) {
        require_once __DIR__ . '/signup.php';
        $extras = flow_signup_login_extras(); // tomt när signup_open är av
    }

    return $h . '<form method="post" action="" autocomplete="on" data-js="login" data-wait-until="' . max(0, $waitUntil) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="login_email">'
        . '<input type="hidden" name="next" value="' . e(flow_auth_next()) . '">'
        . '<label class="login-label" for="email">E-post</label>'
        . '<input id="email" type="email" name="email" autocomplete="username" required>'
        . '<label class="login-label" for="password">Lösenord</label>'
        . '<input id="password" type="password" name="password" autocomplete="current-password" required>'
        . flow_villkor_checkbox_html()
        . '<button type="submit"' . ($solo ? ' class="btn-primary-wide"' : '') . '>Logga in</button></form>'
        . $extras['google']
        . '<p><a href="' . $base . '?login=glomt">Glömt lösenordet?</a></p>'
        . $extras['link']
        . '<p class="login-note"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/></svg>Om tvåstegsverifiering är på för ditt konto behöver du därefter en kod från autentiseringsappen eller en reservkod.</p></div></div>';
}

/** Vänsterpanelen på den delade inloggningsskärmen: märke, app-skiss och en rad om tjänsten. Bara dekor (aria-hidden utom märket). */
function flow_login_side_html(array $brand): string
{
    return '<aside class="login-side"><div class="login-brand"><span class="login-mark">'
        . ($brand['logo'] !== '' ? $brand['logo_html'] : e($brand['short'])) . '</span><b>' . e($brand['name']) . '</b></div>'
        . '<div class="login-mini" aria-hidden="true"><div class="s"><i class="a"></i><i></i><i></i><i></i><i style="width:60%"></i><i></i></div>'
        . '<div class="l"><div class="on"><b></b><em></em></div><div><b></b><em></em></div><div><b></b><em></em></div><div><b></b><em></em></div><div><b></b><em></em></div><div><b></b><em></em></div></div>'
        . '<div class="r"><b></b><em></em><em></em><em></em><em></em><em></em><em></em><em></em><em style="width:60%"></em></div></div>'
        . '<div class="login-claim"><h2>Allt om kunderna, på ett ställe.</h2>'
        . '<p>' . e((string) ($brand['login_claim'] ?? '')) . '</p></div></aside>';
}

/** Hela sidan, delad skärm (docs/design.md) med märkets namn. $body ersätter rutan (MFA-steget). */
function flow_pwlogin_render(string $view, ?string $error = null, ?string $notice = null, int $waitUntil = 0, string $token = '', ?string $body = null): void
{
    if (!function_exists('flow_error_html') || !function_exists('flow_font_link_tags') || !function_exists('flow_critical_css')) {
        require_once __DIR__ . '/layout.php';
    }
    $brand = flow_brand();
    $solo = flow_login_solo();
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="sv" class="' . e(function_exists('flow_theme_class') ? flow_theme_class() : 'theme-light') . '"><head>'
        . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="robots" content="noindex, nofollow">'
        . flow_brand_head_icons_html()
        . '<title>' . e($brand['title']) . '</title><style>' . flow_critical_css() . '</style>'
        . '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/tokens-apple-dark.css')) . '">'
        . '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/tokens.css')) . '">'
        . '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/app.css')) . '">'
        . implode('', array_map(static fn (string $cssPart): string => '<link rel="stylesheet" href="' . e(flow_asset_url($cssPart)) . '">', flow_css_parts('assets/css/app.css')))
        . flow_font_link_tags()
        . '</head><body class="page-login ' . ($solo ? 'login-solo' : 'login-split') . '">'
        . ($solo ? '' : flow_login_side_html($brand))
        . '<main class="login-main">'
        . ($solo ? flow_login_logo_html() : '')
        . ($body ?? flow_pwlogin_html($view, $error, $notice, $waitUntil, $token))
        . '</main>' . ($solo ? '' : '<p class="login-legal">© ' . date('Y') . ' ' . e($brand['name']) . '</p>')
        . '<script>(function(){var f=document.querySelector(\'[data-js="login"]\');if(!f)return;var b=f.querySelector(\'button[type="submit"]\');'
        . 'var u=parseInt(f.getAttribute("data-wait-until")||"0",10)||0;function t(){var r=u-Math.floor(Date.now()/1000);if(b)b.disabled=r>0;return r;}'
        . 'if(t()<=0)return;var i=setInterval(function(){if(t()<=0)clearInterval(i);},200);})();</script></body></html>';
}

/** Grinden på en värd med e-postinloggning när ingen är inloggad. Avslutar alltid förfrågan. */
function flow_pwlogin_gate(): never
{
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? (string) ($_POST['action'] ?? '') : '';
    $view = (string) ($_GET['login'] ?? '');
    if (!flow_host_accepts_account_flows()) {
        // Bara inloggning och MFA på den här värden: glömt, återställ och aktivera hör till den delade värden.
        if (in_array($post, ['account_activate', 'password_forgot', 'password_reset'], true)) {
            $post = '';
        }
        if (in_array($view, ['aktivera', 'glomt', 'aterstall', 'lank'], true)) {
            $view = 'login';
        }
    }
    $error = null;
    $notice = null;
    $waitUntil = 0;
    $token = '';
    $status = 200;
    if ($post === 'account_activate' || ($post === '' && $view === 'aktivera')) {
        require_once __DIR__ . '/account_invite.php';
        flow_invite_gate($post); // aktiveringslänk för nytt konto
    }
    if (in_array($post, ['signup', 'signup_confirm'], true) || ($post === '' && in_array($view, ['skapa', 'bekrafta'], true))) {
        require_once __DIR__ . '/signup.php';
        flow_signup_gate($post, $view); // självregistrering (KOM-64): 404 när signup_open är av eller värden inte är delad
    }
    if ($post === 'signup_google_finish' || ($post === '' && $view === 'google')) {
        require_once __DIR__ . '/signup.php';
        flow_signup_google_gate($post); // «Fortsätt med Google»: 404 när flaggan, konfigen eller värden saknas
    }
    if ($view === 'avbryt') {
        flow_mfa_session_write(null);
        $view = 'login';
    }
    $mfaPost = in_array($post, ['mfa_verify', 'mfa_enroll'], true);
    if ($post !== '' && in_array($post, ['login_email', 'password_forgot', 'password_reset', 'mfa_verify', 'mfa_enroll'], true) && !flow_csrf_ok()) {
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => 'Ogiltig session. Ladda om sidan.'], 419);
        }
        $error = 'Ogiltig session. Ladda om sidan.';
        $status = 419;
        $view = $post === 'password_forgot' ? 'glomt' : ($post === 'password_reset' ? 'lank' : 'login');
    } elseif ($mfaPost || ($post === '' && in_array($view, ['', 'login', 'mfa'], true))) {
        // Rätt lösenord väntar på TOTP eller reservkod. Utan väntande steg: inloggningsrutan (en MFA-post har gått ut).
        $pending = flow_mfa_pending();
        if ($pending !== null) {
            flow_mfa_gate($post, $pending);
        }
        if ($mfaPost) {
            $error = FLOW_MFA_EXPIRED;
            $status = 401;
            if (flow_wants_json()) {
                flow_json(['ok' => false, 'error' => $error], 401);
            }
        }
        $view = 'login';
        $waitUntil = (int) (flow_auth_throttle_state()['until'] ?? 0);
    } elseif ($post === 'login_email' && !flow_villkor_posted()) {
        // Utan bock: ingen kontroll av lösenordet och ingen räkning i spärrarna.
        $error = FLOW_VILLKOR_MISSING;
        $status = 422;
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => $error], 422);
        }
        $view = 'login';
    } elseif ($post === 'login_email') {
        $attempt = flow_pwlogin_attempt((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
        $waitUntil = (int) ($attempt['until'] ?? 0);
        if (!empty($attempt['ok']) && is_array($attempt['row'] ?? null)) {
            // TOTP (eller tvingad registrering) först när kontot har eller kräver MFA. Ingen kaka och ingen bindning till kunden här.
            $mfa = flow_mfa_begin($attempt['row'], null, true); // villkoren är bockade här, annars nekades inloggningen ovan
            if ($mfa === 'pending') {
                if (flow_wants_json()) {
                    flow_json(['ok' => false, 'mfa' => true, 'error' => 'Ange koden från autentiseringsappen.'], 401);
                }
                flow_redirect(flow_url('index.php?login=mfa'), 303);
            }
            if ($mfa === 'none') {
                // MFA är inte påslaget för kontot: inloggad direkt efter lösenordet.
                $to = flow_mfa_login_direct($attempt['row']);
                if ($to !== null) {
                    flow_villkor_record($attempt['row']);
                    if (flow_wants_json()) {
                        flow_json(['ok' => true] + (isset($GLOBALS['_FLOW_HANDOFF_URL']) ? ['redirect' => $to] : []));
                    }
                    flow_login_redirect_after_post($to);
                }
                $attempt['error'] = FLOW_PWLOGIN_BUSY;
            } else {
                $attempt['error'] = FLOW_MFA_BUSY;
            }
        }
        $error = (string) ($attempt['error'] ?? FLOW_PWLOGIN_GENERIC);
        $status = 401;
        if (flow_wants_json()) {
            flow_json(['ok' => false, 'error' => $error, 'wait' => max(0, $waitUntil - flow_auth_now())], 401);
        }
        $view = 'login';
    } elseif ($post === 'password_forgot') {
        flow_pwlogin_forgot((string) ($_POST['email'] ?? ''));
        $notice = FLOW_PWLOGIN_FORGOT_SENT;
        $view = 'glomt';
    } elseif ($post === 'password_reset') {
        $token = (string) ($_POST['token'] ?? '');
        $done = flow_pwlogin_reset($token, (string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''));
        if (!empty($done['ok'])) {
            $notice = 'Lösenordet är bytt. Logga in med det nya lösenordet.';
            $view = 'login';
        } else {
            $error = (string) $done['error'];
            $view = !empty($done['bad_link']) ? 'lank' : 'aterstall';
            $status = 422;
        }
    } elseif ($view === 'aterstall') {
        // Klient som lämnat &amp; okodat i länken ger amp;token (samma reserv som inbjudan). Valideras som vanligt.
        $token = (string) ($_GET['token'] ?? $_GET['amp;token'] ?? '');
        if (flow_pwlogin_reset_row($token) === null) {
            $error = FLOW_PWLOGIN_BAD_LINK;
            $view = 'lank';
        }
    } elseif ($view !== 'glomt') {
        $view = 'login';
        $waitUntil = (int) (flow_auth_throttle_state()['until'] ?? 0);
    }
    if (flow_wants_json()) {
        flow_json(['ok' => false, 'error' => 'Logga in först.'], 401);
    }
    http_response_code($status);
    flow_pwlogin_render($view, $error, $notice, $waitUntil, $token);
    exit;
}
