<?php

declare(strict_types=1);

/**
 * Kontakternas tabeller, e-post, datajobb och ångertabeller.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * contacts_stamp när contacts_schema_v1 redan är ok.
 * Bara det indexet: övriga deklarerade index hör till installationen.
 * En sidvisning skapar det inte. Tick och CLI gör det, en gång per anslutning.
 */
function flow_contacts_ensure_declared_indexes(PDO $pdo, string $driver): void
{
    if (!flow_pdo_schema_on_request()) {
        return;
    }
    $done = flow_pdo_cache('contacts_declared_indexes');
    if (isset($done[$pdo])) {
        return;
    }
    $done[$pdo] = true;
    try {
        flow_contacts_repo($pdo)->ensureDeclaredIndexes($driver, ['contacts_stamp']);
    } catch (Throwable $e) {
        error_log('contacts_stamp kunde inte skapas: ' . substr($e->getMessage(), 0, 200));
    }
}

/** Omsättning per kund och bolag (#445): skapar contact_omsattning_t och kopierar additivt från gamla tabellen. Idempotent. */
function flow_ensure_contact_omsattning_t(PDO $pdo, string $driver): void
{
    flow_contacts_repo($pdo)->ensureOmsattning($driver);
}

/** Journal för engångsverktyget omsattning.import (additiv, tenant_id först i nyckeln). Levereras via migreringen, inte vid körning. Idempotent. */
function flow_ensure_omsattning_import_journal(PDO $pdo, string $driver): void
{
    $mysql = $driver === 'mysql';
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS omsattning_import_journal ('
        . 'tenant_id ' . ($mysql ? 'INT' : 'INTEGER') . ' NOT NULL, '
        . 'run_id ' . ($mysql ? 'VARCHAR(40)' : 'TEXT') . ' NOT NULL, '
        . 'kind ' . ($mysql ? 'VARCHAR(8)' : 'TEXT') . ' NOT NULL, '
        . 'company ' . ($mysql ? 'VARCHAR(16)' : 'TEXT') . ' NOT NULL, '
        . 'document_number ' . ($mysql ? 'VARCHAR(32)' : 'TEXT') . ' NOT NULL, '
        . 'old_contact_id ' . ($mysql ? 'VARCHAR(32)' : 'TEXT') . " NOT NULL DEFAULT '', "
        . 'old_matched_by ' . ($mysql ? 'VARCHAR(24)' : 'TEXT') . " NOT NULL DEFAULT '', "
        . 'created_at ' . ($mysql ? 'DATETIME' : 'TEXT') . ' NOT NULL, '
        . 'PRIMARY KEY (tenant_id, run_id, company, document_number)'
        . ')' . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '')
    );
}

/** Kundisolation: skapar customers_t (nyckel (tenant_id, name)) och kopierar additivt från gamla customers. Idempotent. */
function flow_ensure_customers_t(PDO $pdo, string $driver): void
{
    (new CustomerRepository($pdo))->ensureCustomersT();
}

/** Söktabellen search_doc (additiv, kund + bolag i nyckeln). Skapar bara tabellen och indexen; backfill körs separat (flow_search_doc_backfill). Idempotent. */
function flow_ensure_search_doc(PDO $pdo, string $driver): void
{
    require_once dirname(__DIR__) . '/search/SearchDocRepository.php';
    SearchDocRepository::on($pdo)->ensure();
}

/** Kontakter och inkorgens contacts.json. Idempotent. schema/ deployas inte. */
function flow_ensure_contacts_tables(PDO $pdo, string $driver): void
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        flow_ensure_contact_emails($pdo, $driver);
        flow_ensure_contact_secondary_columns($pdo, $driver);
        flow_contacts_ensure_declared_indexes($pdo, $driver);

        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    // GET/HEAD-sidvisning kör inget schemaarbete. Ingen settings-läsning och ingen settled-markering,
    // så att tick, migrate, CLI och POST kan installera schemat på samma PDO senare.
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return;
    }
    $schemaFlag = 'contacts_schema_v1';
    if (flow_settings_value($pdo, $driver, $schemaFlag) === 'ok') {
        $settled[$pdo] = true;
        flow_ensure_contact_emails($pdo, $driver);
        flow_ensure_contact_secondary_columns($pdo, $driver);
        flow_contacts_ensure_declared_indexes($pdo, $driver);

        return;
    }
    flow_contacts_repo($pdo)->installCoreTables($driver);
    flow_ensure_table_columns($pdo, 'contacts', [
        'street_key' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'postal_code' => $driver === 'mysql' ? 'VARCHAR(16) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'owner_email' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'owner_phone' => $driver === 'mysql' ? 'VARCHAR(32) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'owner_name_fold' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'email2' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'email3' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'company' => $driver === 'mysql' ? 'VARCHAR(32) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'city_fold' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'sort_key' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'sort_city' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'list_ready' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
        'row_json' => $driver === 'mysql' ? 'LONGTEXT NOT NULL' : 'TEXT NOT NULL',
        'created_at' => $driver === 'mysql' ? 'DATETIME NOT NULL' : 'TEXT NOT NULL',
        'updated_at' => $driver === 'mysql' ? 'DATETIME NOT NULL' : 'TEXT NOT NULL',
    ], $driver);
    flow_ensure_table_columns($pdo, 'inkorg_contacts', [
        'email' => $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'mobile' => $driver === 'mysql' ? 'VARCHAR(32) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'',
        'row_json' => $driver === 'mysql' ? 'LONGTEXT NOT NULL' : 'TEXT NOT NULL',
        'updated_at' => $driver === 'mysql' ? 'DATETIME NOT NULL' : 'TEXT NOT NULL',
    ], $driver);
    flow_contacts_repo($pdo)->ensureDeclaredIndexes($driver);
    flow_pdo_cache('contacts_declared_indexes')[$pdo] = true;
    flow_ensure_contact_conflict_undo($pdo, $driver);
    flow_ensure_contacts_deleted($pdo, $driver);
    flow_ensure_contacts_sole_undo($pdo, $driver);
    flow_contact_emails_create_table($pdo, $driver);
    if (!flow_settings_put($pdo, $driver, $schemaFlag, 'ok')) {
        return;
    }
    $settled[$pdo] = true;
    flow_ensure_contact_emails($pdo, $driver);
    flow_ensure_contact_secondary_columns($pdo, $driver);
}

/**
 * email2 och email3 på contacts. Idempotent: kolumnen läggs bara om den saknas.
 * Tom sträng är tillåten. Indexen används av inkorgsmatchningen.
 */
function flow_ensure_contact_secondary_columns(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return;
    }
    $done = flow_pdo_cache('contact_secondary_columns');
    if (isset($done[$pdo])) {
        return;
    }
    if (!flow_contacts_repo($pdo)->probeTable('contacts')) {
        return;
    }
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    $type = $driver === 'mysql' ? 'VARCHAR(191) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'';
    try {
        flow_ensure_table_columns($pdo, 'contacts', [
            'email2' => $type,
            'email3' => $type,
        ], $driver);
    } catch (Throwable) {
        return;
    }
    $GLOBALS['_FLOW_CONTACT_SECONDARY_GEN'] = (int) ($GLOBALS['_FLOW_CONTACT_SECONDARY_GEN'] ?? 0) + 1;
    try {
        $have = flow_existing_index_names($pdo, 'contacts', $driver);
    } catch (Throwable) {
        $done[$pdo] = true;

        return;
    }
    foreach (ContactRepository::secondaryIndexSpecs() as $name => $on) {
        if (in_array($name, $have, true)) {
            continue;
        }
        try {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, $on));
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') === false && stripos($message, 'already exists') === false) {
                continue;
            }
        }
    }
    $done[$pdo] = true;
}

/**
 * Prefixindex för kontaktsök på telefon och e-post.
 * Tick och migrate skapar dem. En sidvisning gör inget, även när flaggan saknas.
 * MySQL får vänsterprefix utan IF NOT EXISTS. SQLite indexerar hela kolumnen.
 */
function flow_ensure_contact_search_prefix(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $flag = 'contacts_search_prefix_v1';
    if (flow_schema_ddl_blocked($pdo, $driver, $flag)) {
        return;
    }
    $specs = ContactRepository::searchPrefixSpecs($driver);
    try {
        $have = flow_existing_index_names($pdo, 'contacts', $driver);
    } catch (Throwable) {
        return;
    }
    $failed = [];
    foreach ($specs as $name => $on) {
        if (in_array($name, $have, true)) {
            continue;
        }
        $column = $name === 'contacts_email_prefix' ? 'owner_email' : 'owner_phone';
        if (!flow_index_column_ok($pdo, 'contacts', $column, $driver)) {
            $failed[] = $name;
            continue;
        }
        try {
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, $on));
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') !== false || stripos($message, 'already exists') !== false) {
                continue;
            }
            $failed[] = $name;
        }
    }
    if ($failed !== []) {
        flow_settings_put($pdo, $driver, $flag, 'fail:' . implode(',', $failed));
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . implode(',', $failed), [
                'level' => 'info',
                'dedupe_seconds' => 3600,
                'skip_request' => true,
            ]);
        }

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
}

/**
 * Tabellen skapas av tick och migrate, även när contacts_schema_v1 redan är ok.
 * Ett kontorsklick och en POST skapar den inte.
 */
function flow_contact_emails_ddl_allowed(): bool
{
    // _FLOW_MIGRATE_RUNS ligger kvar på arbetaren efter första migrationen.
    // Bara tick och själva migreringsanropet får skapa tabellen.
    return !empty($GLOBALS['_FLOW_TICK'])
        || !empty($GLOBALS['_FLOW_SCHEMA_DDL'])
        || !empty($GLOBALS['_FLOW_SCHEMA_MIGRATING']);
}

function flow_contact_emails_create_table(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_contacts_repo($pdo)->createContactEmailsTable($driver);
    flow_contact_emails_table_exists($pdo, true);
    // KOM-34: tabellen kan ha den gamla nyckeln och det globala indexet; ett misslyckat byte prövas igen vid nästa skrivande anrop.
    flow_ensure_tenant_indexes($pdo, $driver, ['contact_emails']);
}

/** Sant när tabellen går att läsa. Skapar den inte. En träff gäller anropet. */
function flow_contact_emails_table_exists(PDO $pdo, ?bool $known = null): bool
{
    $seen = flow_pdo_cache('contact_emails_exists');
    $stamp = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '1');
    if ($known !== null) {
        $seen[$pdo] = ['stamp' => $stamp, 'ok' => $known];

        return $known;
    }
    if (isset($seen[$pdo]) && (string) ($seen[$pdo]['stamp'] ?? '') === $stamp) {
        return !empty($seen[$pdo]['ok']);
    }
    $ok = flow_contacts_repo($pdo)->probeTable('contact_emails');
    $seen[$pdo] = ['stamp' => $stamp, 'ok' => $ok];

    return $ok;
}

/**
 * Adressindex för klassningen. 400 kontakter per anrop, med cursor i settings,
 * så ett avbrutet anrop fortsätter. GET_LOCK och hoppa över om låset är taget.
 * Saknas tabellen fylls inget. Tick och migrate skapar den först.
 */
function flow_ensure_contact_emails(PDO $pdo, string $driver): void
{
    if (flow_contact_emails_ddl_allowed()) {
        try {
            flow_contact_emails_create_table($pdo, $driver);
        } catch (Throwable) {
            return;
        }
    }
    // Fyllningen skriver (DELETE + INSERT för 400 kontakter). En sidvisning (GET) läser bara; tick och migrate fyller.
    if (flow_request_is_web_view()) {
        return;
    }
    $ran = flow_pdo_cache('contact_emails_ran');
    $stamp = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '1');
    if (($ran[$pdo] ?? '') === $stamp) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if (flow_settings_value($pdo, $driver, 'contact_emails_v1') === 'ok') {
        $ran[$pdo] = $stamp;

        return;
    }
    if (!flow_contact_emails_table_exists($pdo)) {
        $ran[$pdo] = $stamp;

        return;
    }
    if (!function_exists('flow_contact_email_list')) {
        return;
    }
    if (!flow_db_get_lock($pdo, 'flow_contact_emails')) {
        $ran[$pdo] = $stamp;

        return;
    }
    $ran[$pdo] = $stamp;
    try {
        $cursor = (string) (flow_settings_value($pdo, $driver, 'contact_emails_cursor') ?? '');
        $rows = flow_contacts_repo($pdo)->selectIdRowJsonAfter($cursor, 400);
        flow_pdo_transaction($pdo, static function () use ($pdo, $driver, $rows, $cursor): void {
            $repo = flow_contacts_repo($pdo);
            $last = $cursor;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $decoded = json_decode((string) ($row['row_json'] ?? ''), true);
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $last = $id;
                if (!is_array($decoded)) {
                    continue;
                }
                $repo->deleteWhere('contact_emails', 'contact_id = ?', [$id]);
                foreach (flow_contact_email_list($decoded) as $email) {
                    $repo->insertEmailLink(mb_substr($email, 0, 191), $id);
                }
            }
            if (!flow_settings_put($pdo, $driver, 'contact_emails_cursor', $last)) {
                throw new RuntimeException('contact_emails cursor');
            }
            if (count($rows) < 400 && !flow_settings_put($pdo, $driver, 'contact_emails_v1', 'ok')) {
                throw new RuntimeException('contact_emails flag');
            }
        });
        if ($rows !== [] && function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    } catch (Throwable) {
    } finally {
        flow_db_release_lock($pdo, 'flow_contact_emails');
    }
}

/** Bakgrundsjobb för data.migrate_all och kontakter.conflicts. */
function flow_ensure_data_jobs(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS data_jobs (
                job_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                job_type VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL,
                progress_json LONGTEXT NOT NULL,
                state_json LONGTEXT NOT NULL,
                result_json LONGTEXT NULL,
                payload_json LONGTEXT NOT NULL,
                heartbeat_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (job_id),
                KEY data_jobs_type_status (job_type, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS data_job_locks (
                job_type VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                job_id VARCHAR(64) NOT NULL,
                heartbeat_at DATETIME NOT NULL,
                PRIMARY KEY (job_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, 'mysql', ['data_jobs', 'data_job_locks']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS data_jobs (
            job_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            job_type TEXT NOT NULL,
            status TEXT NOT NULL,
            progress_json TEXT NOT NULL,
            state_json TEXT NOT NULL,
            result_json TEXT,
            payload_json TEXT NOT NULL,
            heartbeat_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS data_job_locks (
            job_type TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            job_id TEXT NOT NULL,
            heartbeat_at TEXT NOT NULL
        )'
    );
    flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS data_jobs_type_status ON data_jobs (job_type, status)');
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['data_jobs', 'data_job_locks']);
}

/** Före- och eftervärden för kontakter.conflicts. Idempotent. */
function flow_ensure_contact_conflict_undo(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_conflict_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                batch_id VARCHAR(32) NOT NULL,
                seq INT NOT NULL,
                kind VARCHAR(16) NOT NULL,
                entity VARCHAR(16) NOT NULL,
                entity_id VARCHAR(64) NOT NULL,
                before_json LONGTEXT NOT NULL,
                after_json LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY contact_conflict_undo_batch (batch_id, seq)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS contact_conflict_undo (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            batch_id TEXT NOT NULL,
            seq INTEGER NOT NULL,
            kind TEXT NOT NULL,
            entity TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            before_json TEXT NOT NULL,
            after_json TEXT NOT NULL,
            created_at TEXT NOT NULL,
            undone INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS contact_conflict_undo_batch ON contact_conflict_undo (batch_id, seq)');
}

/**
 * Arkiv för raderade kontakter (mjuk radering). Hela raden (row_json, med personnummer som den ligger sparad) och
 * e-postadresserna finns kvar med deleted_at och deleted_by. Ångra nollställer deleted_at. Raderas aldrig. Idempotent.
 */
function flow_ensure_contacts_deleted(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts_deleted (
                tenant_id INT NOT NULL,
                id VARCHAR(191) NOT NULL,
                row_json LONGTEXT NOT NULL,
                emails_json TEXT NULL,
                deleted_at DATETIME NULL DEFAULT NULL,
                deleted_by VARCHAR(191) NOT NULL DEFAULT \'\',
                reason VARCHAR(32) NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS contacts_deleted (
            tenant_id INTEGER NOT NULL,
            id TEXT NOT NULL,
            row_json TEXT NOT NULL,
            emails_json TEXT,
            deleted_at TEXT,
            deleted_by TEXT NOT NULL DEFAULT \'\',
            reason TEXT NOT NULL DEFAULT \'\',
            PRIMARY KEY (tenant_id, id)
        )'
    );
}

/** Före-bild, länkändringar, skapade kontakter och fastighetsändringar. MySQL och sqlite. */
function flow_ensure_contacts_sole_undo(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts_sole_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                batch_id VARCHAR(32) NOT NULL,
                seq INT NOT NULL,
                kind VARCHAR(16) NOT NULL,
                entity VARCHAR(16) NOT NULL,
                entity_id VARCHAR(64) NOT NULL,
                before_json LONGTEXT NOT NULL,
                after_json LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY contacts_sole_undo_batch (batch_id, seq)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS contacts_sole_undo (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            batch_id TEXT NOT NULL,
            seq INTEGER NOT NULL,
            kind TEXT NOT NULL,
            entity TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            before_json TEXT NOT NULL,
            after_json TEXT NOT NULL,
            created_at TEXT NOT NULL,
            undone INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS contacts_sole_undo_batch ON contacts_sole_undo (batch_id, seq)');
}

/**
 * Ångring av omhämtad fastighetsinfo. Tabellerna skapas en gång.
 * Flaggan fastighet_undo_schema_v1 hoppar över DDL på senare anrop.
 * order_json är samma fält som ordern redan har, inklusive personnummer.
 */
function flow_ensure_fastighet_undo(PDO $pdo, string $driver): void
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $flag = 'fastighet_undo_schema_v1';
    if (flow_settings_value($pdo, $driver, $flag) === 'ok') {
        $settled[$pdo] = true;

        return;
    }
    $GLOBALS['_FLOW_FASTIGHET_UNDO_DDL'] = (int) ($GLOBALS['_FLOW_FASTIGHET_UNDO_DDL'] ?? 0) + 1;
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS fastighet_undo (
                batch_id VARCHAR(32) NOT NULL,
                tenant_id INT NOT NULL,
                order_id INT NOT NULL,
                contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
                order_json LONGTEXT NOT NULL,
                contact_json LONGTEXT NULL,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (batch_id),
                KEY fastighet_undo_order (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS fastighet_refresh_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                event VARCHAR(16) NOT NULL,
                order_id INT NOT NULL,
                batch_id VARCHAR(32) NOT NULL,
                fields VARCHAR(255) NOT NULL,
                PRIMARY KEY (id),
                KEY fastighet_refresh_log_batch (batch_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS fastighet_undo (
                batch_id TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                order_id INTEGER NOT NULL,
                contact_id TEXT NOT NULL DEFAULT \'\',
                order_json TEXT NOT NULL,
                contact_json TEXT,
                undone INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS fastighet_refresh_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                event TEXT NOT NULL,
                order_id INTEGER NOT NULL,
                batch_id TEXT NOT NULL,
                fields TEXT NOT NULL
            )'
        );
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS fastighet_undo_order ON fastighet_undo (order_id)');
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS fastighet_refresh_log_batch ON fastighet_refresh_log (batch_id)');
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['fastighet_undo', 'fastighet_refresh_log']); // fas 4: tabellerna kan skapas efter migreringen
    if (!flow_settings_put($pdo, $driver, $flag, 'ok')) {
        return;
    }
    $settled[$pdo] = true;
}

/** Ångerlogg för inbox.link_contacts. En rad per ändring. Idempotent. */
function flow_ensure_inbox_link_undo_table(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_link_contacts_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                undo_id VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                tbl VARCHAR(64) NOT NULL,
                old_contact_id VARCHAR(191) NOT NULL DEFAULT \'\',
                new_contact_id VARCHAR(191) NOT NULL DEFAULT \'\',
                action VARCHAR(16) NOT NULL DEFAULT \'link\',
                old_value TEXT NULL,
                undone_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                KEY inbox_link_contacts_undo_undo_id (undo_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_inbox_link_undo_columns($pdo, 'mysql');

        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_link_contacts_undo']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_link_contacts_undo (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            undo_id TEXT NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL,
            tbl TEXT NOT NULL,
            old_contact_id TEXT NOT NULL DEFAULT \'\',
            new_contact_id TEXT NOT NULL DEFAULT \'\',
            action TEXT NOT NULL DEFAULT \'link\',
            old_value TEXT,
            undone_at TEXT
        )'
    );
    flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS inbox_link_contacts_undo_undo_id ON inbox_link_contacts_undo (undo_id)');
    flow_ensure_inbox_link_undo_columns($pdo, 'sqlite');
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_link_contacts_undo']);
}

/** Avfärdade dubblettförslag (kärnkunder, IKK C3). Nyckel: tenant + fingeravtryck av paret. Bara additiv; inget raderas. Idempotent. */
function flow_ensure_contact_dedupe_dismissed_table(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_dedupe_dismissed (
                tenant_id INT NOT NULL,
                fingerprint CHAR(64) NOT NULL,
                ids_key VARCHAR(191) NOT NULL,
                dismissed_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, fingerprint)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_dedupe_dismissed (
                tenant_id INTEGER NOT NULL,
                fingerprint TEXT NOT NULL,
                ids_key TEXT NOT NULL,
                dismissed_by TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, fingerprint)
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['contact_dedupe_dismissed']);
}

/** Daterade anteckningar på kontaktkortet (kö punkt 5). Tenant och kontakt i nyckeln, ingen FK (arkiverade kontakter behåller sina anteckningar). Bara additiv. Idempotent. */
function flow_ensure_contact_notes_table(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_notes (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                contact_id VARCHAR(64) NOT NULL,
                author_name VARCHAR(191) NOT NULL DEFAULT \'\',
                author_email VARCHAR(191) NOT NULL DEFAULT \'\',
                body TEXT NOT NULL,
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                contact_id TEXT NOT NULL,
                author_name TEXT NOT NULL DEFAULT \'\',
                author_email TEXT NOT NULL DEFAULT \'\',
                body TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['contact_notes']);
}

/**
 * action och old_value på befintliga inbox_link_contacts_undo. Idempotent.
 * action är link, create eller fill_name. old_value används av fill_name.
 */
function flow_ensure_inbox_link_undo_columns(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    $wanted = $driver === 'mysql'
        ? [
            'action' => "VARCHAR(16) NOT NULL DEFAULT 'link'",
            'old_value' => 'TEXT NULL',
        ]
        : [
            'action' => "TEXT NOT NULL DEFAULT 'link'",
            'old_value' => 'TEXT',
        ];
    flow_ensure_table_columns($pdo, 'inbox_link_contacts_undo', $wanted, $driver);
}

/**
 * inkorg_views: filter och priority på äldre tabeller. Tidigare ALTER i kroken inkorg_views.sql_resync, nu här (migreringen).
 * Hoppar över när tabellen saknas. Additiv och idempotent.
 */
function flow_ensure_inkorg_views_columns(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    $wanted = $driver === 'mysql'
        ? ['filter' => 'LONGTEXT NULL', 'priority' => 'INT NOT NULL DEFAULT 0']
        : ['filter' => "TEXT NOT NULL DEFAULT ''", 'priority' => 'INTEGER NOT NULL DEFAULT 0'];
    foreach (['inkorg_views', 'inkorg_views_t'] as $table) {
        if (flow_tenant_table_exists($pdo, $driver, $table)) {
            flow_ensure_table_columns($pdo, $table, $wanted, $driver, true);
        }
    }
}

/**
 * Ångerdata för länkkrokarna (contacts.inbox_strip, data.inkorg_contact_create, contacts.link_by_email), tidigare JSON-filer
 * i en delad katalog utan kund. inbox_undo_data: en rad per ångerpost och kund. inbox_undo_contact: vilka kontakter posten rör.
 * Bara additivt. Idempotent.
 */
function flow_ensure_inbox_undo_store(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_undo_data (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                kind VARCHAR(32) NOT NULL,
                undo_id VARCHAR(64) NOT NULL,
                payload LONGTEXT NOT NULL,
                created_at INT NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY inbox_undo_data_key (tenant_id, kind, undo_id),
                KEY inbox_undo_data_created (kind, created_at)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_undo_contact (
                tenant_id INT NOT NULL,
                kind VARCHAR(32) NOT NULL,
                undo_id VARCHAR(64) NOT NULL,
                contact_id VARCHAR(191) NOT NULL,
                PRIMARY KEY (tenant_id, kind, undo_id, contact_id),
                KEY inbox_undo_contact_contact (tenant_id, contact_id)
            )' . $tail
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_undo_data (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            undo_id TEXT NOT NULL,
            payload TEXT NOT NULL,
            created_at INTEGER NOT NULL DEFAULT 0
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS inbox_undo_data_key ON inbox_undo_data (tenant_id, kind, undo_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS inbox_undo_data_created ON inbox_undo_data (kind, created_at)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_undo_contact (
            tenant_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            undo_id TEXT NOT NULL,
            contact_id TEXT NOT NULL,
            PRIMARY KEY (tenant_id, kind, undo_id, contact_id)
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS inbox_undo_contact_contact ON inbox_undo_contact (tenant_id, contact_id)');
}

/** Ångerlogg för bookings.delete_one. Bokningen och kalenderloggens rader. Ingen JSON-fil. */
function flow_ensure_booking_delete_undo(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_delete_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                undo_id VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                booking_id INT UNSIGNED NOT NULL,
                booking_json LONGTEXT NOT NULL,
                calendar_log_json LONGTEXT NULL,
                undone_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                KEY booking_delete_undo_undo_id (undo_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_delete_undo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                undo_id TEXT NOT NULL,
                created_at TEXT NOT NULL,
                booking_id INTEGER NOT NULL,
                booking_json TEXT NOT NULL,
                calendar_log_json TEXT,
                undone_at TEXT
            )'
        );
        flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS booking_delete_undo_undo_id ON booking_delete_undo (undo_id)');
    }
    flow_ensure_table_columns($pdo, 'booking_delete_undo', [
        'calendar_log_json' => $driver === 'mysql' ? 'LONGTEXT NULL' : 'TEXT',
    ], $driver);
    flow_ensure_tenant_indexes($pdo, $driver, ['booking_delete_undo']);
}
