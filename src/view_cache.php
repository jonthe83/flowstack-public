<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/datarest/DataRestRepository.php';

/**
 * Sparad partial-JSON för tunga GET-sidor. Nyckeln är data-stämpel plus
 * adress (utan ws, som byts varje sekund). Träff hoppar över sidmodulerna.
 * CLI och tester är av. Filen ligger i temp med 0600.
 */

function flow_view_cache_pages(): array
{
    return ['reminders', 'bookings', 'ordrar'];
}

/** Orsak till miss som Server-Timing: view_cache_miss;desc=kod. Första orsaken vinner, utom att lagringen får skriva över. */
function flow_view_cache_miss(string $code, bool $force = false): void
{
    if (!$force && !empty($GLOBALS['_FLOW_TIMING_DESC']['view_cache_miss'])) {
        return;
    }
    $GLOBALS['_FLOW_TIMING_DESC']['view_cache_miss'] = preg_replace('/[^a-z0-9_-]/', '', strtolower($code)) ?? '';
    if (function_exists('flow_timing_span')) {
        flow_timing_span('view_cache_miss', 0.0);
    }
}

function flow_view_cache_defer_modules(): bool
{
    if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && empty($GLOBALS['_FLOW_VIEW_CACHE_CLI'])) { // _FLOW_VIEW_CACHE_CLI: bara tester
        return false;
    }
    if (!empty($GLOBALS['_FLOW_VIEW_CACHE_OFF']) || getenv('FLOW_VIEW_CACHE') === '0') {
        return false;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return false;
    }
    if ((string) ($_SERVER['HTTP_X_FLOW_PARTIAL'] ?? '') !== '1') {
        return false;
    }
    $raw = (string) ($_GET['p'] ?? 'reminders');
    $page = function_exists('flow_page_slug') ? flow_page_slug($raw) : $raw;
    if (!in_array($page, flow_view_cache_pages(), true)) {
        return false;
    }
    if (trim((string) ($_GET['intent'] ?? '')) !== '' || trim((string) ($_GET['flash'] ?? '')) !== '') {
        flow_view_cache_miss('param');

        return false;
    }
    if ((string) ($_GET['_t'] ?? '') !== '' || (string) ($_GET['ny'] ?? '') !== '') {
        flow_view_cache_miss('param');

        return false;
    }
    // Orderkortet (id/open) cachas inte: kortet läser Fortnox-, fullmakts-, e-sign- och inköpsläge som inte har någon billig revision. Bara listan.
    if ($page === 'ordrar' && (int) ($_GET['id'] ?? $_GET['open'] ?? 0) > 0) {
        flow_view_cache_miss('card');

        return false;
    }

    return true;
}

function flow_view_cache_code(): string
{
    $root = dirname(__DIR__);
    $files = [
        __FILE__,
        __DIR__ . '/reminders.php',
        __DIR__ . '/pages/reminders.php',
        __DIR__ . '/ordrar.php',
        __DIR__ . '/bookings.php',
        __DIR__ . '/pam_desk.php',
        __DIR__ . '/kundkort.php',
        $root . '/assets/css/paminnelser.css',
        $root . '/assets/css/paminnelser-del2.css',
        $root . '/assets/css/paminnelser-del3.css',
        $root . '/assets/css/paminnelser-del4.css',
        $root . '/assets/js/app.js',
        $root . '/assets/js/app-datumvaljare.js',
        $root . '/assets/js/app-sigen-kalkyl.js',
        $root . '/assets/js/app-offert-ev.js',
        $root . '/assets/js/app-offert-spara.js',
        $root . '/assets/js/app-kalender-konton.js',
        $root . '/assets/js/app-rot.js',
        $root . '/assets/js/app-mall.js',
        $root . '/assets/js/dirty-guard.js',
        $root . '/assets/js/flow-search.js',
        $root . '/index.php',
    ];
    // Skalet src/ordrar.php ändras aldrig; den riktiga orderkoden ligger under kunder/.
    foreach (glob($root . '/kunder/*/ordrar.php') ?: [] as $kundOrdrar) {
        $files[] = $kundOrdrar;
    }
    $parts = [];
    foreach ($files as $file) {
        $parts[] = is_file($file) ? (string) filemtime($file) : '0';
    }

    return implode('.', $parts);
}

/** Adress utan ws. ws är time() och gör annars varje svar unikt. */
function flow_view_cache_query(): string
{
    $q = $_GET;
    unset($q['ws'], $q['_t']);
    ksort($q);
    $encoded = json_encode($q, JSON_UNESCAPED_UNICODE);

    return is_string($encoded) ? $encoded : '';
}

function flow_view_cache_who_blob(): string
{
    $saved = $_SESSION['flow_reminder_who'] ?? null;
    if (!is_array($saved)) {
        return '';
    }
    $stable = [];
    foreach ($saved as $company => $row) {
        if (!is_string($company) || !is_array($row)) {
            continue;
        }
        $who = trim((string) ($row['who'] ?? ''));
        if ($who !== '') {
            $stable[$company] = $who;
        }
    }
    ksort($stable);
    $encoded = json_encode($stable, JSON_UNESCAPED_UNICODE);

    return is_string($encoded) ? $encoded : '';
}

/**
 * Ordrar: det som styr vyn men inte syns i adressen. Personfiltret (who/job) beror på ws, sessionen och inloggningsförvalet,
 * så den lösta filtret ingår. Samma anrop som sidan gör, så sessionens filtermärke hålls vid även på träff.
 */
function flow_view_cache_extra(string $page): string
{
    if ($page !== 'ordrar') {
        return '';
    }
    $company = function_exists('flow_selected_company') ? flow_selected_company() : '';
    $bag = ['co' => $company];
    if (function_exists('flow_bootstrap_load_files') && !function_exists('flow_filter_from_request')) {
        flow_bootstrap_load_files(['flags.php', 'filters.php']);
    }
    if (function_exists('flow_filter_from_request')) {
        $state = flow_filter_from_request($company, true);
        $bag['who'] = $state['who'] ?? null;
        $bag['job'] = $state['job'] ?? null;
        $bag['explicit'] = !empty($state['explicit']);
    }
    if (function_exists('flow_restricted_is_limited')) {
        $bag['limited'] = (bool) flow_restricted_is_limited();
    }
    $encoded = json_encode($bag, JSON_UNESCAPED_UNICODE);

    return is_string($encoded) ? $encoded : '';
}

function flow_view_cache_key(string $stamp): string
{
    $page = function_exists('flow_page_slug')
        ? flow_page_slug((string) ($_GET['p'] ?? 'reminders'))
        : (string) ($_GET['p'] ?? 'reminders');
    $company = function_exists('flow_selected_company') ? flow_selected_company() : '';
    $fp = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';
    $day = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    $raw = implode("\n", [
        'tenant' . flow_tenant_param(), // sidan är per kund (fas 4)
        $page,
        $company,
        $fp,
        $day,
        flow_view_cache_code(),
        flow_view_cache_query(),
        flow_view_cache_who_blob(),
        (string) ($GLOBALS['_FLOW_VIEW_CACHE_EXTRA'] ?? ''),
        $stamp,
    ]);

    return hash('sha256', $raw);
}

function flow_view_cache_path(string $key): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/flow-view-' . substr($key, 0, 40);
}

function flow_view_cache_stamp_sql(PDO $pdo, string $sql, array $args): string
{
    $row = flow_datarest_repo($pdo)->joinedRow($sql, $args);
    if ($row === []) {
        return '0';
    }

    return implode('|', array_map(static fn ($v): string => (string) $v, $row));
}

/**
 * Ordervyns stämpel: ordrarna (antal, senaste ändring, raderade/ångrade, orderrevisionen), kontakterna (namn och adress via
 * sole_view), bokningarna (kalender och bokad tid) och påminnelserna för bolaget. Fyra billiga tenant-frågor på index, inga fullskanningar.
 */
function flow_view_cache_orders_stamp(PDO $pdo, string $company): string
{
    if (!function_exists('flow_booking_repository')) {
        require_once __DIR__ . '/bookings/repository.php';
    }
    if (!class_exists('ContactRepository', false) && !function_exists('flow_contacts_repo')) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    $contacts = flow_contacts_repo($pdo)->contactsStamp();

    return 'o:' . flow_order_repository()->viewCacheStamp($pdo)
        . '|c:' . (is_array($contacts) ? $contacts['n'] . '|' . $contacts['m'] : 'x')
        . '|b:' . flow_booking_repository($pdo)->viewStamp()
        . '|r:' . flow_view_cache_stamp_sql($pdo, flow_reminder_sql('r16090ce012'), [flow_tenant_param(), $company]);
}

function flow_view_cache_stamp(object $store, string $page): string
{
    // Skalet ritar inga bokningsrader som sidan väntar på. COUNT/MAX på bookings
    // väntar på ticks lås utan att ändra HTML-skalet. Nyckeln är bara skalet.
    if ($page === 'bookings') {
        return 'b:shell';
    }
    if (!method_exists($store, 'pdo')) {
        return '';
    }
    try {
        $pdo = $store->pdo();
    } catch (Throwable) {
        return '';
    }
    if (!$pdo instanceof PDO) {
        return '';
    }
    $company = function_exists('flow_selected_company') ? flow_selected_company() : 'hq';
    try {
        if ($page === 'reminders') {
            return 'r:' . flow_view_cache_stamp_sql(
                $pdo,
                flow_reminder_sql('r16090ce012'),
                [flow_tenant_param(), $company]
            );
        }
        if ($page === 'ordrar') {
            return flow_view_cache_orders_stamp($pdo, $company);
        }
    } catch (Throwable) {
        return '';
    }

    return '';
}

/** Meny-GET glömmer personvalet. En träff måste göra samma sak. */
function flow_view_cache_touch_who(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $page = function_exists('flow_page_slug')
        ? flow_page_slug((string) ($_GET['p'] ?? 'reminders'))
        : 'reminders';
    if ($page !== 'reminders') {
        return;
    }
    $company = function_exists('flow_selected_company') ? flow_selected_company() : 'hq';
    $menu = true;
    foreach (['who', 'v', 'tag', 'q', 'open', 'n', 'flash', 'intent'] as $key) {
        if (array_key_exists($key, $_GET)) {
            $menu = false;
            break;
        }
    }
    if ($menu) {
        unset($_SESSION['flow_reminder_who'][$company]);

        return;
    }
    $saved = $_SESSION['flow_reminder_who'][$company] ?? null;
    if (!is_array($saved)) {
        return;
    }
    $who = trim((string) ($saved['who'] ?? ''));
    $at = (int) ($saved['at'] ?? 0);
    $ttl = defined('FLOW_REMINDER_WHO_TTL') ? (int) FLOW_REMINDER_WHO_TTL : 1800;
    if ($who === '' || $at <= 0 || time() - $at > $ttl) {
        unset($_SESSION['flow_reminder_who'][$company]);

        return;
    }
    $_SESSION['flow_reminder_who'][$company]['at'] = time();
}

function flow_view_cache_prepare(object $store): void
{
    unset($GLOBALS['_FLOW_VIEW_CACHE_KEY'], $GLOBALS['_FLOW_VIEW_CACHE_STAMP'], $GLOBALS['_FLOW_VIEW_CACHE_EXTRA'], $GLOBALS['_FLOW_VIEW_CACHE_STORE']);
    if (!flow_view_cache_defer_modules()) {
        return;
    }
    $page = function_exists('flow_page_slug')
        ? flow_page_slug((string) ($_GET['p'] ?? 'reminders'))
        : 'reminders';
    $GLOBALS['_FLOW_VIEW_CACHE_EXTRA'] = flow_view_cache_extra($page);
    $stamp = flow_view_cache_stamp($store, $page);
    if ($stamp === '') {
        flow_view_cache_miss('stamp');

        return;
    }
    $GLOBALS['_FLOW_VIEW_CACHE_STORE'] = $store;
    $GLOBALS['_FLOW_VIEW_CACHE_STAMP'] = $stamp;
    $GLOBALS['_FLOW_VIEW_CACHE_KEY'] = flow_view_cache_key($stamp);
}

/** Läser en sparad post. Null = miss (orsaken sätts). Ren: rör varken session eller utdata. */
function flow_view_cache_read(string $stamp, string $key): ?string
{
    $file = flow_view_cache_path($key);
    if (!is_file($file)) {
        flow_view_cache_miss('nofile');

        return null;
    }
    if ((time() - (int) filemtime($file)) > 45) {
        flow_view_cache_miss('ttl');

        return null;
    }
    $raw = file_get_contents($file);
    $prefix = $stamp . "\n";
    if (!is_string($raw) || !str_starts_with($raw, $prefix)) {
        flow_view_cache_miss('stampdiff');

        return null;
    }
    $json = substr($raw, strlen($prefix));
    if ($json === '' || $json[0] !== '{') {
        flow_view_cache_miss('badjson');

        return null;
    }

    return $json;
}

function flow_view_cache_serve(object $store): bool
{
    flow_view_cache_prepare($store);
    $stamp = $GLOBALS['_FLOW_VIEW_CACHE_STAMP'] ?? '';
    if (!is_string($stamp) || $stamp === '') {
        return false;
    }
    flow_view_cache_touch_who();
    $key = flow_view_cache_key($stamp); // efter touch: personvalet i sessionen ingår i nyckeln (Påminnelser)
    $GLOBALS['_FLOW_VIEW_CACHE_KEY'] = $key;
    $json = flow_view_cache_read($stamp, $key);
    if ($json === null) {
        return false;
    }
    if (function_exists('flow_release_session')) {
        flow_release_session();
    }
    if (function_exists('flow_timing_span')) {
        flow_timing_span('view_cache', 0.001);
    }
    if (function_exists('flow_partial_json_send')) {
        flow_partial_json_send($json, ['X-Flow-View-Cache: hit']);

        return true;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: same-origin');
    header('X-Flow-Partial: 1');
    header('X-Flow-View-Cache: hit');
    echo $json;

    return true;
}

/**
 * Sparar svaret under nyckeln från prepare, inte en ny: sidan kan ändra $_GET (till exempel view=lista i delad vy)
 * och nyckeln skulle då aldrig matcha nästa läsning. Ordrar: stämpeln läses om efter ritningen och posten sparas bara
 * om den är oförändrad, så en skrivning under ritningen aldrig fastnar som färsk.
 */
function flow_view_cache_store(string $json): void
{
    $stamp = $GLOBALS['_FLOW_VIEW_CACHE_STAMP'] ?? '';
    if (!is_string($stamp) || $stamp === '') {
        return;
    }
    if ($json === '' || $json[0] !== '{') {
        flow_view_cache_miss('nojson', true);

        return;
    }
    $page = function_exists('flow_page_slug') ? flow_page_slug((string) ($_GET['p'] ?? 'reminders')) : 'reminders';
    // Ordrar: nyckeln från läsningen (sidan ändrar $_GET). Övriga sidor räknar om som förut.
    $key = $page === 'ordrar' ? (string) ($GLOBALS['_FLOW_VIEW_CACHE_KEY'] ?? '') : flow_view_cache_key($stamp);
    if ($key === '') {
        return;
    }
    $limit = $page === 'ordrar' ? 6000000 : 1500000;
    if (strlen($json) > $limit) {
        flow_view_cache_miss('big', true);

        return;
    }
    if (str_contains($json, 'class=\\"flash\\"') || str_contains($json, 'class="flash"')) {
        flow_view_cache_miss('flash', true);

        return;
    }
    if ($page === 'ordrar') {
        $store = $GLOBALS['_FLOW_VIEW_CACHE_STORE'] ?? null;
        $now = is_object($store) ? flow_view_cache_stamp($store, $page) : '';
        if ($now !== $stamp) {
            flow_view_cache_miss('moved', true);

            return;
        }
    }
    $file = flow_view_cache_path($key);
    if (file_put_contents($file, $stamp . "\n" . $json, LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
}
