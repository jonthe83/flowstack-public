<?php

declare(strict_types=1);

/**
 * Bakgrundsjobbet crm_classify (bara kund ≠ 1, registrerat i flow_tick_tenant_jobs). Aldrig på sidladdning.
 * Tar ≤ 50 kontakter utan rad (eller med auto-rad äldre än 7 dagar), kör regler → historik → Grok och skriver
 * bara via crm_relation_set_auto (manuell vinner). Det som ingen regel träffar skrivs som okänd (auto) och prövas
 * om efter 7 dagar. Grok körs högst var 10:e minut per kund (stämpel i settings, per tenant).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmStore.php';
require_once __DIR__ . '/CrmRules.php';
require_once __DIR__ . '/CrmMailHistory.php';
require_once __DIR__ . '/CrmGrok.php';

const CRM_JOB_BATCH = 50;
const CRM_JOB_RECHECK_DAYS = 7;
const CRM_JOB_RECHECK_GROK_DAYS = 30;
const CRM_JOB_DB_SECONDS = 3.0;
const CRM_GROK_GAP_SEC = 600;
const CRM_GROK_MIN_LEFT_SEC = 5.0;
const CRM_GROK_TIMEOUT_SEC = 8; // som tickens offertläsning (8 s per anrop); ett batch om 20 korta ämnen ryms, misslyckas det tar backoffen vid
const CRM_GROK_BACKOFF_SEC = 3600;

/** Samma nyckelform som flow_tenant_settings_key (kund 1 oförändrad, annars .t<id>) men av den inskickade tenanten, inte förfrågans. */
function crm_settings_key(int $tenant, string $key): string
{
    return $tenant === 1 ? $key : $key . '.t' . $tenant;
}

/** @return array{ok?: bool, count: int, skipped?: string, error?: string, grok?: string} */
function crm_classify_tick(float $deadline, ?PDO $pdo = null, ?int $tenant = null): array
{
    $tenant ??= flow_tenant_param();
    if ($tenant === 1) {
        return ['count' => 0, 'skipped' => 'flow']; // flow har ingen CRM-klassning
    }
    $pdo ??= flow_store()->pdo();
    $dbDeadline = min($deadline, microtime(true) + CRM_JOB_DB_SECONDS);
    $before = flow_clock_now()->modify('-' . CRM_JOB_RECHECK_DAYS . ' days')->format('Y-m-d H:i:s');
    $beforeGrok = flow_clock_now()->modify('-' . CRM_JOB_RECHECK_GROK_DAYS . ' days')->format('Y-m-d H:i:s');
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $cursorKey = crm_settings_key($tenant, 'crm_cursor');
    try {
        $cursor = (string) (flow_settings_value($pdo, $driver, $cursorKey) ?? '');
        // Urval i id-ordning efter markören: kontakter som inte gick att klassa nu (t.ex. Grok svarar inte) blockerar aldrig dem bakom;
        // de kommer tillbaka när markören varvat runt. En auto-rad äldre än 7 dagar (Grok-rad: 30) prövas om. Manuella rader tas aldrig.
        $contacts = crm_contacts($pdo)->crmJobBatch($tenant, $cursor, $beforeGrok, $before, CRM_JOB_BATCH);
    } catch (PDOException) {
        return ['count' => 0, 'skipped' => 'ingen_tabell'];
    }
    // Hela batchen är prövad nu: markören går förbi den (tom/kort batch ⇒ börja om från början nästa gång).
    $next = count($contacts) < CRM_JOB_BATCH ? '' : (string) end($contacts)['id'];
    if ($next !== $cursor) {
        flow_settings_put($pdo, $driver, $cursorKey, $next);
    }
    if ($contacts === []) {
        return ['count' => 0];
    }
    $written = 0;
    $ctx = crm_rules_context($pdo, $tenant, $contacts);
    $left = [];
    foreach ($contacts as $c) {
        $res = crm_classify_rules($pdo, $tenant, $c, $ctx);
        if ($res !== null) {
            $written += crm_relation_set_auto($pdo, $tenant, (string) $c['id'], $res['relation'], $res['confidence'], $res['reason'], 'regel') ? 1 : 0;
        } else {
            $left[] = $c;
        }
    }
    $facts = [];
    if ($left !== [] && microtime(true) < $dbDeadline) {
        $facts = crm_history_facts($pdo, $tenant, array_intersect_key($ctx['emails'], array_flip(array_column($left, 'id'))));
        $still = [];
        foreach ($left as $c) {
            $res = crm_classify_history($facts[(string) $c['id']] ?? ['in' => 0, 'out' => 0, 'invoice' => 0, 'lead' => 0, 'subjects' => []]);
            if ($res !== null) {
                $written += crm_relation_set_auto($pdo, $tenant, (string) $c['id'], $res['relation'], $res['confidence'], $res['reason'], 'inkorg') ? 1 : 0;
            } else {
                $still[] = $c;
            }
        }
        $left = $still;
    }
    $grok = '';
    $answers = [];
    $sendable = []; // kontakter med mejlhistorik: utan den har Grok inget att gå på (domän + nollor) och de skickas aldrig
    foreach ($left as $c) {
        $f = $facts[(string) $c['id']] ?? ['in' => 0, 'out' => 0, 'subjects' => []];
        if ($f['in'] + $f['out'] > 0) {
            $sendable[(string) $c['id']] = ['id' => (string) $c['id'], 'email' => (string) ($ctx['emails'][(string) $c['id']][0] ?? ''), 'in' => $f['in'], 'out' => $f['out'], 'has_order' => isset($ctx['order_ids'][(string) $c['id']]), 'subjects' => $f['subjects']];
        }
    }
    if ($sendable !== [] && (!function_exists('flow_xai_key_for_tenant') || flow_xai_key_for_tenant($tenant) === null)) {
        $grok = 'ingen_nyckel'; // ingen egen nyckel: noll anrop och noll skrivningar till settings
    } elseif ($sendable !== []) {
        $stampKey = crm_settings_key($tenant, 'crm_grok_at');
        $last = (int) (flow_settings_value($pdo, $driver, $stampKey) ?? 0);
        $time = $deadline - microtime(true);
        if (time() - $last < CRM_GROK_GAP_SEC) {
            $grok = 'vantar';
        } elseif ($time < CRM_GROK_MIN_LEFT_SEC) {
            $grok = 'tidsgrans';
        } else {
            // Tickens tid (#741) går först: kort timeout, andra anropet bara om tiden räcker, och Grok-steget kollar deadline före varje anrop.
            // Stämpeln stängs INNAN anropet: en överlappande tick eller ett kast efter anropet ger inget andra anrop.
            flow_settings_put($pdo, $driver, $stampKey, (string) time());
            $r = crm_classify_grok($pdo, $tenant, array_values($sendable), $time >= 20.0 ? CRM_GROK_MAX_CALLS : 1, CRM_GROK_TIMEOUT_SEC, $deadline);
            $grok = $r['skipped'] !== '' ? $r['skipped'] : 'ok';
            if ($r['calls'] === 0) {
                flow_settings_put($pdo, $driver, $stampKey, (string) $last); // inget anrop gjordes: öppna igen
            } elseif ($r['results'] === []) {
                // Inga svar alls trots anrop (timeout, 401, skräp): vänta en timme (kostnad mot kundens nyckel).
                flow_settings_put($pdo, $driver, $stampKey, (string) (time() + CRM_GROK_BACKOFF_SEC - CRM_GROK_GAP_SEC));
            }
            $answers = $r['results'];
        }
    }
    foreach ($left as $c) {
        $id = (string) $c['id'];
        $a = $answers[$id] ?? null;
        if ($a !== null) {
            $written += crm_relation_set_auto($pdo, $tenant, $id, $a['relation'], $a['confidence'], $a['reason'], 'grok') ? 1 : 0;
        } elseif (!isset($sendable[$id]) && ($c['step'] ?? '') === 'grok') {
            // Grok-rad vars kontakt saknar mejlhistorik: aldrig om (raden står kvar)
        } elseif (!isset($sendable[$id]) || $grok === 'ingen_nyckel') {
            // aldrig skickad (ingen historik) eller ingen egen nyckel: okänd, prövas om efter 7 dagar
            $written += crm_relation_set_auto($pdo, $tenant, $id, 'okänd', 0, 'Ingen regel träffade', 'regel') ? 1 : 0;
        } // skickad men utan svar (väntar, tidsgräns, tak, timeout, ogiltigt svar): lämnas orörd och prövas nästa Grok-körning
    }

    return $grok !== '' ? ['count' => $written, 'grok' => $grok] : ['count' => $written];
}
