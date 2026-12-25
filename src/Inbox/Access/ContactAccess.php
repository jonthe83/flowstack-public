<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Tunt anrop in i kontakter. Inkorgen äger inte kontakternas lagring.
 */
function flow_inbox_contact_strip_on(): bool
{
    return function_exists('flow_contacts_inbox_strip_flags_on') && flow_contacts_inbox_strip_flags_on();
}

/** @param list<string> $emails */
function flow_inbox_contact_name_rejected(string $name, array $emails): bool
{
    return $name !== ''
        && function_exists('flow_contacts_sole_name_is_real')
        && !flow_contacts_sole_name_is_real($name, $emails);
}
