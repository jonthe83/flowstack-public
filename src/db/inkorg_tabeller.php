<?php

declare(strict_types=1);

/**
 * Inkorgens tabeller och index.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Inkorg meddelanden, anteckningar och trådar. Idempotent. schema/ deployas inte. */
function flow_ensure_inkorg_tables(PDO $pdo, string $driver): void
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    // Flaggorna som konstruktorn och listvägen läser ändå: en fråga i stället för en per nyckel.
    flow_settings_prefetch($pdo, $driver, [
        'inkorg_schema_v2', 'inkorg_list_status_v1', 'inkorg_list_contact_v2', 'inkorg_messages_updated_at_v1',
        'inkorg_import_cache_v1', 'inkorg_open_indexes_v1', 'hs_import_ddl_v1', 'hs_import_tables_v1',
        FLOW_INKORG_JSON_COLS_FLAG, FLOW_INKORG_GEN_COLS_FLAG,
    ]);
    // Delarna har egna flaggor. inkorg_ddl_v3 blir ok bara när alla är ok.
    // En sidvisning skapar tabellerna om de saknas, men inte index eller påfyllnad.
    $page = flow_schema_request_skips_ddl();
    $flag = 'inkorg_schema_v2';
    $schemaOk = flow_settings_value($pdo, $driver, $flag) === 'ok';
    $tablesOk = $schemaOk || flow_settings_value($pdo, $driver, 'inkorg_tables_v1') === 'ok';
    if (!$schemaOk && $page) {
        if (!$tablesOk) {
            flow_inkorg_create_request_tables($pdo, $driver);
            flow_settings_put($pdo, $driver, 'inkorg_tables_v1', 'ok');
        }
    } elseif (!$schemaOk) {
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
                KEY inkorg_list_customer (customer_email),
                KEY inkorg_list_contact (contact_id)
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
    } else {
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
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_messages_thread_id ON inkorg_messages (thread_id)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_messages_received_at ON inkorg_messages (received_at)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_messages_from_addr ON inkorg_messages (from_addr)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_messages_is_note ON inkorg_messages (is_note)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_threads_status ON inkorg_threads (status)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_threads_updated_at ON inkorg_threads (updated_at)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_messages_thread_received ON inkorg_messages (thread_id, received_at)');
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
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_list_company_at ON inkorg_list (company, list_at)');
        if (flow_copy_column_present($pdo, 'inkorg_list', 'customer_email')) {
            flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_list_customer ON inkorg_list (customer_email)');
        }
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inkorg_list_company_status_at ON inkorg_list (company, list_status, list_at)');
    }
    flow_ensure_table_columns($pdo, 'inkorg_messages', [
        'thread_id' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'received_at' => $driver === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT',
        'from_addr' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'is_note' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
        'updated_at' => $driver === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT',
        'row_json' => $driver === 'mysql' ? 'LONGTEXT NOT NULL' : 'TEXT NOT NULL',
    ], $driver);
    foreach ([
        'inkorg_messages_thread_id' => 'CREATE INDEX inkorg_messages_thread_id ON inkorg_messages (thread_id)',
        'inkorg_messages_received_at' => 'CREATE INDEX inkorg_messages_received_at ON inkorg_messages (received_at)',
        'inkorg_messages_from_addr' => 'CREATE INDEX inkorg_messages_from_addr ON inkorg_messages (from_addr)',
        'inkorg_messages_is_note' => 'CREATE INDEX inkorg_messages_is_note ON inkorg_messages (is_note)',
        'inkorg_threads_status' => 'CREATE INDEX inkorg_threads_status ON inkorg_threads (status)',
        'inkorg_threads_updated_at' => 'CREATE INDEX inkorg_threads_updated_at ON inkorg_threads (updated_at)',
        'inkorg_messages_thread_received' => 'CREATE INDEX inkorg_messages_thread_received ON inkorg_messages (thread_id, received_at)',
        'inkorg_list_company_at' => 'CREATE INDEX inkorg_list_company_at ON inkorg_list (company, list_at)',
        'inkorg_list_customer' => 'CREATE INDEX inkorg_list_customer ON inkorg_list (customer_email)',
        'inkorg_list_company_status_at' => 'CREATE INDEX inkorg_list_company_status_at ON inkorg_list (company, list_status, list_at)',
    ] as $name => $sql) {
        $table = 'inkorg_messages';
        if (str_starts_with($name, 'inkorg_threads')) {
            $table = 'inkorg_threads';
        } elseif (str_starts_with($name, 'inkorg_list')) {
            $table = 'inkorg_list';
        }
        if ($name === 'inkorg_list_customer' && !flow_copy_column_present($pdo, 'inkorg_list', 'customer_email')) {
            // contacts.drop_customer_fields tog bort kolumnen. Indexet kommer tillbaka med undo.
            continue;
        }
        if (!in_array($name, flow_existing_index_names($pdo, $table, $driver), true)) {
            flow_list_index_create($pdo, $sql);
        }
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['inkorg_messages', 'inkorg_threads', 'inkorg_list', 'inkorg_count_cache']);
    flow_settings_put($pdo, $driver, 'inkorg_tables_v1', 'ok');
    flow_settings_put($pdo, $driver, $flag, 'ok');
    }
    flow_inkorg_ensure_list_status($pdo, $driver);
    flow_inkorg_ensure_list_contact($pdo, $driver);
    // Kökolumner och söktext skapas när flaggan är på och inkorgen öppnas.
    // Ett allmänt migrate (kontakter, syntetisk data) ska inte lägga till dem.
    flow_inkorg_ensure_messages_updated_at($pdo, $driver);
    flow_inkorg_ensure_import_cache($pdo, $driver);
    flow_inkorg_ensure_open_indexes($pdo, $driver);
    flow_inkorg_ensure_hs_list_page($pdo);
    if (!$page && flow_inkorg_ddl_parts_ok($pdo, $driver)) {
        flow_settings_put($pdo, $driver, 'inkorg_ddl_v3', 'ok');
    }
    $settled[$pdo] = true;
}

/**
 * Index för att öppna ett ärende. received_at är meddelandets datum.
 * id på tråden är primärnyckel. Flaggan inkorg_open_indexes_v1 hoppar över
 * SHOW INDEX och CREATE när indexen redan är försökta. MySQL får CREATE INDEX
 * utan IF NOT EXISTS.
 *
 * @return bool false när ett index inte gick att skapa
 */
function flow_inkorg_ensure_open_indexes(PDO $pdo, string $driver): bool
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return false;
    }
    $flag = 'inkorg_open_indexes_v1';
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        return flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag));
    }
    $wanted = [
        'inkorg_messages_thread_id' => ['inkorg_messages', 'thread_id'],
        'inkorg_messages_thread_date' => ['inkorg_messages', 'thread_id, received_at'],
        'inkorg_threads_status' => ['inkorg_threads', 'status'],
        'inkorg_threads_status_at' => ['inkorg_threads', 'status, updated_at'],
        'inkorg_threads_id_status' => ['inkorg_threads', 'id, status'],
    ];
    $failed = [];
    $byTable = [];
    foreach ($wanted as $name => [$table, $cols]) {
        if (!isset($byTable[$table])) {
            try {
                $byTable[$table] = flow_existing_index_names($pdo, $table, $driver);
            } catch (Throwable) {
                return false;
            }
        }
        if (in_array($name, $byTable[$table], true)) {
            continue;
        }
        try {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, $table . ' (' . $cols . ')'));
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') !== false || stripos($message, 'already exists') !== false) {
                continue;
            }
            $failed[] = $name . ': ' . $message;
        }
    }
    if ($failed === []) {
        flow_settings_put($pdo, $driver, $flag, 'ok');

        return true;
    }
    $note = implode('; ', $failed);
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . $note);
    }
    flow_settings_put($pdo, $driver, $flag, 'fail:' . $note);

    return false;
}

/**
 * Revisionen är COUNT och MAX(updated_at), och för mejl också MAX(received_at),
 * filtrerat på tenant_id. Indexen skapas av tick och CLI, aldrig av en sidvisning.
 *
 * @return bool false när ett index inte gick att skapa eller anropet inte får skapa
 */
function flow_inkorg_ensure_revision_indexes(PDO $pdo, string $driver): bool
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return false;
    }
    if (!flow_pdo_schema_on_request() || flow_schema_request_skips_ddl()) {
        return false;
    }
    $flag = 'inkorg_revision_indexes_v1';
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        return flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag));
    }
    $wanted = [
        'inkorg_messages_tenant_updated' => ['inkorg_messages', 'tenant_id, updated_at, received_at'],
        'inkorg_threads_tenant_updated' => ['inkorg_threads', 'tenant_id, updated_at'],
    ];
    $failed = [];
    $byTable = [];
    foreach ($wanted as $name => [$table, $cols]) {
        if (!isset($byTable[$table])) {
            try {
                $byTable[$table] = flow_existing_index_names($pdo, $table, $driver);
            } catch (Throwable) {
                return false;
            }
        }
        if (in_array($name, $byTable[$table], true)) {
            continue;
        }
        try {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, $table . ' (' . $cols . ')'));
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') !== false || stripos($message, 'already exists') !== false) {
                continue;
            }
            $failed[] = $name . ': ' . $message;
        }
    }
    if ($failed === []) {
        flow_settings_put($pdo, $driver, $flag, 'ok');

        return true;
    }
    $note = implode('; ', $failed);
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . $note);
    }
    flow_settings_put($pdo, $driver, $flag, 'fail:' . $note);

    return false;
}

/** Help Scout-listans sidindex. Samma väg som övriga inkorgsindex när schemaflaggan redan är satt. */
function flow_inkorg_ensure_hs_list_page(PDO $pdo): void
{
    $path = dirname(__DIR__) . '/hs_import_store.php';
    if (is_file($path)) {
        require_once $path;
    }
    if (function_exists('flow_hs_import_store_ensure')) {
        flow_hs_import_store_ensure($pdo);
    }
    if (function_exists('flow_hs_import_ensure_list_page')) {
        flow_hs_import_ensure_list_page($pdo);
    }
}
