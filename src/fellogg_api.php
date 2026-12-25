<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/rate_file.php';
flow_deny_if_direct(__FILE__);

/** Tak per kund för godkända anrop (ett fast minutfönster). Över taket: 429 utan databasläsning. */
const FLOW_FELLOGG_API_PER_MINUTE = 60;

/**
 * Läsande fellogg för agenter: GET index.php?p=api&r=fellogg med `Authorization: Bearer <token>`.
 * Förväntad SHA-256 (hex) står i config `fellogg_api_sha256` (en sträng eller en lista med högst 5, en per agent). Saknas den är vägen avstängd (404).
 * Ingen session, inga kakor, inga SQL-skrivningar (ingen loggning av anropet, ingen webhook, ingen tick, ingen ensure).
 * Enda skrivningen är anropsräknaren i data/.private/rate/ (src/rate_file.php).
 * Tenant som hook.php: från värdnamnet, aldrig från anropet. Ut går bara en vitlista av fält, maskade och kapade.
 */

/** Sant för index.php?p=api&r=fellogg och r=kodflytt_status (skrivskyddad status för kodflytten, src/auth_kodflytt.php). */
function flow_fellogg_api_request(): bool
{
    return (string) ($_GET['p'] ?? '') === 'api' && in_array((string) ($_GET['r'] ?? ''), ['fellogg', 'kodflytt_status'], true);
}

/** Före bootstrap: ingen session och tenant som för en webhook. */
function flow_fellogg_api_prepare(): void
{
    if (!flow_fellogg_api_request()) {
        return;
    }
    $GLOBALS['FLOW_NO_SESSION'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_WEBHOOK_TENANT'] = true; // tenant från värdnamnet (src/tenant.php), aldrig från ett fält i anropet
    $GLOBALS['_FLOW_FELLOGG_API'] = true;
}

/** Efter bootstrap: svarar och avslutar. Gör inget för andra sidor. */
function flow_fellogg_api_enforce(): void
{
    if (empty($GLOBALS['_FLOW_FELLOGG_API']) || !flow_fellogg_api_request()) {
        return;
    }
    $GLOBALS['_FLOW_TIMING_LOG_DONE'] = true; // ett långsamt anrop skrivs inte till log_lines
    [$status, $body] = flow_fellogg_api_response($_SERVER, $_GET, $_POST);
    if (!headers_sent()) {
        header_remove('Set-Cookie');
        http_response_code($status);
        foreach (flow_fellogg_api_headers($status) as $line) {
            header($line);
        }
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'HEAD') {
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

/** @return list<string> */
function flow_fellogg_api_headers(int $status): array
{
    $out = [
        'Content-Type: application/json; charset=utf-8',
        'Cache-Control: no-store',
        'X-Content-Type-Options: nosniff',
        'X-Robots-Tag: noindex',
    ];
    if ($status === 405) {
        $out[] = 'Allow: GET, HEAD';
    }
    if ($status === 429) {
        $out[] = 'Retry-After: 60';
    }

    return $out;
}

/**
 * Förväntade hashar ur config: en sträng eller en lista med högst 5 (en per agent). Ogiltiga poster ignoreras.
 * Tom lista = vägen avstängd.
 *
 * @return list<string>
 */
function flow_fellogg_api_expected(): array
{
    $cfg = function_exists('flow_config') ? (flow_config()['fellogg_api_sha256'] ?? null) : null;
    $items = is_array($cfg) ? array_slice(array_values($cfg), 0, 5) : [$cfg];

    return array_values(array_filter($items, static fn ($h): bool => is_string($h) && preg_match('/\A[0-9a-f]{64}\z/', $h) === 1));
}

/** Token ur Authorization: Bearer eller X-Fellogg-Token, aldrig ur query eller body. */
function flow_fellogg_api_bearer(array $server): string
{
    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (is_string($server[$key] ?? null) && trim($server[$key]) !== '') {
            $header = trim($server[$key]);
            break;
        }
    }
    if ($header === '' && $server === $_SERVER && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            if (strtolower((string) $name) === 'authorization' && is_string($value)) {
                $header = trim($value);
            }
        }
    }

    if (preg_match('/\ABearer +([A-Za-z0-9._~+\/=-]{1,512})\z/', $header, $m) === 1) {
        return $m[1];
    }
    // Reserv när Loopia/Apache inte släpper fram Authorization till PHP: samma token i X-Fellogg-Token (bara header).
    $alt = is_string($server['HTTP_X_FELLOGG_TOKEN'] ?? null) ? trim($server['HTTP_X_FELLOGG_TOKEN']) : '';
    if ($alt === '' && $server === $_SERVER && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            if (strtolower((string) $name) === 'x-fellogg-token' && is_string($value)) {
                $alt = trim($value);
            }
        }
    }

    return preg_match('/\A[A-Za-z0-9._~+\/=-]{1,512}\z/', $alt) === 1 ? $alt : '';
}

/**
 * Hela svaret som [status, kropp]. Ordning: avstängd, metod, otillåtna fält (token i query eller body läses aldrig), token, parametrar.
 *
 * @param array<string, mixed> $server
 * @param array<string, mixed> $get
 * @param array<string, mixed> $post
 * @return array{0:int, 1:array<string, mixed>}
 */
function flow_fellogg_api_response(array $server, array $get, array $post): array
{
    $expected = flow_fellogg_api_expected();
    if ($expected === []) {
        return [404, ['ok' => false, 'error' => 'Finns inte.']];
    }
    $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? ''));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return [405, ['ok' => false, 'error' => 'Använd GET.']];
    }
    $kodflytt = (string) ($get['r'] ?? '') === 'kodflytt_status';
    $allowed = $kodflytt ? ['p', 'r'] : ['p', 'r', 'limit', 'since', 'fingerprint', 'surface'];
    if ($post !== [] || array_diff(array_keys($get), $allowed) !== []) {
        return [400, ['ok' => false, 'error' => 'Okänd parameter. Token bara i headern Authorization: Bearer eller X-Fellogg-Token.']];
    }
    $given = flow_fellogg_api_bearer($server);
    $match = false;
    $digest = hash('sha256', $given);
    foreach ($expected as $e) { // går igenom alla, ingen tidig utgång
        $match = hash_equals($e, $digest) || $match;
    }
    if ($given === '' || !$match) {
        return [401, ['ok' => false, 'error' => 'Fel token.']];
    }
    $params = flow_fellogg_api_params($get);
    if ($params === null) {
        return [400, ['ok' => false, 'error' => 'Ogiltig parameter.']];
    }
    try {
        $tenant = flow_tenant_param();
        // Räknas först efter rätt token, så att ett felaktigt anrop inte kan stänga ute agenterna.
        if (!flow_rate_file_take('fellogg-api-t' . (int) $tenant, [60 => FLOW_FELLOGG_API_PER_MINUTE])) {
            return [429, ['ok' => false, 'error' => 'För många anrop. Vänta en minut.']];
        }
        if ($kodflytt) {
            // Skrivskyddad: auth-butiken läses, inga ensure/DDL. Samma token och tak som fellogg.
            $pdo = flow_auth_store_pdo();
            if (!$pdo instanceof PDO) {
                return [500, ['ok' => false, 'error' => 'Något gick fel.']];
            }
            require_once __DIR__ . '/auth_kodflytt.php';

            return [200, ['ok' => true, 'tenant' => $tenant, 'kodflytt' => flow_auth_kodflytt_status($pdo, $tenant)]];
        }
        require_once __DIR__ . '/logg/LogDomain.php';
        $rows = flow_log_app_error_newest($params['limit'], $params['since'], $params['fingerprint'], $params['surface']);
        $secrets = flow_fellogg_api_secrets();
        $out = array_map(static fn (array $row): array => flow_fellogg_api_row($row, $secrets), $rows);
    } catch (Throwable) {
        return [500, ['ok' => false, 'error' => 'Något gick fel.']];
    }

    return [200, ['ok' => true, 'tenant' => $tenant, 'count' => count($out), 'rows' => $out]];
}

/**
 * @param array<string, mixed> $get
 * @return array{limit:int, since:string, fingerprint:string, surface:string}|null
 */
function flow_fellogg_api_params(array $get): ?array
{
    foreach (['limit', 'since', 'fingerprint', 'surface'] as $key) {
        if (isset($get[$key]) && !is_string($get[$key])) {
            return null;
        }
    }
    $limit = 50;
    if (isset($get['limit'])) {
        if (preg_match('/\A[0-9]{1,3}\z/', $get['limit']) !== 1 || (int) $get['limit'] < 1 || (int) $get['limit'] > 200) {
            return null;
        }
        $limit = (int) $get['limit'];
    }
    $since = '';
    if (isset($get['since'])) {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2})(:\d{2})?)?\z/', $get['since'], $m) !== 1) {
            return null;
        }
        $since = $m[1] . ' ' . (($m[2] ?? '') !== '' ? $m[2] . (($m[3] ?? '') !== '' ? $m[3] : ':00') : '00:00:00');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $since);
        if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d H:i:s') !== $since) {
            return null; // 2026-02-30 och 25:00 avvisas
        }
    }
    $fingerprint = '';
    if (isset($get['fingerprint'])) {
        $fingerprint = strtolower($get['fingerprint']);
        if (preg_match('/\A[0-9a-f]{4,64}\z/', $fingerprint) !== 1) {
            return null;
        }
    }
    $surface = '';
    if (isset($get['surface'])) {
        $surface = $get['surface'];
        if (preg_match('/\A[a-z0-9_.-]{1,40}\z/', $surface) !== 1) {
            return null;
        }
    }

    return ['limit' => $limit, 'since' => $since, 'fingerprint' => $fingerprint, 'surface' => $surface];
}

/** Webhook-hemligheten (nyckel och adress), som flow_fellogg_get maskar. @return list<string> */
function flow_fellogg_api_secrets(): array
{
    $path = function_exists('flow_einstein_webhook_secret_path') ? flow_einstein_webhook_secret_path() : '';
    if ($path === '' || !is_file($path)) {
        return [];
    }
    $secret = json_decode((string) @file_get_contents($path), true);
    $out = [];
    foreach (['key', 'url'] as $key) {
        $value = is_array($secret) ? trim((string) ($secret[$key] ?? '')) : '';
        if (strlen($value) >= 6) {
            $out[] = $value;
        }
    }

    return $out;
}

/**
 * Maskning för allt som går ut: webhook-hemligheten och sedan den gemensamma flow_log_mask_strict (src/security.php). Kapas till 500 tecken.
 *
 * @param list<string> $secrets
 */
function flow_fellogg_api_mask(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        $text = str_replace($secret, '[hemlighet]', $text);
    }
    $text = flow_log_mask_strict($text);

    return function_exists('mb_substr') ? mb_substr($text, 0, 500, 'UTF-8') : substr($text, 0, 500);
}

/**
 * En rad ur vitlistan. Stack, sökvägens query, användare, aktör, IP, kakor och annat fritt innehåll tas aldrig med.
 *
 * @param array<string, mixed> $row
 * @param list<string> $secrets
 * @return array<string, mixed>
 */
function flow_fellogg_api_row(array $row, array $secrets): array
{
    $text = static fn (mixed $v): string => is_scalar($v) ? flow_fellogg_api_mask(trim((string) $v), $secrets) : '';
    $fp = strtolower(trim((string) (is_scalar($row['fingerprint'] ?? null) ? $row['fingerprint'] : '')));
    $out = [
        'time' => $text($row['time'] ?? $row['at'] ?? ''),
        'fingerprint' => preg_match('/\A[0-9a-f]{4,64}\z/', $fp) === 1 ? $fp : '',
        'surface' => $text($row['surface'] ?? ''),
        'message' => $text($row['message'] ?? ''),
        'file' => $text($row['file'] ?? ''),
        'line' => is_numeric($row['line'] ?? null) ? max(0, (int) $row['line']) : 0,
    ];
    if (is_numeric($row['count'] ?? null)) {
        $out['count'] = max(0, (int) $row['count']);
    }
    foreach (['status', 'http_status'] as $key) {
        if (is_numeric($row[$key] ?? null) && (int) $row[$key] >= 100 && (int) $row[$key] <= 599) {
            $out['http_status'] = (int) $row[$key];
            break;
        }
    }
    $method = strtoupper(trim((string) (is_scalar($row['method'] ?? null) ? $row['method'] : '')));
    if (preg_match('/\A[A-Z]{1,16}\z/', $method) === 1) {
        $out['method'] = $method;
    }
    $action = trim((string) (is_scalar($row['action'] ?? null) ? $row['action'] : ''));
    if (preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $action) === 1) {
        $out['action'] = $text($action);
    }
    $query = parse_url((string) (is_scalar($row['path'] ?? null) ? $row['path'] : ''), PHP_URL_QUERY);
    if (is_string($query) && $query !== '') {
        parse_str($query, $q);
        $page = is_string($q['p'] ?? null) ? $q['p'] : '';
        if (preg_match('/\A[a-z0-9_.-]{1,40}\z/', $page) === 1) {
            $out['page'] = $page;
        }
    }

    // #1486: SQL utan värden och anroparens fil:rad vid «Illegal mix of collations». Bara när anroparen har formen fil:rad.
    $sqlNorm = trim((string) (is_scalar($row['sql_norm'] ?? null) ? $row['sql_norm'] : ''));
    $sqlCaller = trim((string) (is_scalar($row['sql_caller'] ?? null) ? $row['sql_caller'] : ''));
    if ($sqlNorm !== '') {
        $out['sql_norm'] = $text(substr($sqlNorm, 0, 640));
    }
    if (preg_match('/\A[\w.\/-]{1,200}:\d{1,6}\z/', $sqlCaller) === 1) {
        $out['sql_caller'] = $sqlCaller;
    }

    return $out;
}
