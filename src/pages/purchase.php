<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/flow_ext.php';

// Skal: sidan ligger i kunder/flow/pages/purchase.php (etapp 11f, Inköp). Annan kund än Flow får tom sida här (index.php svarar 404 före).
$flowPurchasePage = __DIR__ . '/../../kunder/' . (string) flow_ext_slug() . '/pages/purchase.php';
if (flow_ext_module_active('purchase.php') && is_file($flowPurchasePage)) {
    return require $flowPurchasePage;
}

return '';
