<?php

declare(strict_types=1);

/**
 * Att göra: egna uppgifter som rader (attgora_tasks), en rad per uppgift, kund och användare.
 * Ersätter listan i json_docs_t (attgora_<uid>), som flyttas vid första läsning och ligger kvar orörd.
 * Bara additivt, aldrig DROP/DELETE. note, priority, list_id och parent_id hör till visionsplanens steg 2 och 3.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Tenant först i nyckel och index. user_id och id är skiftlägeskänsliga (ascii_bin), som dokumentnycklarna de kom från. Idempotent. */
function flow_ensure_attgora_tasks(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS attgora_tasks (
                tenant_id INT NOT NULL,
                user_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                title VARCHAR(255) NOT NULL,
                note TEXT NULL,
                due VARCHAR(16) NOT NULL DEFAULT \'\',
                priority TINYINT NOT NULL DEFAULT 0,
                starred TINYINT(1) NOT NULL DEFAULT 0,
                my_day DATE NULL,
                list_id VARCHAR(64) NULL,
                parent_id VARCHAR(64) NULL,
                assignee_id VARCHAR(191) NULL,
                assignee_name VARCHAR(191) NULL,
                assigned_at DATETIME NULL,
                from_booking BIGINT NULL,
                rep TEXT NULL,
                prev TEXT NULL,
                done_at DATETIME NULL,
                created_at DATETIME NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, user_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS attgora_tasks (
                tenant_id INTEGER NOT NULL,
                user_id TEXT NOT NULL,
                id TEXT NOT NULL,
                title TEXT NOT NULL,
                note TEXT NULL,
                due TEXT NOT NULL DEFAULT \'\',
                priority INTEGER NOT NULL DEFAULT 0,
                starred INTEGER NOT NULL DEFAULT 0,
                my_day TEXT NULL,
                list_id TEXT NULL,
                parent_id TEXT NULL,
                assignee_id TEXT NULL,
                assignee_name TEXT NULL,
                assigned_at TEXT NULL,
                from_booking INTEGER NULL,
                rep TEXT NULL,
                prev TEXT NULL,
                done_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, user_id, id)
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['attgora_tasks']);
}
