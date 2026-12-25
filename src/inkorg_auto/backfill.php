<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, missade ärenden, bakfyllning av leads och omkontroll av väntande.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * inbox.file_missed. dry=1 är standard. Inget skickas till kund.
 * Öppen information som ligger i Inkorgen flyttas till mappen Information.
 * Öppet lead utan produkt i etiketten får Groks case-produkt. Saknad påminnelse skapas.
 * Testärenden stängs. Vanliga lead stängs bara när offertutskick är av.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_file_missed(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    $limit = max(0, (int) ($in['limit'] ?? 0));
    $only = trim((string) ($in['thread'] ?? ''));
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    $quoteOn = !empty($set['quote_enabled']);
    $rows = [];
    $changed = 0;
    // Tidsbudget och rotation (tick): deadline avbryter mellan trådar, after börjar efter den tråden. Utan dem som förut.
    $deadline = isset($in['deadline']) ? (float) $in['deadline'] : null;
    $after = trim((string) ($in['after'] ?? ''));
    $partial = 0;
    $last = '';
    if (!function_exists('flow_inkorg_threads')) {
        return ['ok' => false, 'error' => 'ingen inkorg', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'would_send' => false, 'rows' => [], 'changed' => 0];
    }
    if ($deadline !== null && microtime(true) >= $deadline) {
        return flow_inkorg_file_missed_partial_empty($dry);
    }
    $store = ($deadline !== null || $limit > 0) && function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        // Tick: en sida öppna ärenden i taget (rotation på id), aldrig helladdning av alla meddelanden och trådar.
        // page/page_stop: bara för test (sidstorlek, deterministiskt stopp mellan sidor).
        $page = max(1, (int) ($in['page'] ?? 20));
        $pageStop = is_callable($in['page_stop'] ?? null) ? $in['page_stop'] : null;
        $threads = (static function () use ($store, $after, $deadline, $page, $pageStop, &$partial): Generator {
            foreach ([[$after, ''], $after !== '' ? ['', $after] : null] as $range) {
                $cur = $range[0] ?? '';
                while (is_array($range)) {
                    if (($deadline !== null && microtime(true) >= $deadline) || ($pageStop !== null && $pageStop())) {
                        $partial = 1; // stoppad mellan sidor: tick måste behålla markören
                        return;
                    }
                    $ids = $store->openThreadIdsPage($cur, $page, $range[1]);
                    if ($ids === []) {
                        break;
                    }
                    $cur = $ids[count($ids) - 1];
                    yield from $store->openThreads($ids);
                }
            }
        })();
    } else {
        $threads = flow_inkorg_threads();
        if ($after !== '') {
            foreach ($threads as $i => $thread) {
                if (is_array($thread) && (string) ($thread['id'] ?? '') === $after) {
                    $threads = [...array_slice($threads, $i + 1), ...array_slice($threads, 0, $i + 1)];
                    break;
                }
            }
        }
    }
    foreach ($threads as $thread) {
        if ($limit > 0 && count($rows) >= $limit) {
            $partial = 1;
            break;
        }
        if ($deadline !== null && microtime(true) >= $deadline) {
            $partial = 1;
            break;
        }
        if (!is_array($thread) || !empty($thread['deleted'])) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        if ($tid === '' || ($only !== '' && $tid !== $only)) {
            continue;
        }
        $last = $tid;
        if ((string) ($thread['status'] ?? '') !== 'open') {
            continue;
        }
        $msg = [];
        if (is_array($thread['first'] ?? null)) {
            $msg = $thread['first'];
        }
        foreach ((array) ($thread['messages'] ?? []) as $one) {
            if (is_array($one) && $msg === []) {
                $msg = $one;
            }
        }
        if ($msg === []) {
            continue;
        }
        $subject = flow_inkorg_file_missed_subject((string) ($msg['subject'] ?? ''));
        $test = function_exists('flow_inkorg_msg_is_test_lead') && flow_inkorg_msg_is_test_lead($msg, $thread);
        if ($test) {
            $rows[] = flow_inkorg_file_missed_row($tid, $subject, 'test', 'testärende', 'closed_test');
            if (!$dry && function_exists('flow_inkorg_klassning_close')) {
                flow_inkorg_klassning_close($tid, 'test');
                $changed++;
            }
            continue;
        }
        $caseOffer = function_exists('flow_inkorg_lead_case_offer') ? flow_inkorg_lead_case_offer($msg) : '';
        $labels = (array) ($msg['labels'] ?? []);
        $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
        $have = (string) ($labels['offer'] ?? '');
        $haveOffer = in_array($have, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true);
        $leadish = $type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || $caseOffer !== '';
        if ($leadish) {
            $rem = function_exists('flow_lead_find_reminder') ? flow_lead_find_reminder($tid, '') : null;
            $hasRem = is_array($rem) || (int) ($thread['reminder_id'] ?? 0) > 0;
            $missingOffer = !$haveOffer && $caseOffer === '';
            $action = 'report';
            $why = $hasRem ? 'påminnelse finns' : 'saknar påminnelse';
            if ($missingOffer) {
                $why = 'saknar offertprodukt';
            }
            if (!$dry) {
                if ($caseOffer !== '' && !$haveOffer && function_exists('flow_inkorg_klassning_stamp')) {
                    flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Ny lead', 'kop', $caseOffer);
                    $labels['type'] = 'Ny lead';
                    $labels['intent'] = 'kop';
                    $labels['offer'] = $caseOffer;
                    $msg['labels'] = $labels;
                    $thread['first'] = $msg;
                    $action = 'offer';
                    $changed++;
                }
                if (!$hasRem && function_exists('flow_lead_process')) {
                    try {
                        $lead = flow_lead_process($thread, true);
                    } catch (Throwable) {
                        $lead = ['lead' => false];
                    }
                    $hasRem = (int) ($lead['reminder'] ?? 0) > 0 || (!empty($lead['lead']) && empty($lead['reminder_skipped']));
                    if ($hasRem) {
                        $action = 'reminder';
                        $changed++;
                    }
                }
                if (!$quoteOn && $hasRem && function_exists('flow_inkorg_klassning_kop_historik')) {
                    flow_inkorg_klassning_kop_historik($tid, 'kop-hallen');
                    $action = 'closed';
                    $changed++;
                } elseif ($quoteOn && !$hasRem) {
                    $why = 'offertutskick är på, ingen påminnelse skapades, inget skickades';
                } elseif ($quoteOn) {
                    $why = 'offertutskick är på men hooken skickar inte i efterhand';
                    $action = $action === 'report' ? 'held' : $action;
                }
            } else {
                $action = !$hasRem ? 'would_reminder' : ($quoteOn ? 'held' : 'would_close');
                if ($caseOffer !== '' && !$haveOffer) {
                    $action = 'would_offer';
                }
            }
            $rows[] = flow_inkorg_file_missed_row($tid, $subject, 'lead', $why, $action, $hasRem ? 0 : 1, $missingOffer ? 1 : 0);
            continue;
        }
        $face = function_exists('flow_inkorg_klassning_stored_message') ? flow_inkorg_klassning_stored_message($thread) : $msg;
        $quiet = function_exists('flow_inkorg_klassning_quiet_information') && flow_inkorg_klassning_quiet_information($face);
        $faceType = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) (($face['labels']['type'] ?? $labels['type'] ?? ''))) : (string) ($labels['type'] ?? '');
        $inInbox = function_exists('flow_inkorg_folder_thread') && flow_inkorg_folder_thread($thread, 'inkorg');
        if ($quiet && ($faceType !== 'Information' || $inInbox)) {
            $rows[] = flow_inkorg_file_missed_row($tid, $subject, 'information', $inInbox ? 'ligger i Inkorg' : 'saknar etiketten Information', $dry ? 'would_file' : 'filed');
            if (!$dry && function_exists('flow_inkorg_klassning_stamp')) {
                $mid = (string) ($face['id'] ?? $msg['id'] ?? '');
                flow_inkorg_klassning_stamp($mid, 'Information', 'information', '');
                $changed++;
            }
        }
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'changed' => $dry ? 0 : $changed,
        'rows' => $rows,
        'partial' => $partial,
        'last' => $last,
    ];
}

/** @return array<string,mixed> */
function flow_inkorg_file_missed_partial_empty(bool $dry): array
{
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'would_send' => false, 'rows' => [], 'changed' => 0, 'partial' => 1, 'last' => ''];
}

function flow_inkorg_file_missed_subject(string $subject): string
{
    $subject = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $subject) ?? $subject;

    return mb_substr(trim($subject), 0, 120);
}

/**
 * @return array<string, mixed>
 */
function flow_inkorg_file_missed_row(string $tid, string $subject, string $kind, string $why, string $action, int $missingReminder = 0, int $missingOffer = 0): array
{
    return [
        'id' => $tid,
        'subject' => $subject,
        'kind' => $kind,
        'why' => $why,
        'action' => $action,
        'missing_reminder' => $missingReminder,
        'missing_offer' => $missingOffer,
        'would_send' => false,
        'sent' => 0,
    ];
}

/**
 * inbox.lead_backfill. dry=1 är standard. Inget skickas till kund.
 * Öppna Huvudkontor-leads äldre än två timmar utan offert och utan påminnelse får en påminnelse.
 * Dubblett länkas till det öppna ärendet. Supportformulär, Filial/Skåne och betald butiksorder rättas oavsett ålder.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_lead_backfill(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $only = trim((string) ($in['thread'] ?? ''));
    $cutoff = time() - 2 * 3600;
    $threads = flow_inkorg_threads();
    usort($threads, static function (array $a, array $b): int {
        $ma = (array) ($a['first'] ?? []);
        $mb = (array) ($b['first'] ?? []);
        $ta = strtotime((string) ($ma['received_at'] ?? $ma['date'] ?? '')) ?: 0;
        $tb = strtotime((string) ($mb['received_at'] ?? $mb['date'] ?? '')) ?: 0;
        return $ta <=> $tb;
    });
    $anchor = [];
    $hit = static function (string $email, string $addr) use (&$anchor): string {
        foreach ([$email !== '' ? 'e:' . $email : '', $addr !== '' ? 'a:' . $addr : ''] as $key) {
            if ($key !== '' && isset($anchor[$key])) {
                return (string) $anchor[$key];
            }
        }
        return '';
    };
    $keep = static function (string $tid, string $email, string $addr) use (&$anchor): void {
        if ($email !== '') {
            $anchor['e:' . $email] ??= $tid;
        }
        if ($addr !== '') {
            $anchor['a:' . $addr] ??= $tid;
        }
    };
    foreach ($threads as $t) {
        if (!is_array($t) || !empty($t['deleted'])) {
            continue;
        }
        $anchorStatus = (string) ($t['status'] ?? '');
        $anchorTid = (string) ($t['id'] ?? '');
        $anchorShut = $anchorStatus === 'closed'
            && $anchorTid !== ''
            && (string) (flow_inkorg_thread_meta($anchorTid)['hook_closed'] ?? '') === 'reminder';
        if ($anchorStatus !== 'open' && !$anchorShut) {
            continue;
        }
        if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
            continue;
        }
        $msg = (array) ($t['first'] ?? []);
        $tid = (string) ($t['id'] ?? '');
        if ($tid === '' || $msg === []) {
            continue;
        }
        $type = (string) (($msg['labels']['type'] ?? ''));
        if ($type === 'Ny lead' && function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
            continue;
        }
        if ($type === 'Ny lead' && function_exists('flow_webshop_mail_is_paid') && flow_webshop_mail_is_paid($msg)) {
            continue;
        }
        $planned = flow_inkorg_branch_lead_decision($t);
        if (!empty($planned['switch']) || !empty($planned['skip'])) {
            continue;
        }
        if (flow_inkorg_thread_company($t) !== 'hq' || !flow_lead_is_lead($t, $msg)) {
            continue;
        }
        [$email, $addr] = flow_inkorg_lead_backfill_party($msg);
        $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? '')) ?: 0;
        $quoted = flow_inkorg_lead_backfill_quoted($t);
        $rem = flow_lead_find_reminder($tid, '');
        if ($quoted || is_array($rem)) {
            $keep($tid, $email, $addr);
            continue;
        }
        if ($at !== 0 && $at > $cutoff) {
            continue;
        }
        if ($hit($email, $addr) !== '') {
            continue;
        }
        $keep($tid, $email, $addr);
    }
    $rows = [];
    foreach ($threads as $t) {
        if (!is_array($t)) {
            continue;
        }
        $tid = (string) ($t['id'] ?? '');
        if ($tid === '' || ($only !== '' && $tid !== $only)) {
            continue;
        }
        $backfillStatus = (string) ($t['status'] ?? '');
        $shutByReminder = $backfillStatus === 'closed'
            && (string) (flow_inkorg_thread_meta($tid)['hook_closed'] ?? '') === 'reminder';
        if (!empty($t['deleted']) || ($backfillStatus !== 'open' && !$shutByReminder)) {
            continue;
        }
        if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
            continue;
        }
        $msg = (array) ($t['first'] ?? []);
        if ($msg === []) {
            continue;
        }
        $labels = (array) ($msg['labels'] ?? []);
        $type = (string) ($labels['type'] ?? '');
        $subject = (string) ($msg['subject'] ?? '');
        $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? '')) ?: 0;
        $old = $at === 0 || $at <= $cutoff;
        $support = $type === 'Ny lead' && function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg);
        $paid = $type === 'Ny lead' && function_exists('flow_webshop_mail_is_paid') && flow_webshop_mail_is_paid($msg);
        if ($paid) {
            try {
                $done = function_exists('flow_webshop_inbox_already') ? flow_webshop_inbox_already($msg) : null;
            } catch (RuntimeException $e) {
                // Ordrarnas SQL går inte att läsa: rör inte ordern, visa raden som hållen.
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('inbox.lead_backfill', $e::class . ': ' . $e->getMessage());
                }
                $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'webshop', 'Ordrar gick inte att läsa') + [
                    'fortnox' => 'sql_unavailable',
                    'already_done' => false,
                ];
                continue;
            }
            $shop = is_array($done) ? $done : (function_exists('flow_webshop_inbox_apply') ? flow_webshop_inbox_apply(flow_store(), $msg, $dry || is_array($done)) : ['fortnox' => 'dry']);
            $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'webshop', 'betald butiksorder') + [
                'fortnox' => (string) ($shop['fortnox'] ?? ''),
                'already_done' => !empty($shop['already_done']) || !empty($shop['duplicate']),
            ];
            continue;
        }
        if ($support) {
            $live = function_exists('flow_inkorg_company_live') && flow_inkorg_company_live(flow_inkorg_thread_company($t));
            if (!$dry && $live) {
                flow_inkorg_support_act($t, $msg);
            }
            $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'support', $live ? 'formuläret Support till befintlig kund' : 'formuläret Support till befintlig kund, skrivskyddad');
            continue;
        }
        $place = flow_inkorg_branch_lead_decision($t);
        if (!empty($place['skip'])) {
            $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'skipped', (string) $place['reason']);
            continue;
        }
        if (!empty($place['switch'])) {
            $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'branch', (string) $place['reason']);
            continue;
        }
        if (flow_inkorg_thread_company($t) !== 'hq' || !flow_lead_is_lead($t, $msg)) {
            continue;
        }
        [$email, $addr] = flow_inkorg_lead_backfill_party($msg);
        $quoted = flow_inkorg_lead_backfill_quoted($t);
        $rem = flow_lead_find_reminder($tid, '');
        if ($quoted || is_array($rem)) {
            $keep($tid, $email, $addr);
            continue;
        }
        if (!$old) {
            continue;
        }
        $target = $hit($email, $addr);
        if ($target !== '' && $target !== $tid) {
            if (!$dry) {
                $existing = flow_lead_find_reminder($target, '');
                if (is_array($existing)) {
                    flow_lead_reminder_append($existing, $tid, 'Samma kund, annat öppet ärende.');
                }
                flow_inkorg_thread_write($tid, static function (array $row) use ($target): array {
                    if ((string) ($row['duplicate_of'] ?? '') === '') {
                        $row['duplicate_of'] = $target;
                    }
                    return $row;
                });
            }
            $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'link', 'samma kund som ett öppet ärende', '', $target);
            continue;
        }
        $offer = flow_lead_infer_offer($msg, (array) ($t['tags'] ?? []));
        $owner = $offer === '' ? (string) (flow_inkorg_unknown_lead_owner()[1] ?? '') : flow_lead_quote_owner_name($offer, 'hq');
        if (!$dry) {
            flow_lead_process($t, true);
        }
        $keep($tid, $email, $addr);
        $rows[] = flow_inkorg_lead_backfill_row($tid, $subject, 'reminder', 'öppen lead utan offert och utan påminnelse', $owner);
    }
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'threads' => $rows];
}

/**
 * inbox.lead_reminder_backfill. dry=1 är standard och skriver inget.
 * dry=0 kräver confirm=CONFIRM. Ny lead i Huvudkontor sedan since, utan påminnelse,
 * får en påminnelse. Samma avsändare inom 30 minuter blir en påminnelse.
 * Inget skickas till kunden. Svaret har ingen adress.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_lead_reminder_backfill(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'dry' => 0, 'sent' => 0, 'error' => 'dry=0 kräver confirm=CONFIRM'];
    }
    $sinceRaw = trim((string) ($in['since'] ?? ''));
    if ($sinceRaw === '') {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'error' => 'since krävs'];
    }
    $since = strtotime($sinceRaw);
    if ($since === false || $since <= 0) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'error' => 'ogiltigt since'];
    }
    $window = 30 * 60;
    $only = trim((string) ($in['thread'] ?? ''));
    $items = [];
    foreach (flow_inkorg_threads() as $t) {
        if (!is_array($t) || !empty($t['deleted'])) {
            continue;
        }
        $tid = (string) ($t['id'] ?? '');
        if ($tid === '' || ($only !== '' && $tid !== $only)) {
            continue;
        }
        if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
            continue;
        }
        if (flow_inkorg_thread_company($t) !== 'hq') {
            continue;
        }
        $msg = (array) ($t['first'] ?? []);
        if ($msg === []) {
            continue;
        }
        if ((string) (($msg['labels']['type'] ?? '')) !== 'Ny lead') {
            continue;
        }
        if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
            continue;
        }
        $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? '')) ?: 0;
        if ($at > 0 && $at < $since) {
            continue;
        }
        [$email] = flow_inkorg_lead_backfill_party($msg);
        $items[] = [
            'thread' => $t,
            'id' => $tid,
            'at' => $at,
            'email' => $email,
            'subject' => (string) ($msg['subject'] ?? ''),
            'msg' => $msg,
        ];
    }
    usort($items, static function (array $a, array $b): int {
        $byTime = $a['at'] <=> $b['at'];
        return $byTime !== 0 ? $byTime : strcmp((string) $a['id'], (string) $b['id']);
    });
    $groups = [];
    foreach ($items as $item) {
        $placed = false;
        if ($item['email'] !== '') {
            foreach ($groups as $i => $group) {
                $prev = $group[count($group) - 1];
                if ($prev['email'] === $item['email'] && $item['at'] > 0 && $prev['at'] > 0 && ($item['at'] - $prev['at']) <= $window) {
                    $groups[$i][] = $item;
                    $placed = true;
                    break;
                }
            }
        }
        if (!$placed) {
            $groups[] = [$item];
        }
    }
    $rows = [];
    foreach ($groups as $group) {
        $anchor = null;
        foreach ($group as $item) {
            if (is_array(flow_lead_find_reminder((string) $item['id'], ''))) {
                $anchor = $item;
                break;
            }
        }
        $anchorIsNew = $anchor === null;
        if ($anchorIsNew) {
            $anchor = $group[0];
            $offer = flow_lead_infer_offer((array) $anchor['msg'], (array) ($anchor['thread']['tags'] ?? []));
            $owner = $offer === ''
                ? (string) (flow_inkorg_unknown_lead_owner()[1] ?? '')
                : flow_lead_quote_owner_name($offer, 'hq');
            $created = false;
            if (!$dry) {
                $lead = flow_lead_process((array) $anchor['thread'], true);
                $created = (int) ($lead['reminder'] ?? 0) > 0;
            }
            $rows[] = flow_inkorg_lead_backfill_row(
                (string) $anchor['id'],
                (string) $anchor['subject'],
                ($dry || $created) ? 'reminder' : 'skip',
                ($dry || $created) ? 'Ny lead utan påminnelse' : 'påminnelse skapades inte',
                $owner
            );
            if (!$dry && !$created) {
                continue;
            }
        }
        foreach ($group as $item) {
            if (!$anchorIsNew && $item['id'] === $anchor['id']) {
                $rows[] = flow_inkorg_lead_backfill_row((string) $item['id'], (string) $item['subject'], 'keep', 'påminnelse finns redan');
                continue;
            }
            if ($item['id'] === $anchor['id']) {
                continue;
            }
            if (!$dry) {
                $rem = flow_lead_find_reminder((string) $anchor['id'], '');
                if (is_array($rem)) {
                    flow_lead_reminder_append($rem, (string) $item['id'], 'Samma formulär inom kort tid.');
                }
                $anchorId = (string) $anchor['id'];
                flow_inkorg_thread_write((string) $item['id'], static function (array $row) use ($anchorId): array {
                    if ((string) ($row['duplicate_of'] ?? '') === '') {
                        $row['duplicate_of'] = $anchorId;
                    }
                    return $row;
                });
            }
            $rows[] = flow_inkorg_lead_backfill_row(
                (string) $item['id'],
                (string) $item['subject'],
                'link',
                'samma avsändare inom 30 minuter',
                '',
                (string) $anchor['id']
            );
        }
    }
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'since' => date('c', $since), 'threads' => $rows];
}

/**
 * inbox.waiting_recheck. dry=1 är standard och skriver inget.
 * dry=0 kör den fulla spärren mot allt som ligger i Väntar på offert och markerar träffar.
 * En träff med påminnelse för samma kund och produkt stängs, samma regel som inbox.close_quoted.
 * Svaret har ärende, källa och datum. Ingen adress.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_waiting_recheck(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $filter = null;
    foreach (flow_inkorg_views() as $v) {
        if (($v['id'] ?? '') === 'v-vantar-offert') {
            $filter = (array) ($v['filter'] ?? []);
            break;
        }
    }
    if ($filter === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $ids = [];
    foreach (flow_inkorg_threads() as $t) {
        if (flow_inkorg_thread_matches($t, $filter)) {
            $ids[] = (string) ($t['id'] ?? '');
        }
    }
    $hits = [];
    foreach ($ids as $tid) {
        if ($tid === '') {
            continue;
        }
        $thread = flow_auto_thread_by_id($tid);
        if ($thread === null) {
            continue;
        }
        $msg = flow_auto_quote_lead_message($thread);
        $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : ['email' => ''];
        $custEmail = trim((string) ($cust['email'] ?? ''));
        $rcpt = mb_strtolower($custEmail !== '' ? $custEmail : (string) ($msg['from'] ?? ''));
        $quoteHit = false;
        $quoteError = false;
        foreach (flow_auto_quote_sent_sources($thread, $rcpt, true, !$dry) as $name => $row) {
            if (!empty($row['hit'])) {
                $quoteHit = true;
                $hits[] = [
                    'thread' => $tid,
                    'source' => flow_auto_quote_sent_source_label((string) $name),
                    'date' => (string) ($row['date'] ?? ''),
                ];
                break;
            }
            if ((string) ($row['why'] ?? '') !== '') {
                $quoteError = true;
                break;
            }
        }
        if (!$dry && $quoteHit && !$quoteError) {
            $fresh = flow_auto_thread_by_id($tid);
            if (is_array($fresh)) {
                flow_inkorg_close_quoted_row($fresh, false, 'hit');
            }
        }
    }
    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'checked' => count(array_filter($ids, static fn(string $id): bool => $id !== '')),
        'hits' => $hits,
    ];
}
