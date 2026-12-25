<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/quote-queue.json → quote_queue. Ett dokument.
 */

function flow_migrate_quote_queue_module(): array
{
    $schema = flow_migrate_doc_schema('quote_queue', 'doc_key', 'VARCHAR(64)', 'TEXT');

    return flow_migrate_declare(
        'quote_queue',
        'quote_queue',
        'data/quote-queue.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_quote_queue_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'quote_queue', flow_migrate_quote_queue_module()['columns']);
}

function flow_migrate_quote_queue_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_quote_queue_rows($source));
}
