<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/inkorg/graph-daily.json → graph_daily.
 */

function flow_migrate_graph_daily_module(): array
{
    $schema = flow_migrate_doc_schema('graph_daily', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'graph_daily',
        'graph_daily',
        'data/inkorg/graph-daily.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_graph_daily_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'graph_daily', flow_migrate_graph_daily_module()['columns']);
}

function flow_migrate_graph_daily_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_graph_daily_rows($source));
}
