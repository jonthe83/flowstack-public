<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CreateDomain.php';

/**
 * Sida för data.inkorg_contact_create.
 * Anropar domänen, inte förrådet. Inget utskick.
 */
/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_contact_create_dispatch(array $input): array
{
    return flow_inbox_link_domain_create($input);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_contact_create_undo_dispatch(array $input): array
{
    return flow_inbox_link_domain_create_undo($input);
}
