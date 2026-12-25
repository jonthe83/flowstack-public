<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/MailAccountsRepository.php';

/**
 * Kundens kopplade Microsoft 365-brevlådor (mail_accounts, provider m365) som intaget läser (Mejlkonton PR4).
 * Bara läsning, inga nätanrop. Används av flow_graph_poll_mailboxes() (aldrig flow_graph_mailboxes(): ingen avsändare) och intagets connected_at-golv (inkorg_graph.php).
 * Bara kund > 1 med Flowstacks delade app (rad m365 med shared_app, ej frånkopplad): kund 1 och kunder med egen app
 * (kund 2) får tom lista och beter sig som förut.
 */

/** Nyckeln i brevlådelistan (bolag => adress): bolaget om kontot har ett, annars ett eget id som inte krockar med bolag. */
function flow_m365_account_key(array $a): string
{
    $co = trim((string) ($a['company_id'] ?? ''));

    return $co !== '' ? $co : 'm365-' . $a['id'];
}

/**
 * @return array<string, array{address: string, floor: int, id: string, send: bool}> bolagsnyckel => adress, golv (unix, kontots connected_at) och kontoid
 */
function flow_m365_account_boxes(?PDO $pdo = null, bool $strict = false): array
{
    if (!function_exists('flow_graph_tenant') || flow_graph_tenant() <= 1 || !function_exists('flow_graph_config')) {
        return []; // kund 1 tidig retur: oförändrad
    }
    try {
        if (!(flow_graph_config()['shared_app'] ?? false)) {
            return []; // egen app (kund 2) eller inte kopplad
        }
        flow_graph_tenant_ready(); // butiken kan ha släppt anslutningen efter ett nätanrop (som flow_graph_mailboxes)
        $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        if (!$pdo instanceof PDO) {
            return [];
        }
        $out = [];
        foreach ((new FlowMailAccountsRepository($pdo))->listForTenant(flow_graph_tenant()) as $a) {
            $floor = strtotime((string) $a['connected_at'] . ' UTC');
            if ($a['provider'] !== 'm365' || $a['status'] !== 'ok' || $a['feat_mail'] !== 1 || $floor === false) {
                continue; // ogiltigt golv: kontot tas inte med (fail closed)
            }
            $out[flow_m365_account_key($a)] = ['address' => (string) $a['address'], 'floor' => $floor, 'id' => (string) $a['id'], 'send' => $a['send_enabled'] === 1];
        }

        return $out;
    } catch (Throwable $e) {
        if ($strict) {
            throw $e; // intaget: ett läsfel får inte ge golv 0
        }

        return []; // tabellen saknas eller databasen svarar inte: inga extra brevlådor
    }
}

/** Golvet (unix) för en brevlåda: intaget tar inte mejl äldre än så. 0 = inget golv (kund 1, egen app, bolag utan konto). */
function flow_m365_account_floor(string $company): int
{
    return flow_m365_account_boxes()[$company]['floor'] ?? 0;
}
