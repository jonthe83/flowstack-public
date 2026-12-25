<?php

declare(strict_types=1);

/**
 * Ärenden (driftärenden i Sälj & drift): cases och case_events (tidslinje).
 * Bara additivt, aldrig DROP/DELETE. Inga FK. Inget utskick kan utgå från ett ärende.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_ensure_case_tables(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cases (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                case_number INT NOT NULL,
                subject VARCHAR(255) NOT NULL,
                contact_id VARCHAR(64) NULL,
                status VARCHAR(12) NOT NULL DEFAULT \'ny\',
                priority VARCHAR(12) NOT NULL DEFAULT \'normal\',
                assignee VARCHAR(191) NOT NULL DEFAULT \'\',
                group_name VARCHAR(191) NOT NULL DEFAULT \'\',
                source VARCHAR(12) NOT NULL DEFAULT \'manuell\',
                inbox_thread_id VARCHAR(191) NULL,
                deal_id BIGINT NULL,
                company VARCHAR(32) NULL,
                created_by VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                first_reply_at DATETIME NULL,
                resolved_at DATETIME NULL,
                last_customer_at DATETIME NULL,
                last_reply_at DATETIME NULL,
                sla_paused_at DATETIME NULL,
                sla_paused_min INT NOT NULL DEFAULT 0,
                deleted_at DATETIME NULL,
                UNIQUE KEY cases_tenant_number (tenant_id, case_number)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS case_events (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                case_id BIGINT NOT NULL,
                kind VARCHAR(16) NOT NULL,
                body TEXT NULL,
                is_internal TINYINT(1) NOT NULL DEFAULT 1,
                author_name VARCHAR(191) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                case_number INTEGER NOT NULL,
                subject TEXT NOT NULL,
                contact_id TEXT NULL,
                status TEXT NOT NULL DEFAULT \'ny\',
                priority TEXT NOT NULL DEFAULT \'normal\',
                assignee TEXT NOT NULL DEFAULT \'\',
                group_name TEXT NOT NULL DEFAULT \'\',
                source TEXT NOT NULL DEFAULT \'manuell\',
                inbox_thread_id TEXT NULL,
                deal_id INTEGER NULL,
                company TEXT NULL,
                created_by TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                first_reply_at TEXT NULL,
                resolved_at TEXT NULL,
                last_customer_at TEXT NULL,
                last_reply_at TEXT NULL,
                sla_paused_at TEXT NULL,
                sla_paused_min INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT NULL,
                UNIQUE (tenant_id, case_number)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS case_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                case_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                body TEXT NULL,
                is_internal INTEGER NOT NULL DEFAULT 1,
                author_name TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL
            )'
        );
    }
    // Våg 2 (SLA-klockan): kolumnerna läggs även till i en tabell som redan finns.
    flow_ensure_table_columns($pdo, 'cases', ['sla_paused_at' => $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT NULL', 'sla_paused_min' => 'INTEGER NOT NULL DEFAULT 0'], $driver);
    flow_ensure_tenant_indexes($pdo, $driver, ['cases', 'case_events']);
}
