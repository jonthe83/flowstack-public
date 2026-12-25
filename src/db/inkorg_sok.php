<?php

declare(strict_types=1);

/**
 * Inkorgslistans söktext, request-tabeller och importcache.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Söktext på inkorg_list. Samma hopslagning och lower som historikSearchSql.
 * guard=true byter ogiltig JSON mot {} så en trasig rad inte fäller INSERT/SELECT.
 * Utan guard är strängen exakt den gamla instr-uttrycket.
 */
function flow_inkorg_search_text_expr(string $driver, bool $emailColumn = true, bool $guard = false): string
{
    // Samma kundfält som flow_inkorg_thread_search, så SQL-sök hittar lead, ärendeklass och namn.
    if ($driver === 'mysql') {
        $doc = $guard ? "IF(JSON_VALID(row_json), row_json, '{}')" : 'row_json';
        $mail = $emailColumn
            ? 'customer_email'
            : "LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(" . ($guard ? $doc : 'row_json') . ", '$.customer_email')), ''))";
        $j = static fn(string $path): string => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '" . $path . "')), '')";

        return "LOWER(CONCAT("
            . $j('$.search_hay') . ", ' ', " . $mail . ", ' ', "
            . $j('$.customer_name') . ", ' ', " . $j('$.list_snippet') . ", ' ', "
            . $j('$.lead_customer.name') . ", ' ', " . $j('$.lead_customer.email') . ", ' ', "
            . $j('$.case_class.customer_name') . ", ' ', " . $j('$.case_class.customer_email')
            . "))";
    }
    $doc = $guard ? "CASE WHEN json_valid(row_json) THEN row_json ELSE '{}' END" : 'row_json';
    $mail = $emailColumn
        ? 'customer_email'
        : "lower(COALESCE(json_extract(" . ($guard ? $doc : 'row_json') . ", '$.customer_email'), ''))";
    $j = static fn(string $path): string => "COALESCE(json_extract(" . $doc . ", '" . $path . "'), '')";

    return "lower("
        . $j('$.search_hay') . " || ' ' || " . $mail . " || ' ' || "
        . $j('$.customer_name') . " || ' ' || " . $j('$.list_snippet') . " || ' ' || "
        . $j('$.lead_customer.name') . " || ' ' || " . $j('$.lead_customer.email') . " || ' ' || "
        . $j('$.case_class.customer_name') . " || ' ' || " . $j('$.case_class.customer_email')
        . ")";
}

const FLOW_INKORG_SEARCH_TEXT_FLAG = 'inkorg_list_search_text_v3';

const FLOW_INKORG_SEARCH_TEXT_COL = 'search_text';

const FLOW_INKORG_SEARCH_TEXT_INDEX = 'inkorg_list_search_text_ft';

/**
 * FULLTEXT är inte samma träffar som instr().
 * Korta ord (under innodb_ft_min_token_size, standard 3), stoppord och
 * delar av ett längre ord (sol i solpanel, ä i Huvudkontor) försvinner.
 * ngram missar enbokstavssök och kan lägga till felträffar.
 * Indexet skapas därför inte. Sökningen kör instr() mot kolumnen.
 */
function flow_inkorg_search_fulltext_safe(string $driver): bool
{
    unset($driver);

    return false;
}

function flow_inkorg_search_text_cache_key(): string
{
    return 'flow_ix_search_text_v1';
}

function flow_inkorg_search_text_settled(): WeakMap
{
    static $settled = null;
    $settled ??= new WeakMap();

    return $settled;
}

function flow_inkorg_list_search_text_present(PDO $pdo, string $driver): bool
{
    try {
        if ($driver === 'mysql') {
            $stmt = $pdo->query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS"
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote('inkorg_' . 'list')
                . " AND COLUMN_NAME = 'search_text'"
            );
            $name = $stmt ? $stmt->fetchColumn() : false;

            return $name === 'search_text';
        }
        $pragma = $pdo->query('PRAGMA table_xinfo(inkorg_list)');
        if ($pragma === false) {
            $pragma = $pdo->query('PRAGMA table_info(inkorg_list)');
        }
        foreach ($pragma ? $pragma->fetchAll() : [] as $col) {
            if ((string) ($col['name'] ?? '') === 'search_text') {
                return true;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return false;
}

function flow_inkorg_list_search_text_forget(?PDO $pdo = null): void
{
    $bag = flow_pdo_cache('inkorg_search_text', $pdo === null);
    if ($pdo instanceof PDO) {
        unset($bag[$pdo]);
    }
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_search_text_cache_key(), 0, 300);
    }
}

function flow_inkorg_list_search_text_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_search_text');
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_search_text_cache_key(), $ready ? 1 : 0, 300);
    }
}

function flow_inkorg_list_search_text_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_search_text');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    if (!$refresh && function_exists('apcu_fetch')) {
        $hit = apcu_fetch(flow_inkorg_search_text_cache_key(), $ok);
        if (!empty($ok)) {
            $ready = (bool) $hit;
            $bag[$pdo] = $ready;

            return $ready;
        }
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    $flagOk = function_exists('flow_schema_flag_ok') && function_exists('flow_settings_value')
        && flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_SEARCH_TEXT_FLAG));
    if (function_exists('flow_schema_probe_allowed') && flow_schema_probe_allowed()) {
        $ready = flow_inkorg_list_search_text_present($pdo, $driver);
    } else {
        $ready = $flagOk;
    }
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_search_text_cache_key(), $ready ? 1 : 0, 300);
    }

    return $ready;
}

/**
 * Sant när search_text läser den fysiska kolumnen customer_email.
 * JSON-läget (row_json.customer_email) räknas inte: en generated column kan inte joina contacts.
 */
function flow_inkorg_search_text_uses_email_column(PDO $pdo, string $driver): bool
{
    $expr = flow_inkorg_search_text_generation_expr($pdo, $driver);
    if ($expr === '') {
        return false;
    }
    $stripped = preg_replace('/[\'"]\$\.customer_email[\'"]/', '', $expr) ?? $expr;

    return (bool) preg_match('/\bcustomer_email\b/', $stripped);
}

/** Kollation på search_text. Tom sträng när kolumnen saknas eller frågan fallerar. */
function flow_inkorg_search_text_collation(PDO $pdo, string $driver): string
{
    if ($driver !== 'mysql') {
        return '';
    }
    try {
        $stmt = $pdo->query(
            "SELECT COLLATION_NAME FROM information_schema.COLUMNS"
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote('inkorg_' . 'list')
            . " AND COLUMN_NAME = 'search_text'"
        );
        $name = $stmt ? $stmt->fetchColumn() : false;

        return is_string($name) ? strtolower($name) : '';
    } catch (Throwable) {
        return '';
    }
}

function flow_inkorg_search_text_add_column(PDO $pdo, string $driver, bool $emailColumn): void
{
    $def = flow_inkorg_search_text_expr($driver, $emailColumn, true);
    // JSON_UNQUOTE är utf8mb4_bin. Utan COLLATE ärver kolumnen tabellens
    // utf8mb4_unicode_ci och instr() viker å/ä/ö. Bin är samma jämförelse som JSON-vägen.
    $type = $driver === 'mysql' ? 'LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : 'TEXT';
    $add = 'ALTER TABLE inkorg_list ADD COLUMN ' . FLOW_INKORG_SEARCH_TEXT_COL . ' ' . $type
        . ' GENERATED ALWAYS AS (' . $def . ') VIRTUAL';
    if ($driver === 'mysql') {
        flow_mysql_exec_inplace($pdo, $add);

        return;
    }
    try {
        $pdo->exec($add);
    } catch (Throwable $e) {
        if (stripos($e->getMessage(), 'duplicate') === false) {
            throw $e;
        }
    }
}

/**
 * VIRTUAL search_text. Ingen tabellkopia. Inget FULLTEXT (semantiken skiljer).
 * Idempotent. GET-sidor hoppar över DDL. Ett fel kastas inte till anroparen.
 * Finns customer_email används den kolumnen, annars samma JSON-e-post som historikSearchSql.
 * Generated column joinar inte contacts. JSON-läge blockerar inte senare DROP av customer_email.
 * Fel kollation (inte utf8mb4_bin) droppas och läggs tillbaka INPLACE. v1=ok räcker inte.
 */
function flow_inkorg_ensure_list_search_text(PDO $pdo, string $driver): bool
{
    $settled = flow_inkorg_search_text_settled();
    if (isset($settled[$pdo])) {
        return $settled[$pdo] === true;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return flow_inkorg_list_search_text_ready($pdo, $driver);
    }
    $flag = FLOW_INKORG_SEARCH_TEXT_FLAG;
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        $ok = flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag));
        if ($ok) {
            $settled[$pdo] = true;
            flow_inkorg_list_search_text_force_cache($pdo, true);
        }

        return $ok;
    }
    $emailColumn = !function_exists('flow_copy_column_present') || flow_copy_column_present($pdo, 'inkorg_list', 'customer_email');
    try {
        $rebuild = false;
        if (flow_inkorg_list_search_text_present($pdo, $driver)) {
            if (!$emailColumn && flow_inkorg_search_text_uses_email_column($pdo, $driver)) {
                $rebuild = true;
            }
            if ($driver === 'mysql') {
                $collation = flow_inkorg_search_text_collation($pdo, $driver);
                if ($collation !== '' && $collation !== 'utf8mb4_bin') {
                    $rebuild = true;
                }
            }
        }
        if ($rebuild) {
            flow_inkorg_search_text_drop($pdo, $driver);
        }
        if (!flow_inkorg_list_search_text_present($pdo, $driver)) {
            flow_inkorg_search_text_add_column($pdo, $driver, $emailColumn);
        }
        if ($driver === 'mysql' && flow_inkorg_list_search_text_present($pdo, $driver)) {
            $collation = flow_inkorg_search_text_collation($pdo, $driver);
            if ($collation !== '' && $collation !== 'utf8mb4_bin') {
                throw new RuntimeException('search_text collation');
            }
        }
        // Anropas bara om FULLTEXT bevisats ge samma rader som instr(). Det är inte fallet.
        if ($driver === 'mysql' && flow_inkorg_search_fulltext_safe($driver)) {
            if (!in_array(FLOW_INKORG_SEARCH_TEXT_INDEX, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
                flow_mysql_exec_inplace(
                    $pdo,
                    'ALTER TABLE inkorg_list ADD FULLTEXT INDEX ' . FLOW_INKORG_SEARCH_TEXT_INDEX . ' (' . FLOW_INKORG_SEARCH_TEXT_COL . ')'
                );
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'inkorg_list search_text');
        }
        unset($e);
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_list_search_text_force_cache($pdo, false);

        return false;
    }
    if (!flow_inkorg_list_search_text_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_list_search_text_force_cache($pdo, false);

        return false;
    }
    if (!flow_settings_put($pdo, $driver, $flag, 'ok')) {
        flow_inkorg_list_search_text_force_cache($pdo, true);

        return true;
    }
    $settled[$pdo] = true;
    flow_inkorg_list_search_text_force_cache($pdo, true);

    return true;
}

/**
 * Tabeller för en ny databas eller testharnessens SQLite (aldrig produktion). Inga extra index.
 * Anropas från en sidvisning när tabellflaggan saknas.
 */
function flow_inkorg_create_request_tables(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_messages (
                id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(191) NOT NULL DEFAULT \'\',
                received_at DATETIME DEFAULT NULL,
                from_addr VARCHAR(191) NOT NULL DEFAULT \'\',
                is_note TINYINT(1) NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT NULL,
                row_json LONGTEXT NOT NULL,
                PRIMARY KEY (id),
                KEY inkorg_messages_thread_id (thread_id),
                KEY inkorg_messages_received_at (received_at),
                KEY inkorg_messages_from_addr (from_addr),
                KEY inkorg_messages_is_note (is_note)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_threads (
                id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT \'open\',
                updated_at DATETIME DEFAULT NULL,
                row_json LONGTEXT NOT NULL,
                PRIMARY KEY (id),
                KEY inkorg_threads_status (status),
                KEY inkorg_threads_updated_at (updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_list (
                id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                company VARCHAR(32) NOT NULL DEFAULT \'\',
                customer_email VARCHAR(191) NOT NULL DEFAULT \'\',
                list_at VARCHAR(40) NOT NULL DEFAULT \'\',
                list_status VARCHAR(32) NOT NULL DEFAULT \'\',
                contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
                row_json LONGTEXT NOT NULL,
                PRIMARY KEY (id),
                KEY inkorg_list_company_at (company, list_at),
                KEY inkorg_list_customer (customer_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_count_cache (
                cache_key VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                stored_at INT NOT NULL DEFAULT 0,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (cache_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inkorg_messages (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            received_at TEXT,
            from_addr TEXT NOT NULL DEFAULT \'\',
            is_note INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT,
            row_json TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inkorg_threads (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'open\',
            updated_at TEXT,
            row_json TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inkorg_list (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            company TEXT NOT NULL DEFAULT \'\',
            customer_email TEXT NOT NULL DEFAULT \'\',
            list_at TEXT NOT NULL DEFAULT \'\',
            list_status TEXT NOT NULL DEFAULT \'\',
            contact_id TEXT NOT NULL DEFAULT \'\',
            row_json TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inkorg_count_cache (
            cache_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            stored_at INTEGER NOT NULL DEFAULT 0,
            payload TEXT NOT NULL
        )'
    );
}

/** Sant när varje del har ok, inte fail:. */
function flow_inkorg_ddl_parts_ok(PDO $pdo, string $driver): bool
{
    foreach ([
        'inkorg_schema_v2',
        'inkorg_list_status_v1',
        'inkorg_list_contact_v1',
        'inkorg_list_contact_v2',
        'inkorg_messages_updated_at_v1',
        'inkorg_import_cache_v1',
        'inkorg_open_indexes_v1',
        'hs_import_ddl_v1',
    ] as $key) {
        if (!flow_schema_flag_ok(flow_settings_value($pdo, $driver, $key))) {
            return false;
        }
    }

    return true;
}

/**
 * Filial-importens lista. Ingen JSON-fil.
 * Flaggan inkorg_import_cache_v1 hoppar över DDL på senare anrop.
 */
function flow_inkorg_ensure_import_cache(PDO $pdo, string $driver): void
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    $flag = 'inkorg_import_cache_v1';
    if (flow_settings_value($pdo, $driver, $flag) === 'ok') {
        $settled[$pdo] = true;

        return;
    }
    $GLOBALS['_FLOW_INKORG_IMPORT_CACHE_DDL'] = (int) ($GLOBALS['_FLOW_INKORG_IMPORT_CACHE_DDL'] ?? 0) + 1;
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_import_cache (
                cache_key VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (cache_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_import_cache (
                cache_key TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                payload TEXT NOT NULL
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['inkorg_import_cache']);
    if (!flow_settings_put($pdo, $driver, $flag, 'ok')) {
        return;
    }
    $settled[$pdo] = true;
}
