<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/esign_ext.php';

/**
 * SQL for e-signering v2: signatarer, falt, bevislogg, hash och sparr.
 * Tabellerna skapas har, inte i src/db.php. Lasning far inte ge 500
 * om tabellen saknas. DDL kor bara nar schemat far andras (inte sid-GET).
 */

/** Tabellerna som skapas här. Fas 4: tenant-tabeller, indexet med tenant_id först läggs när de skapas. */
const FLOW_ESIGN_STORE_TABLES = [
    'esign_signers', 'esign_fields', 'esign_events', 'esign_meta', 'esign_rate', 'esign_nonce', 'esign_reminders', 'esign_otp',
    'esign_templates', 'esign_template_signers', 'esign_template_fields', 'esign_sent_check',
];

function flow_esign_store_pdo(): ?PDO
{
    if (!function_exists('flow_data_pdo')) {
        return null;
    }
    try {
        $pdo = flow_data_pdo();
    } catch (Throwable) {
        return null;
    }

    return $pdo instanceof PDO ? $pdo : null;
}

function flow_esign_sql_ident(PDO $pdo, string $name): string
{
    if (function_exists('flow_migrate_ident')) {
        return flow_migrate_ident($pdo, $name);
    }
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
        throw new RuntimeException('Ogiltigt namn.');
    }

    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' . $name . '`' : '"' . $name . '"';
}

function flow_esign_store_ddl_allowed(): bool
{
    if (function_exists('flow_pdo_tx_busy')) {
        $pdo = flow_esign_store_pdo();
        if ($pdo instanceof PDO && flow_pdo_tx_busy($pdo)) {
            return false;
        }
    }
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi !== 'cli' && $sapi !== 'phpdbg' && ($method === 'GET' || $method === 'HEAD') && empty($GLOBALS['_FLOW_TICK']) && empty($GLOBALS['_FLOW_SCHEMA_DDL'])) {
        return false;
    }

    return true;
}

function flow_esign_store_ensure(?PDO $pdo = null): void
{
    $done = flow_pdo_cache('esign_store_ensure');
    $pdo = $pdo instanceof PDO ? $pdo : flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    if (isset($done[$pdo])) {
        return;
    }
    if (!flow_esign_store_ddl_allowed()) {
        return;
    }
    $done[$pdo] = true;
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    try {
        if ($mysql) {
            flow_esign_store_mysql($pdo);
        } else {
            flow_esign_store_sqlite($pdo);
        }
        flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', FLOW_ESIGN_STORE_TABLES);
    } catch (Throwable) {
        unset($done[$pdo]);
    }
}

function flow_esign_store_mysql(PDO $pdo): void
{
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_signers (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id INT NOT NULL,
            doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
            order_no INT NOT NULL DEFAULT 1,
            name VARCHAR(160) NOT NULL DEFAULT \'\',
            email VARCHAR(160) NOT NULL DEFAULT \'\',
            phone VARCHAR(40) NOT NULL DEFAULT \'\',
            role VARCHAR(16) NOT NULL DEFAULT \'signer\',
            status VARCHAR(24) NOT NULL DEFAULT \'draft\',
            token CHAR(32) NOT NULL DEFAULT \'\',
            sent_at VARCHAR(40) NOT NULL DEFAULT \'\',
            opened_at VARCHAR(40) NOT NULL DEFAULT \'\',
            viewed_at VARCHAR(40) NOT NULL DEFAULT \'\',
            signed_at VARCHAR(40) NOT NULL DEFAULT \'\',
            declined_at VARCHAR(40) NOT NULL DEFAULT \'\',
            decline_reason VARCHAR(300) NOT NULL DEFAULT \'\',
            ip VARCHAR(64) NOT NULL DEFAULT \'\',
            ua VARCHAR(255) NOT NULL DEFAULT \'\',
            method VARCHAR(24) NOT NULL DEFAULT \'\',
            consent_text VARCHAR(500) NOT NULL DEFAULT \'\',
            otp_verified_at VARCHAR(40) NOT NULL DEFAULT \'\',
            require_otp TINYINT(1) NOT NULL DEFAULT 0,
            created_at VARCHAR(40) NOT NULL DEFAULT \'\',
            PRIMARY KEY (id),
            UNIQUE KEY esign_signers_token (token),
            KEY esign_signers_doc (doc_token)
        ) ' . $engine
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_fields (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id INT NOT NULL,
            doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
            signer_id INT UNSIGNED NOT NULL DEFAULT 0,
            page INT NOT NULL DEFAULT 1,
            x DOUBLE NOT NULL DEFAULT 0,
            y DOUBLE NOT NULL DEFAULT 0,
            w DOUBLE NOT NULL DEFAULT 0,
            h DOUBLE NOT NULL DEFAULT 0,
            unit VARCHAR(8) NOT NULL DEFAULT \'pct\',
            type VARCHAR(16) NOT NULL DEFAULT \'signature\',
            required TINYINT(1) NOT NULL DEFAULT 1,
            value TEXT NULL,
            label VARCHAR(80) NOT NULL DEFAULT \'\',
            PRIMARY KEY (id),
            KEY esign_fields_doc (doc_token)
        ) ' . $engine
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_events (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id INT NOT NULL,
            doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
            signer_id INT UNSIGNED NULL,
            event VARCHAR(32) NOT NULL DEFAULT \'\',
            at VARCHAR(40) NOT NULL DEFAULT \'\',
            ip VARCHAR(64) NOT NULL DEFAULT \'\',
            ua VARCHAR(255) NOT NULL DEFAULT \'\',
            method VARCHAR(24) NOT NULL DEFAULT \'\',
            actor VARCHAR(80) NOT NULL DEFAULT \'\',
            detail VARCHAR(300) NOT NULL DEFAULT \'\',
            PRIMARY KEY (id),
            KEY esign_events_doc (doc_token, id)
        ) ' . $engine
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_meta (
            doc_token VARCHAR(80) NOT NULL,
            tenant_id INT NOT NULL,
            upload_sha256 CHAR(64) NOT NULL DEFAULT \'\',
            normalized_sha256 CHAR(64) NOT NULL DEFAULT \'\',
            signed_sha256 CHAR(64) NOT NULL DEFAULT \'\',
            company VARCHAR(16) NOT NULL DEFAULT \'\',
            signed_link_expires_at VARCHAR(40) NOT NULL DEFAULT \'\',
            page_count INT NOT NULL DEFAULT 0,
            v2 TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (doc_token)
        ) ' . $engine
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_rate (
            bucket CHAR(64) NOT NULL,
            tenant_id INT NOT NULL,
            window_start VARCHAR(40) NOT NULL DEFAULT \'\',
            hits INT NOT NULL DEFAULT 0,
            PRIMARY KEY (bucket)
        ) ' . $engine
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_nonce (
            nonce CHAR(64) NOT NULL,
            tenant_id INT NOT NULL,
            doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
            signer_token VARCHAR(64) NOT NULL DEFAULT \'\',
            expires_at VARCHAR(40) NOT NULL DEFAULT \'\',
            PRIMARY KEY (nonce)
        ) ' . $engine
    );
    flow_esign_store_phase_b($pdo);
}

function flow_esign_store_sqlite(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_signers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            order_no INTEGER NOT NULL DEFAULT 1,
            name TEXT NOT NULL DEFAULT \'\',
            email TEXT NOT NULL DEFAULT \'\',
            phone TEXT NOT NULL DEFAULT \'\',
            role TEXT NOT NULL DEFAULT \'signer\',
            status TEXT NOT NULL DEFAULT \'draft\',
            token TEXT NOT NULL DEFAULT \'\',
            sent_at TEXT NOT NULL DEFAULT \'\',
            opened_at TEXT NOT NULL DEFAULT \'\',
            viewed_at TEXT NOT NULL DEFAULT \'\',
            signed_at TEXT NOT NULL DEFAULT \'\',
            declined_at TEXT NOT NULL DEFAULT \'\',
            decline_reason TEXT NOT NULL DEFAULT \'\',
            ip TEXT NOT NULL DEFAULT \'\',
            ua TEXT NOT NULL DEFAULT \'\',
            method TEXT NOT NULL DEFAULT \'\',
            consent_text TEXT NOT NULL DEFAULT \'\',
            otp_verified_at TEXT NOT NULL DEFAULT \'\',
            require_otp INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS esign_signers_token ON esign_signers (token)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_signers_doc ON esign_signers (doc_token)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_fields (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            signer_id INTEGER NOT NULL DEFAULT 0,
            page INTEGER NOT NULL DEFAULT 1,
            x REAL NOT NULL DEFAULT 0,
            y REAL NOT NULL DEFAULT 0,
            w REAL NOT NULL DEFAULT 0,
            h REAL NOT NULL DEFAULT 0,
            unit TEXT NOT NULL DEFAULT \'pct\',
            type TEXT NOT NULL DEFAULT \'signature\',
            required INTEGER NOT NULL DEFAULT 1,
            value TEXT,
            label TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_fields_doc ON esign_fields (doc_token)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            signer_id INTEGER,
            event TEXT NOT NULL DEFAULT \'\',
            at TEXT NOT NULL DEFAULT \'\',
            ip TEXT NOT NULL DEFAULT \'\',
            ua TEXT NOT NULL DEFAULT \'\',
            method TEXT NOT NULL DEFAULT \'\',
            actor TEXT NOT NULL DEFAULT \'\',
            detail TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_events_doc ON esign_events (doc_token, id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_meta (
            doc_token TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            upload_sha256 TEXT NOT NULL DEFAULT \'\',
            normalized_sha256 TEXT NOT NULL DEFAULT \'\',
            signed_sha256 TEXT NOT NULL DEFAULT \'\',
            company TEXT NOT NULL DEFAULT \'\',
            signed_link_expires_at TEXT NOT NULL DEFAULT \'\',
            page_count INTEGER NOT NULL DEFAULT 0,
            v2 INTEGER NOT NULL DEFAULT 1
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_rate (
            bucket TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            window_start TEXT NOT NULL DEFAULT \'\',
            hits INTEGER NOT NULL DEFAULT 0
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_nonce (
            nonce TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            signer_token TEXT NOT NULL DEFAULT \'\',
            expires_at TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_esign_store_phase_b($pdo);
}

function flow_esign_store_has_column(PDO $pdo, string $table, string $column): bool
{
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM ' . flow_esign_sql_ident($pdo, $table));
            foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
                if (is_array($col) && strcasecmp((string) ($col['Field'] ?? ''), $column) === 0) {
                    return true;
                }
            }

            return false;
        }
        $stmt = $pdo->query('PRAGMA table_info(' . flow_esign_sql_ident($pdo, $table) . ')');
        foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
            if (is_array($col) && strcasecmp((string) ($col['name'] ?? ''), $column) === 0) {
                return true;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return false;
}

/**
 * Tabeller for paminnelser, SMS-kod, mallar och sen Skickat-koll.
 * Korrs efter grundtabellerna. Befintliga rader far default.
 */
function flow_esign_store_phase_b(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    if (!flow_esign_store_has_column($pdo, 'esign_signers', 'require_otp')) {
        $type = $mysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
        $pdo->exec('ALTER TABLE ' . flow_esign_sql_ident($pdo, 'esign_signers') . ' ADD COLUMN require_otp ' . $type);
    }
    if ($mysql) {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_reminders (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                signer_id INT UNSIGNED NOT NULL DEFAULT 0,
                reminder_no INT NOT NULL DEFAULT 1,
                doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
                status VARCHAR(16) NOT NULL DEFAULT \'\',
                at VARCHAR(40) NOT NULL DEFAULT \'\',
                queue_id VARCHAR(40) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                UNIQUE KEY esign_reminders_once (signer_id, reminder_no),
                KEY esign_reminders_doc (doc_token)
            ) ' . $engine
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_otp (
                signer_id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                code_hash VARCHAR(255) NOT NULL DEFAULT \'\',
                expires_at VARCHAR(40) NOT NULL DEFAULT \'\',
                attempts INT NOT NULL DEFAULT 0,
                sent_at VARCHAR(40) NOT NULL DEFAULT \'\',
                PRIMARY KEY (signer_id)
            ) ' . $engine
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_templates (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                name VARCHAR(160) NOT NULL DEFAULT \'\',
                company VARCHAR(16) NOT NULL DEFAULT \'\',
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at VARCHAR(40) NOT NULL DEFAULT \'\',
                title VARCHAR(200) NOT NULL DEFAULT \'\',
                filename VARCHAR(180) NOT NULL DEFAULT \'\',
                pdf MEDIUMBLOB NULL,
                archived_at VARCHAR(40) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY esign_templates_company (company)
            ) ' . $engine
        );
        // Mallar döljs i stället för att raderas. Befintliga tabeller får kolumnen additivt.
        if (!flow_esign_store_has_column($pdo, 'esign_templates', 'archived_at')) {
            $tbl = flow_esign_sql_ident($pdo, 'esign_templates');
            $alter = 'ALTER TABLE ' . $tbl . ' ADD COLUMN archived_at VARCHAR(40) NOT NULL DEFAULT \'\''; // namn ur kod
            $pdo->exec($alter);
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_template_signers (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                template_id INT UNSIGNED NOT NULL DEFAULT 0,
                order_no INT NOT NULL DEFAULT 1,
                role VARCHAR(16) NOT NULL DEFAULT \'signer\',
                require_otp TINYINT(1) NOT NULL DEFAULT 0,
                email VARCHAR(160) NOT NULL DEFAULT \'\',
                name VARCHAR(160) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY esign_template_signers_tpl (template_id)
            ) ' . $engine
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_template_fields (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                template_id INT UNSIGNED NOT NULL DEFAULT 0,
                signer_order INT NOT NULL DEFAULT 1,
                page INT NOT NULL DEFAULT 1,
                x DOUBLE NOT NULL DEFAULT 0,
                y DOUBLE NOT NULL DEFAULT 0,
                w DOUBLE NOT NULL DEFAULT 0,
                h DOUBLE NOT NULL DEFAULT 0,
                unit VARCHAR(8) NOT NULL DEFAULT \'pct\',
                type VARCHAR(16) NOT NULL DEFAULT \'signature\',
                required TINYINT(1) NOT NULL DEFAULT 1,
                label VARCHAR(80) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY esign_template_fields_tpl (template_id)
            ) ' . $engine
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS esign_sent_check (
                ref VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                doc_token VARCHAR(80) NOT NULL DEFAULT \'\',
                signer_id INT UNSIGNED NOT NULL DEFAULT 0,
                mailbox VARCHAR(160) NOT NULL DEFAULT \'\',
                created_at VARCHAR(40) NOT NULL DEFAULT \'\',
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                PRIMARY KEY (ref)
            ) ' . $engine
        );
        flow_esign_store_label_columns($pdo);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_reminders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            signer_id INTEGER NOT NULL DEFAULT 0,
            reminder_no INTEGER NOT NULL DEFAULT 1,
            doc_token TEXT NOT NULL DEFAULT \'\',
            status TEXT NOT NULL DEFAULT \'\',
            at TEXT NOT NULL DEFAULT \'\',
            queue_id TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS esign_reminders_once ON esign_reminders (signer_id, reminder_no)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_reminders_doc ON esign_reminders (doc_token)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_otp (
            signer_id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            code_hash TEXT NOT NULL DEFAULT \'\',
            expires_at TEXT NOT NULL DEFAULT \'\',
            attempts INTEGER NOT NULL DEFAULT 0,
            sent_at TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            name TEXT NOT NULL DEFAULT \'\',
            company TEXT NOT NULL DEFAULT \'\',
            created_by TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL DEFAULT \'\',
            title TEXT NOT NULL DEFAULT \'\',
            filename TEXT NOT NULL DEFAULT \'\',
            pdf BLOB,
            archived_at TEXT NOT NULL DEFAULT \'\'
        )'
    );
    if (!flow_esign_store_has_column($pdo, 'esign_templates', 'archived_at')) {
        $pdo->exec('ALTER TABLE esign_templates ADD COLUMN archived_at TEXT NOT NULL DEFAULT \'\'');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_templates_company ON esign_templates (company)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_template_signers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            template_id INTEGER NOT NULL DEFAULT 0,
            order_no INTEGER NOT NULL DEFAULT 1,
            role TEXT NOT NULL DEFAULT \'signer\',
            require_otp INTEGER NOT NULL DEFAULT 0,
            email TEXT NOT NULL DEFAULT \'\',
            name TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_template_signers_tpl ON esign_template_signers (template_id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_template_fields (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            template_id INTEGER NOT NULL DEFAULT 0,
            signer_order INTEGER NOT NULL DEFAULT 1,
            page INTEGER NOT NULL DEFAULT 1,
            x REAL NOT NULL DEFAULT 0,
            y REAL NOT NULL DEFAULT 0,
            w REAL NOT NULL DEFAULT 0,
            h REAL NOT NULL DEFAULT 0,
            unit TEXT NOT NULL DEFAULT \'pct\',
            type TEXT NOT NULL DEFAULT \'signature\',
            required INTEGER NOT NULL DEFAULT 1,
            label TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS esign_template_fields_tpl ON esign_template_fields (template_id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS esign_sent_check (
            ref TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            doc_token TEXT NOT NULL DEFAULT \'\',
            signer_id INTEGER NOT NULL DEFAULT 0,
            mailbox TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL DEFAULT \'\',
            status TEXT NOT NULL DEFAULT \'pending\'
        )'
    );
    flow_esign_store_label_columns($pdo);
}

/**
 * Fältetikett (KOM-167): additiv kolumn i båda fälttabellerna, även för tabeller som skapades före etiketten.
 * Idempotent. Ändrar ingen befintlig kolumn.
 */
function flow_esign_store_label_columns(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $type = $mysql ? 'VARCHAR(80) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'';
    foreach (['esign_fields', 'esign_template_fields'] as $table) {
        if (!flow_esign_store_has_column($pdo, $table, 'label')) {
            $alter = 'ALTER TABLE ' . flow_esign_sql_ident($pdo, $table) . ' ADD COLUMN label ' . $type; // namn ur kod
            try {
                $pdo->exec($alter);
            } catch (Throwable $e) {
                // En parallell förfrågan kan ha hunnit före: kasta bara vidare om kolumnen fortfarande saknas.
                if (!flow_esign_store_has_column($pdo, $table, 'label')) {
                    throw $e;
                }
            }
        }
    }
}

function flow_esign_store_tick(): void
{
    try {
        $pdo = flow_esign_store_pdo();
        if ($pdo instanceof PDO) {
            flow_esign_store_ensure($pdo);
        }
        $file = __DIR__ . '/esign_reminders.php';
        if (is_file($file)) {
            require_once $file;
        }
        if (function_exists('flow_esign_reminders_tick')) {
            flow_esign_reminders_tick($pdo instanceof PDO ? $pdo : null);
        }
    } catch (Throwable) {
    }
}

function flow_esign_is_v2(array $doc): bool
{
    if (empty($doc['esign_v2'])) {
        return false;
    }

    $legacy = flow_esign_ext('legacy_doc');

    return $legacy === null || !$legacy($doc);
}

/** Dokument som kunden uttryckligen spärrat från e-signering v2 (krok v2_refused). Övriga äldre dokument (legacy_doc) berörs inte. */
function flow_esign_v2_refused(array $doc): bool
{
    $refused = flow_esign_ext('v2_refused');

    return $refused !== null && $refused($doc) === true;
}

/**
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function flow_esign_v2_after_create(array $doc): array
{
    try {
        $doc['esign_v2'] = 1;
        $company = '';
        if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_normalize_company')) {
            $company = (string) (flow_normalize_company($_SESSION['flow_company'] ?? null) ?? '');
        }
        if ($company !== '') {
            $doc['company'] = $company;
        }
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
        if ($token !== '' && function_exists('fullmakt_save_pending') && strtolower((string) ($doc['status'] ?? '')) !== 'signed') {
            fullmakt_save_pending($doc);
        }
        flow_esign_store_ensure();
        if ($token !== '') {
            flow_esign_meta_put($token, [
                'upload_sha256' => (string) ($doc['upload_sha256'] ?? ''),
                'normalized_sha256' => (string) ($doc['normalized_sha256'] ?? ''),
                'company' => $company,
                'page_count' => (int) ($doc['page_count'] ?? 0),
                'v2' => 1,
            ]);
            if (flow_esign_signers($token) === []) {
                flow_esign_signer_insert([
                    'doc_token' => $token,
                    'order_no' => 1,
                    'name' => (string) ($doc['namn'] ?? $doc['invite_namn'] ?? ''),
                    'email' => (string) ($doc['epost'] ?? $doc['invite_epost'] ?? ''),
                    'role' => 'signer',
                    'status' => 'draft',
                ]);
            }
            $events = __DIR__ . '/esign_events.php';
            if (is_file($events)) {
                require_once $events;
            }
            if (function_exists('flow_esign_event')) {
                flow_esign_event_once($token, null, 'created', ['detail' => (string) ($doc['title'] ?? '')]);
            }
        }
    } catch (Throwable) {
    }

    return $doc;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_esign_signer_insert(array $row): array
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    flow_esign_store_ensure($pdo);
    $token = strtolower(preg_replace('/[^a-f0-9]/', '', (string) ($row['token'] ?? '')) ?? '');
    if (strlen($token) !== 32) {
        $token = bin2hex(random_bytes(16));
    }
    $role = (string) ($row['role'] ?? 'signer') === 'viewer' ? 'viewer' : 'signer';
    $order = (int) ($row['order_no'] ?? 1);
    if ($order < 1) {
        $order = 1;
    }
    if ($order > 50) {
        $order = 50;
    }
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $table = flow_esign_sql_ident($pdo, 'esign_signers');
    $stmt = $pdo->prepare(
        'INSERT INTO ' . $table . ' (tenant_id, doc_token, order_no, name, email, phone, role, status, token, sent_at, opened_at, viewed_at, signed_at, declined_at, decline_reason, ip, ua, method, consent_text, otp_verified_at, require_otp, created_at) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
        (string) ($row['doc_token'] ?? ''),
        $order,
        flow_esign_clip((string) ($row['name'] ?? ''), 160),
        flow_esign_clip((string) ($row['email'] ?? ''), 160),
        flow_esign_clip((string) ($row['phone'] ?? ''), 40),
        $role,
        flow_esign_clip((string) ($row['status'] ?? 'draft'), 24),
        $token,
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        !empty($row['require_otp']) ? 1 : 0,
        $now,
    ]);
    $id = (int) $pdo->lastInsertId();

    return flow_esign_signer_by_id($id) ?? [];
}

function flow_esign_clip(string $value, int $max): string
{
    $value = trim(str_replace(["\r", "\n", "\0"], ' ', $value));
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }

    return substr($value, 0, $max);
}

/**
 * @return list<array<string, mixed>>
 */
function flow_esign_signers(string $docToken): array
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return [];
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ? ORDER BY order_no ASC, id ASC';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $docToken]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    } catch (Throwable) {
        return [];
    }
}

/**
 * @return array<string, mixed>|null
 */
function flow_esign_signer_by_id(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND id = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * @return array<string, mixed>|null
 */
function flow_esign_signer_by_token(string $token): ?array
{
    $token = strtolower(preg_replace('/[^a-f0-9]/', '', $token) ?? '');
    if (strlen($token) !== 32) {
        return null;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND token = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * @param array<string, mixed> $fields
 */
function flow_esign_signer_update(int $id, array $fields): void
{
    if ($id < 1 || $fields === []) {
        return;
    }
    $allowed = [
        'order_no', 'name', 'email', 'phone', 'role', 'status', 'sent_at', 'opened_at', 'viewed_at',
        'signed_at', 'declined_at', 'decline_reason', 'ip', 'ua', 'method', 'consent_text', 'otp_verified_at', 'require_otp',
    ];
    $sets = [];
    $vals = [];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $fields)) {
            continue;
        }
        $sets[] = $key . ' = ?';
        $vals[] = $fields[$key];
    }
    if ($sets === []) {
        return;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    $vals[] = flow_tenant_param();
    $vals[] = $id;
    $table = flow_esign_sql_ident($pdo, 'esign_signers');
    $tenantSql = 'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE tenant_id = ? AND id = ?';
    $stmt = $pdo->prepare($tenantSql);
    $stmt->execute($vals);
}

function flow_esign_signers_delete_doc(string $docToken): void
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    flow_esign_store_ensure($pdo);
    $table = flow_esign_sql_ident($pdo, 'esign_signers');
    $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ?';
    $stmt = $pdo->prepare($tenantSql);
    $stmt->execute([flow_tenant_param(), $docToken]);
}

/**
 * @return list<array<string, mixed>>
 */
function flow_esign_fields(string $docToken): array
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return [];
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $table = flow_esign_sql_ident($pdo, 'esign_fields');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ? ORDER BY page ASC, id ASC';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $docToken]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    } catch (Throwable) {
        return [];
    }
}

/**
 * Ersätter dokumentets fält i en transaktion: ett misslyckat INSERT lämnar de gamla fälten kvar.
 * Är en transaktion redan öppen används en savepoint. Med $onlyIfStatus läses dokumentets status
 * (med radlås på MySQL) i samma transaktion, och ingenting skrivs om statusen är en annan,
 * så att fält aldrig ändras på ett dokument som skickats medan någon sparar.
 *
 * @param list<array<string, mixed>> $fields
 * @return bool false när statusvillkoret inte höll (inget skrevs)
 */
function flow_esign_fields_replace(string $docToken, array $fields, ?string $onlyIfStatus = null): bool
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    // Med statusvillkor betyder false bara «statusen höll inte / raden saknas». Saknad token eller PDO är ett fel
    // (kastas), så att anroparen inte tolkar det som ett skickat dokument och går vidare.
    if ($docToken === '') {
        if ($onlyIfStatus !== null) {
            throw new RuntimeException('Dokument saknas för fältsparande');
        }

        return true;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        if ($onlyIfStatus !== null) {
            throw new RuntimeException('Ingen databas för fältsparande');
        }

        return true;
    }
    flow_esign_store_ensure($pdo);
    $table = flow_esign_sql_ident($pdo, 'esign_fields');
    // Tabeller som ännu inte migrerats saknar label: spara då utan den i stället för att tappa alla fält.
    $hasLabel = flow_esign_store_has_column($pdo, 'esign_fields', 'label');
    $nested = $pdo->inTransaction();
    if ($nested) {
        $pdo->exec('SAVEPOINT esign_fields_replace');
    } else {
        $pdo->beginTransaction();
    }
    try {
        if ($onlyIfStatus !== null) {
            $now = flow_esign_doc_status_locked($pdo, $docToken);
            // Fail-closed: saknad rad (null) eller annan status skriver ingenting. Läsfel kastas och rullar tillbaka i catch.
            if ($now === null || $now !== strtolower(trim($onlyIfStatus))) {
                if ($nested) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT esign_fields_replace');
                    $pdo->exec('RELEASE SAVEPOINT esign_fields_replace');
                } else {
                    $pdo->rollBack();
                }

                return false;
            }
        }
        $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ?';
        $pdo->prepare($tenantSql)->execute([flow_tenant_param(), $docToken]);
        $ins = $pdo->prepare(
            'INSERT INTO ' . $table . ' (tenant_id, doc_token, signer_id, page, x, y, w, h, unit, type, required, value' . ($hasLabel ? ', label' : '') . ') VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?,?,?' . ($hasLabel ? ',?' : '') . ')'
        );
        $types = ['signature', 'name', 'date', 'text', 'checkbox'];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = strtolower(trim((string) ($field['type'] ?? 'signature')));
            if (!in_array($type, $types, true)) {
                continue;
            }
            $page = (int) ($field['page'] ?? 1);
            if ($page < 1) {
                $page = 1;
            }
            if ($page > 200) {
                $page = 200;
            }
            $row = [
                $docToken,
                (int) ($field['signer_id'] ?? 0),
                $page,
                (float) ($field['x'] ?? 0),
                (float) ($field['y'] ?? 0),
                (float) ($field['w'] ?? 0),
                (float) ($field['h'] ?? 0),
                ((string) ($field['unit'] ?? 'pct')) === 'pt' ? 'pt' : 'pct',
                $type,
                empty($field['required']) ? 0 : 1,
                flow_esign_clip((string) ($field['value'] ?? ''), 500),
            ];
            if ($hasLabel) {
                $row[] = flow_esign_clip((string) ($field['label'] ?? ''), 80);
            }
            $ins->execute($row);
        }
        if ($nested) {
            $pdo->exec('RELEASE SAVEPOINT esign_fields_replace');
        } else {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        try {
            if ($nested) {
                $pdo->exec('ROLLBACK TO SAVEPOINT esign_fields_replace');
                $pdo->exec('RELEASE SAVEPOINT esign_fields_replace');
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
        }
        throw $e;
    }

    return true;
}

/** Dokumentets status (gemener) ur fullmakt_docs, med radlås på MySQL. Null när raden saknas. Läsfel kastas vidare. */
function flow_esign_doc_status_locked(PDO $pdo, string $docToken): ?string
{
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $docs = flow_esign_sql_ident($pdo, 'fullmakt_docs');
    $sql = 'SELECT status FROM ' . $docs . ' WHERE tenant_id = ? AND token = ?' . $lock;
    $stmt = $pdo->prepare($sql);
    $stmt->execute([flow_tenant_param(), $docToken]);
    $value = $stmt->fetchColumn();

    return is_string($value) && $value !== '' ? strtolower(trim($value)) : null;
}

function flow_esign_field_set_value(int $id, string $value, ?string $docToken = null): void
{
    if ($id < 1) {
        return;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $table = flow_esign_sql_ident($pdo, 'esign_fields');
        $tenantSql = 'UPDATE ' . $table . ' SET value = ? WHERE tenant_id = ? AND id = ?';
        $args = [flow_esign_clip($value, 500), flow_tenant_param(), $id];
        if ($docToken !== null) {
            $tenantSql .= ' AND doc_token = ?';
            $args[] = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
        }
        $pdo->prepare($tenantSql)->execute($args);
    } catch (Throwable) {
    }
}

function flow_esign_event_insert(string $docToken, ?int $signerId, string $event, string $at, string $ip, string $ua, string $method, string $actor, string $detail): void
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    flow_esign_store_ensure($pdo);
    $table = flow_esign_sql_ident($pdo, 'esign_events');
    $stmt = $pdo->prepare(
        'INSERT INTO ' . $table . ' (tenant_id, doc_token, signer_id, event, at, ip, ua, method, actor, detail) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
        $docToken,
        $signerId !== null && $signerId > 0 ? $signerId : null,
        $event,
        $at,
        $ip,
        $ua,
        $method,
        $actor,
        $detail,
    ]);
}

function flow_esign_events_has(string $docToken, ?int $signerId, string $event): bool
{
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $table = flow_esign_sql_ident($pdo, 'esign_events');
        if ($signerId !== null && $signerId > 0) {
            $tenantSql = 'SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ? AND signer_id = ? AND event = ? LIMIT 1';
            $stmt = $pdo->prepare($tenantSql);
            $stmt->execute([flow_tenant_param(), $docToken, $signerId, $event]);
        } else {
            $tenantSql = 'SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ? AND event = ? LIMIT 1';
            $stmt = $pdo->prepare($tenantSql);
            $stmt->execute([flow_tenant_param(), $docToken, $event]);
        }

        return $stmt->fetchColumn() !== false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function flow_esign_events(string $docToken): array
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return [];
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $table = flow_esign_sql_ident($pdo, 'esign_events');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ? ORDER BY id ASC';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $docToken]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    } catch (Throwable) {
        return [];
    }
}

/**
 * @param array<string, mixed> $fields
 */
function flow_esign_meta_put(string $docToken, array $fields): void
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        flow_esign_store_ensure($pdo);
        $current = flow_esign_meta_get($docToken);
        $row = [
            'upload_sha256' => (string) ($fields['upload_sha256'] ?? $current['upload_sha256'] ?? ''),
            'normalized_sha256' => (string) ($fields['normalized_sha256'] ?? $current['normalized_sha256'] ?? ''),
            'signed_sha256' => (string) ($fields['signed_sha256'] ?? $current['signed_sha256'] ?? ''),
            'company' => (string) ($fields['company'] ?? $current['company'] ?? ''),
            'signed_link_expires_at' => (string) ($fields['signed_link_expires_at'] ?? $current['signed_link_expires_at'] ?? ''),
            'page_count' => (int) ($fields['page_count'] ?? $current['page_count'] ?? 0),
            'v2' => (int) ($fields['v2'] ?? $current['v2'] ?? 1),
        ];
        $table = flow_esign_sql_ident($pdo, 'esign_meta');
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // Fas 4: doc_token är global nyckel tills den blir (tenant_id, doc_token). Upsert bara på kundens egen rad.
        $insertSql = 'INSERT INTO ' . $table . ' (tenant_id, doc_token, upload_sha256, normalized_sha256, signed_sha256, company, signed_link_expires_at, page_count, v2) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?)';
        if ($mysql) {
            $sql = 'INSERT INTO ' . $table . ' (tenant_id, doc_token, upload_sha256, normalized_sha256, signed_sha256, company, signed_link_expires_at, page_count, v2) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE upload_sha256 = VALUES(upload_sha256), normalized_sha256 = VALUES(normalized_sha256), signed_sha256 = VALUES(signed_sha256), company = VALUES(company), signed_link_expires_at = VALUES(signed_link_expires_at), page_count = VALUES(page_count), v2 = VALUES(v2)';
        } else {
            $sql = 'INSERT INTO ' . $table . ' (tenant_id, doc_token, upload_sha256, normalized_sha256, signed_sha256, company, signed_link_expires_at, page_count, v2) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?) ON CONFLICT(doc_token) DO UPDATE SET upload_sha256 = excluded.upload_sha256, normalized_sha256 = excluded.normalized_sha256, signed_sha256 = excluded.signed_sha256, company = excluded.company, signed_link_expires_at = excluded.signed_link_expires_at, page_count = excluded.page_count, v2 = excluded.v2';
        }
        flow_tenant_upsert($pdo, 'esign_meta', ['doc_token' => $docToken], $insertSql, $sql, [
            $docToken,
            $row['upload_sha256'],
            $row['normalized_sha256'],
            $row['signed_sha256'],
            $row['company'],
            $row['signed_link_expires_at'],
            $row['page_count'],
            $row['v2'],
        ]);
    } catch (Throwable) {
    }
}

/**
 * @return array<string, mixed>
 */
function flow_esign_meta_get(string $docToken): array
{
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($docToken === '') {
        return [];
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $table = flow_esign_sql_ident($pdo, 'esign_meta');
        $tenantSql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ? AND doc_token = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $docToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    } catch (Throwable) {
        return [];
    }
}

function flow_esign_signed_link_days(): int
{
    $fallback = 30;
    if (!function_exists('flow_config')) {
        return $fallback;
    }
    try {
        $cfg = flow_config();
    } catch (Throwable) {
        return $fallback;
    }
    $raw = $cfg['esign_signed_link_days'] ?? $fallback;
    if (is_int($raw) || (is_string($raw) && preg_match('/\A[0-9]{1,4}\z/', trim($raw)) === 1)) {
        $days = (int) $raw;
        if ($days >= 1 && $days <= 3650) {
            return $days;
        }
    }

    return $fallback;
}

function flow_esign_signed_link_until(): string
{
    $days = flow_esign_signed_link_days();

    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . $days . ' days')->format(DateTimeInterface::ATOM);
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_signed_link_expired(array $doc): bool
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'signed') {
        return false;
    }
    $raw = trim((string) ($doc['signed_link_expires_at'] ?? ''));
    if ($raw === '') {
        $meta = flow_esign_meta_get((string) ($doc['token'] ?? ''));
        $raw = trim((string) ($meta['signed_link_expires_at'] ?? ''));
    }
    if ($raw === '') {
        $signed = trim((string) ($doc['signed_at'] ?? ''));
        if ($signed === '') {
            return false;
        }
        try {
            $raw = (new DateTimeImmutable($signed))->modify('+' . flow_esign_signed_link_days() . ' days')->format(DateTimeInterface::ATOM);
        } catch (Throwable) {
            return false;
        }
    }
    try {
        $exp = new DateTimeImmutable($raw);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $now > $exp;
    } catch (Throwable) {
        return false;
    }
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_staff_may_download(array $doc): bool
{
    if (function_exists('flow_is_admin') && flow_is_admin()) {
        return true;
    }
    if (function_exists('flow_esign_doc_is_mine') && flow_esign_doc_is_mine($doc)) {
        return true;
    }
    $company = trim((string) ($doc['company'] ?? ''));
    if ($company === '') {
        $meta = flow_esign_meta_get((string) ($doc['token'] ?? ''));
        $company = trim((string) ($meta['company'] ?? ''));
    }
    if ($company !== '' && function_exists('flow_company_allowed') && flow_company_allowed($company)) {
        return true;
    }

    return false;
}

function flow_esign_rate_allow(string $bucket, int $max = 8, int $windowSec = 600): bool
{
    $bucket = strtolower(preg_replace('/[^a-f0-9]/', '', $bucket) ?? '');
    if ($bucket === '') {
        return true;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        flow_esign_store_ensure($pdo);
        // Kundisolation: esign_rate_t (nyckel (tenant_id, bucket)) när migreringen skapat den, annars gamla esign_rate som förut.
        $newKey = flow_table_exists($pdo, 'esign_rate_t');
        $name = $newKey ? 'esign_rate_t' : 'esign_rate';
        $table = flow_esign_sql_ident($pdo, $name);
        if ($newKey && flow_table_exists($pdo, 'esign_rate')) {
            // Läsreserv: en räknare som bara finns i gamla tabellen (samma kund) kopieras över, gamla raden rörs inte.
            try {
                $lazy = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
                    . ' INTO ' . $table . ' (tenant_id, bucket, window_start, hits) SELECT tenant_id, bucket, window_start, hits FROM '
                    . flow_esign_sql_ident($pdo, 'esign_rate') . ' WHERE tenant_id = ? AND bucket = ?';
                $pdo->prepare($lazy)->execute([flow_tenant_param(), $bucket]);
            } catch (Throwable) {
            }
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $windowStart = $now->modify('-' . $windowSec . ' seconds')->format(DateTimeInterface::ATOM);
        // Öka atomiskt inom fönstret. Samtidiga anrop räknas av databasen, inte i PHP.
        $inc = $pdo->prepare(
            'UPDATE ' . $table . ' SET hits = hits + 1 WHERE tenant_id = ? AND bucket = ? AND window_start >= ? AND hits < ?'
        );
        $inc->execute([flow_tenant_param(), $bucket, $windowStart, $max]);
        if ($inc->rowCount() === 1) {
            return true;
        }
        $stmt = $pdo->prepare(
            'SELECT window_start, hits FROM ' . $table . ' WHERE tenant_id = ? AND bucket = ?'
        );
        $stmt->execute([flow_tenant_param(), $bucket]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Raden finns och fönstret lever: taket är nått.
        if (is_array($row) && trim((string) ($row['window_start'] ?? '')) !== '' && (string) $row['window_start'] >= $windowStart) {
            return false;
        }
        // Ingen rad eller fönstret har gått ut: nytt fönster med ett anrop.
        $stamp = $now->format(DateTimeInterface::ATOM);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // Upsert bara på kundens egen rad. Före migreringen är bucket global nyckel (nyckelkrock ger fel, aldrig överskrivning).
        $insertSql = 'INSERT INTO ' . $table . ' (tenant_id, bucket, window_start, hits) VALUES (' . flow_tenant_sql_id() . ',?,?,?)';
        if ($mysql) {
            $sql = 'INSERT INTO ' . $table . ' (tenant_id, bucket, window_start, hits) VALUES (' . flow_tenant_sql_id() . ',?,?,?) ON DUPLICATE KEY UPDATE window_start = VALUES(window_start), hits = VALUES(hits)';
        } else {
            $sql = 'INSERT INTO ' . $table . ' (tenant_id, bucket, window_start, hits) VALUES (' . flow_tenant_sql_id() . ',?,?,?) ON CONFLICT(' . ($newKey ? 'tenant_id, ' : '') . 'bucket) DO UPDATE SET window_start = excluded.window_start, hits = excluded.hits';
        }
        flow_tenant_upsert($pdo, $name, ['bucket' => $bucket], $insertSql, $sql, [$bucket, $stamp, 1]);

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_esign_nonce_issue(string $docToken, string $signerToken): string
{
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return '';
        }
        flow_esign_store_ensure($pdo);
        $nonce = bin2hex(random_bytes(16));
        $exp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 hours')->format(DateTimeInterface::ATOM);
        $table = flow_esign_sql_ident($pdo, 'esign_nonce');
        $tenantSql = 'INSERT INTO ' . $table . ' (tenant_id, nonce, doc_token, signer_token, expires_at) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?)';
        $pdo->prepare($tenantSql)->execute([
            $nonce,
            $docToken,
            $signerToken,
            $exp,
        ]);

        return $nonce;
    } catch (Throwable) {
        return '';
    }
}

function flow_esign_nonce_ok(string $nonce, string $signerToken): bool
{
    $nonce = strtolower(trim($nonce));
    if (preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1) {
        return false;
    }
    try {
        $pdo = flow_esign_store_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        // En DELETE avgör: två samtidiga anrop med samma nonce kan inte båda få rowCount 1.
        $table = flow_esign_sql_ident($pdo, 'esign_nonce');
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM);
        $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND nonce = ? AND signer_token = ? AND expires_at >= ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $nonce, $signerToken, $now]);

        return $stmt->rowCount() === 1;
    } catch (Throwable) {
        return false;
    }
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_ensure_default_fields(array $doc): void
{
    if (!flow_esign_is_v2($doc)) {
        return;
    }
    $token = (string) ($doc['token'] ?? '');
    if ($token === '' || flow_esign_fields($token) !== []) {
        return;
    }
    $signers = flow_esign_signers($token);
    $page = (int) ($doc['page_count'] ?? 0);
    if ($page < 1) {
        $meta = flow_esign_meta_get($token);
        $page = (int) ($meta['page_count'] ?? 1);
    }
    if ($page < 1) {
        $page = 1;
    }
    $fields = [];
    $slot = 0;
    foreach ($signers as $signer) {
        if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        $y = 78 - ($slot * 16);
        if ($y < 4) {
            $y = 4;
        }
        $sid = (int) ($signer['id'] ?? 0);
        $fields[] = ['signer_id' => $sid, 'page' => $page, 'x' => 8, 'y' => $y, 'w' => 40, 'h' => 7, 'unit' => 'pct', 'type' => 'signature', 'required' => 1];
        $fields[] = ['signer_id' => $sid, 'page' => $page, 'x' => 8, 'y' => $y + 8, 'w' => 36, 'h' => 3, 'unit' => 'pct', 'type' => 'name', 'required' => 1];
        $fields[] = ['signer_id' => $sid, 'page' => $page, 'x' => 50, 'y' => $y + 8, 'w' => 36, 'h' => 3, 'unit' => 'pct', 'type' => 'date', 'required' => 1];
        $slot++;
    }
    if ($fields !== []) {
        flow_esign_fields_replace($token, $fields);
    }
}

if (!function_exists('flow_esign_clock')) {
    function flow_esign_clock(): DateTimeImmutable
    {
        $zone = new DateTimeZone('Europe/Stockholm');
        $raw = $GLOBALS['_FLOW_ESIGN_NOW'] ?? null;
        if (is_int($raw) || (is_string($raw) && preg_match('/\A\d{1,12}\z/', $raw) === 1)) {
            return (new DateTimeImmutable('@' . (int) $raw))->setTimezone($zone);
        }
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return (new DateTimeImmutable($raw))->setTimezone($zone);
            } catch (Throwable) {
            }
        }
        if (function_exists('fullmakt_status_now')) {
            return fullmakt_status_now();
        }

        return new DateTimeImmutable('now', $zone);
    }
}

/**
 * @param list<string> $tokens
 * @return array<string, array{signed:int,need:int}>
 */
function flow_esign_progress_load(array $tokens): array
{
    $tokens = array_values(array_unique(array_filter($tokens, static fn (string $t): bool => $t !== '')));
    $out = [];
    if ($tokens === []) {
        return $out;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return $out;
    }
    try {
        flow_esign_store_ensure($pdo);
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        foreach (array_chunk($tokens, 80) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT doc_token, role, status FROM ' . $table . ' WHERE tenant_id = ? AND doc_token IN (' . $marks . ')';
            $stmt = $pdo->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row) || (string) ($row['role'] ?? 'signer') === 'viewer') {
                    continue;
                }
                $key = (string) ($row['doc_token'] ?? '');
                if (!isset($out[$key])) {
                    $out[$key] = ['signed' => 0, 'need' => 0];
                }
                $out[$key]['need']++;
                if (strtolower((string) ($row['status'] ?? '')) === 'signed') {
                    $out[$key]['signed']++;
                }
            }
        }
    } catch (Throwable) {
        return [];
    }

    return $out;
}

/**
 * Signatärer som har fått sin länk men varken signerat eller nekat, per dokument (en fråga per 80 dokument). Läser bara.
 *
 * @param list<string> $tokens
 * @return array<string, list<array{id:int,name:string}>>
 */
function flow_esign_waiting_signers(array $tokens): array
{
    $pdo = $tokens === [] ? null : flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $out = [];
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        foreach (array_chunk($tokens, 80) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT id, doc_token, name FROM ' . $table . " WHERE tenant_id = ? AND doc_token IN (" . $marks . ") AND role <> 'viewer' AND sent_at <> ''"
                . " AND signed_at = '' AND declined_at = '' AND status NOT IN ('signed', 'declined') ORDER BY order_no, id";
            $stmt = $pdo->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(string) $row['doc_token']][] = ['id' => (int) $row['id'], 'name' => trim((string) $row['name'])];
            }
        }
    } catch (Throwable) {
        return [];
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $docs
 */
function flow_esign_progress_warm(array $docs): void
{
    if (isset($GLOBALS['_FLOW_ESIGN_PROGRESS']) && is_array($GLOBALS['_FLOW_ESIGN_PROGRESS'])) {
        return;
    }
    $tokens = [];
    foreach ($docs as $doc) {
        if (!is_array($doc) || empty($doc['esign_v2'])) {
            continue;
        }
        $token = (string) ($doc['token'] ?? '');
        if ($token !== '') {
            $tokens[] = $token;
        }
    }
    $GLOBALS['_FLOW_ESIGN_PROGRESS'] = flow_esign_progress_load($tokens);
}

function flow_esign_progress_text(string $token): string
{
    $map = $GLOBALS['_FLOW_ESIGN_PROGRESS'] ?? null;
    if (!is_array($map) || !isset($map[$token]) || !is_array($map[$token])) {
        return '';
    }
    $need = (int) ($map[$token]['need'] ?? 0);
    if ($need < 1) {
        return '';
    }

    return (int) ($map[$token]['signed'] ?? 0) . ' av ' . $need . ' signerat';
}

function flow_esign_reminder_claimed(int $signerId, int $number): bool
{
    if ($signerId < 1 || $number < 1) {
        return true;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return true;
    }
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_reminders');
        $tenantSql = 'SELECT 1 FROM ' . $table . ' WHERE tenant_id = ? AND signer_id = ? AND reminder_no = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $signerId, $number]);
        $hit = $stmt->fetchColumn();

        return $hit !== false;
    } catch (Throwable) {
        return true;
    }
}

function flow_esign_reminder_claim(int $signerId, int $number, string $docToken): bool
{
    if ($signerId < 1 || $number < 1) {
        return false;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        flow_esign_store_ensure($pdo);
        $table = flow_esign_sql_ident($pdo, 'esign_reminders');
        $tenantSql = 'INSERT INTO ' . $table . ' (tenant_id, signer_id, reminder_no, doc_token, status, at, queue_id) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?)';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([$signerId, $number, $docToken, 'sending', gmdate('Y-m-d\TH:i:s\Z'), '']);

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_esign_reminder_finish(int $signerId, int $number, string $status, string $queueId): void
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_reminders');
        if ($status === 'drop') {
            $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND signer_id = ? AND reminder_no = ? AND status = ?';
            $stmt = $pdo->prepare($tenantSql);
            $stmt->execute([flow_tenant_param(), $signerId, $number, 'sending']);

            return;
        }
        $tenantSql = 'UPDATE ' . $table . ' SET status = ?, queue_id = ?, at = ? WHERE tenant_id = ? AND signer_id = ? AND reminder_no = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([$status, $queueId, gmdate('Y-m-d\TH:i:s\Z'), flow_tenant_param(), $signerId, $number]);
    } catch (Throwable) {
    }
}

function flow_esign_sent_check_add(string $ref, string $docToken, int $signerId, string $mailbox): void
{
    $ref = preg_replace('/[^A-Za-z0-9_-]/', '', $ref) ?? '';
    if ($ref === '') {
        return;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        flow_esign_store_ensure($pdo);
        $table = flow_esign_sql_ident($pdo, 'esign_sent_check');
        $tenantSql = 'INSERT INTO ' . $table . ' (tenant_id, ref, doc_token, signer_id, mailbox, created_at, status) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?)';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([$ref, $docToken, $signerId, flow_esign_clip($mailbox, 160), gmdate('Y-m-d\TH:i:s\Z'), 'pending']);
    } catch (Throwable) {
    }
}

/**
 * @return list<array<string, mixed>>
 */
function flow_esign_sent_check_pending(int $limit): array
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $limit = max(1, min(5, $limit));
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_sent_check');
        $tenantSql = 'SELECT ref, doc_token, signer_id, mailbox, created_at, status FROM ' . $table . ' WHERE tenant_id = ? AND status = \'pending\' ORDER BY created_at LIMIT ' . $limit;
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    } catch (Throwable) {
        return [];
    }
}

function flow_esign_sent_check_done(string $ref, string $status): void
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO || $ref === '') {
        return;
    }
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_sent_check');
        $tenantSql = 'UPDATE ' . $table . ' SET status = ? WHERE tenant_id = ? AND ref = ?';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([$status, flow_tenant_param(), $ref]);
    } catch (Throwable) {
    }
}
