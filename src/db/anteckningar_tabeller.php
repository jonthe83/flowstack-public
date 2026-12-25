<?php

declare(strict_types=1);

/**
 * Interna anteckningar för kunder: notes_sections (teamets avsnitt) och notes_history (tidigare versioner av en anteckning).
 * Själva anteckningen ligger kvar i notes_t. Bara additivt, aldrig DROP/DELETE. Ett avsnitt arkiveras med archived_at.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Tenant först i nycklarna. Idempotent. */
function flow_ensure_notes_team(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS notes_sections (
                tenant_id INT NOT NULL,
                id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                name VARCHAR(80) NOT NULL,
                archived_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS notes_history (
                tenant_id INT NOT NULL,
                note_id INT UNSIGNED NOT NULL,
                version INT UNSIGNED NOT NULL,
                title VARCHAR(255) NOT NULL DEFAULT \'\',
                body MEDIUMTEXT NOT NULL,
                event_at DATETIME NULL,
                event_end DATETIME NULL,
                saved_by VARCHAR(191) NOT NULL DEFAULT \'\',
                saved_at DATETIME NULL,
                PRIMARY KEY (tenant_id, note_id, version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notes_sections (
            tenant_id INTEGER NOT NULL,
            id TEXT NOT NULL,
            name TEXT NOT NULL,
            archived_at TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (tenant_id, id)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notes_history (
            tenant_id INTEGER NOT NULL,
            note_id INTEGER NOT NULL,
            version INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT \'\',
            body TEXT NOT NULL,
            event_at TEXT NULL,
            event_end TEXT NULL,
            saved_by TEXT NOT NULL DEFAULT \'\',
            saved_at TEXT NULL,
            PRIMARY KEY (tenant_id, note_id, version)
        )'
    );
}
