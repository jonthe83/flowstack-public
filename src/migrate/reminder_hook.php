<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/inkorg/reminder-hook.jsonl → log_lines (Hook-audit för påminnelser).
 */

function flow_migrate_reminder_hook_module(): array
{
    require_once __DIR__ . '/log_lines.php';
    $schema = flow_migrate_log_lines_schema();
    return flow_migrate_declare(
        'reminder_hook',
        'log_lines',
        'data/inkorg/reminder-hook.jsonl',
        'line_key',
        ['line_key', 'kind', 'line_hash', 'at', 'payload'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_reminder_hook_rows(array $source): array
{
    require_once __DIR__ . '/log_lines.php';
    return flow_migrate_log_lines_rows($source, 'reminder_hook');
}

function flow_migrate_reminder_hook_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_reminder_hook_rows($source));
}
