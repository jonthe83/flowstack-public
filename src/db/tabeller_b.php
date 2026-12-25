<?php

declare(strict_types=1);

/**
 * Ensure-funktioner för tabeller: mallar, utkorg, logg, inkorgens hjälptabeller, användare.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sparad offertext och bilagor. Bilagebyten ligger i tabellen, inte under data/.
 */
function flow_ensure_offert_mall(PDO $pdo, string $driver): void
{
    if (!flow_schema_ddl_allowed()) {
        return; // schema_ddl av: migreringssteget (src/schema_registry.php) äger DDL:en, en förfrågan skickar ingen
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offert_mall_text (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                mall_id VARCHAR(40) NOT NULL,
                kind VARCHAR(20) NOT NULL,
                subject VARCHAR(180) NOT NULL DEFAULT \'\',
                body MEDIUMTEXT NOT NULL,
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY offert_mall_text_mall (mall_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offert_mall_fil (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                mall_id VARCHAR(40) NOT NULL,
                filename VARCHAR(180) NOT NULL,
                mime VARCHAR(40) NOT NULL,
                byte_size INT UNSIGNED NOT NULL DEFAULT 0,
                storage_name VARCHAR(80) NOT NULL DEFAULT \'\',
                bytes LONGBLOB NOT NULL,
                roll VARCHAR(20) NOT NULL DEFAULT \'bilaga\',
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                active TINYINT NOT NULL DEFAULT 1,
                bort_actor VARCHAR(191) NOT NULL DEFAULT \'\',
                bort_at DATETIME NULL,
                PRIMARY KEY (id),
                KEY offert_mall_fil_mall (mall_id, active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offert_mall_dolj (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                mall_id VARCHAR(40) NOT NULL,
                fil_key VARCHAR(20) NOT NULL,
                doljd TINYINT NOT NULL DEFAULT 1,
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY offert_mall_dolj_mall (mall_id, fil_key, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        flow_ensure_tenant_indexes($pdo, $driver, ['offert_mall_text', 'offert_mall_fil', 'offert_mall_dolj']);
        flow_ensure_offert_mall_fil_bytes($pdo, $driver);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS offert_mall_text (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            mall_id TEXT NOT NULL,
            kind TEXT NOT NULL,
            subject TEXT NOT NULL DEFAULT \'\',
            body TEXT NOT NULL DEFAULT \'\',
            actor TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS offert_mall_fil (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            mall_id TEXT NOT NULL,
            filename TEXT NOT NULL,
            mime TEXT NOT NULL,
            byte_size INTEGER NOT NULL DEFAULT 0,
            storage_name TEXT NOT NULL DEFAULT \'\',
            bytes BLOB NOT NULL,
            roll TEXT NOT NULL DEFAULT \'bilaga\',
            actor TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            bort_actor TEXT NOT NULL DEFAULT \'\',
            bort_at TEXT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS offert_mall_dolj (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            mall_id TEXT NOT NULL,
            fil_key TEXT NOT NULL,
            doljd INTEGER NOT NULL DEFAULT 1,
            actor TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS offert_mall_text_mall ON offert_mall_text (mall_id, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS offert_mall_fil_mall ON offert_mall_fil (mall_id, active)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS offert_mall_dolj_mall ON offert_mall_dolj (mall_id, fil_key, id)');
    flow_ensure_tenant_indexes($pdo, $driver, ['offert_mall_text', 'offert_mall_fil', 'offert_mall_dolj']);
    flow_ensure_offert_mall_fil_bytes($pdo, $driver);
}

/**
 * En äldre offert_mall_fil kan sakna kolumnen bytes (CREATE TABLE IF NOT EXISTS lägger inte till kolumner).
 * Additiv och idempotent: kolumnen läggs bara till om den saknas. Vid ALTER blir den NULL (befintliga rader har
 * ingen fil att fylla i), medan CREATE TABLE ger NOT NULL; mallFileBytes hanterar NULL.
 * Samma vakt som flow_ensure_offert_logg_amne: ingen DDL vid vanlig sidvisning eller i öppen transaktion
 * (ALTER ger implicit commit i MySQL). Fel loggas bara som felkod och stoppar varken migrering eller sida.
 */
function flow_ensure_offert_mall_fil_bytes(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    try {
        if (flow_sql_has_column($pdo, 'offert_mall_fil', 'bytes')) {
            return;
        }
        if ($driver === 'mysql') {
            flow_mysql_exec_inplace($pdo, 'ALTER TABLE offert_mall_fil ADD COLUMN bytes LONGBLOB NULL');
        } else {
            $pdo->exec('ALTER TABLE offert_mall_fil ADD COLUMN bytes BLOB NULL');
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'offert_mall_fil bytes, felkod ' . ($e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0) . ' ' . get_class($e)); // ingen SQL-text
        }
    }
}

/**
 * Offertköns utbox och händelselogg.
 * Samma tabeller på en databas som redan har reminders, där schemafilen inte körs om.
 */
function flow_ensure_quote_outbox(PDO $pdo, string $driver): void
{
    require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
    QuoteRepository::on($pdo)->ensure($driver);
}

/**
 * Kön för Lantmäteriet-uppslag (KOM-78, kunder/flow/lm_lookup_queue.php). schema/*.php körs bara på en tom databas,
 * så en befintlig databas fick aldrig tabellen. Additiv och idempotent. Samma kolumner som schema/*.php.
 */
function flow_ensure_lm_lookup_queue(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS lm_lookup_queue (
                tenant_id INT NOT NULL,
                order_id INT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                attempts INT NOT NULL DEFAULT 0,
                next_attempt_at INT UNSIGNED NOT NULL DEFAULT 0,
                reason VARCHAR(64) NOT NULL DEFAULT \'\',
                queued_at INT UNSIGNED NOT NULL,
                updated_at DATETIME NOT NULL,
                q_raw VARCHAR(255) NOT NULL DEFAULT \'\',
                q_id VARCHAR(128) NOT NULL DEFAULT \'\',
                q_postnummer VARCHAR(16) NOT NULL DEFAULT \'\',
                q_ort VARCHAR(128) NOT NULL DEFAULT \'\',
                q_gata VARCHAR(255) NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, order_id),
                KEY lm_lookup_queue_due (status, next_attempt_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        // Kontaktens postort (kunder/flow/lm_contact_queue.php): bara kontakt-id, aldrig adress. Samma form som ordertabellen.
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS lm_contact_queue (
                tenant_id INT NOT NULL,
                contact_id VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                attempts INT NOT NULL DEFAULT 0,
                next_attempt_at INT UNSIGNED NOT NULL DEFAULT 0,
                reason VARCHAR(64) NOT NULL DEFAULT \'\',
                queued_at INT UNSIGNED NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, contact_id),
                KEY lm_contact_queue_due (status, next_attempt_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lm_lookup_queue (
            tenant_id INTEGER NOT NULL,
            order_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'pending\',
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at INTEGER NOT NULL DEFAULT 0,
            reason TEXT NOT NULL DEFAULT \'\',
            queued_at INTEGER NOT NULL,
            updated_at TEXT NOT NULL,
            q_raw TEXT NOT NULL DEFAULT \'\',
            q_id TEXT NOT NULL DEFAULT \'\',
            q_postnummer TEXT NOT NULL DEFAULT \'\',
            q_ort TEXT NOT NULL DEFAULT \'\',
            q_gata TEXT NOT NULL DEFAULT \'\',
            PRIMARY KEY (tenant_id, order_id)
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS lm_lookup_queue_due ON lm_lookup_queue (status, next_attempt_at)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lm_contact_queue (
            tenant_id INTEGER NOT NULL,
            contact_id TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'pending\',
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at INTEGER NOT NULL DEFAULT 0,
            reason TEXT NOT NULL DEFAULT \'\',
            queued_at INTEGER NOT NULL,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (tenant_id, contact_id)
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS lm_contact_queue_due ON lm_contact_queue (status, next_attempt_at)');
}

/**
 * Offertloggen: kö och logg i en tabell (src/offert_logg.php, docs/offertflode-analys.md). Idempotent. Ingen JSON.
 * Tider är sekunder (epoch). tenant_id INT NOT NULL som job_state.
 */
function flow_ensure_offert_logg(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('offert_logg_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offert_logg (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                skapad INT UNSIGNED NOT NULL,
                andrad INT UNSIGNED NOT NULL,
                skickad INT UNSIGNED NOT NULL DEFAULT 0,
                arende VARCHAR(191) NOT NULL DEFAULT \'\',
                adress VARCHAR(191) NOT NULL,
                produkt VARCHAR(32) NOT NULL,
                lage VARCHAR(16) NOT NULL,
                orsak VARCHAR(32) NOT NULL DEFAULT \'\',
                forsok INT NOT NULL DEFAULT 0,
                vag VARCHAR(16) NOT NULL DEFAULT \'auto\',
                vem VARCHAR(64) NOT NULL DEFAULT \'\',
                amne VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY offert_logg_adress (adress, produkt),
                KEY offert_logg_lage (lage, id),
                KEY offert_logg_arende (arende)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offert_logg (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                skapad INTEGER NOT NULL,
                andrad INTEGER NOT NULL,
                skickad INTEGER NOT NULL DEFAULT 0,
                arende TEXT NOT NULL DEFAULT \'\',
                adress TEXT NOT NULL,
                produkt TEXT NOT NULL,
                lage TEXT NOT NULL,
                orsak TEXT NOT NULL DEFAULT \'\',
                forsok INTEGER NOT NULL DEFAULT 0,
                vag TEXT NOT NULL DEFAULT \'auto\',
                vem TEXT NOT NULL DEFAULT \'\',
                amne TEXT NOT NULL DEFAULT \'\'
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS offert_logg_adress ON offert_logg (adress, produkt)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS offert_logg_lage ON offert_logg (lage, id)');
    }
    $done[$pdo] = true;
    flow_ensure_tenant_indexes($pdo, $driver, ['offert_logg']);
}

/**
 * Kolumnen amne (normaliserat ämne) på offert_logg för dubblettspärren (flow_quote_duplicate_subject_block). Bara ADD COLUMN,
 * ingen backfill: äldre rader har tomt ämne och prövas på produktfamilj. Körs av migreringen, aldrig av en sidvisning. Idempotent.
 */
function flow_ensure_offert_logg_amne(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    try {
        flow_ensure_offert_logg($pdo, $driver);
        if (flow_inkorg_table_cols_existing($pdo, $driver, 'offert_logg', ['amne']) !== []) {
            return;
        }
        if ($driver === 'mysql') {
            flow_mysql_exec_inplace($pdo, "ALTER TABLE offert_logg ADD COLUMN amne VARCHAR(191) NOT NULL DEFAULT ''");
        } else {
            $pdo->exec("ALTER TABLE offert_logg ADD COLUMN amne TEXT NOT NULL DEFAULT ''");
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('db', 'offert_logg amne, felkod ' . ($e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0)); // ingen SQL-text
        }
    }
    flow_pdo_cache('offert_logg_amne', true);
}

/**
 * Tabellen salestack_order finns kvar (ingen data droppas) men Salestack-koden är borta. Idempotent, additivt.
 */
function flow_ensure_salestack_order(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS salestack_order (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                title VARCHAR(191) NOT NULL,
                customer VARCHAR(191) NOT NULL DEFAULT \'\',
                amount_ore BIGINT NOT NULL DEFAULT 0,
                note TEXT NOT NULL,
                step VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY salestack_order_step (step, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS salestack_order (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                customer TEXT NOT NULL DEFAULT \'\',
                amount_ore INTEGER NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT \'\',
                step TEXT NOT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS salestack_order_step ON salestack_order (step, id)');
    }
    // Samma additiva kolumner som förut (nullable), så att en befintlig databas ser likadan ut.
    flow_ensure_table_columns($pdo, 'salestack_order', [
        'job_type' => $driver === 'mysql' ? 'VARCHAR(64) NULL' : 'TEXT',
        'labor_ore' => $driver === 'mysql' ? 'BIGINT NULL' : 'INTEGER',
        'material_ore' => $driver === 'mysql' ? 'BIGINT NULL' : 'INTEGER',
    ], $driver);
    if (function_exists('flow_ensure_tenant_indexes')) {
        flow_ensure_tenant_indexes($pdo, $driver, ['salestack_order']);
    }
}

/** Tabellen ctastack_dismiss finns kvar (ingen data droppas) men CTAstack-koden är borta. Idempotent. */
function flow_ensure_ctastack_dismiss(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ctastack_dismiss (
                tenant_id INT NOT NULL,
                user_key VARCHAR(64) NOT NULL,
                source VARCHAR(16) NOT NULL,
                item_id VARCHAR(100) NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT \'dismissed\',
                until_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, user_key, source, item_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS ctastack_dismiss (
            tenant_id INTEGER NOT NULL,
            user_key TEXT NOT NULL,
            source TEXT NOT NULL,
            item_id TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT \'dismissed\',
            until_at TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (tenant_id, user_key, source, item_id)
        )'
    );
}

function flow_ensure_branch_hs_cursor(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS branch_hs_cursor (
                id TINYINT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                watermark VARCHAR(40) NOT NULL DEFAULT \'\',
                page INT UNSIGNED NOT NULL DEFAULT 1,
                cursor_offset INT UNSIGNED NOT NULL DEFAULT 0,
                query VARCHAR(80) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['branch_hs_cursor']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS branch_hs_cursor (
            id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            watermark TEXT NOT NULL DEFAULT \'\',
            page INTEGER NOT NULL DEFAULT 1,
            cursor_offset INTEGER NOT NULL DEFAULT 0,
            query TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['branch_hs_cursor']);
}

/** Manuell produkt från inbox.set_offer. Idempotent. Ingen JSON-fil. */
function flow_ensure_inbox_thread_override(PDO $pdo, string $driver): void
{
    if (!flow_schema_ddl_allowed()) {
        return; // schema_ddl av: migreringssteget (src/schema_registry.php) äger DDL:en, en förfrågan skickar ingen
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_thread_override (
                thread_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                offer VARCHAR(32) NOT NULL DEFAULT \'\',
                primary_product VARCHAR(64) NOT NULL DEFAULT \'\',
                assignee VARCHAR(64) NOT NULL DEFAULT \'\',
                type VARCHAR(64) NOT NULL DEFAULT \'\',
                reason VARCHAR(191) NOT NULL DEFAULT \'\',
                manual TINYINT(1) NOT NULL DEFAULT 1,
                updated_at DATETIME NOT NULL,
                `by` VARCHAR(64) NOT NULL DEFAULT \'\',
                PRIMARY KEY (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_thread_override']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_thread_override (
            thread_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            offer TEXT NOT NULL DEFAULT \'\',
            primary_product TEXT NOT NULL DEFAULT \'\',
            assignee TEXT NOT NULL DEFAULT \'\',
            type TEXT NOT NULL DEFAULT \'\',
            reason TEXT NOT NULL DEFAULT \'\',
            manual INTEGER NOT NULL DEFAULT 1,
            updated_at TEXT NOT NULL,
            "by" TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_thread_override']);
}

/** Audit när inbox.reclassify_leads byter Information till Ny lead. Idempotent. Ingen JSON-fil. */
/** Felklassning när en människa skickar offert på Information. Ingen kundadress. */
/** Hopp när service, support, reklamation, fel eller oklassat inte får påminnelse. Ingen JSON. */
function flow_ensure_inbox_service_skip(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_service_skip (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(64) NOT NULL DEFAULT \'\',
                label VARCHAR(64) NOT NULL DEFAULT \'\',
                reason VARCHAR(200) NOT NULL DEFAULT \'\',
                path VARCHAR(32) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY inbox_service_skip_thread (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_service_skip']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_service_skip (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            label TEXT NOT NULL DEFAULT \'\',
            reason TEXT NOT NULL DEFAULT \'\',
            path TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_service_skip']);
}

function flow_ensure_inbox_misclass(PDO $pdo, string $driver): void
{
    if (!flow_schema_ddl_allowed()) {
        return; // schema_ddl av: migreringssteget (src/schema_registry.php) äger DDL:en, en förfrågan skickar ingen
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_misclass (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(64) NOT NULL DEFAULT \'\',
                label VARCHAR(64) NOT NULL DEFAULT \'\',
                path VARCHAR(32) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_misclass']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_misclass (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            label TEXT NOT NULL DEFAULT \'\',
            path TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_misclass']);
}

/** Utskick: via (auto|manual) och actor. Ingen mottagaradress. */
function flow_ensure_inbox_sent(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_sent (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(191) NOT NULL DEFAULT \'\',
                via VARCHAR(16) NOT NULL DEFAULT \'\',
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                kind VARCHAR(32) NOT NULL DEFAULT \'\',
                outcome VARCHAR(32) NOT NULL DEFAULT \'\',
                channel VARCHAR(16) NOT NULL DEFAULT \'\',
                body_hash CHAR(64) NOT NULL DEFAULT \'\',
                rcpt_hash CHAR(64) NOT NULL DEFAULT \'\',
                from_addr VARCHAR(191) NOT NULL DEFAULT \'\',
                snapshot_json LONGTEXT NULL,
                PRIMARY KEY (id),
                KEY inbox_sent_thread (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_inbox_sent_add_columns($pdo, 'mysql');
        flow_ensure_tenant_indexes($pdo, 'mysql', ['inbox_sent']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_sent (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            via TEXT NOT NULL DEFAULT \'\',
            actor TEXT NOT NULL DEFAULT \'\',
            kind TEXT NOT NULL DEFAULT \'\',
            outcome TEXT NOT NULL DEFAULT \'\',
            channel TEXT NOT NULL DEFAULT \'\',
            body_hash TEXT NOT NULL DEFAULT \'\',
            rcpt_hash TEXT NOT NULL DEFAULT \'\',
            from_addr TEXT NOT NULL DEFAULT \'\',
            snapshot_json TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_inbox_sent_add_columns($pdo, 'sqlite');
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['inbox_sent']);
}

function flow_ensure_inbox_klassning_log(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_klassning_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                batch VARCHAR(40) NOT NULL,
                thread_id VARCHAR(64) NOT NULL,
                message_id VARCHAR(64) NOT NULL DEFAULT \'\',
                old_status VARCHAR(32) NOT NULL DEFAULT \'\',
                new_status VARCHAR(32) NOT NULL DEFAULT \'\',
                old_type VARCHAR(64) NOT NULL DEFAULT \'\',
                new_type VARCHAR(64) NOT NULL DEFAULT \'\',
                old_intent VARCHAR(32) NOT NULL DEFAULT \'\',
                new_intent VARCHAR(32) NOT NULL DEFAULT \'\',
                old_offer VARCHAR(32) NOT NULL DEFAULT \'\',
                new_offer VARCHAR(32) NOT NULL DEFAULT \'\',
                old_hook VARCHAR(64) NOT NULL DEFAULT \'\',
                new_hook VARCHAR(64) NOT NULL DEFAULT \'\',
                old_view VARCHAR(32) NOT NULL DEFAULT \'\',
                new_view VARCHAR(32) NOT NULL DEFAULT \'\',
                reminder_id INT NOT NULL DEFAULT 0,
                dry TINYINT(1) NOT NULL DEFAULT 0,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY inbox_klassning_log_batch (batch)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_klassning_log']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_klassning_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            batch TEXT NOT NULL,
            thread_id TEXT NOT NULL,
            message_id TEXT NOT NULL DEFAULT \'\',
            old_status TEXT NOT NULL DEFAULT \'\',
            new_status TEXT NOT NULL DEFAULT \'\',
            old_type TEXT NOT NULL DEFAULT \'\',
            new_type TEXT NOT NULL DEFAULT \'\',
            old_intent TEXT NOT NULL DEFAULT \'\',
            new_intent TEXT NOT NULL DEFAULT \'\',
            old_offer TEXT NOT NULL DEFAULT \'\',
            new_offer TEXT NOT NULL DEFAULT \'\',
            old_hook TEXT NOT NULL DEFAULT \'\',
            new_hook TEXT NOT NULL DEFAULT \'\',
            old_view TEXT NOT NULL DEFAULT \'\',
            new_view TEXT NOT NULL DEFAULT \'\',
            reminder_id INTEGER NOT NULL DEFAULT 0,
            dry INTEGER NOT NULL DEFAULT 0,
            undone INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_klassning_log']);
}

function flow_ensure_inbox_reclassify_audit(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_reclassify_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(64) NOT NULL,
                message_id VARCHAR(64) NOT NULL DEFAULT \'\',
                old_type VARCHAR(64) NOT NULL,
                new_type VARCHAR(64) NOT NULL,
                offer VARCHAR(32) NOT NULL DEFAULT \'\',
                dry TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['inbox_reclassify_audit']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS inbox_reclassify_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL,
            message_id TEXT NOT NULL DEFAULT \'\',
            old_type TEXT NOT NULL,
            new_type TEXT NOT NULL,
            offer TEXT NOT NULL DEFAULT \'\',
            dry INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['inbox_reclassify_audit']);
}

/** Engångsnyckel för e-signeringens uppladdning. En nyckel, ett dokument. */
function flow_ensure_esign_once(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_once (
                token VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                doc_token VARCHAR(64) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, 'mysql', ['esign_once']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_once (
            token TEXT NOT NULL PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['esign_once']);
}

/** E-signeringens kopplingar: signatärens kontakt (signer_id > 0) och dokumentets affär (signer_id = 0). Additiv, idempotent. */
function flow_ensure_esign_links(PDO $pdo, string $driver): void
{
    $pdo->exec($driver === 'mysql'
        ? 'CREATE TABLE IF NOT EXISTS esign_links (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL,
            doc_token VARCHAR(80) NOT NULL,
            signer_id INT UNSIGNED NOT NULL DEFAULT 0,
            contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
            deal_id BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            removed_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        : 'CREATE TABLE IF NOT EXISTS esign_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL,
            signer_id INTEGER NOT NULL DEFAULT 0,
            contact_id TEXT NOT NULL DEFAULT \'\',
            deal_id INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            removed_at TEXT NULL
        )');
    flow_ensure_tenant_indexes($pdo, $driver, ['esign_links']);
}

/**
 * Mallar i e-signering döljs i stället för att raderas: kolumnen archived_at läggs additivt på befintlig tabell.
 * Körs av migreringen så att kolumnen finns före ny kod, även när en GET inte får köra DDL. Idempotent.
 */
function flow_ensure_esign_templates_archived(PDO $pdo, string $driver): void
{
    require_once dirname(__DIR__) . '/esign_store.php';
    flow_esign_store_ensure($pdo);
    // Tabellen finns inte än (eller skapades just med kolumnen): inget att göra. tenant_id visar att tabellen finns.
    if (!flow_esign_store_has_column($pdo, 'esign_templates', 'tenant_id') || flow_esign_store_has_column($pdo, 'esign_templates', 'archived_at')) {
        return;
    }
    $table = flow_esign_sql_ident($pdo, 'esign_templates');
    $alter = 'ALTER TABLE ' . $table . ' ADD COLUMN archived_at VARCHAR(40) NOT NULL DEFAULT \'\''; // namn ur kod
    $pdo->exec($alter);
}

/**
 * Mallens signerare sparar e-postadress: kolumnen email läggs additivt på befintlig tabell. Idempotent.
 */
function flow_ensure_esign_template_signers_email(PDO $pdo, string $driver): void
{
    require_once dirname(__DIR__) . '/esign_store.php';
    flow_esign_store_ensure($pdo);
    if (!flow_esign_store_has_column($pdo, 'esign_template_signers', 'tenant_id') || flow_esign_store_has_column($pdo, 'esign_template_signers', 'email')) {
        return;
    }
    $table = flow_esign_sql_ident($pdo, 'esign_template_signers');
    $alter = 'ALTER TABLE ' . $table . ' ADD COLUMN email VARCHAR(160) NOT NULL DEFAULT \'\''; // namn ur kod
    $pdo->exec($alter);
}

/**
 * Mallens signerare sparar namn (#1211): kolumnen name läggs additivt på befintlig tabell. Idempotent.
 */
function flow_ensure_esign_template_signers_name(PDO $pdo, string $driver): void
{
    require_once dirname(__DIR__) . '/esign_store.php';
    flow_esign_store_ensure($pdo);
    if (!flow_esign_store_has_column($pdo, 'esign_template_signers', 'tenant_id') || flow_esign_store_has_column($pdo, 'esign_template_signers', 'name')) {
        return;
    }
    $table = flow_esign_sql_ident($pdo, 'esign_template_signers');
    $alter = 'ALTER TABLE ' . $table . ' ADD COLUMN name VARCHAR(160) NOT NULL DEFAULT \'\''; // namn ur kod
    $pdo->exec($alter);
}

/**
 * Inloggningskoder (bcrypt-hashar, aldrig klartext) per tenant. `auth_users_meta` är markören för att passwords.json är importerad. Idempotent. Ingen JSON-fil.
 */
function flow_ensure_users(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_users (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                fp CHAR(16) NOT NULL,
                hash VARCHAR(255) NOT NULL,
                email VARCHAR(320) NOT NULL DEFAULT \'\',
                label VARCHAR(255) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY users_tenant_fp (tenant_id, fp)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_users_meta (
                tenant_id INT NOT NULL,
                imported_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            fp TEXT NOT NULL,
            hash TEXT NOT NULL,
            email TEXT NOT NULL DEFAULT \'\',
            label TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL,
            UNIQUE (tenant_id, fp)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_users_meta (
            tenant_id INTEGER NOT NULL PRIMARY KEY,
            imported_at TEXT NOT NULL
        )'
    );
}

/** Historik när kundens e-post byts. Idempotent. Ingen JSON-fil. */
function flow_ensure_contact_email_audit(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_email_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(64) NOT NULL DEFAULT \'\',
                reminder_id INT NOT NULL DEFAULT 0,
                old_thread VARCHAR(191) DEFAULT NULL,
                old_reminder VARCHAR(191) DEFAULT NULL,
                old_inbox TEXT,
                old_kontakt TEXT,
                email VARCHAR(191) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS contact_email_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            reminder_id INTEGER NOT NULL DEFAULT 0,
            old_thread TEXT,
            old_reminder TEXT,
            old_inbox TEXT,
            old_kontakt TEXT,
            email TEXT NOT NULL
        )'
    );
}

/**
 * Kundisolation: esign_rate_t med nyckel (tenant_id, bucket). Gamla esign_rate (PRIMARY KEY (bucket)) är orörd. Kopierar additivt,
 * en kund i taget (bara kunder i tenants, INSERT IGNORE, en nyare rad i nya tabellen vinner); rad utan säker kund gissas aldrig.
 * Idempotent. Skapas bara av migreringsregistret, aldrig av en läs-request.
 */
function flow_ensure_esign_rate_t(PDO $pdo, string $driver): void
{
    $pdo->exec($driver === 'mysql'
        ? 'CREATE TABLE IF NOT EXISTS esign_rate_t (tenant_id INT NOT NULL, bucket CHAR(64) NOT NULL, window_start VARCHAR(40) NOT NULL DEFAULT \'\', hits INT NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, bucket)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        : 'CREATE TABLE IF NOT EXISTS esign_rate_t (tenant_id INTEGER NOT NULL, bucket TEXT NOT NULL, window_start TEXT NOT NULL DEFAULT \'\', hits INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tenant_id, bucket))');
    if (!flow_table_exists($pdo, 'esign_rate')) {
        return; // inget att kopiera
    }
    $copy = ($driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO esign_rate_t (tenant_id, bucket, window_start, hits) SELECT tenant_id, bucket, window_start, hits FROM esign_rate WHERE tenant_id = ?';
    try {
        $ids = $pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException) {
        return;
    }
    foreach ($ids as $id) {
        try {
            $pdo->prepare($copy)->execute([(int) $id]);
        } catch (PDOException $e) {
            error_log('esign_rate: kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
        }
    }
}

/**
 * Kundisolation (medelrisk): skapar <namn>_t med nyckel (tenant_id, <pk>) för login_throttle, inkorg_views, log_who_picks och
 * external_queue_jobs och kopierar additivt från gamla tabellen, en kund i taget (bara kunder i tenants, INSERT IGNORE, en nyare rad i
 * nya tabellen vinner; rad utan säkert kund-id gissas aldrig). Gamla tabellen ändras inte. Idempotent. Bara migreringsregistret kör
 * detta, aldrig en läs-request. Cutover och repositoryn pekar om till _t via flow_kt_name() när tabellen finns.
 */
function flow_ensure_kundnyckel_medel_t(PDO $pdo, string $driver): void
{
    $m = $driver === 'mysql';
    // [kolumner (namn => [mysql, sqlite]), nyckel (kolumn eller lista), valfria kolumner som kopieras om gamla tabellen har dem]
    $specs = [
        'login_throttle' => [
            ['ip_key' => ['VARCHAR(191) NOT NULL', 'TEXT NOT NULL'], 'fails' => ['INT NOT NULL', 'INTEGER NOT NULL'], 'until' => ['BIGINT NOT NULL', 'INTEGER NOT NULL'], 'payload' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL']],
            'ip_key', [],
        ],
        'log_who_picks' => [
            ['pick_key' => ['VARCHAR(191) NOT NULL', 'TEXT NOT NULL'], 'person' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'picked_at' => ['BIGINT NOT NULL', 'INTEGER NOT NULL']],
            'pick_key', [],
        ],
        'inkorg_views' => [
            ['view_id' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'name' => ['VARCHAR(80) NOT NULL', 'TEXT NOT NULL'], 'position' => ['INT NOT NULL', 'INTEGER NOT NULL'], 'payload' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL'], 'filter' => ['LONGTEXT NULL', 'TEXT NOT NULL DEFAULT \'\''], 'priority' => ['INT NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0']],
            'view_id', ['filter', 'priority'],
        ],
        'external_queue_jobs' => [
            ['job_key' => ['CHAR(64) NOT NULL', 'TEXT NOT NULL'], 'kind' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'queued_at' => ['DATETIME NOT NULL', 'TEXT NOT NULL'], 'seq' => ['INT NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'], 'payload' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL'], 'attempts' => ['INT NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'], 'claimed_until' => ['DATETIME NULL', 'TEXT NULL'], 'claim_token' => ['VARCHAR(64) NULL', 'TEXT NULL']],
            'job_key', ['claimed_until', 'claim_token'],
        ],
    ];
    flow_kundnyckel_t_build($pdo, $driver, $specs);
}

/**
 * Kundisolation (resten): samma mönster som flow_ensure_kundnyckel_medel_t för inkorg_corrections, app_error_webhook,
 * mail_system_sends, quote_watchdog och kontakter_backfill_addr/postnr/cursor/applied. Gamla tabellerna är orörda.
 */
function flow_ensure_kundnyckel_rest_t(PDO $pdo, string $driver): void
{
    $specs = [
        'inkorg_corrections' => [
            ['line_hash' => ['CHAR(64) NOT NULL', 'TEXT NOT NULL'], 'line' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL']],
            'line_hash', [],
        ],
        'app_error_webhook' => [
            ['row_key' => ['VARCHAR(191) NOT NULL', 'TEXT NOT NULL'], 'slot' => ['VARCHAR(16) NOT NULL', 'TEXT NOT NULL'], 'fp' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'at' => ['VARCHAR(40) NOT NULL', 'TEXT NOT NULL'], 'payload' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL']],
            'row_key', [],
        ],
        'mail_system_sends' => [
            ['idem_key' => ['VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL', 'TEXT NOT NULL'], 'request_hash' => ['CHAR(64) NOT NULL', 'TEXT NOT NULL'], 'status' => ['VARCHAR(16) NOT NULL', 'TEXT NOT NULL'], 'from_addr' => ['VARCHAR(190) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'to_hash' => ['CHAR(64) NOT NULL', 'TEXT NOT NULL'], 'contact_id' => ['VARCHAR(64) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'fullmakt_token' => ['VARCHAR(128) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'path' => ['VARCHAR(32) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'graph_id' => ['VARCHAR(255) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'thread_id' => ['VARCHAR(64) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'message_id' => ['VARCHAR(255) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'error_code' => ['VARCHAR(64) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\''], 'created_at' => ['DATETIME NOT NULL', 'TEXT NOT NULL'], 'updated_at' => ['DATETIME NOT NULL', 'TEXT NOT NULL']],
            'idem_key', [],
        ],
        'quote_watchdog' => [
            ['day' => ['CHAR(10) NOT NULL', 'TEXT NOT NULL'], 'ran_at' => ['INT UNSIGNED NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0']],
            'day', [],
        ],
        'kontakter_backfill_addr' => [
            ['key_hash' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'address_key' => ['VARCHAR(191) NOT NULL', 'TEXT NOT NULL'], 'contact_id' => ['VARCHAR(64) NOT NULL DEFAULT \'\'', 'TEXT NOT NULL DEFAULT \'\'']],
            'key_hash', [],
        ],
        'kontakter_backfill_postnr' => [
            ['postal' => ['CHAR(5) NOT NULL', 'TEXT NOT NULL'], 'city' => ['VARCHAR(120) NOT NULL', 'TEXT NOT NULL'], 'city_fold' => ['VARCHAR(120) NOT NULL', 'TEXT NOT NULL'], 'conflict' => ['TINYINT NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0']],
            'postal', [],
        ],
        'kontakter_backfill_cursor' => [
            ['source' => ['VARCHAR(16) NOT NULL', 'TEXT NOT NULL'], 'company' => ['VARCHAR(16) NOT NULL', 'TEXT NOT NULL'], 'next_offset' => ['INT NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0']],
            ['source', 'company'], [],
        ],
        'kontakter_backfill_applied' => [
            ['source' => ['VARCHAR(16) NOT NULL', 'TEXT NOT NULL'], 'source_ref' => ['VARCHAR(191) NOT NULL', 'TEXT NOT NULL'], 'digest' => ['CHAR(64) NOT NULL', 'TEXT NOT NULL']],
            ['source', 'source_ref'], [],
        ],
    ];
    flow_kundnyckel_t_build($pdo, $driver, $specs);
}

/** Kundisolation: json_docs_t med nyckel (tenant_id, doc_key). Gamla json_docs är orörd och läsreserv under backfill-fönstret. */
function flow_ensure_json_docs_t(PDO $pdo, string $driver): void
{
    flow_kundnyckel_t_build($pdo, $driver, [
        'json_docs' => [
            ['doc_key' => ['VARCHAR(64) NOT NULL', 'TEXT NOT NULL'], 'payload' => ['LONGTEXT NOT NULL', 'TEXT NOT NULL'], 'updated_at' => ['DATETIME NOT NULL', 'TEXT NOT NULL']],
            'doc_key', [],
        ],
    ]);
}

/**
 * Skapar <namn>_t med nyckel (tenant_id, <pk…>) och kopierar additivt en kund i taget (INSERT IGNORE … WHERE tenant_id = ?).
 *
 * @param array<string, array{0: array<string, array{0: string, 1: string}>, 1: string|list<string>, 2: list<string>}> $specs
 */
function flow_kundnyckel_t_build(PDO $pdo, string $driver, array $specs): void
{
    $m = $driver === 'mysql';
    $engine = $m ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $q = static fn (string $c): string => $m ? '`' . $c . '`' : '"' . $c . '"';
    try {
        $ids = $pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException) {
        $ids = [];
    }
    foreach ($specs as $base => [$cols, $pk, $optional]) {
        $defs = ['tenant_id ' . ($m ? 'INT' : 'INTEGER') . ' NOT NULL'];
        foreach ($cols as $name => $types) {
            $defs[] = $q($name) . ' ' . $types[$m ? 0 : 1];
        }
        $defs[] = 'PRIMARY KEY (tenant_id, ' . implode(', ', array_map($q, (array) $pk)) . ')';
        $create = 'CREATE TABLE IF NOT EXISTS ' . $base . '_t (' . implode(', ', $defs) . ')' . $engine; // namn ur den fasta specen ovan
        $pdo->exec($create);
        if (!flow_table_exists($pdo, $base)) {
            continue; // inget att kopiera
        }
        $copyCols = array_keys($cols);
        foreach ($optional as $opt) {
            try {
                $probe = 'SELECT ' . $q($opt) . ' FROM ' . $base . ' WHERE tenant_id = ? LIMIT 1'; // kolumn- och tabellnamn är kontrollerade konstanter
                $pdo->prepare($probe)->execute([0]);
            } catch (PDOException) {
                $copyCols = array_values(array_diff($copyCols, [$opt])); // äldre gamla tabell utan kolumnen: _t får sitt standardvärde
            }
        }
        $list = implode(', ', array_map($q, $copyCols));
        $copy = ($m ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO ' . $base . '_t (tenant_id, ' . $list . ') SELECT tenant_id, ' . $list . ' FROM ' . $base . ' WHERE tenant_id = ?';
        foreach ($ids as $id) {
            try {
                $pdo->prepare($copy)->execute([(int) $id]);
            } catch (PDOException $e) {
                error_log($base . ': kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
            }
        }
    }
    flow_kt_reset(); // modulerna läses om och pekar nu på _t
}


/**
 * E-postautentisering per avsändardomän (src/mail_domain/): mail_domain_setup. tenant_id 0 = plattformen (app.example.com).
 * Bara CREATE TABLE IF NOT EXISTS. Status är SQL, inga hemligheter (dkim_tokens är publika DNS-värden). Idempotent.
 */
function flow_ensure_mail_domain_setup(PDO $pdo, string $driver): void
{
    $pdo->exec($driver === 'mysql'
        ? 'CREATE TABLE IF NOT EXISTS mail_domain_setup (id INT UNSIGNED NOT NULL AUTO_INCREMENT, tenant_id INT NOT NULL, domain VARCHAR(190) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT \'queued\', last_step VARCHAR(32) NOT NULL DEFAULT \'\', last_error VARCHAR(255) NOT NULL DEFAULT \'\', dkim_tokens TEXT NULL, dmarc_policy VARCHAR(16) NOT NULL DEFAULT \'none\', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id), UNIQUE KEY mail_domain_setup_dom (tenant_id, domain)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        : 'CREATE TABLE IF NOT EXISTS mail_domain_setup (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, domain TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'queued\', last_step TEXT NOT NULL DEFAULT \'\', last_error TEXT NOT NULL DEFAULT \'\', dkim_tokens TEXT, dmarc_policy TEXT NOT NULL DEFAULT \'none\', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (tenant_id, domain))');
}
