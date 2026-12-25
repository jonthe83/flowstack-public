<?php

declare(strict_types=1);

/**
 * Kopplad kund, meddelandeintag, trådar per bolag och trådlistor.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Med contact_id är kontakten källan. Kopian av namn, mejl, telefon och adress lämnas tom. */
function flow_inkorg_linked_customer_text(string $value, string $contactId): string
{
    if (trim($contactId) === '' || !flow_inbox_contact_strip_on()) {
        return $value;
    }

    return '';
}

/**
 * @param array<string, mixed> $lead
 * @return array<string, mixed>
 */
function flow_inkorg_linked_lead_customer(array $lead, string $contactId): array
{
    if (trim($contactId) === '' || !flow_inbox_contact_strip_on()) {
        return $lead;
    }
    foreach (['name', 'email', 'phone', 'address'] as $key) {
        if (array_key_exists($key, $lead)) {
            $lead[$key] = '';
        }
    }

    return $lead;
}

/**
 * Tar bort lagrade kundkopior när tråden har contact_id.
 * Övriga fält, inklusive contact_id, lämnas.
 *
 * @param array<string, mixed> $t
 * @return array<string, mixed>
 */
function flow_inkorg_drop_linked_customer_copy(array $t): array
{
    if (trim((string) ($t['contact_id'] ?? '')) === '' || !flow_inbox_contact_strip_on()) {
        return $t;
    }
    foreach (['customer_name', 'customer_email', 'customer_address', 'customer_phone', 'name', 'email', 'phone', 'address'] as $key) {
        if (array_key_exists($key, $t)) {
            $t[$key] = '';
        }
    }
    if (is_array($t['lead_customer'] ?? null)) {
        $t['lead_customer'] = flow_inkorg_linked_lead_customer($t['lead_customer'], (string) $t['contact_id']);
    }

    return $t;
}

/** Nytt inkommande mejl: Stängd eller Väntar på kund öppnas. Papperskorgen lämnas. Import rör inte det. */
function flow_inkorg_thread_on_message(array $msg): array
{
    $tid = (string) ($msg['thread_id'] ?? $msg['id']);
    $add = (array) ($msg['labels']['add_tags'] ?? []);
    return flow_inkorg_thread_write($tid, function (array $t) use ($add, $msg, $tid) {
        $isNew = !isset($t['created_at']);
        $t['created_at'] = $t['created_at'] ?? date('c');
        $imported = (string) ($msg['source'] ?? '') === 'helpscout_import';
        if (!$imported && !$isNew) {
            $trashed = trim((string) ($t['deleted_at'] ?? '')) !== '';
            if ($trashed || in_array((string) ($t['status'] ?? 'open'), ['closed', 'waiting_customer'], true)) {
                $t['status'] = 'open';
                $t['reopened_at'] = date('c');
            }
            if ($trashed) {
                unset($t['deleted_at'], $t['deleted_by']);
            }
        }
        $t['status'] = $t['status'] ?? 'open';
        if (!empty($msg['backfilled'])) {
            $t['backfilled'] = 1;
        }
        $t['tags'] = array_values(array_unique(array_merge((array) ($t['tags'] ?? []), $add)));
        $case = $msg['labels']['case_class'] ?? null;
        if (is_array($case) && $case !== [] && !is_array($t['case_class'] ?? null)) {
            $t['case_class'] = $case;
        }
        $assign = (string) ($msg['labels']['assign'] ?? '');
        if ($assign !== '' && (string) ($t['assignee'] ?? '') === '' && !(function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true)) {
            $t['assignee'] = $assign;
        }
        $t['updated_at'] = date('c');
        $src = (string) ($msg['source'] ?? '');
        $from = (string) ($msg['from'] ?? '');
        if (!str_starts_with($src, 'outbound-') && $src !== 'manual-case' && !(function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from)) && function_exists('flow_inkorg_resolve_customer')) {
            $r = flow_inkorg_resolve_customer($msg);
            $linked = flow_inbox_contact_strip_on() && trim((string) ($t['contact_id'] ?? '')) !== '';
            $rank = ['none' => 0, 'from' => 1, 'reply-to' => 2, 'body' => 3];
            $cur = $rank[(string) ($t['customer_source'] ?? 'none')] ?? 0;
            $next = $rank[$r['source']] ?? 0;
            if (!$linked && ($next > $cur || (string) ($t['customer_email'] ?? '') === '')) {
                $t['customer_email'] = $r['email'];
                $t['customer_source'] = $r['source'];
                $t['customer_name'] = $r['name'];
            }
            if (function_exists('flow_lead_classify_thread_customer')) {
                $t = flow_lead_classify_thread_customer($t, $msg, $r);
            }
            if (function_exists('flow_lead_source_id')) {
                $envelope = (string) ($msg['envelope_from'] ?? '');
                $sid = flow_lead_source_id($envelope !== '' ? $envelope : $from);
                if ($sid === '' && (string) ($msg['lead_source'] ?? '') !== '') {
                    $sid = (string) $msg['lead_source'];
                }
                if ($sid !== '' && (string) ($t['lead_source'] ?? '') === '') {
                    $t['lead_source'] = $sid;
                }
            }
            if ((string) ($t['lead_source'] ?? '') !== '' && function_exists('flow_lead_party_remember')) {
                $partyEmail = $linked ? (string) ($r['email'] ?? '') : (string) ($t['customer_email'] ?? '');
                $partyName = $linked ? (string) ($r['name'] ?? '') : (string) ($t['customer_name'] ?? '');
                flow_lead_party_remember($tid, $partyEmail, $partyName, (string) ($r['phone'] ?? ''), (string) $t['lead_source']);
            }
        }
        return $t;
    });
}

/** Skrivning mot en mejlbox som ligger i Help Scout. index.php svarar 403. */
class FlowInkorgWriteException extends InvalidArgumentException
{
}

/** Samma offert skickades nyss, eller skickas redan. index.php och hook svarar 409 med «Offerten är redan skickad». */
class FlowAlreadySentException extends RuntimeException
{
}

function flow_inkorg_error_status(Throwable $e): int
{
    if ($e instanceof FlowAlreadySentException) {
        return 409;
    }
    if ($e instanceof FlowInkorgWriteException) {
        return 403;
    }
    if ($e instanceof InvalidArgumentException) {
        return 422;
    }
    return 500;
}

/** Bolag för ett ärende-id: importerat eller inhemskt, inklusive Graph-trådar. */
function flow_inkorg_thread_company_of(string $tid): string
{
    if ($tid === '') {
        return '';
    }
    if (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid)) {
        $row = function_exists('flow_hs_import_index_row_by_id') ? flow_hs_import_index_row_by_id($tid) : (flow_hs_import_index()['by_id'][$tid] ?? []);
        $company = is_array($row) ? (string) ($row['company'] ?? '') : '';
        if ($company === 'branch') {
            $company = 'branch';
        }
        if (in_array($company, flow_company_scan_ids(), true)) {
            return $company;
        }
    }
    if (empty($GLOBALS['_FLOW_COMPANY_OF_FAST']) && function_exists('flow_inkorg_thread_for_close')) {
        // Memo är processen. Kroken som flyttar bolag körs i en annan php -S,
        // så en träff här skulle visa bolaget från före flytten.
        if (isset($GLOBALS['_FLOW_THREAD_FOR_CLOSE']) && is_array($GLOBALS['_FLOW_THREAD_FOR_CLOSE'])) {
            unset($GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid]);
        }
        $GLOBALS['_FLOW_COMPANY_OF_FAST'] = true;
        try {
            $one = flow_inkorg_thread_for_close($tid);
        } finally {
            unset($GLOBALS['_FLOW_COMPANY_OF_FAST']);
        }
        if (is_array($one)) {
            $shown = (string) ($one['company'] ?? '');
            if ($shown === 'branch') {
                $shown = 'branch';
            }
            if (in_array($shown, flow_company_scan_ids(), true)) {
                return $shown;
            }

            return function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($one) : '';
        }
    }
    if (empty($GLOBALS['_FLOW_INKORG_OPENING'])) {
        $one = flow_inkorg_thread_one($tid);
        if (is_array($one) && (string) ($one['id'] ?? '') === $tid) {
            $shown = (string) ($one['company'] ?? '');
            if ($shown === 'branch') {
                $shown = 'branch';
            }
            if (in_array($shown, flow_company_scan_ids(), true)) {
                return $shown;
            }

            return flow_inkorg_thread_company($one);
        }
    }
    return '';
}

function flow_inkorg_message_thread(string $id): string
{
    $m = flow_inkorg_get($id);
    if (!is_array($m)) {
        return '';
    }
    $tid = (string) ($m['thread_id'] ?? '');
    return $tid !== '' ? $tid : (string) ($m['id'] ?? '');
}

/** Historik för ett bolag utanför Inkorgen skrivs inte. Huvudkontor får stängas, även importerade trådar. Filial förblir 403. */
function flow_inkorg_history_locked(string $tid): void
{
    if (!empty($GLOBALS['_FLOW_MANUAL_QUOTE_DIRECT'])) {
        return;
    }
    if ($tid === '') {
        return;
    }
    if (function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)) {
        return;
    }
    $company = flow_inkorg_thread_company_of($tid);
    // Automatik (tick) är spärrad för Help Scout-bolag som på main. Manuella skrivningar av personal släpps igenom.
    if ($company !== '' && (!flow_inkorg_company_manual($company) || ((!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_INKORG_AUTO'])) && !flow_inkorg_company_live($company)))) {
        throw new FlowInkorgWriteException('Historiken är skrivskyddad.');
    }
}

function flow_inkorg_thread_set(string $tid, string $status, ?array $tags, bool $learn = true, bool $hand = false, bool $allowLocked = false): array
{
    // Trådvyns statusmeny (status_ui) byter bara Öppen, Parkerad eller Stängd.
    if (!($allowLocked && $tags === null)) {
        flow_inkorg_history_locked($tid);
    }
    if (!isset(flow_inkorg_statuses()[$status])) {
        throw new InvalidArgumentException('Okänd status.');
    }
    $beforeStatus = (string) (flow_inkorg_thread_meta($tid)['status'] ?? 'open');
    $known = array_keys(flow_inkorg_tags());
    $learnJob = null;
    if ($tags !== null && $learn) {
        $was = array_values(array_map('strval', (array) (flow_inkorg_thread_meta($tid)['tags'] ?? [])));
        $now = array_values(array_intersect(array_map('strval', $tags), $known));
        $added = array_diff($now, $was);
        $removed = array_diff($was, $now);
        if (($added || $removed) && function_exists('flow_inkorg_me')) {
            foreach (array_reverse(flow_inkorg_messages()) as $m) {
                if ((string) ($m['thread_id'] ?? $m['id']) === $tid && !flow_inkorg_own_address((string) $m['from'])) {
                    $names = array_map(fn($x) => (string) (flow_inkorg_tags()[$x]['name'] ?? $x), $now);
                    $mid = (string) ($m['id'] ?? '');
                    $labels = (array) ($m['labels'] ?? []);
                    $product = flow_inkorg_product_from_tags($now);
                    $typeNow = (string) ($labels['type'] ?? '');
                    $intentNow = trim((string) ($labels['intent'] ?? ''));
                    if ($intentNow === '') {
                        $intentNow = flow_inkorg_type_intent($typeNow);
                    }
                    if (!flow_inkorg_service_skips_learn($typeNow)) {
                    $learnJob = [
                        'kind' => 'tags',
                        'message' => $mid,
                        'from' => (string) ($m['from'] ?? ''),
                        'subject' => (string) ($m['subject'] ?? ''),
                        'body' => (string) ($m['body'] ?? ''),
                        'label' => 'etiketter:' . implode(', ', $names),
                        'by' => flow_inkorg_me(),
                        'test' => !empty($m['test']),
                        'source' => (string) ($m['source'] ?? ''),
                        'status' => $status,
                        'tags' => $was,
                        'type' => $typeNow,
                        'intent' => $intentNow,
                        'product' => $product,
                    ];
                    if ($hand && flow_inkorg_message_needs_review($m)) {
                        flow_inkorg_correction_line($m, [
                            'how' => 'product',
                            'by' => flow_inkorg_me(),
                            'before' => $labels + ['tags' => $was],
                            'after' => $labels + ['tags' => $now, 'product' => $product, 'intent' => $intentNow],
                        ]);
                    }
                    }
                    break;
                }
            }
        }
    }
    $saved = flow_inkorg_thread_write($tid, function (array $t) use ($status, $tags, $known) {
        $t['status'] = $status;
        if ($tags !== null) {
            $now = array_values(array_intersect(array_map('strval', $tags), $known));
            $t['tags'] = $now;
            $manual = array_values(array_map('strval', (array) ($t['manual_tags'] ?? [])));
            if (in_array('service', $now, true)) {
                if (!in_array('service', $manual, true)) {
                    $manual[] = 'service';
                }
            } else {
                $manual = array_values(array_filter($manual, static fn(string $id): bool => $id !== 'service'));
            }
            $t['manual_tags'] = $manual;
        }
        $t['updated_at'] = date('c');
        return $t;
    });
    if ($tags !== null) {
        flow_inkorg_list_refresh_thread($tid);
    }
    if (is_array($learnJob)) {
        $mid = (string) ($learnJob['message'] ?? '');
        $queued = flow_inkorg_learn_enqueue($learnJob);
        $GLOBALS['_FLOW_INKORG_LEARN'] = [
            'kind' => 'tags',
            'thread' => $tid,
            'message' => $mid,
            'status' => (string) ($learnJob['status'] ?? $status),
            'tags' => (array) ($learnJob['tags'] ?? []),
            'example_before' => flow_inkorg_example_for_message($mid),
            'example_added' => (string) ($queued['id'] ?? ''),
        ];
    }
    if ($hand && $status === 'closed' && $beforeStatus !== 'closed') {
        flow_inkorg_review_closed($tid);
    }

    return $saved;
}

/**
 * Sparar trådvyns status. Samma visning som den lagrade statusen skriver inte om den.
 * Parkerad som ny status eller med nytt datum kräver datum och lagras som waiting_supplier.
 */
function flow_inkorg_thread_face_save(string $tid, string $face, string $parkRaw, ?array $tags, bool $force = false): array
{
    if (!isset(flow_inkorg_status_faces()[$face])) {
        throw new InvalidArgumentException('Okänd status.');
    }
    $cur = flow_inkorg_thread_meta($tid);
    $curStatus = (string) ($cur['status'] ?? 'open');
    if (!isset(flow_inkorg_statuses()[$curStatus])) {
        $curStatus = 'open';
    }
    $curFace = flow_inkorg_status_face($curStatus);
    $curPark = flow_inkorg_park_until($cur);
    $curDay = '';
    if ($curPark !== '') {
        $ts = strtotime($curPark);
        $curDay = $ts !== false ? date('Y-m-d', $ts) : '';
    }
    $postedDay = trim($parkRaw);
    $statusChanged = $face !== $curFace || ($force && $face === 'closed' && $curStatus !== 'closed');
    if ($face === 'parked' && $postedDay !== '' && ($statusChanged || $postedDay !== $curDay)) {
        $day = flow_inkorg_park_date($postedDay);
        flow_inkorg_thread_set($tid, 'waiting_supplier', $tags, true, true, $tags === null);
        return flow_inkorg_thread_write($tid, function (array $t) use ($day) {
            $t['status'] = 'waiting_supplier';
            $t['park_until'] = $day;
            $t['updated_at'] = date('c');
            return $t;
        });
    }
    if ($face === 'parked' && $statusChanged && $postedDay === '') {
        throw new InvalidArgumentException(flow_copy('Parkerad kräver ett datum.', 'Pausad kräver ett datum.'));
    }
    if ($statusChanged) {
        $stored = flow_inkorg_status_from_face($face);
        flow_inkorg_thread_set($tid, $stored, $tags, true, true, $tags === null);
        return flow_inkorg_thread_write($tid, function (array $t) use ($stored) {
            $t['status'] = $stored;
            unset($t['park_until'], $t['waiting_until']);
            $t['updated_at'] = date('c');
            return $t;
        });
    }
    $tagsSame = true;
    if ($tags !== null) {
        $known = array_keys(flow_inkorg_tags());
        $was = array_values(array_map('strval', (array) ($cur['tags'] ?? [])));
        $now = array_values(array_intersect(array_map('strval', (array) $tags), $known));
        sort($was);
        sort($now);
        $tagsSame = $was === $now;
    }
    if ($tagsSame) {
        unset($GLOBALS['_FLOW_INKORG_LEARN']);
        $cur['id'] = $tid;

        return $cur;
    }

    return flow_inkorg_thread_set($tid, $curStatus, $tags, true, true, $tags === null);
}
