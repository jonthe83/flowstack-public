<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/lantmateriet/fastighet/FastighetPlace.php (etapp 7c). Gamla sökvägen finns kvar för anropare och tester.
flow_ext_require('lantmateriet/fastighet/FastighetPlace.php');
