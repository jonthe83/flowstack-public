<?php

declare(strict_types=1);

/**
 * CRM-relation per kontakt (docs/crm.md, STATUS.md). Egen tabell, så contacts och flows vägar är orörda.
 * Ingen rad = «ej klassad än». source 'manuell' vinner alltid över 'auto'. Bara additivt; ingen JSON-kolumn.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Schemaregistret (src/schema_registry.php, lat post): skapar contact_relation och dess index. Idempotent. */
function flow_ensure_crm_relation(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if (function_exists('flow_schema_ddl_allowed') && !flow_schema_ddl_allowed()) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_relation (
                tenant_id INT NOT NULL,
                contact_id VARCHAR(32) NOT NULL,
                relation VARCHAR(16) NOT NULL,
                source VARCHAR(8) NOT NULL DEFAULT \'auto\',
                confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
                reason VARCHAR(191) NOT NULL DEFAULT \'\',
                step VARCHAR(8) NOT NULL DEFAULT \'\',
                set_by VARCHAR(64) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, contact_id),
                KEY contact_relation_rel (tenant_id, relation, updated_at),
                KEY contact_relation_src (tenant_id, source, relation)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' // samma teckenuppsättning och kollation som contacts, annars Illegal mix of collations i JOIN
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contact_relation (
                tenant_id INTEGER NOT NULL,
                contact_id TEXT NOT NULL,
                relation TEXT NOT NULL,
                source TEXT NOT NULL DEFAULT \'auto\',
                confidence INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL DEFAULT \'\',
                step TEXT NOT NULL DEFAULT \'\',
                set_by TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, contact_id)
            )'
        );
        $have = flow_existing_index_names($pdo, 'contact_relation', 'sqlite');
        if (!in_array('contact_relation_rel', $have, true)) {
            flow_list_index_create($pdo, 'CREATE INDEX contact_relation_rel ON contact_relation (tenant_id, relation, updated_at)');
        }
        if (!in_array('contact_relation_src', $have, true)) {
            flow_list_index_create($pdo, 'CREATE INDEX contact_relation_src ON contact_relation (tenant_id, source, relation)');
        }
    }
}
