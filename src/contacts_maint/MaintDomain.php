<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Domän för kontaktunderhåll. Reglerna ligger kvar i de befintliga funktionerna.
 * Området pratar inte med något yttre system och har därför ingen port.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_maint_merge(array $input): array
{
    require_once dirname(__DIR__) . '/contacts_merge_duplicates.php';

    return flow_contacts_merge_dispatch($input);
}
