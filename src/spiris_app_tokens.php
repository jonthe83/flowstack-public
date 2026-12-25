<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/isolation.php';
require_once __DIR__ . '/tenant_secrets.php';
require_once __DIR__ . '/spiris_app_config.php';

/**
 * Spiris-token för Flowstacks gemensamma app, en rad per kund i tenant_secrets ('spiris_app_tokens', platt:
 * refresh_token, access_token, expires_at, scope, connected_at, connection_id, rejected_refresh_sha256, rejected_at, retry_after).
 * Vilande utan data/.private/secrets/spiris-app.json (src/spiris_app_config.php). Raderna för Fortnox rörs aldrig.
 * Kundens id kommer alltid ur den aktuella tenant-kontexten (flow_secret_*), aldrig ur en parameter.
 * Ingen filreserv: går SQL inte att skriva efter en rotation får kunden koppla om. Utan Client ID/Secret
 * (flow_spiris_app_configured) läser och skriver ingenting och ingen HTTP går. Isolationsläge: otillgängligt.
 */

const FLOW_SPIRIS_APP_SECRET = 'spiris_app_tokens';
const FLOW_SPIRIS_APP_ACCOUNT = 'App';
const FLOW_SPIRIS_APP_ROW_KEYS = ['refresh_token', 'access_token', 'expires_at', 'scope', 'connected_at', 'connection_id', 'rejected_refresh_sha256', 'rejected_at', 'retry_after'];

/**
 * @return array{status: string, row: array<string, mixed>} status: ok, missing, unavailable (även ej konfigurerat), error
 */
function flow_spiris_app_tokens_state(bool $fresh = false): array
{
    if (!flow_spiris_app_configured() || flow_isolation_active()) {
        return ['status' => 'unavailable', 'row' => []];
    }
    if ($fresh) {
        flow_secret_reopen_pdo();
    }
    $r = $fresh ? flow_secret_lookup(FLOW_SPIRIS_APP_SECRET, false) : flow_secret_lookup_cached(FLOW_SPIRIS_APP_SECRET);
    if ($r['status'] === 'ok' && $fresh) {
        flow_secret_cache_reset(FLOW_SPIRIS_APP_SECRET);
    }
    $row = $r['status'] === 'ok' && is_array($r['value']) ? array_intersect_key($r['value'], array_flip(FLOW_SPIRIS_APP_ROW_KEYS)) : [];

    return ['status' => $r['status'], 'row' => $row];
}

/** @return array<string, mixed> aktuella kundens rad, [] när den saknas, är rensad eller vägen är avstängd. */
function flow_spiris_app_tokens_load(bool $fresh = false): array
{
    return flow_spiris_app_tokens_state($fresh)['row'];
}

/** Trimmad sträng, '' för allt som inte är en sträng (en rad ur SQL kan innehålla vad som helst). */
function flow_spiris_app_str(mixed $v): string
{
    return is_string($v) ? trim($v) : '';
}

/** Sant när aktuella kunden har ett refresh-token som inte är avvisat (kopplad). */
function flow_spiris_app_tokens_present(): bool
{
    $row = flow_spiris_app_tokens_load();
    $refresh = flow_spiris_app_str($row['refresh_token'] ?? null);
    $rejected = flow_spiris_app_str($row['rejected_refresh_sha256'] ?? null);

    return $refresh !== '' && !($rejected !== '' && hash_equals($rejected, hash('sha256', $refresh)));
}

/**
 * Anslutnings-id: slumpas vid varje lyckad anslutning (callbacken, PR 2) och följer raden (refresh behåller det).
 * '' för en rad utan giltigt id.
 */
function flow_spiris_app_connection_id(bool $fresh = false): string
{
    $id = flow_spiris_app_str(flow_spiris_app_tokens_load($fresh)['connection_id'] ?? null);

    return preg_match('/\A[0-9a-f]{16}\z/', $id) === 1 ? $id : '';
}

/**
 * Skriver raden utan lås: anroparen (callbacken, refresh) tar flow_spiris_app_tokens_with_lock runt save, så den inte
 * skriver över ett refresh som roterats under tiden.
 *
 * @param array<string, mixed> $row
 */
function flow_spiris_app_tokens_save(array $row): bool
{
    if (!flow_spiris_app_configured() || flow_isolation_active()) {
        return false;
    }
    flow_secret_reopen_pdo();
    if (flow_secret_put(FLOW_SPIRIS_APP_SECRET, array_intersect_key($row, array_flip(FLOW_SPIRIS_APP_ROW_KEYS)))) {
        return true;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('spiris', 'Spiris-apptoken kunde inte sparas i tenant_secrets (ingen filreserv)');
    }

    return false;
}

/** Ta bort kopplingen: en befintlig rad skrivs som [] (data döljs, raderas inte). Utan konfig, isolationsläge eller rad skrivs inget. */
function flow_spiris_app_tokens_clear(): bool
{
    if (!flow_spiris_app_configured() || flow_isolation_active()) {
        return false;
    }
    flow_secret_reopen_pdo();
    $r = flow_secret_lookup(FLOW_SPIRIS_APP_SECRET, false);
    if ($r['status'] === 'missing') {
        return true; // inget att rensa, ingen rad och ingen DDL
    }

    return $r['status'] === 'ok' && flow_secret_put(FLOW_SPIRIS_APP_SECRET, []);
}

/** Kundens egen Spiris-mapp: data/.private/tenants/{id}/spiris. Aldrig en annan kunds mapp. */
function flow_spiris_tenant_dir(): string
{
    return flow_data_dir() . '/tenants/' . flow_tenant_private_id() . '/spiris';
}

/** Ett refresh-anrop i taget per kund (flock i kundens egen Spiris-mapp). */
function flow_spiris_app_tokens_with_lock(callable $fn): mixed
{
    $dir = flow_spiris_tenant_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Spiris-tokenmappen kunde inte skapas');
    }
    $fh = @fopen($dir . '/spiris-app-tokens.lock', 'c');
    if ($fh === false) {
        throw new RuntimeException('Spiris-tokenlåset kunde inte öppnas');
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        throw new RuntimeException('Spiris-tokenlåset kunde inte tas');
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Tar bort allt hemligt ur en text som kan hamna i fel eller logg: Basic-strängen, client_secret, kod, verifier, tokens. */
function flow_spiris_app_scrub(string $text, array $secrets = []): string
{
    $cfg = flow_spiris_app_config();
    if ($cfg !== []) {
        $secrets[] = $cfg['client_secret'];
        $secrets[] = base64_encode($cfg['client_id'] . ':' . $cfg['client_secret']);
    }
    $secrets = array_values(array_filter($secrets, static fn ($v): bool => is_string($v) && $v !== ''));
    usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

    return $secrets === [] ? $text : str_replace($secrets, '***', $text);
}

/**
 * Ett POST (formulärkropp) mot Spiris token-endpoint med den gemensamma appens Basic-auth. HTTPS, 10 s, svar högst 64 kB.
 * I test: $GLOBALS['_FLOW_SPIRIS_APP_HTTP'] (callable(url, form, authHeader): array{code,body}); inga nätverksanrop.
 *
 * @param array<string, string> $form
 * @return array{raw: string|false, code: int, errno: int}
 */
function flow_spiris_app_http_post(string $url, array $form): array
{
    $cfg = flow_spiris_app_config();
    if ($cfg === [] || flow_isolation_active() || !str_starts_with($url, 'https://identity.vismaonline.com/connect/')) {
        return ['raw' => false, 'code' => 0, 'errno' => 0];
    }
    $auth = 'Authorization: Basic ' . base64_encode($cfg['client_id'] . ':' . $cfg['client_secret']);
    $stub = $GLOBALS['_FLOW_SPIRIS_APP_HTTP'] ?? null;
    if (is_callable($stub)) {
        $r = $stub($url, $form, $auth);

        return ['raw' => (string) ($r['body'] ?? ''), 'code' => (int) ($r['code'] ?? 0), 'errno' => 0];
    }
    $t = flow_integration_run('spiris', 'oauth', $url, static function () use ($url, $form, $auth): array {
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => [$auth, 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        // Anslutningen ligger kvar: raden sparas efteråt.
        $ok = flow_isolation_curl_exec($ch, 'spiris');
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        return ['raw' => $ok === true ? $body : false, 'code' => $code, 'errno' => $errno];
    }, ['raw' => false, 'code' => 0, 'errno' => 0]);

    return is_array($t) ? $t : ['raw' => false, 'code' => 0, 'errno' => 0];
}

/**
 * POST mot Spiris token-endpoint (flow_spiris_app_http_post). Svaret innehåller aldrig råkroppen: bara ok, status,
 * tokens, error (kort kod) och detail (orsak utan hemligheter).
 *
 * @param array<string, string> $form
 * @return array<string, mixed>
 */
function flow_spiris_app_token_request(array $form): array
{
    if (flow_spiris_app_config() === [] || flow_isolation_active()) {
        return ['ok' => false, 'transient' => true, 'status' => 0, 'detail' => 'otillgängligt'];
    }
    $t = flow_spiris_app_http_post(FLOW_SPIRIS_APP_TOKEN_URL, $form);
    $code = (int) ($t['code'] ?? 0);
    if (!is_string($t['raw'] ?? null) || $code === 0) {
        return ['ok' => false, 'transient' => true, 'status' => 0, 'detail' => 'nätverksfel ' . (int) ($t['errno'] ?? 0)];
    }
    $data = json_decode($t['raw'], true);
    $data = is_array($data) ? $data : [];
    $err = is_string($data['error'] ?? null) && preg_match('/\A[a-z_]{1,40}\z/', $data['error']) === 1 ? $data['error'] : '';
    if ($code === 429 || $code >= 500) {
        return ['ok' => false, 'transient' => true, 'status' => $code, 'error' => $err, 'detail' => 'HTTP ' . $code];
    }
    $access = flow_spiris_app_str($data['access_token'] ?? null);
    if ($code >= 400 || $access === '') {
        return ['ok' => false, 'transient' => false, 'status' => $code, 'error' => $err, 'detail' => 'HTTP ' . $code . ($err !== '' ? ' ' . $err : '')];
    }
    $scope = flow_spiris_app_str($data['scope'] ?? null);

    return [
        'ok' => true, 'status' => $code, 'access_token' => $access,
        'refresh_token' => flow_spiris_app_str($data['refresh_token'] ?? null),
        'expires_in' => (int) ($data['expires_in'] ?? 3600),
        'scope' => strlen($scope) <= 300 ? $scope : '',
    ];
}

/**
 * Växlar ett refresh-token mot den gemensamma appens nycklar. I test: stubben $GLOBALS['_FLOW_SPIRIS_OAUTH'].
 *
 * @return array<string, mixed>
 */
function flow_spiris_app_exchange_refresh(string $refresh): array
{
    if (isset($GLOBALS['_FLOW_SPIRIS_OAUTH']) && is_callable($GLOBALS['_FLOW_SPIRIS_OAUTH'])) {
        $r = ($GLOBALS['_FLOW_SPIRIS_OAUTH'])($refresh, FLOW_SPIRIS_APP_ACCOUNT);

        return is_array($r) ? $r : ['ok' => false, 'transient' => true, 'status' => 0];
    }

    return flow_spiris_app_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
}

/**
 * Access-token för aktuella kunden. Access återanvänds till 90 s före utgång, roterat refresh sparas direkt,
 * ett avvisat refresh märks (sha256) och skickas aldrig igen. Tokens loggas aldrig.
 *
 * @param callable(string):array<string, mixed> $exchange
 */
function flow_spiris_app_oauth_refresh(callable $exchange): string
{
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('spiris');
        throw new LogicException('Spiris är avstängt under sammanslagning och import.');
    }
    if (!flow_spiris_app_configured() || flow_isolation_active()) {
        throw new Exception('Spiris-appen är inte konfigurerad eller otillgänglig'); // före låset: ingen låsfil skapas
    }

    return flow_spiris_app_tokens_with_lock(static function () use ($exchange): string {
        $state = flow_spiris_app_tokens_state(true);
        if ($state['status'] !== 'ok') {
            // Raden saknas, kan inte läsas eller isolationsläge: aldrig ett refresh härifrån.
            throw new Exception($state['status'] === 'missing' ? 'Spiris är inte kopplat' : 'Ingen kontakt med Spiris-token i databasen (' . $state['status'] . ')');
        }
        $row = $state['row'];
        $now = time();
        $access = flow_spiris_app_str($row['access_token'] ?? null);
        if ($access !== '' && (int) ($row['expires_at'] ?? 0) > $now + 90) {
            return $access;
        }
        $refresh = flow_spiris_app_str($row['refresh_token'] ?? null);
        if ($refresh === '') {
            throw new Exception('Spiris är inte kopplat');
        }
        $rejected = flow_spiris_app_str($row['rejected_refresh_sha256'] ?? null);
        if ($rejected !== '' && hash_equals($rejected, hash('sha256', $refresh))) {
            throw new Exception('Spiris behöver kopplas om');
        }
        if ((int) ($row['retry_after'] ?? 0) > $now) {
            throw new Exception('Spiris svarar inte just nu'); // backoff: ingen HTTP förrän retry_after
        }
        $exchanged = $exchange($refresh);
        if (!is_array($exchanged)) {
            $exchanged = ['ok' => false, 'transient' => true, 'status' => 0];
        }
        $status = (int) ($exchanged['status'] ?? 0);
        $transient = !empty($exchanged['transient']) || $status === 0 || $status === 429 || $status >= 500;
        $newAccess = flow_spiris_app_str($exchanged['access_token'] ?? null);
        if (!empty($exchanged['ok']) && $newAccess !== '') {
            // Visma roterar refresh-token vid varje refresh: det senaste sparas alltid, under låset.
            $rotated = flow_spiris_app_str($exchanged['refresh_token'] ?? null);
            if ($rotated !== '') {
                $row['refresh_token'] = $rotated;
            }
            $row['access_token'] = $newAccess;
            $ttl = (int) ($exchanged['expires_in'] ?? 0);
            $row['expires_at'] = $now + ($ttl > 0 ? $ttl : 3600);
            unset($row['rejected_refresh_sha256'], $row['rejected_at'], $row['retry_after']);
            if (!flow_spiris_app_tokens_save($row)) {
                throw new Exception('Spiris-token kunde inte sparas');
            }

            return $newAccess;
        }
        if ($transient || ($exchanged['error'] ?? '') !== 'invalid_grant') {
            // Bara ett definitivt invalid_grant märker raden; allt annat loggar orsaken och lämnar refresh orört.
            // invalid_client (fel appnyckel hos oss) väntar 15 min, allt annat (429/5xx/nätfel/okänt) 1 min: ingen HTTP under tiden.
            $detail = flow_spiris_app_str($exchanged['detail'] ?? null) ?: flow_spiris_app_str($exchanged['error'] ?? null) ?: 'HTTP ' . $status;
            $secrets = [$refresh, $access, $newAccess, flow_spiris_app_str($exchanged['refresh_token'] ?? null)];
            $detail = substr(flow_spiris_app_scrub($detail, $secrets), 0, 120);
            $wait = ($exchanged['error'] ?? '') === 'invalid_client' ? 900 : 60;
            $row['retry_after'] = $now + $wait;
            flow_spiris_app_tokens_save($row);
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('spiris', 'Spiris OAuth (app): ' . $detail);
            }
            throw new Exception('Ingen kontakt med Spiris OAuth (' . $detail . ')');
        }
        $row['rejected_refresh_sha256'] = hash('sha256', $refresh);
        $row['rejected_at'] = $now;
        unset($row['retry_after']);
        flow_spiris_app_tokens_save($row);
        throw new Exception('Spiris behöver kopplas om');
    });
}


/** Sant när raden har ett refresh-token som Spiris redan avvisat (invalid_grant): kunden ska koppla om. Ingen HTTP. */
function flow_spiris_app_needs_reconnect(): bool
{
    $row = flow_spiris_app_tokens_load();
    $refresh = flow_spiris_app_str($row['refresh_token'] ?? null);
    $rejected = flow_spiris_app_str($row['rejected_refresh_sha256'] ?? null);

    return $refresh !== '' && $rejected !== '' && hash_equals($rejected, hash('sha256', $refresh));
}

/**
 * Giltigt access-token för aktuella kunden (förnyas under låset när det gått ut eller snart går ut), eller null när
 * kunden inte är kopplad, behöver kopplas om (invalid_grant märks då på raden), Spiris svarar inte eller backoff gäller.
 * Kastar bara LogicException (tyst läge under sammanslagning/import). Används av API-klienten (PR 3).
 */
function flow_spiris_app_access_token(): ?string
{
    try {
        return flow_spiris_app_oauth_refresh('flow_spiris_app_exchange_refresh');
    } catch (LogicException $e) {
        throw $e;
    } catch (Throwable) {
        return null; // orsaken är redan loggad (rensad) i refresh
    }
}

/**
 * Återkallar refresh-token hos Spiris (bästa försök). Sant bara vid HTTP 200 (okänd token ger också 200 med tom kropp).
 * Kastar aldrig; loggar bara status, aldrig token.
 */
function flow_spiris_app_revoke(string $refresh): bool
{
    if ($refresh === '') {
        return false;
    }
    try {
        $t = flow_spiris_app_http_post(FLOW_SPIRIS_APP_REVOKE_URL, ['token' => $refresh, 'token_type_hint' => 'refresh_token']);
        $code = (int) ($t['code'] ?? 0);
        if ($code === 200) {
            return true;
        }
        $why = $code === 0 ? 'nätverksfel ' . (int) ($t['errno'] ?? 0) : 'HTTP ' . $code;
    } catch (Throwable $e) {
        $why = $e::class . ': ' . substr(flow_spiris_app_scrub($e->getMessage(), [$refresh]), 0, 120);
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('spiris', 'Spiris OAuth (app): återkallelsen misslyckades (' . $why . ')');
    }

    return false;
}

/**
 * 401 från Spiris-API:t: ett (och bara ett) tvingat refresh. Har någon annan process redan förnyat (lagrad access skiljer sig från
 * den som gav 401) används den; annars ogiltigförklaras lagrad access under låset och det ordinarie refresh körs (som tar låset själv).
 * Kastar som flow_spiris_app_oauth_refresh ('Spiris behöver kopplas om' när refresh avvisas).
 *
 * @param callable(string):array<string, mixed> $exchange
 */
function flow_spiris_app_force_refresh(string $failedAccess, callable $exchange): string
{
    flow_spiris_app_tokens_with_lock(static function () use ($failedAccess): void {
        $state = flow_spiris_app_tokens_state(true);
        $cur = flow_spiris_app_str($state['row']['access_token'] ?? null);
        if ($state['status'] !== 'ok' || ($cur !== '' && !hash_equals($cur, $failedAccess))) {
            return;
        }
        $row = $state['row'];
        $row['access_token'] = '';
        $row['expires_at'] = 0;
        if (!flow_spiris_app_tokens_save($row)) {
            throw new Exception('Spiris-token kunde inte sparas');
        }
    });

    return flow_spiris_app_oauth_refresh($exchange);
}

/**
 * Ett färskt access-token gav ändå 401: kopplingen duger inte längre. Märker nuvarande refresh som avvisat (som invalid_grant),
 * så kortet visar «behöver kopplas om». Bara om lagrad access fortfarande är den som gav 401 (annars har någon annan förnyat).
 */
function flow_spiris_app_mark_rejected(string $failedAccess): void
{
    try {
        flow_spiris_app_tokens_with_lock(static function () use ($failedAccess): void {
            $row = flow_spiris_app_tokens_state(true)['row'];
            $refresh = flow_spiris_app_str($row['refresh_token'] ?? null);
            if ($refresh === '' || !hash_equals(flow_spiris_app_str($row['access_token'] ?? null), $failedAccess)) {
                return;
            }
            $row['rejected_refresh_sha256'] = hash('sha256', $refresh);
            $row['rejected_at'] = time();
            $row['access_token'] = ''; // annars återanvänds det tills det går ut, före avvisningskontrollen i refresh
            $row['expires_at'] = 0;
            unset($row['retry_after']);
            flow_spiris_app_tokens_save($row);
        });
    } catch (Throwable) {
        // bästa försök; kunden får «behöver kopplas om» ändå
    }
}
