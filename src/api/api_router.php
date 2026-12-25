<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/api_keys.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/api_audit.php';
require_once __DIR__ . '/api_resurser.php';

/**
 * Router och svarshjälpare för /api/v1 (Flowstack core, alla kunder lika).
 *
 * Kuvert: {"ok": true, "data": ..., "meta": ...} och {"ok": false, "error": {"code": "...", "message": "..."}}.
 * Alltid Content-Type: application/json; charset=utf-8. Statuskoder: 200, 201, 400, 401, 403, 404, 405, 429, 500.
 *
 * Utbyggnad: en resursmodul (Kontakter, Inkorg, Påminnelser, Ordrar, /api/mcp) är en fil i src/api/resurser/ som anropar
 * flow_api_register('GET', '/contacts/{id}', $handler, ['scope' => 'read']) och listas i flow_api_modules().
 * Handlern får (array $ctx, array $params, array $req) och returnerar flow_api_ok(...) eller kastar FlowApiException.
 * Utan egen ['scope'] kräver GET/HEAD scopet read och övriga metoder write.
 * Spärrat oavsett scope (flow_api_blocked_path): Fortnox, SMS, Swish, Inställningar och generiska utskick. Skicka finns bara som POST /esign/{id}/send och POST /mailings/{id}/send (write).
 */

final class FlowApiException extends RuntimeException
{
    /** @param list<array{field: string, message: string}> $fields Fältlista vid 400 (valideringsfel). */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

/** Resursmodulerna: namn => fil under src/api/resurser/. Filen laddas bara om den finns. */
const FLOW_API_RAW_BODY_MAX = 1000000;

function flow_api_modules(): array
{
    return [
        'contacts' => 'kontakter.php',
        'inbox' => 'inkorg.php',
        'reminders' => 'paminnelser.php',
        'orders' => 'ordrar.php',
        'calendar' => 'kalender.php',
        'esign' => 'esign.php',
        'mailings' => 'utskick.php',
        'mcp' => 'mcp.php', // nås även som /api/mcp
    ];
}

/** Allow-header för 405: metoderna som finns registrerade för sökvägen. */
function flow_api_allowed_methods(string $path): string
{
    $m = [];
    foreach (flow_api_routes() as $r) {
        if (preg_match($r['regex'], $path) === 1) {
            $m[$r['method']] = true;
            if ($r['method'] === 'GET') {
                $m['HEAD'] = true;
            }
        }
    }

    return implode(', ', array_keys($m));
}

/**
 * Sökvägsdelar som aldrig exponeras (generiska utskick, Fortnox, SMS, Swish och Inställningar).
 * Undantag: «send» på de två skickarutterna POST /esign/{id}/send och POST /mailings/{id}/send (flow_api_send_allowed_path).
 */
function flow_api_blocked_segments(): array
{
    return ['send', 'utskick', 'fortnox', 'spiris', 'sms', 'swish', 'settings', 'installningar'];
}

/** Skicka-rutterna för e-signering och utskick (ägarens beslut: tillåtna under write-scopet). */
function flow_api_send_allowed_path(string $path): bool
{
    return preg_match('#\A/(?:esign|mailings)/[A-Za-z0-9_-]+/send\z#', $path) === 1;
}

/** Är sökvägen (relativt /api/v1) spärrad? */
function flow_api_blocked_path(string $path): bool
{
    $send = flow_api_send_allowed_path(rtrim(strtolower($path), '/'));
    foreach (explode('/', strtolower($path)) as $seg) {
        if ($send && $seg === 'send') {
            continue;
        }
        if (in_array($seg, flow_api_blocked_segments(), true)) {
            return true;
        }
    }

    return false;
}

/** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
function flow_api_ok(mixed $data, ?array $meta = null, int $status = 200): array
{
    $body = ['ok' => true, 'data' => $data];
    if ($meta !== null) {
        $body['meta'] = $meta;
    }

    return ['status' => $status, 'body' => $body, 'headers' => []];
}

/** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
function flow_api_created(mixed $data, ?array $meta = null): array
{
    return flow_api_ok($data, $meta, 201);
}

/** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
function flow_api_error(int $status, string $code, string $message, array $fields = []): array
{
    $error = ['code' => $code, 'message' => $message];
    if ($fields !== []) {
        $error['fields'] = array_values($fields);
    }

    return ['status' => $status, 'body' => ['ok' => false, 'error' => $error], 'headers' => []];
}

/** Registret. @return array<int, array{method: string, pattern: string, regex: string, handler: callable, auth: bool, scope: ?string}> */
function &flow_api_routes(): array
{
    static $routes = [];

    return $routes;
}

function flow_api_routes_reset(): void
{
    $routes = &flow_api_routes();
    $routes = [];
    unset($GLOBALS['_FLOW_API_CORE_LOADED']);
}

/**
 * Registrerar en rutt. Mönstret är relativt /api/v1 och kan ha {namn} (ett segment av [A-Za-z0-9_-]).
 *
 * @param array{auth?: bool, scope?: ?string} $opts auth (förval sant), scope (read|write, förval efter metod)
 */
function flow_api_register(string $method, string $pattern, callable $handler, array $opts = []): void
{
    $method = strtoupper($method);
    $pattern = '/' . trim($pattern, '/');
    $regex = '#\A' . preg_replace('/\\\\\{([a-z_]+)\\\\\}/', '(?P<$1>[A-Za-z0-9_-]+)', preg_quote($pattern, '#')) . '\z#';
    $routes = &flow_api_routes();
    $routes[] = [
        'method' => $method,
        'pattern' => $pattern,
        'regex' => (string) $regex,
        'handler' => $handler,
        'auth' => $opts['auth'] ?? true,
        'scope' => $opts['scope'] ?? null,
    ];
}

/** Kärnans egna rutter (Fas 1A) och sedan resursmodulerna som finns. Laddas en gång. */
function flow_api_load_routes(): void
{
    if (!empty($GLOBALS['_FLOW_API_CORE_LOADED'])) {
        return;
    }
    $GLOBALS['_FLOW_API_CORE_LOADED'] = true;
    flow_api_register('GET', '/health', static fn (): array => flow_api_ok(['status' => 'ok', 'version' => 'v1']), ['auth' => false]);
    flow_api_register('GET', '/me', static function (array $ctx): array {
        return flow_api_ok([
            'user_id' => $ctx['user_id'],
            'username' => $ctx['username'],
            'name' => $ctx['name'],
            'role' => $ctx['role'],
            'tenant_id' => $ctx['tenant_id'],
            'key_prefix' => $ctx['key_prefix'],
            'scopes' => $ctx['scopes'],
            'api_version' => 'v1',
        ]);
    }, ['scope' => 'read']);
    foreach (flow_api_modules() as $file) {
        $path = __DIR__ . '/resurser/' . $file;
        if (is_file($path)) {
            require_once $path;
        }
    }
}

/**
 * Sökvägen relativt /api/v1 ur en förfrågans URI. «/api/mcp» blir «/mcp». Null när URI:n inte är under API:t.
 */
function flow_api_path_from_uri(string $uri): ?string
{
    $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '');
    if (preg_match('#\A(?:/[^/]*)*?/api/v1(/.*)?\z#', $path, $m) === 1) {
        $rest = $m[1] ?? '';
    } elseif (preg_match('#\A(?:/[^/]*)*?/api/mcp/?\z#', $path) === 1) {
        $rest = '/mcp';
    } else {
        return null;
    }
    $rest = '/' . trim($rest, '/');

    return $rest === '' ? '/' : $rest;
}

/**
 * Hela förfrågan: rutt, auth, behörighet, handler, audit. Returnerar svaret, skickar inget. Kastar aldrig.
 * Allt utom öppna rutter (/health) kräver giltig nyckel, även okända adresser (401 före 404, så att inget läcker).
 *
 * @param array<string, mixed> $req ['body' => array|null, 'query' => array, 'read_body' => ?callable]. 'read_body' körs först
 *        efter auth och behörighet (strax före handlern), så att felaktig JSON aldrig ger 400 före 401.
 * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
 */
function flow_api_dispatch(string $method, string $path, array $req = []): array
{
    $method = strtoupper($method);
    $path = '/' . trim((string) (parse_url($path, PHP_URL_PATH) ?? ''), '/'); // aldrig query i rutt eller logg
    $ctx = [];
    $authFailed = false;
    $authed = false;
    try {
        flow_api_load_routes();
        $matched = null;
        $pathMatch = false;
        $params = [];
        foreach (flow_api_routes() as $r) {
            if (preg_match($r['regex'], $path, $m) !== 1) {
                continue;
            }
            $pathMatch = true;
            if ($r['method'] === $method || ($method === 'HEAD' && $r['method'] === 'GET')) {
                $matched = $r;
                foreach ($m as $k => $v) {
                    if (is_string($k)) {
                        $params[$k] = $v;
                    }
                }
                break;
            }
        }
        if ($matched !== null && $matched['auth'] === false && !flow_api_blocked_path($path)) {
            $req = flow_api_resolve_body($req);
            $res = ($matched['handler'])($ctx, $params, $req);
        } else {
            $auth = flow_api_authenticate();
            if (!$auth['ok']) {
                $authFailed = true;
                $ctx = ['tenant_id' => $auth['tenant_id'], 'key_prefix' => $auth['key_prefix']];
                $res = flow_api_error($auth['status'], $auth['code'], $auth['message']);
                if (isset($auth['retry_after'])) {
                    $res['headers']['Retry-After'] = (string) $auth['retry_after'];
                }
                if ($auth['status'] === 401) {
                    // MCP Authorization: /api/mcp pekar ut resursmetadatan så att klienten hittar OAuth (RFC 9728). Utan giltig Host: som förut.
                    $metadata = $path === '/mcp' ? flow_oauth_resource_metadata_url() : null;
                    $res['headers']['WWW-Authenticate'] = $metadata !== null ? 'Bearer resource_metadata="' . $metadata . '"' : 'Bearer realm="flowstack"';
                }
            } else {
                $authed = true;
                $ctx = $auth['ctx'];
                if (flow_api_blocked_path($path)) {
                    $res = flow_api_error(403, 'forbidden', 'Den här delen är inte tillgänglig i API:t.');
                } elseif ($matched === null) {
                    if ($pathMatch) {
                        $res = flow_api_error(405, 'method_not_allowed', 'Metoden stöds inte för den här adressen.');
                        $res['headers']['Allow'] = flow_api_allowed_methods($path);
                    } else {
                        $res = flow_api_error(404, 'not_found', 'Adressen finns inte.');
                    }
                } else {
                    $scope = $matched['scope'] ?? (in_array($method, ['GET', 'HEAD'], true) ? 'read' : 'write');
                    if (!in_array($scope, FLOW_API_KEY_SCOPES, true) || !flow_api_has_scope($ctx, $scope)) {
                        $res = flow_api_error(403, 'insufficient_scope', 'Nyckeln saknar behörigheten ' . $scope . '.');
                    } else {
                        $req = flow_api_resolve_body($req);
                        $res = ($matched['handler'])($ctx, $params, $req);
                        if (isset($res['target']) && is_array($res['target'])) {
                            $ctx['target_type'] = (string) ($res['target']['type'] ?? '');
                            $ctx['target_id'] = (string) ($res['target']['id'] ?? '');
                        }
                        unset($res['target']);
                    }
                }
            }
        }
    } catch (FlowApiException $e) {
        $res = flow_api_error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
    } catch (Throwable $e) {
        error_log('api: ' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        $res = flow_api_error(500, 'server_error', 'Något gick fel.');
    }
    $res['headers'] ??= [];
    // Skrivningar av inloggade nycklar och misslyckad auth loggas. Anonyma skrivningar mot öppna rutter finns inte.
    if (($authed || $authFailed) && flow_api_audit_wanted($method, $authFailed)) {
        flow_api_audit_log($ctx, $method, $path, (int) $res['status']);
    }
    flow_api_unbind_identity();

    return $res;
}

/**
 * Läser kroppen först nu (efter auth). Kastar FlowApiException(400) vid ogiltig JSON.
 *
 * @param array<string, mixed> $req
 * @return array<string, mixed>
 */
function flow_api_resolve_body(array $req): array
{
    if (isset($req['read_body']) && is_callable($req['read_body'])) {
        $reader = $req['read_body'];
        unset($req['read_body']);
        $req['body'] = $reader();
    }

    return $req;
}

/** Skickar svaret (status, headrar, JSON). Ingen cache. HEAD får inga kropp. */
function flow_api_emit(array $res, string $method = 'GET'): void
{
    http_response_code((int) $res['status']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ((array) ($res['headers'] ?? []) as $name => $value) {
        header($name . ': ' . $value);
    }
    if (strtoupper($method) !== 'HEAD' && $res['body'] !== null) { // body null: tom kropp (MCP-notifikation, 202)
        echo json_encode($res['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}

/** JSON-kroppen som array. Tom kropp ger tom lista, ogiltig JSON ger 400. */
function flow_api_read_body(): array
{
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new FlowApiException(400, 'bad_request', 'Kroppen måste vara giltig JSON.');
    }

    return $data;
}

/** Rå kropp som sträng (för /mcp, där JSON-RPC-lagret själv svarar -32700 vid felaktig JSON). Läser högst 1 MB + 1 byte. */
function flow_api_read_raw_body(): string
{
    return (string) file_get_contents('php://input', false, null, 0, FLOW_API_RAW_BODY_MAX + 1);
}

/** Front-controllerns körning (api/v1/index.php): bygger förfrågan, kör, skickar och avslutar. */
function flow_api_run(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = flow_api_path_from_uri((string) ($_SERVER['REQUEST_URI'] ?? ''));
    if ($path === null) {
        flow_api_emit(flow_api_error(404, 'not_found', 'Adressen finns inte.'), $method);

        return;
    }
    $req = ['query' => $_GET, 'body' => null];
    if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        // Läses först efter autentisering i flow_api_dispatch (401 före 400).
        $req['read_body'] = $path === '/mcp' ? 'flow_api_read_raw_body' : 'flow_api_read_body'; // MCP tolkar själv JSON (-32700)
    }
    $res = flow_api_dispatch($method, $path, $req);
    flow_api_emit($res, $method);
}
