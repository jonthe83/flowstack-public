<?php

declare(strict_types=1);

/**
 * Inkorg: «Påminn mig om inget svar». En rad per skickat svar med påminnelse. Bara additivt, aldrig DROP/DELETE:
 * en borttagen påminnelse får status cancelled. Inga FK. Ingen meddelandetext lagras, bara tråd-id och datum.
 * Inget annat register läser tabellen, så inget utskick kan utgå från den (se src/inkorg/paminnelse.php).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** inkorg_paminnelser. Tenant först i indexen. Idempotent. */
function flow_ensure_inkorg_paminnelse_table(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_paminnelser (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(100) NOT NULL,
                message_id VARCHAR(64) NOT NULL DEFAULT \'\',
                due_date VARCHAR(10) NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT \'pending\',
                set_by VARCHAR(191) NOT NULL DEFAULT \'\',
                set_at DATETIME NOT NULL,
                fired_at DATETIME NULL,
                cancelled_at DATETIME NULL,
                cancel_reason VARCHAR(16) NOT NULL DEFAULT \'\',
                UNIQUE KEY inkorg_paminnelser_key (tenant_id, thread_id, message_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_paminnelser (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                thread_id TEXT NOT NULL,
                message_id TEXT NOT NULL DEFAULT \'\',
                due_date TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT \'pending\',
                set_by TEXT NOT NULL DEFAULT \'\',
                set_at TEXT NOT NULL,
                fired_at TEXT NULL,
                cancelled_at TEXT NULL,
                cancel_reason TEXT NOT NULL DEFAULT \'\',
                UNIQUE (tenant_id, thread_id, message_id)
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['inkorg_paminnelser']);
}
