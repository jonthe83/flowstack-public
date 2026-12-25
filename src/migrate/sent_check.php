<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/graph-sent-check.json → sent_check. Ett dokument.
 */

function flow_migrate_sent_check_module(): array
{
    $schema = flow_migrate_doc_schema('sent_check', 'doc_key', 'VARCHAR(64)', 'TEXT');

    return flow_migrate_declare(
        'sent_check',
        'sent_check',
        'data/graph-sent-check.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_sent_check_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'sent_check', flow_migrate_sent_check_module()['columns']);
}

function flow_migrate_sent_check_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_sent_check_rows($source));
}
