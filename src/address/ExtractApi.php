<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/ExtractDomain.php';


/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_address_recheck_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    return flow_contacts_address_recheck($input);
}
