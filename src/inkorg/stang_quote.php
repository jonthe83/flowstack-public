<?php

declare(strict_types=1);

/**
 * Stängning efter utskick och bolag via kontakt.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Offert via samma spärr som send_quote. Träff, ingen träff, eller oläsbar källa.
 *
 * @param array<string,mixed> $thread
 * @return array{state:string}
 */
/**
 * Träff som bara matchar mottagarens adress räknas inte.
 * Inkorgen kräver kind offert. Skickat kräver produkt i ämnet eller en bilaga.
 * Help Scout-svar på adressen räknas inte.
 *
 * @param array<string, mixed> $row
 */
function flow_inkorg_close_quote_source_address_only(string $name, array $row): bool
{
    if (in_array($name, ['helpscout', 'helpscout_local'], true)) {
        return !empty($row['hit']);
    }
    if ($name === 'inbox') {
        return !empty($row['hit']) && empty($row['strong']);
    }
    if (!in_array($name, ['graph_search', 'graph_scan'], true) || empty($row['hit'])) {
        return false;
    }
    $product = function_exists('flow_inkorg_product_from_text')
        ? flow_inkorg_product_from_text((string) ($row['subject'] ?? ''))
        : '';

    return $product === '' && empty($row['has_attachments']);
}


/**
 * Vad remember ska skriva när ärendet stängs. Produkt och ett läsbart datum.
 * Anteckning och kind offert går före en Skickat-träff.
 *
 * @param array<string, mixed> $thread
 * @return array{name:string,date:string,product:string}
 */
function flow_inkorg_quote_close_basis(array $thread, string $offer): array
{
    $offerKey = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer);
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (!is_array($d) || (string) ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        $named = function_exists('flow_inkorg_quote_note_product')
            ? flow_inkorg_quote_note_product((string) ($d['body'] ?? ''))
            : '';
        if ($named === '') {
            continue;
        }
        $stamp = flow_auto_sent_stamp((string) ($d['created_at'] ?? ''));

        return [
            'name' => 'note',
            'date' => $stamp !== '' ? $stamp : flow_auto_sent_stamp(date('c')),
            'product' => $named,
        ];
    }
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m) || (string) ($m['kind'] ?? '') !== 'offert') {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        if (!str_starts_with($src, 'outbound')) {
            continue;
        }
        $got = function_exists('flow_auto_quote_message_offer') ? flow_auto_quote_message_offer($m) : '';
        $stamp = flow_auto_sent_stamp((string) ($m['received_at'] ?? ''));

        return [
            'name' => 'inbox',
            'date' => $stamp !== '' ? $stamp : flow_auto_sent_stamp(date('c')),
            'product' => $got !== '' ? $got : $offerKey,
        ];
    }
    $tid = trim((string) ($thread['id'] ?? ''));
    $queued = $tid !== '' && function_exists('flow_inkorg_quote_queue_product') ? flow_inkorg_quote_queue_product($tid) : '';
    if ($queued !== '') {
        $row = function_exists('flow_inkorg_case_quote_queue_row') ? flow_inkorg_case_quote_queue_row($tid) : null;
        $stamp = flow_auto_sent_stamp((string) (is_array($row) ? ($row['sent_at'] ?? '') : ''));

        return [
            'name' => 'mail_queue',
            'date' => $stamp !== '' ? $stamp : flow_auto_sent_stamp(date('c')),
            'product' => $queued,
        ];
    }
    $stamp = flow_auto_sent_stamp(date('c'));

    return [
        'name' => 'graph_search',
        'date' => $stamp,
        'product' => $offerKey,
    ];
}


/** Produktnyckel i «Offert (Produkt) skickad». Tomt om parentesen inte är en produkt. */
function flow_inkorg_quote_note_product(string $note): string
{
    if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)/u', $note, $m) !== 1) {
        return '';
    }
    $named = function_exists('flow_offer_product_family') ? flow_offer_product_family((string) $m[1]) : '';
    if ($named === '' && function_exists('flow_auto_quote_offer_key')) {
        $named = flow_auto_quote_offer_key((string) $m[1]);
    }

    return $named;
}


/** quote_sent på ärendet, eller i trådmeta när fältet saknas. */
function flow_inkorg_quote_mark_of(array $t): array
{
    if (array_key_exists('quote_sent', $t) && is_array($t['quote_sent']) && $t['quote_sent'] !== []) {
        return $t['quote_sent'];
    }
    if (!function_exists('flow_inkorg_thread_meta')) {
        return [];
    }
    $meta = flow_inkorg_thread_meta((string) ($t['id'] ?? ''));
    $mark = is_array($meta) ? ($meta['quote_sent'] ?? null) : null;

    return is_array($mark) ? $mark : [];
}


/**
 * yes: källa, datum och produkt, inte cache och inte hs_import.
 * uncertain: cachat, produktlöst, eller källa hs_import.
 * no: inget märke.
 */
function flow_inkorg_quote_mark_tier(array $mark): string
{
    if ($mark === []) {
        return 'no';
    }
    $source = trim((string) ($mark['source'] ?? ''));
    $cached = !empty($mark['cached']);
    $products = flow_quote_mark_product_set($mark);
    $has = $source !== ''
        || trim((string) ($mark['date'] ?? '')) !== ''
        || trim((string) ($mark['at'] ?? '')) !== ''
        || $cached
        || $products !== [];
    if (!$has) {
        return 'no';
    }
    if ($cached || $source === 'hs_import' || $products === []) {
        return 'uncertain';
    }

    return 'yes';
}


/** Produkt på en skickad offert i mail_queue för just det här ärendet. Tomt om raden saknas. */
function flow_inkorg_quote_queue_product(string $tid): string
{
    $tid = trim($tid);
    if ($tid === '') {
        return '';
    }
    $row = flow_inkorg_case_quote_queue_row($tid);
    if (!is_array($row)) {
        return '';
    }
    $raw = trim((string) ($row['product'] ?? ''));
    if ($raw === '') {
        return '';
    }
    $key = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($raw) : '';

    return $key !== '' ? $key : '';
}


/**
 * sent_log (inbox_sent) med kind offert för tråden.
 * Produkt är trådens klassning när den finns. Utan produkt och utan klassning räknas raden ändå när $want är tomt.
 */
function flow_inkorg_quote_sent_log_matches(string $tid, string $want, string $classified): bool
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inbox_sent_load')) {
        return false;
    }
    $hit = false;
    foreach (flow_inbox_sent_load() as $row) {
        if (!is_array($row) || (string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        // Predikatet bor i InboxSentDomain (samma boot som sent-loggen). Ladda den om den saknas, så dubblettspärren inte tystnar.
        if (!function_exists('flow_inkorg_resend_row_is_sent_quote') && is_file(dirname(__DIR__) . '/inbox_sent/InboxSentDomain.php')) {
            require_once dirname(__DIR__) . '/inbox_sent/InboxSentDomain.php';
        }
        if (!function_exists('flow_inkorg_resend_row_is_sent_quote') || !flow_inkorg_resend_row_is_sent_quote($row)) {
            continue;
        }
        $hit = true;
        break;
    }
    if (!$hit) {
        return false;
    }
    if ($want === '') {
        return true;
    }
    $classFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($classified) : '';
    $classified = $classFamily !== '' ? $classFamily : $classified;

    return $classified === '' || $classified === $want;
}


/**
 * Sparat bolag på påminnelsen, utan visningens standard hq.
 * Tom kolumn är tom. Bara ett uttryckligt hq håller kvar Huvudkontor.
 */
function flow_inkorg_reminder_stored_company(array $rem): string
{
    $raw = null;
    $id = (int) ($rem['id'] ?? 0);
    if ($id > 0 && function_exists('flow_store')) {
        try {
            $store = flow_store();
        } catch (Throwable) {
            $store = null;
        }
        if ($store instanceof FlowPdoStore) {
            try {
                $stmt = ReminderRepository::prepare($store->pdo(), 'r0ea6ed33d1');
                $stmt->execute([flow_tenant_param(), $id]);
                $got = $stmt->fetchColumn();
                if ($got !== false) {
                    $raw = $got === null ? '' : (string) $got;
                }
            } catch (Throwable) {
                $raw = null;
            }
        }
    }
    if ($raw === null) {
        $raw = array_key_exists('company', $rem) ? (string) $rem['company'] : '';
    }
    if (function_exists('flow_normalize_company')) {
        return (string) (flow_normalize_company($raw) ?? '');
    }

    return strtolower(trim($raw));
}


/**
 * Länkad kontakt, en gång per id i anropet. Anropas bara när mejlboxen inte redan är Filial.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_thread_contact_cached(array $t): ?array
{
    static $cache = [];
    static $epoch = -1;
    $now = (int) ($GLOBALS['_FLOW_KONTAKTER_EPOCH'] ?? 0);
    if ($now !== $epoch) {
        $cache = [];
        $epoch = $now;
    }
    $id = array_key_exists('contact_id', $t) ? trim((string) $t['contact_id']) : '';
    if ($id === '' && !array_key_exists('contact_id', $t)) {
        $tid = (string) ($t['id'] ?? '');
        if ($tid !== '' && function_exists('flow_inkorg_thread_meta')) {
            $id = trim((string) (flow_inkorg_thread_meta($tid)['contact_id'] ?? ''));
        }
    }
    if ($id === '') {
        return null;
    }
    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }
    $row = null;
    try {
        if (function_exists('flow_kontakt_get')) {
            $row = flow_kontakt_get($id);
        }
        if (!is_array($row) && function_exists('flow_kontakt_fetch')) {
            $row = flow_kontakt_fetch($id);
        }
    } catch (Throwable) {
        $row = null;
    }
    if (!is_array($row) && function_exists('flow_inkorg_contact')) {
        $inbox = flow_inkorg_contact($id);
        $row = is_array($inbox) ? $inbox : null;
    }
    $cache[$id] = is_array($row) ? $row : null;

    return $cache[$id];
}


/**
 * Riktig adress på länkad kontakt. Regionplatshållare räknas inte.
 *
 * @return array{postal:string,city:string,street:string,text:string}|null
 */
function flow_inkorg_thread_contact_place(array $t): ?array
{
    $contact = flow_inkorg_thread_contact_cached($t);
    if (!is_array($contact)) {
        return null;
    }
    $street = trim((string) ($contact['street'] ?? $contact['gata'] ?? $contact['address'] ?? ''));
    $postal = trim((string) ($contact['postal_code'] ?? $contact['postnummer'] ?? $contact['postnr'] ?? $contact['postal'] ?? ''));
    $city = trim((string) ($contact['city'] ?? $contact['ort'] ?? $contact['town'] ?? ''));
    if (function_exists('flow_kontakt_is_region_placeholder')
        && flow_kontakt_is_region_placeholder($postal, $city, $street, $contact)) {
        return null;
    }
    if ($street === '' && function_exists('flow_kontakt_query_region_placeholder')
        && flow_kontakt_query_region_placeholder(trim($postal . ' ' . $city), $contact) !== '') {
        return null;
    }
    if ($postal === '' && $city === '') {
        return null;
    }

    return [
        'postal' => $postal,
        'city' => $city,
        'street' => $street,
        'text' => trim($street . "\n" . $postal . ' ' . $city),
    ];
}


/**
 * Ett giltigt postnummer avgör ensamt, mot kundens regionbolag. Utan det bolaget är ingen ort regionen.
 * Ort används bara när postnumret saknas eller är ogiltigt. Gatan påverkar inte.
 */
function flow_inkorg_contact_place_is_branch(array $place): bool
{
    $postal = trim((string) ($place['postal'] ?? ''));
    $city = trim((string) ($place['city'] ?? ''));
    $region = function_exists('flow_ext_inkorg_place') ? (string) (flow_ext_inkorg_place('region_company') ?? '') : '';
    $digits = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : '';
    if (preg_match('/^\d{5}$/', $digits) === 1) {
        $n = (int) $digits;
        if (function_exists('flow_address_postal_ranges')) {
            if ($region === '') {
                return false;
            }
            foreach (flow_address_postal_ranges($region) as $range) {
                if ($n >= (int) $range[0] && $n <= (int) $range[1]) {
                    return true;
                }
            }

            return false;
        }
        $span = function_exists('flow_ext_inkorg_place') ? flow_ext_inkorg_place('postal_span') : null;

        return is_array($span) && isset($span[0], $span[1]) && $n >= (int) $span[0] && $n <= (int) $span[1];
    }
    if ($city === '') {
        return false;
    }
    if (function_exists('flow_inkorg_place_is_branch') && flow_inkorg_place_is_branch($city)) {
        return true;
    }
    if ($region !== '' && function_exists('flow_address_region_cities') && function_exists('flow_address_fold')) {
        $cities = flow_address_region_cities($region);
        if (isset($cities[flow_address_fold($city)])) {
            return true;
        }
    }

    return false;
}


/**
 * Köpt leads kundadress, bara postnummer och ort. null när leadet inte är köpt
 * eller adressen är tom. Då får den länkade kontakten användas.
 *
 * @return array{postal:string,city:string}|null
 */
function flow_inkorg_purchased_customer_place(array $msg): ?array
{
    if ($msg === []) {
        return null;
    }
    $portal = function_exists('flow_inkorg_purchase_portal_kind') ? flow_inkorg_purchase_portal_kind($msg) : '';
    $purchased = $portal !== '' || (function_exists('flow_lead_purchased') && flow_lead_purchased($msg));
    if (!$purchased || !function_exists('flow_lead_customer')) {
        return null;
    }
    $address = trim((string) (flow_lead_customer($msg)['address'] ?? ''));
    if ($address === '') {
        return null;
    }
    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($address)
        : ['postal' => '', 'city' => ''];
    $postal = trim((string) ($parsed['postal'] ?? ''));
    $city = trim((string) ($parsed['city'] ?? ''));
    if ($postal === '' && $city === '') {
        $city = $address;
    }

    return ['postal' => $postal, 'city' => $city];
}


/**
 * Sparat bolag när det är samma som ansvarigs bolag.
 * Samma regel som visningen, så förhandsvisning och utskick svarar lika.
 */
function flow_inkorg_thread_locked_company(array $t): string
{
    if (!empty($GLOBALS['_FLOW_THREAD_LOCKED_COMPANY'])) {
        return '';
    }
    if (!function_exists('flow_company_locked_match')) {
        $path = dirname(__DIR__) . '/company_realign.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
    if (!function_exists('flow_company_locked_match')) {
        return '';
    }
    $company = array_key_exists('company', $t) ? (string) $t['company'] : null;
    $assignee = array_key_exists('assignee', $t) ? (string) $t['assignee'] : null;
    $tid = trim((string) ($t['id'] ?? ''));
    if (($company === null || $assignee === null) && $tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        $GLOBALS['_FLOW_THREAD_LOCKED_COMPANY'] = true;
        try {
            $meta = flow_inkorg_thread_meta($tid);
        } catch (Throwable) {
            $meta = [];
        } finally {
            unset($GLOBALS['_FLOW_THREAD_LOCKED_COMPANY']);
        }
        if (!is_array($meta)) {
            $meta = [];
        }
        if ($company === null) {
            $company = (string) ($meta['company'] ?? '');
        }
        if ($assignee === null) {
            $assignee = (string) ($meta['assignee'] ?? '');
        }
    }

    return flow_company_locked_match((string) $company, (string) $assignee);
}
