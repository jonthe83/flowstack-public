<?php

declare(strict_types=1);

/**
 * Schemamarkering och anslutning till SQLite och MySQL.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_pdo_schema_mark_path(string $driver): string
{
    return flow_db_slot_dir() . '/schema-' . flow_pdo_schema_id($driver) . '.ok';
}

function flow_pdo_schema_current(string $driver): bool
{
    $path = flow_pdo_schema_mark_path($driver);
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);

    return is_string($raw) && trim($raw) === flow_pdo_schema_id($driver);
}

/**
 * Sqlite-filen finns inte än. Bara en ren flaggläsning (auth_epoch) får
 * återvända utan att skapa den. flow_data_pdo skapar filen när databasen behövs.
 */
function flow_sqlite_file_missing(): bool
{
    if (!function_exists('flow_driver') || flow_driver() !== 'sqlite') {
        return false;
    }
    if (!function_exists('flow_config')) {
        return false;
    }
    $cfg = flow_config();
    $path = (string) ($cfg['db']['sqlite_path'] ?? '');

    return $path !== '' && !is_file($path);
}

/** Stämpeln räcker inte om filen eller databasen är ny och settings saknas. */
function flow_pdo_schema_applied(PDO $pdo, string $driver): bool
{
    if (!flow_pdo_schema_current($driver)) {
        return false;
    }
    try {
        $pdo->query('SELECT 1 FROM settings LIMIT 1');

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_pdo_schema_mark(string $driver): void
{
    // Stämpla inte ett schema som inte fick skapas. När nyckeln slås på igen körs migrationen.
    if (!flow_schema_ddl_allowed()) {
        return;
    }
    $path = flow_pdo_schema_mark_path($driver);
    @file_put_contents($path, flow_pdo_schema_id($driver), LOCK_EX);
    flow_pdo_cache('tenant_cols_ready', true);
    flow_pdo_cache('tenant_insert_cols', true);
}

/** PDO som fortfarande hålls av store eller inkorgen. En andra sqlite-anslutning låser filen. */
function flow_pdo_sqlite_held(): ?PDO
{
    $candidates = [];
    $store = $GLOBALS['_FLOW_ACTIVE_STORE'] ?? null;
    if (class_exists('FlowPdoStore', false) && $store instanceof FlowPdoStore && $store->hasPdo()) {
        $candidates[] = $store->pdo();
    }
    if (class_exists('FlowPdoInkorgStore', false)) {
        foreach (['_FLOW_INKORG_SQL_LIVE', '_FLOW_INKORG_STORE'] as $key) {
            $ink = $GLOBALS[$key] ?? null;
            if ($ink instanceof FlowPdoInkorgStore && $ink->hasPdo()) {
                $candidates[] = $ink->pdo();
            }
        }
    }
    $side = $GLOBALS['_FLOW_SIDE_SQLITE'] ?? null;
    if ($side instanceof PDO) {
        $candidates[] = $side;
    }
    foreach ($candidates as $pdo) {
        try {
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                return $pdo;
            }
        } catch (Throwable) {
            continue;
        }
    }

    return null;
}

/**
 * Sekunder för TCP-anslutningen. null = drivrutinens eget tak (CLI och tick).
 * Ett vanligt klick väntar högst 1 sekund. Interaktiv header gör detsamma.
 * Utan tak kan en tyst värd (SQLSTATE 2002) hålla sidan i cirka 30 sekunder.
 */
function flow_pdo_connect_timeout(): ?int
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_DATA_MIGRATE'])) {
        return null;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return null;
    }
    $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? '')));
    if (in_array($script, ['tick.php', 'jobb.php', 'sms-cron.php', 'sms-tick.php'], true)) {
        return null;
    }
    // Ett klick, även det första efter session_start, väntar högst 1 sekund på TCP.
    return 1;
}

/**
 * CREATE/ALTER hör hemma i CLI, tick och migrate. En sidvisning ska inte
 * köra hela schemat bara för att stämpelfilen saknas: det är det som tar
 * tiotals sekunder på första träffen efter en deploy.
 */
function flow_pdo_schema_on_request(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_DATA_MIGRATE']) || !empty($GLOBALS['_FLOW_SCHEMA_DDL'])) {
        return true;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return true;
    }
    $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? '')));

    return in_array($script, ['tick.php', 'jobb.php', 'sms-cron.php', 'sms-tick.php'], true);
}

/** Endast testharnessen/CI, aldrig produktion. */
function flow_pdo_connect_sqlite(): PDO
{
    if (!flow_sqlite_harness()) {
        throw new RuntimeException('sqlite stöds inte i produktion. Bara MySQL/MariaDB.');
    }
    $path = (string) flow_config()['db']['sqlite_path'];
    $key = 'sqlite:' . $path;
    $cached = flow_pdo_pool_get($key);
    if ($cached instanceof PDO) {
        return $cached;
    }
    if (empty($GLOBALS['_FLOW_PDO_REPLACING'])) {
        $held = flow_pdo_sqlite_held();
        if ($held instanceof PDO) {
            $GLOBALS['_FLOW_PDO_POOL'][$key] = $held;

            return $held;
        }
    }
    if (!flow_pdo_has('sqlite')) {
        throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
    }
    if (flow_store_path_is_public_data($path)) {
        throw new RuntimeException('sqlite skrivs inte under publik data/');
    }
    $private = rtrim(str_replace('\\', '/', flow_data_dir()), '/');
    $norm = str_replace('\\', '/', $path);
    if (str_starts_with($norm, $private . '/') && !flow_private_data_writable()) {
        throw new RuntimeException('privat katalog saknas');
    }
    flow_data_dir_ready($path);
    flow_pdo_bg_guard();

    $pdo = flow_pdo_open_once('sqlite:' . $path, null, null, flow_pdo_base_options());
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $migrated = false;
    if (flow_schema_ddl_allowed() && !flow_pdo_schema_applied($pdo, 'sqlite') && flow_pdo_schema_on_request()) {
        $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 1;
        try {
            flow_migrate_sqlite($pdo);
            flow_pdo_schema_mark('sqlite');
            $migrated = true;
        } finally {
            $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 0;
        }
    }
    $pdo = flow_pdo_pool_put($key, $pdo);
    if ($migrated) {
        flow_pdo_resolve_known_busy($pdo, 'sqlite');
    }
    if (empty($GLOBALS['_FLOW_WARM'])) {
        flow_booking_week_query_boot($pdo, 'sqlite');
    }

    return $pdo;
}

function flow_pdo_connect_mysql(): PDO
{
    $m = flow_config()['db']['mysql'];
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $m['host'],
        $m['name'],
        flow_pdo_mysql_charset($m['charset'] ?? null)
    );
    $key = 'mysql:' . $dsn . '|' . (string) $m['user'];
    $cached = flow_pdo_pool_get($key);
    if ($cached instanceof PDO) {
        return $cached;
    }
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $existing) {
        if (!$existing instanceof PDO) {
            continue;
        }
        try {
            if ((string) $existing->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                return $existing;
            }
        } catch (Throwable) {
        }
    }
    if (!empty($GLOBALS['_FLOW_PDO_CONNECT_REFUSED'])) {
        throw new FlowDbBusyException(flow_pdo_busy_message());
    }
    if (!flow_pdo_has('mysql')) {
        throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
    }
    $opts = flow_pdo_base_options() + [
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
        $opts[PDO::MYSQL_ATTR_INIT_COMMAND] = flow_pdo_mysql_names_sql();
    }
    $connectTimeout = flow_pdo_connect_timeout();
    if ($connectTimeout !== null && defined('PDO::MYSQL_ATTR_CONNECT_TIMEOUT')) {
        $opts[PDO::MYSQL_ATTR_CONNECT_TIMEOUT] = $connectTimeout;
    }
    flow_pdo_bg_guard();
    $connectFrom = microtime(true);
    try {
        try {
            $pdo = flow_pdo_open_once($dsn, (string) $m['user'], (string) $m['pass'], $opts);
        } catch (PDOException $e) {
            if (flow_pdo_is_connect_timeout($e) && flow_pdo_get_may_retry_connect()) {
                $GLOBALS['_FLOW_PDO_CONNECT_RETRIED'] = 1;
                $pdo = flow_pdo_open_once($dsn, (string) $m['user'], (string) $m['pass'], $opts);
            } else {
                throw $e;
            }
        }
    } catch (PDOException $e) {
        if (function_exists('flow_timing_add')) {
            flow_timing_add('db_connect', microtime(true) - $connectFrom);
        }
        if (flow_pdo_is_connect_refused($e) || flow_pdo_is_max_user_connections($e) || flow_pdo_is_connect_timeout($e)) {
            $GLOBALS['_FLOW_PDO_CONNECT_REFUSED'] = 1;
            throw new FlowDbBusyException(flow_pdo_busy_message());
        }
        throw $e;
    }
    if (function_exists('flow_timing_add')) {
        flow_timing_add('db_connect', microtime(true) - $connectFrom);
    }
    if (!defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
        flow_pdo_mysql_ensure_utf8mb4($pdo);
    }
    $migrated = false;
    if (flow_schema_ddl_allowed() && !flow_pdo_schema_applied($pdo, 'mysql') && flow_pdo_schema_on_request()) {
        $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 1;
        try {
            flow_migrate_mysql($pdo);
            flow_pdo_schema_mark('mysql');
            $migrated = true;
        } finally {
            $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 0;
        }
    }
    $pdo = flow_pdo_pool_put($key, $pdo);
    if ($migrated) {
        flow_pdo_resolve_known_busy($pdo, 'mysql');
    }
    if (empty($GLOBALS['_FLOW_WARM'])) {
        flow_booking_week_query_boot($pdo, 'mysql');
    }

    return $pdo;
}
