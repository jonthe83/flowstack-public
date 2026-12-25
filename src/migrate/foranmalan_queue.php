<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * foranmalan-webhook-queue.json (FULLMAKT_DATA) → foranmalan_queue. Bara SQL. Filen läses en gång om raden saknas.
 */

function flow_migrate_foranmalan_queue_module(): array
{
    $schema = flow_migrate_doc_schema('foranmalan_queue', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'foranmalan_queue',
        'foranmalan_queue',
        'foranmalan-webhook-queue.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_foranmalan_queue_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'foranmalan_queue', flow_migrate_foranmalan_queue_module()['columns']);
}

function flow_migrate_foranmalan_queue_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_foranmalan_queue_rows($source));
}
