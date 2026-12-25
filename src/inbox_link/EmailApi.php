<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/EmailDomain.php';

/**
 * Sida för contacts.link_by_email.
 * Anropar domänen, inte förrådet. Inget utskick.
 */
/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_link_by_email(array $input, ?FlowStore $store = null): array
{
    return flow_inbox_link_domain_by_email($input, $store);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_link_by_email_undo(array $input, ?FlowStore $store = null): array
{
    return flow_inbox_link_domain_by_email_undo($input, $store);
}
