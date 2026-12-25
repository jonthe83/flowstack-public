<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/rules.json → inkorg_side_doc (Regler, listor, etiketter och vyer.)
 * inkorg_views läser fortfarande vyer ur samma JSON-fil vid migrate_all.
 */

function flow_migrate_inkorg_rules_module(): array
{
    return flow_migrate_declare(
        'inkorg_rules',
        'inkorg_side_doc',
        'data/inkorg/rules.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_inkorg_rules_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'rules.json',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_inkorg_rules_module()['columns']);
}

function flow_migrate_inkorg_rules_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_inkorg_rules_rows($source));
}
