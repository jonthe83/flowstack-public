<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../biz_docs/BizDocRepository.php';

/**
 * Affärsdokument → json_docs med nyckel biz_<namn>.
 * Live MySQL är redan källan och hoppas över.
 */

function flow_migrate_biz_docs_module(): array
{
    $module = flow_migrate_module(
        'biz_docs',
        'json_docs',
        'data/code-people.json',
        'doc_key',
        ['doc_key', 'payload', 'updated_at'],
        BizDocRepository::migrateMysqlSql(),
        BizDocRepository::migrateSqliteSql()
    );
    $module['json'] = [
        'data/code-people.json',
        'data/reminder-ort-cache.json',
        'data/reminders-prune.json',
        'data/webshop-catchup.json',
    ];

    return $module;
}

/** @return array<string, mixed> */
function flow_migrate_biz_docs_source(): array
{
    if (!function_exists('flow_biz_doc_json_read')) {
        require_once __DIR__ . '/../biz_doc_store.php';
    }
    $names = function_exists('flow_biz_doc_names')
        ? flow_biz_doc_names()
        : ['code_people', 'reminder_ort_cache', 'reminders_prune', 'webshop_catchup'];
    $out = [];
    foreach ($names as $name) {
        $out[$name] = flow_biz_doc_json_read($name);
    }

    return $out;
}

function flow_migrate_biz_docs_authoritative_sql(): bool
{
    return function_exists('flow_biz_doc_mysql_live') && flow_biz_doc_mysql_live();
}

/** @param array<string, mixed> $source */
function flow_migrate_biz_docs_rows(array $source): array
{
    $names = function_exists('flow_biz_doc_names') ? flow_biz_doc_names() : ['code_people', 'reminder_ort_cache', 'reminders_prune', 'webshop_catchup'];
    $bundled = false;
    foreach ($names as $name) {
        if (isset($source[$name]) && is_array($source[$name])) {
            $bundled = true;
            break;
        }
    }
    $rows = [];
    $stamp = '1970-01-01 00:00:00';
    foreach ($names as $name) {
        $body = [];
        if ($bundled && isset($source[$name]) && is_array($source[$name])) {
            $body = $source[$name];
        } elseif (!$bundled && function_exists('flow_biz_doc_json_read')) {
            $body = flow_biz_doc_json_read($name);
        }
        $payload = json_encode(flow_migrate_sort($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows[] = [
            'doc_key' => function_exists('flow_biz_doc_sql_key') ? flow_biz_doc_sql_key($name) : 'biz_' . $name,
            'payload' => is_string($payload) ? $payload : '{}',
            'updated_at' => flow_migrate_datetime($body['updated_at'] ?? null) ?? $stamp,
        ];
    }
    return flow_migrate_project($rows, 'doc_key', flow_migrate_biz_docs_module()['columns']);
}

function flow_migrate_biz_docs_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_biz_docs_rows($source));
}
