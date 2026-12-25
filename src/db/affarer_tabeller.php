<?php

declare(strict_types=1);

/**
 * Affärer som egen post (kö, Sälj & drift): deals, deal_events (tidslinje) och deal_links (pekare till ärende,
 * offert, påminnelse, bokning). Bara additivt, aldrig DROP/DELETE. Belopp i ören (BIGINT). Inga FK.
 * Inget annat register läser tabellerna, så inget utskick kan utgå från en affär (se src/deals/).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** deals, deal_events och deal_links. Tenant först i alla index. Idempotent. */
function flow_ensure_deal_tables(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deals (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                name VARCHAR(191) NOT NULL,
                contact_id VARCHAR(64) NULL,
                amount_ore BIGINT NULL,
                step VARCHAR(12) NOT NULL DEFAULT \'ny\',
                status VARCHAR(8) NOT NULL DEFAULT \'open\',
                assignee VARCHAR(191) NOT NULL DEFAULT \'\',
                expected_close DATE NULL,
                note TEXT NULL,
                next_step_text VARCHAR(255) NULL,
                next_step_date DATE NULL,
                company VARCHAR(32) NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deal_events (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                deal_id BIGINT NOT NULL,
                kind VARCHAR(10) NOT NULL,
                body TEXT NULL,
                author_name VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deal_links (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                deal_id BIGINT NOT NULL,
                kind VARCHAR(10) NOT NULL,
                ref_id VARCHAR(191) NOT NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                removed_at DATETIME NULL,
                UNIQUE KEY deal_links_key (tenant_id, deal_id, kind, ref_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                contact_id TEXT NULL,
                amount_ore INTEGER NULL,
                step TEXT NOT NULL DEFAULT \'ny\',
                status TEXT NOT NULL DEFAULT \'open\',
                assignee TEXT NOT NULL DEFAULT \'\',
                expected_close TEXT NULL,
                note TEXT NULL,
                next_step_text TEXT NULL,
                next_step_date TEXT NULL,
                company TEXT NULL,
                created_by TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                deleted_at TEXT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deal_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                deal_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                body TEXT NULL,
                author_name TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS deal_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                deal_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                ref_id TEXT NOT NULL,
                created_by TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                removed_at TEXT NULL,
                UNIQUE (tenant_id, deal_id, kind, ref_id)
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['deals', 'deal_events', 'deal_links']);
}
