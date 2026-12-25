<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
if (is_file(__DIR__ . '/kontakter_mailbox.php')) {
    require_once __DIR__ . '/kontakter_mailbox.php';
}

/**
 * inbox.history_export / inkorg.history_export.
 * Läser en sida av Historikens Help Scout-arkiv. Skriver inte och skickar inte.
 */

/**
 * @param array<string, mixed> $input
 * @return array{error:string,companies:list<string>,label:string}
 */
function flow_inkorg_history_export_companies(array $input): array
{
    $parsed = flow_kontakter_mailbox_companies($input);
    if ($parsed['error'] !== '') {
        return ['error' => $parsed['error'], 'companies' => [], 'label' => ''];
    }
    $offices = $parsed['companies'];
    $label = count($offices) > 1 ? 'all' : (string) ($offices[0] ?? '');
    $query = [];
    foreach ($offices as $office) {
        $query[] = $office;
        if ($office === 'branch') {
            $query[] = 'branch';
        }
    }

    return ['error' => '', 'companies' => array_values(array_unique($query)), 'label' => $label];
}

function flow_inkorg_history_export_limit(array $input): int
{
    if (function_exists('flow_kontakter_export_limit')) {
        return flow_kontakter_export_limit($input);
    }
    if (!array_key_exists('limit', $input) || $input['limit'] === '' || $input['limit'] === null) {
        return 100;
    }
    $n = (int) $input['limit'];
    if ($n < 1) {
        return 100;
    }

    return min(200, $n);
}

function flow_inkorg_history_export_since(array $input): ?int
{
    $raw = trim((string) ($input['since'] ?? ''));
    if ($raw === '') {
        return null;
    }
    if (function_exists('flow_kontakter_export_time')) {
        return flow_kontakter_export_time($raw);
    }
    $ts = strtotime($raw);

    return $ts === false ? null : $ts;
}

function flow_inkorg_history_export_skip_addressed(array $input): bool
{
    if (!array_key_exists('skip_hs_addressed', $input)) {
        return false;
    }
    $value = $input['skip_hs_addressed'];

    return $value === true || $value === 1 || $value === '1' || $value === 'true';
}

/** @param array<string, true> $seen */
function flow_inkorg_history_export_fresh(array &$seen, string $id): bool
{
    if ($id === '' || isset($seen[$id])) {
        return false;
    }
    $seen[$id] = true;

    return true;
}

/** @param array<string, mixed> $row */
function flow_inkorg_history_export_addressed(array $row): bool
{
    $street = trim((string) ($row['street'] ?? ''));
    $postal = trim((string) ($row['postal_code'] ?? $row['postal'] ?? ''));
    $town = trim((string) ($row['city'] ?? $row['town'] ?? ''));
    if ($street === '' || $postal === '' || $town === '') {
        return false;
    }
    if (function_exists('flow_kontakt_address_parts')) {
        return (string) (flow_kontakt_address_parts($street)['number'] ?? '') !== '';
    }

    return preg_match('/\d/u', $street) === 1;
}

/** @param array<string, mixed> $message */
function flow_inkorg_history_export_incoming(array $message): bool
{
    if (!empty($message['internal_note']) || !empty($message['is_note'])) {
        return false;
    }
    $type = strtolower(trim((string) ($message['hs_thread_type'] ?? $message['type'] ?? '')));
    if (in_array($type, ['note', 'message', 'reply', 'out'], true)) {
        return false;
    }
    $source = (string) ($message['source'] ?? '');

    return !str_starts_with($source, 'outbound-');
}

/** @param array<string, mixed> $message */
function flow_inkorg_history_export_own(array $message): bool
{
    $meta = flow_kontakter_mailbox_sender($message);
    $email = $meta['sender_email'];
    if ($email === '') {
        $email = trim((string) ($message['from'] ?? ''));
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return true;
    }

    return flow_kontakter_mailbox_own_sender($email);
}

/**
 * Kundtext. Citat tas bort, signaturen lämnas, personnummer döljs.
 * Högst 3000 tecken. Skanningen i flow_inkorg_clean_message läser hela
 * live-inkorgen och kan skriva cache, så lätt-tvätten körs utan den.
 *
 * @param array<string, mixed> $message
 */
function flow_inkorg_history_export_body(array $message): string
{
    $raw = '';
    if (is_array($message['body'] ?? null)) {
        $raw = (string) ($message['body']['content'] ?? '');
    } elseif (is_string($message['body'] ?? null)) {
        $raw = $message['body'];
    }
    if (trim($raw) === '') {
        $raw = (string) ($message['body_text'] ?? $message['bodyPreview'] ?? '');
    }
    $text = flow_kontakter_mailbox_html_to_text($raw);
    $text = flow_kontakter_mailbox_cut_quotes($text);
    $text = flow_kontakter_mailbox_plain($text, 8000);
    if (function_exists('flow_inkorg_strip_hs_junk')) {
        $text = flow_inkorg_strip_hs_junk($text);
    }
    $copy = $message;
    $copy['body'] = $text;
    if (function_exists('flow_inkorg_clean_prepared')) {
        $text = flow_inkorg_clean_prepared($copy);
    } elseif (function_exists('flow_inkorg_clean_message')) {
        $text = flow_inkorg_clean_message($copy, 'lätt');
    }
    if (function_exists('flow_inkorg_clean_collapse')) {
        $text = flow_inkorg_clean_collapse($text);
    }
    if (function_exists('flow_inkorg_text_hide_pnr')) {
        $text = flow_inkorg_text_hide_pnr($text);
    }
    $cap = defined('FLOW_MAILBOX_EXPORT_CAP') ? (int) FLOW_MAILBOX_EXPORT_CAP : 3000;

    return flow_kontakter_mailbox_clip(trim($text), $cap);
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, list<string>> $byEmail
 * @param array<string, list<string>> $byPhone
 * @param array<string, array<string, mixed>> $contacts
 * @param array<string, bool> $openCache
 * @return array<string, mixed>|null
 */
function flow_inkorg_history_export_thread(array $thread, ?int $since, bool $skipAddressed, array $byEmail, array $byPhone, array $contacts, array &$openCache): ?array
{
    $messages = [];
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (!is_array($message) || !flow_inkorg_history_export_incoming($message)) {
            continue;
        }
        if (flow_inkorg_history_export_own($message)) {
            continue;
        }
        if (flow_kontakter_mailbox_is_auto($message)) {
            continue;
        }
        $body = flow_inkorg_history_export_body($message);
        if (flow_kontakter_mailbox_is_bulk($message, $body)) {
            continue;
        }
        if (trim($body) === '') {
            continue;
        }
        $meta = flow_kontakter_mailbox_sender($message);
        $at = $meta['received_at'] !== '' ? $meta['received_at'] : trim((string) ($message['received_at'] ?? ''));
        $messages[] = [
            'body' => $body,
            'sender_email' => $meta['sender_email'],
            'sender_name' => $meta['sender_name'],
            'subject' => $meta['subject'] !== '' ? $meta['subject'] : trim((string) ($message['subject'] ?? '')),
            'received_at' => $at,
        ];
    }
    if ($messages === []) {
        return null;
    }
    usort($messages, static function (array $a, array $b): int {
        return strcmp((string) $a['received_at'], (string) $b['received_at']);
    });
    $last = $messages[count($messages) - 1];
    $received = (string) $last['received_at'];
    if ($since !== null) {
        $at = strtotime($received);
        if ($at === false || $at < $since) {
            return null;
        }
    }
    $parts = [];
    foreach ($messages as $message) {
        $parts[] = (string) $message['body'];
    }
    $cap = defined('FLOW_MAILBOX_EXPORT_CAP') ? (int) FLOW_MAILBOX_EXPORT_CAP : 3000;
    $body = flow_kontakter_mailbox_clip(trim(implode("\n\n", $parts)), $cap);
    if ($body === '') {
        return null;
    }
    $contactId = trim((string) ($thread['contact_id'] ?? ''));
    if ($contactId === '') {
        $contactId = flow_kontakter_mailbox_match_contact((string) $last['sender_email'], $body, $byEmail, $byPhone);
    }
    $row = $contactId !== '' && isset($contacts[$contactId]) ? $contacts[$contactId] : [];
    $addressed = $row !== [] && flow_inkorg_history_export_addressed($row);
    if ($skipAddressed && $addressed) {
        return null;
    }
    if ($contactId !== '' && !array_key_exists($contactId, $openCache)) {
        $openCache[$contactId] = flow_kontakter_mailbox_open_order($contactId);
    }
    $subject = (string) $last['subject'];
    if (function_exists('flow_inkorg_text_hide_pnr')) {
        $subject = flow_inkorg_text_hide_pnr($subject);
    }

    return [
        'case_id' => (string) ($thread['id'] ?? ''),
        'company' => (string) ($thread['company'] ?? ''),
        'sender_email' => (string) $last['sender_email'],
        'sender_name' => (string) $last['sender_name'],
        'subject' => $subject,
        'received_at' => $received,
        'body_text' => $body,
        'matched_contact_id' => $contactId !== '' ? $contactId : null,
        'open_order' => $contactId !== '' && !empty($openCache[$contactId]),
        'hs_addressed' => $addressed,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_history_export(array $input): array
{
    if (!function_exists('flow_kontakter_mailbox_companies')) {
        return ['ok' => false, 'error' => 'not_found', 'status' => 400];
    }
    $companies = flow_inkorg_history_export_companies($input);
    if ($companies['error'] !== '') {
        return ['ok' => false, 'error' => $companies['error'], 'status' => 400];
    }
    $sinceRaw = trim((string) ($input['since'] ?? ''));
    $since = flow_inkorg_history_export_since($input);
    if ($sinceRaw !== '' && $since === null) {
        return ['ok' => false, 'error' => 'since är ogiltigt.', 'status' => 400];
    }
    $limit = flow_inkorg_history_export_limit($input);
    $offset = max(0, (int) ($input['offset'] ?? 0));
    $skipAddressed = flow_inkorg_history_export_skip_addressed($input);
    $pdo = function_exists('flow_hs_import_store_pdo') ? flow_hs_import_store_pdo(false) : null;
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas', 'status' => 503];
    }
    $total = function_exists('flow_hs_import_historik_count_noddl')
        ? flow_hs_import_historik_count_noddl($pdo, $companies['companies'])
        : 0;
    $keys = function_exists('flow_hs_import_historik_keys')
        ? flow_hs_import_historik_keys($pdo, $companies['companies'], $limit, '', '', '', false, $offset)
        : [];
    $scanned = count($keys);
    $next = $offset + $scanned;
    if ($offset >= $total) {
        $next = $total;
    } elseif ($next > $total) {
        $next = $total;
    }
    [$byEmail, $byPhone] = flow_kontakter_mailbox_contact_indexes();
    $contacts = [];
    if (function_exists('flow_kontakter_load')) {
        foreach (flow_kontakter_load() as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? $key);
            if ($id !== '') {
                $contacts[$id] = $row;
            }
        }
    }
    $seen = [];
    $threads = [];
    $openCache = [];
    foreach ($keys as $key) {
        $id = (string) ($key['id'] ?? '');
        if (!flow_inkorg_history_export_fresh($seen, $id)) {
            continue;
        }
        if (!function_exists('flow_hs_import_read_conv') || !function_exists('flow_hs_import_thread_from_conv')) {
            continue;
        }
        $conv = flow_hs_import_read_conv($id);
        if (!is_array($conv)) {
            continue;
        }
        $thread = flow_hs_import_thread_from_conv($conv);
        if (!is_array($thread)) {
            continue;
        }
        $company = (string) ($thread['company'] ?? '');
        if (!in_array($company, flow_company_scan_ids(), true)) {
            $stored = trim((string) ($conv['company'] ?? ''));
            if ($stored !== '') {
                $thread['company'] = $stored;
            }
        }
        $row = flow_inkorg_history_export_thread($thread, $since, $skipAddressed, $byEmail, $byPhone, $contacts, $openCache);
        if ($row === null) {
            continue;
        }
        $threads[] = $row;
    }

    return [
        'ok' => true,
        'company' => $companies['label'],
        'offset' => $offset,
        'limit' => $limit,
        'total' => $total,
        'returned' => count($threads),
        'next_offset' => $next,
        'threads' => $threads,
        'status' => 200,
    ];
}
