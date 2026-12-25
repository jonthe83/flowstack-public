<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Webb-API för inkorgen. Inloggning, behörighet och anrop till domänen.
 * Affärsreglerna ligger i InboxCase.
 */
function flow_inbox_http_action(string $action): string
{
    if (!str_starts_with($action, 'inkorg.')) {
        throw new InvalidArgumentException('Okänd åtgärd.');
    }
    if (PHP_SAPI !== 'cli' && function_exists('flow_auth_ok') && !flow_auth_ok()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (function_exists('flow_restricted_is_limited') && flow_restricted_is_limited() && function_exists('flow_restricted_fence')) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (!function_exists('flow_inkorg_action')) {
        throw new InvalidArgumentException('Okänd åtgärd.');
    }

    return flow_inkorg_action($action);
}
