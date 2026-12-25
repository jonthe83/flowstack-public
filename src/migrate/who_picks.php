<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../users/WhoPickRepository.php';

/**
 * data/who-picks.json → log_who_picks.
 * Schemat ligger i WhoPickRepository.
 */

function flow_migrate_who_picks_module(): array
{
    return flow_migrate_declare(
        'who_picks',
        'log_who_picks',
        'data/who-picks.json',
        'pick_key',
        ['pick_key', 'person', 'picked_at'],
        WhoPickRepository::migrateMysqlSql(),
        WhoPickRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_who_picks_rows(array $source): array
{
    $map = $source['picks'] ?? $source;
    $rows = [];
    foreach ($map as $key => $row) {
        if (!is_string($key) || $key === 'picks' || !is_array($row)) {
            continue;
        }
        $rows[] = [
            'pick_key' => $key,
            'person' => (string) ($row['person'] ?? ''),
            'picked_at' => (int) ($row['at'] ?? $row['picked_at'] ?? 0),
        ];
    }
    return flow_migrate_project($rows, 'pick_key', flow_migrate_who_picks_module()['columns']);
}

function flow_migrate_who_picks_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_who_picks_rows($source));
}
