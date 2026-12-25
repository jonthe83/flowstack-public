<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

// Ärenden (Sälj & drift): laddas av bootstrap för sidan p=arenden och åtgärder case.*.
require_once __DIR__ . '/db/arenden_tabeller.php';
require_once __DIR__ . '/cases/sla.php';
require_once __DIR__ . '/cases/repository.php';
require_once __DIR__ . '/cases/domain.php';
require_once __DIR__ . '/cases/makron.php';
require_once __DIR__ . '/cases/http.php';
require_once __DIR__ . '/cases/view.php';
