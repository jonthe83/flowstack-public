<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Domän för kontaktverktygen. Reglerna ligger kvar i de befintliga funktionerna.
 * Området skickar inget och har därför ingen port.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_tools_dispatch(string $action, array $input): array
{
    if ($action === 'data.inkorg_contact_create' || $action === 'data.inkorg_contact_create_undo') {
        require_once dirname(__DIR__) . '/inkorg_contact_link.php';
        require_once dirname(__DIR__) . '/inkorg_contact_create.php';
        $result = $action === 'data.inkorg_contact_create_undo'
            ? flow_inkorg_contact_create_undo_dispatch($input)
            : flow_inkorg_contact_create_dispatch($input);

        return is_array($result) ? $result : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400, 'written' => false];
    }

    return ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400, 'written' => false];
}
