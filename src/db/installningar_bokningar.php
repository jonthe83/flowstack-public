<?php

declare(strict_types=1);

/**
 * Inställningscache och bokningarnas frågelägen och index.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_settings_error_is_busy(Throwable $e): bool
{
    if ($e instanceof FlowDbBusyException) {
        return true;
    }
    if (flow_pdo_is_max_user_connections($e)) {
        return true;
    }
    $msg = strtolower($e->getMessage());
    foreach (['database is locked', 'database is busy', 'lock wait timeout', 'deadlock', '[1205]', '[1213]'] as $needle) {
        if (str_contains($msg, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * Poster hänger på PDO-objektet och försvinner med det. spl_object_id återanvänds
 * när en PDO frigörs och gav då gamla värden från en stängd anslutning.
 *
 * @return WeakMap<PDO, array<string, array{ok:bool,busy:bool,value:?string}>>
 */
function flow_settings_request_cache(): WeakMap
{
    static $cache = null;

    return $cache ??= new WeakMap();
}

/**
 * En WeakMap per namngiven cache: PDO => värde. Posten försvinner med anslutningen.
 * Nyckla aldrig en cache på spl_object_id($pdo): id:t återanvänds när en PDO frigörs.
 * $reset tömmer cachen för alla anslutningar.
 *
 * @return WeakMap<PDO, mixed>
 */
function flow_pdo_cache(string $name, bool $reset = false): WeakMap
{
    static $maps = [];
    if ($reset || !isset($maps[$name])) {
        $maps[$name] = new WeakMap();
    }

    return $maps[$name];
}

function flow_settings_cache_key(string $driver, string $key): string
{
    return $driver . "\0" . $key;
}

function flow_settings_cache_forget(PDO $pdo, string $driver, string $key): void
{
    $cache = flow_settings_request_cache();
    if (isset($cache[$pdo])) {
        $bag = $cache[$pdo];
        unset($bag[flow_settings_cache_key($driver, $key)]);
        $cache[$pdo] = $bag;
    }
}

function flow_settings_cache_store(PDO $pdo, string $driver, string $key, ?string $value): void
{
    $cache = flow_settings_request_cache();
    $bag = $cache[$pdo] ?? [];
    $bag[flow_settings_cache_key($driver, $key)] = [
        'ok' => true,
        'busy' => false,
        'value' => $value,
    ];
    $cache[$pdo] = $bag;
}

/**
 * Läser flera inställningar med en fråga och fyller anropets cache (saknade nycklar cachas som null).
 * Nycklar som redan ligger i cachen hoppas över. Fel lämnar cachen orörd: varje nyckel läses då som vanligt.
 *
 * @param list<string> $keys
 */
function flow_settings_prefetch(PDO $pdo, string $driver, array $keys): void
{
    if (!empty($GLOBALS['_FLOW_SETTINGS_BUSY'])) {
        return;
    }
    $bag = flow_settings_request_cache()[$pdo] ?? [];
    $keys = array_values(array_unique(array_filter($keys, static fn(string $k): bool => !array_key_exists(flow_settings_cache_key($driver, $k), $bag))));
    if ($keys === []) {
        return;
    }
    try {
        $col = $driver === 'mysql' ? '`key`' : '"key"';
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $sql = 'SELECT ' . $col . ', value FROM settings WHERE ' . $col . ' IN (' . $marks . ')';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($keys);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $found[(string) $row[0]] = $row[1] === null ? null : (string) $row[1];
        }
        foreach ($keys as $k) {
            flow_settings_cache_store($pdo, $driver, $k, $found[$k] ?? null);
        }
    } catch (Throwable) {
        return;
    }
}

function flow_settings_value(PDO $pdo, string $driver, string $key): ?string
{
    $read = flow_settings_read($pdo, $driver, $key);

    return $read['ok'] ? $read['value'] : null;
}

/**
 * Samma fönster som COALESCE(NULLIF(ends_at, ''), starts_at). Tomt slut blir starten.
 */
function flow_booking_ends_sort_value(?string $endsAt, ?string $startsAt): string
{
    $ends = (string) $endsAt;
    if ($ends === '') {
        return (string) $startsAt;
    }

    return $ends;
}

function flow_sql_booking_ends_after(bool $endsSortColumn): string
{
    if ($endsSortColumn) {
        return "COALESCE(NULLIF(ends_sort, ''), COALESCE(NULLIF(ends_at, ''), starts_at)) > ?";
    }

    return "COALESCE(NULLIF(ends_at, ''), starts_at) > ?";
}

function flow_booking_query_modes(): WeakMap
{
    static $modes = null;
    if (!$modes instanceof WeakMap) {
        $modes = new WeakMap();
    }

    return $modes;
}

/** @return array{ends_sort:bool,company:bool} */
function flow_booking_query_mode(PDO $pdo): array
{
    $mode = flow_booking_query_modes()[$pdo] ?? null;
    if (!is_array($mode)) {
        return ['ends_sort' => false, 'company' => false];
    }

    return [
        'ends_sort' => !empty($mode['ends_sort']),
        'company' => !empty($mode['company']),
    ];
}

function flow_booking_query_mode_set(PDO $pdo, bool $endsSort, bool $company): void
{
    flow_booking_query_modes()[$pdo] = ['ends_sort' => $endsSort, 'company' => $company];
}

/**
 * DDL och backfill hör hemma i migrate och tick, inte i en sidvisning.
 * Tick (även webb-tick) och data-migreringen får köra. CLI får köra i tester.
 * En vanlig webbförfrågan får inte det, även innan sidflaggan är satt.
 */
function flow_booking_schema_work_allowed(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_DATA_MIGRATE'])) {
        return true;
    }
    if (!empty($GLOBALS['_FLOW_PAGE_REQUEST'])) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_BOOKING_SAPI'] ?? PHP_SAPI);

    return $sapi === 'cli' || $sapi === 'phpdbg';
}

function flow_booking_column_cache_forget(PDO $pdo, string $column): void
{
    $bag = flow_pdo_cache('booking_col');
    if (isset($bag[$pdo])) {
        $cols = $bag[$pdo];
        unset($cols[$column]);
        $bag[$pdo] = $cols;
    }
}

function flow_booking_table_has_column(PDO $pdo, string $column, string $driver): bool
{
    $bag = flow_pdo_cache('booking_col');
    $cols = $bag[$pdo] ?? [];
    if (array_key_exists($column, $cols)) {
        return true;
    }
    $has = false;
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return false;
    }
    $has = flow_booking_repository($pdo)->hasColumn($column, $driver);
    if ($has) {
        $cols[$column] = true;
        $bag[$pdo] = $cols;
    }

    return $has;
}

/** Sant när kolumnen finns, oavsett minnesflaggan från en tidigare läsning. */
function flow_booking_ends_sort_column(PDO $pdo): bool
{
    $mode = flow_booking_query_modes()[$pdo] ?? null;
    if (is_array($mode) && !empty($mode['ends_sort'])) {
        return true;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    } catch (Throwable) {
        return false;
    }
    if (!flow_booking_table_has_column($pdo, 'ends_sort', $driver)) {
        return false;
    }
    $company = is_array($mode) && !empty($mode['company']);
    flow_booking_query_mode_set($pdo, true, $company);

    return true;
}

/**
 * Index (company, status, starts_at). Egen flagga så list_indexes_v2 inte körs om.
 * fail: blir inte permanent. Nästa tick får försöka igen.
 */
function flow_ensure_booking_company_status_index(PDO $pdo, string $driver): void
{
    if (!flow_booking_schema_work_allowed() || flow_pdo_tx_busy($pdo)) {
        return;
    }
    $key = 'bookings_company_status_starts_v1';
    $flag = flow_settings_value($pdo, $driver, $key);
    if ($flag === 'ok') {
        return;
    }
    try {
        $have = flow_existing_index_names($pdo, 'bookings', $driver);
    } catch (Throwable) {
        return;
    }
    if (!in_array('bookings_company_status_starts', $have, true)) {
        foreach (['company', 'status', 'starts_at'] as $column) {
            if (!flow_index_column_ok($pdo, 'bookings', $column, $driver)) {
                return;
            }
        }
        try {
            flow_booking_repository($pdo)->createCompanyStatusIndex($driver);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
                error_log('booking company index ' . $e::class);

                return;
            }
        }
    }
    flow_settings_put($pdo, $driver, $key, 'ok');
}

/**
 * Läser bara kolumn och flagga. Ingen ALTER, ingen UPDATE, inget index.
 *
 * @return array{ends_sort:bool,company:bool}
 */
function flow_booking_query_mode_read(PDO $pdo, string $driver): array
{
    $week = flow_settings_value($pdo, $driver, 'bookings_week_query_v1');
    $ends = is_string($week) && str_starts_with($week, 'ok');
    if (!$ends) {
        try {
            $ends = flow_booking_table_has_column($pdo, 'ends_sort', $driver);
        } catch (Throwable) {
            $ends = false;
        }
    }
    $canon = flow_settings_value($pdo, $driver, 'bookings_company_canon_v1');
    $company = is_string($canon) && str_starts_with($canon, 'ok');
    flow_booking_query_mode_set($pdo, $ends, $company);

    return flow_booking_query_mode($pdo);
}

/**
 * Anslutningen läser läget. Själva arbetet görs bara när tick eller migrate får skriva.
 */
function flow_booking_week_query_boot(PDO $pdo, string $driver): void
{
    flow_booking_week_query_migrate($pdo, $driver);
    flow_booking_company_canon($pdo, $driver);
    flow_booking_query_mode_read($pdo, $driver);
}

/**
 * ends_sort och indexet. Rör inte company. Kontor i kontakter läser den kolumnen.
 */
function flow_booking_week_query_migrate(PDO $pdo, string $driver): void
{
    if (!flow_booking_schema_work_allowed() || flow_pdo_tx_busy($pdo)) {
        return;
    }
    $key = 'bookings_week_query_v1';
    $flag = flow_settings_value($pdo, $driver, $key);
    $done = is_string($flag) && str_starts_with($flag, 'ok');
    if (!$done) {
        $type = $driver === 'mysql' ? 'VARCHAR(32) DEFAULT NULL' : 'TEXT';
        try {
            flow_booking_repository($pdo)->ensureColumns(['ends_sort' => $type], $driver);
            flow_booking_repository($pdo)->backfillEndsSort();
        } catch (Throwable $e) {
            error_log('booking week query migrate ' . $e::class);

            return;
        }
        if (!flow_settings_put($pdo, $driver, $key, 'ok')) {
            return;
        }
        flow_booking_column_cache_forget($pdo, 'ends_sort');
    }
    flow_ensure_booking_company_status_index($pdo, $driver);
}

/** Gamla bolagsvärdet före kanoniseringen. Tomt blir tom sträng. */
function flow_ensure_booking_company_audit(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_company_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                booking_id INT NOT NULL,
                old_company VARCHAR(191) NOT NULL DEFAULT \'\',
                new_company VARCHAR(32) NOT NULL,
                PRIMARY KEY (id),
                KEY booking_company_audit_booking (booking_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, 'mysql', ['booking_company_audit']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS booking_company_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            booking_id INTEGER NOT NULL,
            old_company TEXT NOT NULL DEFAULT \'\',
            new_company TEXT NOT NULL
        )'
    );
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['booking_company_audit']);
}

/**
 * Eget steg från ends_sort. Skriver om company till hq eller branch och
 * sparar det gamla värdet i booking_company_audit. Kontakter som saknar bolag
 * försvinner från Filial när en tom bokning blir hq. Det sker bara här.
 */
function flow_booking_company_canon(PDO $pdo, string $driver): void
{
    if (!flow_booking_schema_work_allowed() || flow_pdo_tx_busy($pdo)) {
        return;
    }
    if (!function_exists('flow_normalize_company')) {
        return;
    }
    $key = 'bookings_company_canon_v1';
    $flag = flow_settings_value($pdo, $driver, $key);
    if (is_string($flag) && str_starts_with($flag, 'ok')) {
        return;
    }
    try {
        $rows = flow_booking_repository($pdo)->nonCanonCompanies();
    } catch (Throwable $e) {
        error_log('booking company canon ' . $e::class);

        return;
    }
    $blank = 0;
    $canon = 0;
    if ($rows !== []) {
        try {
            // DDL före transaktionen. MySQL committar implicit på CREATE TABLE.
            flow_ensure_booking_company_audit($pdo, $driver);
            $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
            flow_pdo_transaction($pdo, static function (PDO $tx) use ($rows, $now, &$blank, &$canon): void {
                $repo = flow_booking_repository($tx);
                $log = $tx->prepare(
                    'INSERT INTO booking_company_audit (tenant_id, created_at, booking_id, old_company, new_company) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)'
                );
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $raw = $row['company'] ?? null;
                    $old = $raw === null ? '' : (string) $raw;
                    if (trim($old) === '') {
                        $blank++;
                    }
                    $next = flow_normalize_company($raw) ?? flow_company_fallback();
                    if ($next === $old) {
                        continue;
                    }
                    // UPDATE före loggen. En krasch däremellan rullar tillbaka båda.
                    $repo->setCompany((int) $row['id'], $next);
                    $log->execute([$now, (int) $row['id'], $old, $next]);
                    $canon++;
                }
            });
        } catch (Throwable $e) {
            error_log('booking company canon ' . $e::class);

            return;
        }
    }
    if ($canon > 0) {
        error_log('booking company canon blank=' . $blank . ' canon=' . $canon);
    }
    flow_settings_put($pdo, $driver, $key, 'ok:blank=' . $blank . ',canon=' . $canon);
}

/**
 * Listan filtrerar list_id, öppen/stängd, bolag och förfallodag.
 * Egen flagga så en redan satt list_indexes_v2 ändå skapar indexet.
 */
function flow_ensure_reminder_list_index(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_ensure_reminder_list_open_index($pdo, $driver);
    flow_ensure_reminder_done_page_index($pdo, $driver);
    flow_ensure_reminder_tally_index($pdo, $driver);
}

/**
 * (list_id, completed_at, company, due_at). Flaggan reminders_list_open_v1.
 */
function flow_ensure_reminder_list_open_index(PDO $pdo, string $driver): void
{
    $key = 'reminders_list_open_v1';
    if (flow_settings_value($pdo, $driver, $key) === 'ok') {
        return;
    }
    try {
        $have = flow_existing_index_names($pdo, 'reminders', $driver);
    } catch (Throwable) {
        return;
    }
    if (!in_array('reminders_list_open', $have, true)) {
        foreach (['list_id', 'completed_at', 'company', 'due_at'] as $column) {
            if (!flow_index_column_ok($pdo, 'reminders', $column, $driver)) {
                return;
            }
        }
        $sql = $driver === 'mysql'
            ? 'CREATE INDEX reminders_list_open ON reminders (list_id, completed_at, company, due_at)'
            : 'CREATE INDEX IF NOT EXISTS reminders_list_open ON reminders (list_id, completed_at, company, due_at)';
        try {
            flow_list_index_create($pdo, $sql);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
                return;
            }
        }
    }
    flow_settings_put($pdo, $driver, $key, 'ok');
}

/**
 * Klara sorteras på completed_at. Indexet gör LIMIT 50 utan att sortera hela tabellen.
 * Tick skapar det. En sidvisning gör det inte.
 */
function flow_ensure_reminder_done_page_index(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $key = 'reminders_done_page_v1';
    if (flow_settings_value($pdo, $driver, $key) === 'ok') {
        return;
    }
    try {
        $have = flow_existing_index_names($pdo, 'reminders', $driver);
    } catch (Throwable) {
        return;
    }
    if (!in_array('reminders_done_page', $have, true)) {
        foreach (['list_id', 'completed_at', 'id'] as $column) {
            if (!flow_index_column_ok($pdo, 'reminders', $column, $driver)) {
                return;
            }
        }
        $sql = $driver === 'mysql'
            ? 'CREATE INDEX reminders_done_page ON reminders (list_id, completed_at, id)'
            : 'CREATE INDEX IF NOT EXISTS reminders_done_page ON reminders (list_id, completed_at, id)';
        try {
            flow_list_index_create($pdo, $sql);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
                return;
            }
        }
    }
    flow_settings_put($pdo, $driver, $key, 'ok');
}

/**
 * Räkningen filtrerar list_id och bolag. Tick skapar indexet. En sidvisning gör det inte.
 */
function flow_ensure_reminder_tally_index(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $settingName = 'reminders_tally_v1';
    if (flow_settings_value($pdo, $driver, $settingName) === 'ok') {
        return;
    }
    try {
        $have = flow_existing_index_names($pdo, 'reminders', $driver);
    } catch (Throwable) {
        return;
    }
    if (!in_array('reminders_tally', $have, true)) {
        foreach (['list_id', 'company', 'completed_at', 'due_at'] as $column) {
            if (!flow_index_column_ok($pdo, 'reminders', $column, $driver)) {
                return;
            }
        }
        $sql = $driver === 'mysql'
            ? 'CREATE INDEX reminders_tally ON reminders (list_id, company, completed_at, due_at)'
            : 'CREATE INDEX IF NOT EXISTS reminders_tally ON reminders (list_id, company, completed_at, due_at)';
        try {
            flow_list_index_create($pdo, $sql);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
                return;
            }
        }
    }
    flow_settings_put($pdo, $driver, $settingName, 'ok');
}
