<?php

declare(strict_types=1);

/**
 * Lätt projektion av tråd, bygge, index, öppning och lätt vy.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_fast_who(array $t): string
{
    $last = (array) ($t['last'] ?? []);
    // Nytt ärende: avsändaren är bolaget. Raden visar kunden (kontaktens namn, annars mottagarens adress), aldrig bolagets namn.
    // Listraden kan sakna first.source: då avgör manual_to (från trådmetan, lagt på raden i flow_inkorg_fast_list_row; ingen extra fråga per rad).
    $src = (string) ($t['first']['source'] ?? '');
    $manualTo = trim((string) ($t['manual_to'] ?? ''));
    if ($src === 'manual-case' || $manualTo !== '') {
        $party = function_exists('flow_inkorg_party') ? flow_inkorg_party($t) : [];
        // Utan träff på kunden ger flow_inkorg_party bolagets egen avsändare (samma adress som första posten): den är aldrig kunden.
        if ($party !== [] && mb_strtolower(trim((string) ($party['email'] ?? ''))) === mb_strtolower(trim((string) ($t['first']['from'] ?? '')))) {
            $party = [];
        }
        $shown = trim((string) ($party['name'] ?? ''));
        $cid = trim((string) ($t['contact_id'] ?? ''));
        if ($shown === '' && $cid !== '' && function_exists('flow_kontakt_get') && is_array($contact = flow_kontakt_get($cid))) {
            $shown = trim((string) ($contact['name'] ?? '')) !== '' ? trim((string) $contact['name']) : (function_exists('flow_kontakt_row_name') ? trim(flow_kontakt_row_name($contact)) : '');
        }
        // Tom e-post är '' (inte null), därför ?: och inte ??.
        $shown = $shown !== '' ? $shown : trim((string) ($party['email'] ?? '') ?: (string) ($t['customer_email'] ?? '') ?: $manualTo ?: (string) ($t['first']['to'] ?? ''));
        if ($shown !== '') {
            return $shown;
        }
    }
    $from = (string) ($t['first']['from'] ?? $last['from'] ?? '');
    if ($from !== '' && function_exists('flow_inkorg_party') && function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($from)) {
        $party = flow_inkorg_party($t);
        if ((string) ($party['email'] ?? '') !== '') {
            return (string) ($party['name'] !== '' ? $party['name'] : $party['email']);
        }
    }
    $name = (string) (($last['from_name'] ?? '') !== '' ? $last['from_name'] : ($last['from'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($t['customer_name'] ?? ''));
    }

    return $name;
}

/**
 * @return array{rows: list<array<string, mixed>>, sources: array<string, int>}
 */
function flow_inkorg_fast_project(): array
{
    $fp = flow_inkorg_messages_fp();
    if (isset($GLOBALS['_FLOW_INKORG_PROJ']) && is_array($GLOBALS['_FLOW_INKORG_PROJ']) && ($GLOBALS['_FLOW_INKORG_PROJ_FP'] ?? '') === $fp) {
        return $GLOBALS['_FLOW_INKORG_PROJ'];
    }
    $built = flow_inkorg_fast_project_build($fp);
    $GLOBALS['_FLOW_INKORG_PROJ'] = $built;
    $GLOBALS['_FLOW_INKORG_PROJ_FP'] = $fp;

    return $built;
}

/**
 * @return array{rows: list<array<string, mixed>>, sources: array<string, int>}
 */
function flow_inkorg_fast_project_build(string $fp): array
{
    unset($fp);
    $off = [];
    $mid = [];
    $groups = [];
    $sources = [];
    $placeByTid = [];
    $bodies = [];
    $hardSnip = [];
    foreach (flow_inkorg_messages() as $m) {
        if (!is_array($m)) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        $sources[$src] = ($sources[$src] ?? 0) + 1;
        $id = (string) ($m['id'] ?? '');
        if ($id !== '') {
            $mid[$id] = $tid;
        }
        $off[$tid] = [[0, 1]];
        $bodies[$tid][] = $m;
        if (!isset($hardSnip[$tid])) {
            $hardSnip[$tid] = flow_inkorg_list_snippet($m, 120);
        }
        $plain = trim((string) (preg_replace('/\s+/u', ' ', strip_tags((string) ($m['body'] ?? ''))) ?? ''));
        $placeBlob = (string) ($m['subject'] ?? '') . "\n" . (string) ($m['body'] ?? '') . "\n" . (string) ($m['body_text'] ?? '');
        if (!str_starts_with($src, 'outbound') && flow_inkorg_place_is_branch($placeBlob)) {
            $placeByTid[$tid][] = $m;
        }
        unset($m['body'], $m['body_text'], $m['headers'], $m['html']);
        $m['_plain'] = mb_substr($plain, 0, 500);
        $groups[$tid][] = $m;
    }
    unset($GLOBALS['_FLOW_INKORG_MSGS'], $GLOBALS['_FLOW_INKORG_MSGS_FP']);
    $stored = [];
    foreach ($bodies as $tid => $list) {
        $stored[$tid] = array_reverse($list);
    }
    $GLOBALS['_FLOW_INKORG_PROJ_BODIES'] = $stored;
    $GLOBALS['_FLOW_INKORG_PROJ_OFF'] = $off;
    $GLOBALS['_FLOW_INKORG_PROJ_MID'] = $mid;
    $meta = flow_inkorg_threads_meta();
    $rows = [];
    foreach ($groups as $tid => $newestFirst) {
        $msgs = array_reverse($newestFirst);
        $plains = [];
        foreach ($msgs as $i => $m) {
            $plains[] = (string) ($m['_plain'] ?? '');
            unset($msgs[$i]['_plain']);
        }
        $row = flow_inkorg_thread_row((string) $tid, $msgs, (array) ($meta[$tid] ?? []));
        if (!empty($placeByTid[$tid])) {
            $fullById = [];
            foreach ($placeByTid[$tid] as $full) {
                $fullById[(string) ($full['id'] ?? '')] = $full;
            }
            $withBody = $msgs;
            foreach ($withBody as $i => $one) {
                $midKey = (string) ($one['id'] ?? '');
                if ($midKey !== '' && isset($fullById[$midKey])) {
                    $withBody[$i] = $fullById[$midKey];
                }
            }
            $mailbox = flow_inkorg_thread_company([
                'id' => (string) $tid,
                'brand' => (string) ($row['brand'] ?? ''),
                'messages' => $withBody,
                'assignee' => (string) ($row['assignee'] ?? ''),
                'drafts' => (array) ($row['drafts'] ?? []),
            ]);
            $row['company'] = function_exists('flow_company_thread_shown')
                ? flow_company_thread_shown($row, $mailbox)
                : $mailbox;
            unset($placeByTid[$tid], $withBody, $fullById);
        }
        $row['list_snippet'] = (string) ($hardSnip[$tid] ?? '');
        $hay = $plains;
        foreach ($msgs as $m) {
            $hay[] = (string) ($m['subject'] ?? '');
            $hay[] = (string) ($m['from'] ?? '');
            $hay[] = (string) ($m['from_name'] ?? '');
        }
        $hay[] = (string) ($row['custom_subject'] ?? '');
        $row['search_hay'] = mb_strtolower(implode("\n", $hay));
        $row['list_type'] = (string) ($row['labels']['type'] ?? '');
        $row['list_reminder'] = flow_inkorg_thread_has_reminder((string) $tid);
        $row['list_marks'] = flow_inkorg_list_marks($row);
        $row['message_count'] = count($msgs);
        $row['mail_at'] = (string) ($row['last']['received_at'] ?? '');
        $rows[] = $row;
    }
    usort($rows, static fn(array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));

    return ['rows' => $rows, 'sources' => $sources];
}

/** @return array{fp: string, off: array<string, list<array{0: int, 1: int}>>, mid: array<string, string>} */
function flow_inkorg_fast_index(): array
{
    $fp = flow_inkorg_messages_fp();
    if (($GLOBALS['_FLOW_INKORG_PROJ_FP'] ?? '') !== $fp) {
        flow_inkorg_fast_project();
    }
    $off = is_array($GLOBALS['_FLOW_INKORG_PROJ_OFF'] ?? null) ? $GLOBALS['_FLOW_INKORG_PROJ_OFF'] : [];
    $mid = is_array($GLOBALS['_FLOW_INKORG_PROJ_MID'] ?? null) ? $GLOBALS['_FLOW_INKORG_PROJ_MID'] : [];

    return ['fp' => $fp, 'off' => $off, 'mid' => $mid];
}

/** @return list<array<string, mixed>> */
function flow_inkorg_fast_read_bodies(string $tid): array
{
    flow_inkorg_fast_index();
    $rows = $GLOBALS['_FLOW_INKORG_PROJ_BODIES'][$tid] ?? null;

    return is_array($rows) ? array_values($rows) : [];
}

function flow_inkorg_fast_open(string $id): ?array
{
    if ($id === '') {
        return null;
    }
    if (function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
        $store = flow_inkorg_pdo_store();
        if ($store instanceof FlowPdoInkorgStore) {
            $row = flow_inkorg_sql_open($store, $id);
            if (is_array($row)) {
                flow_inkorg_trace_source('thread_sql');

                return function_exists('flow_inkorg_thread_row_allowed') && !flow_inkorg_thread_row_allowed($row) ? null : $row;
            }
        } else {
            flow_inkorg_trace_event('fast_open.sql_store_null_json_index');
        }
    }
    $jsonReserve = function_exists('flow_inkorg_json_reserve_closed') && flow_inkorg_json_reserve_closed();
    if ($jsonReserve) {
        if (function_exists('flow_hs_import_open_thread')) {
            $imported = flow_hs_import_open_thread($id);
            if (is_array($imported)) {
                flow_inkorg_trace_source('thread_import');

                return function_exists('flow_inkorg_thread_row_allowed') && !flow_inkorg_thread_row_allowed($imported) ? null : $imported;
            }
        }

        return null;
    }
    $idx = flow_inkorg_fast_index();
    $tid = isset($idx['off'][$id]) ? $id : (string) ($idx['mid'][$id] ?? '');
    if ($tid !== '') {
        $msgs = flow_inkorg_fast_read_bodies($tid);
        if ($msgs !== []) {
            flow_inkorg_trace_source('thread_json');
            $row = flow_inkorg_thread_row($tid, $msgs, (array) (flow_inkorg_threads_meta()[$tid] ?? []));
            return function_exists('flow_inkorg_thread_row_allowed') && !flow_inkorg_thread_row_allowed($row) ? null : $row;
        }
    }
    if (function_exists('flow_hs_import_open_thread')) {
        $imported = flow_hs_import_open_thread($id);
        if (is_array($imported)) {
            flow_inkorg_trace_source('thread_import');

            return function_exists('flow_inkorg_thread_row_allowed') && !flow_inkorg_thread_row_allowed($imported) ? null : $imported;
        }
    }

    return null;
}

/** @return list<array<string, mixed>> */
function flow_inkorg_fast_light(): array
{
    if (function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
        $sqlRows = flow_inkorg_sql_light();
        flow_inkorg_trace_source('sql_light');

        return function_exists('flow_contacts_inbox_apply_labels') ? flow_contacts_inbox_apply_labels($sqlRows) : $sqlRows;
    }
    flow_inkorg_trace_source('json_light');
    $fp = flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp();
    if (isset($GLOBALS['_FLOW_INKORG_LIGHT']) && is_array($GLOBALS['_FLOW_INKORG_LIGHT']) && ($GLOBALS['_FLOW_INKORG_LIGHT_FP'] ?? '') === $fp) {
        return $GLOBALS['_FLOW_INKORG_LIGHT'];
    }
    $proj = flow_inkorg_fast_project();
    $meta = flow_inkorg_threads_meta();
    $rows = [];
    foreach ($proj['rows'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['id'] ?? '');
        $m = (array) ($meta[$tid] ?? []);
        $row['status'] = (string) ($m['status'] ?? $row['status'] ?? 'open');
        $row['tags'] = (array) ($m['tags'] ?? $row['tags'] ?? []);
        $row['test_lead'] = !empty($m['test_lead']) || !empty($row['test_lead']);
        $row['manual_tags'] = array_values(array_map('strval', (array) ($m['manual_tags'] ?? $row['manual_tags'] ?? [])));
        $row['assignee'] = (string) ($m['assignee'] ?? $row['assignee'] ?? '');
        $row['drafts'] = array_values((array) ($m['drafts'] ?? $row['drafts'] ?? []));
        $row['read'] = (array) ($m['read'] ?? $row['read'] ?? []);
        $row['branch_hs_kim'] = !empty($m['branch_hs_kim']) || !empty($row['branch_hs_kim']);
        $row['deleted_at'] = (string) ($m['deleted_at'] ?? '');
        $row['deleted'] = $row['deleted_at'] !== '';
        $row['updated_at'] = flow_inkorg_thread_list_at($m, (string) ($row['mail_at'] ?? $row['last']['received_at'] ?? ''));
        $row['customer_email'] = (string) ($m['customer_email'] ?? $row['customer_email'] ?? '');
        $row['customer_name'] = (string) ($m['customer_name'] ?? $row['customer_name'] ?? '');
        $row['contact_id'] = (string) ($m['contact_id'] ?? $row['contact_id'] ?? '');
        $row['park_until'] = (string) ($m['park_until'] ?? $m['waiting_until'] ?? $row['park_until'] ?? '');
        $stamp = flow_inkorg_closed_stamp($m);
        if ($stamp !== '') {
            $row['closed_at'] = $stamp;
        } else {
            unset($row['closed_at'], $row['closedAt'], $row['hs_closed_at']);
        }
        if (isset($m['quote_sent']) || isset($row['quote_sent'])) {
            $row['quote_sent'] = flow_inkorg_quote_sent_public((array) ($m['quote_sent'] ?? []));
        }
        $row['list_type'] = (string) ($row['labels']['type'] ?? '');
        $row['list_reminder'] = flow_inkorg_thread_has_reminder($tid);
        $row['list_marks'] = flow_inkorg_list_marks($row);
        $rows[] = $row;
    }
    usort($rows, static fn(array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));
    if (function_exists('flow_contacts_inbox_apply_labels')) {
        $rows = flow_contacts_inbox_apply_labels($rows);
    }
    $GLOBALS['_FLOW_INKORG_LIGHT'] = $rows;
    $GLOBALS['_FLOW_INKORG_LIGHT_FP'] = $fp;
    $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] = $proj['sources'];

    return $rows;
}
