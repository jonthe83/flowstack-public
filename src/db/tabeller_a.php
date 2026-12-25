<?php

declare(strict_types=1);

/**
 * Ensure-funktioner för tabeller: tenant, inloggning, notiser, bevakning.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Vem som raderade en order via ordrar.delete. Idempotent. Ingen JSON-fil. */
function flow_ensure_order_delete_audit(PDO $pdo, string $driver): void
{
    flow_order_repository()->ensureOrderDeleteAudit($pdo, $driver);
}


/**
 * Personer, bolag och skalära värden per tenant (people, companies, tenant_settings). Idempotent.
 * tenant_id INT NOT NULL på alla tre. Ingen JSON. Seedas av flow_tenant_config_load() i src/tenant_config.php.
 */
function flow_ensure_tenant_config(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('tenant_config_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/tenant_config/TenantConfigRepository.php';
    (new FlowTenantConfigRepository($pdo))->ensure();
    $done[$pdo] = true;
}


/**
 * Mejl in via SES (ses_inbound_addresses, ses_inbound_seen). Plattformstabeller utan tenant_id. Idempotent, bara när schema_ddl är på.
 * Anropas av flow_ses_inbound_repo() i src/ses_inbound.php före första läsningen eller skrivningen.
 */
function flow_ensure_ses_inbound_tables(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('ses_inbound_ensure');
    if (isset($done[$pdo]) || !flow_schema_ddl_allowed() || flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/ses_inbound/SesInboundRepository.php';
    $repo = new FlowSesInboundRepository($pdo);
    $repo->ensure();
    $repo->seedProvmejl(); // bara om kund 2 finns och är aktiv; skapar ingen kund
    $done[$pdo] = true;
}

/**
 * Tenants och deras värdnamn (tenants, tenant_domains). Idempotent. Bara skalära kolumner, ingen JSON.
 * Skapar bara tabellerna. Raden för flow (tenant 1) läggs in av flow_tenant_seed() i src/tenant.php.
 */
function flow_ensure_tenants(PDO $pdo, string $driver): void
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return; // strömbrytaren (config tenant_mode) av: inga tabeller
    }
    $done = flow_pdo_cache('tenants_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/tenants/TenantsRepository.php';
    (new FlowTenantsRepository($pdo))->ensure();
    $done[$pdo] = true;
}

/** Plattformsstatus från GitHub (platform_status_events), additiv. Idempotent. Plattformsglobal: ingen tenant-tabell. */
function flow_ensure_platform_status(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('platform_status_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/platform_status/PlatformStatusRepository.php';
    FlowPlatformStatusRepository::on($pdo)->ensure();
    $done[$pdo] = true;
}

/** Klicktest av demon (klicktest_runs), additiv. Idempotent. Plattformsglobal. */
function flow_ensure_klicktest(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('klicktest_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/klicktest/KlicktestRepository.php';
    FlowKlicktestRepository::on($pdo)->ensure();
    $done[$pdo] = true;
}

/** Remain-doc-tabellerna (lm_fastighet_cache, foranmalan_queue m.fl.) för schema_runner när schema_ddl är av. Idempotent. */
function flow_ensure_remain_doc(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('remain_doc_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/remain_sql.php';
    foreach (['sent_scan', 'sent_check', 'graph_state', 'graph_daily', 'graph_poll', 'classify_pending', 'foranmalan_queue', 'lm_fastighet_cache', 'netowner_cache'] as $id) {
        $module = flow_remain_doc_module($id);
        if ($module !== null) {
            flow_migrate_ensure($pdo, $module);
        }
    }
    $done[$pdo] = true;
}

/**
 * Värdtyp och inloggningsmetod på tenant_domains (is_shared, login_method), bara additivt. Idempotent.
 * När kolumnerna läggs till första gången blir app.example.com (tenant 1) delad värd med e-postinloggning.
 * Rör inte tabellens CREATE TABLE. Brytaren (tenant_mode) av: inga tabeller, inget görs.
 */
function flow_ensure_tenant_domain_login(PDO $pdo, string $driver): void
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return;
    }
    $done = flow_pdo_cache('tenant_domain_login_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_ensure_tenants($pdo, $driver);
    require_once dirname(__DIR__) . '/tenants/TenantsRepository.php';
    require_once dirname(__DIR__) . '/password_login.php';
    (new FlowTenantsRepository($pdo))->ensureLoginColumns(FLOW_SHARED_HOSTS);
    $done[$pdo] = true;
}

/**
 * E-post + lösenord (src/password_login.php), bara additivt. Idempotent. Ingen JSON.
 * auth_users får password_hash och password_set_at när tabellen finns (den skapas av flow_ensure_users).
 * auth_fp_alias: kodradens fingeravtryck → kontot (kodflytt, kept-fallet), så pågående kodsessioner fortsätter som kontot.
 * auth_login_emails: unik inloggningsadress per konto. auth_password_resets: bara SHA-256 av token, engångs.
 */
function flow_ensure_auth_password_login(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_login_emails (
                email_normalized VARCHAR(191) NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (email_normalized),
                UNIQUE KEY auth_login_emails_user (auth_user_id),
                KEY auth_login_emails_tenant (tenant_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_fp_alias (
                tenant_id INT NOT NULL,
                fp CHAR(16) NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, fp)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_password_resets (
                token_hash CHAR(64) NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (token_hash),
                KEY auth_password_resets_user (auth_user_id, created_at),
                KEY auth_password_resets_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_login_emails (
                email_normalized TEXT NOT NULL PRIMARY KEY,
                auth_user_id INTEGER NOT NULL UNIQUE,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_login_emails_tenant ON auth_login_emails (tenant_id)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_fp_alias (
                tenant_id INTEGER NOT NULL,
                fp TEXT NOT NULL,
                auth_user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, fp)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_password_resets (
                token_hash TEXT NOT NULL PRIMARY KEY,
                auth_user_id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL,
                expires_at TEXT NOT NULL,
                used_at TEXT DEFAULT NULL,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_password_resets_user ON auth_password_resets (auth_user_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_password_resets_expires ON auth_password_resets (expires_at)');
    }
    try {
        $pdo->query('SELECT id FROM auth_users WHERE 1 = 0')->closeCursor();
    } catch (Throwable) {
        return; // auth_users skapas av inloggningen (flow_ensure_users); kolumnerna läggs till vid nästa körning
    }
    flow_ensure_table_columns($pdo, 'auth_users', [
        'password_hash' => $driver === 'mysql' ? 'VARCHAR(255) NULL DEFAULT NULL' : 'TEXT DEFAULT NULL',
        'password_set_at' => $driver === 'mysql' ? 'DATETIME NULL DEFAULT NULL' : 'TEXT DEFAULT NULL',
    ], $driver, true);
}


/**
 * Överlämning av inloggning mellan värdar (src/host_handoff.php), bara additivt. Idempotent. Ingen JSON.
 * auth_handoff: bara SHA-256 av token, engångs (used_at), 60 s (expires_at, epoch), bunden till kund, konto och målvärd.
 * mfa: 1 bara när utfärdaren klarade TOTP/reservkod i just den inloggningen (ger 'pwm' på målvärden), annars 0. Läggs till på äldre tabeller.
 */
function flow_ensure_auth_handoff(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_handoff (
                token_hash CHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                target_host VARCHAR(191) NOT NULL,
                expires_at INT NOT NULL,
                used_at INT NULL DEFAULT NULL,
                created_at INT NOT NULL,
                mfa TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (token_hash),
                KEY auth_handoff_expires (expires_at),
                KEY auth_handoff_tenant (tenant_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_handoff (
                token_hash TEXT NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                auth_user_id INTEGER NOT NULL,
                target_host TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                used_at INTEGER DEFAULT NULL,
                created_at INTEGER NOT NULL,
                mfa INTEGER NOT NULL DEFAULT 0
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_handoff_expires ON auth_handoff (expires_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_handoff_tenant ON auth_handoff (tenant_id)');
    }
    flow_ensure_table_columns($pdo, 'auth_handoff', ['mfa' => $driver === 'mysql' ? 'TINYINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'], $driver, true);
}

/**
 * Super Flow Admin «Logga in» (src/sfa_logga_in.php), bara additivt. Idempotent. Ingen JSON, ingen IP.
 * platform_admin_entries: en rad per inträde (engångstoken, sedan sessionen) och revisionslogg: vem (adminens kund och e-post), vilken kund,
 * när in, när ut och varför. Bara SHA-256 av token och av sessionens nonce lagras; token_hash nollas när token är använd.
 */
function flow_ensure_platform_admin_entries(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS platform_admin_entries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                admin_tenant_id INT NOT NULL,
                admin_email VARCHAR(191) NOT NULL,
                target_tenant_id INT NOT NULL,
                mode VARCHAR(8) NOT NULL,
                target_host VARCHAR(191) NOT NULL,
                token_hash CHAR(64) NULL DEFAULT NULL,
                session_hash CHAR(64) NULL DEFAULT NULL,
                issued_at INT NOT NULL,
                expires_at INT NOT NULL,
                entered_at INT NULL DEFAULT NULL,
                session_expires_at INT NULL DEFAULT NULL,
                left_at INT NULL DEFAULT NULL,
                left_reason VARCHAR(16) NULL DEFAULT NULL,
                admin_uid BIGINT NULL DEFAULT NULL,
                admin_fp VARCHAR(32) NULL DEFAULT NULL,
                admin_floor BIGINT NULL DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY platform_admin_entries_token (token_hash),
                UNIQUE KEY platform_admin_entries_session (session_hash),
                KEY platform_admin_entries_target (target_tenant_id, issued_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_platform_admin_entries_add_identity($pdo, 'mysql');

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS platform_admin_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            admin_tenant_id INTEGER NOT NULL,
            admin_email TEXT NOT NULL,
            target_tenant_id INTEGER NOT NULL,
            mode TEXT NOT NULL,
            target_host TEXT NOT NULL,
            token_hash TEXT DEFAULT NULL,
            session_hash TEXT DEFAULT NULL,
            issued_at INTEGER NOT NULL,
            expires_at INTEGER NOT NULL,
            entered_at INTEGER DEFAULT NULL,
            session_expires_at INTEGER DEFAULT NULL,
            left_at INTEGER DEFAULT NULL,
            left_reason TEXT DEFAULT NULL,
            admin_uid INTEGER DEFAULT NULL,
            admin_fp TEXT DEFAULT NULL,
            admin_floor INTEGER DEFAULT NULL
        )'
    );
    flow_platform_admin_entries_add_identity($pdo, 'sqlite');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS platform_admin_entries_token ON platform_admin_entries (token_hash)');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS platform_admin_entries_session ON platform_admin_entries (session_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS platform_admin_entries_target ON platform_admin_entries (target_tenant_id, issued_at)');
}

/** Adminens kontoidentitet och gräns vid inträdet (admin_uid, admin_fp, admin_floor) på en redan skapad tabell. Bara ADD COLUMN, idempotent. */
function flow_platform_admin_entries_add_identity(PDO $pdo, string $driver): void
{
    foreach (['admin_uid' => 'BIGINT', 'admin_fp' => $driver === 'mysql' ? 'VARCHAR(32)' : 'TEXT', 'admin_floor' => 'BIGINT'] as $col => $type) {
        if (flow_sql_has_column($pdo, 'platform_admin_entries', $col)) {
            continue;
        }
        $alter = 'ALTER TABLE platform_admin_entries ADD COLUMN ' . $col . ' ' . $type . ' NULL DEFAULT NULL'; // namn ur kod
        if ($driver === 'mysql') {
            flow_mysql_exec_inplace($pdo, $alter);
        } else {
            $pdo->exec($alter);
        }
    }
}

/**
 * Bevis på godkända villkor vid inloggning (src/villkor.php, CLA-157), bara additivt. Idempotent. Ingen JSON, ingen IP, ingen e-post.
 * auth_terms_accepted: en rad per lyckad inloggning med tenant_id, användar-id, villkorsversion och tid.
 */
function flow_ensure_auth_terms_accepted(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_terms_accepted (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                terms_version VARCHAR(20) NOT NULL,
                accepted_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY auth_terms_accepted_tenant (tenant_id, auth_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_terms_accepted (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            auth_user_id INTEGER NOT NULL,
            terms_version TEXT NOT NULL,
            accepted_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS auth_terms_accepted_tenant ON auth_terms_accepted (tenant_id, auth_user_id)');
}

/**
 * Aktiveringslänk för ett nytt konto (src/account_invite.php), bara additivt. Idempotent. Ingen JSON. tenant_id utan standardvärde.
 * auth_account_invites: bara SHA-256 av token, engångs (used_at), tidsbegränsad (expires_at). Inte auth_password_resets,
 * som kräver satt lösenord och går via mejl.
 */
function flow_ensure_auth_account_invites(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_account_invites (
                token_hash CHAR(64) NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (token_hash),
                KEY auth_account_invites_user (auth_user_id, created_at),
                KEY auth_account_invites_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_account_invites (
            token_hash TEXT NOT NULL PRIMARY KEY,
            auth_user_id INTEGER NOT NULL,
            tenant_id INTEGER NOT NULL,
            expires_at TEXT NOT NULL,
            used_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS auth_account_invites_user ON auth_account_invites (auth_user_id, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS auth_account_invites_expires ON auth_account_invites (expires_at)');
}

/**
 * TOTP och reservkoder (src/mfa.php), bara additivt. Idempotent. Ingen JSON. tenant_id utan standardvärde.
 * auth_users får totp_secret och totp_pending (bara krypterade), totp_confirmed_at och totp_last_step (mot uppspelning).
 * auth_backup_codes: bara HMAC av koden, engångs (used_at).
 */
function flow_ensure_auth_totp(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_backup_codes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                auth_user_id INT UNSIGNED NOT NULL,
                code_hash CHAR(64) NOT NULL,
                used_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY auth_backup_codes_hash (code_hash),
                KEY auth_backup_codes_user (tenant_id, auth_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_backup_codes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                auth_user_id INTEGER NOT NULL,
                code_hash TEXT NOT NULL UNIQUE,
                used_at TEXT DEFAULT NULL,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS auth_backup_codes_user ON auth_backup_codes (tenant_id, auth_user_id)');
    }
    try {
        $pdo->query('SELECT id FROM auth_users WHERE 1 = 0')->closeCursor();
    } catch (Throwable) {
        return; // auth_users skapas av inloggningen (flow_ensure_users); kolumnerna läggs till vid nästa körning
    }
    flow_ensure_table_columns($pdo, 'auth_users', [
        'totp_secret' => $driver === 'mysql' ? 'VARCHAR(255) NULL DEFAULT NULL' : 'TEXT DEFAULT NULL',
        'totp_pending' => $driver === 'mysql' ? 'VARCHAR(255) NULL DEFAULT NULL' : 'TEXT DEFAULT NULL',
        'totp_confirmed_at' => $driver === 'mysql' ? 'DATETIME NULL DEFAULT NULL' : 'TEXT DEFAULT NULL',
        'totp_last_step' => $driver === 'mysql' ? 'BIGINT NULL DEFAULT NULL' : 'INTEGER DEFAULT NULL',
        'service_account' => $driver === 'mysql' ? 'TINYINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0', // tjänstekonto utan MFA-krav, sätts bara av kodflytten för delad agentkod
    ], $driver, true);
}

/**
 * Krypterade hemligheter per tenant (tenant_secrets). Idempotent. tenant_id INT NOT NULL.
 * Nonce och chiffertext som base64-text. Ingen klartext och ingen JSON-fil. Se src/tenant_secrets.php.
 */
function flow_ensure_tenant_secrets(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('tenant_secrets_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/tenant_secrets/TenantSecretsRepository.php';
    (new FlowTenantSecretsRepository($pdo))->ensure();
    $done[$pdo] = true;
}


/**
 * Hyra och hälsa per bakgrundsjobb (job_state). Idempotent, CREATE TABLE IF NOT EXISTS. tenant_id INT NOT NULL,
 * nyckel (tenant_id, job). Ingen JSON. Respekterar schema_ddl: är den av hoppas CREATE över av FlowTracePdo.
 * Se docs/bakgrundsjobb.md och src/jobs.php.
 */
function flow_ensure_job_state(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('job_state_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    require_once dirname(__DIR__) . '/jobs/JobStateRepository.php';
    (new FlowJobStateRepository($pdo))->ensure();
    $done[$pdo] = true;
}


/** Historik när en order får ägare från påminnelsens ansvarige. Idempotent. Ingen JSON-fil. */
function flow_ensure_order_owner_audit(PDO $pdo, string $driver): void
{
    flow_order_repository()->ensureOrderOwnerAudit($pdo, $driver);
}


/**
 * Ångra ägare, adress eller e-post på en påminnelse. Bara skalära kolumner.
 * Ingen JSON-kolumn och ingen JSON-fil.
 * Flaggan reminder_admin_audit_v1 och minnet hoppar över DDL på senare anrop.
 */
function flow_ensure_reminder_admin_audit(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('reminder_admin_audit');
    if (isset($done[$pdo])) {
        return;
    }
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_settings_value') && flow_settings_value($pdo, $driver, 'reminder_admin_audit_v1') === '1') {
        $done[$pdo] = true;

        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $GLOBALS['_FLOW_REMINDER_ADMIN_AUDIT_DDL'] = (int) ($GLOBALS['_FLOW_REMINDER_ADMIN_AUDIT_DDL'] ?? 0) + 1;
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS reminder_admin_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                reminder_id INT NOT NULL,
                action VARCHAR(32) NOT NULL,
                old_owner VARCHAR(191) NOT NULL DEFAULT \'\',
                new_owner VARCHAR(191) NOT NULL DEFAULT \'\',
                old_street VARCHAR(255) NOT NULL DEFAULT \'\',
                new_street VARCHAR(255) NOT NULL DEFAULT \'\',
                old_zip VARCHAR(16) NOT NULL DEFAULT \'\',
                new_zip VARCHAR(16) NOT NULL DEFAULT \'\',
                old_city VARCHAR(191) NOT NULL DEFAULT \'\',
                new_city VARCHAR(191) NOT NULL DEFAULT \'\',
                contact_id VARCHAR(32) NOT NULL DEFAULT \'\',
                old_contact_street VARCHAR(255) NOT NULL DEFAULT \'\',
                old_contact_zip VARCHAR(16) NOT NULL DEFAULT \'\',
                old_contact_city VARCHAR(191) NOT NULL DEFAULT \'\',
                new_contact_street VARCHAR(255) NOT NULL DEFAULT \'\',
                new_contact_zip VARCHAR(16) NOT NULL DEFAULT \'\',
                new_contact_city VARCHAR(191) NOT NULL DEFAULT \'\',
                old_email VARCHAR(191) NOT NULL DEFAULT \'\',
                new_email VARCHAR(191) NOT NULL DEFAULT \'\',
                undone TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY reminder_admin_audit_reminder (reminder_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS reminder_admin_audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                reminder_id INTEGER NOT NULL,
                action TEXT NOT NULL,
                old_owner TEXT NOT NULL DEFAULT \'\',
                new_owner TEXT NOT NULL DEFAULT \'\',
                old_street TEXT NOT NULL DEFAULT \'\',
                new_street TEXT NOT NULL DEFAULT \'\',
                old_zip TEXT NOT NULL DEFAULT \'\',
                new_zip TEXT NOT NULL DEFAULT \'\',
                old_city TEXT NOT NULL DEFAULT \'\',
                new_city TEXT NOT NULL DEFAULT \'\',
                contact_id TEXT NOT NULL DEFAULT \'\',
                old_contact_street TEXT NOT NULL DEFAULT \'\',
                old_contact_zip TEXT NOT NULL DEFAULT \'\',
                old_contact_city TEXT NOT NULL DEFAULT \'\',
                new_contact_street TEXT NOT NULL DEFAULT \'\',
                new_contact_zip TEXT NOT NULL DEFAULT \'\',
                new_contact_city TEXT NOT NULL DEFAULT \'\',
                old_email TEXT NOT NULL DEFAULT \'\',
                new_email TEXT NOT NULL DEFAULT \'\',
                undone INTEGER NOT NULL DEFAULT 0
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS reminder_admin_audit_reminder ON reminder_admin_audit (reminder_id)');
    }
    $emailCol = $driver === 'mysql' ? "VARCHAR(191) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''";
    flow_ensure_table_columns($pdo, 'reminder_admin_audit', [
        'old_email' => $emailCol,
        'new_email' => $emailCol,
    ], $driver);
    if (function_exists('flow_settings_put')) {
        flow_settings_put($pdo, $driver, 'reminder_admin_audit_v1', '1');
    }
    $done[$pdo] = true;
}

/** Att mobilfältet på en order ändrades. Bara id, bolag och orsak. Ingen JSON-fil och inget nummer. */
function flow_ensure_order_mobil_audit(PDO $pdo, string $driver): void
{
    flow_order_repository()->ensureOrderMobilAudit($pdo, $driver);
}


/** På/av per notis till slutkund. Idempotent. Ingen JSON-fil. */
function flow_ensure_notis_switches(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS notis_switches (
                notis_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                updated_at DATETIME NOT NULL,
                updated_by VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, notis_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['notis_switches']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notis_switches (
            notis_id TEXT NOT NULL,
            tenant_id INTEGER NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            updated_at TEXT NOT NULL,
            updated_by TEXT NOT NULL DEFAULT \'\',
            PRIMARY KEY (tenant_id, notis_id)
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['notis_switches']);
}

/**
 * Tidpunkt per notisrad. Ingen kundadress.
 * ok=0 är ett misslyckat försök. is_test=1 är en testkopia, inte ett kundutskick.
 */
function flow_ensure_notis_sends(PDO $pdo, string $driver): void
{
    if (empty($GLOBALS['_FLOW_NOTIS_SEND_DDL']) && function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS notis_sends (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                notis_id VARCHAR(64) NOT NULL,
                sent_at DATETIME NOT NULL,
                ok TINYINT(1) NOT NULL DEFAULT 1,
                is_test TINYINT(1) NOT NULL DEFAULT 0,
                why VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY notis_sends_id_at (notis_id, sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['notis_sends']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notis_sends (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            notis_id TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            ok INTEGER NOT NULL DEFAULT 1,
            is_test INTEGER NOT NULL DEFAULT 0,
            why TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS notis_sends_id_at ON notis_sends (notis_id, sent_at)');
    flow_ensure_tenant_indexes($pdo, $driver, ['notis_sends']);
}

/**
 * En rad per dag så morgonvakten bara körs en gång.
 */
function flow_ensure_quote_watchdog(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS quote_watchdog (
                day CHAR(10) NOT NULL,
                tenant_id INT NOT NULL,
                ran_at INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        flow_ensure_tenant_indexes($pdo, $driver, ['quote_watchdog']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS quote_watchdog (
            day TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            ran_at INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['quote_watchdog']);
}

/**
 * Ångring av ett Skickat-håll. En rad per omprövning. Ingen JSON-fil.
 */
function flow_ensure_sent_hold_undo(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS sent_hold_undo (undo_id CHAR(16) NOT NULL, tenant_id INT NOT NULL, at VARCHAR(40) NOT NULL, undone TINYINT NOT NULL DEFAULT 0, payload MEDIUMTEXT NOT NULL, PRIMARY KEY (undo_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        flow_ensure_tenant_indexes($pdo, $driver, ['sent_hold_undo']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sent_hold_undo (
            undo_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            at TEXT NOT NULL,
            undone INTEGER NOT NULL DEFAULT 0,
            payload TEXT NOT NULL
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['sent_hold_undo']);
}

/**
 * Senaste härledda utskick, högst 200 rader. Tick skriver. Sidan läser.
 * Ingen kundadress.
 */
function flow_ensure_notis_history(PDO $pdo, string $driver): void
{
    if (empty($GLOBALS['_FLOW_NOTIS_SEND_DDL']) && function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS notis_history (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                notis_id VARCHAR(64) NOT NULL,
                sent_at DATETIME NOT NULL,
                ok TINYINT(1) NOT NULL DEFAULT 1,
                is_test TINYINT(1) NOT NULL DEFAULT 0,
                why VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY notis_history_at (sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['notis_history']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notis_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            notis_id TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            ok INTEGER NOT NULL DEFAULT 1,
            is_test INTEGER NOT NULL DEFAULT 0,
            why TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS notis_history_at ON notis_history (sent_at)');
    flow_ensure_tenant_indexes($pdo, $driver, ['notis_history']);
}

/** Varför en lokal Fortnox-order släpptes. Bara nummer och orsak, inga kunduppgifter. */
function flow_ensure_fortnox_order_audit(PDO $pdo, string $driver): void
{
    flow_order_repository()->ensureFortnoxOrderAudit($pdo, $driver);
}


/** Markör för inbox.branch_hs_sync. En rad. Ingen ny JSON-fil när SQL finns. */
/** Graph-webhookens kö. En rad per bolag och meddelande-id. Ingen JSON-fil. */
function flow_ensure_graph_hook_queue(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS graph_hook_queue (
                idem_key CHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                company VARCHAR(32) NOT NULL,
                message_id TEXT NOT NULL,
                queued_at DATETIME NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                PRIMARY KEY (idem_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS graph_hook_queue (
                idem_key TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                company TEXT NOT NULL,
                message_id TEXT NOT NULL,
                queued_at TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0
            )'
        );
    }
    $attempts = $driver === 'mysql' ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
    flow_ensure_table_columns($pdo, 'graph_hook_queue', ['attempts' => $attempts], $driver);
    flow_ensure_tenant_indexes($pdo, $driver, ['graph_hook_queue']);
}
