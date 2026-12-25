<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Brevlåda för kontakter. Läser samma inkorg som backfill.
 * HTML blir text, citerad historik tas bort, signaturen lämnas kvar.
 * Ingen skrivning och inget utskick.
 */

const FLOW_MAILBOX_BODY_CAP = 4000;
const FLOW_MAILBOX_EXPORT_CAP = 3000;
const FLOW_MAILBOX_STORE_CAP = 4300;

/** @param mixed $from @return array{name:string,email:string} */
function flow_kontakter_mailbox_parse_from(mixed $from): array
{
    if (is_array($from)) {
        $block = $from['emailAddress'] ?? $from['email_address'] ?? $from;
        if (is_array($block)) {
            return [
                'name' => trim((string) ($block['name'] ?? '')),
                'email' => trim((string) ($block['address'] ?? $block['email'] ?? '')),
            ];
        }

        return ['name' => '', 'email' => ''];
    }
    $raw = trim((string) $from);
    if ($raw === '' || strcasecmp($raw, 'Array') === 0) {
        return ['name' => '', 'email' => ''];
    }
    if (preg_match('/^(.*?)<([^<>]+)>\s*$/u', $raw, $m) === 1) {
        return ['name' => trim($m[1], " \t\"'"), 'email' => trim($m[2])];
    }
    if (str_contains($raw, '@')) {
        return ['name' => '', 'email' => $raw];
    }

    return ['name' => $raw, 'email' => ''];
}

/** @param array<string, mixed> $message @return array{sender_name:string,sender_email:string,subject:string,received_at:string,conversation_id:string} */
function flow_kontakter_mailbox_sender(array $message): array
{
    $name = '';
    $email = '';
    foreach (['from', 'sender'] as $key) {
        if (!array_key_exists($key, $message)) {
            continue;
        }
        $parsed = flow_kontakter_mailbox_parse_from($message[$key]);
        if ($name === '' && $parsed['name'] !== '' && strcasecmp($parsed['name'], 'Array') !== 0) {
            $name = $parsed['name'];
        }
        if ($email === '' && $parsed['email'] !== '') {
            $email = $parsed['email'];
        }
    }
    if ($name === '') {
        $fallback = trim((string) ($message['from_name'] ?? ''));
        if ($fallback !== '' && strcasecmp($fallback, 'Array') !== 0) {
            $name = $fallback;
        }
    }
    if ($email === '') {
        $email = trim((string) ($message['from_email'] ?? ''));
    }
    if (function_exists('flow_kontakt_email')) {
        $email = flow_kontakt_email($email);
    } else {
        $email = strtolower(trim($email));
    }

    return [
        'sender_name' => $name,
        'sender_email' => $email,
        'subject' => trim((string) ($message['subject'] ?? '')),
        'received_at' => trim((string) ($message['receivedDateTime'] ?? $message['received_at'] ?? '')),
        'conversation_id' => trim((string) ($message['conversationId'] ?? $message['conversation_id'] ?? '')),
    ];
}

/**
 * Första riktiga meddelandet i en rad. Graph-raden är själv meddelandet.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_kontakter_mailbox_primary(array $row): array
{
    $messages = is_array($row['messages'] ?? null) ? $row['messages'] : [];
    foreach ($messages as $message) {
        if (is_array($message) && empty($message['is_note'])) {
            return $message;
        }
    }

    return $row;
}

/** @param array<string, mixed> $row @return array{sender_name:string,sender_email:string,subject:string,received_at:string,conversation_id:string} */
function flow_kontakter_mailbox_meta(array $row): array
{
    $message = flow_kontakter_mailbox_primary($row);
    $meta = flow_kontakter_mailbox_sender($message);
    if ($meta['subject'] === '') {
        $meta['subject'] = trim((string) ($row['subject'] ?? ''));
    }
    if ($meta['received_at'] === '') {
        $meta['received_at'] = trim((string) ($row['receivedDateTime'] ?? $row['received_at'] ?? ''));
    }
    if ($meta['conversation_id'] === '') {
        $meta['conversation_id'] = trim((string) ($row['conversationId'] ?? $row['conversation_id'] ?? ''));
    }
    $meta['sender_name'] = flow_kontakter_mailbox_clip($meta['sender_name'], 191);
    $meta['sender_email'] = flow_kontakter_mailbox_clip($meta['sender_email'], 191);
    $meta['subject'] = flow_kontakter_mailbox_clip($meta['subject'], 500);
    $meta['received_at'] = flow_kontakter_mailbox_clip($meta['received_at'], 40);
    $meta['conversation_id'] = flow_kontakter_mailbox_clip($meta['conversation_id'], 255);

    return $meta;
}

function flow_kontakter_mailbox_clip(string $text, int $max): string
{
    if ($max < 1 || $text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max, 'UTF-8');
    }
    if (strlen($text) <= $max) {
        return $text;
    }

    return substr($text, 0, $max);
}

function flow_kontakter_mailbox_quote_header(string $line): bool
{
    $t = trim($line);
    if ($t === '') {
        return false;
    }
    if (preg_match('/^-{2,}\s*(?:ursprungligt meddelande|original message|forwarded message|vidarebefordrat meddelande)\s*-{0,}$/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/\d{1,2}\s+\p{L}{2,12}\.?\s+\d{4}\s+kl\.?\s+\d{1,2}[:.]\d{2}.+\bskrev\b/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^den\s+\d{1,2}\s+\p{L}{2,12}\.?\s+\d{4}.+\bskrev\b/iu', $t) === 1) {
        return true;
    }

    return preg_match('/^on\s+.{0,180}\bwrote\s*:?\s*$/iu', $t) === 1;
}

/** @param list<string> $lines */
function flow_kontakter_mailbox_quote_start(array $lines): int
{
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $t = trim((string) $lines[$i]);
        if (flow_kontakter_mailbox_quote_header($t)) {
            return $i;
        }
        if (preg_match('/^(?:från|from)\s*:/iu', $t) !== 1) {
            continue;
        }
        $window = '';
        for ($j = $i + 1; $j < min($n, $i + 7); $j++) {
            $window .= "\n" . trim((string) $lines[$j]);
        }
        if (preg_match('/^(?:skickat|sent|till|to|ämne|subject|datum|date)\s*:/imu', $window) === 1) {
            return $i;
        }
    }

    return $n;
}

function flow_kontakter_mailbox_cut_quotes(string $text): string
{
    $text = str_replace("\r", '', $text);
    $lines = preg_split("/\n/", $text) ?: [];
    $cut = flow_kontakter_mailbox_quote_start($lines);
    $kept = [];
    for ($i = 0; $i < $cut; $i++) {
        if (preg_match('/^\s*>/', (string) $lines[$i]) === 1) {
            continue;
        }
        $kept[] = (string) $lines[$i];
    }
    $text = implode("\n", $kept);
    $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

    return trim($text);
}

function flow_kontakter_mailbox_dom_text(DOMNode $node): string
{
    $out = '';
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMText) {
            $out .= $child->nodeValue;
            continue;
        }
        if (!$child instanceof DOMElement) {
            continue;
        }
        $name = strtolower($child->nodeName);
        if ($name === 'br') {
            $out .= "\n";
            continue;
        }
        $inner = flow_kontakter_mailbox_dom_text($child);
        if (in_array($name, ['p', 'div', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'blockquote', 'table'], true)) {
            $out .= "\n" . $inner . "\n";
        } elseif ($name === 'td' || $name === 'th') {
            $out .= $inner . "\t";
        } else {
            $out .= $inner;
        }
    }

    return $out;
}

function flow_kontakter_mailbox_element_is_quote(DOMElement $el): bool
{
    $class = ' ' . strtolower($el->getAttribute('class')) . ' ';
    if (str_contains($class, ' gmail_quote ') || str_contains($class, ' moz-cite-prefix ') || str_contains($class, ' yahoo_quoted ')) {
        return true;
    }
    if (strcasecmp($el->getAttribute('id'), 'divRplyFwdMsg') === 0 || strcasecmp($el->getAttribute('id'), 'appendonsend') === 0) {
        return true;
    }
    if (strtolower($el->nodeName) !== 'blockquote') {
        return false;
    }
    $head = trim((string) $el->textContent);
    if (function_exists('mb_substr')) {
        $head = mb_substr($head, 0, 240, 'UTF-8');
    } else {
        $head = substr($head, 0, 240);
    }

    return flow_kontakter_mailbox_quote_header($head) || str_starts_with(ltrim((string) $el->textContent), '>');
}

function flow_kontakter_mailbox_html_to_text(string $html): string
{
    $html = str_replace("\0", '', $html);
    if (!preg_match('/<[a-z!\/]/i', $html)) {
        return $html;
    }
    $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    if (class_exists('DOMDocument')) {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($loaded) {
            $xpath = new DOMXPath($dom);
            $nodes = $xpath->query('//blockquote|//*[@id="divRplyFwdMsg" or @id="appendonsend"]|//*[contains(@class,"gmail_quote") or contains(@class,"moz-cite-prefix") or contains(@class,"yahoo_quoted")]');
            if ($nodes instanceof DOMNodeList) {
                $drop = [];
                foreach ($nodes as $node) {
                    if ($node instanceof DOMElement && flow_kontakter_mailbox_element_is_quote($node)) {
                        $drop[] = $node;
                    }
                }
                foreach ($drop as $node) {
                    if ($node->parentNode !== null) {
                        $node->parentNode->removeChild($node);
                    }
                }
            }
            $body = $dom->getElementsByTagName('body')->item(0);
            $text = $body instanceof DOMNode ? flow_kontakter_mailbox_dom_text($body) : '';
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $text;
        }
    }
    $html = preg_replace('#<blockquote\b[^>]*>.*?</blockquote>#is', '', $html) ?? $html;
    $html = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<\/\s*(?:p|div|tr|h[1-6]|li|table)\s*>/i', "\n", $html) ?? $html;
    $html = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return $html;
}

function flow_kontakter_mailbox_plain(string $raw, int $cap): string
{
    $raw = str_replace("\r", '', $raw);
    $text = flow_kontakter_mailbox_html_to_text($raw);
    $text = flow_kontakter_mailbox_cut_quotes($text);
    if ($cap < 1) {
        return '';
    }

    return flow_kontakter_mailbox_clip($text, $cap);
}

/** @param array<string, mixed> $message */
function flow_kontakter_mailbox_body(array $message, int $cap): string
{
    $content = '';
    if (is_array($message['body'] ?? null)) {
        $content = (string) ($message['body']['content'] ?? '');
    } elseif (is_string($message['body'] ?? null)) {
        $content = $message['body'];
    }
    $text = trim($content) !== '' ? flow_kontakter_mailbox_plain($content, $cap) : '';
    if ($text === '') {
        $preview = (string) ($message['body_text'] ?? '');
        if (trim($preview) === '') {
            $preview = (string) ($message['bodyPreview'] ?? '');
        }
        $text = flow_kontakter_mailbox_plain($preview, $cap);
    }

    return $text;
}

/** @param array<string, mixed> $message @return array<string, string> */
function flow_kontakter_mailbox_headers(array $message): array
{
    $raw = $message['internetMessageHeaders'] ?? $message['headers'] ?? [];
    $out = [];
    if (!is_array($raw)) {
        return $out;
    }
    if (array_is_list($raw)) {
        foreach ($raw as $header) {
            if (!is_array($header)) {
                continue;
            }
            $name = strtolower(trim((string) ($header['name'] ?? '')));
            if ($name === '') {
                continue;
            }
            $out[$name] = trim((string) ($header['value'] ?? ''));
        }

        return $out;
    }
    foreach ($raw as $name => $value) {
        $key = strtolower(trim((string) $name));
        if ($key === '') {
            continue;
        }
        $out[$key] = is_scalar($value) ? trim((string) $value) : '';
    }

    return $out;
}

function flow_kontakter_mailbox_own_sender(string $email): bool
{
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower(trim($email));
    if ($email === '') {
        return false;
    }
    if (function_exists('flow_kontakter_backfill_is_own_email') && flow_kontakter_backfill_is_own_email($email)) {
        return true;
    }
    $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

    $own = flow_company_domains();
    $own[] = flow_platform_domain();

    return in_array($domain, array_map('strtolower', $own), true);
}

/** @param array<string, mixed> $message */
function flow_kontakter_mailbox_is_bulk(array $message, string $text): bool
{
    $headers = flow_kontakter_mailbox_headers($message);
    if (trim((string) ($headers['list-unsubscribe'] ?? '')) !== '') {
        return true;
    }
    $hay = $text . "\n" . (string) ($message['subject'] ?? '');

    return preg_match('/\b(?:unsubscribe|avregistrera(?:\s+dig)?|avprenumerera|list-unsubscribe)\b/iu', $hay) === 1;
}

/** @param array<string, mixed> $message */
function flow_kontakter_mailbox_is_auto(array $message): bool
{
    $headers = flow_kontakter_mailbox_headers($message);
    $submitted = strtolower(trim((string) ($headers['auto-submitted'] ?? '')));
    if ($submitted !== '' && $submitted !== 'no') {
        return true;
    }
    if (trim((string) ($headers['x-autoreply'] ?? '')) !== '' || trim((string) ($headers['x-auto-response-suppress'] ?? '')) !== '') {
        return true;
    }
    $subject = trim((string) ($message['subject'] ?? ''));

    return preg_match('/^(?:automatic reply|auto(?:svar|reply)|out of office|frånvaro(?:meddelande)?|semester)\b/iu', $subject) === 1;
}

function flow_kontakter_mailbox_message_id(array $message): string
{
    foreach (['id', 'internetMessageId', 'item_id'] as $key) {
        $value = trim((string) ($message[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

/**
 * @param array<string, mixed> $input
 * @return array{error:string,companies:list<string>}
 */
function flow_kontakter_mailbox_companies(array $input): array
{
    if (function_exists('flow_kontakter_backfill_companies')) {
        return flow_kontakter_backfill_companies($input);
    }
    $raw = $input['company'] ?? $input['bolag'] ?? $input['co'] ?? '';
    if (is_array($raw) || is_object($raw)) {
        return ['error' => 'Bolaget är ogiltigt.', 'companies' => []];
    }
    $text = strtolower(trim((string) $raw));
    $text = strtr($text, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    if ($text === 'all' || $text === 'alla' || $text === 'bada' || $text === 'both') {
        return ['error' => '', 'companies' => flow_company_ids()];
    }
    $office = function_exists('flow_normalize_company') ? flow_normalize_company($text) : null;
    if (!flow_company_is($office)) {
        return ['error' => 'Bolaget är ogiltigt.', 'companies' => []];
    }

    return ['error' => '', 'companies' => [$office]];
}

/** @return array{0:array<string, list<string>>,1:array<string, list<string>>} */
function flow_kontakter_mailbox_contact_indexes(): array
{
    $byEmail = [];
    $byPhone = [];
    if (!function_exists('flow_kontakter_load')) {
        return [$byEmail, $byPhone];
    }
    foreach (flow_kontakter_load() as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? $key);
        if ($id === '') {
            continue;
        }
        $emails = function_exists('flow_kontakt_row_email_keys') ? flow_kontakt_row_email_keys($row) : [];
        foreach ($emails as $email) {
            $byEmail[(string) $email][] = $id;
        }
        $phones = [];
        if (function_exists('flow_kontakt_row_phone')) {
            $phones[] = (string) flow_kontakt_row_phone($row);
        }
        foreach (['phone', 'phone2'] as $col) {
            $phones[] = (string) ($row[$col] ?? '');
        }
        foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $phones[] = (string) ($owner['phone'] ?? '');
            }
        }
        foreach ($phones as $phone) {
            $norm = function_exists('flow_norm_phone') ? flow_norm_phone($phone) : trim($phone);
            if ($norm !== '') {
                $byPhone[$norm][] = $id;
            }
        }
    }
    foreach ($byEmail as $email => $ids) {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        $byEmail[$email] = $ids;
    }
    foreach ($byPhone as $phone => $ids) {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        $byPhone[$phone] = $ids;
    }

    return [$byEmail, $byPhone];
}

/** @param array<string, list<string>> $index */
function flow_kontakter_mailbox_pick(array $index, string $key): string
{
    $ids = $index[$key] ?? [];

    return (string) ($ids[0] ?? '');
}

function flow_kontakter_mailbox_order_closed(array $row): bool
{
    foreach (['cancelled', 'canceled', 'makulerad'] as $key) {
        if (!empty($row[$key])) {
            return true;
        }
    }
    $status = strtolower(trim((string) ($row['status'] ?? '')));
    if (in_array($status, ['cancelled', 'canceled', 'avbokad', 'makulerad', 'deleted'], true)) {
        return true;
    }
    if (!empty($row['allt_klart'])) {
        return true;
    }
    $klart = $row['klart'] ?? null;
    if ($klart === true || $klart === 1 || $klart === '1') {
        return true;
    }
    if (function_exists('flow_ordrar_allt_klart')) {
        try {
            if (flow_ordrar_allt_klart($row)) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }
    }

    return false;
}

function flow_kontakter_mailbox_open_order(string $contactId): bool
{
    if ($contactId === '' || !function_exists('flow_purchase_all')) {
        return false;
    }
    try {
        $orders = flow_purchase_all();
    } catch (Throwable) {
        return false;
    }
    foreach ($orders as $row) {
        if (!is_array($row) || (string) ($row['contact_id'] ?? '') !== $contactId) {
            continue;
        }
        if (!flow_kontakter_mailbox_order_closed($row)) {
            return true;
        }
    }

    return false;
}

/** @param array<string, list<string>> $byEmail @param array<string, list<string>> $byPhone */
function flow_kontakter_mailbox_match_contact(string $email, string $body, array $byEmail, array $byPhone): string
{
    if ($email !== '') {
        $hit = flow_kontakter_mailbox_pick($byEmail, $email);
        if ($hit !== '') {
            return $hit;
        }
    }
    if ($body === '' || !function_exists('flow_norm_phone')) {
        return '';
    }
    if (preg_match_all('/(?:\+46|0046|0)\s*[1-9](?:[\s\-]*\d){6,10}/u', $body, $found) < 1) {
        return '';
    }
    foreach ($found[0] as $raw) {
        $phone = flow_norm_phone((string) $raw);
        if ($phone === '') {
            continue;
        }
        if (function_exists('flow_kontakter_backfill_is_own_phone') && flow_kontakter_backfill_is_own_phone($phone)) {
            continue;
        }
        $hit = flow_kontakter_mailbox_pick($byPhone, $phone);
        if ($hit !== '') {
            return $hit;
        }
    }

    return '';
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_mailbox_export(array $input): array
{
    $companies = flow_kontakter_mailbox_companies($input);
    if ($companies['error'] !== '') {
        return ['ok' => false, 'error' => $companies['error']];
    }
    $limit = function_exists('flow_kontakter_export_limit') ? flow_kontakter_export_limit($input) : 100;
    $offset = max(0, (int) ($input['offset'] ?? 0));
    $since = null;
    if (trim((string) ($input['since'] ?? '')) !== '') {
        $since = function_exists('flow_kontakter_export_time')
            ? flow_kontakter_export_time((string) $input['since'])
            : strtotime((string) $input['since']);
        if ($since === false || $since === null) {
            return ['ok' => false, 'error' => 'since är ogiltigt.'];
        }
    }
    $injected = is_array($GLOBALS['_FLOW_BACKFILL_MAILBOX'] ?? null);
    $errors = [];
    $rows = [];
    foreach ($companies['companies'] as $company) {
        if (!function_exists('flow_kontakter_backfill_read_mailbox')) {
            $errors[$company] = 'Brevlådan svarade inte.';
            continue;
        }
        $page = $injected
            ? flow_kontakter_backfill_read_mailbox($company, 0, 100000)
            : flow_kontakter_backfill_read_mailbox($company, $offset, $limit);
        if (!empty($page['error'])) {
            $errors[$company] = (string) $page['error'];
            continue;
        }
        foreach (is_array($page['rows'] ?? null) ? $page['rows'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (trim((string) ($row['company'] ?? '')) === '') {
                $row['company'] = $company;
            }
            $rows[] = $row;
        }
    }
    [$byEmail, $byPhone] = flow_kontakter_mailbox_contact_indexes();
    $kept = [];
    $seen = [];
    foreach ($rows as $row) {
        $message = flow_kontakter_mailbox_primary($row);
        $meta = flow_kontakter_mailbox_meta($row);
        $id = flow_kontakter_mailbox_message_id($message);
        if ($id === '') {
            $id = flow_kontakter_mailbox_message_id($row);
        }
        $dedupe = (string) ($row['company'] ?? '') . '|' . $id;
        if ($id !== '' && isset($seen[$dedupe])) {
            continue;
        }
        if ($id !== '') {
            $seen[$dedupe] = true;
        }
        if (flow_kontakter_mailbox_own_sender($meta['sender_email'])) {
            continue;
        }
        if (flow_kontakter_mailbox_is_auto($message) || flow_kontakter_mailbox_is_auto($row)) {
            continue;
        }
        $body = flow_kontakter_mailbox_body($message, FLOW_MAILBOX_EXPORT_CAP);
        if (flow_kontakter_mailbox_is_bulk($message, $body) || flow_kontakter_mailbox_is_bulk($row, $body)) {
            continue;
        }
        if ($since !== null) {
            $at = strtotime($meta['received_at']);
            if ($at === false || $at < $since) {
                continue;
            }
        }
        $contactId = flow_kontakter_mailbox_match_contact($meta['sender_email'], $body, $byEmail, $byPhone);
        $kept[] = [
            'item_or_message_id' => $id,
            'company' => (string) ($row['company'] ?? ''),
            'sender_email' => $meta['sender_email'],
            'sender_name' => $meta['sender_name'],
            'subject' => $meta['subject'],
            'received_at' => $meta['received_at'],
            'conversation_id' => $meta['conversation_id'],
            'body_text' => $body,
            'matched_contact_id' => $contactId !== '' ? $contactId : null,
            'open_order' => $contactId !== '' && flow_kontakter_mailbox_open_order($contactId),
        ];
    }
    if ($injected) {
        $kept = array_slice($kept, $offset, $limit);
    }

    return [
        'ok' => true,
        'offset' => $offset,
        'limit' => $limit,
        'returned' => count($kept),
        'mailbox_errors' => $errors,
        'messages' => $kept,
    ];
}
