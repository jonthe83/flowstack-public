<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/MaintDomain.php';

/**
 * Sida för kontaktunderhåll. Anropar bara domänen. Ingen SQL och inget utskick.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_maint_api_merge(array $input): array
{
    return flow_contacts_maint_merge($input);
}
