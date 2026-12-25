<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/helpscout/HelpScoutRepository.php (etapp 8a). Gamla sökvägen finns kvar för sms.php, inkorg.php, hs_internal.php och tester.
flow_ext_require('helpscout/HelpScoutRepository.php');
