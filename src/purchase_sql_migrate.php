<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/purchase_sql_migrate.php (etapp 8c, Inköp). Gamla sökvägen finns kvar för bootstrap, hook.php, tick, index.php och tester.
flow_ext_require_module('purchase_sql_migrate.php'); // bara för kund med modulen i kroken modules (Flow)
