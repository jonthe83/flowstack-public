<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/foranmalan_pdf_place.php (etapp 4d). Gamla sökvägen finns kvar för fullmakt/lib, ordrar.php och tester.
flow_ext_require('foranmalan_pdf_place.php');
