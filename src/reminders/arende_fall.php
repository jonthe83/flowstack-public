<?php

declare(strict_types=1);

/**
 * Ärendefall: befintlig påminnelse, kontakt, fält och länkhjälp.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Påminnelse som redan pekar på ärendet, via thread_id eller mail-länken. */
function flow_reminder_case_existing(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    $row = flow_reminder_for_thread($tid);
    if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
        return $row;
    }
    if (!function_exists('flow_lead_find_reminder')) {
        return null;
    }
    $found = flow_lead_find_reminder($tid, '');
    if (!is_array($found) || (int) ($found['id'] ?? 0) < 1 || flow_reminder_is_trashed($found)) {
        return null;
    }
    if (function_exists('flow_inkorg_reminder_links_thread') && !flow_inkorg_reminder_links_thread($found, $tid)) {
        return null;
    }

    return $found;
}

/**
 * Ett ärende med sina mejl, utan att läsa hela inkorgen.
 *
 * @return array<string, mixed>
 */
function flow_reminder_case_bundle(string $tid): array
{
    $tid = trim($tid);
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (!is_array($meta)) {
        $meta = [];
    }
    $meta['id'] = $tid;
    $msgs = [];
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (is_object($store) && method_exists($store, 'findMessagesByThread')) {
        try {
            $loaded = $store->findMessagesByThread($tid);
            $msgs = is_array($loaded) ? $loaded : [];
        } catch (Throwable) {
            $msgs = [];
        }
    }
    if ($msgs !== [] && function_exists('flow_inkorg_thread_row')) {
        return flow_inkorg_thread_row($tid, $msgs, $meta);
    }

    return $meta;
}

function flow_reminder_case_offer(array $thread): string
{
    $msg = function_exists('flow_auto_quote_lead_message')
        ? flow_auto_quote_lead_message($thread)
        : (array) ($thread['first'] ?? []);
    $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    $tags = [];
    foreach ((array) ($thread['tags'] ?? []) as $tag) {
        $tags[] = (string) $tag;
    }
    if (function_exists('flow_lead_offer')) {
        $offer = flow_lead_offer($labels, $tags);
        if (in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            return $offer;
        }
    }

    return '';
}

/** Ansvarig på ärendet, bara om personen hör till kontoret. */
function flow_reminder_case_assignee(array $thread, string $company): string
{
    $company = flow_normalize_company($company) ?? '';
    $id = trim((string) ($thread['assignee'] ?? ''));
    if ($id === '' || $company === '') {
        return '';
    }
    $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
    $name = trim((string) ($staff[$id] ?? $id));
    if ($name === '') {
        return '';
    }
    $resolved = flow_resolve_person_name($name, $company);

    return $resolved ?? '';
}

/**
 * Kontakten för ett ärende: samma kontakt som Inkorg visar (contact_id på ärendet,
 * inkorgskontaktens länk, e-post), annars en befintlig kontakt med samma e-post eller telefon.
 * Bara läsning.
 *
 * @param array<string, mixed> $thread
 * @return array<string, mixed>|null
 */
function flow_reminder_case_contact(array $thread): ?array
{
    $contact = flow_reminder_contact_from_thread_meta($thread);
    if (is_array($contact)) {
        return $contact;
    }
    if (!function_exists('flow_kontakt_get')) {
        return null;
    }
    if (function_exists('flow_contacts_sole_inbox_view')) {
        try {
            $view = flow_contacts_sole_inbox_view($thread);
        } catch (Throwable) {
            $view = [];
        }
        $id = trim((string) ($view['id'] ?? ''));
        $found = $id !== '' ? flow_reminder_contacts()->get($id) : null;
        if (is_array($found)) {
            return $found;
        }
    }
    $cust = flow_reminder_case_thread_customer($thread);
    if (($cust['email'] !== '' || $cust['phone'] !== '') && function_exists('flow_inkorg_party_contact_ids')) {
        $ids = flow_inkorg_party_contact_ids(['email' => $cust['email'], 'phone' => $cust['phone']]);
        if (is_array($ids) && count($ids) === 1) {
            $found = flow_reminder_contacts()->get((string) $ids[0]);
            if (is_array($found)) {
                return $found;
            }
        }
    }

    return null;
}

/**
 * Kunduppgifterna som ärendet själv bär (formulär, avsändare, lead).
 * Används bara när ärendet ännu saknar kontakt i Kontakter.
 *
 * @param array<string, mixed> $thread
 * @return array{name:string,email:string,phone:string,address:string,postal:string,city:string}
 */
function flow_reminder_case_thread_customer(array $thread): array
{
    $lead = is_array($thread['lead_customer'] ?? null) ? $thread['lead_customer'] : [];
    $party = [];
    if (function_exists('flow_inkorg_party')) {
        try {
            $party = flow_inkorg_party($thread);
        } catch (Throwable) {
            $party = [];
        }
    }
    $pick = static function (array $values): string {
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    };
    $email = '';
    foreach ([$party['email'] ?? '', $thread['customer_email'] ?? '', $lead['email'] ?? ''] as $cand) {
        $cand = function_exists('flow_norm_email') ? flow_norm_email((string) $cand) : mb_strtolower(trim((string) $cand));
        if ($cand === '' || (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($cand))) {
            continue;
        }
        $email = $cand;
        break;
    }
    $name = $pick([$party['name'] ?? '', $thread['customer_name'] ?? '', $lead['name'] ?? '']);
    if ($name !== '' && $email !== '' && mb_strtolower($name) === $email) {
        $name = '';
    }
    $phone = $pick([$party['phone'] ?? '', $lead['phone'] ?? '', $thread['customer_phone'] ?? '']);
    $rawAddress = $pick([$party['address'] ?? '', $lead['address'] ?? '', $lead['street'] ?? '']);
    $street = $rawAddress;
    $postal = $pick([$lead['postal_code'] ?? '', $lead['postal'] ?? '', $lead['zip'] ?? '']);
    $city = $pick([$lead['city'] ?? '', $lead['ort'] ?? '']);
    if ($rawAddress !== '' && function_exists('flow_kontakt_parse_address')) {
        $parsed = flow_kontakt_parse_address($rawAddress);
        $street = trim((string) ($parsed['street'] ?? '')) !== '' ? trim((string) $parsed['street']) : $rawAddress;
        if ($postal === '') {
            $postal = trim((string) ($parsed['postal'] ?? ''));
        }
        if ($city === '') {
            $city = trim((string) ($parsed['city'] ?? ''));
        }
    }
    if ($postal !== '' && function_exists('flow_kontakt_postal')) {
        $postal = flow_kontakt_postal($postal);
    }

    return [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => $street,
        'postal' => $postal,
        'city' => $city,
    ];
}

/** Anteckning för en ny påminnelse från ärendet: kundens fråga, annars ärendets rubrik. */
function flow_reminder_case_note(array $thread): string
{
    if (function_exists('flow_inkorg_question_summary')) {
        $ask = flow_inkorg_question_summary([], $thread);
        if ($ask !== '') {
            return $ask;
        }
    }
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    foreach ([$thread['subject'] ?? '', $first['subject'] ?? ''] as $subject) {
        $subject = trim(preg_replace('/\s+/u', ' ', (string) $subject) ?? '');
        if ($subject !== '') {
            return 'Ärende: ' . mb_substr($subject, 0, 200);
        }
    }

    return '';
}

/** Ärendet har en egen avsändare: minst ett mejl eller ett lead med kunduppgifter. */
function flow_reminder_case_has_sender(array $thread): bool
{
    $msgs = $thread['messages'] ?? null;
    if (is_array($msgs) && $msgs !== []) {
        return true;
    }
    $first = $thread['first'] ?? null;
    if (is_array($first) && trim((string) ($first['from'] ?? '')) !== '') {
        return true;
    }
    $lead = is_array($thread['lead_customer'] ?? null) ? $thread['lead_customer'] : [];
    foreach (['email', 'phone', 'name'] as $key) {
        if (trim((string) ($lead[$key] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

/**
 * Kontakten hör till ärendets avsändare bara om e-post eller telefon stämmer.
 * Adressen ensam räcker inte: en annan person på samma adress är inte avsändaren.
 * Saknar ärendet både e-post och telefon måste namnet stämma.
 * Utan avsändare (inga mejl, inget lead) är trådens kundfält bara en kopia: kontakten gäller.
 *
 * @param array<string, mixed> $contact
 * @param array{name:string,email:string,phone:string,address:string,postal:string,city:string} $cust
 */
function flow_reminder_case_contact_matches(array $contact, array $cust, bool $hasSender = true): bool
{
    if (!$hasSender) {
        return true;
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($cust['email']) : mb_strtolower(trim($cust['email']));
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone($cust['phone']) : trim($cust['phone']);
    if ($email !== '') {
        $emails = function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($contact) : [];
        $one = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
        if ($one !== '') {
            $emails[] = $one;
        }
        if (in_array($email, $emails, true)) {
            return true;
        }
    }
    if ($phone !== '' && function_exists('flow_kontakt_row_phone') && flow_kontakt_row_phone($contact) === $phone) {
        return true;
    }
    if ($email !== '' || $phone !== '') {
        return false;
    }
    $name = trim($cust['name']);
    $rowName = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($contact) : '';
    if ($name === '' || $rowName === '') {
        return true;
    }

    return function_exists('flow_kontakt_party_names_agree') ? flow_kontakt_party_names_agree($name, $rowName) : true;
}

/**
 * Kundfälten för ett ärende. Namn, e-post och telefon kommer i första hand från avsändaren
 * (från-namn, e-post, telefon ur signaturen). Kontakten används bara när den matchar på
 * e-post eller telefon; den fyller tomma fält och står för adressen.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed>|null $contact
 * @param bool $checked Kontakten är redan prövad (eller nyss skapad från ärendet).
 * @return array{contact_id:string,name:string,address:string,phone:string,email:string,postal:string,city:string}
 */
function flow_reminder_case_fields(array $thread, ?array $contact, bool $checked = false): array
{
    $snap = flow_reminder_contact_snapshot($contact);
    if (!flow_reminder_case_has_sender($thread) && $snap['contact_id'] !== '') {
        return $snap;
    }
    $cust = flow_reminder_case_thread_customer($thread);
    if (!$checked && is_array($contact) && !flow_reminder_case_contact_matches($contact, $cust)) {
        $snap = flow_reminder_contact_snapshot(null);
    }
    $first = static fn(string $a, string $b): string => $a !== '' ? $a : $b;
    $useContactPlace = $snap['contact_id'] !== '' && $snap['address'] !== '';

    return [
        'contact_id' => $snap['contact_id'],
        'name' => $first($cust['name'], $snap['name']),
        'address' => $useContactPlace ? $snap['address'] : $first($cust['address'], $snap['address']),
        'phone' => $first($cust['phone'], $snap['phone']),
        'email' => $first($cust['email'], $snap['email']),
        'postal' => $useContactPlace ? $first($snap['postal'], $cust['postal']) : $first($cust['postal'], $snap['postal']),
        'city' => $useContactPlace ? $first($snap['city'], $cust['city']) : $first($cust['city'], $snap['city']),
    ];
}

/**
 * Ärendet saknar kontakt: skapa eller hitta den i Kontakter och koppla den till ärendet,
 * samma väg som leadflödet (flow_kontakt_find_or_create + contact_id på ärendet).
 * Bara för ett sparat ärende med egna kunduppgifter. Ifyllda formulärfält går före ärendets.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $input
 * @return array<string, mixed>|null
 */
/**
 * Samma kundhint som flow_reminder_case_link_contact. Null när ärendet inte kan kopplas.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $input
 * @return array<string, string>|null
 */
function flow_reminder_case_link_hint(string $tid, array $thread, array $input): ?array
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_kontakt_find_or_create')) {
        return null;
    }
    if (!function_exists('flow_inkorg_thread_stored') || !flow_inkorg_thread_stored($tid)) {
        return null;
    }
    $cust = flow_reminder_case_thread_customer($thread);
    $posted = static fn(string $key): string => trim((string) ($input[$key] ?? ''));
    // Det människan skrev i formuläret räknas som uppgift, även när ärendet självt saknar kund.
    if ($cust['name'] === '' && $cust['email'] === '' && $cust['phone'] === ''
        && $posted('customer') === '' && $posted('email') === '' && $posted('phone') === '') {
        return null;
    }

    return [
        'name' => $posted('customer') !== '' ? $posted('customer') : $cust['name'],
        'email' => $posted('email') !== '' ? $posted('email') : $cust['email'],
        'phone' => $posted('phone') !== '' ? $posted('phone') : $cust['phone'],
        'street' => $posted('title') !== '' ? $posted('title') : ($posted('address') !== '' ? $posted('address') : $cust['address']),
        'postal_code' => $posted('postal') !== '' ? $posted('postal') : $cust['postal'],
        'city' => $posted('ort') !== '' ? $posted('ort') : $cust['city'],
        'thread_id' => $tid,
        'source' => 'inkorg',
    ];
}

function flow_reminder_case_link_contact(string $tid, array $thread, array $input): ?array
{
    $tid = trim($tid);
    $hint = flow_reminder_case_link_hint($tid, $thread, $input);
    if ($hint === null) {
        return null;
    }
    $contact = flow_kontakt_find_or_create($hint, true, false, true);
    $cid = is_array($contact) ? trim((string) ($contact['id'] ?? '')) : '';
    if ($cid === '') {
        return null;
    }
    if (function_exists('flow_inkorg_thread_write')) {
        flow_inkorg_thread_write($tid, static function (array $t) use ($cid): array {
            if (trim((string) ($t['contact_id'] ?? '')) === '') {
                $t['contact_id'] = $cid;
            }

            return $t;
        });
    }

    return $contact;
}
