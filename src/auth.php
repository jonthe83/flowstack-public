<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tinyfm_allow.php';
require_once __DIR__ . '/password_login.php';
require_once __DIR__ . '/flow_only.php';
const FLOW_AUTH_COOKIE = 'flow_auth';
// Glidande 30 dagar: varje autentiserad request signerar om kakan med ny utfärdandetid.
// Config `auth_session_days` (1..400, annars 30) styr via flow_auth_ttl().
const FLOW_AUTH_TTL = 30 * 24 * 60 * 60;

function flow_auth_ttl(): int
{
    $days = function_exists('flow_config') ? (flow_config()['auth_session_days'] ?? null) : null;
    if (is_string($days)) {
        $days = trim($days);
    }
    if (!is_int($days) && !is_float($days) && !(is_string($days) && preg_match('/^\d+$/', $days))) {
        return FLOW_AUTH_TTL;
    }
    $days = (int) $days;
    if ($days <= 0) {
        return FLOW_AUTH_TTL;
    }

    return min($days, 400) * 24 * 60 * 60; // Chrome kapar ändå visningen vid ~400 dagar
}

function flow_public_script(): bool
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    // hook.php keeps its own token. TinyFM (filer.php) goes through flow_gate().
    return $script === 'hook.php' || $script === 'webshop-hook.php' || $script === 'graph-hook.php' || $script === 'ses-hook.php' || $script === 'omtago-lead.php';
}

/**
 * Collapse "." and ".." without asking the filesystem.
 * realpath() on shared hosts often fails for a readable privat/ file when the
 * path steps through public_html/.. while open_basedir is set.
 */
function flow_auth_normalize_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $absolute = str_starts_with($path, '/');
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($parts !== [] && end($parts) !== '..') {
                array_pop($parts);
            } elseif (!$absolute) {
                $parts[] = '..';
            }
            continue;
        }
        $parts[] = $part;
    }
    $out = implode('/', $parts);

    return $absolute ? '/' . $out : $out;
}

function flow_auth_path_inside(string $file, string $dir): bool
{
    $file = rtrim(flow_auth_normalize_path($file), '/');
    $dir = rtrim(flow_auth_normalize_path($dir), '/');
    if ($file === '' || $dir === '' || $dir === '/') {
        return false;
    }

    return $file === $dir || str_starts_with($file, $dir . '/');
}

function flow_auth_web_root_canonical(): string
{
    $web = function_exists('flow_app_web_root') ? flow_app_web_root() : '';
    if ($web === '' && defined('FLOW_ROOT')) {
        $web = FLOW_ROOT;
    }
    $web = str_replace('\\', '/', $web);
    $real = $web !== '' ? realpath($web) : false;
    $use = is_string($real) && $real !== '' ? $real : $web;

    return rtrim(flow_auth_normalize_path($use), '/');
}

/** @return list<string> */
function flow_auth_search_roots(): array
{
    $roots = [];
    $web = flow_auth_web_root_canonical();
    if ($web !== '') {
        $roots[] = $web;
    }
    if (defined('FLOW_ROOT')) {
        $root = str_replace('\\', '/', FLOW_ROOT);
        $real = realpath(FLOW_ROOT);
        $root = is_string($real) && $real !== '' ? $real : $root;
        $root = rtrim(flow_auth_normalize_path($root), '/');
        if ($root !== '') {
            $roots[] = $root;
        }
    }

    return array_values(array_unique($roots));
}

/**
 * privat/ next to public_html. FLOW_ROOT is "src/..", so dirname(FLOW_ROOT)
 * stays inside src and never sees the sibling folder login is supposed to use.
 *
 * @return list<string>
 */
function flow_auth_privat_dirs(): array
{
    $dirs = [];
    $set = flow_configured_privat_dir();
    if ($set !== '') {
        $dirs[] = $set;
    }
    foreach (flow_auth_search_roots() as $root) {
        if (is_dir($root . '/public_html')) {
            $dirs[] = $root . '/privat';
        }
        $parent = dirname($root);
        if ($parent !== '' && $parent !== '.' && $parent !== '/' && $parent !== $root) {
            $dirs[] = $parent . '/privat';
        }
    }

    return array_values(array_unique($dirs));
}

/** @return list<string> */
function flow_auth_candidate_paths(): array
{
    $paths = [];
    foreach (flow_auth_search_roots() as $root) {
        $paths[] = $root . '/data/.private/passwords.json';
    }
    foreach (flow_auth_privat_dirs() as $dir) {
        $paths[] = $dir . '/passwords.json';
        $paths[] = $dir . '/.passwords.json';
    }

    return array_values(array_unique($paths));
}

function flow_auth_canonical_file(string $path): string
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0")) {
        return '';
    }
    if (is_link($path)) {
        $real = realpath($path);
        if (!is_string($real) || $real === '') {
            return '';
        }

        return flow_auth_normalize_path($real);
    }
    $real = realpath($path);
    if (is_string($real) && $real !== '') {
        return flow_auth_normalize_path($real);
    }

    return flow_auth_normalize_path($path);
}

/** True when this file is the store login will actually accept. */
function flow_auth_file_is_login_store(string $path): bool
{
    if ($path === '' || !is_file($path)) {
        return false;
    }
    $data = flow_auth_read_file($path);

    return $data['secret'] !== '' && $data['hashes'] !== [];
}

function flow_auth_follow_private(string $path): string
{
    if ($path === '' || !is_link($path)) {
        return $path;
    }
    $real = realpath($path);
    if (!is_string($real) || $real === '') {
        return $path;
    }
    $real = str_replace('\\', '/', $real);

    return flow_auth_path_is_private($real) ? $real : $path;
}

function flow_auth_path_kind(string $path): string
{
    if ($path === '' || !is_file($path)) {
        return 'missing';
    }
    $check = flow_auth_canonical_file($path);
    if ($check === '') {
        return 'missing';
    }
    foreach (flow_auth_privat_dirs() as $dir) {
        if (flow_auth_path_inside($check, $dir)) {
            return 'privat';
        }
    }
    if (preg_match('#/data/\\.private(?:/|$)#', $check) === 1) {
        return 'data_private';
    }

    return 'other';
}

/**
 * Samma plats som login läser, när SQL inte är facit: filen. Env och config vinner som förut.
 * Bland funna filer vinner en privat butik som login kan verifiera över en kopia i webbroten.
 *
 * @return array{path:string,via:string,source:string,path_kind:string,private:int,exists:int,ready:int}
 */
function flow_auth_file_place(): array
{
    $env = getenv('FLOW_PASSWORDS_FILE');
    if ($env !== false && $env !== '') {
        return flow_auth_describe($env, 'env');
    }
    $fromConfig = trim((string) (flow_config()['passwords_file'] ?? ''));
    if ($fromConfig !== '') {
        return flow_auth_describe($fromConfig, 'config');
    }
    $existing = [];
    foreach (flow_auth_candidate_paths() as $path) {
        if (is_file($path)) {
            $existing[] = $path;
        }
    }
    $pick = null;
    foreach ($existing as $path) {
        $followed = flow_auth_follow_private($path);
        if (flow_auth_path_is_private($followed) && flow_auth_file_is_login_store($followed)) {
            $pick = $followed;
            break;
        }
    }
    if ($pick === null) {
        foreach ($existing as $path) {
            if (flow_auth_file_is_login_store($path)) {
                $pick = $path;
                break;
            }
        }
    }
    if ($pick === null) {
        foreach ($existing as $path) {
            $followed = flow_auth_follow_private($path);
            if (flow_auth_path_is_private($followed)) {
                $pick = $followed;
                break;
            }
        }
    }
    if ($pick === null && $existing !== []) {
        $pick = $existing[0];
    }
    if ($pick === null) {
        $pick = '';
        foreach (flow_auth_privat_dirs() as $dir) {
            $pick = $dir . '/passwords.json';
            break;
        }
        if ($pick === '') {
            $candidates = flow_auth_candidate_paths();
            $pick = $candidates[0] ?? '';
        }
    }

    return flow_auth_describe($pick, 'candidate');
}

/**
 * Tenant för koderna, kakorna och sessionen (fas 3 punkt 3 i docs/multitenant-plan.md).
 * Brytaren av: 1 utan att src/tenant.php laddas. Byts tenant (tester) glöms alla svar som hör till den förra.
 */
function flow_auth_tenant_id(): int
{
    if (flow_auth_tenant_pending()) {
        return 1; // preliminärt: flow_auth_resolve() svarar stängt så länge
    }
    $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
    $seen = $GLOBALS['_FLOW_AUTH_TENANT_SEEN'] ?? null;
    if ($seen !== $tenant) {
        if ($seen !== null) {
            flow_auth_tenant_flush();
        }
        $GLOBALS['_FLOW_AUTH_TENANT_SEEN'] = $tenant;
    }

    return $tenant;
}

/**
 * Brytaren på men tenanten är inte vald än (butiken öppnas, valet pågår, eller ingen anslutning före valet).
 * Då svarar auth stängt och minns inget, i stället för att tro att det är tenant 1.
 */
function flow_auth_tenant_pending(): bool
{
    $busy = !empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_TENANT_RESOLVING']);
    if (!$busy && isset($GLOBALS['_FLOW_TENANT_RESOLVED'])) {
        return false;
    }
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return false;
    }

    return $busy || (function_exists('flow_tenant_config_pdo') && flow_tenant_config_pdo() === null);
}

/** Tenantvalet föll (flow_tenant_boot_web) med brytaren på i config: inloggningen stängs i stället för att bli tenant 1. */
function flow_auth_tenant_failed(): bool
{
    if (empty($GLOBALS['_FLOW_TENANT_FAILED']) || !function_exists('flow_config')) {
        return false;
    }
    $cfg = flow_config();

    return is_array($cfg) && ($cfg['tenant_mode'] ?? false) === true;
}

/** Glömmer allt auth minns i förfrågan: kak-svar, epoch, utloggningsgränser, snabbmatchning. */
function flow_auth_tenant_flush(): void
{
    flow_auth_memo_forget();
    unset($GLOBALS['_FLOW_AUTH_EPOCH_CACHE'], $GLOBALS['_FLOW_AUTH_MATCH_FAST'], $GLOBALS['_FLOW_AUTH_HEAD_FP'], $GLOBALS['_FLOW_AUTH_MARKER'], $GLOBALS['_FLOW_AUTH_REVOCATION_UNREAD']);
    foreach (array_keys($GLOBALS) as $key) {
        if (is_string($key) && str_starts_with($key, '_FLOW_AUTH_GEN_')) {
            unset($GLOBALS[$key]);
        }
    }
}

/**
 * Kakhemligheten för tenanten. Tenant 1: filens hemlighet som förut. Andra: härledd ur samma serverhemlighet
 * (filen utanför webbroten, aldrig i databasen), så en kaka för en tenant aldrig kan signera för en annan.
 * Filens koder läses aldrig för en annan tenant. Saknas serverhemligheten är inloggningen stängd.
 */
function flow_auth_tenant_secret(string $base, int $tenant): string
{
    if ($tenant === 1 || $base === '') {
        return $base;
    }

    return hash_hmac('sha256', 'flowstack-auth-tenant|' . $tenant, $base);
}

/** Minnesnamn per tenant. Tenant 1 behåller sina namn. */
function flow_auth_tenant_cache(string $name): string
{
    $tenant = flow_auth_tenant_id();

    return $tenant === 1 ? $name : $name . '_t' . $tenant;
}

/** Tid i databasen: Europe/Stockholm, som flow_now(). */
function flow_auth_stamp(): string
{
    return function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
}

/** SQL kan skapas och importeras till: schemaändring tillåten, SQL-driver och en SQLite-fil som finns. */
function flow_auth_sql_wanted(): bool
{
    // flow live kör med schema_ddl av och är orört så länge ingen import gjorts.
    if (!function_exists('flow_schema_ddl_allowed') || !flow_schema_ddl_allowed()) {
        return false;
    }
    if (!function_exists('flow_driver') || !in_array(flow_driver(), ['sqlite', 'mysql'], true)) {
        return false;
    }

    // Som flow_auth_epoch: auth skapar inte SQLite-filen.
    return !(function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing());
}

/** Textfil bredvid passwords.json. Finns den är koderna importerade och filen får aldrig vara källa igen. */
function flow_auth_marker_path(): string
{
    $path = flow_auth_path();

    return $path === '' ? '' : dirname($path) . '/passwords.auth-sql-imported';
}

function flow_auth_marker(): bool
{
    if (!isset($GLOBALS['_FLOW_AUTH_MARKER']) || !is_bool($GLOBALS['_FLOW_AUTH_MARKER'])) {
        $path = flow_auth_marker_path();
        $GLOBALS['_FLOW_AUTH_MARKER'] = $path !== '' && is_file($path);
    }

    return $GLOBALS['_FLOW_AUTH_MARKER'];
}

/**
 * Ingen hemlighet i markören. Följer med vid flytt av filerna, tillsammans med tabellerna auth_users och auth_users_meta.
 * Misslyckas skrivningen loggas en rad utan innehåll och inloggningen lämnas öppen (databasmarkören räcker
 * för den här requesten; nästa request provar igen).
 */
function flow_auth_marker_write(): bool
{
    if (flow_auth_tenant_id() !== 1) {
        return false; // markören är flows (tenant 1)
    }
    $path = flow_auth_marker_path();
    if ($path !== '' && @file_put_contents($path, "Tenant 1: inloggningskoderna är importerade till SQL (auth_users). SQL är facit. Ta inte bort.\n", LOCK_EX) !== false) {
        @chmod($path, 0600);
        $GLOBALS['_FLOW_AUTH_MARKER'] = true;

        return true;
    }
    error_log('auth: importmarkören passwords.auth-sql-imported kunde inte skrivas');

    return false;
}

/**
 * Var koderna läses.
 * file: filen (demo, pinnad fil som testläge, eller ingen import och ingen SQL att importera till).
 * sql: tabellen auth_users i $pdo.
 * closed: koderna stängda. Efter en import (markören) eller när SQL ska läsas men inte kan det
 * får filen aldrig bli källa, så en borttagen kod och dess kaka kan inte komma tillbaka.
 *
 * @return array{mode:string,pdo:?PDO}
 */
function flow_auth_resolve(): array
{
    $file = ['mode' => 'file', 'pdo' => null];
    $closed = ['mode' => 'closed', 'pdo' => null];
    if (flow_auth_tenant_pending()) {
        $GLOBALS['_FLOW_AUTH_SQL_NESTED'] = true;

        return $closed;
    }
    if (flow_auth_tenant_failed()) {
        return $closed;
    }
    $tenant = flow_auth_tenant_id();
    if ($tenant !== 1) {
        return flow_auth_resolve_tenant($tenant);
    }
    if (flow_auth_forced_passwords_path() !== '') {
        return $file;
    }
    $marker = flow_auth_marker();
    if (!$marker && !flow_auth_sql_wanted()) {
        return $file;
    }
    if (!empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_SCHEMA_MIGRATING'])) {
        // Butiken öppnas (anslutningen märks med inloggad användare). Rensas när butiken är öppen.
        $GLOBALS['_FLOW_AUTH_SQL_NESTED'] = true;

        return $closed;
    }
    if ($marker && function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
        flow_auth_sql_log('importen är gjord men databasfilen saknas, inloggningen är stängd');

        return $closed;
    }
    $pdo = flow_auth_store_pdo();
    if (!$pdo instanceof PDO) {
        flow_auth_sql_log('ingen databasanslutning, inloggningen är stängd');

        return $closed;
    }
    flow_auth_memo_settle();
    $state = flow_auth_sql_prepare($pdo, $marker);

    return $state === 'ok' ? ['mode' => 'sql', 'pdo' => $pdo] : ($state === 'file' ? $file : $closed);
}

/**
 * Tenant > 1: bara SQL (auth_users WHERE tenant_id), annars stängt. Aldrig passwords.json, ingen import
 * och ingen markör: de är flows (tenant 1).
 *
 * @return array{mode:string,pdo:?PDO}
 */
function flow_auth_resolve_tenant(int $tenant): array
{
    $closed = ['mode' => 'closed', 'pdo' => null];
    if (!empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_SCHEMA_MIGRATING'])) {
        $GLOBALS['_FLOW_AUTH_SQL_NESTED'] = true;

        return $closed;
    }
    if (function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
        return $closed;
    }
    $pdo = flow_auth_store_pdo();
    if (!$pdo instanceof PDO) {
        flow_auth_sql_log('ingen databasanslutning, inloggningen är stängd (tenant ' . $tenant . ')');

        return $closed;
    }
    flow_auth_memo_settle();
    $cache = flow_pdo_cache(flow_auth_tenant_cache('auth_users_ready'));
    if (isset($cache[$pdo])) {
        return $cache[$pdo] === 'ok' ? ['mode' => 'sql', 'pdo' => $pdo] : $closed;
    }
    $busy = flow_pdo_tx_busy($pdo);
    $ok = flow_auth_sql_shape_ok($pdo);
    if (!$ok && !$busy && flow_auth_sql_wanted()) {
        try {
            flow_ensure_users($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        } catch (Throwable $e) {
            flow_auth_sql_log('auth_users kan inte skapas, inloggningen är stängd (tenant ' . $tenant . ')', $e);
        }
        $ok = flow_auth_sql_shape_ok($pdo);
    }
    if (!$ok) {
        flow_auth_sql_log('auth_users saknas eller har fel kolumner, inloggningen är stängd (tenant ' . $tenant . ')');
    }
    if ($ok || !$busy) {
        $cache[$pdo] = $ok ? 'ok' : 'closed';
    }

    return $ok ? ['mode' => 'sql', 'pdo' => $pdo] : $closed;
}

/** Anslutningen via butiken (flow_store ligger i kärnan; datastore.php är inte laddad före flow_gate()). */
function flow_auth_store_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    if (function_exists('flow_driver') && !in_array(flow_driver(), ['sqlite', 'mysql'], true)) {
        return null;
    }
    try {
        $store = flow_store();

        return $store instanceof FlowPdoStore ? $store->pdo() : null;
    } catch (Throwable $e) {
        flow_auth_sql_log('butiken kunde inte öppnas', $e);

        return null;
    }
}

/** Svar sparade medan butiken öppnades (stängt läge) glöms när butiken är öppen. */
function flow_auth_memo_settle(): void
{
    if (!empty($GLOBALS['_FLOW_AUTH_SQL_NESTED']) && empty($GLOBALS['_FLOW_STORE_OPENING']) && empty($GLOBALS['_FLOW_SCHEMA_MIGRATING']) && empty($GLOBALS['_FLOW_TENANT_RESOLVING'])) {
        unset($GLOBALS['_FLOW_AUTH_SQL_NESTED']);
        flow_auth_memo_forget();
    }
}

/** En loggrad när SQL-läget stänger eller lämnar över till filen: orsak, klass och meddelande, aldrig parametrar. */
function flow_auth_sql_log(string $why, ?Throwable $e = null): void
{
    error_log('auth: ' . $why . ($e === null ? '' : ': ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 200)));
}

/**
 * Skapar tabellerna vid behov och importerar filen en gång. 'ok', 'closed', eller 'file'.
 * 'file' gäller bara innan någon import är gjord (ingen rad i auth_users_meta och ingen markör):
 * databasen svarar men tabellerna kan inte skapas (databasanvändare utan CREATE), eller de har
 * andra kolumner än koden väntar sig (äldre tabell med samma namn). När importen är gjord blir
 * det aldrig 'file'. Ingen import och ingen markör i en pågående transaktion (den kan rullas
 * tillbaka efter att markören skrivits). Allt som stänger loggas.
 */
function flow_auth_sql_prepare(PDO $pdo, bool $marker): string
{
    $cache = flow_pdo_cache('auth_users_ready');
    if (isset($cache[$pdo])) {
        return (string) $cache[$pdo];
    }
    $busy = flow_pdo_tx_busy($pdo);
    $state = 'closed';
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $has = null;
        try {
            $has = flow_auth_sql_has_meta($pdo);
        } catch (Throwable $e) {
            if ($marker) {
                flow_auth_sql_log('importen är gjord men auth_users_meta går inte att läsa, inloggningen är stängd', $e);
            } elseif ($busy) {
                flow_auth_sql_log('auth_users saknas och skapas inte i en pågående transaktion, inloggningen är stängd för requesten');
            } else {
                try {
                    flow_ensure_users($pdo, $driver);
                    $has = flow_auth_sql_has_meta($pdo);
                } catch (Throwable $e) {
                    try {
                        $pdo->query('SELECT 1')->fetchColumn();
                        flow_auth_sql_log('auth_users kan inte skapas, inloggningen läser passwords.json', $e);
                        $state = 'file';
                    } catch (Throwable $e) {
                        flow_auth_sql_log('databasen svarar inte, inloggningen är stängd', $e);
                    }
                }
            }
        }
        if ($has === true) {
            // Importen är gjord: SQL är facit, aldrig filen.
            $state = 'ok';
        } elseif ($has === false && $marker) {
            flow_auth_sql_log('markören finns men auth_users_meta saknar importen, inloggningen är stängd');
        } elseif ($has === false && $busy) {
            flow_auth_sql_log('ingen import i en pågående transaktion, inloggningen är stängd för requesten');
        } elseif ($has === false && !flow_auth_sql_shape_ok($pdo)) {
            // En äldre tabell med samma namn men andra kolumner: filen gäller, ingen import.
            flow_auth_sql_log('tabellen auth_users har fel kolumner, inloggningen läser passwords.json');
            $state = 'file';
        } elseif ($has === false) {
            flow_auth_sql_import($pdo, $driver);
            $state = 'ok';
        }
        if ($state === 'ok' && !$marker && !$busy && flow_auth_sql_has_meta($pdo)) {
            flow_auth_marker_write();
        }
    } catch (Throwable $e) {
        flow_auth_sql_log('SQL-läget stängde inloggningen', $e);
        $state = 'closed';
    }
    if ($state === 'ok' || !$busy) {
        $cache[$pdo] = $state;
    }

    return $state;
}

/** Tabellerna har kolumnerna koden använder. False om en äldre tabell med samma namn har annan form. */
function flow_auth_sql_shape_ok(PDO $pdo): bool
{
    try {
        $tenant = flow_auth_tenant_id();
        $stmt = $pdo->prepare('SELECT id, tenant_id, fp, hash, email, label, created_at FROM auth_users WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$tenant]);
        $stmt->closeCursor();
        $stmt = $pdo->prepare('SELECT tenant_id, imported_at FROM auth_users_meta WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$tenant]);
        $stmt->closeCursor();

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_auth_sql_has_meta(PDO $pdo): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM auth_users_meta WHERE tenant_id = ?');
    $stmt->execute([flow_auth_tenant_id()]);
    $row = $stmt->fetchColumn();
    $stmt->closeCursor();

    return $row !== false;
}

/**
 * En post i lösenordsfilen som rad: hash, e-post (normaliserad) och en visningsetikett utan hash.
 *
 * @return array{hash:string,email:string,label:string}|null
 */
function flow_auth_row_from_item(mixed $key, mixed $item): ?array
{
    $hash = is_array($item) ? trim((string) ($item['hash'] ?? '')) : trim((string) $item);
    if ($hash === '') {
        return null;
    }
    $email = '';
    $labels = [];
    if (is_string($key) && !is_numeric($key)) {
        $labels[] = $key;
        if (!is_array($item) && str_contains($key, '@')) {
            $email = trim($key);
        }
    }
    if (is_array($item)) {
        $email = trim((string) ($item['email'] ?? ''));
        foreach ($item as $field => $val) {
            if ($field === 'hash' || !is_scalar($val) || str_starts_with((string) $val, '$2')) {
                continue;
            }
            $labels[] = $field . '=' . substr((string) $val, 0, 60);
        }
    }
    $label = implode(', ', $labels);

    return [
        'hash' => $hash,
        'email' => flow_normalize_person_email($email) ?? '',
        'label' => function_exists('mb_substr') ? mb_substr($label, 0, 255, 'UTF-8') : substr($label, 0, 255),
    ];
}

/** Posterna i en lösenordsfil, som de ligger där (lista eller nyckel => post). */
function flow_auth_file_list(string $path): array
{
    $raw = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
    if (!is_array($raw)) {
        return [];
    }
    if (isset($raw['hashes']) && is_array($raw['hashes'])) {
        return $raw['hashes'];
    }

    return isset($raw['secret']) ? [] : $raw;
}

/**
 * Engångsimport av filen för tenant 1. Idempotent: INSERT IGNORE/OR IGNORE, en transaktion, och
 * raden i auth_users_meta är markören. En kod som senare tas bort väcks alltså inte till liv av filen.
 * Saknas filen, hemligheten eller koderna importeras inget och nästa request provar igen.
 * Filen skrivs aldrig.
 */
function flow_auth_sql_import(PDO $pdo, string $driver): void
{
    if (flow_auth_tenant_id() !== 1) {
        return; // passwords.json är flows (tenant 1)
    }
    $path = flow_auth_file_place()['path'];
    $file = flow_auth_read_file($path);
    if ($file['secret'] === '' || $file['hashes'] === []) {
        return;
    }
    $rows = [];
    foreach (flow_auth_file_list($path) as $key => $item) {
        $row = flow_auth_row_from_item($key, $item);
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    if ($rows === []) {
        return;
    }
    $metaSql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO auth_users_meta (tenant_id, imported_at) VALUES (?, ?)'
        : 'INSERT OR IGNORE INTO auth_users_meta (tenant_id, imported_at) VALUES (?, ?)';
    $userSql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO auth_users (tenant_id, fp, hash, email, label, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        : 'INSERT OR IGNORE INTO auth_users (tenant_id, fp, hash, email, label, created_at) VALUES (?, ?, ?, ?, ?, ?)';
    $tenant = flow_auth_tenant_id();
    $now = flow_auth_stamp();
    flow_pdo_transaction($pdo, static function (PDO $tx) use ($metaSql, $userSql, $rows, $tenant, $now): void {
        if (flow_auth_sql_has_meta($tx)) {
            return;
        }
        $meta = $tx->prepare($metaSql);
        $meta->execute([$tenant, $now]);
        if ($meta->rowCount() === 0) {
            // En samtidig första-import hann före. Lägg inte tillbaka koder som den kan ha tagit bort.
            return;
        }
        $ins = $tx->prepare($userSql);
        foreach ($rows as $row) {
            $ins->execute([$tenant, flow_auth_hash_fingerprint($row['hash']), $row['hash'], $row['email'], $row['label'], $now]);
        }
    });
}

/**
 * Läser koderna för tenanten. Ingen APCu och inget kvar mellan requests, så en borttagen rad
 * gäller i nästa request. Läsfel stänger (tom butik), aldrig en gammal fil.
 */
function flow_auth_sql_data(PDO $pdo, bool $reload): array
{
    $memo = flow_pdo_cache(flow_auth_tenant_cache('auth_users_data'));
    if ($reload) {
        unset($memo[$pdo]);
        flow_auth_memo_forget();
    }
    if (isset($memo[$pdo])) {
        return $memo[$pdo];
    }
    $tenant = flow_auth_tenant_id();
    try {
        // Kakhemligheten stannar i filen (utanför databasen). Saknas den är inloggningen stängd.
        $secret = flow_auth_tenant_secret(flow_auth_read_file(flow_auth_path())['secret'], $tenant);
        $stmt = $pdo->prepare('SELECT hash, email, label FROM auth_users WHERE tenant_id = ? ORDER BY id');
        $stmt->execute([$tenant]);
        $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        flow_auth_sql_log('auth_users går inte att läsa, inloggningen är stängd', $e);
        $GLOBALS['_FLOW_AUTH_SQL_READ_FAILED'] = true; // tillfälligt fel, inte «kakan saknar konto» (flow_auth_denial)

        return ['secret' => '', 'hashes' => [], 'entries' => [], 'rows' => []];
    }
    unset($GLOBALS['_FLOW_AUTH_SQL_READ_FAILED']);
    $data = ['secret' => $secret, 'hashes' => [], 'entries' => [], 'rows' => []];
    foreach ($found as $row) {
        $hash = trim((string) ($row['hash'] ?? ''));
        if ($hash === '') {
            continue;
        }
        $email = (string) ($row['email'] ?? '');
        $data['hashes'][] = $hash;
        $data['entries'][] = ['email' => $email, 'hash' => $hash];
        $data['rows'][] = ['hash' => $hash, 'email' => $email, 'label' => (string) ($row['label'] ?? '')];
    }
    $memo[$pdo] = $data;

    return $data;
}

/**
 * Posterna som diagnosen visar (fp, etikett, e-post), från SQL eller filen.
 * SQL-poster bär etiketten i '_label'.
 */
function flow_auth_raw_list(): array
{
    $rows = flow_auth_data()['rows'] ?? null;
    if (is_array($rows)) {
        return array_map(static fn(array $r): array => ['hash' => $r['hash'], 'email' => $r['email'], '_label' => $r['label']], $rows);
    }
    if (flow_auth_tenant_id() !== 1) {
        return []; // filen är flows
    }

    return flow_auth_file_list(flow_auth_path());
}

/** Lägger en hash i users för tenanten. True också när den redan finns. Klartext kommer aldrig hit. */
function flow_auth_sql_add(PDO $pdo, string $hash): bool
{
    if (strlen($hash) > 255) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $sql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO auth_users (tenant_id, fp, hash, email, label, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        : 'INSERT OR IGNORE INTO auth_users (tenant_id, fp, hash, email, label, created_at) VALUES (?, ?, ?, ?, ?, ?)';
    $tenant = flow_auth_tenant_id();
    $fp = flow_auth_hash_fingerprint($hash);
    try {
        $pdo->prepare($sql)->execute([$tenant, $fp, $hash, '', '', flow_auth_stamp()]);
        $check = $pdo->prepare('SELECT hash FROM auth_users WHERE tenant_id = ? AND fp = ?');
        $check->execute([$tenant, $fp]);
        $saved = $check->fetchColumn();
        $check->closeCursor();
    } catch (Throwable) {
        return false;
    }
    flow_auth_data(true);

    return is_string($saved) && strlen($saved) === strlen($hash) && hash_equals($saved, $hash);
}

/** Tar bort en hash utan etikett (återrullning av en begränsad användare som inte blev klar). */
function flow_auth_sql_drop(PDO $pdo, string $hash): bool
{
    try {
        $stmt = $pdo->prepare('DELETE FROM auth_users WHERE tenant_id = ? AND fp = ? AND hash = ? AND email = ?');
        $stmt->execute([flow_auth_tenant_id(), flow_auth_hash_fingerprint($hash), $hash, '']);
        $removed = $stmt->rowCount() > 0;
    } catch (Throwable) {
        return false;
    }
    flow_auth_data(true);

    return $removed;
}

/**
 * Platsen login läser: SQL (tabellen auth_users) när den är facit, annars filen.
 *
 * @return array{path:string,via:string,source:string,path_kind:string,private:int,exists:int,ready:int}
 */
function flow_auth_place(): array
{
    if (flow_auth_resolve()['mode'] !== 'file') {
        return ['path' => '', 'via' => 'sql', 'source' => 'sql', 'path_kind' => 'sql', 'private' => 1, 'exists' => 1, 'ready' => flow_auth_ready() ? 1 : 0];
    }

    return flow_auth_file_place();
}

/**
 * @return array{path:string,via:string,source:string,path_kind:string,private:int,exists:int,ready:int}
 */
function flow_auth_describe(string $path, string $via): array
{
    $followed = flow_auth_follow_private($path);
    $use = ($followed !== $path && flow_auth_path_is_private($followed)) ? $followed : $path;

    return [
        'path' => $use,
        'via' => $via,
        'source' => 'file',
        'path_kind' => flow_auth_path_kind($use),
        'private' => flow_auth_path_is_private($use) ? 1 : 0,
        'exists' => is_file($use) ? 1 : 0,
        'ready' => flow_auth_file_is_login_store($use) ? 1 : 0,
    ];
}

/** Filens väg (läs-reserv och engångsimport). I SQL-läget skrivs den aldrig. */
function flow_auth_path(): string
{
    return flow_auth_file_place()['path'];
}

/**
 * Read-only description of the store login uses.
 * No path, no hashes, no secret, no code.
 *
 * @return array{ok:bool,source:string,path_kind:string,via:string,private:int,exists:int,ready:int,status:int}
 */
function flow_auth_diag(): array
{
    $place = flow_auth_place();

    return [
        'ok' => true,
        'source' => (string) ($place['source'] ?? 'file'),
        'path_kind' => (string) ($place['path_kind'] ?? 'missing'),
        'via' => (string) ($place['via'] ?? ''),
        'private' => !empty($place['private']) ? 1 : 0,
        'exists' => !empty($place['exists']) ? 1 : 0,
        'ready' => flow_auth_ready() ? 1 : 0,
        'status' => 200,
    ];
}

function flow_auth_apcu_key(string $path): string
{
    return 'flow_auth1_' . hash('sha256', $path);
}

function flow_auth_data(bool $reload = false): array
{
    if ($reload) {
        unset($GLOBALS['_FLOW_AUTH_MARKER']);
    }
    $src = flow_auth_resolve();
    if ($src['mode'] === 'sql') {
        return flow_auth_sql_data($src['pdo'], $reload);
    }
    if ($src['mode'] === 'closed' || flow_auth_tenant_id() !== 1) {
        return ['secret' => '', 'hashes' => [], 'entries' => [], 'rows' => []];
    }
    static $data;
    static $loadedPath;
    $path = flow_auth_path();
    $key = $path !== '' ? flow_auth_apcu_key($path) : '';
    if ($reload && $key !== '' && function_exists('apcu_delete')) {
        apcu_delete($key);
    }
    if ($reload) {
        flow_auth_memo_forget();
    }
    if (!$reload && $data !== null && $loadedPath === $path) {
        return $data;
    }
    if ($loadedPath !== null && $loadedPath !== $path) {
        flow_auth_memo_forget();
    }
    if (!$reload && $key !== '' && function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch($key, $ok);
        if ($ok && is_array($hit) && isset($hit['hashes']) && is_array($hit['hashes'])) {
            $loadedPath = $path;
            $data = $hit;

            return $data;
        }
    }
    $loadedPath = $path;
    $data = flow_auth_read_file($path);
    // En tom läsning (filen saknas en stund under bytet, trasig JSON) cachas aldrig över förfrågningar: den loggade annars ut alla i 60 s.
    if ($key !== '' && ($data['secret'] ?? '') !== '' && function_exists('apcu_store')) {
        apcu_store($key, $data, 60);
    }

    return $data;
}

function flow_auth_read_file(string $path): array
{
    $empty = ['secret' => '', 'hashes' => []];
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return $empty;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $empty;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $empty;
    }
    if (!isset($decoded['hashes']) && !isset($decoded['secret'])) {
        return [
            'secret' => '',
            'hashes' => flow_auth_normalize_hashes($decoded),
            'entries' => flow_auth_normalize_entries($decoded),
        ];
    }
    $hashes = $decoded['hashes'] ?? [];
    $raw = is_array($hashes) ? $hashes : [];
    return [
        'secret' => trim((string) ($decoded['secret'] ?? '')),
        'hashes' => flow_auth_normalize_hashes($raw),
        'entries' => flow_auth_normalize_entries($raw),
    ];
}

function flow_auth_normalize_hashes(array $raw): array
{
    $out = [];
    foreach ($raw as $item) {
        if (is_array($item)) {
            $hash = trim((string) ($item['hash'] ?? ''));
        } else {
            $hash = trim((string) $item);
        }
        if ($hash !== '') {
            $out[] = $hash;
        }
    }
    return $out;
}

function flow_auth_normalize_entries(array $raw): array
{
    $out = [];
    foreach ($raw as $key => $item) {
        $email = '';
        $hash = '';
        if (is_array($item)) {
            $hash = trim((string) ($item['hash'] ?? ''));
            $email = trim((string) ($item['email'] ?? ''));
        } else {
            $hash = trim((string) $item);
            if (is_string($key) && !is_numeric($key) && str_contains($key, '@')) {
                $email = trim($key);
            }
        }
        if ($hash === '') {
            continue;
        }
        $out[] = [
            'email' => flow_normalize_person_email($email) ?? '',
            'hash' => $hash,
        ];
    }
    return $out;
}

function flow_auth_entries(bool $reload = false): array
{
    return flow_auth_data($reload)['entries'] ?? [];
}

function flow_auth_hashes(bool $reload = false): array
{
    return flow_auth_data($reload)['hashes'];
}

function flow_auth_secret(bool $reload = false): string
{
    return flow_auth_data($reload)['secret'];
}

function flow_auth_ready(bool $reload = false): bool
{
    $data = flow_auth_data($reload);
    return $data['secret'] !== '' && $data['hashes'] !== [];
}

function flow_auth_hash_fingerprint(string $hash): string
{
    $hash = trim($hash);
    if ($hash === '') {
        return '';
    }
    return substr(hash('sha256', $hash), 0, 16);
}

/**
 * True when the file is outside the web root. data/.private is not outside.
 * A symlink counts only as its target.
 */
function flow_auth_path_is_outside_web(string $path): bool
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0") || !is_file($path)) {
        return false;
    }
    $check = flow_auth_canonical_file($path);
    if ($check === '') {
        return false;
    }
    $web = flow_auth_web_root_canonical();
    if ($web !== '' && is_dir($web . '/public_html')) {
        if (flow_auth_path_inside($check, $web . '/public_html')) {
            return false;
        }
        if (flow_auth_path_inside($check, $web . '/privat')) {
            return true;
        }
    }
    if ($web !== '' && flow_auth_path_inside($check, $web)) {
        return false;
    }

    return true;
}

function flow_auth_is_login_data_private_file(string $check): bool
{
    return preg_match('#/data/\\.private/(?:\\.)?passwords\\.json$#', $check) === 1;
}

function flow_auth_forced_passwords_path(): string
{
    $env = getenv('FLOW_PASSWORDS_FILE');
    if ($env !== false && $env !== '') {
        return $env;
    }

    return trim((string) (flow_config()['passwords_file'] ?? ''));
}

function flow_auth_same_file(string $a, string $b): bool
{
    if ($a === '' || $b === '') {
        return false;
    }
    $left = flow_auth_canonical_file($a);
    $right = flow_auth_canonical_file($b);

    return $left !== '' && $left === $right;
}

/** Another candidate outside the web root is the store login would pick first. */
function flow_auth_outside_login_store_exists(string $exceptCheck): bool
{
    foreach (flow_auth_candidate_paths() as $candidate) {
        if (!is_file($candidate)) {
            continue;
        }
        $check = flow_auth_canonical_file($candidate);
        if ($check === '' || $check === $exceptCheck) {
            continue;
        }
        if (flow_auth_path_is_outside_web($candidate) && flow_auth_file_is_login_store($candidate)) {
            return true;
        }
    }

    return false;
}

function flow_auth_htaccess_denies(string $file): bool
{
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        return false;
    }
    $text = (string) file_get_contents($file);

    return preg_match('/Require\s+all\s+denied/i', $text) === 1
        || preg_match('/Deny\s+from\s+all/i', $text) === 1;
}

function flow_auth_deny_htaccess_block(): string
{
    return "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";
}

/**
 * data/.private/.htaccess. Create it when missing. An existing file is left
 * as-is when it already denies, otherwise the deny block is appended.
 * Nothing already in the file is removed.
 */
function flow_auth_ensure_data_private_htaccess(string $dir): bool
{
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    if ($dir === '' || !preg_match('#/data/\\.private$#', $dir) || !is_dir($dir)) {
        return false;
    }
    $path = $dir . '/.htaccess';
    $parent = dirname($dir) . '/.htaccess';
    if (is_link($path)) {
        return flow_auth_htaccess_denies($path) || flow_auth_htaccess_denies($parent);
    }
    if (!is_file($path)) {
        if (file_put_contents($path, flow_auth_deny_htaccess_block(), LOCK_EX) !== false) {
            @chmod($path, 0644);
        }
    } elseif (!flow_auth_htaccess_denies($path)) {
        $existing = (string) file_get_contents($path);
        $sep = ($existing !== '' && !str_ends_with($existing, "\n")) ? "\n" : '';
        file_put_contents($path, $existing . $sep . flow_auth_deny_htaccess_block(), LOCK_EX);
    }

    return flow_auth_htaccess_denies($path) || flow_auth_htaccess_denies($parent);
}

/**
 * True when login may write this passwords file.
 * privat/ beside public_html is private. So is data/.private/passwords.json
 * when that file is the store login uses and data/.private has a deny
 * .htaccess (Require all denied or Deny from all). Other files inside
 * public_html stay blocked. A symlink counts only as its target.
 */
function flow_auth_path_is_private(string $path): bool
{
    if (flow_auth_path_is_outside_web($path)) {
        return true;
    }
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0") || !is_file($path)) {
        return false;
    }
    $check = flow_auth_canonical_file($path);
    if ($check === '' || !flow_auth_is_login_data_private_file($check)) {
        return false;
    }
    $forced = flow_auth_forced_passwords_path();
    if ($forced !== '') {
        if (!flow_auth_same_file($forced, $path) || !flow_auth_file_is_login_store($path)) {
            return false;
        }
    } elseif (flow_auth_outside_login_store_exists($check) || !flow_auth_file_is_login_store($path)) {
        return false;
    }

    return flow_auth_ensure_data_private_htaccess(dirname($path));
}

/**
 * Append one password hash to the existing privat passwords file.
 * The plaintext is never passed here and is never written.
 */
function flow_auth_append_hash(string $hash): bool
{
    $hash = trim($hash);
    if ($hash === '' || !str_starts_with($hash, '$') || strlen($hash) < 20) {
        return false;
    }
    $src = flow_auth_resolve();
    if ($src['mode'] === 'sql') {
        return flow_auth_sql_add($src['pdo'], $hash);
    }
    if ($src['mode'] === 'closed') {
        return false;
    }
    $path = flow_auth_path();
    if (!flow_auth_path_is_private($path)) {
        return false;
    }
    $raw = json_decode((string) file_get_contents($path), true);
    if (!is_array($raw) || !isset($raw['hashes']) || !is_array($raw['hashes'])) {
        return false;
    }
    foreach ($raw['hashes'] as $item) {
        $existing = is_array($item) ? trim((string) ($item['hash'] ?? '')) : trim((string) $item);
        if ($existing !== '' && strlen($existing) === strlen($hash) && hash_equals($existing, $hash)) {
            flow_auth_data(true);

            return true;
        }
    }
    $raw['hashes'][] = ['hash' => $hash];
    $json = json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = dirname($path) . '/.pw-' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    @chmod($path, 0600);
    flow_auth_data(true);

    return true;
}

/** Drop one unlabeled hash. Used only to roll back a restricted user that did not finish saving. */
function flow_auth_remove_hash(string $hash): bool
{
    $hash = trim($hash);
    if ($hash === '' || !str_starts_with($hash, '$')) {
        return false;
    }
    $src = flow_auth_resolve();
    if ($src['mode'] === 'sql') {
        return flow_auth_sql_drop($src['pdo'], $hash);
    }
    if ($src['mode'] === 'closed') {
        return false;
    }
    $path = flow_auth_path();
    if (!flow_auth_path_is_private($path)) {
        return false;
    }
    $raw = json_decode((string) file_get_contents($path), true);
    if (!is_array($raw) || !isset($raw['hashes']) || !is_array($raw['hashes'])) {
        return false;
    }
    $next = [];
    $removed = false;
    foreach ($raw['hashes'] as $item) {
        $existing = is_array($item) ? trim((string) ($item['hash'] ?? '')) : trim((string) $item);
        $email = is_array($item) ? trim((string) ($item['email'] ?? '')) : '';
        if (!$removed && $email === '' && $existing !== '' && strlen($existing) === strlen($hash) && hash_equals($existing, $hash)) {
            $removed = true;
            continue;
        }
        $next[] = $item;
    }
    if (!$removed) {
        return false;
    }
    $raw['hashes'] = $next;
    $json = json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = dirname($path) . '/.pw-' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    @chmod($path, 0600);
    flow_auth_data(true);

    return true;
}

/** Glömmer kak-svar för den här förfrågan. Anropas när lösenordsfilen eller epoch läses om. */
function flow_auth_memo_forget(): void
{
    unset(
        $GLOBALS['_FLOW_AUTH_PAYLOAD'],
        $GLOBALS['_FLOW_AUTH_FP_ENTRY'],
        $GLOBALS['_FLOW_AUTH_FP_ALIAS'],
        $GLOBALS['_FLOW_AUTH_EMAIL'],
        $GLOBALS['_FLOW_AUTH_OK'],
        $GLOBALS['_FLOW_SFA_MEMO'],
        $GLOBALS['_FLOW_SFA_PA'],
        $GLOBALS['_FLOW_PA_TOTP'],
        $GLOBALS['_FLOW_CSRF_SIGNED'],
        $GLOBALS['_FLOW_CSRF_FIELD']
    );
}

function flow_auth_entry_by_fingerprint(string $fp): ?array
{
    $fp = strtolower(trim($fp));
    if ($fp === '' || !ctype_xdigit($fp) || strlen($fp) !== 16) {
        return null;
    }
    flow_auth_memo_settle();
    $memo = $GLOBALS['_FLOW_AUTH_FP_ENTRY'] ?? null;
    if (is_array($memo) && array_key_exists($fp, $memo)) {
        $hit = $memo[$fp];

        return is_array($hit) ? $hit : null;
    }
    $found = null;
    foreach (flow_auth_entries() as $entry) {
        $hash = (string) ($entry['hash'] ?? '');
        if ($hash !== '' && hash_equals(flow_auth_hash_fingerprint($hash), $fp)) {
            $found = $entry;
            break;
        }
    }
    if (!isset($GLOBALS['_FLOW_AUTH_FP_ENTRY']) || !is_array($GLOBALS['_FLOW_AUTH_FP_ENTRY'])) {
        $GLOBALS['_FLOW_AUTH_FP_ENTRY'] = [];
    }
    $GLOBALS['_FLOW_AUTH_FP_ENTRY'][$fp] = $found ?? false;

    return $found;
}

function flow_auth_entry_by_email(?string $email): ?array
{
    $email = flow_normalize_person_email($email);
    if ($email === null) {
        return null;
    }
    $found = null;
    foreach (flow_auth_entries() as $entry) {
        $entryEmail = flow_normalize_person_email((string) ($entry['email'] ?? ''));
        if ($entryEmail === null || $entryEmail !== $email) {
            continue;
        }
        if ($found !== null) {
            return null;
        }
        $found = $entry;
    }
    return $found;
}

function flow_auth_email_listed(?string $email): bool
{
    $email = flow_normalize_person_email($email);
    if ($email === null) {
        return false;
    }
    foreach (flow_auth_entries() as $entry) {
        $entryEmail = flow_normalize_person_email((string) ($entry['email'] ?? ''));
        if ($entryEmail !== null && $entryEmail === $email) {
            return true;
        }
    }
    return false;
}

/**
 * $via = 'pw' märker en kaka som utfärdats av personlig lösenordsinloggning (flow_pwlogin_complete), 'pwm' att TOTP/reservkod
 * dessutom klarades i samma inloggning. Märket ligger signerat sist i payloaden; äldre kakor och kodinloggning saknar det
 * (flow_is_platform_admin kräver 'pwm').
 */
function flow_auth_issue_value(?string $email = null, ?string $hash = null, string $via = ''): ?string
{
    $secret = flow_auth_secret();
    if ($secret === '') {
        return null;
    }
    $hash = trim((string) $hash);
    $fp = $hash !== '' ? flow_auth_hash_fingerprint($hash) : '';
    if ($fp === '') {
        return null;
    }
    $email = flow_normalize_person_email($email);
    $enc = $email !== null
        ? rtrim(strtr(base64_encode($email), '+/', '-_'), '=')
        : '-';
    // Utfärdad tid får inte ligga före utloggningen. auth_epoch gäller alla
    // koder (logout_all). Kodens egen gräns gäller en enskild utloggning.
    $now = flow_auth_now();
    $floor = max(flow_auth_generation_for($fp), flow_auth_epoch());
    $issued = max($now, $floor);
    // v4 bär tenanten i den signerade delen. Äldre kakor (v1–v3) gäller bara tenant 1.
    $mark = $via === 'pw' ? '.pw' : ($via === 'pwm' ? '.pwm' : ($via === 'demo' ? '.demo' : '')); // demo: gästsessionen i den öppna demon (src/demo_open.php)
    $payload = '4.' . flow_auth_tenant_id() . '.' . $fp . '.' . $enc . '.' . (string) $issued . '.' . bin2hex(random_bytes(8)) . $mark;
    return $payload . '.' . hash_hmac('sha256', $payload, $secret);
}

function flow_auth_payload(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    flow_auth_memo_settle();
    $memo = $GLOBALS['_FLOW_AUTH_PAYLOAD'] ?? null;
    if (is_array($memo) && array_key_exists($value, $memo)) {
        $cached = $memo[$value];

        return is_string($cached) ? $cached : null;
    }
    $secret = flow_auth_secret();
    $payload = null;
    if ($secret !== '') {
        $pos = strrpos($value, '.');
        if ($pos !== false) {
            $body = substr($value, 0, $pos);
            $sig = substr($value, $pos + 1);
            if ($body !== '' && $sig !== '' && hash_equals(hash_hmac('sha256', $body, $secret), $sig) && flow_auth_payload_tenant($body) === flow_auth_tenant_id()) {
                $payload = $body;
                // En demokaka gäller bara medan den öppna demon är aktiv (rätt värd, rätt tenant, config på).
                if (function_exists('flow_demo_open_payload_marked') && flow_demo_open_payload_marked($body)
                    && !(function_exists('flow_demo_open_active') && flow_demo_open_active())) {
                    $payload = null;
                }
            }
        }
    }
    if (!empty($GLOBALS['_FLOW_DEMO_OPEN_BUSY'])) {
        return $payload; // nästlat under en demo-kontroll: inget cachas (samma som flow_auth_ok)
    }
    if (!isset($GLOBALS['_FLOW_AUTH_PAYLOAD']) || !is_array($GLOBALS['_FLOW_AUTH_PAYLOAD'])) {
        $GLOBALS['_FLOW_AUTH_PAYLOAD'] = [];
    }
    $GLOBALS['_FLOW_AUTH_PAYLOAD'][$value] = $payload ?? false;

    return $payload;
}

/** Tenanten i en kakas payload: v4 bär den, v1–v3 är tenant 1. 0 när den inte går att läsa. */
function flow_auth_payload_tenant(string $payload): int
{
    $parts = explode('.', $payload, 3);
    if (($parts[0] ?? '') !== '4') {
        return 1;
    }
    $t = (string) ($parts[1] ?? '');

    return preg_match('/\A[1-9][0-9]{0,9}\z/', $t) === 1 ? (int) $t : 0;
}

/**
 * Delarna i en payload med v4 i v3:s ordning: [ver, fp, enc, issued, nonce]. Tenanten är redan kontrollerad
 * av flow_auth_payload().
 *
 * @return list<string>
 */
function flow_auth_payload_parts(string $payload): array
{
    $parts = explode('.', $payload);
    if (($parts[0] ?? '') === '4') {
        array_splice($parts, 1, 1);
    }

    return $parts;
}

/** v3 och v4 bär kodens fingeravtryck. */
function flow_auth_payload_has_fp(string $ver): bool
{
    return $ver === '3' || $ver === '4';
}

function flow_auth_decode_email_part(string $part): ?string
{
    $part = trim($part);
    if ($part === '' || $part === '-') {
        return null;
    }
    $b64 = strtr($part, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad !== 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $email = base64_decode($b64, true);
    return is_string($email) ? flow_normalize_person_email($email) : null;
}

function flow_auth_issued_at(string $payload): ?int
{
    $parts = flow_auth_payload_parts($payload);
    $ver = $parts[0] ?? '';
    if ($ver === '1' && isset($parts[1]) && ctype_digit($parts[1])) {
        return (int) $parts[1];
    }
    if ($ver === '2' && isset($parts[2]) && ctype_digit($parts[2])) {
        return (int) $parts[2];
    }
    if (flow_auth_payload_has_fp($ver) && isset($parts[3]) && ctype_digit($parts[3])) {
        return (int) $parts[3];
    }
    return null;
}

/** Glömmer vem sessionen tror är inloggad. Kakan avgör efter en utloggning. */
function flow_auth_forget_session_email(): void
{
    if (isset($_SESSION) && is_array($_SESSION) && array_key_exists('flow_email', $_SESSION)) {
        unset($_SESSION['flow_email']);
    }
}

/** Tenant 1: auth_epoch som förut. Andra: auth_epoch_t<N>, så logout_all på en kund aldrig rör en annan. */
function flow_auth_epoch_key(): string
{
    $tenant = flow_auth_tenant_id();

    return $tenant === 1 ? 'auth_epoch' : 'auth_epoch_t' . $tenant;
}

function flow_auth_epoch_pdo(): ?PDO
{
    if (!function_exists('flow_driver')) {
        return null;
    }
    $driver = flow_driver();
    if ($driver !== 'sqlite' && $driver !== 'mysql') {
        return null;
    }
    if (!empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_SCHEMA_MIGRATING'])) {
        return null;
    }
    try {
        $active = $GLOBALS['_FLOW_ACTIVE_STORE'] ?? null;
        if ($active instanceof FlowPdoStore) {
            return $active->pdo();
        }
        // Första träffen efter session_start ska inte öppna MySQL medan låset sitter.
        if (!empty($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'])) {
            return null;
        }
        if (!function_exists('flow_store')) {
            return null;
        }
        $store = flow_store();
        return $store instanceof FlowPdoStore ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * settings.auth_epoch i SQL. 0 (saknas eller otydligt) ändrar inga kakor.
 */
function flow_auth_epoch(): int
{
    flow_auth_tenant_id(); // ett tenantbyte glömmer cachen
    if (isset($GLOBALS['_FLOW_AUTH_EPOCH_CACHE']) && is_int($GLOBALS['_FLOW_AUTH_EPOCH_CACHE'])) {
        return $GLOBALS['_FLOW_AUTH_EPOCH_CACHE'];
    }
    if (!empty($GLOBALS['_FLOW_STORE_OPENING']) || flow_auth_tenant_pending()) {
        return 0;
    }
    // Cacha inte. Nästa läsning efter att flow_data_pdo skapat filen ska se epoch.
    if (function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
        return 0;
    }
    $epoch = flow_auth_revocation_read(flow_auth_epoch_key());
    if ($epoch === null) {
        return 0; // cacha aldrig 0 utan läsning: databasen kan komma tillbaka
    }
    $GLOBALS['_FLOW_AUTH_EPOCH_CACHE'] = $epoch;

    return $epoch;
}

/**
 * Läser en återkallelsegräns (auth_epoch, auth_gen_*) ur settings. null = gick inte att läsa
 * (databasfel, _FLOW_SETTINGS_BUSY, ingen anslutning fast SQL väntas): då sätts _FLOW_AUTH_REVOCATION_UNREAD
 * så flow_auth_renew_cookie aldrig signerar om kakan. Saknat eller ogiltigt värde är 0.
 */
function flow_auth_revocation_read(string $key): ?int
{
    $pdo = flow_auth_epoch_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_read')) {
        $driver = function_exists('flow_driver') ? flow_driver() : '';
        // Uppskjuten epoch (FPM före butiken) är inget fel: kollen görs om efter butiken.
        if (($driver === 'sqlite' || $driver === 'mysql') && empty($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'])) {
            $GLOBALS['_FLOW_AUTH_REVOCATION_UNREAD'] = true;
        }

        return null;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $read = flow_settings_read($pdo, $driver, $key);
    if (empty($read['ok'])) {
        // Utan settings-tabell kan ingen återkallelse ha skrivits (flow_settings_put skapar den inte): inget att missa.
        if (empty($read['busy']) && function_exists('flow_tenant_table_exists')) {
            try {
                if (!flow_tenant_table_exists($pdo, $driver, 'settings')) {
                    return 0;
                }
            } catch (Throwable) {
            }
        }
        $GLOBALS['_FLOW_AUTH_REVOCATION_UNREAD'] = true;

        return null;
    }
    $raw = $read['value'] ?? null;

    return is_string($raw) && preg_match('/\A[0-9]{1,12}\z/', $raw) === 1 ? (int) $raw : 0;
}

function flow_auth_epoch_put(int $epoch): bool
{
    if ($epoch < 1) {
        return false;
    }
    $pdo = flow_auth_epoch_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (!flow_settings_put($pdo, $driver, flow_auth_epoch_key(), (string) $epoch)) {
        return false;
    }
    $GLOBALS['_FLOW_AUTH_EPOCH_CACHE'] = $epoch;

    return true;
}

function flow_auth_logout_all_wants_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/**
 * auth.logout_all. Utan dry, eller dry=1: rapporterar epoch. dry=0 och
 * confirm=CONFIRM_YES sätter settings.auth_epoch till time().
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_auth_logout_all_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $epoch = flow_auth_epoch();
    $dry = flow_auth_logout_all_wants_dry($input);
    if ($dry) {
        return [
            'ok' => true,
            'dry' => true,
            'auth_epoch' => $epoch,
            'status' => 200,
        ];
    }
    if ((string) ($input['confirm'] ?? '') !== 'SAM_YES') {
        return [
            'ok' => false,
            'error' => 'Kräver confirm=CONFIRM_YES.',
            'dry' => false,
            'auth_epoch' => $epoch,
            'status' => 400,
        ];
    }
    $next = time();
    if (!flow_auth_epoch_put($next)) {
        return [
            'ok' => false,
            'error' => 'auth_epoch kunde inte sparas.',
            'dry' => false,
            'auth_epoch' => $epoch,
            'status' => 500,
        ];
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('auth', 'logout_all ' . date('Y-m-d H:i:s', $next), [
            'level' => 'info',
            'no_webhook' => true,
        ]);
    }

    return [
        'ok' => true,
        'dry' => false,
        'auth_epoch' => $next,
        'previous' => $epoch,
        'status' => 200,
    ];
}

function flow_auth_bound_entry(?string $value): ?array
{
    if ($value === null || $value === '') {
        return null;
    }
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return null;
    }
    $parts = flow_auth_payload_parts($payload);
    $ver = $parts[0] ?? '';
    if (flow_auth_payload_has_fp($ver)) {
        return flow_auth_entry_by_fingerprint((string) ($parts[1] ?? ''));
    }
    if ($ver === '2') {
        $email = flow_auth_decode_email_part((string) ($parts[1] ?? ''));
        return flow_auth_entry_by_email($email);
    }
    return null;
}

function flow_auth_value_ok(?string $value): bool
{
    if ($value === null || $value === '') {
        return false;
    }
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return false;
    }
    $issued = flow_auth_issued_at($payload);
    if ($issued === null) {
        return false;
    }
    $age = flow_auth_now() - $issued;
    if ($age < -60 || $age > flow_auth_ttl()) {
        return false;
    }
    if ($issued < flow_auth_epoch() || flow_auth_generation_blocks($payload)) {
        $current = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
        if ($current !== '' && strlen($current) === strlen($value) && hash_equals($current, $value)) {
            flow_auth_forget_session_email();
        }
        return false;
    }
    if (function_exists('flow_sfa_payload_marked') && flow_sfa_payload_marked($payload)) {
        return flow_sfa_cookie_ok($payload); // Super Flow Admin «Logga in»: rad i platform_admin_entries, 60 min, inget konto (src/sfa_logga_in.php)
    }
    $parts = flow_auth_payload_parts($payload);
    $ver = $parts[0] ?? '';
    if (flow_auth_payload_has_fp($ver)) {
        return flow_auth_entry_by_fingerprint((string) ($parts[1] ?? '')) !== null;
    }
    if ($ver === '2') {
        return flow_auth_email_listed(flow_auth_decode_email_part((string) ($parts[1] ?? '')));
    }
    // v1 has no email or hash. Accept while anyone is still listed.
    if ($ver === '1') {
        return flow_auth_hashes() !== [];
    }
    return false;
}

function flow_auth_email_from_value(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return null;
    }
    $parts = flow_auth_payload_parts($payload);
    $ver = $parts[0] ?? '';
    if (flow_auth_payload_has_fp($ver)) {
        // Koden (fingeravtrycket) avgör vem det är. En kaka utfärdad innan koden fick
        // e-post i passwords.json bär «-»; då gäller kodens nuvarande e-post.
        $entry = flow_auth_entry_by_fingerprint((string) ($parts[1] ?? ''));
        $entryEmail = is_array($entry) ? flow_normalize_person_email((string) ($entry['email'] ?? '')) : null;
        return $entryEmail ?? flow_auth_decode_email_part((string) ($parts[2] ?? ''));
    }
    if ($ver === '2') {
        return flow_auth_decode_email_part((string) ($parts[1] ?? ''));
    }
    return null;
}

/** Kodens fingeravtryck (16 hex, inte hemligt) i inloggningskakan, eller null. */
function flow_auth_fingerprint_from_value(?string $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return null;
    }
    $parts = flow_auth_payload_parts($payload);
    if (!flow_auth_payload_has_fp((string) ($parts[0] ?? ''))) {
        return null;
    }
    $fp = strtolower(trim((string) ($parts[1] ?? '')));

    return ($fp !== '' && ctype_xdigit($fp) && strlen($fp) === 16) ? $fp : null;
}

/** Kontots fingeravtryck när kodradens fp har flyttats till ett e-postkonto i samma tenant (auth_fp_alias), annars null. */
function flow_auth_fp_alias(string $fp): ?string
{
    if (flow_auth_cookie_via_password()) {
        return null; // e-postsessioner har kontots egen fp: ingen koppling att slå upp
    }
    $key = flow_auth_tenant_id() . ':' . $fp;
    $memo = $GLOBALS['_FLOW_AUTH_FP_ALIAS'] ?? [];
    if (is_array($memo) && array_key_exists($key, $memo)) {
        return $memo[$key] ?: null;
    }
    $to = '';
    try {
        $src = function_exists('flow_auth_place') ? flow_auth_place() : null;
        $pdo = is_array($src) && ($src['source'] ?? '') === 'sql' ? flow_auth_store_pdo() : null; // lösenordsfil: ingen kodflytt, ingen databas här
        if ($pdo instanceof PDO) {
            $st = $pdo->prepare('SELECT u.fp FROM auth_fp_alias a INNER JOIN auth_users u ON u.id = a.auth_user_id AND u.tenant_id = a.tenant_id WHERE a.tenant_id = ? AND a.fp = ? LIMIT 1');
            $st->execute([flow_auth_tenant_id(), $fp]);
            $to = strtolower((string) $st->fetchColumn());
            $st->closeCursor();
        }
    } catch (Throwable) {
        return null; // tabellen saknas före första tick: kodens eget fp gäller, nästa anrop prövar igen
    }
    $GLOBALS['_FLOW_AUTH_FP_ALIAS'] = (is_array($memo) ? $memo : []) + [$key => $to];

    return $to !== '' ? $to : null;
}

/** Märket i en giltig v4-kaka ('pw', 'pwm', 'demo' eller 'sfa'), null för ogiltig kaka eller kaka utan märke. */
function flow_auth_cookie_mark(?string $value = null): ?string
{
    $value ??= isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
    $payload = $value !== '' ? flow_auth_payload($value) : null;
    if ($payload === null) {
        return null;
    }
    $parts = explode('.', $payload);

    return ($parts[0] ?? '') === '4' && count($parts) === 7 ? $parts[6] : null;
}

/** Sant bara när kakan är giltig och märkt 'pw' eller 'pwm' (utfärdad av lösenordsinloggning). Fail closed. */
function flow_auth_cookie_via_password(?string $value = null): bool
{
    return in_array(flow_auth_cookie_mark($value), ['pw', 'pwm'], true);
}

/** Sant bara när kakan är giltig och märkt 'pwm': lösenord och TOTP/reservkod klarades i inloggningen. Fail closed. */
function flow_auth_cookie_mfa_passed(?string $value = null): bool
{
    return flow_auth_cookie_mark($value) === 'pwm';
}

function flow_auth_user_fingerprint(): ?string
{
    $fp = flow_auth_fingerprint_from_value(isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : null);

    return $fp === null ? null : (flow_auth_fp_alias($fp) ?? $fp); // kodsession som flyttats till ett konto: kontots fp
}

function flow_auth_user_email(): ?string
{
    // REST-API /api/v1 (src/api/api_auth.php): användaren kommer av en giltig Bearer-nyckel, inte av kaka eller session.
    if (isset($GLOBALS['_FLOW_API_USER_EMAIL']) && is_string($GLOBALS['_FLOW_API_USER_EMAIL']) && $GLOBALS['_FLOW_API_USER_EMAIL'] !== '') {
        return $GLOBALS['_FLOW_API_USER_EMAIL'];
    }
    flow_auth_session_tenant_check();
    $cookieRaw = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
    $memoKey = $cookieRaw !== ''
        ? 'c:' . $cookieRaw
        : 's:' . (isset($_SESSION['flow_email']) ? (string) $_SESSION['flow_email'] : '');
    flow_auth_memo_settle();
    $emailMemo = $GLOBALS['_FLOW_AUTH_EMAIL'] ?? null;
    if (is_array($emailMemo) && array_key_exists($memoKey, $emailMemo)) {
        $cached = $emailMemo[$memoKey];

        return is_string($cached) ? $cached : null;
    }
    $email = flow_auth_user_email_lookup($cookieRaw);
    if (!isset($GLOBALS['_FLOW_AUTH_EMAIL']) || !is_array($GLOBALS['_FLOW_AUTH_EMAIL'])) {
        $GLOBALS['_FLOW_AUTH_EMAIL'] = [];
    }
    $GLOBALS['_FLOW_AUTH_EMAIL'][$memoKey] = $email ?? false;

    return $email;
}

function flow_auth_user_email_lookup(string $cookieRaw): ?string
{
    if ($cookieRaw !== '') {
        $payload = flow_auth_payload($cookieRaw);
        $issued = $payload !== null ? flow_auth_issued_at($payload) : null;
        if ($issued !== null && ($issued < flow_auth_epoch() || flow_auth_generation_blocks($payload))) {
            flow_auth_forget_session_email();
            return null;
        }
    }
    // session_write_close() lämnar värdet kvar men session_status är inte ACTIVE.
    // ix_part=counts släpper låset innan räknaren läser vem som är inloggad.
    if ($cookieRaw !== '') {
        $fp = flow_auth_fingerprint_from_value($cookieRaw);
        $fp = is_string($fp) ? (flow_auth_fp_alias($fp) ?? $fp) : $fp;
        if (is_string($fp) && $fp !== '') {
            $entry = flow_auth_entry_by_fingerprint($fp);
            if (is_array($entry)) {
                // Radens e-post gäller. En gammal session (annan Sam, annan ort)
                // får inte ärvas, och en rad utan e-post är ingen person.
                $rowEmail = flow_normalize_person_email((string) ($entry['email'] ?? ''));
                if ($rowEmail) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        $_SESSION['flow_email'] = $rowEmail;
                    }
                    return $rowEmail;
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    unset($_SESSION['flow_email']);
                }
                return null;
            }
        }
    }
    if (!empty($_SESSION['flow_email'])) {
        $fromSession = flow_normalize_person_email((string) $_SESSION['flow_email']);
        if ($fromSession) {
            return $fromSession;
        }
    }
    $fromCookie = flow_auth_email_from_value(isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : null);
    if ($fromCookie && session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_email'] = $fromCookie;
    }
    return $fromCookie;
}

function flow_auth_bind_user(?string $email): void
{
    $email = flow_normalize_person_email($email);
    if (session_status() === PHP_SESSION_ACTIVE) {
        if ($email) {
            $_SESSION['flow_email'] = $email;
        } else {
            unset($_SESSION['flow_email']);
        }
    }
    $company = flow_company_from_email($email);
    if ($company === null) {
        return;
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
        return;
    }
    // Ett valt bolag i sessionen ska överleva nästa sidträff. Grinden anropar
    // den här funktionen varje gång, och e-postens bolag är bara förvalet.
    if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_normalize_company')) {
        $current = flow_normalize_company($_SESSION['flow_company'] ?? null);
        if ($current !== null && (!function_exists('flow_company_allowed') || flow_company_allowed($current))) {
            return;
        }
    }
    flow_remember_company($company);
}

/**
 * Sessionen bär tenanten. En session från en annan tenant (eller utan tenant på tenant > 1) töms på allt flow_*
 * (e-post, användare, bolag, snabbmatchning) och csrf innan något läses. Sessioner utan tenant på tenant 1 är flows.
 */
function flow_auth_session_tenant_check(): void
{
    if (!isset($_SESSION) || !is_array($_SESSION) || flow_auth_tenant_pending()) {
        return;
    }
    $tenant = flow_auth_tenant_id();
    $bound = $_SESSION['flow_tenant_id'] ?? null;
    if ($bound === $tenant) {
        return;
    }
    if ($bound === null && $tenant === 1) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flow_tenant_id'] = 1; // äldre flow-session: binds utan rensning; skrivskyddad binds vid nästa skrivning
        }

        return;
    }
    // Annan tenant: allt flow_* och csrf rensas, och sessionen binds till tenanten.
    $wipe = static function () use ($tenant): bool {
        $had = false;
        foreach (array_keys($_SESSION) as $key) {
            if ($key === 'csrf' || (is_string($key) && str_starts_with($key, 'flow_'))) {
                unset($_SESSION[$key]);
                $had = true;
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flow_tenant_id'] = $tenant;
        }

        return $had;
    };
    $had = $wipe();
    // Skrivskyddad session: rensningen sparas en gång, annars läser nästa session_start (csrf) in den gamla tenantens värden igen.
    if (session_status() !== PHP_SESSION_ACTIVE && !empty($GLOBALS['_FLOW_SESSION_READONLY']) && function_exists('flow_session_write_once')) {
        flow_session_write_once(static function () use ($wipe): void {
            $wipe();
        });
    }
    if ($had) {
        flow_auth_memo_forget();
        unset($GLOBALS['_FLOW_AUTH_MATCH_FAST'], $GLOBALS['_FLOW_AUTH_HEAD_FP'], $GLOBALS['_FLOW_LOGIN_IDENTITY']);
    }
}

function flow_auth_ok(): bool
{
    flow_auth_session_tenant_check();
    if (function_exists('flow_tenant_preliminary') && flow_tenant_preliminary()) {
        return false; // delad värd utan giltig inloggning: kunden är inte vald, ingen kunddata
    }
    $value = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
    flow_auth_memo_settle();
    $okMemo = $GLOBALS['_FLOW_AUTH_OK'] ?? null;
    if (is_array($okMemo) && array_key_exists($value, $okMemo)) {
        return (bool) $okMemo[$value];
    }
    $ok = flow_auth_value_ok($value === '' ? null : $value);
    if (!empty($GLOBALS['_FLOW_DEMO_OPEN_BUSY'])) {
        return $ok; // nästlat under en demo-kontroll (src/demo_open.php): svaret får inte stå kvar för resten av förfrågan
    }
    if (!isset($GLOBALS['_FLOW_AUTH_OK']) || !is_array($GLOBALS['_FLOW_AUTH_OK'])) {
        $GLOBALS['_FLOW_AUTH_OK'] = [];
    }
    $GLOBALS['_FLOW_AUTH_OK'][$value] = $ok;

    return $ok;
}

function flow_auth_cookie_params(?bool $secure = null): array
{
    return [
        'name' => flow_auth_cookie_name(),
        'path' => flow_cookie_path(),
        'httponly' => true,
        'secure' => $secure ?? flow_is_https(),
        'samesite' => 'Lax',
        'max_age' => flow_auth_ttl(),
    ];
}

function flow_auth_cookie_header(string $value, ?bool $secure = null): string
{
    $params = flow_auth_cookie_params($secure);
    $parts = [
        $params['name'] . '=' . rawurlencode($value),
        'Max-Age=' . (int) $params['max_age'],
        'Expires=' . gmdate('D, d M Y H:i:s', flow_auth_now() + (int) $params['max_age']) . ' GMT',
        'Path=' . $params['path'],
        'SameSite=' . $params['samesite'],
        'HttpOnly',
    ];
    if (!empty($params['secure'])) {
        $parts[] = 'Secure';
    }
    return implode('; ', $parts);
}

function flow_auth_send_cookie(string $value): void
{
    $_COOKIE[flow_auth_cookie_name()] = $value;
    unset($GLOBALS['_FLOW_AUTH_EMAIL'], $GLOBALS['_FLOW_AUTH_OK'], $GLOBALS['_FLOW_CSRF_FIELD'], $GLOBALS['_FLOW_CSRF_SIGNED']);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('Set-Cookie: ' . flow_auth_cookie_header($value), false);
    if (function_exists('flow_session_cookie_refresh')) {
        flow_session_cookie_refresh(); // sessionskakan förnyas i takt med inloggningen
    }
}

/** $via: null = behåll märket från nuvarande kaka (förnyelse), 'pw' = lösenordsinloggning, 'pwm' = lösenord + MFA, '' = inget märke (kodinloggning). */
function flow_auth_set_cookie(?string $email = null, ?string $hash = null, ?string $via = null): bool
{
    $email = $email ?? flow_auth_user_email();
    $hash = trim((string) $hash);
    if ($hash === '') {
        $current = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : null;
        $bound = flow_auth_bound_entry($current);
        $hash = is_array($bound) ? (string) ($bound['hash'] ?? '') : '';
    }
    if ($hash === '') {
        $byEmail = flow_auth_entry_by_email($email);
        $hash = is_array($byEmail) ? (string) ($byEmail['hash'] ?? '') : '';
    }
    $via ??= flow_auth_cookie_mfa_passed() ? 'pwm' : (flow_auth_cookie_via_password() ? 'pw' : (function_exists('flow_auth_cookie_via_demo') && flow_auth_cookie_via_demo() ? 'demo' : ''));
    $value = flow_auth_issue_value($email, $hash !== '' ? $hash : null, $via);
    if ($value === null) {
        return false;
    }
    flow_auth_send_cookie($value);
    return true;
}

/** Efter butiken: epoch gäller. false betyder att inloggningen ska ritas om. */
function flow_auth_recheck_or_login(?bool $json = null): bool
{
    if (empty($GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE'])) {
        return true;
    }
    if (flow_auth_recheck_after_store()) {
        return true;
    }
    // Ett tillfälligt fel (anslutning, stängd auth-källa) är inte en utloggning: 503, aldrig inloggningssidan.
    flow_auth_denied_respond($json);
    flow_auth_forget_session_email();

    return false;
}

/**
 * Varför nekas kakan i den här förfrågan? null när ingen kaka finns. Läser bara, ändrar inget.
 * `temporary` = kakan har giltig signatur och har inte gått ut, men auth-källan, tenantvalet eller återkallelsekontrollen
 * går inte att läsa just nu. Då ska användaren få 503 och försöka igen, inte inloggningssidan.
 * Orsaker: sig, tenant, expired, epoch, generation, fp_missing, closed (tillfälligt), closed_perm, pending.
 *
 * @return array{reason:string,tenant:int,temporary:bool}|null
 */
function flow_auth_denial(): ?array
{
    $value = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
    if ($value === '') {
        return null;
    }
    $deny = static fn(string $reason, int $tenant, bool $temporary = false): array => ['reason' => $reason, 'tenant' => $tenant, 'temporary' => $temporary];
    $pos = strrpos($value, '.');
    if ($pos === false || $pos === 0) {
        return $deny('sig', 0);
    }
    $body = substr($value, 0, $pos);
    $sig = substr($value, $pos + 1);
    $tenant = flow_auth_payload_tenant($body);
    if ($tenant < 1 || $sig === '') {
        return $deny('sig', 0);
    }
    // Serverhemligheten läses direkt ur filen (som tenantvalet): saknas den går kakan inte att kontrollera nu.
    $base = (string) (flow_auth_read_file(flow_auth_path())['secret'] ?? '');
    if ($base === '') {
        return $deny('closed', $tenant, true);
    }
    if (!hash_equals(hash_hmac('sha256', $body, flow_auth_tenant_secret($base, $tenant)), $sig)) {
        return $deny('sig', $tenant);
    }
    $issued = flow_auth_issued_at($body);
    if ($issued === null) {
        return $deny('sig', $tenant);
    }
    $age = flow_auth_now() - $issued;
    if ($age < -60 || $age > flow_auth_ttl()) {
        return $deny('expired', $tenant);
    }
    if (flow_auth_tenant_pending() || flow_auth_tenant_failed()) {
        return $deny('pending', $tenant, true);
    }
    if ((function_exists('flow_tenant_preliminary') && flow_tenant_preliminary()) || $tenant !== flow_auth_tenant_id()) {
        return $deny('tenant', $tenant); // kakan hör till en annan eller inaktiv kund
    }
    if (function_exists('flow_demo_open_payload_marked') && flow_demo_open_payload_marked($body)
        && !(function_exists('flow_demo_open_active') && flow_demo_open_active())) {
        return $deny('tenant', $tenant); // demokaka när den öppna demon är avstängd
    }
    // Bara det övergående är tillfälligt: butiken öppnas, migrering, ingen anslutning, saknad sqlite-fil, misslyckad läsning.
    if (!empty($GLOBALS['_FLOW_AUTH_SQL_READ_FAILED']) || !empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_SCHEMA_MIGRATING'])) {
        return $deny('closed', $tenant, true);
    }
    if (flow_auth_resolve()['mode'] === 'closed') {
        if ((function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) || !(flow_auth_store_pdo() instanceof PDO)) {
            return $deny('closed', $tenant, true);
        }

        // Anslutningen finns men auth_users saknas, har fel form eller importen saknas: bestående, inte 503-loop.
        return $deny('closed_perm', $tenant);
    }
    if (flow_auth_secret() === '') {
        return $deny('closed', $tenant, true);
    }
    if ($issued < flow_auth_epoch()) {
        return $deny('epoch', $tenant);
    }
    if (flow_auth_generation_blocks($body)) {
        return $deny('generation', $tenant);
    }
    if (!empty($GLOBALS['_FLOW_AUTH_REVOCATION_UNREAD'])) {
        return $deny('closed', $tenant, true);
    }

    return $deny('fp_missing', $tenant);
}

/**
 * Anropas när flow_auth_ok() är false. Loggar en rad per förfrågan när en kaka finns (orsakskategori och tenant, aldrig
 * kakvärde, e-post, fingeravtryck eller hemlighet). Vid ett tillfälligt fel: 503 med Retry-After och en sida som laddar om sig
 * själv (JSON: {ok:false, retry:1}). Släpper aldrig in, visar ingen kunddata och rensar inte kakan. Annars returnerar den.
 * CLI: kastar RuntimeException i stället för att avsluta (tester).
 */
function flow_auth_denied_respond(?bool $json = null): void
{
    $d = flow_auth_denial();
    if ($d === null) {
        return;
    }
    $GLOBALS['_FLOW_AUTH_DENIAL_LAST'] = $d;
    if (empty($GLOBALS['_FLOW_AUTH_DENIAL_LOGGED']) && $d['reason'] !== 'expired') { // utgångna kakor är vardag, inget brus
        $GLOBALS['_FLOW_AUTH_DENIAL_LOGGED'] = true;
        error_log('auth: kaka nekad orsak=' . $d['reason'] . ' tenant=' . $d['tenant']);
    }
    if (!$d['temporary']) {
        return;
    }
    $json ??= function_exists('flow_wants_json') && flow_wants_json();
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        $GLOBALS['_FLOW_AUTH_UNAVAILABLE'] = ['json' => $json];
        throw new RuntimeException('auth: tillfälligt fel (503)');
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 5');
        header('Cache-Control: no-store');
    }
    if ($json) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'retry' => 1, 'error' => 'Tillfälligt fel. Försöker igen.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta http-equiv="refresh" content="4"><title>Tillfälligt fel</title></head><body><p>Tillfälligt fel – försöker igen…</p></body></html>';
    exit;
}

function flow_auth_recheck_after_store(): bool
{
    unset($GLOBALS['_FLOW_AUTH_EPOCH_CACHE'], $GLOBALS['_FLOW_AUTH_OK'], $GLOBALS['_FLOW_AUTH_EMAIL']);
    $ok = flow_auth_ok();
    if ($ok && !empty($GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE'])) {
        unset($GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE']);
        flow_auth_renew_cookie();
    }
    if (!$ok) {
        unset($GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE']);
    }

    return $ok;
}

/**
 * Går återkallelse (auth_epoch, auth_gen_*) att kontrollera nu? Utan det får ingen kaka signeras om:
 * en återkallad kaka skulle annars få dagens issued och leva vidare i 30 dagar.
 * Utan databas att återkalla mot (saknad sqlite-fil) finns inget att missa.
 */
function flow_auth_revocation_checkable(): bool
{
    if (!empty($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'])) {
        return false;
    }
    if (!function_exists('flow_driver')) {
        return true;
    }
    $driver = flow_driver();
    if ($driver !== 'sqlite' && $driver !== 'mysql') {
        return true;
    }
    if (function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
        return true;
    }
    $pdo = flow_auth_epoch_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $pdo->query('SELECT 1')->fetchColumn();
    } catch (Throwable) {
        return false;
    }

    return true;
}

/**
 * Hör kakan till ett e-postkonto (inloggningsadress och lösenord) och inte till en gammal delad kod utan konto?
 * Utan kakans fingeravtryck (cron, CLI) finns ingen session att bedöma och svaret är ja. Fel vid läsning ger nej (stängt).
 * En gammal delad kod är ingen person: den är inte admin och förnyas inte (flow_auth_renew_cookie), men gäller tills kakan går ut.
 */
function flow_auth_session_is_account(): bool
{
    if (function_exists('flow_sfa_session') && flow_sfa_session() !== null) {
        return false; // sfa-sessionen har inget konto: ingen förnyelse, inga kontoväg
    }
    if (flow_auth_cookie_via_password()) {
        return true; // före fp-uppslaget: ingen databas för en vanlig e-postsession
    }
    $fp = flow_auth_user_fingerprint();
    if ($fp === null) {
        return true;
    }
    $key = flow_auth_tenant_id() . ':' . $fp;
    $memo = $GLOBALS['_FLOW_AUTH_IS_ACCOUNT'] ?? [];
    if (is_array($memo) && array_key_exists($key, $memo)) {
        return (bool) $memo[$key];
    }
    $is = false;
    try {
        $acct = function_exists('flow_pwlogin_repo') ? flow_pwlogin_repo()?->accountByFingerprint(flow_auth_tenant_id(), $fp) : null;
        $is = is_array($acct) && $acct['login_email'] !== '' && $acct['has_password'];
    } catch (Throwable) {
        return false; // inget minne: nästa anrop prövar igen
    }
    $GLOBALS['_FLOW_AUTH_IS_ACCOUNT'] = (is_array($memo) ? $memo : []) + [$key => $is];

    return $is;
}

function flow_auth_renew_cookie(): void
{
    if (!empty($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'])) {
        $GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE'] = true;

        return;
    }
    $current = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : null;
    if ($current === null || $current === '' || !flow_auth_revocation_checkable()) {
        return;
    }
    flow_auth_tenant_flush(); // ok-kollen får inte läsa ett gammalt cachat svar från ett misslyckat läsförsök
    if (!flow_auth_ok()) {
        return;
    }
    // Epoch eller generation gick inte att läsa (t.ex. settings upptagen): en återkallad kaka får aldrig ny issued.
    if (!empty($GLOBALS['_FLOW_AUTH_REVOCATION_UNREAD'])) {
        return;
    }
    $bound = flow_auth_bound_entry($current);
    $hash = is_array($bound) ? (string) ($bound['hash'] ?? '') : '';
    // v1 (and ambiguous v2) cannot name a single hash. Leave the accepted cookie.
    if ($hash === '' || !flow_auth_session_is_account()) { // gammal delad kod utan konto förnyas inte: den dör när kakan går ut
        return;
    }
    flow_auth_set_cookie(flow_auth_user_email(), $hash);
}

function flow_auth_clear_cookie(): void
{
    unset($_COOKIE[flow_auth_cookie_name()], $GLOBALS['_FLOW_AUTH_EMAIL'], $GLOBALS['_FLOW_AUTH_OK'], $GLOBALS['_FLOW_CSRF_FIELD'], $GLOBALS['_FLOW_CSRF_SIGNED']);
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $params = flow_auth_cookie_params();
    $parts = [
        $params['name'] . '=',
        'Max-Age=0',
        'Expires=' . gmdate('D, d M Y H:i:s', time() - 3600) . ' GMT',
        'Path=' . $params['path'],
        'SameSite=' . $params['samesite'],
        'HttpOnly',
    ];
    if (!empty($params['secure'])) {
        $parts[] = 'Secure';
    }
    header('Set-Cookie: ' . implode('; ', $parts), false);
}

/** $everywhere = false: bara den här webbläsarens session och kaka avslutas, kodens gräns höjs inte (kontobyte via aktiveringslänk). */
function flow_auth_logout(bool $everywhere = true): void
{
    if (function_exists('flow_sfa_close_current')) {
        flow_sfa_close_current('utloggad'); // en sfa-session avslutas på servern också
    }
    $current = isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : '';
    // Den öppna demons gäst delar ett konto: en utloggning får aldrig höja kodens gräns och logga ut alla andra besökare.
    $demoGuest = $current !== '' && function_exists('flow_demo_open_active') && flow_demo_open_active() && flow_auth_cookie_via_demo($current);
    if ($current !== '' && !$demoGuest && $everywhere) {
        // H-AUTH-1: höj kodens gräns så en kopierad kaka slutar gälla.
        // Andra webbläsare med samma kod loggas ut. En annan kod rörs inte.
        flow_auth_generation_bump_for_value($current);
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        foreach (array_keys($_SESSION) as $key) {
            if (is_string($key) && str_starts_with($key, 'flow_')) {
                unset($_SESSION[$key]);
            }
        }
    }
    flow_auth_clear_cookie();
}

/**
 * Inställningsnyckel per kod. v3 bär fingeravtrycket. v2 slås upp via e-post.
 * v1 har ingen kod; en utloggning ogiltigförklarar äldre v1-kakor.
 */
function flow_auth_generation_id(string $payload): string
{
    $parts = flow_auth_payload_parts($payload);
    $ver = $parts[0] ?? '';
    if (flow_auth_payload_has_fp($ver)) {
        $fp = strtolower(trim((string) ($parts[1] ?? '')));
        if (strlen($fp) === 16 && ctype_xdigit($fp)) {
            return $fp;
        }

        return '';
    }
    if ($ver === '2') {
        $email = flow_auth_decode_email_part((string) ($parts[1] ?? ''));
        $entry = flow_auth_entry_by_email($email);
        $hash = is_array($entry) ? (string) ($entry['hash'] ?? '') : '';

        return $hash !== '' ? flow_auth_hash_fingerprint($hash) : '';
    }
    if ($ver === '1') {
        return 'v1';
    }

    return '';
}

/** Tenant 1: auth_gen_<id> som förut. Andra: auth_gen_<tenant>_<id>. */
function flow_auth_generation_key(string $id): string
{
    $tenant = flow_auth_tenant_id();

    return $tenant === 1 ? 'auth_gen_' . $id : 'auth_gen_' . $tenant . '_' . $id;
}

function flow_auth_generation_id_ok(string $id): bool
{
    return preg_match('/\A(?:v1|[0-9a-f]{16})\z/', $id) === 1;
}

/** Minsta issued-tid som fortfarande gäller för koden. 0 betyder ingen utloggning. */
function flow_auth_generation_for(string $id): int
{
    if (!flow_auth_generation_id_ok($id)) {
        return 0;
    }
    $cacheKey = '_FLOW_AUTH_GEN_' . flow_auth_generation_key($id);
    if (isset($GLOBALS[$cacheKey]) && is_int($GLOBALS[$cacheKey])) {
        return $GLOBALS[$cacheKey];
    }
    if (!empty($GLOBALS['_FLOW_STORE_OPENING']) || flow_auth_tenant_pending()) {
        return 0;
    }
    if (function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
        return 0;
    }
    $gen = flow_auth_revocation_read(flow_auth_generation_key($id));
    if ($gen === null) {
        return 0; // ingen cache: nästa läsning ska försöka igen
    }
    $GLOBALS[$cacheKey] = $gen;

    return $gen;
}

function flow_auth_generation_put(string $id, int $generation): bool
{
    if ($generation < 1 || $generation > 999999999999 || !flow_auth_generation_id_ok($id)) {
        return false;
    }
    $pdo = flow_auth_epoch_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (!flow_settings_put($pdo, $driver, flow_auth_generation_key($id), (string) $generation)) {
        return false;
    }
    $GLOBALS['_FLOW_AUTH_GEN_' . flow_auth_generation_key($id)] = $generation;

    return true;
}

function flow_auth_generation_blocks(string $payload): bool
{
    $issued = flow_auth_issued_at($payload);
    if ($issued === null) {
        return false;
    }
    $id = flow_auth_generation_id($payload);
    if ($id === '') {
        return false;
    }

    return $issued < flow_auth_generation_for($id);
}

/** Höj kodens gräns till strax efter den här kakan. false om gränsen inte kunde sparas. */
function flow_auth_generation_bump_for_value(string $value): bool
{
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return false;
    }
    $id = flow_auth_generation_id($payload);
    if ($id === '') {
        return false;
    }
    $issued = flow_auth_issued_at($payload);
    $now = flow_auth_now();
    $floor = max($now, $issued ?? $now) + 1;
    $prev = flow_auth_generation_for($id);
    if ($floor <= $prev) {
        $floor = $prev + 1;
    }
    if ($floor > 999999999999) {
        return false;
    }
    if (flow_auth_generation_put($id, $floor)) {
        return true;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('auth', 'logout generation kunde inte sparas', [
            'level' => 'error',
            'no_webhook' => true,
        ]);
    }

    return false;
}

function flow_auth_safe_next(string $given): ?string
{
    $given = trim($given);
    if ($given === '' || strlen($given) > 2048) {
        return null;
    }
    if (str_contains($given, '\\') || str_contains($given, "\0")) {
        return null;
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $given) === 1) {
        return null;
    }
    if (!str_starts_with($given, '/')) {
        return null;
    }
    if (str_starts_with($given, '//') || str_contains($given, '//')) {
        return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $given) === 1) {
        return null;
    }
    return $given;
}

function flow_auth_next(): string
{
    $given = (string) ($_POST['next'] ?? $_GET['next'] ?? '');
    $safe = flow_auth_safe_next($given);
    if ($safe !== null) {
        return $safe;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $safeUri = flow_auth_safe_next($uri);
    if ($safeUri !== null) {
        return $safeUri;
    }
    return flow_url('');
}

function flow_auth_client_ip(): string
{
    $fromTiny = function_exists('flow_tinyfm_client_ip') ? flow_tinyfm_client_ip() : '';
    if ($fromTiny !== '') {
        return $fromTiny;
    }
    $raw = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_IP)) {
        return $raw;
    }
    return '0.0.0.0';
}

function flow_auth_now(): int
{
    if (isset($GLOBALS['_FLOW_AUTH_NOW']) && is_int($GLOBALS['_FLOW_AUTH_NOW'])) {
        return $GLOBALS['_FLOW_AUTH_NOW'];
    }
    return time();
}

function flow_auth_throttle_path(): string
{
    $env = getenv('FLOW_LOGIN_THROTTLE_FILE');
    if ($env !== false && $env !== '') {
        return $env;
    }
    return flow_data_file('login-throttle.json');
}

/** Fria fel per IP-adress innan väntetiden börjar (gäller lösenord, MFA och inloggningskod). Spärren per konto påverkas inte. */
const FLOW_AUTH_IP_FREE_FAILS = 10;

function flow_auth_throttle_wait_seconds(int $fails): int
{
    if ($fails <= FLOW_AUTH_IP_FREE_FAILS) {
        return 0;
    }
    $exp = min($fails - FLOW_AUTH_IP_FREE_FAILS - 1, 12);
    return 1 << $exp;
}

function flow_auth_throttle_normalize(mixed $raw): array
{
    $out = [];
    if (!is_array($raw)) {
        return $out;
    }
    foreach ($raw as $ip => $row) {
        $key = trim((string) $ip);
        if ($key === '' || !is_array($row)) {
            continue;
        }
        $out[$key] = [
            'fails' => max(0, (int) ($row['fails'] ?? 0)),
            'until' => max(0, (int) ($row['until'] ?? 0)),
        ];
    }
    return $out;
}

function flow_auth_throttle_prune(array $store, int $now): array
{
    $keep = [];
    foreach ($store as $ip => $row) {
        $until = (int) ($row['until'] ?? 0);
        $fails = (int) ($row['fails'] ?? 0);
        if ($fails < 1) {
            continue;
        }
        if ($until > 0 && $until < $now - 86400) {
            continue;
        }
        $keep[$ip] = [
            'fails' => $fails,
            'until' => $until,
        ];
    }
    return $keep;
}

function flow_auth_throttle_unavailable(): bool
{
    return !empty($GLOBALS['_FLOW_THROTTLE_UNAVAILABLE']);
}

function flow_auth_throttle_mutate(callable $fn): mixed
{
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('login_throttle') && function_exists('flow_cutover_throttle_mutate')) {
        return flow_cutover_throttle_mutate($fn);
    }
    $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = false;
    $path = flow_auth_throttle_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = true;
        $empty = [];
        return $fn($empty);
    }
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = true;
        $empty = [];
        return $fn($empty);
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = true;
        $empty = [];
        return $fn($empty);
    }
    try {
        $raw = stream_get_contents($fp);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $store = flow_auth_throttle_normalize($decoded);
        $result = $fn($store);
        $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false) {
            $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = true;
            return $result;
        }
        rewind($fp);
        if (ftruncate($fp, 0) === false || fwrite($fp, $json) === false) {
            $GLOBALS['_FLOW_THROTTLE_UNAVAILABLE'] = true;
            return $result;
        }
        fflush($fp);
        return $result;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function flow_auth_throttle_state(?string $ip = null, ?int $now = null): array
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    $row = flow_auth_throttle_mutate(function (array &$store) use ($ip, $now): array {
        $store = flow_auth_throttle_prune($store, $now);
        $found = $store[$ip] ?? ['fails' => 0, 'until' => 0];
        return [
            'fails' => (int) ($found['fails'] ?? 0),
            'until' => (int) ($found['until'] ?? 0),
        ];
    });
    if (!is_array($row)) {
        $row = ['fails' => 0, 'until' => 0];
    }
    $until = (int) ($row['until'] ?? 0);
    $left = max(0, $until - $now);
    return [
        'fails' => (int) ($row['fails'] ?? 0),
        'until' => $until,
        'wait' => $left,
    ];
}

function flow_auth_throttle_fail(?string $ip = null, ?int $now = null): array
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    $row = flow_auth_throttle_mutate(function (array &$store) use ($ip, $now): array {
        $store = flow_auth_throttle_prune($store, $now);
        $prev = $store[$ip] ?? ['fails' => 0, 'until' => 0];
        $fails = (int) ($prev['fails'] ?? 0) + 1;
        $wait = flow_auth_throttle_wait_seconds($fails);
        $until = $now + $wait; // wait 0 → until = nu, så prune rensar raden 24 h efter senaste felet
        $store[$ip] = ['fails' => $fails, 'until' => $until];
        return ['fails' => $fails, 'until' => $until, 'wait' => $wait];
    });
    if (!is_array($row)) {
        $fails = 1;
        $wait = flow_auth_throttle_wait_seconds($fails);
        return ['fails' => $fails, 'until' => $now + $wait, 'wait' => $wait];
    }
    return $row;
}

function flow_auth_throttle_reset(?string $ip = null, ?int $now = null): void
{
    $ip = $ip ?? flow_auth_client_ip();
    $now = $now ?? flow_auth_now();
    flow_auth_throttle_mutate(function (array &$store) use ($ip, $now): bool {
        $store = flow_auth_throttle_prune($store, $now);
        unset($store[$ip]);
        return true;
    });
}

function flow_render_login(?string $error = null, int $waitUntil = 0): void
{
    flow_pwlogin_render('login', $error, null, $waitUntil);
}

function flow_gate(): void
{
    if (flow_public_script()) {
        return;
    }
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        // Tenanten väljs före inloggningen: okänt värdnamn ger 404, inte en inloggningssida.
        require_once __DIR__ . '/tenant.php';
        flow_tenant_boot();
    }

    $demoHop = function_exists('flow_demo_open_flow_redirect_target') ? flow_demo_open_flow_redirect_target() : '';
    if ($demoHop !== '') {
        header('Cache-Control: no-store');
        header('Location: ' . $demoHop, true, 302);
        exit;
    }

    flow_start_session();

    // Öppna demon (src/demo_open.php): ?demo=1 sätter gästsessionen och svarar 302 till dashboarden, utan mellansida.
    // Ingen automatisk gästinloggning: sessioner skapas bara här. Av när config, värd eller tenant inte godkänner.
    if (function_exists('flow_demo_open_entry_wanted') && flow_demo_open_entry_wanted()) {
        flow_demo_open_enter();
    }

    // Överlämnad inloggning från kundens inloggningsvärd (src/host_handoff.php): ?handoff=<token>, GET.
    flow_handoff_receive();

    // Super Flow Admin «Logga in» (src/sfa_logga_in.php): ?sfa=<engångsnyckel>, GET, på kundens egen värd.
    flow_sfa_receive();

    // Aktiveringslänk (GET ?login=aktivera, POST account_activate) med en redan inloggad session: sessionen byts mot aktiveringen.
    if (($_GET['login'] ?? '') === 'aktivera' || ($_POST['action'] ?? '') === 'account_activate') {
        require_once __DIR__ . '/account_invite.php';
        flow_invite_replace_session();
    }

    if (flow_auth_ok()) {
        flow_flow_only_guard(); // Flows sidor (kalkyl, serverfilen för Fortnox-setup, offert.*): bara tenant 1
        flow_auth_bind_user(flow_auth_user_email());
        flow_auth_renew_cookie();
        if (function_exists('flow_mfa_session_gate')) {
            flow_mfa_session_gate(); // krävd MFA utan bekräftad TOTP: registreringen först, även i pågående session
        }
        if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited()) {
            if (function_exists('flow_restricted_fence')) {
                flow_restricted_fence(false);
            }
            return;
        }
        if (function_exists('flow_ext_hooks')) {
            flow_ext_hooks(); // kundens maildiag (kunder/<kund>/mail_diag.php) laddas med kundens krokar
        }
        if (function_exists('flow_system_mail_diag_page')) {
            flow_system_mail_diag_page();
        }
        if (function_exists('flow_who_diag_record')) {
            flow_who_migrate();
            if (function_exists('flow_login_diag_page')) {
                flow_login_diag_page();
            }
            if (function_exists('flow_offert_utskick_page')) {
                flow_offert_utskick_page();
            }
            flow_who_diag_page();
            register_shutdown_function(static function (): void {
                if (function_exists('flow_finish_http_response')) {
                    flow_finish_http_response();
                }
                flow_who_diag_record();
            });
        } elseif ((string) ($_GET['p'] ?? '') === 'whodiag') {
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'who_identity laddades inte: ' . (string) ($GLOBALS['_FLOW_WHO_LOAD_ERR'] ?? 'okänt') . "\n";
            exit;
        }
        return;
    }

    // Kaka med giltig signatur som inte kan prövas just nu (databas, tenantkatalog, deploy): 503, inte inloggningssidan.
    flow_auth_denied_respond();
    flow_auth_forget_session_email();

    // E-post och lösenord är den enda inloggningen (kodinloggningen är borttagen).
    flow_pwlogin_gate();
}

// Personförvalet laddas försiktigt: fel här får aldrig stoppa inloggningen.
(static function (): void {
    $file = __DIR__ . '/who_identity.php';
    if (!is_file($file) || !is_readable($file)) {
        $GLOBALS['_FLOW_WHO_LOAD_ERR'] = 'filen saknas eller går inte att läsa (' . (is_file($file) ? substr(sprintf('%o', (int) @fileperms($file)), -4) : 'saknas') . ')';
        return;
    }
    try {
        require_once $file;
    } catch (\Throwable $e) {
        $GLOBALS['_FLOW_WHO_LOAD_ERR'] = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    }
})();
