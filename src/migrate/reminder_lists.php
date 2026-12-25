<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/store.json → reminder_lists. Ingen flagga, inget hook.
 */

function flow_migrate_reminder_lists_module(): array
{
    return flow_migrate_module(
        'reminder_lists',
        'reminder_lists',
        'data/store.json',
        'id',
        ['id', 'name', 'created_at'],
        <<<'SQL'
CREATE TABLE IF NOT EXISTS reminder_lists (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT NOT NULL,
    name VARCHAR(191) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        <<<'SQL'
CREATE TABLE IF NOT EXISTS reminder_lists (
    id INTEGER PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    created_at TEXT NOT NULL
)
SQL
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_reminder_lists_rows(array $source): array
{
    $list = isset($source['reminder_lists']) && is_array($source['reminder_lists']) ? $source['reminder_lists'] : $source;
    $rows = [];
    foreach ($list as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $name = flow_migrate_text(isset($row['name']) ? (string) $row['name'] : null);
        if ($id <= 0 || $name === null) {
            continue;
        }
        $rows[] = [
            'id' => $id,
            'name' => $name,
            'created_at' => flow_migrate_text(isset($row['created_at']) ? (string) $row['created_at'] : null) ?? '1970-01-01 00:00:00',
        ];
    }
    if ($rows === [] && isset($source['reminders'])) {
        $rows[] = ['id' => 1, 'name' => 'Påminnelser', 'created_at' => '1970-01-01 00:00:00'];
    }
    return flow_migrate_project($rows, 'id', flow_migrate_reminder_lists_module()['columns']);
}

function flow_migrate_reminder_lists_checksum(array $rows): string
{
    return flow_migrate_checksum(flow_migrate_reminder_lists_rows($rows));
}
