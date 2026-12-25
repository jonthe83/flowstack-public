<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/json_sql_roll.php';
require_once __DIR__ . '/biz_doc_store.php';
require_once __DIR__ . '/biz_docs/BizDocApi.php';

/**
 * Hookar: biz_doc.sql_migrate, biz_doc.sql_verify, biz_doc.sql_cutover (entity = namn eller all).
 * Implementationen ligger i src/biz_docs/BizDocApi.php.
 */
