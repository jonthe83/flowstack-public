<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, att skicka offert samt självtest.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Webbens dry=0 köar. Cron (CLI, eller tick även när den anropas via GET) skickar själv.
 * answer_only är ett kort svar, inte offertkön, och går den vanliga vägen med sändlås och send_guard.
 */
function flow_auto_send_quote_should_queue(array $in): bool
{
    if (!empty($in['deliver_now']) || flow_inkorg_flag_on($in['manual_now'] ?? null)) {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_TICK']) || !flow_auto_llm_is_web_request()) {
        return false;
    }
    if (flow_auto_send_quote_is_dry($in) || flow_auto_send_quote_is_answer_only($in)) {
        return false;
    }

    return true;
}

/** Lokal spärr: sent-logg, quote_sent eller offert i ärendet, för den här produkten. Ingen Graph och inget utskick. */
function flow_auto_send_quote_already_out(string $tid, array $thread): bool
{
    $offer = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';
    if ($tid !== '' && function_exists('flow_quote_chain_thread_quoted') && flow_quote_chain_thread_quoted($tid, $offer, true)) {
        return true;
    }
    // Osäker offertmarkering räknas inte som skickat: knappen varnar i flow_inbox_offer_send_one och låter användaren bekräfta.
    return function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread, $offer);
}

/**
 * @param array<string, mixed> $queued
 * @return array<string, mixed>
 */
function flow_auto_send_quote_queued_result(array $queued): array
{
    if (empty($queued['ok'])) {
        return [
            'ok' => false,
            'dry' => 0,
            'sent' => 0,
            'would_send' => false,
            'queued' => 0,
            'error' => (string) ($queued['error'] ?? 'not_found'),
        ];
    }
    $already = (int) ($queued['already'] ?? 0) === 1;

    return [
        'ok' => true,
        'dry' => 0,
        'sent' => 0,
        'would_send' => false,
        'action' => 'queued',
        'status' => $already ? 'redan köad' : 'köad',
        'queued' => 1,
        'already' => $already ? 1 : 0,
        'thread' => (string) ($queued['thread'] ?? ''),
    ];
}

/**
 * Tom sträng = ingen överstyrning. Annars override_reason från anropet när kökörningen litar på flaggan.
 *
 * @param array<string, mixed> $in
 */
function flow_auto_send_quote_force_already(array $in, string $tid): string
{
    if (!function_exists('flow_offer_force_trusted') || !flow_offer_force_trusted()) {
        return '';
    }
    $reason = function_exists('flow_offer_send_one_override_reason') ? flow_offer_send_one_override_reason($in) : '';
    $asked = function_exists('flow_offer_send_one_force_asked') && flow_offer_send_one_force_asked($in);
    if ($asked && $reason !== '') {
        return $reason;
    }
    if ($tid === '' || !function_exists('flow_quote_outbox_force_now') || !function_exists('flow_quote_outbox_idem')) {
        return '';
    }
    $product = trim((string) ($in['product'] ?? ''));
    if ($product === '') {
        return '';
    }
    $key = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($product) : '';
    if ($key === '') {
        $key = $product;
    }
    $force = flow_quote_outbox_force_now(flow_quote_outbox_idem($tid, $key));
    if (!$force['on']) {
        $force = flow_quote_outbox_force_now(flow_quote_outbox_idem($tid, $product));
    }

    return $force['on'] ? $force['reason'] : '';
}

/** 409 när offerten redan är skickad. Sätts efter leveransen så ett håll inte blir en sent-rad. */
function flow_auto_send_quote_already_http(array $res): array
{
    $why = (string) ($res['why'] ?? '');
    if (empty($res['already_sent']) && !str_contains($why, 'redan skickad')) {
        return $res;
    }
    $res['already_sent'] = true;
    $res['error'] = 'already sent';
    $res['status'] = 409;

    return $res;
}

function flow_auto_send_quote(array $in): array
{
    if (function_exists('flow_offer_force_strip')) {
        $in = flow_offer_force_strip($in);
    }
    if (empty($GLOBALS['_FLOW_QUOTE_DELIVER_INNER']) && function_exists('flow_quote_deliver')) {
        if (isset($GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START']) || !empty($GLOBALS['_FLOW_MAIL_QUEUE_DRAIN'])) {
            return flow_quote_deliver($in);
        }

        return flow_auto_send_quote_already_http(flow_quote_deliver($in));
    }
    flow_auto_quote_begin_web_budget();
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return flow_inkorg_reclassify_hold('offert');
    }
    $dry = flow_auto_send_quote_is_dry($in);
    $force = flow_inkorg_flag_on($in['force_product'] ?? null);
    $forceOffer = '';
    $askedOffer = trim((string) ($in['offer'] ?? ''));
    if ($askedOffer !== '') {
        $forceOffer = flow_inkorg_force_offer($askedOffer);
        if ($forceOffer === '') {
            return ['ok' => false, 'dry' => $dry ? 1 : 0, 'error' => 'offer ska vara elbilsladdare, batteri, sol eller sol+batteri'];
        }
    } elseif ($force) {
        $forceOffer = flow_inkorg_force_offer((string) ($in['product'] ?? ''));
        if ($forceOffer === '') {
            return ['ok' => false, 'dry' => $dry ? 1 : 0, 'error' => 'product ska vara elbilsladdare, batteri, sol eller sol+batteri'];
        }
    }
    if (!$dry && $askedOffer !== '' && trim((string) ($in['confirm'] ?? '')) !== 'CONFIRM') {
        return ['ok' => false, 'dry' => 0, 'error' => 'dry=0 kräver confirm=CONFIRM'];
    }
    $givenName = trim((string) ($in['name'] ?? ''));
    if ($givenName !== '' && (flow_auto_company_name($givenName) || flow_auto_unresolved_name($givenName) || str_contains($givenName, '@'))) {
        $givenName = '';
    }
    if (mb_strlen($givenName) > 120) {
        $givenName = mb_substr($givenName, 0, 120);
    }
    $manualAnswer = '';
    if (array_key_exists('answer', $in) && $in['answer'] !== null && $in['answer'] !== '') {
        if (!is_string($in['answer'])) {
            return ['ok' => false, 'error' => 'answer ska vara text'];
        }
        $manualAnswer = trim($in['answer']);
        if (mb_strlen($manualAnswer, 'UTF-8') > 500) {
            return ['ok' => false, 'error' => 'answer är längre än 500 tecken'];
        }
    }
    $answerOnly = flow_auto_send_quote_is_answer_only($in);
    if ($answerOnly && $manualAnswer === '') {
        return ['ok' => false, 'error' => 'answer saknas'];
    }
    $tid = trim((string) ($in['thread_id'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'error' => 'thread_id saknas'];
    }
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $msg = flow_auto_quote_lead_message($thread);
    if ($msg === [] || !filter_var((string) ($msg['from'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    // Knappen (manual_now, dry=0) frågar först och skickar efter bekräftelse (confirm_override, bara från webbposten). Övriga vägar håller som förut.
    $manualSend = flow_inkorg_flag_on($in['manual_now'] ?? null);
    $manualOverride = flow_inkorg_flag_on($in['confirm_override'] ?? null) && $manualSend && !$dry;
    // De orsaker användaren sett och bekräftat (confirm_reason, '||'-separerade). Bara just dessa spärrar släpps förbi.
    $manualReasons = $manualOverride
        ? array_values(array_filter(array_map('trim', explode('||', (string) ($in['confirm_reason'] ?? ''))), static fn (string $r): bool => $r !== ''))
        : [];
    if (flow_lead_is_store_mail($msg)) {
        if ($manualSend && !$dry) {
            if (!$manualOverride || !in_array('butiksorder är redan ett köp', $manualReasons, true)) {
                return ['ok' => false, 'dry' => 0, 'sent' => 0, 'needs_confirm' => true, 'action' => 'confirm', 'why' => 'butiksorder är redan ett köp'];
            }
        } else {
            return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'hold', 'why' => 'butiksorder är redan ett köp'];
        }
    }
    if ($forceOffer !== '') {
        $thread = flow_inkorg_thread_force_offer($thread, $forceOffer);
        $msg = flow_auto_quote_lead_message($thread);
    }
    $forceAlready = flow_auto_send_quote_force_already($in, $tid);
    if ($forceAlready !== '') {
        $in['force_already_out'] = 1;
        $in['override_reason'] = $forceAlready;
    }
    if (flow_auto_send_quote_should_queue($in)) {
        if ($forceAlready === '' && !$manualSend && flow_auto_send_quote_already_out($tid, $thread)) {
            return flow_offer_already_sent_result();
        }
        if ($forceOffer !== '' || $givenName !== '') {
            flow_inkorg_send_quote_remember($tid, $forceOffer, $givenName, $msg);
        }

        if (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa() && function_exists('flow_inbox_offer_send_one')) {
            // Offertloggen är kön (gamla quote_outbox töms inte längre): samma kontroller och samma köning som knappen Skicka offert.
            // confirm_risk följer bara med när formuläret skickat det (dialogen i panelen satte det efter att varningen visats). Hooken bär det aldrig.
            $v = flow_inbox_offer_send_one(['thread_id' => $tid, 'product' => $forceOffer !== '' ? $forceOffer : trim((string) ($in['product'] ?? '')), 'dry' => 0, 'confirm' => 'send', 'confirm_risk' => flow_inkorg_flag_on($in['confirm_risk'] ?? null) ? 1 : 0]);
            if (!empty($v['ok']) && !empty($v['queued'])) {
                return flow_auto_send_quote_queued_result(['ok' => true, 'thread' => $tid, 'already' => 0]);
            }
            if (($v['error'] ?? '') === 'already_out') {
                return flow_offer_already_sent_result();
            }

            return ['ok' => false, 'dry' => 0, 'sent' => 0, 'would_send' => false, 'action' => 'hold', 'why' => (string) ($v['reason'] ?? '') !== '' ? (string) $v['reason'] : (string) ($v['error'] ?? 'blocked')];
        }

        return flow_auto_send_quote_queued_result(flow_inbox_queue_quote([
            'thread' => $tid,
            'thread_id' => $tid,
            'confirm' => 1,
        ]));
    }
    flow_quote_drain_pre_mark('arende');
    $set = flow_auto_settings();
    flow_quote_drain_pre_mark('installn');
    $lead = [];
    try {
        // dry och answer_only skriver ingen ny påminnelse. Produkten kan ändå läsas ur leadsteget.
        $lead = flow_lead_process($thread, !$dry && !$answerOnly);
        flow_quote_drain_pre_mark('lead');
    } catch (Throwable $e) {
        if (!$dry) {
            flow_auto_note($tid, 'Leadhantering misslyckades: ' . $e->getMessage());
        }
    }
    $labels = (array) ($msg['labels'] ?? []);
    if (!empty($lead['lead']) && (string) ($labels['offer'] ?? '') === '' && (string) ($lead['offer'] ?? '') !== '') {
        $labels['offer'] = $lead['offer'];
        if ((string) ($labels['intent'] ?? '') === '') {
            $labels['intent'] = 'kop';
        }
        $msg['labels'] = $labels;
    }
    if (!flow_auto_offer_is((string) ($labels['offer'] ?? ''))) {
        $diag = flow_auto_quote_offer_person($thread, $msg);
        if (flow_auto_offer_is((string) ($diag['offer'] ?? ''))) {
            $labels['offer'] = (string) $diag['offer'];
            $msg['labels'] = $labels;
        }
    }
    if (!$dry) {
        $thread = flow_auto_thread_by_id($tid) ?? $thread;
    }
    $msg = flow_auto_send_quote_apply_force($msg, $in);
    $quoteOpts = [
        'dry' => $dry,
        'guard_region' => true,
        'guard_sent' => !$answerOnly,
    ];
    if (flow_inkorg_flag_on($in['automatic'] ?? null)) {
        $quoteOpts['automatic'] = true;
    }
    if (trim((string) ($in['queued_product'] ?? '')) !== '') {
        $quoteOpts['queued_product'] = trim((string) $in['queued_product']);
    }
    if ($forceAlready !== '') {
        $quoteOpts['force_already_out'] = 1;
        $quoteOpts['override_reason'] = $forceAlready;
    }
    if ($givenName !== '') {
        $quoteOpts['customer_name'] = $givenName;
    }
    if ($manualAnswer !== '') {
        $quoteOpts['answer'] = $manualAnswer;
    }
    if ($answerOnly) {
        $quoteOpts['answer_only'] = true;
    }
    if ($forceOffer !== '') {
        $quoteOpts['force_offer'] = $forceOffer;
        $quoteOpts['force_actor'] = flow_inkorg_force_actor();
    }
    if (flow_inkorg_flag_on($in['template_only'] ?? null)) {
        $quoteOpts['template_only'] = true;
    }
    if (function_exists('flow_quote_outbox_idem') && function_exists('flow_quote_outbox_operator_now')) {
        $opProduct = $forceOffer !== '' ? $forceOffer : trim((string) ($in['product'] ?? ''));
        $opIdem = flow_quote_outbox_idem($tid, $opProduct);
        if ($opIdem !== '' && flow_quote_outbox_operator_now($opIdem) === 1) {
            $quoteOpts['operator_send'] = true;
        }
    }
    if (flow_inkorg_flag_on($in['manual_now'] ?? null)) {
        $quoteOpts['manual_direct'] = true;
        $quoteOpts['guard_sent'] = false;
        if ($manualOverride) {
            $quoteOpts['manual_override'] = true;
            $quoteOpts['manual_override_reasons'] = $manualReasons;
        }
        $sendKey = strtolower((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['send_key'] ?? '')));
        if (strlen($sendKey) > 64) {
            $sendKey = substr($sendKey, 0, 64);
        }
        if ($sendKey !== '') {
            $quoteOpts['send_key'] = $sendKey;
        }
    }
    if (!$dry && ($forceOffer !== '' || $givenName !== '')) {
        flow_inkorg_send_quote_remember($tid, $forceOffer, $givenName, $msg);
        $thread = flow_auto_thread_by_id($tid) ?? $thread;
        if ($forceOffer !== '') {
            $thread = flow_inkorg_thread_force_offer($thread, $forceOffer);
            $msg = flow_auto_quote_lead_message($thread);
        }
    }
    $manualDirectCall = !empty($quoteOpts['manual_direct']);
    if ($manualDirectCall) {
        $GLOBALS['_FLOW_MANUAL_QUOTE_DIRECT'] = true;
    }
    try {
        $res = flow_auto_quote($thread, $msg, $set, is_array($lead) ? $lead : [], $quoteOpts);
    } finally {
        if ($manualDirectCall) {
            unset($GLOBALS['_FLOW_MANUAL_QUOTE_DIRECT']);
        }
    }
    if (($res['action'] ?? '') === 'confirm' || !empty($res['needs_confirm'])) {
        return ['ok' => false, 'dry' => 0, 'sent' => 0, 'needs_confirm' => true, 'action' => 'confirm', 'why' => (string) ($res['why'] ?? '')];
    }
    if (($res['action'] ?? '') === 'hold') {
        $held = ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'hold', 'why' => (string) ($res['why'] ?? '')];
        if (!empty($res['state_owned'])) {
            $held['state_owned'] = 1;
            $held['sent'] = 0;
        }
        if (!empty($res['uncertain_hold'])) {
            $held['uncertain_hold'] = 1;
            $held['sent'] = 0;
        }
        if (trim((string) ($res['suggested'] ?? '')) !== '') {
            $held['suggested'] = (string) $res['suggested'];
        }
        if (!empty($res['already_sent'])) {
            $held['already_sent'] = true;
            $held['error'] = 'already sent';
            $held['status'] = 409;
        }

        return flow_auto_send_quote_already_http($held);
    }
    if (($res['action'] ?? '') === 'skip') {
        $skipped = ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'skip', 'why' => (string) ($res['why'] ?? '')];
        if (!empty($res['already_sent'])) {
            $skipped['already_sent'] = true;
            $skipped['error'] = 'already sent';
            $skipped['status'] = 409;
        }

        return flow_auto_send_quote_already_http($skipped);
    }
    if (($res['action'] ?? '') === 'closed') {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'action' => 'closed',
            'sent' => 0,
            'why' => (string) ($res['why'] ?? ''),
            'reminder' => (int) ($res['reminder'] ?? 0),
        ];
    }
    if (($res['action'] ?? '') === 'blocked_duplicate') {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'action' => 'blocked_duplicate',
            'why' => 'blocked_duplicate',
            'sent' => 0,
            'would_send' => false,
        ];
    }
    if ($dry) {
        $out = [
            'ok' => true,
            'dry' => 1,
            'template' => (string) ($res['template'] ?? ''),
            'sender' => (string) ($res['sender'] ?? ''),
            'recipient' => (string) ($res['recipient'] ?? ''),
            'subject' => (string) ($res['subject'] ?? ''),
            'attachments' => array_values((array) ($res['attachments'] ?? [])),
            'body' => (string) ($res['body'] ?? ''),
            'offer' => (string) ($res['offer'] ?? ''),
            'ai_notice' => (string) ($res['ai_notice'] ?? ''),
        ];
        foreach (['notice', 'source', 'lead', 'text', 'mall', 'key'] as $keep) {
            if (array_key_exists($keep, $res) && $res[$keep] !== '' && $res[$keep] !== null) {
                $out[$keep] = $res[$keep];
            }
        }

        return $out;
    }
    if (!empty($res['queued']) || ($res['action'] ?? '') === 'waiting') {
        return ['ok' => true, 'dry' => 0, 'sent' => 0, 'would_send' => false] + $res;
    }
    if (($res['action'] ?? '') === 'quoted') {
        $sentType = (string) ($labels['type'] ?? '');
        if ($sentType === 'Information' && function_exists('flow_inkorg_misclass_log')) {
            flow_inkorg_misclass_log($tid, 'Information', 'manual_quote');
            if (function_exists('flow_inkorg_add_draft')) {
                $note = 'Felklassning: offert skickades manuellt trots etiketten Information.';
                $seen = false;
                foreach ((array) ($thread['drafts'] ?? []) as $d) {
                    if (is_array($d) && str_contains((string) ($d['body'] ?? ''), $note)) {
                        $seen = true;
                    }
                }
                if (!$seen) {
                    try {
                        flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => $note], 'Inkorg', 'misclass');
                    } catch (Throwable $e) {
                        unset($e);
                    }
                }
            }
        }
    }
    return ['ok' => ($res['action'] ?? '') === 'quoted', 'dry' => 0] + $res;
}

/** Testmottagarens adresser (inloggades e-post eller bolagens reserv). Självtestets deliver_to får inte peka någon annanstans. */
function flow_auto_selftest_addresses(): array
{
    return flow_test_recipients(null);
}

function flow_auto_selftest_deliver_to(string $raw): string
{
    return in_array($raw, flow_auto_selftest_addresses(), true) ? $raw : '';
}

/** Fast mottagare för step=unknown_product. Samma lista som deliver_to, aldrig från indata. */
function flow_auto_selftest_fixed_recipient(): string
{
    return flow_auto_selftest_addresses()[0] ?? '';
}

/**
 * Självtest (hook). Utan deliver_to: påhittat köpmejl, klassning + automatik.
 * Med deliver_to och utan mall: Huvudkontor-batteriofferten som nytt mejl från saljare3@ via Graph,
 * samma HTML som ett batterilead (ämne «Offert batteri»).
 * Med deliver_to och mall A eller B: solmall A (köpt) eller B (egen).
 * Klassningen styrs inte av Grok. deliver_to är bara testmottagarens adress.
 * reply_to är ett befintligt autotest-ärende och kräver deliver_to.
 * Kvittensen går då bara till deliver_to.
 */
function flow_auto_selftest_cleanup(array $in): array
{
    $tid = (string) ($in['thread'] ?? '');
    if (!str_starts_with($tid, 'autotest-')) {
        return ['ok' => false, 'error' => 'bara testärenden'];
    }
    $store = flow_store();
    $rid = (int) ($in['reminder'] ?? 0);
    if ($rid > 0) {
        $r = flow_get_reminder($store, $rid);
        if (is_array($r) && str_contains((string) ($r['note'] ?? ''), $tid)) {
            flow_update_reminder($store, $rid, ['title' => 'TEST (klar) ' . (string) $r['title']]);
            flow_toggle_reminder($store, $rid, true);
        }
    }
    $drop = [];
    foreach (flow_reminders_every($store) as $rem) {
        if (!is_array($rem)) {
            continue;
        }
        $id = (int) ($rem['id'] ?? 0);
        $title = (string) ($rem['title'] ?? '');
        $note = (string) ($rem['note'] ?? '');
        if ($id < 1 || !str_starts_with($title, 'TEST') || !str_contains($note, $tid)) {
            continue;
        }
        $drop[] = $id;
    }
    // Uttrycklig självtest-städning av rader som heter TEST. Inte en sidvisning och inte det automatiska svepet.
    $removed = $drop !== [] ? flow_reminders_trash_system($store, $drop) : 0;
    $gone = flow_inkorg_delete_test_hook(['dry' => 0, 'thread' => $tid]);
    return ['ok' => !empty($gone['ok']), 'thread' => $tid, 'reminders' => $removed];
}

/**
 * Tomt Huvudkontor-formulär. Mottagare är alltid självtestets fasta adress.
 * Hoppar över unknown_product_ask_enabled och skriver inte settings.json.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_auto_selftest_unknown_product(array $in): array
{
    unset($in['deliver_to'], $in['email'], $in['to'], $in['text'], $in['from'], $in['body']);
    $tid = 'autotest-' . bin2hex(random_bytes(4));
    $box = flow_graph_mailboxes()['hq'] ?? '';
    $res = flow_inkorg_ingest([
        'message_id' => $tid . '@flow.test',
        'from' => 'info@wix-forms.com',
        'from_name' => 'Formulär',
        'to' => $box,
        'subject' => 'Formulär',
        'body_text' => "Namn:\n\nTelefon:\n\nAdress:\n\nMeddelande:\n",
        'source' => 'graph-hq',
        'thread_key' => $tid,
        'graph_mailbox' => $box,
        'company' => 'hq',
        'test' => true,
        'preset_labels' => [
            'type' => 'Ny lead', 'action' => 'svara', 'priority' => 1, 'confidence' => 100,
            'intent' => '', 'offer' => '', 'product' => '', 'question' => '', 'needs_review' => false,
        ],
    ]);
    $thread = flow_auto_thread_by_id($tid);
    $lead = flow_inkorg_get((string) ($res['id'] ?? ''));
    if (!is_array($thread) || !is_array($lead)) {
        return ['ok' => false, 'error' => 'testärendet kunde inte skapas', 'thread' => $tid];
    }
    $GLOBALS['_FLOW_UNKNOWN_PRODUCT_SELFTEST'] = true;
    try {
        $ask = flow_inkorg_ask_unknown_product($thread, $lead);
    } finally {
        unset($GLOBALS['_FLOW_UNKNOWN_PRODUCT_SELFTEST']);
    }
    if (($ask['sent'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => (string) ($ask['why'] ?? 'utskicket misslyckades'), 'thread' => $tid, 'sent' => 0];
    }
    return [
        'ok' => true,
        'thread' => $tid,
        'message_id' => (string) ($ask['message_id'] ?? ''),
        'path' => (string) ($ask['path'] ?? ''),
        'sender' => (string) ($ask['from'] ?? ''),
        'subject' => (string) ($ask['subject'] ?? ''),
        'body' => (string) ($ask['body'] ?? ''),
    ];
}

function flow_auto_selftest(array $in): array
{
    $step = (string) ($in['step'] ?? '');
    if ($step === 'cleanup') {
        return flow_auto_selftest_cleanup($in);
    }
    if ($step === 'unknown_product') {
        return flow_auto_selftest_unknown_product($in);
    }
    flow_auto_intent_migrate();
    $company = ($in['company'] ?? '') === 'branch' ? 'branch' : 'hq';
    $box = flow_graph_mailboxes()[$company] ?? '';
    $mallRaw = strtolower(trim((string) ($in['mall'] ?? '')));
    $mall = match ($mallRaw) {
        '' => '',
        'a', 'kopt', 'bought' => 'kopt',
        'b', 'eget', 'own' => 'eget',
        default => 'bad',
    };
    if ($mall === 'bad') {
        return ['ok' => false, 'error' => 'mall ska vara A eller B'];
    }
    $allowedFrom = array_merge(flow_auto_selftest_addresses(), ['info@wix-forms.com']);
    $givenFrom = trim((string) ($in['from'] ?? ''));
    if (array_key_exists('from', $in) && $givenFrom !== '' && !in_array($givenFrom, $allowedFrom, true)) {
        return ['ok' => false, 'error' => 'avsändaren är inte tillåten i självtestet'];
    }
    $testRecipient = flow_test_recipient($company);
    if ($testRecipient === '') {
        return ['ok' => false, 'error' => 'ingen testmottagare finns, självtestet stoppas'];
    }
    // Standardavsändaren är kunden i testet: en plusadress hos testmottagaren, inte bolagets egen brevlåda och inte personalens självtest.
    $from = $givenFrom !== '' && in_array($givenFrom, $allowedFrom, true)
        ? $givenFrom
        : (preg_match('/^([^@+]+)(?:\+[^@]*)?@(.+)$/', $testRecipient, $pm) ? $pm[1] . '+selftest@' . $pm[2] : '');
    if ($from === '') {
        return ['ok' => false, 'error' => 'ingen testmottagare finns, självtestet stoppas'];
    }
    $deliverRaw = (string) ($in['deliver_to'] ?? '');
    $deliver = flow_auto_selftest_deliver_to($deliverRaw);
    if ($deliverRaw !== '' && $deliver === '') {
        return ['ok' => false, 'error' => 'deliver_to är bara testmottagarens adress'];
    }
    if ($mall !== '' && $deliver === '') {
        return ['ok' => false, 'error' => 'mall A eller B kräver deliver_to'];
    }
    $replyTo = trim((string) ($in['reply_to'] ?? ''));
    if ($replyTo !== '') {
        if (!str_starts_with($replyTo, 'autotest-') || str_contains($replyTo, '/') || str_contains($replyTo, '\\') || str_contains($replyTo, '..')) {
            return ['ok' => false, 'error' => 'reply_to är bara autotest-ärenden'];
        }
        if ($deliver === '') {
            return ['ok' => false, 'error' => 'reply_to kräver deliver_to'];
        }
        $existing = flow_auto_thread_by_id($replyTo);
        if (!is_array($existing) || !empty($existing['deleted'])) {
            return ['ok' => false, 'error' => 'autotest-ärendet finns inte'];
        }
        $tid = $replyTo;
        $messageId = $tid . '-reply-' . bin2hex(random_bytes(3)) . '@flow.test';
    } else {
        $tid = 'autotest-' . bin2hex(random_bytes(4));
        $messageId = $tid . '@flow.test';
    }
    $fromName = (string) ($in['from_name'] ?? 'Test Testsson');
    $bodyText = (string) ($in['text'] ?? '');
    $preset = null;
    if ($mall !== '') {
        if (!array_key_exists('from', $in)) {
            $from = $mall === 'kopt' ? 'leads@leadkit.com' : 'info@wix-forms.com';
        }
        $fromName = $mall === 'kopt' ? 'Leadkit' : 'Formulär FLOW';
        $name = trim((string) ($in['name'] ?? 'Anna Svensson'));
        $email = trim((string) ($in['email'] ?? 'kund.b@example.invalid'));
        $phone = trim((string) ($in['phone'] ?? '070-123 45 67'));
        $address = trim((string) ($in['address'] ?? 'Solvägen 1, 176 74 Huvudkontor'));
        $note = trim((string) ($in['text'] ?? ''));
        if ($mall === 'kopt') {
            $bodyText = "Namn: {$name}\nE-post: {$email}\nTelefon: {$phone}\nAdress: {$address}\n" . ($note !== '' ? "\nMeddelande:\n{$note}\n" : '');
        } else {
            $bodyText = "Namn:\n\n{$name}\n\nAdress:\n\n{$address}\n\nTelefon:\n\n{$phone}\n\nE-post:\n\n{$email}\n" . ($note !== '' ? "\n{$note}\n" : '');
        }
        $preset = [
            'type' => 'Ny lead', 'action' => 'svara', 'priority' => 1, 'confidence' => 100,
            'intent' => 'kop', 'offer' => 'sol', 'lead' => $mall, 'product' => 'solceller',
            'question' => mb_substr(trim((string) ($in['question'] ?? '')), 0, 300),
        ];
        $GLOBALS['_FLOW_AUTO_SOL_MALL'] = $mall;
    } elseif ($deliver !== '') {
        // Exakt batterioffert från saljare3@, oavsett vad texten skulle klassas som.
        $company = 'hq';
        $box = flow_graph_mailboxes()[$company] ?? '';
        $preset = ['type' => 'Ny lead', 'action' => 'svara', 'priority' => 1, 'confidence' => 100, 'product' => 'batteri', 'intent' => 'kop', 'offer' => 'batteri', 'question' => '', 'needs_review' => false];
    }
    if ($replyTo !== '') {
        if (!is_array($preset)) {
            $preset = ['type' => 'Ny lead', 'action' => 'svara', 'priority' => 1, 'confidence' => 100, 'intent' => 'kop', 'question' => '', 'needs_review' => false];
        }
        $replyQuestion = trim((string) ($in['question'] ?? ''));
        if ($replyQuestion === '') {
            $replyQuestion = 'Kan ni ringa?';
        }
        $preset['question'] = mb_substr($replyQuestion, 0, 300);
        if (trim((string) ($preset['intent'] ?? '')) === '') {
            $preset['intent'] = 'kop';
        }
    }
    $GLOBALS['_FLOW_AUTO_SELFTEST'] = true;
    // Bara ett uttryckligt from räknas som personalens självtest; standardavsändaren är kunden i testet.
    $GLOBALS['_FLOW_AUTO_SELFTEST_FROM'] = $givenFrom;
    if ($deliver !== '') {
        $GLOBALS['_FLOW_AUTO_DELIVER_TO'] = $deliver;
    }
    try {
        $msg = ['message_id' => $messageId, 'from' => $from, 'from_name' => $fromName, 'to' => $box,
            'subject' => (string) ($in['subject'] ?? ($mall !== '' ? 'Solceller' : 'Offertförfrågan')), 'body_text' => $bodyText, 'source' => 'graph-' . $company,
            'thread_key' => $tid, 'graph_mailbox' => $box, 'test' => true];
        if ($preset !== null) {
            $msg['preset_labels'] = $preset;
        }
        $res = flow_inkorg_ingest($msg);
        $auto = flow_auto_on_message((string) $res['id'], true);
        return ['ok' => true, 'thread' => $tid, 'mall' => $mall === 'kopt' ? 'A' : ($mall === 'eget' ? 'B' : ''), 'labels' => flow_inkorg_get((string) $res['id'])['labels'] ?? [], 'auto' => $auto, 'meta' => flow_inkorg_thread_meta($tid)];
    } finally {
        unset($GLOBALS['_FLOW_AUTO_SOL_MALL'], $GLOBALS['_FLOW_AUTO_DELIVER_TO'], $GLOBALS['_FLOW_AUTO_SELFTEST'], $GLOBALS['_FLOW_AUTO_SELFTEST_FROM']);
    }
}

// ---------- Köpta leads: kunduppgifter, tilldelning och påminnelse (Sam/Einstein 2026-10-15) ----------
