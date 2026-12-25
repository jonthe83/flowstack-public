<?php

declare(strict_types=1);

/**
 * Inkorgens automatik: ny påminnelse bara efter skickad offert (Jonathan 15/12 2026).
 * Ett inkommande ärende utan skickad offert ligger kvar som ärende, utan påminnelse.
 * Gäller bara SKAPANDE av ny påminnelse. Återanvändning och uppdatering av en befintlig rörs inte.
 * Offertvägarna (QuoteEngine, quote_deliver) och manuella vägar gatas inte. Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * True bara när en offert har skickats för ärendet (tråden).
 * Med $thread används flow_inkorg_quote_sent_in_thread (anteckning, utgående offertmejl, verifierat märke, kö, sent-logg).
 * Utan $thread, eller när den inte hittar något, kompletterar flow_quote_chain_thread_quoted med trådens märke och sent-logg.
 * Tom tråd-id ger false.
 *
 * @param array<string, mixed>|null $thread
 */
function flow_inkorg_auto_reminder_allowed(string $tid, ?array $thread = null): bool
{
    $tid = trim($tid);
    if ($tid === '') {
        return false;
    }
    if (!is_array($thread) && function_exists('flow_auto_thread_by_id')) {
        $thread = flow_auto_thread_by_id($tid);
    }
    if (is_array($thread) && function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread)) {
        return true;
    }

    return function_exists('flow_quote_chain_offer_logged') && flow_quote_chain_offer_logged($tid);
}

/**
 * Gate för automatiska vägar: true = skapa får ske. Annars en anteckning (en gång per tråd, flow_auto_note tar dubbletter) och false.
 *
 * @param array<string, mixed>|null $thread
 */
function flow_inkorg_auto_reminder_gate(string $tid, ?array $thread = null): bool
{
    if (flow_inkorg_auto_reminder_allowed($tid, $thread)) {
        return true;
    }
    if ($tid !== '' && function_exists('flow_auto_note')) {
        flow_auto_note($tid, 'Ingen påminnelse: ingen offert skickad.');
    }

    return false;
}

/**
 * Efter att offertvägen skapat påminnelsen: samma knytning som leadsteget gjorde när det skapade den
 * (tråden pekar på påminnelsen, gamla felrader stängs, syskonärenden för samma kund stängs).
 * Fel stoppar aldrig utskicket.
 */
function flow_inkorg_auto_reminder_after_quote(string $tid, int $rid): void
{
    if ($tid === '' || $rid < 1) {
        return;
    }
    try {
        if (function_exists('flow_lead_bind_thread_reminder')) {
            flow_lead_bind_thread_reminder($tid, $rid, true);
        }
        if (function_exists('flow_lead_contact_fail_supersede')) {
            flow_lead_contact_fail_supersede($tid, $rid);
        }
        $row = function_exists('flow_get_reminder') && function_exists('flow_store') ? flow_get_reminder(flow_store(), $rid) : null;
        if (is_array($row) && function_exists('flow_inkorg_close_open_for_reminder')) {
            flow_inkorg_close_open_for_reminder($row, true, null);
        }
    } catch (Throwable $e) {
        unset($e);
    }
}

/** Tråden har redan en påminnelse (hittad via tråd, kontakt eller bunden i ärendets meta). Då får «kop-hallen» stänga den. */
function flow_inkorg_auto_thread_has_reminder(string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    if (function_exists('flow_lead_find_reminder') && is_array(flow_lead_find_reminder($tid, ''))) {
        return true;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];

    return is_array($meta) && (int) ($meta['reminder_id'] ?? 0) > 0;
}

/** Telefon till påminnelsen från offertvägen: bara svenskt mobilnummer, som leadsteget gjorde. Annat blir tomt. */
function flow_inkorg_auto_reminder_phone(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || !function_exists('flow_reminder_phone_from_text')) {
        return $raw;
    }
    $phone = (string) (flow_reminder_phone_from_text($raw) ?? '');

    return preg_match('/^\+467\d{8}$/', $phone) === 1 ? $phone : '';
}
