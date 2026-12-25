<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/ordrar_parts.php';

/**
 * Ordrar/köp i SQL.
 * Live (MySQL): läser och skriver SQL som tidigare, utan flagga (flow_sql_store_pdo).
 * Testharnessens SQLite (aldrig produktion): flaggan purchases_storage=sql efter cutover.
 */

const AF_PURCHASES_STORAGE_KEY = 'purchases_storage';

function af_purchases_store_pdo(): ?PDO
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

/** Live flowstack.example.test: driver mysql och purchases-tabellen via flow_sql_store_pdo. */
function af_purchases_mysql_live(): bool
{
    if (!empty($GLOBALS['_FLOW_PURCHASES_LEGACY_SQL'])) {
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

function af_purchases_storage_mode(): string
{
    $legacy = 'json';
    if (af_purchases_mysql_live()) {
        $legacy = 'sql';
    } else {
        $pdo = af_purchases_store_pdo();
        if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
            $legacy = flow_settings_value($pdo, $driver, AF_PURCHASES_STORAGE_KEY) === 'sql' ? 'sql' : 'json';
        }
    }
    return function_exists('flow_data_storage') ? flow_data_storage('orders', $legacy) : $legacy;
}

/**
 * Schema för köp (tabell, list_json, index, flaggor). Kör bara när kunden har delen order_schema (af_ordrar_order_schema()).
 * Utan den: ingen DDL och inga settings-rader. Kunder utan delen använder samma tabeller som Flows migrering skapar.
 */
function af_purchases_store_ensure(PDO $pdo): void
{
    if (!af_ordrar_order_schema()) {
        return;
    }
    $done = flow_pdo_cache('purchases_store_ensure');
    // Migreringskörarens egen körning (src/schema_runner.php) ignorerar flaggornas och cachens tidiga returer: den bygger alltid klart.
    $runner = !empty($GLOBALS['_FLOW_SCHEMA_RUNNER']);
    if (isset($done[$pdo]) && !$runner) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    // purchases_tables_v2 ok: tabell och list_json. base: bara grundtabellen från ett klick.
    // purchases_ddl_v1: indexen. Kolumner och index väntar på tick. fail: försöks igen där.
    $ddlFlag = 'purchases_ddl_v1';
    $tablesFlag = 'purchases_tables_v2';
    // purchases_list_order_v1: (tenant_id, company, klart, created_at, reminder_id).
    // Flaggan skrivs bara när tick kör (_FLOW_TICK). Paritetens migrate sätter
    // _FLOW_SCHEMA_DDL och ska lämna samma settings-rader som förut.
    // Indexet skapas i listIndexes när ddl körs, och av tick när purchases_ddl_v1 redan är ok.
    $orderFlag = 'purchases_list_order_v1';
    $ddl = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, $ddlFlag) : null;
    $tables = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, $tablesFlag) : null;
    $order = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, $orderFlag) : null;
    $schema = !empty($GLOBALS['_FLOW_TICK']);
    if (!$runner && $ddl === 'ok' && $tables === 'ok' && ($order === 'ok' || !$schema)) {
        $done[$pdo] = true;

        return;
    }
    $page = function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl();
    if (!$runner && $page && ($tables === 'ok' || $tables === 'base')) {
        $done[$pdo] = true;

        return;
    }
    // schema_ddl av: spärren hoppar över DDL:en, så ingen flagga får skrivas (en falsk ok hindrar migreringen sedan).
    if (!flow_schema_ddl_allowed()) {
        $done[$pdo] = true;

        return;
    }
    if ($tables !== 'ok' || $runner) {
        if ($page) {
            af_purchases_create_base($pdo, $driver);
            $marked = function_exists('flow_settings_put') && flow_settings_put($pdo, $driver, $tablesFlag, 'base');
            if (!$marked) {
                af_purchases_page_list_json($pdo, $driver);
            }
            $done[$pdo] = true;

            return;
        }
        af_purchases_ensure_table($pdo, $driver);
        if (function_exists('flow_settings_put')) {
            flow_settings_put($pdo, $driver, $tablesFlag, 'ok');
        }
    }
    $done[$pdo] = true;
    if ($page) {
        return;
    }
    if (($ddl !== 'ok' || $runner) && af_purchases_list_indexes($pdo, $driver) && function_exists('flow_settings_put')) {
        flow_settings_put($pdo, $driver, $ddlFlag, 'ok');
    }
    if ($schema && $order !== 'ok' && function_exists('flow_settings_put') && af_order_repository()->ensureListOrderIndex($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $orderFlag, 'ok');
    }
}

/**
 * list_json när flaggan inte kan sparas. Annars faller nästa sparning.
 * Ett klick med settings-tabell lämnar kolumnen till tick.
 */
function af_purchases_page_list_json(PDO $pdo, string $driver): void
{
    if (!af_ordrar_order_schema()) {
        return;
    }
    af_order_repository()->pageListJsonColumn($pdo, $driver);
}


/** Grundtabell utan list_json. Ett klick får skapa den. Kolumner hör hemma i tick. */
function af_purchases_create_base(PDO $pdo, string $driver): void
{
    if (!af_ordrar_order_schema()) {
        return;
    }
    af_order_repository()->createBase($pdo, $driver);
}


/** Tabell och list_json. Inget index. */
function af_purchases_ensure_table(PDO $pdo, string $driver): void
{
    if (!af_ordrar_order_schema()) {
        return;
    }
    af_purchases_create_base($pdo, $driver);
    if (!function_exists('flow_ensure_table_columns')) {
        return;
    }
    $short = $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT';
    $flag = $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
    $when = $driver === 'mysql' ? 'DATETIME DEFAULT NULL' : 'TEXT';
    $contact = $driver === 'mysql' ? 'VARCHAR(64) NOT NULL DEFAULT \'\'' : 'TEXT NOT NULL DEFAULT \'\'';
    $listJson = $driver === 'mysql' ? 'LONGTEXT DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'purchases', [
        'company' => $short,
        'kind' => $short,
        'seller' => $short,
        'klart' => $flag,
        'created_at' => $when,
        'contact_id' => $contact,
        'contact_indexed' => $flag,
        // Tavlan för #921. Öppnad order läser fortfarande payload.
        'list_json' => $listJson,
    ], $driver);
}

/**
 * Index som matchar filter och påfyllnad. Listans ordning
 * (tenant_id, company, klart, created_at) skapas när strikt läge
 * inte längre har OR company IS NULL. Se purchases_list_order_v1.
 */
function af_purchases_list_indexes(PDO $pdo, string $driver): bool
{
    if (!af_ordrar_order_schema()) {
        return false;
    }
    return af_order_repository()->listIndexes($pdo, $driver);
}

/** PDO för läs/skriv: live MySQL, annars testharnessens SQLite (aldrig produktion) med flagga sql. */
function af_purchases_sql_pdo(): ?PDO
{
    $injected = $GLOBALS['_FLOW_PURCHASES_PDO'] ?? null;
    if ($injected instanceof PDO) {
        af_purchases_store_ensure($injected);

        return $injected;
    }
    if (function_exists('flow_sql_store_pdo')) {
        $legacy = flow_sql_store_pdo();
        if ($legacy instanceof PDO) {
            af_purchases_store_ensure($legacy);
            return $legacy;
        }
    }
    if (!empty($GLOBALS['_FLOW_PURCHASES_LEGACY_SQL'])) {
        $pdo = af_purchases_store_pdo();
        if ($pdo instanceof PDO) {
            af_purchases_store_ensure($pdo);
            return $pdo;
        }
    }
    if (af_purchases_storage_mode() !== 'sql') {
        return null;
    }
    $pdo = af_purchases_store_pdo();
    if ($pdo instanceof PDO) {
        af_purchases_store_ensure($pdo);
        return $pdo;
    }
    return null;
}

/**
 * Ordrar-listan: bolag och Allt klart i SQL. JSON-läget filtrerar i PHP.
 * $limit skär i SQL. Utan den kommer hela urvalet, fortfarande bara list_json
 * när den finns.
 *
 * @return list<array<string, mixed>>
 */
function af_purchase_list(string $company, bool $klart, ?int $limit = null, int $offset = 0, ?string $kind = null): array
{
    $company = function_exists('flow_normalize_company')
        ? (flow_normalize_company($company) ?? flow_company_fallback())
        : (trim($company) !== '' ? $company : flow_company_fallback());
    $pdo = af_purchases_sql_pdo();
    if ($pdo instanceof PDO && function_exists('flow_sql_purchases_list')) {
        try {
            return flow_sql_purchases_list($pdo, $company, $klart, $limit, $offset, $kind);
        } catch (Throwable) {
            // Samma tavla som tidigare: PHP-filtret när SQL-listan kastar.
        }
    }
    $out = [];
    if (!function_exists('af_purchase_all')) {
        return $out;
    }
    foreach (af_purchase_all() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowCompany = function_exists('flow_normalize_company')
            ? (flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback())
            : flow_company_fallback();
        if ($rowCompany !== $company) {
            continue;
        }
        $done = function_exists('af_ordrar_allt_klart') && af_ordrar_allt_klart($row);
        if ($done !== $klart) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}
