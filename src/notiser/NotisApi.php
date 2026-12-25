<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/notiser.php';
require_once dirname(__DIR__) . '/quotes/QuotePage.php';

/**
 * Sidans åtgärder för utskick. Inloggning sitter kvar i index.php.
 * Offertkort (offert-*) och svarsregler kräver admin här, före all skrivning (fynd 6).
 * Reglerna anropas. Repositoryt anropas inte härifrån.
 */
function flow_notiser_http_action(string $action): string
{
    if (in_array($action, ['notiser.save', 'notiser.restore', 'notiser.restore_pdf', 'notiser.toggle'], true)) {
        $id = strtolower(trim((string) ($_POST['id'] ?? '')));
        if (($id === 'svarsregler' || str_starts_with($id, 'offert-')) && !flow_offert_utskick_allowed()) {
            throw new InvalidArgumentException('Bara admin.');
        }
    }

    switch ($action) {
        case 'notiser.save':
            $file = is_array($_FILES['pdf'] ?? null) ? $_FILES['pdf'] : [];

            return flow_notiser_save_upload((string) ($_POST['id'] ?? ''), (string) ($_POST['body'] ?? ''), $file, flow_notiser_actor());

        case 'notiser.restore':
            flow_notiser_restore_body((string) ($_POST['id'] ?? ''), flow_notiser_actor());

            return 'Återställd.';

        case 'notiser.restore_pdf':
            flow_notiser_restore_pdf((string) ($_POST['id'] ?? ''), flow_notiser_actor());

            return 'PDF återställd.';

        case 'notiser.toggle':
            $on = (string) ($_POST['enabled'] ?? '') === '1';
            flow_notiser_set_enabled((string) ($_POST['id'] ?? ''), $on, flow_notiser_actor());

            return $on ? 'Notisen är på.' : 'Notisen är av.';

        default:
            throw new InvalidArgumentException('Okänd åtgärd.');
    }
}

function flow_notiser_http_file(string $key): void
{
    flow_notiser_send_file($key);
}
