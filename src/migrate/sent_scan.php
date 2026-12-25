<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/graph-sent-scan.json → sent_scan. Utskicksskann per person som dokument.
 */

function flow_migrate_sent_scan_module(): array
{
    $schema = flow_migrate_doc_schema('sent_scan', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'sent_scan',
        'sent_scan',
        'data/graph-sent-scan.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_sent_scan_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'sent_scan', flow_migrate_sent_scan_module()['columns']);
}

function flow_migrate_sent_scan_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_sent_scan_rows($source));
}
