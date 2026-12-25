<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * lm-fastighet-cache.json (privat/) → lm_fastighet_cache. Bara SQL. Filen läses en gång om raden saknas.
 */

function flow_migrate_lm_fastighet_cache_module(): array
{
    $schema = flow_migrate_doc_schema('lm_fastighet_cache', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'lm_fastighet_cache',
        'lm_fastighet_cache',
        'lm-fastighet-cache.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_lm_fastighet_cache_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'lm_fastighet_cache', flow_migrate_lm_fastighet_cache_module()['columns']);
}

function flow_migrate_lm_fastighet_cache_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_lm_fastighet_cache_rows($source));
}
