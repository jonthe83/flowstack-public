<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once dirname(__DIR__) . '/logg/LogRepository.php'; // flow_log_line_key måste alltid finnas, annars uteblir suffixet tyst

/**
 * Delad tabell för jsonl-loggar. Anropas av who_diag, reminder_follow, reminder_hook och app_errors.
 */

function flow_migrate_log_lines_schema(): array
{
    return [
        'mysql' => <<<'SQL'
CREATE TABLE IF NOT EXISTS log_lines (
    line_key CHAR(97) NOT NULL,
    tenant_id INT NOT NULL,
    kind VARCHAR(32) NOT NULL,
    line_hash CHAR(64) NOT NULL,
    at VARCHAR(40) NOT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (line_key),
    UNIQUE KEY log_lines_kind_hash (kind, line_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'sqlite' => <<<'SQL'
CREATE TABLE IF NOT EXISTS log_lines (
    line_key TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    line_hash TEXT NOT NULL,
    at TEXT NOT NULL,
    payload TEXT NOT NULL,
    UNIQUE (kind, line_hash)
)
SQL,
    ];
}

/**
 * @param array<string, mixed> $source
 * @return list<array<string, mixed>>
 */
function flow_migrate_log_lines_rows(array $source, string $kind): array
{
    $lines = $source['lines'] ?? $source;
    if (isset($lines['lines']) && is_array($lines['lines'])) {
        $lines = $lines['lines'];
    }
    if (is_string($lines)) {
        $lines = preg_split("/\r\n|\n|\r/", $lines) ?: [];
    }
    if (!is_array($lines)) {
        return [];
    }
    $tenant = function_exists('flow_tenant_param') ? flow_tenant_param() : 1;
    $rows = [];
    foreach ($lines as $line) {
        $at = '';
        if (is_array($line)) {
            $clean = flow_migrate_redact($line);
            if (!is_array($clean)) {
                continue;
            }
            $at = flow_migrate_text((string) ($clean['at'] ?? $clean['time'] ?? '')) ?? '';
            $payload = flow_migrate_payload($clean);
        } else {
            $text = trim((string) $line);
            if ($text === '') {
                continue;
            }
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $clean = flow_migrate_redact($decoded);
                $at = is_array($clean) ? (flow_migrate_text((string) ($clean['at'] ?? $clean['time'] ?? '')) ?? '') : '';
                $payload = flow_migrate_payload($clean);
            } else {
                $redacted = flow_migrate_redact($text);
                $payload = is_string($redacted) ? trim($redacted) : '';
                if ($payload === '') {
                    continue;
                }
            }
        }
        // Samma suffix som körningen: kund N>1 får egen hash (UNIQUE (kind, line_hash) är global), kund 1 oförändrad.
        $hash = hash('sha256', $payload);
        $hash = flow_log_line_key($hash, $tenant);
        $rows[] = [
            'line_key' => $kind . ':' . $hash,
            'kind' => $kind,
            'line_hash' => $hash,
            'at' => $at,
            'payload' => $payload,
        ];
    }
    return flow_migrate_project($rows, 'line_key', ['line_key', 'kind', 'line_hash', 'at', 'payload']);
}
