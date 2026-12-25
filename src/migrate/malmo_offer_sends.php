<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/migrate/branch_offer_sends.php (etapp 11c). Gamla sökvägen finns kvar för migreringsregistret (src/migrate/registry.php) och tester.
flow_ext_require('migrate/branch_offer_sends.php');
