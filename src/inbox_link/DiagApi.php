<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/DiagDomain.php';

/**
 * Sida för contacts.link_diag. Bara läsning.
 * Anropar domänen, inte förrådet. Inget utskick.
 */
/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_link_diag(array $input, ?FlowStore $store = null): array
{
    return flow_inbox_link_domain_diag($input, $store);
}
