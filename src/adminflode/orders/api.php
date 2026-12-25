<?php

declare(strict_types=1);

require_once __DIR__ . '/../../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/lines.php';
require_once __DIR__ . '/integrations.php';

/**
 * Sidor och åtgärder: behörighet och in- och utdata. Affärsreglerna ligger i
 * domänen, SQL i OrderRepository.
 */
function af_orders_api_enter(string $action): void
{
    if (!str_starts_with($action, 'ordrar.') && !str_starts_with($action, 'order.') && $action !== 'purchase.start') {
        return;
    }
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (function_exists('flow_auth_ok') && !flow_auth_ok()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
}

function af_orders_page_open(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (function_exists('flow_auth_ok') && !flow_auth_ok()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
}
