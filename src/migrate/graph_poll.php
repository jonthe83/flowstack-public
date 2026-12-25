<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/inkorg/graph-poll.json → graph_poll.
 */

function flow_migrate_graph_poll_module(): array
{
    $schema = flow_migrate_doc_schema('graph_poll', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'graph_poll',
        'graph_poll',
        'data/inkorg/graph-poll.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_graph_poll_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'graph_poll', flow_migrate_graph_poll_module()['columns']);
}

function flow_migrate_graph_poll_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_graph_poll_rows($source));
}
