<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/rebook-log.json → inkorg_side_doc (Ombokningslogg.)
 */

function flow_migrate_rebook_log_module(): array
{
    return flow_migrate_declare(
        'rebook_log',
        'inkorg_side_doc',
        'data/inkorg/rebook-log.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_rebook_log_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'rebook-log',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_rebook_log_module()['columns']);
}

function flow_migrate_rebook_log_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_rebook_log_rows($source));
}
