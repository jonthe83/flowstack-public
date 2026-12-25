<?php

declare(strict_types=1);

/**
 * Intag av mejl: rubriker, adresser, ingest och granskningsbehov.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_parse_headers(mixed $headers): array
{
    if (is_array($headers)) {
        $out = [];
        foreach ($headers as $k => $v) {
            if (is_array($v) && isset($v['name'])) {
                $out[(string) $v['name']] = (string) ($v['value'] ?? '');
            } elseif (is_string($k)) {
                $out[$k] = is_array($v) ? implode(', ', array_map('strval', $v)) : (string) $v;
            }
        }
        return $out;
    }
    $out = [];
    $raw = preg_replace("/\r?\n[ \t]+/", ' ', (string) $headers) ?? '';
    foreach (preg_split("/\r?\n/", $raw) ?: [] as $line) {
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
            $out[$m[1]] = $m[2];
        }
    }
    return $out;
}

function flow_inkorg_addr(string $raw): array
{
    $raw = trim($raw);
    if (preg_match('/^(.*)<([^>]+)>\s*$/', $raw, $m)) {
        return [strtolower(trim($m[2])), trim(trim($m[1]), "\" ")];
    }
    return [strtolower($raw), ''];
}

/**
 * Tar emot ett mejl. Fält: message_id, from, to, subject, date, headers (objekt eller råtext),
 * body_text (eller body / body_html), source, test. Idempotent på Message-ID.
 */
function flow_inkorg_ingest_wants_dry(array $in): bool
{
    if (!array_key_exists('dry', $in)) {
        return false;
    }
    $dry = $in['dry'];

    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_inkorg_ingest(array $in, bool $dry = false): array
{
    $headers = flow_inkorg_parse_headers($in['headers'] ?? []);
    $mid = trim((string) ($in['message_id'] ?? flow_inkorg_header($headers, 'Message-ID') ?? ''));
    $mid = trim($mid, '<> ');
    [$from, $fromName] = flow_inkorg_addr((string) ($in['from'] ?? flow_inkorg_header($headers, 'From') ?? ''));
    if ($mid === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'message_id och giltig from krävs.'];
    }
    // Graph- och SES-intaget kan ge ett eget frö för id (kund 2: samma mejl hos två kunder), medan message_id förblir det råa.
    $idSeed = (str_starts_with((string) ($in['source'] ?? ''), 'graph-') || ($in['source'] ?? '') === 'ses') && is_string($in['id_seed'] ?? null) && trim($in['id_seed'], '<> ') !== '' ? trim($in['id_seed'], '<> ') : $mid;
    $body = (string) ($in['body_text'] ?? $in['body'] ?? '');
    if (trim($body) === '' && !empty($in['body_html'])) {
        $body = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div)[^>]*>/i', "\n", (string) $in['body_html']) ?? ''), ENT_QUOTES, 'UTF-8'));
    }
    $msg = [
        'id' => substr(hash('sha256', $idSeed), 0, 16),
        'message_id' => mb_substr($mid, 0, 300),
        'from' => $from,
        'from_name' => mb_substr($fromName !== '' ? $fromName : (string) ($in['from_name'] ?? ''), 0, 120),
        'to' => mb_substr((string) ($in['to'] ?? flow_inkorg_header($headers, 'To') ?? ''), 0, 300),
        'cc' => mb_substr((string) ($in['cc'] ?? flow_inkorg_header($headers, 'Cc') ?? ''), 0, 500),
        'subject' => mb_substr((string) ($in['subject'] ?? flow_inkorg_header($headers, 'Subject') ?? ''), 0, 300),
        'date' => mb_substr((string) ($in['date'] ?? flow_inkorg_header($headers, 'Date') ?? ''), 0, 64),
        'received_at' => (is_string($in['received_at'] ?? null) && strtotime($in['received_at']) !== false) ? date('c', strtotime($in['received_at'])) : date('c'),
        'headers' => array_slice($headers, 0, 60, true),
        'body' => mb_substr($body, 0, 100000),
        'source' => mb_substr((string) ($in['source'] ?? 'bridge'), 0, 40),
        'test' => !empty($in['test']),
        'handled' => false,
        'in_reply_to' => trim((string) ($in['in_reply_to'] ?? flow_inkorg_header($headers, 'In-Reply-To') ?? ''), '<> '),
        'references' => array_values(array_filter(array_map(fn($x) => trim($x, '<> '), preg_split('/\s+/', is_array($in['references'] ?? null) ? implode(' ', $in['references']) : (string) ($in['references'] ?? flow_inkorg_header($headers, 'References') ?? '')) ?: []))),
    ];
    $existing = flow_inkorg_get($msg['id']);
    if ($existing !== null && flow_inkorg_ingest_same_mail($existing, $msg)) {
        return ['ok' => true, 'duplicate' => true, 'id' => $existing['id'], 'labels' => $existing['labels'] ?? [], 'thread_id' => (string) ($existing['thread_id'] ?? '')];
    }
    if ($existing !== null) {
        $msg['id'] = substr(hash('sha256', $idSeed . "\n" . $msg['received_at'] . "\n" . $msg['body']), 0, 16);
        $again = flow_inkorg_get($msg['id']);
        if ($again !== null) {
            return ['ok' => true, 'duplicate' => true, 'id' => $again['id'], 'labels' => $again['labels'] ?? [], 'thread_id' => (string) ($again['thread_id'] ?? '')];
        }
    }
    unset($GLOBALS['_FLOW_QUOTE_LOCAL_SENT'], $GLOBALS['_FLOW_QUOTE_INBOX_SET']);
    foreach (['hs_conversation_id', 'hs_thread_type', 'hs_thread_id', 'hs_customer_id', 'hs_mailbox_id', 'graph_id', 'graph_conversation_id', 'graph_mailbox', 'internet_message_id'] as $k) {
        if (isset($in[$k]) && !is_array($in[$k]) && (string) $in[$k] !== '') {
            $msg[$k] = (string) $in[$k];
        }
    }
    if (in_array((string) ($in['company'] ?? ''), flow_company_scan_ids(), true)) {
        $msg['company'] = (string) $in['company'];
    }
    if (!empty($in['internal_note'])) {
        $msg['internal_note'] = true;
    }
    if (!empty($in['backfilled'])) {
        $msg['backfilled'] = 1;
    }
    if (!empty($in['attachments_listed'])) {
        $msg['attachments_listed'] = 1;
    }
    if (isset($in['attachments']) && is_array($in['attachments'])) {
        $msg['attachments'] = flow_inkorg_attachment_meta_list($in['attachments'], [
            'graph_message_id' => (string) ($in['graph_id'] ?? ''),
            'mailbox' => (string) ($in['graph_mailbox'] ?? ''),
            'company' => (string) ($in['company'] ?? ''),
        ]);
    }
    if (!empty($in['junk']) && !$dry) {
        // Skräppostmappen: tyst lagring. Ingen klassning (Grok), kontakt, lead, anteckning eller påminnelse.
        return flow_inkorg_junk_store($msg, (string) $in['thread_key'], (string) ($in['company'] ?? ''));
    }
    if ($dry) {
        $GLOBALS['_FLOW_INGEST_DRY'] = true;
    }
    try {
    if (function_exists('flow_form_sender_apply')) {
        $msg = flow_form_sender_apply($msg);
    }
    if (function_exists('flow_test_submission_marked') && (flow_test_submission_marked($msg) || flow_test_submission_marked($in))) {
        $msg['test'] = true;
        $msg['is_test'] = true;
        if (trim((string) ($msg['flag_reason'] ?? '')) === '') {
            $msg['flag_reason'] = 'testflagga';
        }
    }
    $ingestClassify = !is_array($in['preset_labels'] ?? null);
    if ($ingestClassify) {
        $GLOBALS['_FLOW_CLASSIFY_INGEST'] = true;
    }
    try {
        $msg['labels'] = is_array($in['preset_labels'] ?? null) ? $in['preset_labels'] : flow_inkorg_classify($msg);
    } finally {
        if ($ingestClassify) {
            unset($GLOBALS['_FLOW_CLASSIFY_INGEST']);
        }
    }
    $msg['labels'] = flow_inkorg_service_labels((array) $msg['labels'], $msg);
    if (flow_inkorg_form_is_existing_support($msg) && !flow_inkorg_classify_pending((array) $msg['labels'])) {
        $labels = (array) $msg['labels'];
        $labels['type'] = 'Kräver åtgärd från oss';
        $labels['action'] = flow_inkorg_derived_action('Kräver åtgärd från oss');
        $labels['priority'] = flow_inkorg_default_priority('Kräver åtgärd från oss');
        $labels['intent'] = 'annat';
        unset($labels['lead']);
        $labels['offer'] = '';
        $labels['reason'] = 'Formulär: Support till befintlig kund';
        $msg['labels'] = $labels;
    }
    if (function_exists('flow_inkorg_wix_support_apply')) {
        $msg['labels'] = flow_inkorg_wix_support_apply((array) $msg['labels'], $msg);
    }
    if (function_exists('flow_inkorg_form_answer_apply')) {
        $msg['labels'] = flow_inkorg_form_answer_apply((array) $msg['labels'], $msg);
    }
    if (function_exists('flow_inkorg_wix_known_product_apply')) {
        $msg['labels'] = flow_inkorg_wix_known_product_apply((array) $msg['labels'], $msg);
    }
    $forceThread = (string) ($in['thread_key'] ?? '');
    if ($dry) {
        $preview = $msg;
        $preview['thread_id'] = flow_inkorg_merge_redirect(flow_inkorg_thread_assign($preview, flow_inkorg_messages(), $forceThread));

        return [
            'ok' => true,
            'dry' => 1,
            'would_send' => false,
            'written' => false,
            'duplicate' => false,
            'id' => $preview['id'],
            'thread_id' => (string) $preview['thread_id'],
            'labels' => $preview['labels'] ?? [],
            'message' => $preview,
        ];
    }
    $saved = null;
    $ingestStore = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($ingestStore instanceof FlowPdoInkorgStore && $forceThread !== '' && (string) ($msg['envelope_from'] ?? '') === '' && trim((string) ($msg['id'] ?? '')) !== '') {
        $msgId = (string) ($msg['id'] ?? '');
        $existing = $msgId !== '' ? ($ingestStore->messagesByIds([$msgId])[$msgId] ?? null) : null;
        if (is_array($existing)) {
            $saved = ['dup' => true, 'row' => $existing];
        } else {
            $msg['thread_id'] = flow_inkorg_merge_redirect($forceThread); // ihopslaget ärende: nya svar hamnar i det behållna
            $ingestStore->upsertMessage($msgId, $msg);
            $saved = ['dup' => false, 'row' => $msg];
        }
    }
    if ($saved === null) {
        $saved = flow_inkorg_locked('messages', function (?array $d) use ($msg, $forceThread) {
            $d = $d ?? ['messages' => []];
            foreach ($d['messages'] as $m) {
                if (($m['id'] ?? '') === $msg['id']) {
                    return [['dup' => true, 'row' => $m], null];
                }
            }
            $msg['thread_id'] = flow_inkorg_merge_redirect(flow_inkorg_thread_assign($msg, $d['messages'], $forceThread));
            $d['messages'][] = $msg;

            return [['dup' => false, 'row' => $msg], $d];
        });
    }
    if (!$saved['dup']) {
        flow_inkorg_thread_on_message($saved['row']);
        if (!empty($saved['row']['labels']['needs_human']) && function_exists('flow_inkorg_needs_human_note')) {
            flow_inkorg_needs_human_note((string) ($saved['row']['thread_id'] ?? ''), (array) $saved['row']['labels']);
        }
        if (function_exists('flow_inkorg_support_link_contact')) {
            try {
                flow_inkorg_support_link_contact($saved['row']);
            } catch (Throwable $e) {
                unset($e);
            }
        }
        $webshopKeepsAddress = function_exists('flow_webshop_mail_is_actionable') && flow_webshop_mail_is_actionable($saved['row']);
        if ((string) ($saved['row']['source'] ?? '') !== 'helpscout_import' && !$webshopKeepsAddress) {
            try {
                flow_inkorg_contact_from_message($saved['row']);
            } catch (Throwable $e) {
                // Kontakten är en bonus; mejlet är redan sparat.
            }
            if (function_exists('flow_inkorg_wix_bind_customer')) {
                try {
                    flow_inkorg_wix_bind_customer($saved['row']);
                } catch (Throwable $e) {
                    unset($e);
                }
            }
        }
    }
    return ['ok' => true, 'duplicate' => $saved['dup'], 'id' => $saved['row']['id'], 'thread_id' => $saved['row']['thread_id'] ?? '', 'labels' => $saved['row']['labels'] ?? []];
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'SQL saknas') {
            throw $e;
        }

        return ['ok' => false, 'error' => 'SQL saknas'];
    } finally {
        unset($GLOBALS['_FLOW_INGEST_DRY']);
    }
}

function flow_inkorg_message_needs_review(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if (!empty($labels['needs_review'])) {
        return true;
    }
    $reason = (string) ($labels['reason'] ?? '');

    return $reason === 'Behöver granskas' || str_starts_with($reason, 'Behöver granskas');
}

function flow_inkorg_product_from_tags(array $tagIds): string
{
    $known = flow_inkorg_tags();
    $names = [];
    foreach (['sol', 'batteri', 'elbilsladdare'] as $id) {
        if (in_array($id, array_map('strval', $tagIds), true)) {
            $names[] = (string) ($known[$id]['name'] ?? $id);
        }
    }

    return implode(', ', $names);
}
