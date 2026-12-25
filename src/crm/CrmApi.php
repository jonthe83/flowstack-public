<?php

declare(strict_types=1);

/**
 * POST-åtgärden crm.set_relation (index.php, efter flow_require_csrf). Tenant tas aldrig ur POST: bara flow_tenant_param().
 * Kontakten laddas ur tenantens lager på id (crm_relation_set_manual avvisar andra tenants id). Kund 1 avvisas som en okänd åtgärd.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmStore.php';

/** @param array<string, mixed> $post */
function crm_api_set_relation(array $post, ?PDO $pdo = null, ?int $tenant = null): string
{
    $tenant ??= flow_tenant_param();
    if ($tenant === 1) {
        throw new InvalidArgumentException('Okänd åtgärd.');
    }
    $by = trim((string) ($_SESSION['flow_email'] ?? '')) ?: 'användare';
    if ((PHP_SAPI !== 'cli' || !empty($GLOBALS['_FLOW_CONTACTS_API_CHECK_AUTH'])) && !flow_auth_ok()) {
        throw new RuntimeException('Inte inloggad.');
    }
    // Begränsad roll får inte ändra relationer (samma grind som flow_handle_action och kontakter-sidan; staketet i flow_gate stoppar den redan).
    if (flow_restricted_is_limited()) { // fail-closed: ingen function_exists-utväg
        throw new InvalidArgumentException('Inte behörig.');
    }
    $id = trim((string) ($post['id'] ?? ''));
    $relation = trim((string) ($post['relation'] ?? ''));
    if (!crm_relation_valid($relation)) {
        throw new InvalidArgumentException('Välj en giltig relation.');
    }
    $pdo ??= flow_store()->pdo();
    if ($id === '' || !crm_relation_set_manual($pdo, $tenant, $id, $relation, $by)) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $id];

    return 'Relationen är sparad.';
}
