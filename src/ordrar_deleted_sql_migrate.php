<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/ordrar_deleted_sql_migrate.php (etapp 7a-1, Ordrar v3 flyttad oförändrad). Gamla sökvägen finns kvar för bootstrap, db.php, index.php och tester.
flow_ext_require('ordrar_deleted_sql_migrate.php');
