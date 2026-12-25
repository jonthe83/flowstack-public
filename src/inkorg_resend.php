<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

/**
 * Omsändning och tilldelning.
 * Kedjan för en offert hinner inte inom nginx 60s: grok-4.7 medium väntar upp till 20s,
 * Graph väntar 25s per anrop, och flow_gp_send läser Skickat upp till fyra gånger
 * med 1,5s paus. Därför svarar resend direkt.
 */

function flow_resend_profile_add(string $stage, int $ms): void
{
    if (empty($GLOBALS['_FLOW_RESEND_PROFILE_ON'])) {
        return;
    }
    if (!in_array($stage, ['pdf', 'grok', 'graph'], true)) {
        return;
    }
    $bag = is_array($GLOBALS['_FLOW_RESEND_PROFILE'] ?? null) ? $GLOBALS['_FLOW_RESEND_PROFILE'] : [];
    $bag[$stage] = (int) ($bag[$stage] ?? 0) + max(0, $ms);
    $GLOBALS['_FLOW_RESEND_PROFILE'] = $bag;
}

/** @return array<string, mixed> */
function flow_inkorg_resend_chain(): array
{
    return [
        'pdf' => ['budget_ms' => 50, 'note' => 'läser färdig PDF'],
        'grok' => ['budget_ms' => 20000, 'model' => 'grok-4.7', 'reasoning_effort' => 'medium', 'note' => 'kort svar innan utskick'],
        'graph' => ['budget_ms' => 25000, 'polls' => 4, 'sleep_ms' => 1500, 'note' => 'sendMail och upp till fyra uppslag i Skickat'],
        'nginx_ms' => 60000,
        'slow_reason' => 'Ett enda utskick hinner inte inom 60s. Grok väntar upp till 20s. Graph väntar 25s, och personens brevlåda läser Skickat fyra gånger efteråt. Nginx bryter innan svaret hinner ut.',
    ];
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_inkorg_resend_safe(array $row): array
{
    $out = [];
    foreach ($row as $key => $value) {
        if (is_array($value)) {
            $out[$key] = flow_inkorg_resend_safe($value);
            continue;
        }
        if (is_string($value) && str_contains($value, '@')) {
            continue;
        }
        $out[$key] = $value;
    }

    return $out;
}

function flow_inkorg_resend_pdo(): ?PDO
{
    return function_exists('flow_inkorg_learn_pdo') ? flow_inkorg_learn_pdo() : null;
}

function flow_inkorg_resend_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('inkorg_resend_ensure');
    if (isset($done[$pdo]) || (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo))) {
        return;
    }
    InboxRestRepository::createResend($pdo);
    $done[$pdo] = true;
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_inkorg_resend_job_row(array $row): array
{
    $profile = json_decode((string) ($row['profile'] ?? ''), true);
    $chain = json_decode((string) ($row['chain'] ?? ''), true);

    return [
        'id' => (string) ($row['id'] ?? ''),
        'thread_id' => (string) ($row['thread_id'] ?? ''),
        'message_id' => (string) ($row['message_id'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'started_at' => (string) ($row['started_at'] ?? ''),
        'finished_at' => (string) ($row['finished_at'] ?? ''),
        'sent' => (int) ($row['sent'] ?? 0),
        'action' => (string) ($row['action'] ?? ''),
        'sender' => (string) ($row['sender'] ?? ''),
        'template' => (string) ($row['template'] ?? ''),
        'recipient' => (string) ($row['recipient'] ?? 'no'),
        'profile' => is_array($profile) ? $profile : [],
        'chain' => is_array($chain) ? $chain : [],
        'error' => (string) ($row['error'] ?? ''),
        'dry' => (int) ($row['dry'] ?? 0) === 1 ? 1 : 0,
    ];
}

function flow_inkorg_resend_reason(string $why): string
{
    $why = trim(preg_replace('/\s+/u', ' ', $why) ?? $why);
    if ($why === '') {
        return '';
    }
    if (str_contains($why, '@')) {
        return 'orsak utan adress';
    }

    return mb_substr($why, 0, 240);
}

function flow_inkorg_resend_sapi(): string
{
    $over = $GLOBALS['_FLOW_RESEND_SAPI'] ?? '';

    return is_string($over) && $over !== '' ? $over : PHP_SAPI;
}

/**
 * Känd offert på meddelandet eller i texten.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_inkorg_resend_offer(array $thread, array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $raw = (string) ($labels['offer'] ?? '');
    if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($raw)) {
        return $raw;
    }
    $inferred = function_exists('flow_lead_infer_offer') ? (string) flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? [])) : '';
    if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($inferred)) {
        return $inferred;
    }

    return '';
}

/**
 * Bekräftad omsändning ska nå offertvägen även när typetiketten inte längre är Ny lead.
 * close_quoted före det avbrottet är Graph-steget som inte skickar något.
 * Skräp lämnas.
 */
function flow_inkorg_resend_prepare_lead(array $thread, string $mid): void
{
    if ($mid === '' || !function_exists('flow_inkorg_get') || !function_exists('flow_inkorg_klassning_stamp')) {
        return;
    }
    $msg = flow_inkorg_get($mid);
    if (!is_array($msg)) {
        return;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');
    $intent = (string) ($labels['intent'] ?? '');
    if ($type === 'Skräp' || $intent === 'skrap') {
        return;
    }
    $offer = flow_inkorg_resend_offer($thread, $msg);
    if ($offer === '') {
        return;
    }
    if ($type === 'Ny lead' && function_exists('flow_auto_offer_is') && flow_auto_offer_is((string) ($labels['offer'] ?? ''))) {
        return;
    }
    flow_inkorg_klassning_stamp($mid, 'Ny lead', 'kop', $offer, true);
}

function flow_inkorg_message_is_weply(array $msg): bool
{
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    $platform = function_exists('flow_lead_platform') ? flow_lead_platform($from) : '';

    return in_array($platform, ['weply.se', 'weply.dk'], true);
}

function flow_inkorg_weply_branch_place(array $thread, array $msg): bool
{
    if (function_exists('flow_inkorg_thread_company') && flow_inkorg_thread_company($thread) === 'branch') {
        return true;
    }
    $place = function_exists('flow_inkorg_lead_place_text') ? flow_inkorg_lead_place_text($thread, $msg) : '';
    if ($place !== '' && function_exists('flow_inkorg_skane_text') && flow_inkorg_skane_text($place)) {
        return true;
    }

    return $place !== '' && function_exists('flow_inkorg_place_is_branch') && flow_inkorg_place_is_branch($place);
}

function flow_inkorg_weply_branch_offer(array $thread, array $msg): string
{
    if (!flow_inkorg_message_is_weply($msg) || !flow_inkorg_weply_branch_place($thread, $msg)) {
        return '';
    }
    $known = ['batteri', 'laddbox', 'sol', 'sol+batteri'];
    if (function_exists('flow_inkorg_form_quote_offer')) {
        $form = flow_inkorg_form_quote_offer($msg);
        if (in_array($form, $known, true)) {
            return $form === 'sol+batteri' ? 'sol' : $form;
        }
    }
    if (function_exists('flow_inkorg_purchase_offer_detail')) {
        $detail = (string) (flow_inkorg_purchase_offer_detail($msg)['offer'] ?? '');
        if (in_array($detail, $known, true)) {
            return $detail === 'sol+batteri' ? 'sol' : $detail;
        }
    }
    $labeled = function_exists('flow_lead_offer') ? flow_lead_offer((array) ($msg['labels'] ?? []), (array) ($thread['tags'] ?? [])) : '';
    if (in_array($labeled, $known, true)) {
        return $labeled === 'sol+batteri' ? 'sol' : $labeled;
    }
    $inferred = function_exists('flow_lead_infer_offer') ? flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? [])) : '';
    if (in_array($inferred, $known, true)) {
        return $inferred === 'sol+batteri' ? 'sol' : $inferred;
    }

    return '';
}

/** kim = batteri eller laddbox. sol = lämnas. Tomt = inte Filial-Weply. */
function flow_inkorg_weply_branch_class(array $thread, array $msg): string
{
    $offer = flow_inkorg_weply_branch_offer($thread, $msg);
    if (in_array($offer, ['batteri', 'laddbox'], true)) {
        return 'kim';
    }
    if ($offer === 'sol') {
        return 'sol';
    }

    return '';
}

function flow_inkorg_weply_branch_claim(string $tid, string $offer, string $mid): void
{
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $kim = function_exists('flow_gp_catalog_person_name') ? flow_gp_catalog_person_name('branch_contact_person') : '';
    flow_inkorg_thread_write($tid, static function (array $t) use ($kim): array {
        $t['branch_hs_kim'] = true;
        $t['brand'] = 'branch';
        $t['assignee'] = $kim;
        unset($t['no_auto']);
        $t['updated_at'] = date('c');

        return $t;
    });
    if ($mid !== '' && in_array($offer, ['batteri', 'laddbox'], true) && function_exists('flow_inkorg_klassning_stamp')) {
        flow_inkorg_klassning_stamp($mid, 'Ny lead', 'kop', $offer, true);
    }
}

/** @return array{class: string, thread: array<string, mixed>, msg: array<string, mixed>} */
function flow_inkorg_weply_branch_prepare(array $thread, array $msg): array
{
    $class = flow_inkorg_weply_branch_class($thread, $msg);
    if ($class === 'sol' && function_exists('flow_inkorg_thread_write')) {
        $tid = (string) ($thread['id'] ?? '');
        if ($tid !== '') {
            // Tilldelning från ansvarsmatrisens owner-roll (sol, Filial). Tom cell: ingen tilldelning.
            $solPerson = function_exists('flow_lead_owner') ? flow_lead_owner('sol', 'branch')[0] : '';
            flow_inkorg_thread_write($tid, static function (array $t) use ($solPerson): array {
                $t['brand'] = 'branch';
                if ($solPerson !== '') {
                    $t['assignee'] = $solPerson;
                }
                unset($t['branch_hs_kim']);
                $t['updated_at'] = date('c');

                return $t;
            });
            if (function_exists('flow_auto_thread_by_id')) {
                $fresh = flow_auto_thread_by_id($tid);
                if (is_array($fresh)) {
                    $thread = $fresh;
                }
            }
        }
    }
    if ($class === 'kim') {
        $offer = flow_inkorg_weply_branch_offer($thread, $msg);
        flow_inkorg_weply_branch_claim((string) ($thread['id'] ?? ''), $offer, (string) ($msg['id'] ?? ''));
        $tid = (string) ($thread['id'] ?? '');
        if ($tid !== '' && function_exists('flow_auto_thread_by_id')) {
            $fresh = flow_auto_thread_by_id($tid);
            if (is_array($fresh)) {
                $thread = $fresh;
            }
        }
        $mid = (string) ($msg['id'] ?? '');
        if ($mid !== '' && function_exists('flow_inkorg_get')) {
            $freshMsg = flow_inkorg_get($mid);
            if (is_array($freshMsg)) {
                $msg = $freshMsg;
            }
        }
    }

    return ['class' => $class, 'thread' => $thread, 'msg' => $msg];
}

/** @return array{sender: string, template: string, recipient: string} */
function flow_inkorg_resend_preview(array $thread): array
{
    $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    if ($msg === [] && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
        $msg = $thread['messages'][0];
    }
    $party = flow_inkorg_resend_party($thread);
    $company = (string) ($party['company'] ?? flow_company_fallback());
    $offer = '';
    $labels = (array) ($msg['labels'] ?? []);
    $raw = (string) ($labels['offer'] ?? '');
    if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($raw)) {
        $offer = $raw;
    } elseif (function_exists('flow_lead_infer_offer')) {
        $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    }
    $mail = function_exists('flow_auto_offer_mail') ? flow_auto_offer_mail($offer) : $offer;
    if (!in_array($mail, ['batteri', 'laddbox', 'sol'], true)) {
        $mail = '';
    }
    $variant = '';
    if ($mail === 'sol' && $company === 'hq' && function_exists('flow_auto_sol_variant')) {
        $variant = flow_auto_sol_variant($msg);
    }
    $template = '';
    if ($mail !== '' && function_exists('flow_notiser_quote_notice_id')) {
        $template = flow_notiser_quote_notice_id($mail, $company, $variant, $variant === 'kopt' || $variant === 'eget');
    }
    $sender = (string) ($party['sender'] ?? '');
    if ($sender === '' && $mail !== '' && function_exists('flow_auto_from_name')) {
        $sender = flow_auto_from_name($mail, $company);
    }
    $email = '';
    if (function_exists('flow_lead_customer')) {
        $email = trim((string) (flow_lead_customer($msg)['email'] ?? ''));
    }
    if ($email === '') {
        $from = trim((string) ($msg['from'] ?? ''));
        $platform = function_exists('flow_lead_platform') ? flow_lead_platform($from) : '';
        if ($platform === '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $email = $from;
        }
    }
    $present = filter_var($email, FILTER_VALIDATE_EMAIL) ? 'yes' : 'no';

    return flow_inkorg_resend_safe([
        'sender' => $sender,
        'template' => $template,
        'recipient' => $present,
    ]);
}

/**
 * «utanför Filial» när omskicket skulle gå från ett Filial-kontor och kundens adress ligger utanför området.
 * Det riktiga jobbet stoppar samma adress som «behöver granskas» (flow_address_extract_hit), så torrkörningen visar hålls.
 *
 * @param array<string, mixed> $thread
 */
function flow_inkorg_resend_outside_hold(array $thread): string
{
    if ((string) (flow_inkorg_resend_party($thread)['company'] ?? '') !== 'branch' || !function_exists('flow_lead_customer')) {
        return '';
    }
    $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    $parsed = flow_kontakt_parse_address((string) (flow_lead_customer($msg)['address'] ?? ''));
    $outside = flow_address_city_kind('branch', (string) $parsed['city']) === 'outside'
        || flow_address_postal_kind('branch', (string) $parsed['postal']) === 'outside';

    return $outside ? 'utanför Filial' : '';
}

/**
 * Kontor och avsändarnamn från trådens nuvarande person.
 * Utan person gäller mejlboxen och produktens vanliga namn.
 *
 * @param array<string, mixed> $thread
 * @return array{assignee: string, company: string, sender: string}
 */
function flow_inkorg_resend_party(array $thread): array
{
    $assignee = trim((string) ($thread['assignee'] ?? ''));
    $name = '';
    $company = '';
    if ($assignee !== '' && function_exists('flow_people')) {
        foreach (flow_people() as $person) {
            if (!is_array($person) || (string) ($person['id'] ?? '') !== $assignee) {
                continue;
            }
            $office = (string) ($person['company'] ?? '');
            if (in_array($office, flow_company_scan_ids(), true)) {
                $company = $office;
                $name = trim((string) ($person['name'] ?? ''));
            }
            break;
        }
    }
    if (!in_array($company, flow_company_scan_ids(), true)) {
        $company = flow_company_pick(function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '');
    }
    $sender = '';
    if ($name !== '') {
        $sender = $name . ', ' . flow_company_name($company);
    }

    return ['assignee' => $assignee, 'company' => $company, 'sender' => $sender];
}

/** @param array<string, mixed> $thread */
function flow_inkorg_resend_align_office(array $thread): void
{
    $party = flow_inkorg_resend_party($thread);
    $tid = (string) ($thread['id'] ?? '');
    if ($tid === '' || $party['sender'] === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $company = $party['company'];
    $assignee = $party['assignee'];
    $kim = function_exists('flow_gp_catalog_person_name') ? flow_gp_catalog_person_name('branch_contact_person') : '';
    flow_inkorg_thread_write($tid, static function (array $t) use ($company, $assignee, $kim): array {
        $t['brand'] = $company;
        $t['assignee'] = $assignee;
        if ($company === 'branch' && $kim !== '' && $assignee === $kim) {
            $t['branch_hs_kim'] = true;
            unset($t['no_auto']);
        }
        if ($company !== 'branch') {
            unset($t['branch_hs_kim']);
        }
        $t['updated_at'] = date('c');

        return $t;
    });
}

/**
 * Rader från tråden (utgående offert-PDF) saknar kind och räknas. Omatchade loggrader har kind och måste vara offert utan fel.
 *
 * @param list<mixed> $rows
 */
function flow_inkorg_resend_sent_log_hit(array $rows, string $tid): bool
{
    foreach ($rows as $row) {
        if (!is_array($row) || (string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        if (!array_key_exists('kind', $row) || flow_inkorg_resend_row_is_sent_quote($row)) {
            return true;
        }
    }

    return false;
}

/**
 * Verkligt utskick: sent_log, quote_sent_diag och Outlook Skickat.
 * missed_resend_at räknas inte.
 *
 * @param array<string, mixed> $thread
 * @return array{sent_log: string, quote_sent_diag: string, outlook_sent: string, any: string}
 */
function flow_inkorg_resend_evidence(array $thread): array
{
    $tid = (string) ($thread['id'] ?? '');
    $log = 'no';
    $diag = 'no';
    $outlook = 'no';
    if ($tid !== '' && function_exists('flow_inbox_sent_log')) {
        try {
            $rows = flow_inbox_sent_log([]);
            if (flow_inkorg_resend_sent_log_hit((array) ($rows['rows'] ?? []), $tid)) {
                $log = 'yes';
            }
        } catch (Throwable $e) {
            unset($e);
        }
    }
    if ($tid !== '' && function_exists('flow_auto_quote_sent_diag')) {
        try {
            $sources = flow_auto_quote_sent_diag(['thread_id' => $tid]);
            foreach ((array) ($sources['sources'] ?? []) as $name => $row) {
                if (!is_array($row) || empty($row['hit'])) {
                    continue;
                }
                $diag = 'yes';
                if ($name === 'graph_search' || $name === 'graph_scan') {
                    $outlook = 'yes';
                }
            }
        } catch (Throwable $e) {
            unset($e);
        }
    }

    return [
        'sent_log' => $log,
        'quote_sent_diag' => $diag,
        'outlook_sent' => $outlook,
        'any' => ($log === 'yes' || $diag === 'yes' || $outlook === 'yes') ? 'yes' : 'no',
    ];
}

function flow_inkorg_resend_inflight(string $tid): string
{
    if ($tid === '') {
        return '';
    }
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO) {
        return '';
    }
    flow_inkorg_resend_ensure($pdo);

    return InboxRestRepository::resendInflight($pdo, $tid);
}

/** @param array<string, mixed> $in @return array<string, mixed> */
function flow_inkorg_resend_missed_body(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0, 'sent' => 0, 'would_send' => false, 'leads' => []];
    }
    $ids = $in['ids'] ?? $in['thread_ids'] ?? null;
    if (!is_array($ids) || $ids === []) {
        $one = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
        $ids = $one !== '' ? [$one] : flow_inkorg_missed_sunday_ids();
    }
    $rows = [];
    $left = [];
    $queued = null;
    $seen = 0;
    $GLOBALS['_FLOW_QUOTE_CHAIN_BATCH'] = [];
    foreach ($ids as $raw) {
        $id = trim((string) $raw);
        if ($id === '') {
            continue;
        }
        $seen++;
        $thread = flow_inkorg_resend_thread($id);
        if (!is_array($thread)) {
            $rows[] = ['id' => $id, 'found' => 0, 'quoted' => 0, 'reminder_id' => 0, 'action' => 'missing', 'sent' => 0, 'sender' => '', 'template' => '', 'recipient' => 'no'];
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $preview = flow_inkorg_resend_preview($thread);
        $quoted = flow_inkorg_lead_backfill_quoted($thread) ? 1 : 0;
        $rid = function_exists('flow_quote_chain_leads_reminder_id') ? (int) flow_quote_chain_leads_reminder_id($thread) : 0;
        if ($rid < 1 && function_exists('flow_inkorg_thread_list_reminder_for')) {
            $rid = (int) flow_inkorg_thread_list_reminder_for($thread);
        }
        $leadMsg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
        $blocked = function_exists('flow_quote_chain_duplicate_block') && flow_quote_chain_duplicate_block($thread, $leadMsg);
        if ($blocked) {
            $rows[] = [
                'id' => $tid,
                'found' => 1,
                'quoted' => $quoted,
                'reminder_id' => $rid,
                'action' => 'blocked_duplicate',
                'sent' => 0,
                'backfilled' => (int) ($thread['backfilled'] ?? 0) === 1 ? 1 : 0,
            ] + $preview;
            continue;
        }
        if (!$dry && $queued !== null) {
            $left[] = $id;
            continue;
        }
        $evidence = flow_inkorg_resend_evidence($thread);
        $already = ($evidence['any'] ?? 'no') === 'yes';
        if ($dry || $already) {
            $hold = $already ? '' : flow_inkorg_resend_outside_hold($thread);
            if ($dry && !$already && $hold === '' && function_exists('flow_quote_chain_batch_claim')) {
                flow_quote_chain_batch_claim($thread);
            }
            $row = [
                'id' => $tid,
                'found' => 1,
                'quoted' => $quoted,
                'reminder_id' => $rid,
                'action' => $already ? 'already' : ($hold !== '' ? 'hold' : 'would'),
                'sent' => 0,
                'backfilled' => (int) ($thread['backfilled'] ?? 0) === 1 ? 1 : 0,
                'evidence' => $evidence,
            ] + $preview;
            if ($hold !== '') {
                $row['sender'] = '';
                $row['template'] = '';
                $row['why'] = $hold;
            }
            $rows[] = $row;
            continue;
        }
        if (function_exists('flow_quote_chain_batch_claim')) {
            flow_quote_chain_batch_claim($thread);
        }
        $job = flow_inkorg_resend_enqueue($thread);
        $rows[] = [
            'id' => $tid,
            'found' => 1,
            'quoted' => $quoted,
            'reminder_id' => $rid,
            'action' => (string) ($job['action'] ?? 'queued'),
            'sent' => 0,
            'job' => (string) ($job['job'] ?? ''),
        ] + $preview;
        $queued = $job;
    }
    unset($GLOBALS['_FLOW_QUOTE_CHAIN_BATCH']);
    if ($dry) {
        return flow_inkorg_resend_safe([
            'ok' => true,
            'dry' => 1,
            'sent' => 0,
            'would_send' => false,
            'count' => count($rows),
            'leads' => $rows,
            'chain' => flow_inkorg_resend_chain(),
        ]);
    }

    return flow_inkorg_resend_safe([
        'ok' => true,
        'dry' => 0,
        'sent' => 0,
        'would_send' => false,
        'queued' => ($queued['action'] ?? '') === 'queued' ? 1 : 0,
        'background' => ($queued['action'] ?? '') === 'queued' ? 1 : 0,
        'job' => (string) ($queued['job'] ?? ''),
        'status' => (string) ($queued['action'] ?? ($seen === 0 ? 'missing' : 'already')),
        'count' => count($rows),
        'left' => $left,
        'leads' => $rows,
    ]);
}

/** @param array<string, mixed> $thread @return array{action: string, job: string} */
function flow_inkorg_resend_enqueue(array $thread): array
{
    $tid = (string) ($thread['id'] ?? '');
    if ((flow_inkorg_resend_evidence($thread)['any'] ?? 'no') === 'yes') {
        return ['action' => 'already', 'job' => ''];
    }
    $inflight = flow_inkorg_resend_inflight($tid);
    if ($inflight !== '') {
        return ['action' => 'queued', 'job' => $inflight];
    }
    $jobId = 'rj' . bin2hex(random_bytes(8));
    $claimed = false;
    $at = '';
    flow_inkorg_thread_write($tid, static function (array $t) use (&$claimed, &$at, $jobId): array {
        $at = date('c');
        $t['missed_resend_at'] = $at;
        $t['resend_job'] = $jobId;
        $claimed = true;

        return $t;
    });
    if (!$claimed) {
        return ['action' => 'error', 'job' => ''];
    }
    $first = (array) ($thread['first'] ?? []);
    $mid = (string) ($first['id'] ?? '');
    if ($mid === '' && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
        $mid = (string) ($thread['messages'][0]['id'] ?? '');
    }
    $preview = flow_inkorg_resend_preview($thread);
    $job = [
        'id' => $jobId,
        'thread_id' => $tid,
        'message_id' => $mid,
        'status' => 'queued',
        'created_at' => $at,
        'started_at' => '',
        'finished_at' => '',
        'sent' => 0,
        'action' => 'queued',
        'sender' => (string) ($preview['sender'] ?? ''),
        'template' => (string) ($preview['template'] ?? ''),
        'recipient' => (string) ($preview['recipient'] ?? 'no'),
        'profile' => [],
        'chain' => flow_inkorg_resend_chain(),
    ];
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO) {
        return ['action' => 'error', 'job' => ''];
    }
    flow_inkorg_resend_ensure($pdo);
    $profile = json_encode($job['profile'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $chain = json_encode($job['chain'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    InboxRestRepository::resendInsert($pdo, [
        $jobId,
        $tid,
        $mid,
        'queued',
        $at,
        '',
        '',
        0,
        'queued',
        (string) $job['sender'],
        (string) $job['template'],
        (string) $job['recipient'],
        is_string($profile) ? $profile : '[]',
        is_string($chain) ? $chain : '{}',
        '',
        0,
    ]);

    return ['action' => 'queued', 'job' => $jobId];
}

function flow_inkorg_resend_after_response(string $jobId): void
{
    $sapi = flow_inkorg_resend_sapi();
    if ($jobId === '' || $sapi === 'cli' || $sapi === 'phpdbg') {
        return;
    }
    ignore_user_abort(true);
    @set_time_limit(180);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @ob_flush();
        flush();
    }
    flow_inkorg_resend_work($jobId);
}

/**
 * Webbens manuella utskick får 180 s. Från ticken (_FLOW_TICK) höjs ingenting: Loopia dödar PHP vid 17–25 s,
 * och tickens egen tidsgräns (flow_tick_one / flow_tick_request_php_seconds) gäller (KOM-75, #741).
 */
function flow_inkorg_resend_time_limit(): void
{
    ignore_user_abort(true);
    if (empty($GLOBALS['_FLOW_TICK'])) {
        @set_time_limit(180);
    }
}

/** Så länge får ett `running`-utskick ha gått innan det anses avbrutet. Webbens utskick har 180 s, därav marginalen. */
const FLOW_RESEND_STALE_SEC = 300;
/**
 * Minsta tid kvar för att ticken ska börja på ett utskick. resend_work har inget eget tak (PDF, xAI, Graph och Help
 * Scout i rad) och går inte att bevisa kortare; ticken tar därför bara ett utskick när nästan hela budgeten är kvar.
 * Dör processen ändå avslutar shutdown-vakten jobbet som `failed`, och flow_inkorg_resend_fail_stale tar resten.
 */
const FLOW_RESEND_TICK_MIN_SEC = 8.0;

/** `running` äldre än FLOW_RESEND_STALE_SEC blir `failed` (aldrig `queued`: dubbelsändning är värre än ett uteblivet utskick). */
/** Städar hängande running utan att starta något utskick. Ticken anropar den före min-tidskontrollen. */
function flow_inkorg_resend_sweep(): int
{
    try {
        $pdo = flow_inkorg_resend_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        flow_inkorg_resend_ensure($pdo);

        return flow_inkorg_resend_fail_stale($pdo);
    } catch (Throwable) {
        return 0;
    }
}

function flow_inkorg_resend_fail_stale(PDO $pdo): int
{
    try {
        return InboxRestRepository::resendFailStale($pdo, date('c', time() - FLOW_RESEND_STALE_SEC), date('c'), 'avbröts, kan ha skickats');
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Ett köat utskick per anrop. Från ticken ges $deadline: med mindre än FLOW_RESEND_TICK_MIN_SEC kvar lämnas jobbet
 * till nästa tick (det ligger kvar köat). Hängande `running`-rader städas först; en `running`-rad tas aldrig om.
 */
function flow_inkorg_resend_drain_queued(?float $deadline = null): int
{
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    flow_inkorg_resend_ensure($pdo);
    flow_inkorg_resend_fail_stale($pdo);
    if ($deadline !== null && $deadline - microtime(true) < FLOW_RESEND_TICK_MIN_SEC) {
        return 0;
    }
    $next = InboxRestRepository::resendNextQueued($pdo);
    if ($next === '') {
        return 0;
    }
    flow_inkorg_resend_time_limit();
    $done = flow_inkorg_resend_work($next);

    return (string) ($done['status'] ?? '') === 'running' ? 0 : 1;
}

/** Dör processen mitt i ett utskick från ticken (fatal, tidsgräns) blir jobbet `failed`, inte kvar som `running`. */
function flow_inkorg_resend_guard_register(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    register_shutdown_function(static function (): void {
        $open = $GLOBALS['_FLOW_RESEND_OPEN'] ?? [];
        $pdo = is_array($open) && $open !== [] ? flow_inkorg_resend_pdo() : null;
        if (!$pdo instanceof PDO) {
            return;
        }
        foreach ($open as $jobId => $tenantId) {
            try {
                $finish = static fn () => InboxRestRepository::resendFinish($pdo, ['failed', 'error', 0, date('c'), '{}', 'avbröts, kan ha skickats', (string) $jobId]);
                if ((int) $tenantId !== flow_tenant_param() && function_exists('flow_tenant_enter')) {
                    flow_tenant_enter((int) $tenantId, $finish);
                } else {
                    $finish();
                }
            } catch (Throwable) {
            }
        }
    });
}

/** @return array<string, mixed> */
function flow_inkorg_resend_work(string $jobId): array
{
    $jobId = trim($jobId);
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO || $jobId === '') {
        return flow_inkorg_resend_status(['job' => $jobId]);
    }
    flow_inkorg_resend_ensure($pdo);
    if (InboxRestRepository::resendClaim($pdo, date('c'), $jobId) !== 1) {
        return flow_inkorg_resend_status(['job' => $jobId]);
    }
    $GLOBALS['_FLOW_RESEND_OPEN'][$jobId] = flow_tenant_param(); // kunden jobbet hör till (shutdown kan ske i annan kund)
    if (!empty($GLOBALS['_FLOW_TICK'])) {
        flow_inkorg_resend_guard_register();
    }
    $job = flow_inkorg_resend_job_get($jobId);
    $threadNow = flow_inkorg_resend_thread((string) ($job['thread_id'] ?? ''));
    if (is_array($threadNow) && (flow_inkorg_resend_evidence($threadNow)['any'] ?? 'no') === 'yes') {
        flow_inkorg_resend_finish($pdo, $jobId, 'done', 'already', 0, [], 'redan skickad');

        return flow_inkorg_resend_status(['job' => $jobId]);
    }
    $party = is_array($threadNow) ? flow_inkorg_resend_party($threadNow) : ['company' => '', 'assignee' => '', 'sender' => ''];
    if (is_array($threadNow)) {
        flow_inkorg_resend_align_office($threadNow);
    }
    $hadOffice = array_key_exists('_FLOW_RESEND_OFFICE', $GLOBALS);
    $kim = function_exists('flow_gp_catalog_person_name') ? flow_gp_catalog_person_name('branch_contact_person') : '';
    $hadKim = array_key_exists('_FLOW_RESEND_KIM', $GLOBALS);
    $oldOffice = $GLOBALS['_FLOW_RESEND_OFFICE'] ?? null;
    $oldKim = $GLOBALS['_FLOW_RESEND_KIM'] ?? null;
    if ((string) ($party['sender'] ?? '') !== '') {
        $GLOBALS['_FLOW_RESEND_OFFICE'] = (string) $party['company'];
        $GLOBALS['_FLOW_RESEND_KIM'] = (string) $party['company'] === 'branch' && $kim !== '' && (string) $party['assignee'] === $kim;
    }
    flow_inkorg_resend_time_limit();
    $mid = (string) ($job['message_id'] ?? '');
    if (is_array($threadNow)) {
        flow_inkorg_resend_prepare_lead($threadNow, $mid);
    }
    $GLOBALS['_FLOW_RESEND_PROFILE_ON'] = true;
    $GLOBALS['_FLOW_RESEND_PROFILE'] = [];
    if (is_array($GLOBALS['_FLOW_RESEND_PROFILE_INJECT'] ?? null)) {
        foreach ($GLOBALS['_FLOW_RESEND_PROFILE_INJECT'] as $stage => $ms) {
            if (is_string($stage) && is_numeric($ms)) {
                flow_resend_profile_add($stage, (int) $ms);
            }
        }
    }
    $res = ['action' => 'error', 'sent' => 0];
    try {
        if ($mid !== '' && function_exists('flow_auto_on_message')) {
            $res = flow_auto_on_message($mid, true);
        }
    } catch (Throwable $e) {
        unset($e);
        $res = ['action' => 'error', 'sent' => 0, 'why' => 'utskicket avbröts'];
    } finally {
        if ($hadOffice) {
            $GLOBALS['_FLOW_RESEND_OFFICE'] = $oldOffice;
        } else {
            unset($GLOBALS['_FLOW_RESEND_OFFICE']);
        }
        if ($hadKim) {
            $GLOBALS['_FLOW_RESEND_KIM'] = $oldKim;
        } else {
            unset($GLOBALS['_FLOW_RESEND_KIM']);
        }
    }
    $profile = is_array($GLOBALS['_FLOW_RESEND_PROFILE'] ?? null) ? $GLOBALS['_FLOW_RESEND_PROFILE'] : [];
    unset($GLOBALS['_FLOW_RESEND_PROFILE_ON'], $GLOBALS['_FLOW_RESEND_PROFILE']);
    $slow = '';
    $slowMs = -1;
    foreach (['pdf', 'grok', 'graph'] as $stage) {
        $ms = (int) ($profile[$stage] ?? 0);
        if ($ms > $slowMs) {
            $slow = $stage;
            $slowMs = $ms;
        }
    }
    $profile['slow'] = $slow;
    $oneSent = ((string) ($res['action'] ?? '') === 'quoted' || (int) ($res['sent'] ?? 0) === 1) ? 1 : 0;
    $action = (string) ($res['action'] ?? 'error');
    $status = $action === 'error' ? 'failed' : ($oneSent === 1 ? 'sent' : 'done');
    $error = $oneSent === 1 ? '' : flow_inkorg_resend_reason((string) ($res['why'] ?? ''));
    if ($oneSent !== 1 && $error === '') {
        $error = $action === 'error' ? 'utskicket avbröts' : $action;
    }
    flow_inkorg_resend_finish($pdo, $jobId, $status, $action, $oneSent, $profile, $error);

    return flow_inkorg_resend_status(['job' => $jobId]);
}

/**
 * @param array<string, mixed> $profile
 */
function flow_inkorg_resend_finish(PDO $pdo, string $jobId, string $status, string $action, int $sent, array $profile, string $error): void
{
    unset($GLOBALS['_FLOW_RESEND_OPEN'][$jobId]);
    $error = flow_inkorg_resend_reason($error);
    $encoded = json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    InboxRestRepository::resendFinish($pdo, [$status, $action, $sent, date('c'), is_string($encoded) ? $encoded : '{}', $error, $jobId]);
    if (function_exists('flow_log_app_error')) {
        $line = $sent === 1
            ? 'resend ' . $jobId . ' sent'
            : 'resend ' . $jobId . ' ' . ($error !== '' ? $error : $action);
        flow_log_app_error('inkorg', $line, ['level' => 'info']);
    }
}

/** @return array<string, mixed> */
function flow_inkorg_resend_job_get(string $jobId): array
{
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO || $jobId === '') {
        return [];
    }
    flow_inkorg_resend_ensure($pdo);
    $row = InboxRestRepository::resendById($pdo, $jobId);

    return is_array($row) ? flow_inkorg_resend_job_row($row) : [];
}

/** @param array<string, mixed> $in @return array<string, mixed> */
function flow_inkorg_resend_status(array $in): array
{
    $jobId = trim((string) ($in['job'] ?? $in['job_id'] ?? ''));
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? $in['id'] ?? ''));
    $found = [];
    $pdo = flow_inkorg_resend_pdo();
    if ($pdo instanceof PDO) {
        flow_inkorg_resend_ensure($pdo);
        if ($jobId !== '') {
            $row = InboxRestRepository::resendById($pdo, $jobId);
            $found = is_array($row) ? flow_inkorg_resend_job_row($row) : [];
        }
        if ($found === [] && $tid !== '') {
            $row = InboxRestRepository::resendLatestByThread($pdo, $tid);
            $found = is_array($row) ? flow_inkorg_resend_job_row($row) : [];
        }
    }
    if ($found === []) {
        return ['ok' => false, 'error' => 'missing', 'sent' => 0, 'would_send' => false];
    }

    $status = (string) ($found['status'] ?? '');

    return flow_inkorg_resend_safe([
        'ok' => true,
        'dry' => (int) ($found['dry'] ?? 0) === 1 ? 1 : 0,
        'sent' => (int) ($found['sent'] ?? 0),
        'would_send' => false,
        'job' => (string) ($found['id'] ?? ''),
        'thread_id' => (string) ($found['thread_id'] ?? ''),
        'status' => $status,
        'action' => (string) ($found['action'] ?? ''),
        'error' => (string) ($found['error'] ?? ''),
        'consumed' => in_array($status, ['queued', 'running'], true) ? 0 : 1,
        'sender' => (string) ($found['sender'] ?? ''),
        'template' => (string) ($found['template'] ?? ''),
        'recipient' => (string) ($found['recipient'] ?? 'no'),
        'profile' => is_array($found['profile'] ?? null) ? $found['profile'] : [],
        'chain' => is_array($found['chain'] ?? null) ? $found['chain'] : flow_inkorg_resend_chain(),
    ]);
}

/**
 * Försök ett avslutat jobb igen. Samma id tas inte om.
 * Ett jobb som lämnat queued är förbrukat: work kräver status queued.
 * rjed31761b7048db00 skrev action och profile, alltså är det inte queued längre.
 * Nytt jobb bara när sent_log, quote_sent_diag och Outlook Skickat saknar offert
 * och inget annat jobb för tråden är queued eller running.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_resend_retry(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0, 'sent' => 0, 'would_send' => false];
    }
    $jobId = trim((string) ($in['job'] ?? $in['job_id'] ?? ''));
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? $in['id'] ?? ''));
    $job = $jobId !== '' ? flow_inkorg_resend_job_get($jobId) : [];
    if ($job === [] && $tid !== '') {
        $pdo = flow_inkorg_resend_pdo();
        if ($pdo instanceof PDO) {
            flow_inkorg_resend_ensure($pdo);
            $row = InboxRestRepository::resendLatestByThread($pdo, $tid);
            $job = is_array($row) ? flow_inkorg_resend_job_row($row) : [];
        }
    }
    if ($job === []) {
        return ['ok' => false, 'error' => 'missing', 'sent' => 0, 'would_send' => false];
    }
    $tid = (string) ($job['thread_id'] ?? $tid);
    $thread = flow_inkorg_resend_thread($tid);
    if (!is_array($thread)) {
        return ['ok' => false, 'error' => 'missing', 'sent' => 0, 'would_send' => false, 'job' => (string) ($job['id'] ?? '')];
    }
    $previous = (string) ($job['id'] ?? '');
    $previousStatus = (string) ($job['status'] ?? '');
    $consumed = in_array($previousStatus, ['queued', 'running'], true) ? 0 : 1;
    $evidence = flow_inkorg_resend_evidence($thread);
    $preview = flow_inkorg_resend_preview($thread);
    if (($evidence['any'] ?? 'no') === 'yes') {
        return flow_inkorg_resend_safe([
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'sent' => 0,
            'would_send' => false,
            'action' => 'already',
            'job' => $previous,
            'previous' => $previous,
            'status' => $previousStatus,
            'error' => 'redan skickad',
            'consumed' => $consumed,
            'evidence' => $evidence,
            'background' => 0,
        ] + $preview);
    }
    $inflight = flow_inkorg_resend_inflight($tid);
    if ($inflight !== '') {
        return flow_inkorg_resend_safe([
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'sent' => 0,
            'would_send' => false,
            'action' => 'queued',
            'job' => $inflight,
            'previous' => $previous,
            'status' => 'queued',
            'error' => '',
            'consumed' => 0,
            'evidence' => $evidence,
            'background' => 0,
        ] + $preview);
    }
    if ($dry) {
        return flow_inkorg_resend_safe([
            'ok' => true,
            'dry' => 1,
            'sent' => 0,
            'would_send' => false,
            'action' => 'would',
            'job' => '',
            'previous' => $previous,
            'status' => $previousStatus,
            'error' => (string) ($job['error'] ?? ''),
            'consumed' => $consumed,
            'evidence' => $evidence,
            'background' => 0,
        ] + $preview);
    }
    $enqueued = flow_inkorg_resend_enqueue($thread);
    $queued = (string) ($enqueued['action'] ?? '') === 'queued';

    return flow_inkorg_resend_safe([
        'ok' => true,
        'dry' => 0,
        'sent' => 0,
        'would_send' => false,
        'action' => (string) ($enqueued['action'] ?? 'error'),
        'job' => (string) ($enqueued['job'] ?? ''),
        'previous' => $previous,
        'status' => (string) ($enqueued['action'] ?? ''),
        'error' => '',
        'consumed' => $consumed,
        'evidence' => $evidence,
        'background' => $queued ? 1 : 0,
    ] + $preview);
}

function flow_inkorg_assignee_resolve(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '' || !function_exists('flow_inkorg_staff')) {
        return ['id' => '', 'name' => ''];
    }
    $staff = flow_inkorg_staff();
    if (isset($staff[$raw])) {
        return ['id' => $raw, 'name' => (string) $staff[$raw]];
    }
    $compact = preg_replace('/\s+/u', '', $raw) ?? $raw;
    if (isset($staff[$compact])) {
        return ['id' => $compact, 'name' => (string) $staff[$compact]];
    }
    foreach ($staff as $id => $name) {
        $nameCompact = preg_replace('/\s+/u', '', (string) $name) ?? (string) $name;
        if (strcasecmp((string) $name, $raw) === 0 || strcasecmp($nameCompact, $compact) === 0) {
            return ['id' => (string) $id, 'name' => (string) $name];
        }
    }

    return ['id' => '', 'name' => ''];
}

/** @return array<string, mixed> */
function flow_inkorg_set_assignee_undo_get(string $batch): array
{
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO || $batch === '') {
        return [];
    }
    flow_inkorg_resend_ensure($pdo);
    $row = InboxRestRepository::assigneeUndo($pdo, $batch);

    return is_array($row) ? $row : [];
}

/** @param array<string, mixed> $row */
function flow_inkorg_set_assignee_undo_put(array $row): void
{
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    flow_inkorg_resend_ensure($pdo);
    InboxRestRepository::assigneeUndoInsert($pdo, [
        (string) $row['batch'],
        (string) $row['thread_id'],
        (string) $row['thread_assignee'],
        (int) $row['reminder_id'],
        (string) $row['reminder_assignee'],
        (string) $row['reminder_person'],
        date('c'),
    ]);
    $ids = InboxRestRepository::assigneeBatches($pdo);
    $drop = array_slice(is_array($ids) ? $ids : [], 20);
    if ($drop !== []) {
        InboxRestRepository::assigneeForget($pdo, array_values($drop));
    }
}

/** @param array<string, mixed> $in @return array<string, mixed> */
function flow_inkorg_set_assignee(array $in): array
{
    $flags = ['sent' => 0, 'would_send' => false, 'deleted' => 0];
    if (!empty($in['undo'])) {
        return flow_inkorg_set_assignee_undo($in) + $flags;
    }
    $dry = flow_auto_send_quote_is_dry($in);
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'error' => 'thread_id saknas', 'dry' => $dry ? 1 : 0] + $flags;
    }
    $who = flow_inkorg_assignee_resolve((string) ($in['assignee'] ?? ''));
    if ($who['id'] === '') {
        return ['ok' => false, 'error' => 'okänd person', 'dry' => $dry ? 1 : 0] + $flags;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread)) {
        return ['ok' => false, 'error' => 'ärendet finns inte', 'dry' => $dry ? 1 : 0] + $flags;
    }
    $rid = 0;
    $rem = null;
    if (function_exists('flow_lead_find_reminder')) {
        $rem = flow_lead_find_reminder($tid, '');
        $rid = is_array($rem) ? (int) ($rem['id'] ?? 0) : 0;
    }
    $beforeThread = (string) ($thread['assignee'] ?? '');
    $beforeName = is_array($rem) ? (string) ($rem['assignee'] ?? '') : '';
    $beforePerson = is_array($rem) ? (string) ($rem['person'] ?? '') : '';
    if (!$dry && !in_array((string) ($in['confirm'] ?? ''), ['CONFIRM', 'CONFIRM'], true)) {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0] + $flags;
    }
    if ($dry) {
        return flow_inkorg_resend_safe([
            'ok' => true,
            'dry' => 1,
            'thread_id' => $tid,
            'assignee' => $who['name'],
            'assignee_id' => $who['id'],
            'reminder_id' => $rid,
            'written' => 0,
        ] + $flags);
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($who): array {
        $t['assignee'] = $who['id'];
        $t['updated_at'] = date('c');

        return $t;
    });
    if ($rid > 0 && function_exists('flow_store')) {
        flow_store()->saveReminder($rid, [
            'assignee' => $who['name'],
            'assignees' => [$who['name']],
            'person' => $who['id'],
        ]);
    }
    $batch = 'sa' . bin2hex(random_bytes(6));
    flow_inkorg_set_assignee_undo_put([
        'batch' => $batch,
        'thread_id' => $tid,
        'thread_assignee' => $beforeThread,
        'reminder_id' => $rid,
        'reminder_assignee' => $beforeName,
        'reminder_person' => $beforePerson,
    ]);

    return flow_inkorg_resend_safe([
        'ok' => true,
        'dry' => 0,
        'thread_id' => $tid,
        'assignee' => $who['name'],
        'assignee_id' => $who['id'],
        'reminder_id' => $rid,
        'undo' => $batch,
        'written' => 1,
    ] + $flags);
}

/** @param array<string, mixed> $in @return array<string, mixed> */
function flow_inkorg_set_assignee_undo(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $batch = trim((string) ($in['batch'] ?? ''));
    if ($batch === '') {
        return ['ok' => false, 'error' => 'batch saknas', 'dry' => $dry ? 1 : 0];
    }
    $hit = flow_inkorg_set_assignee_undo_get($batch);
    if ($hit === []) {
        return ['ok' => false, 'error' => 'batch saknas', 'dry' => $dry ? 1 : 0];
    }
    if ($dry) {
        return ['ok' => true, 'dry' => 1, 'batch' => $batch, 'thread_id' => (string) ($hit['thread_id'] ?? ''), 'written' => 0];
    }
    if ((string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0];
    }
    $tid = (string) ($hit['thread_id'] ?? '');
    $prev = (string) ($hit['thread_assignee'] ?? '');
    if ($tid !== '') {
        flow_inkorg_thread_write($tid, static function (array $t) use ($prev): array {
            $t['assignee'] = $prev;
            $t['updated_at'] = date('c');

            return $t;
        });
    }
    $rid = (int) ($hit['reminder_id'] ?? 0);
    if ($rid > 0 && function_exists('flow_store')) {
        $name = (string) ($hit['reminder_assignee'] ?? '');
        flow_store()->saveReminder($rid, [
            'assignee' => $name,
            'assignees' => $name !== '' ? [$name] : [],
            'person' => (string) ($hit['reminder_person'] ?? ''),
        ]);
    }

    return ['ok' => true, 'dry' => 0, 'batch' => $batch, 'thread_id' => $tid, 'written' => 1, 'sent' => 0, 'would_send' => false];
}
