<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

// Affärer (Sälj & drift): laddas av bootstrap för sidan p=affarer och åtgärder deal.*.
require_once __DIR__ . '/deals/repository.php';
require_once __DIR__ . '/deals/domain.php';
require_once __DIR__ . '/deals/http.php';
require_once __DIR__ . '/deals/view.php';
