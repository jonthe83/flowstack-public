<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/notes.json → notes. Payload är kanonisk anteckning. next_id ligger i notes_state.
 */

function flow_migrate_notes_module(): array
{
    return flow_migrate_declare(
        'notes',
        'notes',
        'data/notes.json',
        'id',
        ['id', 'payload'],
        <<<'SQL'
CREATE TABLE IF NOT EXISTS notes (
    id INT UNSIGNED NOT NULL,
    tenant_id INT NOT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        <<<'SQL'
CREATE TABLE IF NOT EXISTS notes (
    id INTEGER PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    payload TEXT NOT NULL
)
SQL
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_notes_rows(array $source): array
{
    $rows = [];
    foreach (flow_migrate_list($source, 'notes') as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $row['id'] = $id;
        $rows[] = ['id' => $id, 'payload' => flow_migrate_payload($row)];
    }
    return flow_migrate_project($rows, 'id', flow_migrate_notes_module()['columns']);
}

function flow_migrate_notes_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_notes_rows($source));
}
