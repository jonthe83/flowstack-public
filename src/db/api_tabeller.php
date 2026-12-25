<?php

declare(strict_types=1);

/**
 * Flowstack REST-API (/api/v1): flow_api_keys (personliga Bearer-nycklar, bara SHA-256-hash, aldrig klartext) och
 * flow_api_audit (logg över skrivningar och misslyckad auth, aldrig PII). Bara additivt, aldrig DROP eller radering.
 * Inga FK. Nycklar återkallas (revoked_at), de raderas inte.
 * Tabellerna ligger medvetet inte i FLOW_TENANT_TABLES: en nyckel slås upp på sin hash över kundgränsen (hashen är unik och
 * bär kunden), och varje annan fråga i src/api/ApiRepository.php filtrerar ändå på tenant_id.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * OAuth 2.1 för /api/mcp (Fas 2): flow_oauth_clients (DCR-klienter), flow_oauth_codes (engångskoder) och flow_oauth_tokens
 * (access- och refresh-tokens). Bara SHA-256-hash av koder och tokens, aldrig klartext. Inga FK, bara additivt.
 * Som flow_api_keys ligger tabellerna medvetet inte i FLOW_TENANT_TABLES (hash-uppslag över kundgränsen); alla andra
 * frågor i src/api/OAuthRepository.php filtrerar på tenant_id. flow_oauth_clients är kundlös (DCR sker före inloggning).
 */
function flow_ensure_oauth_tables(PDO $pdo, string $driver): void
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
            'CREATE TABLE IF NOT EXISTS flow_oauth_clients (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                client_id VARCHAR(64) NOT NULL,
                client_name VARCHAR(120) NOT NULL DEFAULT \'\',
                redirect_uris TEXT NOT NULL,
                grant_types VARCHAR(255) NOT NULL DEFAULT \'[]\',
                response_types VARCHAR(255) NOT NULL DEFAULT \'[]\',
                token_endpoint_auth_method VARCHAR(32) NOT NULL DEFAULT \'none\',
                created_ip_hash CHAR(64) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                UNIQUE KEY flow_oauth_clients_cid (client_id)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_oauth_codes (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                code_hash CHAR(64) NOT NULL,
                client_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                user_id INT NOT NULL,
                redirect_uri VARCHAR(512) NOT NULL,
                code_challenge VARCHAR(128) NOT NULL,
                code_challenge_method VARCHAR(8) NOT NULL DEFAULT \'S256\',
                scopes VARCHAR(255) NOT NULL DEFAULT \'[]\',
                family_id CHAR(32) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY flow_oauth_codes_hash (code_hash),
                KEY flow_oauth_codes_family (family_id)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_oauth_tokens (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                token_hash CHAR(64) NOT NULL,
                token_type VARCHAR(8) NOT NULL,
                token_prefix VARCHAR(32) NOT NULL DEFAULT \'\',
                family_id CHAR(32) NOT NULL,
                client_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                user_id INT NOT NULL,
                scopes VARCHAR(255) NOT NULL DEFAULT \'[]\',
                expires_at DATETIME NOT NULL,
                last_used_at DATETIME NULL,
                used_at DATETIME NULL,
                revoked_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY flow_oauth_tokens_hash (token_hash),
                KEY flow_oauth_tokens_family (family_id),
                KEY flow_oauth_tokens_user (tenant_id, user_id)
            )' . $tail
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS flow_oauth_clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id TEXT NOT NULL,
            client_name TEXT NOT NULL DEFAULT \'\',
            redirect_uris TEXT NOT NULL,
            grant_types TEXT NOT NULL DEFAULT \'[]\',
            response_types TEXT NOT NULL DEFAULT \'[]\',
            token_endpoint_auth_method TEXT NOT NULL DEFAULT \'none\',
            created_ip_hash TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS flow_oauth_clients_cid ON flow_oauth_clients (client_id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS flow_oauth_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code_hash TEXT NOT NULL,
            client_id TEXT NOT NULL,
            tenant_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            redirect_uri TEXT NOT NULL,
            code_challenge TEXT NOT NULL,
            code_challenge_method TEXT NOT NULL DEFAULT \'S256\',
            scopes TEXT NOT NULL DEFAULT \'[]\',
            family_id TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            used_at TEXT NULL,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS flow_oauth_codes_hash ON flow_oauth_codes (code_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS flow_oauth_codes_family ON flow_oauth_codes (family_id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS flow_oauth_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token_hash TEXT NOT NULL,
            token_type TEXT NOT NULL,
            token_prefix TEXT NOT NULL DEFAULT \'\',
            family_id TEXT NOT NULL,
            client_id TEXT NOT NULL,
            tenant_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            scopes TEXT NOT NULL DEFAULT \'[]\',
            expires_at TEXT NOT NULL,
            last_used_at TEXT NULL,
            used_at TEXT NULL,
            revoked_at TEXT NULL,
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS flow_oauth_tokens_hash ON flow_oauth_tokens (token_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS flow_oauth_tokens_family ON flow_oauth_tokens (family_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS flow_oauth_tokens_user ON flow_oauth_tokens (tenant_id, user_id)');
}

/** API-tabellerna (nycklar och audit) och OAuth-tabellerna. Idempotent. */
function flow_ensure_api_tables(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_ensure_oauth_tables($pdo, $driver); // OAuth-tabellerna följer med (samma schemaregisterpost)
    if ($driver === 'mysql') {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci';
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_api_keys (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                user_id INT NOT NULL,
                label VARCHAR(120) NOT NULL DEFAULT \'\',
                prefix VARCHAR(32) NOT NULL DEFAULT \'\',
                key_hash CHAR(64) NOT NULL,
                scopes VARCHAR(255) NOT NULL DEFAULT \'[]\',
                created_at DATETIME NOT NULL,
                last_used_at DATETIME NULL,
                expires_at DATETIME NULL,
                revoked_at DATETIME NULL,
                UNIQUE KEY flow_api_keys_hash (key_hash),
                KEY flow_api_keys_user (tenant_id, user_id)
            )' . $tail
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_api_audit (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT NOT NULL,
                user_id INT NOT NULL DEFAULT 0,
                key_prefix VARCHAR(32) NOT NULL DEFAULT \'\',
                method VARCHAR(8) NOT NULL DEFAULT \'\',
                path VARCHAR(255) NOT NULL DEFAULT \'\',
                status_code SMALLINT NOT NULL DEFAULT 0,
                target_type VARCHAR(32) NOT NULL DEFAULT \'\',
                target_id VARCHAR(64) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                KEY flow_api_audit_tenant (tenant_id, created_at)
            )' . $tail
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS flow_api_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            label TEXT NOT NULL DEFAULT \'\',
            prefix TEXT NOT NULL DEFAULT \'\',
            key_hash TEXT NOT NULL,
            scopes TEXT NOT NULL DEFAULT \'[]\',
            created_at TEXT NOT NULL,
            last_used_at TEXT NULL,
            expires_at TEXT NULL,
            revoked_at TEXT NULL
        )'
    );
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS flow_api_keys_hash ON flow_api_keys (key_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS flow_api_keys_user ON flow_api_keys (tenant_id, user_id)');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS flow_api_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL DEFAULT 0,
            key_prefix TEXT NOT NULL DEFAULT \'\',
            method TEXT NOT NULL DEFAULT \'\',
            path TEXT NOT NULL DEFAULT \'\',
            status_code INTEGER NOT NULL DEFAULT 0,
            target_type TEXT NOT NULL DEFAULT \'\',
            target_id TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS flow_api_audit_tenant ON flow_api_audit (tenant_id, created_at)');
}
