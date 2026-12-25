<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/oauth_service.php';
require_once dirname(__DIR__) . '/settings/SettingsApiKeys.php';

/**
 * Router för OAuth 2.1 mot /api/mcp (Fas 2). Front-controllern är api/oauth/index.php; .htaccess skickar hit
 * /.well-known/oauth-protected-resource[/api/mcp], /.well-known/oauth-authorization-server och /api/oauth/*.
 *
 * Stateless (ingen session, ingen cookie): discovery, register, token och revoke. Bara /api/oauth/authorize använder den vanliga
 * Flowstack-sessionen (inloggning) och CSRF. Svaret är en array ['status', 'headers', 'body' (JSON) eller 'html'].
 * Token-svaren har alltid Cache-Control: no-store och Pragma: no-cache.
 */

const FLOW_OAUTH_RAW_BODY_MAX = 65536;

/**
 * Vilken OAuth-rutt är adressen? 'protected-resource', 'authorization-server', 'register', 'token', 'revoke' eller 'authorize'.
 * Null när adressen inte är en OAuth-adress.
 */
function flow_oauth_route_from_uri(string $uri): ?string
{
    $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '');
    if (preg_match('#\A(?:/[^/]*)*?/\.well-known/oauth-protected-resource(?:/api/mcp)?/?\z#', $path) === 1) {
        return 'protected-resource';
    }
    if (preg_match('#\A(?:/[^/]*)*?/\.well-known/oauth-authorization-server/?\z#', $path) === 1) {
        return 'authorization-server';
    }
    if (preg_match('#\A(?:/[^/]*)*?/api/oauth/(register|token|revoke|authorize)/?\z#', $path, $m) === 1) {
        return $m[1];
    }

    return null;
}

/** Svarshuvuden för de stateless ändpunkterna: ingen cache, öppen CORS (publika klienter, inga kakor). @return array<string, string> */
function flow_oauth_headers(bool $noStore = true): array
{
    $h = ['Access-Control-Allow-Origin' => '*'];
    if ($noStore) {
        $h['Cache-Control'] = 'no-store';
        $h['Pragma'] = 'no-cache';
    }

    return $h;
}

/** @return array{status: int, headers: array<string, string>, body?: mixed, html?: string} */
function flow_oauth_json(array $res): array
{
    $res['headers'] = flow_oauth_headers() + (array) ($res['headers'] ?? []);

    return $res;
}

/**
 * Fälten i en token- eller revoke-förfrågan: JSON-kropp eller formulär. Null vid ogiltig JSON.
 *
 * @param array<string, mixed> $req
 * @return array<string, mixed>|null
 */
function flow_oauth_params(array $req): ?array
{
    $type = strtolower((string) ($req['content_type'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $raw = isset($req['read_body']) && is_callable($req['read_body']) ? (string) $req['read_body']() : '';
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) && !array_is_list($data) ? $data : null;
    }

    return is_array($req['post'] ?? null) ? $req['post'] : [];
}

/**
 * Hela förfrågan. Kastar aldrig.
 *
 * @param array<string, mixed> $req ['query' => array, 'post' => array, 'content_type' => string, 'read_body' => ?callable,
 *        'identity' => ?callable (inloggad användare: ['tenant_id', 'user_id', 'email', 'label'] eller null)]
 * @return array{status: int, headers: array<string, string>, body?: mixed, html?: string}
 */
function flow_oauth_dispatch(string $method, string $route, array $req = []): array
{
    $method = strtoupper($method);
    try {
        if ($route === 'authorize') {
            return in_array($method, ['GET', 'POST'], true)
                ? flow_oauth_authorize($method, $req)
                : ['status' => 405, 'headers' => ['Allow' => 'GET, POST', 'Cache-Control' => 'no-store'], 'html' => flow_oauth_error_page('Metoden stöds inte.')];
        }
        if ($method === 'OPTIONS') {
            return ['status' => 204, 'headers' => flow_oauth_headers(false) + ['Access-Control-Allow-Methods' => 'GET, POST, OPTIONS', 'Access-Control-Allow-Headers' => 'Content-Type, Authorization', 'Access-Control-Max-Age' => '600']];
        }
        if ($route === 'protected-resource' || $route === 'authorization-server') {
            if ($method !== 'GET' && $method !== 'HEAD') {
                return flow_oauth_json(flow_oauth_error(405, 'method_not_allowed', '', ['Allow' => 'GET, HEAD']));
            }
            $doc = $route === 'protected-resource' ? flow_oauth_protected_resource_metadata() : flow_oauth_authorization_server_metadata();

            return $doc === null
                ? flow_oauth_json(flow_oauth_error(400, 'invalid_request', 'Host saknas eller är ogiltig.'))
                : ['status' => 200, 'headers' => flow_oauth_headers(), 'body' => $doc];
        }
        if ($method !== 'POST') {
            return flow_oauth_json(flow_oauth_error(405, 'method_not_allowed', '', ['Allow' => 'POST']));
        }
        $params = flow_oauth_params($req);
        if ($params === null) {
            return flow_oauth_json(flow_oauth_error(400, 'invalid_request', 'Kroppen måste vara giltig JSON eller ett formulär.'));
        }
        if ($route === 'register') {
            return flow_oauth_json(flow_oauth_register($params));
        }
        if ($route === 'token') {
            return flow_oauth_json(flow_oauth_token($params));
        }
        if ($route === 'revoke') {
            return flow_oauth_json(flow_oauth_revoke($params));
        }
    } catch (Throwable $e) {
        error_log('oauth: ' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());

        return flow_oauth_json(flow_oauth_error(500, 'server_error', 'Tjänsten är tillfälligt otillgänglig.'));
    }

    return flow_oauth_json(flow_oauth_error(404, 'not_found'));
}

// --- /api/oauth/authorize

/** Den inloggade användaren i sessionen, eller null (ej inloggad, öppna demon, konto utan e-post/lösenord). @return array{tenant_id: int, user_id: int, email: string, label: string}|null */
function flow_oauth_session_identity(): ?array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return null;
    }
    $userId = flow_api_keys_current_user_id(); // null i öppna demon och för koder utan konto
    if ($userId === null) {
        return null;
    }
    $tenant = flow_tenant_param();
    $user = flow_api_repo()->userRow($tenant, $userId);

    return $user === null ? null : ['tenant_id' => $tenant, 'user_id' => $userId, 'email' => $user['email'], 'label' => $user['label']];
}

/** Svensk, stilren sida utan beroenden. Egen CSP: inga skript, inget som kan bädda in sidan. */
function flow_oauth_page(string $title, string $body): string
{
    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . e($title) . '</title><style>'
        . 'body{margin:0;font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f5f7;color:#1c2330;display:flex;min-height:100vh;align-items:center;justify-content:center}'
        . '.card{background:#fff;max-width:30rem;width:100%;margin:1rem;padding:2rem;border-radius:12px;box-shadow:0 2px 18px rgba(0,0,0,.08)}'
        . 'h1{font-size:1.4rem;margin:0 0 1rem}ul{padding-left:1.2rem}li{margin:.4rem 0}.who{color:#5a6475;font-size:.9rem}'
        . '.row{display:flex;gap:.75rem;margin-top:1.5rem}button{flex:1;font:inherit;padding:.7rem 1rem;border-radius:8px;border:1px solid #c5cad3;background:#fff;cursor:pointer}'
        . 'button.ok{background:#1f6feb;border-color:#1f6feb;color:#fff;font-weight:600}.warn{background:#fff7e0;border-radius:8px;padding:.6rem .8rem;font-size:.9rem}'
        . '</style></head><body><main class="card">' . $body . '</main></body></html>';
}

function flow_oauth_error_page(string $message): string
{
    return flow_oauth_page('Kan inte ansluta', '<h1>Kan inte ansluta</h1><p>' . e($message) . '</p><p class="who">Stäng fönstret och försök igen från appen du försökte ansluta.</p>');
}

/** Sidhuvuden för sidor med inloggad användare: aldrig cache, aldrig inbäddad, ingen referer. @return array<string, string> */
function flow_oauth_page_headers(string $formAction = "'self'"): array
{
    return [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action " . $formAction,
    ];
}

/** Svar som skickar användaren tillbaka till klienten (302). Parametrarna läggs till i redirect-URI:n (som redan är validerad). */
function flow_oauth_redirect(string $redirectUri, array $params): array
{
    $sep = str_contains($redirectUri, '?') ? '&' : '?';

    return ['status' => 302, 'headers' => ['Location' => $redirectUri . $sep . http_build_query($params, '', '&', PHP_QUERY_RFC3986), 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'html' => ''];
}

/** Scopens förklaring på svenska. */
function flow_oauth_scope_text(string $scope): string
{
    return $scope === 'write'
        ? 'write: skapa och ändra kontakter, ärenden, påminnelser och ordrar åt dig'
        : 'read: läsa kontakter, ärenden, påminnelser och ordrar du har tillgång till';
}

/**
 * GET visar godkännandesidan, POST tar emot beslutet. Okänd klient eller redirect-URI ger en felsida (aldrig en omdirigering
 * till en adress som inte är registrerad). Andra fel går tillbaka till klienten med error och state.
 *
 * @param array<string, mixed> $req
 * @return array{status: int, headers: array<string, string>, html: string}
 */
function flow_oauth_authorize(string $method, array $req): array
{
    $page = static fn (int $status, string $message): array => ['status' => $status, 'headers' => flow_oauth_page_headers(), 'html' => flow_oauth_error_page($message)];
    $p = $method === 'POST' ? (array) ($req['post'] ?? []) : (array) ($req['query'] ?? []);
    $str = static fn (string $k): string => is_string($p[$k] ?? null) ? $p[$k] : '';
    if (function_exists('flow_demo_open_active') && flow_demo_open_active()) {
        return $page(403, 'Anslutning av AI-klienter är inte tillgänglig i demon.');
    }
    $clientId = $str('client_id');
    $client = $clientId !== '' && strlen($clientId) <= 64 ? flow_oauth_repo()->findClient($clientId) : null;
    if ($client === null) {
        return $page(400, 'Klienten är okänd.');
    }
    $redirectUri = $str('redirect_uri');
    if ($redirectUri === '' || !in_array($redirectUri, $client['redirect_uris'], true)) { // exakt strängmatchning
        return $page(400, 'Redirect-adressen är inte registrerad för klienten.');
    }
    $state = $str('state');
    if (strlen($state) > 512 || preg_match('/[\x00-\x1f\x7f]/', $state) === 1) {
        $state = '';
    }
    $back = static function (string $error, string $description) use ($redirectUri, $state): array {
        return flow_oauth_redirect($redirectUri, array_filter(['error' => $error, 'error_description' => $description, 'state' => $state], static fn (string $v): bool => $v !== ''));
    };
    if ($str('response_type') !== 'code') {
        return $back('unsupported_response_type', 'response_type måste vara code.');
    }
    $challenge = $str('code_challenge');
    if (!flow_oauth_challenge_valid($challenge) || $str('code_challenge_method') !== 'S256') {
        return $back('invalid_request', 'PKCE med code_challenge_method=S256 krävs.');
    }
    $scopes = flow_oauth_scopes_parse($p['scope'] ?? null);
    if ($scopes === null) {
        return $back('invalid_scope', 'Bara read och write finns.');
    }
    // Inloggning: ej inloggad skickas till Flowstacks inloggning och kommer tillbaka hit (relativ, säker retur).
    $identity = isset($req['identity']) && is_callable($req['identity']) ? $req['identity']() : flow_oauth_session_identity();
    if (!is_array($identity)) {
        $query = array_filter([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirectUri, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'scope' => implode(' ', $scopes), 'state' => $state,
        ], static fn (string $v): bool => $v !== '');
        $next = flow_url('api/oauth/authorize') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return ['status' => 302, 'headers' => ['Location' => flow_url('index.php') . '?next=' . rawurlencode($next), 'Cache-Control' => 'no-store'], 'html' => ''];
    }
    $tenant = (int) $identity['tenant_id'];
    $userId = (int) $identity['user_id'];
    if ($method === 'POST') {
        if (!flow_csrf_ok()) {
            return $page(403, 'Sidan har gått ut. Ladda om och försök igen.');
        }
        if ((string) ($p['decision'] ?? '') !== 'approve') {
            return $back('access_denied', 'Användaren avbröt.');
        }
        $code = flow_oauth_code_issue($tenant, $userId, $clientId, $redirectUri, $challenge, $scopes);

        return flow_oauth_redirect($redirectUri, array_filter(['code' => $code, 'state' => $state], static fn (string $v): bool => $v !== ''));
    }
    $brand = function_exists('flow_brand_for_tenant') ? (string) (flow_brand_for_tenant($tenant)['name'] ?? '') : '';
    $who = (string) ($identity['label'] ?? '') !== '' ? (string) $identity['label'] . ' (' . (string) $identity['email'] . ')' : (string) $identity['email'];
    $hidden = '';
    foreach (['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirectUri, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'scope' => implode(' ', $scopes), 'state' => $state] as $k => $v) {
        $hidden .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    $items = '';
    foreach ($scopes as $s) {
        $items .= '<li>' . e(flow_oauth_scope_text($s)) . '</li>';
    }
    // Klientnamnet är självvalt (öppen DCR): visa även vart användaren skickas tillbaka, så att en falsk «Claude» syns.
    $redirectHost = (string) (parse_url($redirectUri, PHP_URL_HOST) ?? '') . (parse_url($redirectUri, PHP_URL_PORT) !== null ? ':' . (string) parse_url($redirectUri, PHP_URL_PORT) : '');
    $html = flow_oauth_page('Godkänn anslutning', '<h1>Godkänn anslutning</h1>'
        . '<p><strong>' . e((string) $client['client_name']) . '</strong> vill ansluta till ' . ($brand !== '' ? 'bolaget <strong>' . e($brand) . '</strong>' : 'ditt bolag') . ' och arbeta som du.</p>'
        . '<p class="who">Inloggad som ' . e($who) . '</p>'
        . '<p class="who">Efter godkännandet skickas du till <strong>' . e($redirectHost) . '</strong>. Godkänn bara om du känner igen adressen.</p>'
        . '<p>Den får:</p><ul>' . $items . '</ul>'
        . '<p class="warn">Den kan aldrig skicka kundmejl eller SMS, ändra bokföring eller se Swish. Du kan återkalla åtkomsten när som helst under Inställningar → Anslutna AI-klienter.</p>'
        . '<form method="post" action="' . e(flow_url('api/oauth/authorize')) . '">' . flow_csrf_field() . $hidden
        . '<div class="row"><button type="submit" name="decision" value="deny">Avbryt</button><button class="ok" type="submit" name="decision" value="approve">Godkänn</button></div></form>');
    $origin = (string) (parse_url($redirectUri, PHP_URL_SCHEME) ?? '') . '://' . (string) (parse_url($redirectUri, PHP_URL_HOST) ?? '');
    $port = parse_url($redirectUri, PHP_URL_PORT);
    if ($port !== null) {
        $origin .= ':' . $port;
    }

    // form-action: den egna sidan och klientens redirect-adress (annars blockerar webbläsaren omdirigeringen efter POST).
    return ['status' => 200, 'headers' => flow_oauth_page_headers("'self' " . $origin), 'html' => $html];
}

/** Skickar svaret. Kroppen är JSON eller HTML. HEAD och 204 får ingen kropp. */
function flow_oauth_emit(array $res, string $method = 'GET'): void
{
    http_response_code((int) $res['status']);
    $isHtml = isset($res['html']);
    header($isHtml ? 'Content-Type: text/html; charset=utf-8' : 'Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    foreach ((array) ($res['headers'] ?? []) as $name => $value) {
        header($name . ': ' . $value);
    }
    if (strtoupper($method) === 'HEAD' || (int) $res['status'] === 204) {
        return;
    }
    if ($isHtml) {
        echo $res['html'];
    } elseif (array_key_exists('body', $res)) {
        echo json_encode($res['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}

/** Front-controllerns körning (api/oauth/index.php): bygger förfrågan, kör, skickar. */
function flow_oauth_run(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $route = flow_oauth_route_from_uri((string) ($_SERVER['REQUEST_URI'] ?? ''));
    if ($route === null) {
        flow_oauth_emit(flow_oauth_json(flow_oauth_error(404, 'not_found')), $method);

        return;
    }
    $req = [
        'query' => $_GET,
        'post' => $_POST,
        'content_type' => (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''),
        'read_body' => static fn (): string => (string) file_get_contents('php://input', false, null, 0, FLOW_OAUTH_RAW_BODY_MAX + 1),
    ];
    flow_oauth_emit(flow_oauth_dispatch($method, $route, $req), $method);
}
