<?php

declare(strict_types=1);

/**
 * AI-medarbetaren: ai_settings, ai_app_settings, ai_permissions, ai_usage, ai_log och ai_drafts. Bara additivt, aldrig
 * DROP eller radering. Belopp i ören (BIGINT). Inga FK. Saknad rad betyder förvalet (allt av, tak 0).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** De sex tabellerna. Tenant först i alla index. Idempotent. */
function flow_ensure_ai_tables(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci';
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_settings (
                tenant_id INT NOT NULL,
                enabled TINYINT NOT NULL DEFAULT 0,
                account_active TINYINT NOT NULL DEFAULT 0,
                paused TINYINT NOT NULL DEFAULT 0,
                paused_at DATETIME NULL,
                paused_by VARCHAR(191) NOT NULL DEFAULT \'\',
                updated_at DATETIME NULL,
                updated_by VARCHAR(191) NOT NULL DEFAULT \'\',
                UNIQUE KEY ai_settings_key (tenant_id)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_app_settings (
                tenant_id INT NOT NULL,
                app VARCHAR(16) NOT NULL,
                enabled TINYINT NOT NULL DEFAULT 0,
                cap_ore BIGINT NOT NULL DEFAULT 0,
                updated_at DATETIME NULL,
                UNIQUE KEY ai_app_settings_key (tenant_id, app)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_permissions (
                tenant_id INT NOT NULL,
                perm_key VARCHAR(32) NOT NULL,
                granted TINYINT NOT NULL DEFAULT 0,
                updated_at DATETIME NULL,
                UNIQUE KEY ai_permissions_key (tenant_id, perm_key)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_usage (
                tenant_id INT NOT NULL,
                app VARCHAR(16) NOT NULL,
                period CHAR(7) NOT NULL,
                cost_ore BIGINT NOT NULL DEFAULT 0,
                calls INT NOT NULL DEFAULT 0,
                UNIQUE KEY ai_usage_key (tenant_id, app, period)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_log (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                app VARCHAR(16) NOT NULL DEFAULT \'\',
                kind VARCHAR(16) NOT NULL,
                summary VARCHAR(190) NOT NULL DEFAULT \'\',
                ref_kind VARCHAR(16) NOT NULL DEFAULT \'\',
                ref_id VARCHAR(64) NOT NULL DEFAULT \'\',
                actor VARCHAR(191) NOT NULL DEFAULT \'\'
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_drafts (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                app VARCHAR(16) NOT NULL DEFAULT \'\',
                kind VARCHAR(8) NOT NULL,
                title VARCHAR(190) NOT NULL DEFAULT \'\',
                subtitle VARCHAR(190) NOT NULL DEFAULT \'\',
                body MEDIUMTEXT NULL,
                why VARCHAR(255) NOT NULL DEFAULT \'\',
                ref_kind VARCHAR(16) NOT NULL DEFAULT \'\',
                ref_id VARCHAR(64) NOT NULL DEFAULT \'\',
                status VARCHAR(10) NOT NULL DEFAULT \'vantar\',
                decided_at DATETIME NULL,
                decided_by VARCHAR(191) NOT NULL DEFAULT \'\'
            )' . $tail
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_settings (
                tenant_id INTEGER NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 0,
                account_active INTEGER NOT NULL DEFAULT 0,
                paused INTEGER NOT NULL DEFAULT 0,
                paused_at TEXT NULL,
                paused_by TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NULL,
                updated_by TEXT NOT NULL DEFAULT \'\',
                UNIQUE (tenant_id)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_app_settings (
                tenant_id INTEGER NOT NULL,
                app TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 0,
                cap_ore INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NULL,
                UNIQUE (tenant_id, app)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_permissions (
                tenant_id INTEGER NOT NULL,
                perm_key TEXT NOT NULL,
                granted INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NULL,
                UNIQUE (tenant_id, perm_key)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_usage (
                tenant_id INTEGER NOT NULL,
                app TEXT NOT NULL,
                period TEXT NOT NULL,
                cost_ore INTEGER NOT NULL DEFAULT 0,
                calls INTEGER NOT NULL DEFAULT 0,
                UNIQUE (tenant_id, app, period)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                app TEXT NOT NULL DEFAULT \'\',
                kind TEXT NOT NULL,
                summary TEXT NOT NULL DEFAULT \'\',
                ref_kind TEXT NOT NULL DEFAULT \'\',
                ref_id TEXT NOT NULL DEFAULT \'\',
                actor TEXT NOT NULL DEFAULT \'\'
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ai_drafts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                app TEXT NOT NULL DEFAULT \'\',
                kind TEXT NOT NULL,
                title TEXT NOT NULL DEFAULT \'\',
                subtitle TEXT NOT NULL DEFAULT \'\',
                body TEXT NULL,
                why TEXT NOT NULL DEFAULT \'\',
                ref_kind TEXT NOT NULL DEFAULT \'\',
                ref_id TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL DEFAULT \'vantar\',
                decided_at TEXT NULL,
                decided_by TEXT NOT NULL DEFAULT \'\'
            )'
        );
    }
    flow_ensure_tenant_indexes($pdo, $driver, ['ai_settings', 'ai_app_settings', 'ai_permissions', 'ai_usage', 'ai_log', 'ai_drafts']);
}
