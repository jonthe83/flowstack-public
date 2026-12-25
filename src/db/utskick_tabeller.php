<?php

declare(strict_types=1);

/**
 * Tabeller för nyhetsbrev och utskick.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Kolumnlistan för kampanjer gick inte att läsa (fail-closed). */
class FlowUtskickColumnsException extends RuntimeException
{
}

/**
 * Kampanjens kolumner utom design_json (upp till 1,5 MB, läses bara av flow_utskick_design_load).
 * Testet utskick_design_render_test jämför listan med tabellen så att en ny kolumn inte glöms.
 */
function flow_newsletter_campaign_columns(): string
{
    return 'id, tenant_id, name, subject, status, scheduled_at, created_at, updated_at, created_by, preheader, audience, template, '
        . 'confirmed, confirmed_by, confirmed_at, cap, links_json, enq_offset, enq_done, mail_category, from_email, editor, design_html';
}

/**
 * Kolumnerna i newsletter_campaigns som finns just nu (cachat per anslutning och process; tom lista om det inte gick att läsa).
 * Migreringen flow_utskick_add_campaign_columns körs bara vid skrivning, så läsvägarna måste klara en tabell utan de nya kolumnerna.
 *
 * @return list<string>
 */
function flow_newsletter_campaign_existing_columns(PDO $pdo, bool $forget = false): array
{
    static $cache = null;
    $cache ??= new WeakMap();
    if ($forget) {
        $cache = new WeakMap(); // Alla anslutningar: migreringen gäller tabellen, inte en enskild PDO.

        return [];
    }
    if (isset($cache[$pdo])) {
        return $cache[$pdo];
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $names = [];
    $stmt = $driver === 'mysql' ? $pdo->query('SHOW COLUMNS FROM newsletter_campaigns') : $pdo->query('PRAGMA table_info(newsletter_campaigns)');
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
        if (is_array($col)) {
            $names[] = (string) ($driver === 'mysql' ? ($col['Field'] ?? '') : ($col['name'] ?? ''));
        }
    }
    if ($names === []) {
        // Okänt (kolumnerna gick inte att läsa): cachas inte, och anroparna nekar.
        return [];
    }
    $cache[$pdo] = $names;

    return $names;
}

/** Kolumnlistan för kampanj-SELECT, utan kolumner som ännu inte migrerats (saknad editor tolkas som block). */
function flow_newsletter_campaign_select(PDO $pdo): string
{
    $existing = flow_newsletter_campaign_existing_columns($pdo);
    $all = array_map('trim', explode(',', flow_newsletter_campaign_columns()));
    if ($existing === []) {
        throw new FlowUtskickColumnsException('Kampanjens kolumner kunde inte läsas.'); // Fail-closed.
    }

    return implode(', ', array_values(array_intersect($all, $existing)));
}

/** Finns design-kolumnerna ännu? */
function flow_newsletter_has_design_columns(PDO $pdo): bool
{
    $existing = flow_newsletter_campaign_existing_columns($pdo);
    if ($existing === []) {
        throw new FlowUtskickColumnsException('Kampanjens kolumner kunde inte läsas.'); // Fail-closed.
    }

    return in_array('editor', $existing, true) && in_array('design_html', $existing, true);
}

/**
 * Nyhetsbrev, steg 1. Kampanjer och block. Ingen mottagarlista och inget utskick.
 * Anropas bara när ett utkast sparas, inte vid sidvisning.
 */
function flow_ensure_newsletter_tables(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS newsletter_campaigns (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                subject VARCHAR(180) NOT NULL DEFAULT \'\',
                status VARCHAR(20) NOT NULL DEFAULT \'utkast\',
                scheduled_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY newsletter_campaigns_status (status),
                KEY newsletter_campaigns_scheduled (scheduled_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS newsletter_blocks (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                campaign_id INT UNSIGNED NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                kind VARCHAR(20) NOT NULL,
                body TEXT NOT NULL,
                href VARCHAR(500) NOT NULL DEFAULT \'\',
                alt_text VARCHAR(200) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY newsletter_blocks_campaign (campaign_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS newsletter_templates (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                name VARCHAR(120) NOT NULL,
                design_json MEDIUMTEXT NULL,
                design_html MEDIUMTEXT NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                archived TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS newsletter_segments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                name VARCHAR(80) NOT NULL,
                audience TEXT NOT NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                archived TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['newsletter_campaigns', 'newsletter_blocks', 'newsletter_templates', 'newsletter_segments']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS newsletter_campaigns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            subject TEXT NOT NULL DEFAULT \'\',
            status TEXT NOT NULL DEFAULT \'utkast\',
            scheduled_at TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            created_by TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS newsletter_blocks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            campaign_id INTEGER NOT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            kind TEXT NOT NULL,
            body TEXT NOT NULL DEFAULT \'\',
            href TEXT NOT NULL DEFAULT \'\',
            alt_text TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS newsletter_campaigns_status ON newsletter_campaigns (status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS newsletter_campaigns_scheduled ON newsletter_campaigns (scheduled_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS newsletter_blocks_campaign ON newsletter_blocks (campaign_id, sort_order)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS newsletter_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            design_json TEXT NULL,
            design_html TEXT NULL,
            created_by TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            archived INTEGER NOT NULL DEFAULT 0
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS newsletter_segments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            audience TEXT NOT NULL,
            created_by TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            archived INTEGER NOT NULL DEFAULT 0
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['newsletter_campaigns', 'newsletter_blocks', 'newsletter_templates', 'newsletter_segments']);
}

/**
 * Mottagare, spärr, händelser och granskning. Bara när ett utkast sparas
 * eller en avregistrering skrivs. Sidvisning och tom tick skapar inget.
 */
function flow_ensure_utskick_tables(PDO $pdo, string $driver): void
{
    flow_ensure_newsletter_tables($pdo, $driver);
    flow_utskick_add_campaign_columns($pdo, $driver);
    if (!function_exists('flow_mail_pref_ensure') && is_file(dirname(__DIR__) . '/mail_pref.php')) {
        require_once dirname(__DIR__) . '/mail_pref.php';
    }
    if (function_exists('flow_mail_pref_ensure')) {
        flow_mail_pref_ensure($pdo, $driver);
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS newsletter_recipients (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                campaign_id INT UNSIGNED NOT NULL,
                email VARCHAR(191) NOT NULL,
                contact_id VARCHAR(32) NOT NULL DEFAULT \'\',
                first_name VARCHAR(80) NOT NULL DEFAULT \'\',
                status VARCHAR(20) NOT NULL DEFAULT \'pending\',
                attempts INT NOT NULL DEFAULT 0,
                soft_bounces INT NOT NULL DEFAULT 0,
                retry_at DATETIME NULL,
                sent_at DATETIME NULL,
                provider_message_id VARCHAR(191) NOT NULL DEFAULT \'\',
                last_error VARCHAR(180) NOT NULL DEFAULT \'\',
                open_count INT NOT NULL DEFAULT 0,
                first_open_at DATETIME NULL,
                click_count INT NOT NULL DEFAULT 0,
                driver VARCHAR(20) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY newsletter_recipients_once (campaign_id, email),
                KEY newsletter_recipients_due (campaign_id, status, retry_at),
                KEY newsletter_recipients_rate (driver, sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_suppression (
                email VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                reason VARCHAR(20) NOT NULL,
                created_at DATETIME NOT NULL,
                campaign_id INT UNSIGNED NULL,
                source VARCHAR(40) NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_events (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                campaign_id INT UNSIGNED NOT NULL DEFAULT 0,
                recipient_id INT UNSIGNED NOT NULL DEFAULT 0,
                email VARCHAR(191) NOT NULL DEFAULT \'\',
                event_type VARCHAR(20) NOT NULL,
                link_index INT NULL,
                happened_at DATETIME NOT NULL,
                provider_message_id VARCHAR(191) NOT NULL DEFAULT \'\',
                raw_reason VARCHAR(180) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY mail_events_campaign (campaign_id, event_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS utskick_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                action VARCHAR(40) NOT NULL,
                campaign_id INT UNSIGNED NOT NULL DEFAULT 0,
                detail VARCHAR(180) NOT NULL DEFAULT \'\',
                happened_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY utskick_audit_campaign (campaign_id, happened_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS utskick_bounce_seen (
                tenant_id INT NOT NULL,
                msg_key VARCHAR(191) NOT NULL,
                seen_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, msg_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        flow_ensure_tenant_indexes($pdo, $driver, ['newsletter_recipients', 'mail_suppression', 'mail_events', 'utskick_audit']);

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS utskick_bounce_seen (
            tenant_id INTEGER NOT NULL,
            msg_key TEXT NOT NULL,
            seen_at TEXT NOT NULL,
            PRIMARY KEY (tenant_id, msg_key)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS newsletter_recipients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            campaign_id INTEGER NOT NULL,
            email TEXT NOT NULL,
            contact_id TEXT NOT NULL DEFAULT \'\',
            first_name TEXT NOT NULL DEFAULT \'\',
            status TEXT NOT NULL DEFAULT \'pending\',
            attempts INTEGER NOT NULL DEFAULT 0,
            soft_bounces INTEGER NOT NULL DEFAULT 0,
            retry_at TEXT NULL,
            sent_at TEXT NULL,
            provider_message_id TEXT NOT NULL DEFAULT \'\',
            last_error TEXT NOT NULL DEFAULT \'\',
            open_count INTEGER NOT NULL DEFAULT 0,
            first_open_at TEXT NULL,
            click_count INTEGER NOT NULL DEFAULT 0,
            driver TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE (campaign_id, email)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS mail_suppression (
            email TEXT NOT NULL,
            tenant_id INTEGER NOT NULL,
            reason TEXT NOT NULL,
            created_at TEXT NOT NULL,
            campaign_id INTEGER NULL,
            source TEXT NOT NULL DEFAULT \'\',
            PRIMARY KEY (tenant_id, email)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS mail_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            campaign_id INTEGER NOT NULL DEFAULT 0,
            recipient_id INTEGER NOT NULL DEFAULT 0,
            email TEXT NOT NULL DEFAULT \'\',
            event_type TEXT NOT NULL,
            link_index INTEGER NULL,
            happened_at TEXT NOT NULL,
            provider_message_id TEXT NOT NULL DEFAULT \'\',
            raw_reason TEXT NOT NULL DEFAULT \'\'
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS utskick_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            actor TEXT NOT NULL DEFAULT \'\',
            action TEXT NOT NULL,
            campaign_id INTEGER NOT NULL DEFAULT 0,
            detail TEXT NOT NULL DEFAULT \'\',
            happened_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS newsletter_recipients_due ON newsletter_recipients (campaign_id, status, retry_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS newsletter_recipients_rate ON newsletter_recipients (driver, sent_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS mail_events_campaign ON mail_events (campaign_id, event_type)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS utskick_audit_campaign ON utskick_audit (campaign_id, happened_at)');
    flow_ensure_tenant_indexes($pdo, $driver, ['newsletter_recipients', 'mail_suppression', 'mail_events', 'utskick_audit']);
}
