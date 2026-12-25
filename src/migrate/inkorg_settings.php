<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/settings.json → inkorg_side_doc (Inkorgsinställningar.)
 * Dokumentet är samma array som filen. Vyer ur rules.json är inkorg_views.
 */

function flow_migrate_inkorg_settings_module(): array
{
    return flow_migrate_declare(
        'inkorg_settings',
        'inkorg_side_doc',
        'data/inkorg/settings.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_inkorg_settings_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'settings.json',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_inkorg_settings_module()['columns']);
}

function flow_migrate_inkorg_settings_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_inkorg_settings_rows($source));
}
