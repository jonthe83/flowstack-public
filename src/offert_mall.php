<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Solcellsmallar (köpt lead och egen lead) som Notiser och offertutskick använder.
 * Transporten är Microsoft Graph. Den här filen skickar inget.
 */

/**
 * Köpt lead-källa enligt kundens krok `templates` offert_kopt_kalla (Flow: Hitta-solceller, bindestreck eller mellanslag,
 * valfri versalisering, inte varje sträng som bara innehåller «hitta»). Utan krok är ingen källa köpt.
 */
function flow_offert_is_hitta_solceller(mixed $source): bool
{
    if (is_array($source) || is_object($source)) {
        return false;
    }
    $raw = trim((string) $source);
    if ($raw === '') {
        return false;
    }
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower($raw, 'UTF-8')
        : strtolower($raw);
    $hook = function_exists('flow_ext_template') ? flow_ext_template('offert_kopt_kalla') : null;

    return is_callable($hook) && $hook($raw) === true;
}

/**
 * Källfält som offert-anropet kan skicka (Kundtjänst via samma POST).
 * Repot har ingen lista över andra köpta källor, så bara Hitta-solceller låses.
 *
 * @return list<string>
 */
function flow_offert_sources(array $opts): array
{
    $out = [];
    foreach (['source', 'kalla', 'källa', 'lead_source', 'ursprung'] as $key) {
        if (!array_key_exists($key, $opts) || is_array($opts[$key])) {
            continue;
        }
        $s = trim((string) $opts[$key]);
        if ($s !== '') {
            $out[] = $s;
        }
    }
    return $out;
}

/**
 * Köpt lead om anropet säger kopt/kop/bought/purchased, eller om källan är Hitta-solceller.
 * Saknad variant och variant eget blir ändå kopt när källan är Hitta-solceller.
 */
function flow_offert_variant(mixed $raw, mixed $source = null): string
{
    $sources = is_array($source) ? $source : [$source];
    foreach ($sources as $item) {
        if (flow_offert_is_hitta_solceller($item)) {
            return 'kopt';
        }
    }
    if (flow_offert_is_hitta_solceller($raw)) {
        return 'kopt';
    }
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) $raw), 'UTF-8')
        : strtolower(trim((string) $raw));
    $raw = strtr($raw, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    if (in_array($raw, ['kopt', 'kop', 'bought', 'purchased', 'kopth'], true)) {
        return 'kopt';
    }
    return 'eget';
}

/**
 * Lås Hitta-solceller till köpt mall även om variant saknas eller är eget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_offert_lock_hitta_variant(array $input): array
{
    foreach (flow_offert_sources($input) as $source) {
        if (flow_offert_is_hitta_solceller($source)) {
            $input['variant'] = 'kopt';
            return $input;
        }
    }
    return $input;
}

function flow_offert_first_name(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    $first = preg_split('/\s+/', $name)[0] ?? $name;
    return trim((string) $first);
}

function flow_offert_pick_text(array $opts, array $keys): string
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $opts) || is_array($opts[$key])) {
            continue;
        }
        $s = trim((string) $opts[$key]);
        if ($s !== '') {
            return $s;
        }
    }
    return '';
}

function flow_offert_pick_email(array $opts): string
{
    foreach (['email', 'to'] as $key) {
        if (!array_key_exists($key, $opts)) {
            continue;
        }
        $raw = $opts[$key];
        if (is_array($raw)) {
            $first = $raw[0] ?? $raw;
            $raw = is_array($first) ? (string) ($first['email'] ?? '') : (string) $first;
        }
        $raw = trim((string) $raw);
        if (preg_match('/<([^>]+)>/', $raw, $m)) {
            $raw = trim($m[1]);
        }
        if (filter_var($raw, FILTER_VALIDATE_EMAIL)) {
            return $raw;
        }
    }
    return '';
}

/**
 * Namn, adress, telefon och e-post ur ett sol-lead. Läggs inte i offertmejlet.
 */
function flow_offert_kundfooter(array $opts): string
{
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_offert_kundblock') && trim((string) ($opts['contact_id'] ?? '')) !== '') {
        $block = flow_offert_kundblock($opts);
        if ($block['name'] !== '') {
            $opts['name'] = $block['name'];
        }
        $address = $block['display'] !== '' ? $block['display'] : $block['street'];
        if ($address !== '') {
            $opts['address'] = $address;
        }
        if ($block['phone'] !== '') {
            $opts['phone'] = $block['phone'];
        }
        if ($block['email'] !== '') {
            $opts['email'] = $block['email'];
        }
    }
    $lines = [];
    foreach ([
        flow_offert_pick_text($opts, ['name', 'customer']),
        flow_offert_pick_text($opts, ['address', 'adress']),
        flow_offert_pick_text($opts, ['phone', 'telefon', 'tel']),
        flow_offert_pick_email($opts),
    ] as $line) {
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    if ($lines === []) {
        return '';
    }
    $open = '<div style="font-family:inherit; font-size:inherit; color:inherit; background-color:transparent">';
    $html = $open . '<br></div>';
    foreach ($lines as $line) {
        $html .= $open . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
    }
    return $html;
}

/**
 * Offertmallen för solceller (köpt eller egen lead). Innehållet är kundens och kommer ur kroken `templates`
 * (offert_sol_template, kunder/<kund>/); en kund utan krok får tom mall. POST subject/body ignoreras alltid.
 *
 * @return array{subject: string, body: string, variant: string}
 */
function flow_offert_template(array $opts): array
{
    // Hitta-solceller är köpt lead även när variant saknas eller är eget.
    $variant = flow_offert_variant(
        $opts['variant'] ?? $opts['kind'] ?? $opts['lead'] ?? '',
        flow_offert_sources($opts)
    );
    $name = flow_offert_pick_text($opts, ['name', 'customer']);
    $first = flow_offert_first_name($name);
    $hello = $first !== '' ? 'Hej ' . $first . ',' : 'Hej,';
    $hook = function_exists('flow_ext_template') ? flow_ext_template('offert_sol_template') : null;
    $tpl = is_callable($hook) ? $hook($opts, $variant, $hello) : [];
    return [
        'subject' => (string) ($tpl['subject'] ?? ''),
        'body' => (string) ($tpl['body'] ?? ''),
        'variant' => $variant,
    ];
}

function flow_offert_div(string $inner): string
{
    return '<div style="font-family:inherit; font-size:inherit; color:inherit; background-color:transparent">' . $inner . '</div>';
}

/** Solmallens brödtext för varianten (kopt eller eget), ur kundens krok `templates` (offert_sol_mall_body). Utan krok tom. */
function flow_offert_mall_body(string $variant, string $hello, string $company = 'hq'): string
{
    $hook = function_exists('flow_ext_template') ? flow_ext_template('offert_sol_mall_body') : null;
    return is_callable($hook) ? (string) $hook($variant, $hello, $company) : '';
}

/**
 * @return list<array{filename: string, content_type: string, content: string}>
 */
function flow_offert_bytes_are_pdf(string $bytes): bool
{
    return str_starts_with($bytes, '%PDF-');
}

function flow_offert_require_pdf_bytes(string $bytes, string $name = 'offert.pdf'): array
{
    if (!flow_offert_bytes_are_pdf($bytes)) {
        throw new InvalidArgumentException('Bifogan måste vara en PDF. / Attachment must be a PDF.');
    }
    $name = basename(trim($name)) ?: 'offert.pdf';
    if (!str_ends_with(strtolower($name), '.pdf')) {
        $name .= '.pdf';
    }
    return [
        'filename' => $name,
        'content_type' => 'application/pdf',
        'content' => $bytes,
    ];
}

/**
 * Kundblock sist i offertmejlet, efter avsändarens signatur.
 * Bara den levande Kontakter-raden. Leadtext, påminnelsens kopierade fält,
 * avsändare och en fryst ögonblicksbild används inte. Tomma fält hoppas över.
 * Saknas alla värden blir det inget block. Solceller för Filial/Skåne lämnas orörda.
 * Anropas när text och HTML redan har signaturen. Inte inuti flow_offert_mall_body.
 *
 * @param array<string, mixed> $ctx thread, reminder, offer, company, key, email
 * @return array{0:string,1:string}
 */
function flow_offer_customer_finish(string $text, string $html, array $ctx): array
{
    $offer = trim((string) ($ctx['offer'] ?? ''));
    $company = trim((string) ($ctx['company'] ?? ''));
    $key = trim((string) ($ctx['key'] ?? ''));
    if (flow_offer_customer_skipped($offer, $company, $key)) {
        return [$text, $html];
    }
    $thread = is_array($ctx['thread'] ?? null) ? $ctx['thread'] : [];
    $reminder = is_array($ctx['reminder'] ?? null) ? $ctx['reminder'] : null;
    $email = trim((string) ($ctx['email'] ?? ''));
    $contact = flow_offer_customer_resolve($thread, $reminder, $email);
    if (!is_array($contact)) {
        return [$text, $html];
    }
    $lines = flow_offer_customer_lines($contact);
    if ($lines === []) {
        return [$text, $html];
    }
    $block = implode("\n", $lines);
    $trimmed = rtrim($text);
    if (!str_ends_with($trimmed, $block)) {
        $trimmed .= "\n\n" . $block;
    }
    $htmlSuffix = flow_offer_customer_html($lines);
    if (!str_ends_with($html, $htmlSuffix)) {
        $html .= $htmlSuffix;
    }

    return [$trimmed, $html];
}

function flow_offer_customer_company_key(string $company): string
{
    $company = function_exists('mb_strtolower') ? mb_strtolower(trim($company), 'UTF-8') : strtolower(trim($company));

    return strtr($company, ['ä' => 'a', 'å' => 'a', 'ö' => 'o', 'é' => 'e']);
}

function flow_offer_customer_skipped(string $offer, string $company, string $key = ''): bool
{
    if (flow_offer_customer_company_key($company) !== 'branch') {
        return false;
    }
    $key = strtolower(trim($key));
    if ($key === 'sol_branch' || str_starts_with($key, 'sol_branch')) {
        return true;
    }
    $offerNorm = strtolower(trim($offer));
    $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : $offerNorm;

    return $family === 'sol' || $offerNorm === 'sol' || $offerNorm === 'sol+batteri';
}

/**
 * Ärendets kontakt först, sedan påminnelsens, sedan mottagarens e-post i registret.
 * Personal och egna adresser hoppas över. En nyare kontaktlänk vinner över en äldre påminnelse.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed>|null $reminder
 * @return array<string, mixed>|null
 */
function flow_offer_customer_resolve(array $thread, ?array $reminder, string $email = ''): ?array
{
    $candidates = [];
    if ($thread !== []) {
        $candidates[] = flow_offer_customer_load(flow_offer_customer_thread_id($thread));
    }
    $rem = $reminder;
    if (!is_array($rem) && $thread !== []) {
        $rem = flow_offer_customer_reminder($thread);
    }
    if (is_array($rem)) {
        $candidates[] = flow_offer_customer_load(trim((string) ($rem['contact_id'] ?? '')));
    }
    $email = trim($email);
    if ($email !== '') {
        $candidates[] = flow_offer_customer_by_email($email);
    }
    foreach ($candidates as $contact) {
        if (!is_array($contact) || flow_offer_customer_is_internal($contact)) {
            continue;
        }
        if (flow_offer_customer_lines($contact) !== []) {
            return $contact;
        }
    }

    return null;
}

/** @param array<string, mixed> $thread */
function flow_offer_customer_thread_id(array $thread): string
{
    $id = trim((string) ($thread['contact_id'] ?? ''));
    if ($id !== '') {
        return $id;
    }
    $tid = trim((string) ($thread['id'] ?? ''));
    if ($tid === '' || !function_exists('flow_inkorg_thread_meta')) {
        return '';
    }
    try {
        $meta = flow_inkorg_thread_meta($tid);
    } catch (Throwable) {
        return '';
    }

    return is_array($meta) ? trim((string) ($meta['contact_id'] ?? '')) : '';
}

/** @param array<string, mixed> $thread */
function flow_offer_customer_reminder(array $thread): ?array
{
    try {
        $tid = trim((string) ($thread['id'] ?? ''));
        $rid = (int) ($thread['reminder_id'] ?? 0);
        if ($rid < 1 && $tid !== '' && function_exists('flow_inkorg_thread_meta')) {
            $meta = flow_inkorg_thread_meta($tid);
            if (is_array($meta)) {
                $rid = (int) ($meta['reminder_id'] ?? 0);
            }
        }
        if ($rid > 0 && function_exists('flow_get_reminder') && function_exists('flow_store')) {
            $row = flow_get_reminder(flow_store(), $rid);
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                return $row;
            }
        }
        if ($tid !== '' && function_exists('flow_reminder_for_thread')) {
            $row = flow_reminder_for_thread($tid);
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                return $row;
            }
        }
    } catch (Throwable) {
        return null;
    }

    return null;
}

function flow_offer_customer_load(string $id): ?array
{
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    try {
        $row = flow_offer_customer_fetch($id);
    } catch (Throwable) {
        return null;
    }
    if (is_array($row)) {
        return $row;
    }
    if (!function_exists('flow_inkorg_contact_record')) {
        return null;
    }
    try {
        $inbox = flow_inkorg_contact_record($id);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($inbox)) {
        return null;
    }
    $central = trim((string) ($inbox['contact_id'] ?? ''));
    if ($central === '' || $central === $id) {
        return null;
    }
    try {
        $row = flow_offer_customer_fetch($central);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

function flow_offer_customer_by_email(string $email): ?array
{
    $email = trim($email);
    if ($email === '' || !function_exists('flow_contacts_inbox_by_email')) {
        return null;
    }
    try {
        $found = flow_contacts_inbox_by_email([$email]);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($found)) {
        return null;
    }
    $key = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower($email);
    $row = null;
    if ($key !== '' && isset($found[$key]) && is_array($found[$key])) {
        $row = $found[$key];
    } else {
        $want = strtolower($email);
        if (isset($found[$want]) && is_array($found[$want])) {
            $row = $found[$want];
        }
    }
    if (!is_array($row)) {
        return null;
    }
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '') {
        return $row;
    }
    $fresh = flow_offer_customer_load($id);

    return is_array($fresh) ? $fresh : $row;
}

function flow_offer_customer_fetch(string $id): ?array
{
    if (function_exists('flow_kontakt_fetch')) {
        $row = flow_kontakt_fetch($id);

        return is_array($row) ? $row : null;
    }
    if (function_exists('flow_kontakt_get')) {
        $row = flow_kontakt_get($id);

        return is_array($row) ? $row : null;
    }

    return null;
}

/** @param array<string, mixed> $contact */
function flow_offer_customer_is_internal(array $contact): bool
{
    $email = function_exists('flow_kontakt_row_email') ? trim(flow_kontakt_row_email($contact)) : '';
    $name = function_exists('flow_kontakt_row_name') ? trim(flow_kontakt_row_name($contact)) : '';
    if ($email !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return true;
    }
    if ($name !== '' && function_exists('flow_kontakt_brand_or_form_name') && flow_kontakt_brand_or_form_name($name)) {
        return true;
    }
    if ($name !== '' && function_exists('flow_kontakt_named_staff') && flow_kontakt_named_staff($name)) {
        return true;
    }

    return false;
}

/**
 * Namn, gata, postnummer och ort på en rad, telefon, e-post. Bara ifyllda rader.
 *
 * @param array<string, mixed> $contact
 * @return list<string>
 */
function flow_offer_customer_lines(array $contact): array
{
    $name = function_exists('flow_kontakt_row_name') ? trim(flow_kontakt_row_name($contact)) : '';
    $street = trim((string) ($contact['street'] ?? ''));
    $postalRaw = (string) ($contact['postal_code'] ?? '');
    $cityRaw = (string) ($contact['city'] ?? '');
    if (function_exists('flow_kontakt_region_export_place')) {
        $exported = flow_kontakt_region_export_place($postalRaw, $cityRaw, $street, $contact, false);
        $postalRaw = $exported['postal'];
        $cityRaw = $exported['city'];
    }
    $postal = flow_offer_customer_postal($postalRaw);
    $city = trim($cityRaw);
    try {
        if (function_exists('flow_address_town')) {
            $city = flow_address_town($city);
        } elseif (function_exists('flow_kontakt_city_name')) {
            $city = flow_kontakt_city_name($city);
        }
    } catch (Throwable) {
        $city = trim((string) ($contact['city'] ?? ''));
    }
    $place = trim($postal . ($postal !== '' && $city !== '' ? ' ' : '') . $city);
    $phone = function_exists('flow_kontakt_row_phone') ? trim(flow_kontakt_row_phone($contact)) : '';
    $email = function_exists('flow_kontakt_row_email') ? trim(flow_kontakt_row_email($contact)) : '';
    if ($email !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        $email = '';
    }
    $lines = [];
    foreach ([$name, $street, $place, $phone, $email] as $line) {
        $line = trim((string) (preg_replace('/\s+/u', ' ', $line) ?? ''));
        if ($line !== '') {
            $lines[] = $line;
        }
    }

    return $lines;
}

function flow_offer_customer_postal(string $raw): string
{
    $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($raw) : (preg_replace('/\D+/', '', $raw) ?? '');
    if (strlen($postal) !== 5) {
        return '';
    }

    return substr($postal, 0, 3) . ' ' . substr($postal, 3);
}

/** @param list<string> $lines */
function flow_offer_customer_html(array $lines): string
{
    $open = '<div style="font-family:inherit; font-size:inherit; color:inherit; background-color:transparent">';
    $html = $open . '<br></div>';
    foreach ($lines as $line) {
        $html .= $open . htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
    }

    return $html;
}
