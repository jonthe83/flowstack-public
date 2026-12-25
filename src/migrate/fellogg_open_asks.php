<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/fellogg-open-asks.json → log_docs.fellogg_open_asks.
 */

function flow_migrate_fellogg_open_asks_module(): array
{
    $schema = flow_migrate_doc_schema('log_docs', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'fellogg_open_asks',
        'log_docs',
        'data/fellogg-open-asks.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_fellogg_open_asks_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'fellogg_open_asks', flow_migrate_fellogg_open_asks_module()['columns']);
}

function flow_migrate_fellogg_open_asks_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_fellogg_open_asks_rows($source));
}
