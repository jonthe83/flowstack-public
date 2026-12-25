<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';

/**
 * data/inkorg/reminder-follow.jsonl → log_lines (Påminnelse-follow).
 */

function flow_migrate_reminder_follow_module(): array
{
    require_once __DIR__ . '/log_lines.php';
    $schema = flow_migrate_log_lines_schema();
    return flow_migrate_declare(
        'reminder_follow',
        'log_lines',
        'data/inkorg/reminder-follow.jsonl',
        'line_key',
        ['line_key', 'kind', 'line_hash', 'at', 'payload'],
        $schema['mysql'],
        $schema['sqlite']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_reminder_follow_rows(array $source): array
{
    require_once __DIR__ . '/log_lines.php';
    return flow_migrate_log_lines_rows($source, 'reminder_follow');
}

function flow_migrate_reminder_follow_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_reminder_follow_rows($source));
}
