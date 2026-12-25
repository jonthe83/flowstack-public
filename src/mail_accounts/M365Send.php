<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/M365Accounts.php';
require_once __DIR__ . '/M365Consent.php';

/**
 * Utskick från en kopplad Microsoft 365-brevlåda, kund ≥ 2 med Flowstacks delade app (Mejlkonton PR5c, högrisk: kunddata utåt).
 * Den här filen skickar INGET och har inget Graph-sändmönster: den avgör bara VILKEN brevlåda flow_graph_send/flow_graph_reply
 * (src/inkorg_graph.php, i scannerns allowlista, med send_guard_check) får skicka från. Varje utskick går genom flow_send_guard_gate där.
 * Fail closed. Avsändaren är alltid adressen i en mail_accounts-rad hos den aktuella kunden, aldrig text ur formulär eller POST.
 */

/** Global spärr, som FLOW_GMAIL_SEND_ENABLED: bara Jonathan sätter true (efter prov mot testtenant). Med false går inga utskick från kopplade M365-brevlådor, oavsett växeln per brevlåda. */
const FLOW_M365_ADAPTER_SEND_ENABLED = false;

/** Testkrok $GLOBALS['_FLOW_M365_SEND_ON'] (bool) gäller bara i CLI och bara när Graph-HTTP är en fake (_FLOW_GRAPH_HTTP), aldrig annars. */
function flow_m365_adapter_send_enabled(): bool
{
    $t = PHP_SAPI === 'cli' && is_callable($GLOBALS['_FLOW_GRAPH_HTTP'] ?? null) ? ($GLOBALS['_FLOW_M365_SEND_ON'] ?? null) : null;

    return is_bool($t) ? $t : FLOW_M365_ADAPTER_SEND_ENABLED;
}

/** Rollen som appens token måste bära (claimen roles). Saknas den ges ett tydligt fel och inget skickas. */
const FLOW_M365_SEND_ROLE = 'Mail.Send';

/** @return array{ok: bool, why: string} why: ok | error (ingen token) | missing_role. Testkrok: $GLOBALS['_FLOW_SVARSUTKAST_ROLES'] (bara CLI). */
function flow_m365_send_role_ok(): array
{
    $roles = PHP_SAPI === 'cli' ? ($GLOBALS['_FLOW_SVARSUTKAST_ROLES'] ?? null) : null;
    if (!is_array($roles)) {
        if (!function_exists('flow_svarsutkast_token_roles')) {
            require_once dirname(__DIR__) . '/inkorg_auto/svarsutkast_outlook.php';
        }
        $t = flow_graph_token();
        if ($t === null) {
            return ['ok' => false, 'why' => 'error'];
        }
        $roles = flow_svarsutkast_token_roles($t);
    }

    return in_array(FLOW_M365_SEND_ROLE, $roles, true) ? ['ok' => true, 'why' => 'ok'] : ['ok' => false, 'why' => 'missing_role'];
}

/**
 * Brevlådan ett konto får skicka från. Bara manuella utskick (guard_mode manual): ingen automatik.
 * Kontot slås upp på (aktuell kund, id), aldrig på adress ur indata. Kräver: kund > 1, delad app kopplad, rad hos kunden som är
 * m365, inte dold, status ok, connected_at satt, mejl på, «Skicka från Flowstack» på, inte RBAC-begränsad och Mail.Send i tokenen.
 * Rollen prövas sist, så stängt ger inget nätanrop.
 *
 * @param array<string, mixed> $opts utskickets opts (guard_mode)
 * @return array{box: string, error: string, why: string, key: string} box = adressen, key = bolagsnyckeln (flow_m365_account_key); error tom när ok
 */
function flow_m365_send_box(string $accountId, array $opts = [], ?PDO $pdo = null): array
{
    $no = static fn (string $why, string $msg): array => ['box' => '', 'error' => $msg, 'why' => $why, 'key' => ''];
    if (!flow_m365_adapter_send_enabled()) {
        return $no('off', 'Utskick från Flowstack är inte påslaget än (väntar på godkännande).');
    }
    $tenant = flow_graph_tenant(); // aktuell kontext (flow_tenant_config_tenant), aldrig ur POST
    if ($tenant <= 1) {
        return $no('tenant1', 'Utskick från kopplad brevlåda gäller bara kunder med Flowstacks Microsoft 365-koppling.');
    }
    if (($opts['guard_mode'] ?? '') !== 'manual') {
        return $no('manual', 'Bara manuella utskick får skickas från en kopplad brevlåda.');
    }
    try {
        if (!(flow_graph_config()['shared_app'] ?? false)) {
            return $no('not_connected', 'Microsoft 365 är inte kopplat.');
        }
        flow_graph_tenant_ready(); // butiken kan ha släppt anslutningen efter ett nätanrop (som flow_m365_account_boxes)
        $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        $a = $pdo instanceof PDO && $accountId !== '' ? (new FlowMailAccountsRepository($pdo))->find($tenant, $accountId) : null;
        if ($a === null || $a['hidden_at'] !== null || $a['provider'] !== 'm365') {
            return $no('no_account', 'Brevlådan finns inte.');
        }
        if ($a['status'] !== 'ok' || $a['feat_mail'] !== 1 || strtotime((string) $a['connected_at'] . ' UTC') === false) {
            return $no('not_connected', 'Brevlådan är inte kopplad.');
        }
        if ($a['send_enabled'] !== 1) {
            return $no('off', 'Skicka från Flowstack är av för brevlådan. Slå på det under Inställningar, Integrationer.');
        }
        if ($a['rbac_scoped'] === 1) {
            return $no('rbac', 'Utskick är stängt för brevlådor med begränsad åtkomst tills vidare.');
        }
        if (!function_exists('flow_inbox_transport_mode') && is_file(dirname(__DIR__) . '/Inbox/Integration/Transports.php')) {
            require_once dirname(__DIR__) . '/Inbox/Integration/Transports.php';
        }
        // Transportläge test/off (klicktest, demo): flow_graph_send fångas av flow_inbox_mail_take före HTTP, så ingen tokenhämtning eller rollprövning (inget nätanrop).
        // flow_graph_reply har ingen sådan fångst: den ger felet 'testläge' utan HTTP (kontot satt) och skicka.php faller vidare till send.
        $r = function_exists('flow_inbox_transport_mode') && flow_inbox_transport_mode() !== 'live' ? ['ok' => true, 'why' => 'ok'] : flow_m365_send_role_ok();
        flow_graph_tenant_ready(); // rollprövningen kan ha gjort ett nätanrop
        if (!$r['ok']) {
            return $no($r['why'], $r['why'] === 'error'
                ? 'Kunde inte kontrollera behörigheten Mail.Send just nu. Försök igen.'
                : 'Appen saknar behörigheten Mail.Send. Uppdatera behörigheterna under Inställningar, Integrationer.');
        }

        return ['box' => (string) $a['address'], 'error' => '', 'why' => '', 'key' => flow_m365_account_key($a)];
    } catch (Throwable) {
        return $no('error', 'Kunde inte kontrollera brevlådan just nu.');
    }
}

/**
 * Brevlådan för ett utskick i ett bolags tråd: som flow_m365_send_box, men kontots bolagsnyckel måste vara trådens bolag
 * (intaget sätter company = flow_m365_account_key). Då godkänner anroparen bolaget, och kontot är låst till det.
 *
 * @param array<string, mixed> $opts
 * @return array{box: string, error: string, why: string, key: string}
 */
function flow_m365_send_account(string $company, array $opts): array
{
    $r = flow_m365_send_box((string) ($opts['from_account'] ?? ''), $opts);
    if ($r['error'] === '' && $r['key'] !== $company) {
        return ['box' => '', 'error' => 'Brevlådan hör inte till bolaget.', 'why' => 'company', 'key' => ''];
    }

    return $r;
}

/**
 * Kontot som ett ärende ska besvaras från: kontot som mejlet kom in på (v1). Adressen är trådens sparade graph_mailbox
 * (satt av intaget), slås mot kundens egna kopplade konton. Bara konton med «Skicka från Flowstack» på ger ett konto. Inget konto (kund 1, kund 2 egen app, vanligt bolag) ger null.
 *
 * @param array<string, mixed> $thread
 * @return array{id: string, address: string, key: string}|null
 */
function flow_m365_thread_account(array $thread): ?array
{
    $boxes = flow_m365_adapter_send_enabled() ? flow_m365_account_boxes() : [];
    if ($boxes === []) {
        return null;
    }
    foreach (array_reverse((array) ($thread['messages'] ?? [])) as $m) {
        $gm = strtolower(trim((string) (is_array($m) ? ($m['graph_mailbox'] ?? '') : '')));
        if ($gm === '') {
            continue;
        }
        foreach ($boxes as $key => $b) {
            if (strtolower($b['address']) === $gm) {
                return $b['send'] ? ['id' => $b['id'], 'address' => $b['address'], 'key' => $key] : null; // utskick av: tråden beter sig som förut (ingen from_account)
            }
        }

        return null; // senaste brevlådan hör inte till något kopplat konto
    }

    return null;
}

/** Växeln «Skicka från Flowstack (av/på)». Bara en synlig m365-rad hos kunden i aktuell kontext. */
function flow_m365_mailbox_set_send(int $tenant, string $id, bool $on, ?PDO $pdo = null): bool
{
    $pdo = flow_m365_consent_pdo($pdo);
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return false;
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $a = $repo->find($tenant, $id);

    return $a !== null && $a['provider'] === 'm365' && $a['hidden_at'] === null && $repo->setSendEnabled($tenant, $id, $on);
}
