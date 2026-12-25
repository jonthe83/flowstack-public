<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fortnox.php';
require_once __DIR__ . '/hook_scoped_tokens.php';

/**
 * Tokengrind för fortnox.*-hookar.
 * Inkommande webhook-token släpper igenom. Annars krävs ett scoped token för just den åtgärden.
 * Inkorgsnyckeln får bara fortnox.orders_read.
 */
function flow_fortnox_lon_hook_authorized(FlowStore $store, ?string $action = null): bool
{
    $token = function_exists('flow_ensure_incoming_token') ? flow_ensure_incoming_token($store) : '';
    if ($token !== '' && function_exists('flow_incoming_token_ok') && flow_incoming_token_ok($token)) {
        return true;
    }
    $action = trim((string) $action);
    if ($action === 'fortnox.orders_read' && function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }

    return $action !== '' && flow_hook_scoped_authorized($action);
}
