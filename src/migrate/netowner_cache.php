<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * Nätbolagsförslag per adress-hash (KOM-157) → netowner_cache. Bara SQL, ingen fil (json-namnet är bara deklaration; remain-sökvägen är tom, så ingen fil läses eller skrivs).
 */

function flow_migrate_netowner_cache_module(): array
{
    $schema = flow_migrate_doc_schema('netowner_cache', 'doc_key', 'VARCHAR(64)', 'TEXT');
    return flow_migrate_declare(
        'netowner_cache',
        'netowner_cache',
        'netowner-cache.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_netowner_cache_rows(array $source): array
{
    return flow_migrate_doc_rows($source, 'doc_key', 'netowner_cache', flow_migrate_netowner_cache_module()['columns']);
}

function flow_migrate_netowner_cache_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_netowner_cache_rows($source));
}
