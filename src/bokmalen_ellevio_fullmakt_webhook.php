<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/agent_api_ellevio_fullmakt_webhook.php (etapp 7b). Gamla sökvägen finns kvar för bootstrap, fullmakt/lib och tester.
flow_ext_require('agent_api_ellevio_fullmakt_webhook.php');
