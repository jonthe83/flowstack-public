<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/BizDocRepository.php';
require_once __DIR__ . '/integrations.php';

/**
 * Regler för de fyra affärsdokumenten. Sidor och hooken anropar de här
 * funktionerna. SQL ligger i BizDocRepository. Nätporten skickar inget.
 */

/** @return list<string> */
function flow_biz_doc_names(): array
{
    return ['code_people', 'reminder_ort_cache', 'reminders_prune', 'webshop_catchup'];
}

function flow_biz_doc_storage_setting(string $name): string
{
    return 'biz_storage_' . $name;
}

function flow_biz_doc_sql_key(string $name): string
{
    return 'biz_' . $name;
}

function flow_biz_doc_store_pdo(): ?PDO
{
    if (!function_exists('flow_store') || !function_exists('flow_driver')) {
        return null;
    }
    $driver = flow_driver();
    if ($driver !== 'sqlite' && $driver !== 'mysql') {
        return null;
    }
    try {
        $store = flow_store();

        return $store instanceof FlowPdoStore ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

function flow_biz_doc_store_ensure(PDO $pdo): void
{
    BizDocRepository::on($pdo)->ensure();
}

function flow_biz_doc_storage_mode(string $name): string
{
    if (!in_array($name, flow_biz_doc_names(), true)) {
        return 'json';
    }
    $legacy = 'json';
    if (flow_biz_doc_mysql_live()) {
        $legacy = 'sql';
    } else {
        $pdo = flow_biz_doc_store_pdo();
        if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
            $legacy = flow_settings_value($pdo, $driver, flow_biz_doc_storage_setting($name)) === 'sql' ? 'sql' : 'json';
        }
    }

    return function_exists('flow_data_storage') ? flow_data_storage('biz_docs', $legacy) : $legacy;
}

function flow_biz_doc_use_sql(string $name): bool
{
    if (flow_biz_doc_storage_mode($name) !== 'sql') {
        return false;
    }
    $pdo = flow_biz_doc_store_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    flow_biz_doc_store_ensure($pdo);

    return true;
}

function flow_biz_doc_set_storage(string $name, string $mode): bool
{
    if (!in_array($name, flow_biz_doc_names(), true)) {
        return false;
    }
    if (flow_biz_doc_mysql_live()) {
        return $mode === 'sql';
    }
    $pdo = flow_biz_doc_store_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';

    return flow_settings_put($pdo, $driver, flow_biz_doc_storage_setting($name), $mode === 'sql' ? 'sql' : 'json');
}

function flow_biz_doc_json_path(string $name): string
{
    return match ($name) {
        'code_people' => function_exists('flow_code_people_path') ? flow_code_people_path() : '',
        'reminder_ort_cache' => function_exists('flow_reminder_ort_cache_path') ? flow_reminder_ort_cache_path() : '',
        'reminders_prune' => function_exists('flow_prune_stamp_path') ? flow_prune_stamp_path() : '',
        'webshop_catchup' => function_exists('flow_data_dir') ? flow_data_dir() . '/webshop-catchup.json' : '',
        default => '',
    };
}

/** @return array<string, mixed> */
function flow_biz_doc_json_read(string $name): array
{
    return flow_biz_doc_files()->read(flow_biz_doc_json_path($name));
}

/** @return array<string, mixed> */
function flow_biz_doc_sql_read(string $name): array
{
    $pdo = flow_biz_doc_store_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_sql_doc_get')) {
        return [];
    }
    flow_biz_doc_store_ensure($pdo);
    $doc = flow_biz_doc_repository_get($pdo, flow_biz_doc_sql_key($name));

    return is_array($doc) ? $doc : [];
}

/** @param array<string, mixed> $data */
function flow_biz_doc_sql_write(string $name, array $data): void
{
    $pdo = flow_biz_doc_store_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_sql_doc_put')) {
        throw new RuntimeException('SQL saknas.');
    }
    flow_biz_doc_store_ensure($pdo);
    BizDocRepository::on($pdo)->put(flow_biz_doc_sql_key($name), $data);
}

/**
 * Slår ihop JSON in i SQL utan att skriva över befintliga nycklar.
 *
 * @param array<string, mixed> $json
 * @param array<string, mixed> $sql
 * @return array<string, mixed>
 */
function flow_biz_doc_merge_json_only(array $json, array $sql): array
{
    foreach ($json as $key => $value) {
        if (!array_key_exists($key, $sql)) {
            $sql[$key] = $value;
        }
    }

    return $sql;
}

/**
 * @param array<string, mixed> $json
 * @param array<string, mixed> $sql
 * @return list<string|int>
 */
function flow_biz_doc_json_only_keys(array $json, array $sql): array
{
    $only = [];
    foreach ($json as $key => $_value) {
        if (!array_key_exists($key, $sql)) {
            $only[] = $key;
        }
    }

    return $only;
}

/** En fellogg-rad per dokument när SQL-läget är på men kopian är tom. */
function flow_biz_doc_log_empty_sql_once(string $name): void
{
    static $logged = [];
    if (isset($logged[$name]) || !function_exists('flow_log_app_error')) {
        return;
    }
    $logged[$name] = true;
    flow_log_app_error('biz_doc', $name . ': SQL är tom, läser JSON', [
        'level' => 'info',
        'no_webhook' => true,
        'skip_request' => true,
        'dedupe_seconds' => 86400 * 365,
        'fingerprint' => hash('sha256', 'biz_doc_empty_sql|' . $name),
    ]);
}

/**
 * SQL-läge med tom kopia läser JSON-filen. Filen skrivs inte.
 *
 * @return array<string, mixed>
 */
function flow_biz_doc_load(string $name): array
{
    if (!flow_biz_doc_use_sql($name)) {
        return flow_biz_doc_json_read($name);
    }
    $sql = flow_biz_doc_sql_read($name);
    if ($sql !== []) {
        return $sql;
    }
    if (function_exists('flow_data_type_forced') && flow_data_type_forced('sql', 'biz_docs')) {
        return [];
    }
    $json = flow_biz_doc_json_read($name);
    if ($json !== []) {
        flow_biz_doc_log_empty_sql_once($name);
    }

    return $json;
}

/** @param array<string, mixed> $data */
function flow_biz_doc_save(string $name, array $data): void
{
    if (!flow_biz_doc_use_sql($name)) {
        throw new RuntimeException('SQL saknas.');
    }
    flow_biz_doc_sql_write($name, $data);
}

/** @return array<string, mixed> */
function flow_webshop_catchup_read(): array
{
    return flow_biz_doc_load('webshop_catchup');
}

/** @param array<string, mixed> $data */
function flow_webshop_catchup_write(array $data): void
{
    flow_biz_doc_save('webshop_catchup', $data);
}
