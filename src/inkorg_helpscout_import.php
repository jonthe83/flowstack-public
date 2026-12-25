<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/inkorg_helpscout_import.php (etapp 8a). Gamla sökvägen finns kvar för bootstrap, contacts_link_by_email.php och tester.
flow_ext_require('inkorg_helpscout_import.php');
