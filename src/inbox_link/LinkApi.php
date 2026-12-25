<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/LinkDomain.php';

/**
 * Sida för inbox.link_contacts.
 * Anropar domänen, inte förrådet. Inget utskick.
 */
/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inbox_link_contacts(array $input, ?FlowStore $store = null): array
{
    return flow_inbox_link_domain_contacts($input, $store);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inbox_link_contacts_undo(array $input, ?FlowStore $store = null): array
{
    return flow_inbox_link_domain_undo($input, $store);
}
