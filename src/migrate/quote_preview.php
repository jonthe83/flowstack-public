<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../inkorg_side/SideRepository.php';

/**
 * data/inkorg/quote-preview.json → inkorg_side_doc (Offertförhandsvisning.)
 */

function flow_migrate_quote_preview_module(): array
{
    return flow_migrate_declare(
        'quote_preview',
        'inkorg_side_doc',
        'data/inkorg/quote-preview.json',
        'name',
        ['name', 'payload', 'imported'],
        SideRepository::migrateMysqlSql(),
        SideRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_quote_preview_rows(array $source): array
{
    return flow_migrate_project([[
        'name' => 'quote-preview',
        'payload' => flow_migrate_payload($source),
        'imported' => 0,
    ]], 'name', flow_migrate_quote_preview_module()['columns']);
}

function flow_migrate_quote_preview_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_quote_preview_rows($source));
}
