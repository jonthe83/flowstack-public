<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/ordrar_parts.php';

/**
 * Raderade ordrar (ordrar-deleted.json).
 * Live MySQL: json_docs via flow_sql_store_pdo (som tidigare).
 * Testharnessens SQLite: flaggan ordrar_deleted_storage efter cutover.
 */

const AF_ORDRAR_DELETED_STORAGE_KEY = 'ordrar_deleted_storage';
const AF_ORDRAR_DELETED_DOC_KEY = 'ordrar_deleted';

function af_ordrar_deleted_store_pdo(): ?PDO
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

function af_ordrar_deleted_mysql_live(): bool
{
    if (!empty($GLOBALS['_FLOW_ORDRAR_DELETED_LEGACY_SQL'])) {
        return true;
    }
    if (!function_exists('flow_driver') || flow_driver() !== 'mysql') {
        return false;
    }
    if (!function_exists('flow_sql_store_pdo')) {
        return false;
    }
    return flow_sql_store_pdo() instanceof PDO;
}

function af_ordrar_deleted_storage_mode(): string
{
    if (function_exists('flow_json_sql_rollback') && flow_json_sql_rollback('ordrar_deleted_json')) {
        return 'json';
    }
    // Live MySQL har alltid läst json_docs, även när DATA_BACKEND eller
    // data-json-types säger json. Den filen är inte källan där.
    if (af_ordrar_deleted_mysql_live()) {
        return 'sql';
    }
    $legacy = 'json';
    $pdo = af_ordrar_deleted_store_pdo();
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $legacy = flow_settings_value($pdo, $driver, AF_ORDRAR_DELETED_STORAGE_KEY) === 'sql' ? 'sql' : 'json';
    }

    return function_exists('flow_data_storage') ? flow_data_storage('ordrar_deleted', $legacy) : $legacy;
}

function af_ordrar_deleted_store_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('ordrar_deleted_store_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    $done[$pdo] = true;
    if (!function_exists('af_order_repository')) {
        require_once __DIR__ . '/orders/OrderRepository.php';
    }
    af_order_repository()->ensureDeletedJsonDocs($pdo);
}

/** PDO för läs/skriv, samma ordning som före flagg-lagret. */
function af_ordrar_deleted_sql_pdo(): ?PDO
{
    if (function_exists('flow_sql_store_pdo')) {
        $legacy = flow_sql_store_pdo();
        if ($legacy instanceof PDO) {
            af_ordrar_deleted_store_ensure($legacy);
            return $legacy;
        }
    }
    // Svepet kopierar innan data_backend slås på. Läget för vanliga läsningar är oförändrat.
    if (!empty($GLOBALS['_FLOW_ORDRAR_DELETED_LEGACY_SQL']) || !empty($GLOBALS['_FLOW_ORDRAR_DELETED_MIGRATE_PDO'])) {
        $pdo = af_ordrar_deleted_store_pdo();
        if ($pdo instanceof PDO) {
            af_ordrar_deleted_store_ensure($pdo);
            return $pdo;
        }
    }
    if (af_ordrar_deleted_storage_mode() !== 'sql') {
        return null;
    }
    $pdo = af_ordrar_deleted_store_pdo();
    if ($pdo instanceof PDO) {
        af_ordrar_deleted_store_ensure($pdo);
        return $pdo;
    }
    return null;
}

function af_ordrar_deleted_sql_set_storage(string $mode): bool
{
    if (af_ordrar_deleted_mysql_live()) {
        return $mode === 'sql';
    }
    $pdo = af_ordrar_deleted_store_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    return flow_settings_put($pdo, $driver, AF_ORDRAR_DELETED_STORAGE_KEY, $mode === 'sql' ? 'sql' : 'json');
}

/** @param mixed $value */
function af_ordrar_deleted_sql_canon(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($json) ? hash('sha256', $json) : '';
}

/** @param array<string, mixed> $doc */
function af_ordrar_deleted_sql_checksum(array $doc): string
{
    $normalize = af_ordrar_sibling('deleted_normalize');
    if ($normalize !== null) {
        $doc = $normalize($doc);
    }
    $ids = is_array($doc['ids'] ?? null) ? $doc['ids'] : [];
    $hs = is_array($doc['hs'] ?? null) ? $doc['hs'] : [];
    ksort($ids);
    ksort($hs);
    return af_ordrar_deleted_sql_canon(['ids' => $ids, 'hs' => $hs]);
}

/**
 * @param array<string, mixed> $json
 * @param array<string, mixed> $sql
 * @return array<string, mixed>
 */
function af_ordrar_deleted_merge_json_only(array $json, array $sql): array
{
    $normalize = af_ordrar_sibling('deleted_normalize');
    if ($normalize === null) {
        return $sql;
    }
    $json = $normalize($json);
    $sql = $normalize($sql);
    foreach ($json['ids'] as $id => $row) {
        if (!isset($sql['ids'][$id])) {
            $sql['ids'][$id] = $row;
        }
    }
    foreach ($json['hs'] as $hs => $reminderId) {
        if (!isset($sql['hs'][$hs])) {
            $sql['hs'][$hs] = $reminderId;
        }
    }
    return $normalize($sql);
}
