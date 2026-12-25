<?php

declare(strict_types=1);

/**
 * Inkorgslistans genererade kolumner och klassningsfel.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** list_status på inkorg_list så Historik kan sidindelas utan att läsa öppna rader. */
/** Mejlens updated_at så revisionen flyttar vid varje skrivning, inte bara ny received_at. */
function flow_inkorg_ensure_messages_updated_at(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    $flag = 'inkorg_messages_updated_at_v1';
    if (flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag))) {
        return;
    }
    if (flow_schema_request_skips_ddl()) {
        return;
    }
    flow_ensure_table_columns($pdo, 'inkorg_messages', [
        'updated_at' => $driver === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT',
    ], $driver);
    flow_settings_put($pdo, $driver, $flag, 'ok');
}

function flow_inkorg_ensure_list_status(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    $flag = 'inkorg_list_status_v1';
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        return;
    }
    flow_ensure_table_columns($pdo, 'inkorg_list', [
        'list_status' => $driver === 'mysql' ? "VARCHAR(32) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
    ], $driver);
    $name = 'inkorg_list_company_status_at';
    try {
        if (!in_array($name, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, 'inkorg_list (company, list_status, list_at)'));
        }
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . $name);
            }
            flow_settings_put($pdo, $driver, $flag, 'fail:' . $name);

            return;
        }
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
}

/**
 * contact_id på inkorg_list. Kolumn, index och påfyllnad hör till tick och migrate.
 * En sidvisning gör inget av det och läser inte schemat. v1 fyllde bara tomma
 * kolumner. v2 rättar också en kolumn som pekar på en annan kontakt än raden.
 * Båda flaggorna sätts bara när kolumn, index och påfyllnad lyckades.
 * Påfyllnaden läser id som redan ligger i raden. Ingen ny JSON-fil.
 */
function flow_inkorg_ensure_list_contact(PDO $pdo, string $driver): bool
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return true;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return false;
    }
    $flag = 'inkorg_list_contact_v2';
    if (flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag))) {
        $settled[$pdo] = true;

        return true;
    }
    if (flow_schema_request_skips_ddl()) {
        return false;
    }
    $GLOBALS['_FLOW_INKORG_LIST_CONTACT_DDL'] = (int) ($GLOBALS['_FLOW_INKORG_LIST_CONTACT_DDL'] ?? 0) + 1;
    flow_ensure_table_columns($pdo, 'inkorg_list', [
        'contact_id' => $driver === 'mysql' ? "VARCHAR(64) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
    ], $driver);
    $index = 'inkorg_list_contact';
    try {
        if (!in_array($index, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $index, 'inkorg_list (contact_id)'));
        }
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . $index);
            }
            flow_settings_put($pdo, $driver, $flag, 'fail:' . $index);

            return false;
        }
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
        }
        flow_inbox_threads($pdo)->backfillListContact($driver);
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'inkorg_list contact backfill');
        }
        unset($e);
        flow_settings_put($pdo, $driver, $flag, 'fail:backfill');

        return false;
    }
    if (!flow_settings_put($pdo, $driver, 'inkorg_list_contact_v1', 'ok')) {
        return false;
    }
    if (!flow_settings_put($pdo, $driver, $flag, 'ok')) {
        return false;
    }
    $settled[$pdo] = true;

    return true;
}

/** VIRTUAL generated columns from row_json. Indexable in InnoDB (MySQL 5.7+ / MariaDB 10.2+). */
const FLOW_INKORG_JSON_COLS_FLAG = 'inkorg_list_json_cols_v1';

const FLOW_INKORG_JSON_COLS_INDEX = 'inkorg_list_company_json_cols';

/** @return list<string> */
function flow_inkorg_json_col_names(): array
{
    return ['status', 'assignee', 'deleted'];
}

/**
 * Generated-column expressions. Same meaning as jsonScalar/notDeletedSql in inkorg_store.
 * status/assignee: JSON_UNQUOTE + JSON null/missing → empty string.
 * deleted: 0 when JSON_EXTRACT is SQL NULL, false or 0 (SQLite also 'false'/'0').
 *
 * @return array<string, string>
 */
function flow_inkorg_json_col_defs(string $driver): array
{
    $e = flow_inkorg_gen_col_exprs($driver);
    if ($driver === 'mysql') {
        return [
            'status' => 'VARCHAR(32) GENERATED ALWAYS AS (' . $e['status'] . ') VIRTUAL',
            'assignee' => 'VARCHAR(191) GENERATED ALWAYS AS (' . $e['assignee'] . ') VIRTUAL',
            'deleted' => 'TINYINT(1) GENERATED ALWAYS AS (' . $e['deleted'] . ') VIRTUAL',
        ];
    }

    return [
        'status' => 'TEXT GENERATED ALWAYS AS (' . $e['status'] . ') VIRTUAL',
        'assignee' => 'TEXT GENERATED ALWAYS AS (' . $e['assignee'] . ') VIRTUAL',
        'deleted' => 'INTEGER GENERATED ALWAYS AS (' . $e['deleted'] . ') VIRTUAL',
    ];
}

/**
 * Uttrycken bakom de genererade kolumnerna på inkorg_list. Ogiltig JSON räknas som tomt dokument (JSON_VALID),
 * så ingen skrivning eller migrering faller på en trasig rad. MySQL kapar värdena med LEFT så ett indexerat
 * värde aldrig är längre än kolumnen (strikt läge). deleted jämför som text: ingen sträng-till-tal-varning i
 * strikt läge (MariaDB). list_open är exakt listStatusSql(false) i inkorg_store (NULL räknas som 0).
 *
 * @return array<string, string> status, assignee, deleted, list_open, hs_import, json_email
 */
function flow_inkorg_gen_col_exprs(string $driver): array
{
    $my = $driver === 'mysql';
    $doc = $my ? "IF(JSON_VALID(row_json), row_json, '{}')" : "CASE WHEN json_valid(row_json) THEN row_json ELSE '{}' END";
    $raw = static fn (string $path): string => $my
        ? "JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '" . $path . "'))"
        : "json_extract(" . $doc . ", '" . $path . "')";
    $text = static fn (string $path): string => "COALESCE(NULLIF(" . $raw($path) . ", 'null'), '')";
    $cut = static fn (string $x, int $n): string => $my ? 'LEFT(' . $x . ', ' . $n . ')' : $x;
    $dRaw = $raw('$.deleted');
    $dNull = $my ? "JSON_EXTRACT(" . $doc . ", '$.deleted') IS NULL" : $dRaw . ' IS NULL';
    // JSON null är inte raderad (som PHP:s empty() och MariaDB:s gamla text-jämförelse); MySQL ger texten 'null'.
    $dFalse = $dRaw . " IN ('false', '0', 'null')";
    if (!$my) {
        $dFalse = $dRaw . " IN (0, 'false', '0')";
    }
    $notDeleted = '(' . $dNull . ' OR ' . $dFalse . ')';
    $jsonOpen = '(' . $raw('$.status') . " = 'open' AND (row_json NOT LIKE '%\"deleted\"%' OR " . $notDeleted . '))';
    $open = "(list_status IS NULL OR list_status = '' OR list_status NOT IN ('closed', 'deleted') OR " . $jsonOpen . ')';
    $imp = "(row_json LIKE '%helpscout%import%' AND (" . $text('$.import_source') . " = 'helpscout_import' OR " . $text('$.source') . " = 'helpscout_import'))";
    $flag = static fn (string $cond): string => $my
        ? 'IF(' . $cond . ', 1, 0)'
        : 'CASE WHEN ' . $cond . ' THEN 1 ELSE 0 END';

    return [
        'status' => $cut($text('$.status'), 32),
        'assignee' => $cut($text('$.assignee'), 191),
        'deleted' => 'CASE WHEN ' . $dNull . ' THEN 0 WHEN ' . $dFalse . ' THEN 0 ELSE 1 END',
        'list_open' => $flag($open),
        'hs_import' => $flag($imp),
        'json_email' => $cut('LOWER(' . $text('$.customer_email') . ')', 191),
    ];
}

/** @return list<string> */
function flow_inkorg_list_json_col_existing(PDO $pdo, string $driver, ?array $names = null): array
{
    $names ??= flow_inkorg_json_col_names();
    $names = array_values(array_filter($names, 'flow_sql_ident_ok'));
    $found = [];
    try {
        if ($driver === 'mysql') {
            $stmt = $pdo->query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote('inkorg_' . 'list')
                . " AND COLUMN_NAME IN ('" . implode("','", $names) . "')"
            );
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $name) {
                $name = (string) $name;
                if ($name !== '') {
                    $found[] = $name;
                }
            }
        } else {
            $pragma = $pdo->query('PRAGMA table_xinfo(inkorg_list)');
            if ($pragma === false) {
                $pragma = $pdo->query('PRAGMA table_info(inkorg_list)');
            }
            foreach ($pragma ? $pragma->fetchAll() : [] as $col) {
                $name = (string) ($col['name'] ?? '');
                if (in_array($name, $names, true)) {
                    $found[] = $name;
                }
            }
        }
    } catch (Throwable) {
        return [];
    }

    return $found;
}

function flow_inkorg_list_json_cols_present(PDO $pdo, string $driver): bool
{
    $have = flow_inkorg_list_json_col_existing($pdo, $driver);

    return count(array_intersect(flow_inkorg_json_col_names(), $have)) === 3;
}

/** Databasnamn i APCu-nycklarna: sajter i samma PHP-pool delar annars svar. */
function flow_inkorg_cache_scope(PDO $pdo): string
{
    $bag = flow_pdo_cache('inkorg_cache_scope');
    if (!isset($bag[$pdo])) {
        $name = '';
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            try {
                $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            } catch (Throwable) {
            }
        }
        $bag[$pdo] = substr(sha1($name), 0, 12);
    }

    return $bag[$pdo];
}

function flow_inkorg_json_cols_cache_key(PDO $pdo): string
{
    return 'flow_ix_json_cols_v1_' . flow_inkorg_cache_scope($pdo);
}

function flow_inkorg_list_json_cols_forget(?PDO $pdo = null): void
{
    $bag = flow_pdo_cache('inkorg_json_cols', $pdo === null);
    if ($pdo instanceof PDO) {
        unset($bag[$pdo]);
    }
    if ($pdo instanceof PDO && function_exists('apcu_store')) {
        apcu_store(flow_inkorg_json_cols_cache_key($pdo), 0, 300);
    }
}

function flow_inkorg_list_json_cols_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_json_cols');
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_json_cols_cache_key($pdo), $ready ? 1 : 0, 300);
    }
}

function flow_inkorg_list_json_cols_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_json_cols');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    if (!$refresh && function_exists('apcu_fetch')) {
        $hit = apcu_fetch(flow_inkorg_json_cols_cache_key($pdo), $ok);
        if (!empty($ok)) {
            $ready = (bool) $hit;
            $bag[$pdo] = $ready;

            return $ready;
        }
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    $ready = false;
    $flagOk = function_exists('flow_schema_flag_ok') && function_exists('flow_settings_value')
        && flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_JSON_COLS_FLAG));
    if (function_exists('flow_schema_probe_allowed') && flow_schema_probe_allowed()) {
        $ready = flow_inkorg_list_json_cols_present($pdo, $driver);
    } else {
        $ready = $flagOk;
    }
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_json_cols_cache_key($pdo), $ready ? 1 : 0, 300);
    }

    return $ready;
}

/**
 * VIRTUAL status/assignee/deleted on inkorg_list plus (company, deleted, status, assignee).
 * Idempotent. GET pages skip DDL. Failure never throws to the caller.
 */
function flow_inkorg_ensure_list_json_cols(PDO $pdo, string $driver): bool
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return $settled[$pdo] === true;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return flow_inkorg_list_json_cols_ready($pdo, $driver);
    }
    $flag = FLOW_INKORG_JSON_COLS_FLAG;
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        $ok = flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag));
        if ($ok) {
            $settled[$pdo] = true;
            flow_inkorg_list_json_cols_force_cache($pdo, true);
        }

        return $ok;
    }
    try {
        $have = flow_inkorg_list_json_col_existing($pdo, $driver);
        $defs = flow_inkorg_json_col_defs($driver);
        foreach ($defs as $name => $def) {
            if (in_array($name, $have, true)) {
                continue;
            }
            $add = 'ALTER TABLE inkorg_list ADD COLUMN ' . $name . ' ' . $def;
            if ($driver === 'mysql') {
                flow_mysql_exec_inplace($pdo, $add);
            } else {
                try {
                    $pdo->exec($add);
                } catch (Throwable $e) {
                    if (stripos($e->getMessage(), 'duplicate') === false) {
                        throw $e;
                    }
                }
            }
        }
        $index = FLOW_INKORG_JSON_COLS_INDEX;
        if (!in_array($index, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
            if ($driver === 'mysql') {
                flow_mysql_exec_inplace(
                    $pdo,
                    'ALTER TABLE inkorg_list ADD INDEX ' . $index . ' (company, deleted, status, assignee)'
                );
            } else {
                flow_list_index_create(
                    $pdo,
                    flow_create_index_sql($driver, $index, 'inkorg_list (company, deleted, status, assignee)')
                );
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'inkorg_list json cols');
        }
        unset($e);
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_list_json_cols_force_cache($pdo, false);

        return false;
    }
    if (!flow_inkorg_list_json_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_list_json_cols_force_cache($pdo, false);

        return false;
    }
    if (!flow_settings_put($pdo, $driver, $flag, 'ok')) {
        flow_inkorg_list_json_cols_force_cache($pdo, true);

        return true;
    }
    $settled[$pdo] = true;
    flow_inkorg_list_json_cols_force_cache($pdo, true);

    return true;
}

const FLOW_INKORG_GEN_COLS_FLAG = 'inkorg_list_gen_cols_v1';

/** Nya index på de genererade kolumnerna. Namn => kolumner. Befintliga index rörs inte. @return array<string, string> */
function flow_inkorg_gen_indexes(): array
{
    return [
        FLOW_INKORG_JSON_COLS_INDEX => 'company, deleted, status, assignee',
        'inkorg_list_tenant_company_open' => 'tenant_id, company, list_open',
        'inkorg_list_tenant_json_email' => 'tenant_id, json_email',
    ];
}

/** @return list<string> */
function flow_inkorg_gen_col_names(): array
{
    return ['status', 'assignee', 'deleted', 'list_open', 'hs_import', 'json_email'];
}

/** @return array<string, string> kolumn => definition */
function flow_inkorg_gen_col_defs(string $driver): array
{
    $e = flow_inkorg_gen_col_exprs($driver);
    $my = $driver === 'mysql';
    $types = $my
        ? ['list_open' => 'TINYINT(1)', 'hs_import' => 'TINYINT(1)', 'json_email' => 'VARCHAR(191)']
        : ['list_open' => 'INTEGER', 'hs_import' => 'INTEGER', 'json_email' => 'TEXT'];
    $defs = flow_inkorg_json_col_defs($driver);
    foreach ($types as $name => $type) {
        $defs[$name] = $type . ' GENERATED ALWAYS AS (' . $e[$name] . ') VIRTUAL';
    }

    return $defs;
}

function flow_inkorg_list_gen_cols_present(PDO $pdo, string $driver): bool
{
    $names = flow_inkorg_gen_col_names();

    return count(array_intersect($names, flow_inkorg_list_json_col_existing($pdo, $driver, $names))) === count($names);
}

function flow_inkorg_gen_cols_cache_key(PDO $pdo): string
{
    return 'flow_ix_gen_cols_v1_' . flow_inkorg_cache_scope($pdo);
}

function flow_inkorg_list_gen_cols_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_gen_cols');
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_gen_cols_cache_key($pdo), $ready ? 1 : 0, 300);
    }
}

function flow_inkorg_list_gen_cols_forget(?PDO $pdo = null): void
{
    $bag = flow_pdo_cache('inkorg_gen_cols', $pdo === null);
    if ($pdo instanceof PDO) {
        unset($bag[$pdo]);
    }
    if ($pdo instanceof PDO && function_exists('apcu_store')) {
        apcu_store(flow_inkorg_gen_cols_cache_key($pdo), 0, 300);
    }
}

/** Alla sex kolumnerna finns. Sidvisning läser flaggan (cachad, ingen information_schema); tick, CLI och POST kontrollerar kolumnerna. */
function flow_inkorg_list_gen_cols_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_gen_cols');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    if (!$refresh && function_exists('apcu_fetch')) {
        $hit = apcu_fetch(flow_inkorg_gen_cols_cache_key($pdo), $ok);
        if (!empty($ok)) {
            $bag[$pdo] = (bool) $hit;

            return (bool) $hit;
        }
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_probe_allowed()
            ? flow_inkorg_list_gen_cols_present($pdo, $driver)
            : flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_GEN_COLS_FLAG));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_list_gen_cols_force_cache($pdo, $ready);

    return $ready;
}

/**
 * Additiv migrering: genererade (VIRTUAL) kolumner på inkorg_list som databasen själv håller i synk med row_json,
 * plus index på dem. Bara ADD COLUMN och ADD INDEX, ingen ändring av data. Körs av migreringssteget
 * (src/schema_runner.php), aldrig av en sidvisning. Idempotent: andra körningen gör inget.
 */
function flow_ensure_inkorg_list_gen_cols(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_GEN_COLS_FLAG;
    $my = $driver === 'mysql';
    $lock = 'inkorg_list_gen_cols';
    $locked = false;
    $prevWait = null;
    try {
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return; // en annan körning migrerar; prövas vid nästa deploy/tick
            }
            // Kort väntan på tabellåset (som flow_ensure_tenant_pk): hellre fel och fallback än att köa inkorgsfrågor bakom ALTER.
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
        }
        $have = flow_inkorg_list_json_col_existing($pdo, $driver, flow_inkorg_gen_col_names());
        $adds = [];
        foreach (flow_inkorg_gen_col_defs($driver) as $name => $def) {
            if (!in_array($name, $have, true)) {
                $adds[$name] = $name . ' ' . $def;
            }
        }
        if ($adds !== []) {
            if ($my) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD COLUMN ' . implode(', ADD COLUMN ', $adds));
            } else {
                foreach ($adds as $add) {
                    $alter = 'ALTER TABLE inkorg_list ADD COLUMN ' . $add; // namn och definition ur kod
                    $pdo->exec($alter);
                }
            }
        }
        $existing = flow_existing_index_names($pdo, 'inkorg_list', $driver);
        $idx = [];
        foreach (flow_inkorg_gen_indexes() as $index => $cols) {
            if (!in_array($index, $existing, true)) {
                $idx[$index] = $cols;
            }
        }
        if ($idx !== []) {
            if ($my) {
                $parts = [];
                foreach ($idx as $index => $cols) {
                    $parts[] = $index . ' (' . $cols . ')';
                }
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD INDEX ' . implode(', ADD INDEX ', $parts));
            } else {
                foreach ($idx as $index => $cols) {
                    flow_list_index_create($pdo, flow_create_index_sql($driver, $index, 'inkorg_list (' . $cols . ')'));
                }
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg_list gen cols, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_list_gen_cols_force_cache($pdo, false);

        return; // fallback: frågorna läser JSON tills kolumnerna finns; ett fel här ska inte stoppa driftsättningen
    } finally {
        if ($prevWait !== null) {
            try {
                $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait; // heltal ur @@SESSION
                $pdo->exec($restore);
            } catch (Throwable) {
            }
        }
        if ($locked) {
            flow_db_release_lock($pdo, $lock);
        }
    }
    if (!flow_inkorg_list_gen_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_list_gen_cols_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_settings_put($pdo, $driver, FLOW_INKORG_JSON_COLS_FLAG, 'ok');
    flow_inkorg_list_gen_cols_force_cache($pdo, true);
    flow_inkorg_list_json_cols_force_cache($pdo, true);
}

const FLOW_INKORG_OFFER_COLS_FLAG = 'inkorg_offer_cols_v1';

/**
 * Märkningen bakom produktfönstrets kandidatmängd S (flow_inkorg_quote_chain_thread_quoted). En ÖVERMÄNGD, aldrig för snäv:
 * offer_mark på inkorg_threads (quote_sent finns, eller drafts och sent finns), offer_out på inkorg_messages
 * (utgående mejl som nämner offert, solceller med batteri, bilaga eller har bilagor). Bara LIKE på row_json, ingen JSON-funktion:
 * ett uttryck som aldrig felar, ogiltig JSON ger 1 hellre än 0 när texten ser ut som en utgående offert.
 *
 * @return array<string, string> offer_mark, offer_out
 */
function flow_inkorg_offer_col_exprs(string $driver): array
{
    $flag = static fn (string $cond): string => $driver === 'mysql'
        ? 'IF(' . $cond . ', 1, 0)'
        : 'CASE WHEN ' . $cond . ' THEN 1 ELSE 0 END';
    // Nyckeln matchas utan citattecken, så dubbelkodad JSON (\"quote_sent\" i en sträng) också fångas. Tomma värden hålls utanför
    // (varje trådrad har "quote_sent":[] och "drafts":[], annars vore S hela beståndet). Ingen backslash i mönstren (LIKE-escape skiljer
    // mellan MySQL och SQLite): _ står för det enda tecknet (backslash) som dubbelkodningen lägger före citattecknet.
    $nonEmpty = static function (string $name): string {
        $c = ["row_json LIKE '%" . $name . "%'"];
        foreach (['[]', '{}', 'null', '""'] as $v) {
            $c[] = "row_json NOT LIKE '%" . $name . "\":" . $v . "%'";
            $c[] = "row_json NOT LIKE '%" . $name . "_\":" . $v . "%'";
        }

        return '(' . implode(' AND ', $c) . ')';
    };
    // Ett skickat utkast har nyckeln sent (lead_source.php: !empty($d['sent'])), alltså "sent": i JSON. "quote_sent" träffar inte ("sent efter _).
    $draftSent = "(row_json LIKE '%\"sent_:%' OR row_json LIKE '%\"sent__:%')";
    $mark = $nonEmpty('quote_sent') . ' OR (' . $nonEmpty('drafts') . ' AND ' . $draftSent . ')';
    $out = "row_json LIKE '%outbound%' AND (row_json LIKE '%offert%' OR row_json LIKE '%solceller med batteri%' OR row_json LIKE '%bilaga%'"
        . ' OR ' . $nonEmpty('attachments') . ')';

    return [
        'offer_mark' => $flag($mark),
        'offer_out' => $flag($out),
    ];
}

/** @return array<string, array<string, string>> tabell => kolumn => definition */
function flow_inkorg_offer_col_defs(string $driver): array
{
    $e = flow_inkorg_offer_col_exprs($driver);
    $type = $driver === 'mysql' ? 'TINYINT(1)' : 'INTEGER';

    return [
        'inkorg_threads' => ['offer_mark' => $type . ' GENERATED ALWAYS AS (' . $e['offer_mark'] . ') VIRTUAL'],
        'inkorg_messages' => ['offer_out' => $type . ' GENERATED ALWAYS AS (' . $e['offer_out'] . ') VIRTUAL'],
    ];
}

/** Nya index. Befintliga rörs inte. @return array<string, array<string, string>> tabell => namn => kolumner */
function flow_inkorg_offer_indexes(): array
{
    return [
        'inkorg_threads' => ['inkorg_threads_tenant_offer_mark' => 'tenant_id, offer_mark'],
        'inkorg_messages' => ['inkorg_messages_tenant_offer_out' => 'tenant_id, offer_out, thread_id'],
    ];
}

/** @param list<string> $names @return list<string> */
function flow_inkorg_table_cols_existing(PDO $pdo, string $driver, string $table, array $names): array
{
    if (!flow_sql_ident_ok($table)) {
        return [];
    }
    $names = array_values(array_filter($names, 'flow_sql_ident_ok'));
    $found = [];
    try {
        if ($driver === 'mysql') {
            $stmt = $pdo->query(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
                . $pdo->quote($table) . " AND COLUMN_NAME IN ('" . implode("','", $names) . "')"
            );
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $name) {
                $found[] = (string) $name;
            }
        } else {
            $info = 'PRAGMA table_xinfo(' . $table . ')'; // tabellnamnet kontrollerat med flow_sql_ident_ok
            $pragma = $pdo->query($info);
            foreach ($pragma ? $pragma->fetchAll() : [] as $col) {
                if (in_array((string) ($col['name'] ?? ''), $names, true)) {
                    $found[] = (string) $col['name'];
                }
            }
        }
    } catch (Throwable) {
        return [];
    }

    return $found;
}

function flow_inkorg_offer_cols_present(PDO $pdo, string $driver): bool
{
    foreach (flow_inkorg_offer_col_defs($driver) as $table => $cols) {
        $have = flow_inkorg_table_cols_existing($pdo, $driver, $table, array_keys($cols));
        if (count(array_intersect(array_keys($cols), $have)) !== count($cols)) {
            return false;
        }
        $idx = flow_existing_index_names($pdo, $table, $driver);
        foreach (array_keys(flow_inkorg_offer_indexes()[$table] ?? []) as $name) {
            if (!in_array($name, $idx, true)) {
                return false;
            }
        }
    }

    return true;
}

function flow_inkorg_offer_cols_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_offer_cols');
    $bag[$pdo] = $ready;
}

/** Flaggan är ok och (utanför sidvisning) kolumnerna och indexen finns. Cachad per anslutning. */
function flow_inkorg_offer_cols_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_offer_cols');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_OFFER_COLS_FLAG))
            && (!flow_schema_probe_allowed() || flow_inkorg_offer_cols_present($pdo, $driver));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_offer_cols_force_cache($pdo, $ready);

    return $ready;
}

/**
 * Additiv migrering: genererade (VIRTUAL) kolumner offer_mark (inkorg_threads) och offer_out (inkorg_messages) plus index.
 * Bara ADD COLUMN och ADD INDEX, ingen ändring eller backfill av data. Körs av migreringssteget, aldrig av en sidvisning.
 * Idempotent. Flaggan inkorg_offer_cols_v1 blir ok först när allt finns; läsvägen använder kolumnerna bara då.
 */
function flow_ensure_inkorg_offer_cols(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_OFFER_COLS_FLAG;
    $my = $driver === 'mysql';
    $lock = 'inkorg_offer_cols';
    $locked = false;
    $prevWait = null;
    try {
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return; // en annan körning migrerar; prövas vid nästa deploy/tick
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
        }
        foreach (flow_inkorg_offer_col_defs($driver) as $table => $cols) {
            $have = flow_inkorg_table_cols_existing($pdo, $driver, $table, array_keys($cols));
            $adds = [];
            foreach ($cols as $name => $def) {
                if (!in_array($name, $have, true)) {
                    $adds[] = $name . ' ' . $def;
                }
            }
            $existing = flow_existing_index_names($pdo, $table, $driver);
            $idx = [];
            foreach ((flow_inkorg_offer_indexes()[$table] ?? []) as $index => $icols) {
                if (!in_array($index, $existing, true)) {
                    $idx[] = $index . ' (' . $icols . ')';
                }
            }
            if ($my) {
                if ($adds !== []) {
                    flow_mysql_exec_inplace($pdo, 'ALTER TABLE ' . $table . ' ADD COLUMN ' . implode(', ADD COLUMN ', $adds));
                }
                if ($idx !== []) {
                    flow_mysql_exec_inplace($pdo, 'ALTER TABLE ' . $table . ' ADD INDEX ' . implode(', ADD INDEX ', $idx));
                }
            } else {
                foreach ($adds as $add) {
                    $alter = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $add; // namn och definition ur kod
                    $pdo->exec($alter);
                }
                foreach ($idx as $one) {
                    $create = 'CREATE INDEX ' . strstr($one, ' (', true) . ' ON ' . $table . strstr($one, ' (');
                    $pdo->exec($create);
                }
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg offer cols, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_offer_cols_force_cache($pdo, false);

        return; // fallback: den gamla sökningen tills kolumnerna finns
    } finally {
        if ($prevWait !== null) {
            try {
                $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait; // heltal ur @@SESSION
                $pdo->exec($restore);
            } catch (Throwable) {
            }
        }
        if ($locked) {
            flow_db_release_lock($pdo, $lock);
        }
    }
    if (!flow_inkorg_offer_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_offer_cols_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_inkorg_offer_cols_force_cache($pdo, true);
}

const FLOW_INKORG_CLASSIFY_ERR_FLAG = 'inkorg_classify_err_v1';

const FLOW_INKORG_CLASSIFY_ERR_INDEX = 'inkorg_messages_tenant_classify_err';

/**
 * Märker meddelanden med ett icke-tomt labels.classify_error. Samma LIKE-regel som offer_cols: ingen JSON-funktion
 * (ogiltig JSON fäller inte uttrycket). Nyckeln med kolon: classify_error_at träffas inte. Tomt och null hålls utanför.
 */
function flow_inkorg_classify_err_expr(string $driver = 'sqlite'): string
{
    $cond = 'row_json LIKE \'%"classify_error":%\''
        . ' AND row_json NOT LIKE \'%"classify_error":""%\''
        . ' AND row_json NOT LIKE \'%"classify_error":null%\'';

    return $driver === 'mysql' ? 'IF(' . $cond . ', 1, 0)' : 'CASE WHEN ' . $cond . ' THEN 1 ELSE 0 END';
}

/**
 * Additiv migrering: genererad (VIRTUAL) kolumn classify_err på inkorg_messages plus index (tenant_id, classify_err,
 * updated_at) för felkön (MessageRepository::idsLikeClassifyError). Bara ADD COLUMN och ADD INDEX, ingen backfill.
 * Körs av migreringssteget, aldrig av en sidvisning. Idempotent. Flaggan blir ok först när kolumnen och indexet finns;
 * läsvägen använder dem bara då.
 */
function flow_ensure_inkorg_classify_err_cols(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_CLASSIFY_ERR_FLAG;
    $my = $driver === 'mysql';
    $lock = 'inkorg_classify_err';
    $locked = false;
    $prevWait = null;
    try {
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return; // en annan körning migrerar; prövas vid nästa deploy/tick
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
        }
        $have = flow_inkorg_table_cols_existing($pdo, $driver, 'inkorg_messages', ['classify_err']);
        $adds = in_array('classify_err', $have, true)
            ? []
            : ['classify_err ' . ($my ? 'TINYINT(1)' : 'INTEGER') . ' GENERATED ALWAYS AS (' . flow_inkorg_classify_err_expr($driver) . ') VIRTUAL'];
        $existing = flow_existing_index_names($pdo, 'inkorg_messages', $driver);
        $needIndex = !in_array(FLOW_INKORG_CLASSIFY_ERR_INDEX, $existing, true);
        if ($my) {
            if ($adds !== []) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_messages ADD COLUMN ' . $adds[0]);
            }
            if ($needIndex) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_messages ADD INDEX ' . FLOW_INKORG_CLASSIFY_ERR_INDEX . ' (tenant_id, classify_err, updated_at)');
            }
        } else {
            foreach ($adds as $add) {
                $alter = 'ALTER TABLE inkorg_messages ADD COLUMN ' . $add; // namn och definition ur kod
                $pdo->exec($alter);
            }
            if ($needIndex) {
                $pdo->exec(flow_create_index_sql($driver, FLOW_INKORG_CLASSIFY_ERR_INDEX, 'inkorg_messages (tenant_id, classify_err, updated_at)'));
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg classify_err, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_classify_err_force_cache($pdo, false);

        return; // fallback: felkön läser LIKE på row_json tills kolumnen finns
    } finally {
        if ($prevWait !== null) {
            try {
                $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait; // heltal ur @@SESSION
                $pdo->exec($restore);
            } catch (Throwable) {
            }
        }
        if ($locked) {
            flow_db_release_lock($pdo, $lock);
        }
    }
    if (!flow_inkorg_classify_err_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_classify_err_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_inkorg_classify_err_force_cache($pdo, true);
}

function flow_inkorg_classify_err_present(PDO $pdo, string $driver): bool
{
    $have = flow_inkorg_table_cols_existing($pdo, $driver, 'inkorg_messages', ['classify_err']);
    if (!in_array('classify_err', $have, true)) {
        return false;
    }

    return in_array(FLOW_INKORG_CLASSIFY_ERR_INDEX, flow_existing_index_names($pdo, 'inkorg_messages', $driver), true);
}

function flow_inkorg_classify_err_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_classify_err');
    $bag[$pdo] = $ready;
}

/** Flaggan är ok och (utanför sidvisning) kolumnen och indexet finns. Cachad per anslutning. */
function flow_inkorg_classify_err_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_classify_err');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_CLASSIFY_ERR_FLAG))
            && (!flow_schema_probe_allowed() || flow_inkorg_classify_err_present($pdo, $driver));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_classify_err_force_cache($pdo, $ready);

    return $ready;
}
