<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/auto-send-cap.json → inkorg_side_doc (Tak för automatiskt utskick.)
 */

function flow_migrate_auto_send_cap_module(): array
{
    return flow_migrate_declare(
        'auto_send_cap',
        'inkorg_side_doc',
        'data/inkorg/auto-send-cap.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_auto_send_cap_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'auto-send-cap',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_auto_send_cap_module()['columns']);
}

function flow_migrate_auto_send_cap_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_auto_send_cap_rows($source));
}
