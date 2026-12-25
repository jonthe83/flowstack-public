<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/M365Mailboxes.php';

/**
 * Grind för svarsutkast i kundens Outlook, kund ≥ 2 (Mejlkonton PR5a, vilande: ingen ny anropare i intaget).
 * Bara utkast (aldrig skickat) och bara denna grind: ingen annan flow-automatik följer med. Av som standard (drafts_enabled = 0).
 * Tenanten kommer alltid från anroparen och måste vara den aktuella kontexten; samma tenant_id ingår i varje fråga.
 * Fail closed: alla fel, saknade tabeller och okända lägen ger ok=false.
 */

/** @return array{ok: bool, why: string} why: tenant1 | no_account | provider | not_connected | off | missing_role | error (tom när ok) */
function flow_mail_drafts_gate(int $tenant, string $address, ?PDO $pdo = null): array
{
    $no = static fn (string $why): array => ['ok' => false, 'why' => $why];
    if ($tenant <= 1) {
        return $no('tenant1');
    }
    $address = strtolower(trim($address));
    try {
        $pdo = flow_m365_consent_pdo($pdo);
        $a = $pdo instanceof PDO && $address !== '' && flow_tenant_config_tenant() === $tenant
            ? (new FlowMailAccountsRepository($pdo))->findByAddress($tenant, $address) : null;
        if ($a === null || $a['hidden_at'] !== null) {
            return $no('no_account');
        }
        if ($a['provider'] !== 'm365') {
            return $no('provider'); // shortcut: Google-växeln kommer efter PR8
        }
        if ($a['status'] !== 'ok' || trim((string) $a['connected_at']) === '' || !flow_m365_connection()['connected']) {
            return $no('not_connected');
        }
        if ((int) $a['drafts_enabled'] !== 1) {
            return $no('off');
        }
        if ((int) $a['rbac_scoped'] === 1) {
            return $no('missing_role'); // shortcut: RBAC-skrivrätt ej bevisad, öppnas i PR5b efter RBAC-negativt prov mot testtenant
        }
        if (!function_exists('flow_svarsutkast_roles_ok')) {
            require_once dirname(__DIR__) . '/inkorg_auto/svarsutkast_outlook.php';
        }

        $r = flow_svarsutkast_roles_ok();

        return $r['ok'] === true ? ['ok' => true, 'why' => ''] : $no(empty($r['error']) ? 'missing_role' : 'error'); // ingen token = error, token utan rollen = missing_role
    } catch (Throwable) {
        return $no('error');
    }
}
