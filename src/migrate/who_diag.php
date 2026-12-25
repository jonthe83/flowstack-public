<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/who-diag.jsonl → log_lines (Who-diagnostik).
 */

function flow_migrate_who_diag_module(): array
{
    require_once __DIR__ . '/log_lines.php';
    $schema = flow_migrate_log_lines_schema();
    return flow_migrate_declare(
        'who_diag',
        'log_lines',
        'data/who-diag.jsonl',
        'line_key',
        ['line_key', 'kind', 'line_hash', 'at', 'payload'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_who_diag_rows(array $source): array
{
    require_once __DIR__ . '/log_lines.php';
    return flow_migrate_log_lines_rows($source, 'who_diag');
}

function flow_migrate_who_diag_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_who_diag_rows($source));
}
