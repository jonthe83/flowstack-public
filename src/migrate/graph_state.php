<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/inkorg/graph-state.json → graph_state. Prenumerationer och delta som ett dokument.
 */

function flow_migrate_graph_state_module(): array
{
    $schema = flow_migrate_doc_schema('graph_state', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'graph_state',
        'graph_state',
        'data/inkorg/graph-state.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_graph_state_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'graph_state', flow_migrate_graph_state_module()['columns']);
}

function flow_migrate_graph_state_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_graph_state_rows($source));
}
