<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/json_sql_roll.php';

/**
 * Kalenderloggens dokumentregler. JSON-dokumentet ersätter SQL-dokumentet
 * när de skiljer sig. log_lines rörs inte. Filen på disk skrivs inte.
 * dry saknas betyder dry=1.
 */

function flow_calendar_log_sql_dry(array $input): bool
{
    if (array_key_exists('write', $input) && ($input['write'] === 1 || $input['write'] === '1' || $input['write'] === true)) {
        return false;
    }
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/** @return array<string, mixed> */
function flow_calendar_log_sql_json_doc(): array
{
    $path = function_exists('flow_calendar_log_path') ? flow_calendar_log_path() : '';
    if ($path === '' || !is_file($path)) {
        return function_exists('flow_calendar_log_empty') ? flow_calendar_log_empty() : ['entries' => [], 'backfilled' => false];
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return function_exists('flow_calendar_log_empty') ? flow_calendar_log_empty() : ['entries' => [], 'backfilled' => false];
    }

    return function_exists('flow_calendar_log_normalize') ? flow_calendar_log_normalize($data) : $data;
}

/** Dokumentet, utan händelserader. null när SQL saknar dokumentet. */
function flow_calendar_log_sql_current(): ?array
{
    if (function_exists('flow_log_doc_get')) {
        $data = flow_log_doc_get('calendar_log');
        if (is_array($data)) {
            return function_exists('flow_calendar_log_normalize') ? flow_calendar_log_normalize($data) : $data;
        }
    }
    $pdo = function_exists('flow_sql_store_pdo') ? flow_sql_store_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_sql_doc_get')) {
        $data = flow_sql_doc_get($pdo, 'calendar_log');
        if (is_array($data)) {
            return function_exists('flow_calendar_log_normalize') ? flow_calendar_log_normalize($data) : $data;
        }
    }

    return null;
}

function flow_calendar_log_sql_checksum(array $doc): string
{
    $entries = array_values(is_array($doc['entries'] ?? null) ? $doc['entries'] : []);
    $json = json_encode(['entries' => $entries, 'backfilled' => !empty($doc['backfilled'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return is_string($json) ? hash('sha256', $json) : '';
}

function flow_calendar_log_sql_put(array $payload): bool
{
    if (function_exists('flow_log_calendar_save') && flow_log_calendar_save($payload)) {
        return true;
    }
    $pdo = function_exists('flow_sql_store_pdo') ? flow_sql_store_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_sql_doc_put')) {
        flow_sql_doc_put($pdo, 'calendar_log', $payload);

        return true;
    }
    $log = function_exists('flow_log_pdo') ? flow_log_pdo() : null;
    if ($log instanceof PDO && function_exists('flow_log_doc_put_pdo')) {
        flow_log_doc_put_pdo($log, 'calendar_log', $payload);

        return true;
    }

    return false;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_calendar_log_sql_resync(array $input): array
{
    $dry = flow_calendar_log_sql_dry($input);
    $path = function_exists('flow_calendar_log_path') ? flow_calendar_log_path() : '';
    if (flow_sql_json_source_missing($path, ['entries'])) {
        $sql = flow_calendar_log_sql_current();

        return flow_sql_json_source_skip($dry, 'calendar_log.sql_resync') + [
            'json_entries' => 0,
            'sql_entries' => is_array($sql) ? count($sql['entries'] ?? []) : 0,
        ];
    }
    if (array_key_exists('rollback', $input)) {
        $on = !($input['rollback'] === false || $input['rollback'] === 0 || $input['rollback'] === '0' || $input['rollback'] === 'false');
        if (!$dry && function_exists('flow_json_sql_rollback_set')) {
            flow_json_sql_rollback_set('calendar_log_json', $on);
        }

        return [
            'ok' => true,
            'dry' => $dry,
            'action' => 'calendar_log.sql_resync',
            'rollback' => $on,
            'would_rollback' => 1,
            'written' => !$dry,
            'file_unchanged' => true,
            'updated' => 0,
            'would' => 0,
        ];
    }
    $json = flow_calendar_log_sql_json_doc();
    $sql = flow_calendar_log_sql_current();
    $jsonEntries = count($json['entries'] ?? []);
    $sqlEntries = is_array($sql) ? count($sql['entries'] ?? []) : 0;
    $differ = !is_array($sql) || flow_calendar_log_sql_checksum($json) !== flow_calendar_log_sql_checksum($sql);
    $updated = 0;
    if (!$dry && $differ) {
        if (!flow_calendar_log_sql_put($json)) {
            return ['ok' => false, 'dry' => false, 'error' => 'Ingen SQL-databas.', 'file_unchanged' => true];
        }
        $updated = 1;
    }

    return [
        'ok' => true,
        'dry' => $dry,
        'action' => 'calendar_log.sql_resync',
        'json_entries' => $jsonEntries,
        'sql_entries' => $sqlEntries,
        'would' => $differ ? 1 : 0,
        'updated' => $updated,
        'written' => $updated === 1,
        'file_unchanged' => true,
        'rollback' => function_exists('flow_json_sql_rollback') && flow_json_sql_rollback('calendar_log_json'),
    ];
}
