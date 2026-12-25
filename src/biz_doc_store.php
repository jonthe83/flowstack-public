<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Mindre affärs-/cache-dokument i SQL (json_docs).
 * Live (MySQL): läser och skriver SQL utan flagga. JSON läses bara som fallback tills migrering.
 * Testharnessens SQLite (aldrig produktion): flaggan biz_storage_* = sql efter cutover.
 *
 * Lager: src/biz_docs/BizDocDomain.php, BizDocRepository.php, BizDocApi.php, integrations.php.
 */

require_once __DIR__ . '/biz_docs/BizDocRepository.php';
require_once __DIR__ . '/biz_docs/integrations.php';
require_once __DIR__ . '/biz_docs/BizDocDomain.php';

/** Live flowstack.example.test: driver mysql och json_docs via flow_sql_store_pdo. */
function flow_biz_doc_mysql_live(): bool
{
    if (!empty($GLOBALS['_FLOW_BIZ_DOC_LEGACY_SQL'])) {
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
