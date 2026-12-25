<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/flow_ext.php';

// Skal: koden ligger i kunder/flow/webshop/WebshopDomain.php (etapp 8b, Wix-webshoppen). Gamla sökvägen finns kvar för bootstrap, hook.php, tick, inkorg och tester.
flow_ext_require_module_file('webshop/WebshopDomain.php', 'webshop.php'); // bara för kund med modulen i kroken modules (Flow)
