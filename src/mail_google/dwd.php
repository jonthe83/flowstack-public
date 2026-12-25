<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dwd_config.php';
require_once dirname(__DIR__) . '/mail_accounts/DomainProof.php';
require_once dirname(__DIR__) . '/tenant_secrets.php';

/**
 * Google DWD-kärnan (Mejlkonton PR6): JWT-assertion, token med cache i tenant_secrets, HTTP och tunn API-wrapper.
 * Vilande: inga anropare i befintliga flöden. Tenanten skickas in av anroparen (flow_tenant_id()), aldrig ur request.
 * Tvär-tenant: DWD låter tjänstekontot agera som vilken användare som helst i en godkänd domän, så en token utfärdas bara när
 * subjektets domän är verifierad för tenanten (flow_mail_address_domain_allowed). Cachen i tenant_secrets är tenant-scoped via
 * flow_tenant_config_tenant(); därför måste $tenant vara den aktiva tenanten, annars null. Tenant 1 (flow) har ingen DWD.
 * Fake i test: $GLOBALS['_FLOW_GOOGLE_HTTP_FAKE'] (callable(method,url,body,headers): array{code,body}), bara i CLI.
 * Inga utskick härifrån: spärren ligger i transportlagret (flow_google_http), den enda funktionen som skickar HTTP mot Google. Där är skrivande
 * anrop mot Gmail bara POST users/<id>/drafts, och POST users/<id>/messages/send bara medan flow_google_dwd_send_grant() är öppen (den öppnar bara
 * FlowGoogleMailProvider efter send_guard-beslutet). Allt annat skrivande ger code 0 utan anrop, vilken token som än medföljer: en gmail.compose-token
 * (som kan skicka) går alltså inte att använda till utskick förbi adaptern. Flow_google_api har samma tillåtlista som första led.
 * Gräns: PHP har inga privata funktioner; kod i samma process som medvetet öppnar grant eller anropar curl själv kan gå runt (kodgranskning, inte teknik).
 */

const FLOW_GOOGLE_DWD_TOKEN_MARGIN = 120;
const FLOW_GOOGLE_API_HOSTS = ['gmail.googleapis.com', 'www.googleapis.com', 'people.googleapis.com'];

function flow_google_b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Öppnar/stänger spärren för gmail.send-token och för POST messages/send i flow_google_http. Bara FlowGoogleMailProvider::transmit anropar med true, efter send_guard-beslutet, och stänger i finally (efter HTTP-anropet). */
function flow_google_dwd_send_grant(?bool $open = null): bool
{
    static $on = false;
    if ($open !== null) {
        $on = $open;
    }

    return $on;
}

/** Giltig e-post, gemener. Bara Workspace: @gmail.com och @googlemail.com avvisas. Annars null. */
function flow_google_dwd_subject_ok(string $subject): ?string
{
    $s = strtolower(trim($subject));
    $at = strrpos($s, '@');
    if ($at === false || filter_var($s, FILTER_VALIDATE_EMAIL) === false || in_array(substr($s, $at + 1), ['gmail.com', 'googlemail.com'], true)) {
        return null;
    }

    return $s;
}

/** @param list<string> $scopes @return list<string>|null sorterade, unika, bara beslutade omfång; annars null */
function flow_google_dwd_scopes_ok(array $scopes): ?array
{
    $u = array_values(array_unique($scopes));
    sort($u);

    return $u !== [] && array_diff($u, FLOW_GOOGLE_DWD_SCOPES) === [] ? $u : null;
}

/**
 * Signerad JWT (RS256) för jwt-bearer-flödet. Kastar InvalidArgumentException (utan hemligheter i texten) vid ogiltigt subjekt/omfång/nyckel.
 *
 * @param array<string, mixed> $cfg
 * @param list<string> $scopes
 */
function flow_google_dwd_assertion(array $cfg, string $subject, array $scopes, int $now): string
{
    $sub = flow_google_dwd_subject_ok($subject);
    $sc = flow_google_dwd_scopes_ok($scopes);
    $iss = $cfg['client_email'] ?? null;
    $key = $cfg['private_key'] ?? null;
    if ($sub === null || $sc === null || !is_string($iss) || $iss === '' || !is_string($key) || $key === '') {
        throw new InvalidArgumentException('Ogiltigt subjekt, omfång eller tjänstekonto.');
    }
    return flow_google_jwt_sign([
        'iss' => $iss, 'sub' => $sub, 'scope' => implode(' ', $sc), 'aud' => FLOW_GOOGLE_DWD_TOKEN_URL, 'iat' => $now, 'exp' => $now + 3300,
    ], $key);
}

/** RS256-signerad JWT över $claims (delas av assertionen och nyckelprovet i key_probe.php). Kastar InvalidArgumentException utan hemligheter i texten. */
function flow_google_jwt_sign(array $claims, string $key): string
{
    $in = flow_google_b64url('{"alg":"RS256","typ":"JWT"}') . '.' . flow_google_b64url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
    $sig = '';
    if (!openssl_sign($in, $sig, $key, OPENSSL_ALGO_SHA256)) {
        throw new InvalidArgumentException('Signeringen misslyckades.');
    }

    return $in . '.' . flow_google_b64url($sig);
}

/**
 * Den enda skrivande kalendervägen (Mejlkonton PR12, bokning → händelse): POST calendars/{adress}/events (insert), PATCH och DELETE
 * calendars/{adress}/events/{id}. Kalender-id måste vara en giltig e-postadress (aldrig «primary», aldrig «/» eller «..» via kodning), händelse-id bara
 * [A-Za-z0-9_-] (så inte quickAdd, import, move, watch eller instances). Frågesträngen är exakt sendUpdates=none (för alla tre metoderna; attendees kontrolleras bara i flow_google_api, inte här). Allt annat nekas.
 *
 * @param array<string, mixed> $p parse_url-resultat
 */
function flow_google_calendar_write_ok(string $method, array $p): bool
{
    $q = $p['query'] ?? null;
    if (isset($p['fragment']) || $q !== 'sendUpdates=none' || !preg_match('#^/calendar/v3/calendars/([A-Za-z0-9%._@+-]+)/events(/[A-Za-z0-9_-]{5,1024})?$#D', (string) ($p['path'] ?? ''), $m)) {
        return false;
    }
    $item = ($m[2] ?? '') !== '';
    $addr = rawurldecode($m[1]);
    // Kanonisk form (exakt det flow_mail_calendar_write_call skickar: rawurlencode(adress)) och en snäv adress: FILTER_VALIDATE_EMAIL tillåter «/» i lokaldelen (a%2Fb%40x.test).
    if ($m[1] !== rawurlencode($addr) || preg_match('/\A[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\z/D', $addr) !== 1) {
        return false;
    }

    return filter_var($addr, FILTER_VALIDATE_EMAIL) !== false && (($method === 'POST' && !$item) || (in_array($method, ['PATCH', 'DELETE'], true) && $item));
}

/**
 * HTTP mot Google. Bara https mot tokenendpointen och API-värdarna; fake-kroken gäller bara i CLI. Svaret är aldrig råtext.
 * Riktig väg: flow_integration_run('google'), tickens tidsbudget (som flow_graph_http) och flow_isolation_curl_exec. GET skickar aldrig body och
 * X-HTTP-Method-Override nekas (annars kunde en GET bli en POST hos Google).
 *
 * @param list<string> $headers
 * @return array{code:int, body:array<string, mixed>}
 */
function flow_google_http(string $method, string $url, ?string $body = null, array $headers = []): array
{
    $none = ['code' => 0, 'body' => []];
    foreach ($headers as $hd) {
        if (!is_string($hd) || stripos($hd, 'x-http-method-override') === 0) {
            return $none;
        }
    }
    $method = strtoupper($method);
    if ($method === 'GET') {
        $body = null;
    }
    $p = parse_url($url);
    $host = is_array($p) ? strtolower((string) ($p['host'] ?? '')) : '';
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['port']) || !in_array($host, [...FLOW_GOOGLE_API_HOSTS, 'oauth2.googleapis.com'], true)) {
        return $none;
    }
    // Transportspärren (enda vägen ut): skrivande anrop är bara tokenanropet, drafts.create och (med grant) messages/send. Allt annat, även med en
    // gmail.compose-token som kan skicka, ger code 0 utan anrop. Ingen frågesträng på skrivande anrop.
    // Kalender (Mejlkonton PR12): bara events insert/patch/delete mot en brevlådas egen kalender, se flow_google_calendar_write_ok.
    if ($method !== 'GET' && !($host === 'www.googleapis.com' && flow_google_calendar_write_ok($method, $p))) {
        $path = (string) ($p['path'] ?? '');
        $draft = preg_match('#^/gmail/v1/users/[^/]+/drafts$#D', $path) === 1;
        $send = preg_match('#^/gmail/v1/users/[^/]+/messages/send$#D', $path) === 1 && flow_google_dwd_send_grant();
        $token = $host === 'oauth2.googleapis.com' && $url === FLOW_GOOGLE_DWD_TOKEN_URL;
        if ($method !== 'POST' || isset($p['query']) || isset($p['fragment']) || !($token || ($host === 'gmail.googleapis.com' && ($draft || $send)))) {
            return $none;
        }
    }
    $fake = PHP_SAPI === 'cli' ? ($GLOBALS['_FLOW_GOOGLE_HTTP_FAKE'] ?? null) : null;
    if (is_callable($fake)) {
        $r = $fake($method, $url, $body, $headers);

        return ['code' => (int) ($r['code'] ?? 0), 'body' => is_array($r['body'] ?? null) ? $r['body'] : []];
    }
    if (flow_isolation_active() || (function_exists('flow_page_blocks_external') && flow_page_blocks_external())) {
        return $none;
    }
    $timeout = 20;
    if (isset($GLOBALS['_FLOW_GOOGLE_HTTP_TIMEOUT'])) {
        $timeout = max(1, min($timeout, (int) $GLOBALS['_FLOW_GOOGLE_HTTP_TIMEOUT'])); // anroparens tak (kalenderns sidbudget), som _FLOW_GRAPH_HTTP_TIMEOUT
    }
    if (function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) {
        $left = flow_quote_drain_tick_deadline() - microtime(true);
        if ($left < 1) {
            return $none; // tickens tidsbudget är slut: inget anrop (nästa tick tar upp där det slutade)
        }
        $timeout = min($timeout, (int) $left);
    }
    $raw = '';
    $ok = flow_integration_run('google', 'http', $url, static function () use ($method, $url, $headers, $body, $timeout, &$raw, &$code): bool {
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => [...$headers, 'Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$raw): int {
                if (strlen($raw) + strlen($chunk) > 2097152) {
                    return 0;
                }
                $raw .= $chunk;

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $done = flow_isolation_curl_exec($ch, 'google');
        $code = $done === true ? (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0;
        curl_close($ch);

        return $done === true;
    }, false);
    $code ??= 0;
    $d = $ok === true ? json_decode($raw, true) : null;

    return ['code' => $code, 'body' => is_array($d) ? $d : []];
}

/** Sant högst en gång per (tenant, subjekt, timme): loggspam-spärr (räknare i SQL, mail_rate). Utan räknare (tabell saknas): högst en gång per request. */
function flow_google_dwd_log_once(int $tenant, string $subject, string $kind): bool
{
    static $seen = [];
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    try {
        if ($pdo instanceof PDO) {
            return (new FlowMailRate($pdo))->hit($tenant, 'log_' . substr(hash('sha256', $kind . "\0" . $subject), 0, 32), 1);
        }
    } catch (PDOException) {
        // tabellen saknas: en rad per request nedan i stället för ingen
    }
    $k = $tenant . "\0" . $kind . "\0" . $subject;

    return !isset($seen[$k]) && ($seen[$k] = true);
}

/** Loggrad utan hemligheter: tenant, domän och orsak, aldrig token, nyckel eller subjektets lokaldel. */
function flow_google_dwd_log(int $tenant, string $subject, string $why): void
{
    if (function_exists('flow_log_app_error')) {
        $at = strrpos($subject, '@');
        flow_log_app_error('inkorg', 'google dwd: ' . $why . ' tenant=' . $tenant . ' domän=' . ($at === false ? '?' : preg_replace('/[^a-z0-9.-]/', '', strtolower(substr($subject, $at + 1)))), ['level' => 'info']);
    }
}

/** Googles korta felkod (t.ex. unauthorized_client) från senaste misslyckade tokenanropet i requesten, för adminens meddelande. Tom om inget. */
function flow_google_dwd_last_error(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
    }

    return $last;
}

/**
 * Access token för $subject som tjänstekontot agerar som, eller null (av, tenant 1, fel tenant, ogiltigt subjekt/omfång,
 * overifierad domän, fel från Google). Cachad krypterat per tenant, subjekt och omfång tills 120 s före utgång.
 *
 * @param list<string> $scopes
 */
function flow_google_dwd_token(int $tenant, string $subject, array $scopes): ?string
{
    $cfg = $tenant > 1 ? flow_google_dwd_config() : null;
    $sub = flow_google_dwd_subject_ok($subject);
    $sc = flow_google_dwd_scopes_ok($scopes);
    if ($cfg === null || $sub === null || $sc === null || $tenant !== flow_tenant_config_tenant()) {
        return null;
    }
    // gmail.send bara inne i flow_google_dwd_send_grant() (gmail_send.php, efter send_guard-beslutet); annars kunde en anropare skicka förbi spärren.
    if (in_array(FLOW_GOOGLE_DWD_SCOPES[1], $sc, true) && !flow_google_dwd_send_grant()) {
        return null;
    }
    flow_secret_reopen_pdo(); // efter flow_tenant_enter (tick) saknas anslutningen; domänbeviset läser samma
    if (!flow_mail_address_domain_allowed($tenant, 'google', $sub)) {
        if (flow_google_dwd_log_once($tenant, $sub, 'unverified')) {
            flow_google_dwd_log($tenant, $sub, 'domänen är inte verifierad');
        }

        return null;
    }
    $name = 'gdwd_tok_' . substr(hash('sha256', $sub . "\0" . implode(' ', $sc)), 0, 32);
    $now = time();
    $hit = flow_secret_get($name);
    if (is_array($hit) && is_string($hit['t'] ?? null) && (int) ($hit['exp'] ?? 0) > $now + FLOW_GOOGLE_DWD_TOKEN_MARGIN) {
        return $hit['t'];
    }
    try {
        $jwt = flow_google_dwd_assertion($cfg, $sub, $sc, $now);
    } catch (InvalidArgumentException) {
        flow_google_dwd_log($tenant, $sub, 'signeringen misslyckades');

        return null;
    }
    $r = flow_google_http('POST', FLOW_GOOGLE_DWD_TOKEN_URL, http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt], '', '&', PHP_QUERY_RFC3986), ['Content-Type: application/x-www-form-urlencoded']);
    $tok = $r['body']['access_token'] ?? null;
    if ($r['code'] !== 200 || !is_string($tok) || $tok === '') {
        // Bara Googles korta felkod (t.ex. unauthorized_client), aldrig råsvaret.
        $e = is_string($r['body']['error'] ?? null) ? preg_replace('/[^a-z_]/', '', (string) $r['body']['error']) : '';
        flow_google_dwd_last_error($e);
        flow_google_dwd_log($tenant, $sub, 'tokenanrop misslyckades status=' . $r['code'] . ($e !== '' ? ' fel=' . $e : ''));

        return null;
    }
    $ttl = min(3600, max(0, (int) ($r['body']['expires_in'] ?? 3600)));
    flow_secret_put($name, ['t' => $tok, 'exp' => $now + $ttl]);

    return $tok;
}

/**
 * Tunn wrapper mot Google-API:er som $subject. Bara https på allowlistade värdar (Gmail, Kalender, Kontakter), utan port och utan «..» i sökvägen. Kontakter
 * bara GET; Kalender GET och (PR12) events insert/patch/delete utan attendees; Gmail skriver bara drafts.create (tillåtlista), allt annat skrivande ger 'send_via_adapter'. GET utan body och utan $-/httpMethod-parametrar. Svar: ['ok'=>bool,'code'=>int,'body'=>array,'error'=>?string].
 *
 * @param array<string, mixed>|null $body
 * @return array{ok:bool, code:int, body:array<string, mixed>, error:?string}
 */
function flow_google_api(int $tenant, string $subject, string $method, string $url, ?array $body = null): array
{
    $fail = static fn (string $e, int $code = 0): array => ['ok' => false, 'code' => $code, 'body' => [], 'error' => $e];
    $p = parse_url($url);
    $host = is_array($p) ? strtolower((string) ($p['host'] ?? '')) : '';
    $path = is_array($p) ? (string) ($p['path'] ?? '') : '';
    $dec = rawurldecode($path);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['port']) || !in_array($host, FLOW_GOOGLE_API_HOSTS, true)
        || ($host === 'www.googleapis.com' && !str_starts_with($path, '/calendar/')) || preg_match('#/\.\.?(/|$)#', $dec) === 1) {
        return $fail('host_not_allowed');
    }
    $m = strtoupper($method);
    // GET har aldrig body; frågeparametrar som börjar med $ (Googles systemparametrar) eller heter httpMethod kan ändra metoden eller svaret.
    if ($m === 'GET' && $body !== null) {
        return $fail('get_with_body');
    }
    foreach (explode('&', (string) ($p['query'] ?? '')) as $kv) {
        $k = strtolower(rawurldecode(urldecode((string) strtok($kv, '='))));
        if ($k !== '' && ($k[0] === '$' || $k === 'httpmethod' || str_starts_with($k, '%24'))) {
            return $fail('param_not_allowed');
        }
    }
    // Kalender och Kontakter är bara läsning, utom bokning → händelse (PR12, flow_google_calendar_write_ok): där får attendees aldrig finnas,
    // annars kan Google mejla inbjudningar till externa.
    $calWrite = $host === 'www.googleapis.com' && $m !== 'GET' && flow_google_calendar_write_ok($m, $p);
    if ($host !== 'gmail.googleapis.com' && $m !== 'GET' && !$calWrite) {
        return $fail('send_via_adapter');
    }
    if ($calWrite && !empty($body['attendees'])) {
        return $fail('attendees_not_allowed');
    }
    // Bara brevlådans egen kalender: kalender-id måste vara $subject (med DWD kan subjektet annars skriva till varje kalender det har skrivrätt till).
    if ($calWrite && (preg_match('#^/calendar/v3/calendars/([^/]+)/events#', $path, $cm) !== 1 || strtolower(rawurldecode($cm[1])) !== strtolower($subject))) {
        return $fail('calendar_not_subject');
    }
    // Skrivande Gmail-anrop: tillåtlista, bara drafts.create (POST users/<id>/drafts). Allt annat (messages/send, drafts/send, import, insert, batch,
    // ändring av utkast) är send_via_adapter. Utskick går bara via adaptern (gmail_send.php, efter send_guard).
    if ($host === 'gmail.googleapis.com' && $m !== 'GET' && !($m === 'POST' && preg_match('#^/gmail/v1/users/[^/]+/drafts$#D', $path) === 1 && preg_match('#/(send|import|insert)(/|$)#i', $dec) !== 1)) {
        return $fail('send_via_adapter');
    }
    if (!in_array($m, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        return $fail('method_not_allowed');
    }
    $scopes = match (true) {
        // GET får bara läsrätt; gmail.compose (kan skicka) bara för skrivande anrop.
        $host === 'gmail.googleapis.com' => $m === 'GET' ? [FLOW_GOOGLE_DWD_SCOPES[0]] : [FLOW_GOOGLE_DWD_SCOPES[0], FLOW_GOOGLE_DWD_SCOPES[2]],
        $host === 'people.googleapis.com' => [FLOW_GOOGLE_DWD_SCOPES[4]],
        default => [FLOW_GOOGLE_DWD_SCOPES[3]],
    };
    $tok = flow_google_dwd_token($tenant, $subject, $scopes);
    if ($tok === null) {
        return $fail('no_token');
    }
    $h = ['Authorization: Bearer ' . $tok];
    $json = null;
    if ($body !== null) {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $h[] = 'Content-Type: application/json';
    }
    $r = flow_google_http($m, $url, is_string($json) ? $json : null, $h);

    return ['ok' => $r['code'] >= 200 && $r['code'] < 300, 'code' => $r['code'], 'body' => $r['body'], 'error' => $r['code'] === 0 ? 'transport' : null];
}
