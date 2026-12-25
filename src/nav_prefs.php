<?php

declare(strict_types=1);

/**
 * Menyval (meny v1): favorit och dold per app, per användare och som företagets (tenant) standard.
 * Gäller bara kunder utan egen menykrok (inte Flow). Tabellen nav_prefs skapas via schemaregistret.
 * user_key = e-post i gemener; '' = företagets standard (bara flow_is_admin() får skriva). Upplösning: egen rad > företagets rad.
 * Utan e-post (öppen demo-gäst) sparas valen bara i sessionen ($_SESSION['nav_prefs']), aldrig i databasen.
 */

function flow_ensure_nav_prefs(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS nav_prefs (
                tenant_id INT NOT NULL,
                user_key VARCHAR(190) NOT NULL DEFAULT \'\',
                app_key VARCHAR(100) NOT NULL,
                favorite TINYINT(1) NOT NULL DEFAULT 0,
                hidden TINYINT(1) NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, user_key, app_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS nav_prefs (
            tenant_id INTEGER NOT NULL,
            user_key TEXT NOT NULL DEFAULT \'\',
            app_key TEXT NOT NULL,
            favorite INTEGER NOT NULL DEFAULT 0,
            hidden INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (tenant_id, user_key, app_key)
        )'
    );
}

/** Nyckel för en app: p=-värdet i länken, annars t_ + slug av etiketten. */
function flow_nav_app_key(string $label, string $href, bool $external = false): string
{
    $q = (string) parse_url($href, PHP_URL_QUERY);
    parse_str($q, $params);
    $p = !$external && isset($params['p']) && is_string($params['p']) ? strtolower($params['p']) : ''; // extern länk får aldrig en intern nyckel
    if (preg_match('/^[a-z0-9_-]{1,60}$/', $p) === 1) {
        return $p;
    }
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(strtr($label, ['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'Å' => 'a', 'Ä' => 'a', 'Ö' => 'o']))), '_');

    return 't_' . substr($slug === '' ? 'x' : $slug, 0, 60);
}

/**
 * Menyplatsen Att göra i kärnans standardmeny (meny v1): menynyckel => etikett, målsida p och extra query.
 * Det här är ENDA stället som pekar ut var platserna leder. Vilket mål Att göra får bestäms av ett annat spår, t.ex.
 * ['label' => 'Att göra', 'p' => 'inkorg', 'query' => ['mapp' => 'attgora']] eller 'p' => 'reminders'. Nu: egen sida p=attgora.
 * Posten syns när målsidan finns (flow_nav_page_available: src/pages/<p>.php, kundsida eller flow_page_<p>_body) och
 * markeras bara när aktuell sida har samma p och alla query-värden. Ett mål som redan har egen flik (inkorg) kräver query.
 *
 * @return array<string, array{label: string, p: string, query: array<string, string>}>
 */
function flow_nav_slot_targets(): array
{
    return $GLOBALS['_FLOW_NAV_SLOT_TARGETS'] ?? [ // testsöm: tests/nav_standardmeny_test.php pekar om
        'attgora' => ['label' => 'Att göra', 'p' => 'attgora', 'query' => []], // egen sida, src/dashboard.php (p=oversikt är korten bakom loggan)
    ];
}

/**
 * Finns huvudappens sida? Fil src/pages/<slug>.php, kundsida via kroken pages, eller funktionen flow_page_<slug>_body.
 * Att göra ('attgora') visas i menyn först när dess sida finns.
 */
function flow_nav_page_available(string $slug): bool
{
    if (preg_match('/^[a-z0-9_]{1,40}$/', $slug) !== 1) {
        return false;
    }
    if ($slug === 'oversikt') { // översikten är ingen sidfil: src/dashboard.php, på för alla utom begränsad roll
        require_once __DIR__ . '/dashboard.php';

        return flow_dashboard_on();
    }
    if ($slug === 'attgora') { // Att göra är ingen sidfil heller: src/dashboard.php, bara kärnkund (aldrig Flow eller begränsad roll)
        require_once __DIR__ . '/dashboard.php';

        return flow_dashboard_att_gora_on();
    }
    if (is_file(__DIR__ . '/pages/' . $slug . '.php') || function_exists('flow_page_' . $slug . '_body')) {
        return true;
    }
    $pages = function_exists('flow_ext') ? flow_ext('pages') : null;

    return is_array($pages) && isset($pages[$slug]);
}

function flow_nav_user_key(): string
{
    $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;

    return is_string($email) ? strtolower(trim($email)) : '';
}

function flow_nav_prefs_pdo(): ?PDO
{
    // flow_data_pdo() (src/datastore.php) är inte laddad på den lata sidan links/POST: gå via butiken direkt.
    // Samma vakter som flow_data_pdo() och flow_auth_store_pdo(): ingen butik medan den öppnas/migreras, bara sqlite/mysql (json-läget
    // skapar store.json i konstruktorn), och ett fel från butiken ger null (inga val) i stället för 500 på varje sida.
    $pdo = null;
    if (empty($GLOBALS['_FLOW_STORE_OPENING']) && empty($GLOBALS['_FLOW_SCHEMA_MIGRATING']) && function_exists('flow_store')
        && (!function_exists('flow_driver') || in_array(flow_driver(), ['sqlite', 'mysql'], true))) {
        try {
            $store = flow_store();
            $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
        } catch (Throwable) {
            $pdo = null;
        }
    }
    if ($pdo instanceof PDO) {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        static $ensured = [];
        $id = spl_object_id($pdo);
        if (!isset($ensured[$id])) {
            $ensured[$id] = true;
            if ($driver === 'sqlite') { // MySQL: tabellen kommer från schemaregistret (schema_ddl kan vara av)
                flow_ensure_nav_prefs($pdo, $driver);
            }
        }
    }

    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Alla val för aktuell användare: app_key => ['favorite' => bool, 'hidden' => bool], efter upplösning (egen > företagets).
 * Läses en gång per förfrågan.
 *
 * @return array<string, array{favorite: bool, hidden: bool}>
 */
function flow_nav_pref_get(?PDO $pdo = null, ?int $tenant = null, ?string $user = null, bool $fresh = false): array
{
    $tenant ??= flow_tenant_id();
    $user ??= flow_nav_user_key();
    $memoKey = $tenant . '|' . $user;
    static $memo = [];
    if ($fresh) {
        $memo = [];
    }
    if (isset($memo[$memoKey])) {
        return $memo[$memoKey];
    }
    $out = [];
    $pdo ??= flow_nav_prefs_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare('SELECT user_key, app_key, favorite, hidden FROM nav_prefs WHERE tenant_id = ? AND user_key IN (?, ?)');
            $stmt->execute([$tenant, '', $user]);
            $own = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $row = ['favorite' => (int) $r['favorite'] === 1, 'hidden' => (int) $r['hidden'] === 1];
                if ((string) $r['user_key'] === '') {
                    $out[(string) $r['app_key']] = $row;
                } else {
                    $own[(string) $r['app_key']] = $row;
                }
            }
            $out = $own + $out; // egen rad vinner över företagets
        } catch (Throwable) {
            $out = []; // tabellen saknas (schema_ddl av före migreringen): inga val
        }
    }
    if ($user === '' && isset($_SESSION['nav_prefs'][$tenant]) && is_array($_SESSION['nav_prefs'][$tenant])) {
        foreach ($_SESSION['nav_prefs'][$tenant] as $k => $v) { // gäst: sessionen (per tenant) går före företagets
            if (is_string($k) && is_array($v)) {
                $out[$k] = ['favorite' => !empty($v['favorite']), 'hidden' => !empty($v['hidden'])];
            }
        }
    }

    return $memo[$memoKey] = $out;
}

/**
 * Bara företagets standard (user_key = ''), utan sessionsval. Används för admins knappar på Alla appar.
 *
 * @return array<string, array{favorite: bool, hidden: bool}>
 */
function flow_nav_pref_tenant_get(?PDO $pdo = null, ?int $tenant = null): array
{
    $tenant ??= flow_tenant_id();
    $pdo ??= flow_nav_prefs_pdo();
    $out = [];
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare('SELECT app_key, favorite, hidden FROM nav_prefs WHERE tenant_id = ? AND user_key = ?');
            $stmt->execute([$tenant, '']);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(string) $r['app_key']] = ['favorite' => (int) $r['favorite'] === 1, 'hidden' => (int) $r['hidden'] === 1];
            }
        } catch (Throwable) {
            $out = [];
        }
    }

    return $out;
}

/**
 * Sparar favorit/dold för en app. scope 'tenant' kräver flow_is_admin(). Upsert, aldrig DELETE (avmarkera = 0).
 * null för fav/hide = lämna det värdet som det är. Returnerar false om appen är okänd eller scope inte är tillåtet.
 *
 * @param list<string> $known giltiga app_key
 */
function flow_nav_pref_set(string $app, ?bool $fav, ?bool $hide, string $scope, array $known, ?PDO $pdo = null, ?int $tenant = null, ?string $user = null, ?bool $admin = null): bool
{
    if (!in_array($app, $known, true) || ($fav === null && $hide === null) || !in_array($scope, ['me', 'tenant'], true)) {
        return false;
    }
    $admin ??= flow_is_admin();
    if ($scope === 'tenant' && !$admin) {
        return false;
    }
    $tenant ??= flow_tenant_id();
    $key = $scope === 'tenant' ? '' : ($user ?? flow_nav_user_key());
    if ($scope === 'me' && $key === '') {
        $cur = flow_nav_pref_get($pdo, $tenant, '')[$app] ?? ['favorite' => false, 'hidden' => false];
        $_SESSION['nav_prefs'][$tenant][$app] = [
            'favorite' => $fav ?? $cur['favorite'],
            'hidden' => $hide ?? $cur['hidden'],
        ];
        flow_nav_pref_get($pdo, $tenant, '', true);

        return true;
    }
    if (strlen($key) > 190) { // user_key är VARCHAR(190)
        return false;
    }
    try {
        $pdo ??= flow_nav_prefs_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $sel = $pdo->prepare('SELECT favorite, hidden FROM nav_prefs WHERE tenant_id = ? AND user_key = ? AND app_key = ?');
        $sel->execute([$tenant, $key, $app]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $f = $fav === null ? (int) ($row['favorite'] ?? 0) : (int) $fav;
        $h = $hide === null ? (int) ($row['hidden'] ?? 0) : (int) $hide;
        $now = gmdate('Y-m-d H:i:s');
        $update = static fn () => $pdo->prepare('UPDATE nav_prefs SET favorite = ?, hidden = ?, updated_at = ? WHERE tenant_id = ? AND user_key = ? AND app_key = ?')
            ->execute([$f, $h, $now, $tenant, $key, $app]);
        if ($row === false) {
            try {
                $pdo->prepare('INSERT INTO nav_prefs (tenant_id, user_key, app_key, favorite, hidden, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$tenant, $key, $app, $f, $h, $now]);
            } catch (PDOException) {
                $update(); // dubbelklick: raden skapades mellan SELECT och INSERT
            }
        } else {
            $update();
        }
    } catch (Throwable) {
        return false; // t.ex. tabellen saknas före migreringen
    }
    flow_nav_pref_get($pdo, $tenant, $key === '' ? '' : $key, true);

    return true;
}

/**
 * POST action=nav.pref (CSRF är redan kontrollerat av index.php). Fält: app, fav|hide (0/1), scope me|tenant.
 * Returnerar HTTP-status: 303 sparat, 400 okänd app/ogiltigt, 403 scope=tenant utan admin, 404 för kund med egen meny (Flow).
 */
function flow_nav_pref_handle_post(array $post): int
{
    if (flow_ext_has('menu_items')) {
        return 404;
    }
    require_once __DIR__ . '/links.php';
    $app = isset($post['app']) && is_string($post['app']) ? $post['app'] : '';
    $scope = isset($post['scope']) && is_string($post['scope']) ? $post['scope'] : 'me';
    $flag = static fn (string $k): ?bool => isset($post[$k]) && is_string($post[$k]) && in_array($post[$k], ['0', '1'], true) ? $post[$k] === '1' : null;
    if ($scope === 'tenant' && !flow_is_admin()) {
        return 403;
    }

    return flow_nav_pref_set($app, $flag('fav'), $flag('hide'), $scope, flow_apps_for_all_keys()) ? 303 : 400;
}
