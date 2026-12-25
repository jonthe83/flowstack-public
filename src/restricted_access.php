<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Begränsad roll (etapp 10g): neutral mekanik för inloggningar som bara får se en del av appen.
 * Rollens namn och vad den får öppna kommer ur kundens katalog (krok `catalog`):
 *   restricted_role   rollens namn (sträng). Saknas den kan ingen begränsad inloggning skapas eller kännas igen.
 *   restricted_menu   menyn (callable, [nyckel => [etikett, href]]).
 *   restricted_access callable eller array: home (sida att landa på), scripts (rotskript som alltid är öppna),
 *                     pages (index.php?p= som är öppna), aliases (p-värde => sida), entries (skriptnamn => sida,
 *                     egen ingång som index.php?p=sidan) och actions (POST-actions som får sparas på en öppen sida).
 * Rollfilen ligger bredvid lösenordshasharna, utanför webbroten, och bär namn, roll och användarnamn under ett
 * fingeravtryck av hashen. Aldrig koden. Kund 1 behåller restricted-users.json, andra kunder har en egen fil.
 */

/**
 * Restricted logins live beside the password hashes, outside the web root.
 * The file stores name, role and username under a hash fingerprint. Never the code.
 */
function flow_restricted_users_path(): string
{
    $forced = $GLOBALS['_FLOW_RESTRICTED_USERS_FILE'] ?? '';
    if (is_string($forced) && $forced !== '') {
        return $forced;
    }
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;

    return flow_outside_privat_dir() . '/restricted-users' . ($tenant === 1 ? '' : '-' . $tenant) . '.json';
}

function flow_restricted_path_is_private(string $path): bool
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0")) {
        return false;
    }
    $dir = is_dir($path) ? $path : dirname($path);
    $realDir = realpath($dir);
    $check = str_replace('\\', '/', $realDir !== false ? $realDir : $dir);
    $web = function_exists('flow_app_web_root') ? rtrim(str_replace('\\', '/', flow_app_web_root()), '/') : '';
    if ($web !== '' && ($check === $web || str_starts_with($check, $web . '/'))) {
        return false;
    }
    if ($web !== '' && $realDir === false) {
        $parent = dirname($check);
        $realParent = realpath($parent);
        $parentCheck = str_replace('\\', '/', $realParent !== false ? $realParent : $parent);
        if ($parentCheck === $web || str_starts_with($parentCheck, $web . '/')) {
            return false;
        }
    }

    return true;
}

/** @return array<string, array{name:string, role:string, username:string}> */
function flow_restricted_read(bool $reload = false): array
{
    static $data;
    static $loaded;
    $path = flow_restricted_users_path();
    if ($reload || $data === null || $loaded !== $path) {
        $loaded = $path;
        $data = [];
        if (is_file($path) && is_readable($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $row) {
                    if (!is_string($key) || !is_array($row) || !preg_match('/^fp:[0-9a-f]{16}$/', $key)) {
                        continue;
                    }
                    $data[$key] = [
                        'name' => trim((string) ($row['name'] ?? '')),
                        'role' => trim((string) ($row['role'] ?? '')),
                        'username' => strtolower(trim((string) ($row['username'] ?? ''))),
                    ];
                }
            }
        }
    }

    return $data;
}

/** @param array<string, array{name:string, role:string, username:string}> $rows */
function flow_restricted_write(array $rows): bool
{
    $path = flow_restricted_users_path();
    if (!flow_restricted_path_is_private($path)) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    if (!flow_restricted_path_is_private($path)) {
        return false;
    }
    $clean = [];
    foreach ($rows as $key => $row) {
        if (!is_string($key) || !preg_match('/^fp:[0-9a-f]{16}$/', $key) || !is_array($row)) {
            continue;
        }
        $clean[$key] = [
            'name' => trim((string) ($row['name'] ?? '')),
            'role' => trim((string) ($row['role'] ?? '')),
            'username' => strtolower(trim((string) ($row['username'] ?? ''))),
        ];
    }
    $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = $dir . '/.restricted-' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    @chmod($path, 0600);
    flow_restricted_read(true);

    return true;
}

/** @return array{name:string, role:string, username:string, fp:string}|null */
function flow_restricted_by_fp(?string $fp): ?array
{
    $fp = strtolower(trim((string) $fp));
    if ($fp === '' || !ctype_xdigit($fp) || strlen($fp) !== 16) {
        return null;
    }
    $row = flow_restricted_read()['fp:' . $fp] ?? null;
    if (!is_array($row) || ($row['role'] ?? '') === '' || ($row['name'] ?? '') === '') {
        return null;
    }
    $row['fp'] = $fp;

    return $row;
}

/** @return array{name:string, role:string, username:string, fp:string}|null */
function flow_restricted_by_hash(string $hash): ?array
{
    if ($hash === '' || !function_exists('flow_auth_hash_fingerprint')) {
        return null;
    }

    return flow_restricted_by_fp(flow_auth_hash_fingerprint($hash));
}

/** @return array{name:string, role:string, username:string, fp:string}|null */
function flow_restricted_current(): ?array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok() || !function_exists('flow_auth_user_fingerprint')) {
        return null;
    }

    return flow_restricted_by_fp(flow_auth_user_fingerprint());
}

/** Kundens begränsade roll (katalogen, `restricted_role`), eller tom sträng när kunden saknar roll. */
function flow_restricted_role(): string
{
    $catalog = function_exists('flow_ext') ? flow_ext('catalog') : null;
    $role = is_array($catalog) ? ($catalog['restricted_role'] ?? '') : '';

    return is_string($role) ? trim($role) : '';
}

/**
 * Vad rollen får öppna, normaliserat ur katalogen (`restricted_access`). Saknas den får rollen ingenting: stängt.
 *
 * @return array{home:string, scripts:list<string>, pages:list<string>, aliases:array<string,string>, entries:array<string,string>, actions:list<string>}
 */
function flow_restricted_access(): array
{
    $catalog = function_exists('flow_ext') ? flow_ext('catalog') : null;
    $raw = is_array($catalog) ? ($catalog['restricted_access'] ?? null) : null;
    $raw = is_callable($raw) ? $raw() : $raw;
    $raw = is_array($raw) ? $raw : [];
    $list = static fn (mixed $v): array => array_values(array_filter(is_array($v) ? $v : [], static fn ($x): bool => is_string($x) && $x !== ''));
    $map = static fn (mixed $v): array => array_filter(is_array($v) ? $v : [], static fn ($x, $k): bool => is_string($x) && is_string($k) && $k !== '' && $x !== '', ARRAY_FILTER_USE_BOTH);

    return [
        'home' => is_string($raw['home'] ?? null) ? $raw['home'] : '',
        'scripts' => $list($raw['scripts'] ?? []),
        'pages' => $list($raw['pages'] ?? []),
        'aliases' => $map($raw['aliases'] ?? []),
        'entries' => $map($raw['entries'] ?? []),
        'actions' => $list($raw['actions'] ?? []),
    ];
}

/** Sida att landa på för rollen (efter inloggning och när en stängd sida öppnas), eller tom sträng. */
function flow_restricted_home(): string
{
    return flow_restricted_access()['home'];
}

/** Kärnan frågar bara om användaren är begränsad. Rollens namn känner bara kundens katalog till. */
function flow_restricted_is_limited(): bool
{
    // Inloggningen först: utan giltig inloggning slås ingen kund upp (tenant kan inte vara vald före den).
    $row = flow_restricted_current();
    if (!is_array($row)) {
        return false;
    }
    $role = flow_restricted_role();

    return $role !== '' && ($row['role'] ?? '') === $role;
}

/** Person-id i personregistret vars inloggning har kundens begränsade roll. Samma uppslag som inloggningen (e-postadressen). @return list<string> */
function flow_restricted_person_ids(): array
{
    $role = flow_restricted_role();
    $out = [];
    foreach ($role === '' ? [] : flow_restricted_read() as $row) {
        $person = $row['role'] === $role ? flow_person_by_email($row['username']) : null;
        if (is_array($person)) {
            $out[] = trim((string) ($person['id'] ?? ''));
        }
    }

    return $out;
}

function flow_restricted_prefix_clash(string $a, string $b): bool
{
    if ($a === '' || $b === '') {
        return false;
    }

    return $a === $b || str_starts_with($a, $b) || str_starts_with($b, $a);
}

/** Sidan rollen ber om (index.php?p=). Kundens alias slås ihop (kalkyl blir offert). */
function flow_restricted_request_page(): string
{
    $page = strtolower(trim((string) ($_GET['p'] ?? '')));
    $page = preg_replace('/[^a-z-]/', '', $page) ?? '';
    $page = trim($page, '-');

    return flow_restricted_access()['aliases'][$page] ?? $page;
}

function flow_restricted_request_script(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    return strtolower(basename($script));
}

function flow_restricted_request_basename(): string
{
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    $path = rawurldecode(str_replace('\\', '/', $path));
    $base = strtolower(basename($path));

    return $base === '.' ? '' : $base;
}

/**
 * Kundens egen ingång (till exempel /kalkyl.php), även när nginx lämnar anropet på index.php utan p.
 * Ger sidan ingången hör till, annars null.
 */
function flow_restricted_entry(): ?string
{
    if ((string) ($_GET['graph_hook'] ?? '') === '1' || array_key_exists('validationToken', $_GET)) {
        return null;
    }
    $entries = flow_restricted_access()['entries'];
    $script = flow_restricted_request_script();
    $name = null;
    if (isset($entries[$script])) {
        $name = $script;
    } elseif ($script === 'index.php' || $script === '') {
        $base = flow_restricted_request_basename();
        $name = isset($entries[$base]) ? $base : null;
    }
    if ($name === null) {
        return null;
    }
    $page = flow_restricted_request_page();
    if ($page !== '' && $page !== $entries[$name]) {
        return null;
    }

    return $entries[$name];
}

/**
 * allow, redirect (other HTML pages) or deny (hooks and other APIs).
 * Rollens egna sidor, CSRF-förnyelsen och rollens sparningar (katalogens actions) är öppna, inget annat.
 * $limited: null = den inloggade användaren (test kan ange värdet).
 */
function flow_restricted_decision(?bool $limited = null): string
{
    if (!($limited ?? flow_restricted_is_limited())) {
        return 'allow';
    }
    $access = flow_restricted_access();
    $script = flow_restricted_request_script();
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $page = flow_restricted_request_page();
    if (in_array($script, $access['scripts'], true)) {
        return 'allow';
    }
    $app = $script === 'index.php' || $script === '' || isset($access['entries'][$script]);
    $open = $app && (in_array($page, $access['pages'], true) || flow_restricted_entry() !== null);
    $csrf = $app && $page === 'csrf';
    if ($app && ($method === 'GET' || $method === 'HEAD')) {
        if ($open || $csrf) {
            return 'allow';
        }
        if (function_exists('flow_wants_json') && flow_wants_json()) {
            return 'deny';
        }

        return 'redirect';
    }
    if ($app && $method === 'POST' && in_array((string) ($_POST['action'] ?? ''), $access['actions'], true) && $open) {
        return 'allow';
    }
    if ($app) {
        return 'deny';
    }
    $hooks = [
        'hook.php',
        'webshop-hook.php',
        'graph-hook.php',
        'omtago-lead.php',
        'tick.php',
        'sms-cron.php',
        'sms-tick.php',
    ];
    $json = function_exists('flow_wants_json') && flow_wants_json();
    if (in_array($script, $hooks, true) || $json || $method === 'POST') {
        return 'deny';
    }

    return 'redirect';
}

/** Leave logout POSTs alone when $allowLogout so index.php can clear the cookie. */
function flow_restricted_fence(bool $allowLogout = false): void
{
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_RESTRICTED_FENCE'])) {
        return;
    }
    $decision = flow_restricted_decision();
    if ($decision === 'allow') {
        return;
    }
    if ($allowLogout && $decision === 'deny'
        && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST'
        && (string) ($_POST['action'] ?? '') === 'logout') {
        return;
    }
    if ($decision === 'redirect' && function_exists('flow_redirect') && flow_restricted_home() !== '') {
        flow_redirect(flow_restricted_home(), 302);
    }
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'Inte behörig.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Admin hook users.add_restricted: ett begränsat e-postkonto. Kontot skapas som en vanlig inbjudan (länk med mejl, lösenord väljs av
 * personen) och dess fingeravtryck läggs i kundens rollfil. Kodinloggningen är borttagen (Jonathan 5/12 2026), så det finns ingen kod.
 * dry=1 (standard) kontrollerar bara; dry=0 kräver confirm=CONFIRM och skickar inbjudan. Kunden kommer från inloggningen.
 *
 * @param array<string, mixed> $in role, name, email, dry, confirm
 * @return array<string, mixed>
 */
function flow_restricted_add(array $in): array
{
    $roleName = flow_restricted_role(); // bara en kund med en roll i katalogen får skapa begränsade konton
    if ($roleName === '') {
        return ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 404];
    }
    if (trim((string) ($in['role'] ?? '')) !== $roleName) {
        return ['ok' => false, 'error' => 'Rollen kan bara vara ' . $roleName . '.', 'status' => 422];
    }
    $name = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', strip_tags((string) ($in['name'] ?? ''))) ?? '');
    if ($name === '' || strlen($name) > 80) {
        return ['ok' => false, 'error' => 'Namnet saknas.', 'status' => 422];
    }
    require_once __DIR__ . '/account_invite_add.php';
    $email = strtolower(trim((string) ($in['email'] ?? '')));
    $login = flow_pwlogin_email($email);
    if ($login === '') {
        return ['ok' => false, 'error' => 'E-postadressen är ogiltig.', 'status' => 422];
    }
    $dryRaw = $in['dry'] ?? 1;
    if (!($dryRaw === 0 || $dryRaw === '0' || $dryRaw === false)) {
        return ['ok' => true, 'dry' => 1, 'role' => $roleName, 'status' => 200];
    }
    if ((string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'dry=0 kräver confirm=CONFIRM', 'dry' => 1, 'status' => 422];
    }
    if (!flow_restricted_path_is_private(flow_restricted_users_path())) {
        return ['ok' => false, 'error' => 'Rollen kan inte sparas.', 'status' => 400];
    }
    $tenant = flow_auth_tenant_id();
    $res = flow_account_invite_add($tenant, $email, $name);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) (($res['errors'] ?? [])[0] ?? 'Kunde inte skapa kontot.'), 'status' => 409];
    }
    $pdo = flow_auth_store_pdo();
    $fp = '';
    if ($pdo instanceof PDO) {
        $st = $pdo->prepare('SELECT u.fp FROM auth_users u INNER JOIN auth_login_emails e ON e.auth_user_id = u.id AND e.tenant_id = u.tenant_id WHERE e.email_normalized = ? AND u.tenant_id = ?');
        $st->execute([$login, $tenant]);
        $fp = strtolower((string) $st->fetchColumn());
        $st->closeCursor();
    }
    $rows = flow_restricted_read(true);
    $rows['fp:' . $fp] = ['name' => $name, 'role' => $roleName, 'username' => $login];
    if (preg_match('/^[0-9a-f]{16}$/', $fp) !== 1 || !flow_restricted_write($rows)) {
        return ['ok' => false, 'error' => 'Kontot skapades men rollen kunde inte sparas. Kontakta support.', 'status' => 500];
    }

    return ['ok' => true, 'role' => $roleName, 'username' => $login, 'status' => 200];
}
