<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/hs-uncertain-open.json → inkorg_side_doc (Osäkra öppna Help Scout-ärenden.)
 */

function flow_migrate_hs_uncertain_open_module(): array
{
    return flow_migrate_declare(
        'hs_uncertain_open',
        'inkorg_side_doc',
        'data/inkorg/hs-uncertain-open.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_hs_uncertain_open_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'hs-uncertain-open',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_hs_uncertain_open_module()['columns']);
}

function flow_migrate_hs_uncertain_open_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_hs_uncertain_open_rows($source));
}
