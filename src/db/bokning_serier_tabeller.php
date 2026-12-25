<?php

declare(strict_types=1);

/**
 * Återkommande bokningar (kö punkt 8): en regel per serie och undantag per gång som avviker.
 * Inga rader skapas i bookings: förekomsterna räknas fram i minnet (src/bookings/series.php), så inget
 * som läser bookings (SMS-tick, flyttkö, Outlook, webhook) kan se en förekomst. Bara additivt, aldrig DROP/DELETE.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** booking_series och booking_series_exceptions. Tenant först i alla index, ingen FK. Idempotent. */
function flow_ensure_booking_series_tables(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_series (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT \'active\',
                freq VARCHAR(8) NOT NULL DEFAULT \'week\',
                interval_n TINYINT NOT NULL DEFAULT 1,
                weekdays VARCHAR(13) NOT NULL DEFAULT \'\',
                anchor_date DATE NOT NULL,
                start_time CHAR(5) NOT NULL DEFAULT \'09:00\',
                end_time CHAR(5) NOT NULL DEFAULT \'10:00\',
                end_kind VARCHAR(8) NOT NULL DEFAULT \'never\',
                end_count INT NULL,
                until_date DATE NULL,
                seq_offset INT NOT NULL DEFAULT 0,
                split_from BIGINT NULL,
                customer_id BIGINT NULL,
                contact_id VARCHAR(64) NULL,
                customer_name VARCHAR(191) NOT NULL DEFAULT \'\',
                heading VARCHAR(191) NULL,
                email VARCHAR(191) NULL,
                phone VARCHAR(64) NULL,
                address VARCHAR(255) NULL,
                notes TEXT NULL,
                assignee VARCHAR(191) NOT NULL DEFAULT \'\',
                assignees TEXT NULL,
                company VARCHAR(32) NULL,
                job_type VARCHAR(255) NULL,
                created_by VARCHAR(191) NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_series_exceptions (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                series_id BIGINT NOT NULL,
                occ_date DATE NOT NULL,
                kind VARCHAR(10) NOT NULL DEFAULT \'changed\',
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                customer_name VARCHAR(191) NULL,
                contact_id VARCHAR(64) NULL,
                email VARCHAR(191) NULL,
                phone VARCHAR(64) NULL,
                address VARCHAR(255) NULL,
                notes TEXT NULL,
                assignee VARCHAR(191) NULL,
                assignees TEXT NULL,
                job_type VARCHAR(255) NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY booking_series_exc_key (tenant_id, series_id, occ_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_series (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT \'active\',
                freq TEXT NOT NULL DEFAULT \'week\',
                interval_n INTEGER NOT NULL DEFAULT 1,
                weekdays TEXT NOT NULL DEFAULT \'\',
                anchor_date TEXT NOT NULL,
                start_time TEXT NOT NULL DEFAULT \'09:00\',
                end_time TEXT NOT NULL DEFAULT \'10:00\',
                end_kind TEXT NOT NULL DEFAULT \'never\',
                end_count INTEGER NULL,
                until_date TEXT NULL,
                seq_offset INTEGER NOT NULL DEFAULT 0,
                split_from INTEGER NULL,
                customer_id INTEGER NULL,
                contact_id TEXT NULL,
                customer_name TEXT NOT NULL DEFAULT \'\',
                heading TEXT NULL,
                email TEXT NULL,
                phone TEXT NULL,
                address TEXT NULL,
                notes TEXT NULL,
                assignee TEXT NOT NULL DEFAULT \'\',
                assignees TEXT NULL,
                company TEXT NULL,
                job_type TEXT NULL,
                created_by TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_series_exceptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                series_id INTEGER NOT NULL,
                occ_date TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT \'changed\',
                starts_at TEXT NULL,
                ends_at TEXT NULL,
                customer_name TEXT NULL,
                contact_id TEXT NULL,
                email TEXT NULL,
                phone TEXT NULL,
                address TEXT NULL,
                notes TEXT NULL,
                assignee TEXT NULL,
                assignees TEXT NULL,
                job_type TEXT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (tenant_id, series_id, occ_date)
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['booking_series', 'booking_series_exceptions']);
}
