<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/M365Consent.php';
require_once __DIR__ . '/M365Accounts.php';

/**
 * Brevlådor för kundens kopplade Microsoft 365 (Mejlkonton PR4): lägga till, testa, koppla från. Körs i kundens tenant-kontext
 * och bara för kund > 1 med Flowstacks delade app. Allt går via flow_graph_api (kundens shared_app-config); i test är Graph
 * en fake ($GLOBALS['_FLOW_GRAPH_HTTP'], bara CLI). Inga utskick här.
 *
 * - Adressen kommer ALLTID från Graph: posten bär bara ett uppslagsnyckel (UPN) som slås upp mot kundens Entra; det som sparas är
 *   mail/UPN som Graph returnerar, aldrig postens text. Okänd UPN i kundens Entra ger 404/403 ⇒ nej.
 * - Adressens domän måste vara en av Entra-tenantens verifierade domäner (GET organization → verifiedDomains).
 * - Lägga till kräver också ett läsprov mot brevlådan (inbox, förväntat 2xx): en brevlåda appen inte når sparas inte.
 * - Svarsutkast (drafts_enabled) är av tills kunden slår på det per brevlåda.
 */

const FLOW_M365_MAILBOX_LIST_MAX = 50; // shortcut: en sida utan paginering, räcker för små kunder; bläddra när någon har fler
const FLOW_M365_MAX_ACCOUNTS = 25;

/** @return array{connected: bool, guid: string, connected_at: int} Kundens delade-app-koppling (ej frånkopplad). */
function flow_m365_connection(): array
{
    $none = ['connected' => false, 'guid' => '', 'connected_at' => 0];
    if (flow_graph_tenant() <= 1 || !flow_m365_app_enabled()) {
        return $none;
    }
    $c = flow_graph_config(); // tom när raden är frånkopplad eller appfilen saknas
    $guid = strtolower((string) ($c['tenant_id'] ?? ''));
    if (($c['shared_app'] ?? false) !== true || preg_match(FLOW_M365_GUID_RE, $guid) !== 1) {
        return $none;
    }

    return ['connected' => true, 'guid' => $guid, 'connected_at' => (int) ($c['connected_at'] ?? 0)];
}

/** Entra-GUID förkortad för visning: första åtta tecken. */
function flow_m365_guid_short(string $guid): string
{
    return $guid === '' ? '' : substr($guid, 0, 8) . '…';
}

/** Graph 403 (saknad applikationsbehörighet, kunden har inte godkänt de nya). 403 loggas inte som fel: flow_graph_http loggar bara transportfel. */
function flow_m365_is_denied(array $r): bool
{
    return (int) ($r['code'] ?? 0) === 403 || (($r['body']['error']['code'] ?? '') === 'Authorization_RequestDenied');
}

/**
 * @param bool $denied sätts till true när Graph svarar 403 (kunden behöver godkänna igen), annars false
 * @return list<string>|null Entra-tenantens verifierade domäner (gemener); null vid fel.
 */
function flow_m365_verified_domains(?bool &$denied = null): ?array
{
    $r = flow_graph_api('GET', 'organization?$select=id,verifiedDomains');
    $denied = flow_m365_is_denied($r);
    $org = $r['body']['value'][0] ?? null;
    if ((int) ($r['code'] ?? 0) !== 200 || !is_array($org) || !is_array($org['verifiedDomains'] ?? null)) {
        return null;
    }
    $out = [];
    foreach ($org['verifiedDomains'] as $d) {
        $n = strtolower(trim((string) (is_array($d) ? ($d['name'] ?? '') : '')));
        if ($n !== '') {
            $out[] = $n;
        }
    }

    return $out === [] ? null : $out;
}

/** Domändelen av en adress (gemener), '' om adressen saknar exakt ett @. */
function flow_m365_address_domain(string $address): string
{
    $p = explode('@', strtolower(trim($address)));

    return count($p) === 2 && $p[0] !== '' ? $p[1] : '';
}

/**
 * Slår upp en brevlåda hos Graph. Adressen är Graphs mail (annars userPrincipalName), aldrig $upn. Domänen måste vara verifierad.
 *
 * @param list<string> $verified
 * @return array{ok: bool, address?: string, name?: string, error?: string}
 */
function flow_m365_mailbox_lookup(string $upn, array $verified): array
{
    $upn = strtolower(trim($upn));
    if ($upn === '' || strlen($upn) > 191 || filter_var($upn, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'invalid'];
    }
    $r = flow_graph_api('GET', 'users/' . rawurlencode($upn) . '?$select=displayName,mail,userPrincipalName');
    $b = $r['body'] ?? [];
    if ((int) ($r['code'] ?? 0) !== 200 || !is_array($b)) {
        return ['ok' => false, 'error' => flow_m365_is_denied($r) ? 'reconsent' : ((int) ($r['code'] ?? 0) === 404 ? 'not_found' : 'graph')];
    }
    $address = strtolower(trim((string) ($b['mail'] ?? '')));
    if ($address === '') {
        $address = strtolower(trim((string) ($b['userPrincipalName'] ?? '')));
    }
    if (strlen($address) > 191 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'invalid'];
    }
    if (!in_array(flow_m365_address_domain($address), $verified, true)) {
        return ['ok' => false, 'error' => 'domain'];
    }

    return ['ok' => true, 'address' => $address, 'name' => mb_substr(trim((string) ($b['displayName'] ?? '')), 0, 100)];
}

/**
 * Brevlådorna Graph ger för kundens Entra (bara verifierade domäner, redan kopplade utelämnas).
 * Kräver Organization.Read.All och User.Read.All; saknas de (403) ges 'reconsent' (kunden ska godkänna igen), annars tom lista och 'error' (kunden kan ange en UPN i stället).
 *
 * @return array{ok: bool, items: list<array{address: string, upn: string, name: string}>, error?: string}
 */
function flow_m365_mailbox_candidates(?PDO $pdo = null): array
{
    $verified = flow_m365_verified_domains($denied);
    if ($verified === null) {
        return ['ok' => false, 'items' => [], 'error' => $denied ? 'reconsent' : 'graph'];
    }
    $r = flow_graph_api('GET', 'users?$select=displayName,mail,userPrincipalName&$filter=' . rawurlencode('mail ne null') . '&$count=true&$top=' . FLOW_M365_MAILBOX_LIST_MAX, null, ['ConsistencyLevel: eventual']);
    if ((int) ($r['code'] ?? 0) !== 200 || !is_array($r['body']['value'] ?? null)) {
        return ['ok' => false, 'items' => [], 'error' => flow_m365_is_denied($r) ? 'reconsent' : ((int) ($r['code'] ?? 0) === 401 ? 'forbidden' : 'graph')];
    }
    $have = array_column(flow_m365_account_boxes($pdo), 'address');
    $items = [];
    foreach ($r['body']['value'] as $u) {
        $a = strtolower(trim((string) (is_array($u) ? ($u['mail'] ?? '') : '')));
        if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false && in_array(flow_m365_address_domain($a), $verified, true) && !in_array($a, $have, true)) {
            // upn är bara uppslagsnyckeln (Graph users/{id|UPN} tar inte en SMTP-adress); sparad adress är fortfarande mail.
            $upn = strtolower(trim((string) ($u['userPrincipalName'] ?? '')));
            $items[] = ['address' => $a, 'upn' => filter_var($upn, FILTER_VALIDATE_EMAIL) !== false ? $upn : $a, 'name' => mb_substr(trim((string) ($u['displayName'] ?? '')), 0, 100)];
        }
    }

    return ['ok' => true, 'items' => $items];
}

/**
 * Lägger till en brevlåda. $upn är bara uppslagsnyckeln; sparad adress är Graphs. $companyId (valfritt) måste vara ett av kundens
 * bolag som inte redan har en brevlåda. Körs i kundens tenant-kontext.
 *
 * @return array{ok: bool, error?: string, address?: string}
 */
function flow_m365_mailbox_add(int $tenant, string $upn, string $companyId = '', ?PDO $pdo = null): array
{
    $pdo = flow_m365_consent_pdo($pdo);
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO || !flow_m365_connection()['connected']) {
        return ['ok' => false, 'error' => 'not_connected'];
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $repo->ensure();
    if (count($repo->listForTenant($tenant)) >= FLOW_M365_MAX_ACCOUNTS) {
        return ['ok' => false, 'error' => 'too_many'];
    }
    $companyId = trim($companyId);
    if ($companyId !== '' && (!in_array($companyId, flow_company_ids(), true) || (flow_graph_mailboxes()[$companyId] ?? '') !== '' || isset(flow_m365_account_boxes($pdo)[$companyId]))) {
        return ['ok' => false, 'error' => 'company'];
    }
    $verified = flow_m365_verified_domains($denied);
    if ($verified === null) {
        return ['ok' => false, 'error' => $denied ? 'reconsent' : 'graph'];
    }
    $m = flow_m365_mailbox_lookup($upn, $verified);
    if (empty($m['ok'])) {
        return ['ok' => false, 'error' => (string) $m['error']];
    }
    $address = (string) $m['address'];
    $r = flow_graph_api('GET', 'users/' . rawurlencode($address) . "/mailFolders('inbox')/messages?\$top=1&\$select=id,receivedDateTime");
    if ((int) ($r['code'] ?? 0) < 200 || (int) ($r['code'] ?? 0) >= 300) {
        return ['ok' => false, 'error' => 'unreadable']; // appen når inte brevlådan (t.ex. begränsad): sparas inte
    }
    try {
        $repo->add($tenant, [
            'provider' => 'm365', 'kind' => 'shared', 'address' => $address, 'company_id' => $companyId,
            'features' => ['mail' => true], 'status' => 'ok', 'connected_at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (InvalidArgumentException) {
        return ['ok' => false, 'error' => 'exists'];
    }
    try {
        flow_graph_subscriptions_ensure(); // fel här är inte ödesdigert: tickens förnyelse försöker igen
    } catch (Throwable) {
    }

    return ['ok' => true, 'address' => $address];
}

/** Slår av eller på «Svarsutkast i Outlook» för en av kundens brevlådor. */
function flow_m365_mailbox_set_drafts(int $tenant, string $id, bool $on, ?PDO $pdo = null): bool
{
    $pdo = flow_m365_consent_pdo($pdo);
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return false;
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $a = $repo->find($tenant, $id);

    return $a !== null && $a['provider'] === 'm365' && $a['hidden_at'] === null && $repo->setDraftsEnabled($tenant, $id, $on);
}

/**
 * «Testa»: läsprov (inbox, en post) mot varje kopplad brevlåda med appens token. Samma anrop som inkorgspollen (flow_integ_probe_graph).
 * Adresser syns aldrig i svaret.
 *
 * @return array{ok: bool, detail: string, checked: int, passed: int}
 */
function flow_m365_test(?PDO $pdo = null): array
{
    $out = ['ok' => false, 'detail' => 'not_connected', 'checked' => 0, 'passed' => 0];
    if (!flow_m365_connection()['connected']) {
        return $out;
    }
    try {
        $token = flow_graph_token();
        if (!is_string($token) || $token === '') {
            return ['detail' => 'token_missing'] + $out;
        }
        foreach (flow_m365_account_boxes($pdo) as $b) {
            $out['checked']++;
            $r = flow_graph_api('GET', 'users/' . rawurlencode($b['address']) . "/mailFolders('inbox')/messages?\$top=1&\$select=id,receivedDateTime");
            $out['passed'] += (int) ($r['code'] ?? 0) >= 200 && (int) ($r['code'] ?? 0) < 300 ? 1 : 0;
        }
    } catch (Throwable) {
        return ['detail' => 'error'] + $out;
    }

    return ['ok' => $out['checked'] > 0 && $out['passed'] === $out['checked'], 'detail' => $out['checked'] === 0 ? 'no_mailbox' : 'checked'] + $out;
}

/**
 * Koppla från: stänger Graph-prenumerationerna (DELETE, 404 räknas som stängd), döljer kundens m365-brevlådor (hide, raderas inte)
 * och stänger kopplingen (flow_m365_disconnect: claim släpps, raden disabled). Prenumerationerna stängs först (kräver token), sedan kopplingen och sist döljs brevlådorna (misslyckas kopplingen är inget dolt). Misslyckas
 * en stängning fortsätter frånkopplingen ändå (notiserna avvisas utan config och prenumerationen löper ut av sig själv);
 * 'subs_open' säger hur många som kan ligga kvar. Samtycket i kundens Entra tas inte bort här.
 *
 * @return array{ok: bool, error?: string, subs_open?: int}
 */
function flow_m365_disconnect_all(int $tenant, ?PDO $pdo = null): array
{
    $pdo = flow_m365_consent_pdo($pdo);
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO || !flow_m365_connection()['connected']) {
        return ['ok' => false, 'error' => 'not_connected']; // egen app-rad (kund 2) rörs aldrig
    }
    $open = 0;
    $closed = [];
    foreach ((array) (flow_graph_state()['subs'] ?? []) as $co => $sub) {
        $id = (string) (is_array($sub) ? ($sub['id'] ?? '') : '');
        if ($id === '') {
            continue;
        }
        try {
            $r = flow_graph_api('DELETE', 'subscriptions/' . rawurlencode($id));
        } catch (Throwable) {
            $r = ['code' => 0];
        }
        if (in_array((int) ($r['code'] ?? 0), [200, 202, 204, 404], true)) {
            $closed[] = (string) $co;
        } else {
            $open++;
        }
    }
    if ($closed !== []) {
        flow_graph_state_update(static function (array &$d) use ($closed): bool {
            foreach ($closed as $co) {
                unset($d['subs'][$co]);
            }

            return true;
        });
    }
    // Spärren först: misslyckas den är inget dolt och kunden står kvar som ansluten, så ett nytt försök är säkert.
    $d = flow_m365_disconnect($tenant, $pdo);
    if (empty($d['ok'])) {
        return ['ok' => false, 'error' => (string) ($d['error'] ?? 'save_failed')];
    }
    require_once dirname(__DIR__) . '/mail_calendar/Busy.php';
    $repo = new FlowMailAccountsRepository($pdo);
    foreach ($repo->listForTenant($tenant) as $a) {
        if ($a['provider'] === 'm365') {
            $repo->hide($tenant, (string) $a['id']);
            flow_mail_calendar_forget_titles($tenant, (string) $a['id']);
        }
    }

    return ['ok' => true, 'subs_open' => $open];
}
