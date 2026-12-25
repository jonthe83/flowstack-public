<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkop/InkopRepository.php';

/**
 * data/inkop-mallar.json → inkop_mallar. En mall per rad.
 * Schemat och upserten ligger i InkopRepository.
 */

function flow_migrate_inkop_mallar_module(): array
{
    return flow_migrate_declare(
        'inkop_mallar',
        'inkop_mallar',
        'data/inkop-mallar.json',
        'mall_id',
        ['mall_id', 'payload'],
        InkopRepository::mysqlSchemaSql(),
        InkopRepository::sqliteSchemaSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_inkop_mallar_rows(array $source): array
{
    $rows = [];
    foreach ($source as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? $key));
        if ($id === '') {
            continue;
        }
        $row['id'] = $id;
        $rows[] = [
            'mall_id' => $id,
            'payload' => flow_migrate_payload($row),
        ];
    }

    return flow_migrate_project($rows, 'mall_id', flow_migrate_inkop_mallar_module()['columns']);
}

function flow_migrate_inkop_mallar_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_inkop_mallar_rows($source));
}
