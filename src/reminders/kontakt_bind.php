<?php

declare(strict_types=1);

/**
 * Kunduppgifter från tråd, kontaktfyllning och koppling av kontakt.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundfält till Ny påminnelse från en inkorgstråd.
 * Kontakten i Kontakter är källan: id på tråden först, annars e-post.
 *
 * @param array<string, mixed> $meta
 * @return array{name:string,address:string,phone:string,email:string}
 */
function flow_reminder_thread_create_customer(array $meta): array
{
    $empty = ['name' => '', 'address' => '', 'phone' => '', 'email' => ''];
    $contact = flow_reminder_contact_from_thread_meta($meta);
    if (!is_array($contact)) {
        return $empty;
    }
    if (function_exists('flow_contacts_sole_view_from_contact')) {
        $view = flow_contacts_sole_view_from_contact($contact);
        $street = trim((string) ($view['street'] ?? ''));
        $display = trim((string) ($view['display'] ?? ''));

        return [
            'name' => trim((string) ($view['name'] ?? '')),
            'address' => $street !== '' ? $street : $display,
            'phone' => trim((string) ($view['phone'] ?? '')),
            'email' => trim((string) ($view['email'] ?? '')),
        ];
    }
    $street = trim((string) ($contact['street'] ?? ''));

    return [
        'name' => function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($contact) : '',
        'address' => $street,
        'phone' => function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '',
        'email' => function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '',
    ];
}

/**
 * @param array<string, mixed> $meta
 * @return array<string, mixed>|null
 */
function flow_reminder_contact_from_thread_meta(array $meta): ?array
{
    $ids = [];
    $id = trim((string) ($meta['contact_id'] ?? ''));
    if ($id !== '') {
        $ids[] = $id;
        if (function_exists('flow_inkorg_contact_record')) {
            try {
                $inbox = flow_inkorg_contact_record($id);
            } catch (Throwable) {
                $inbox = null;
            }
            if (is_array($inbox)) {
                $central = trim((string) ($inbox['contact_id'] ?? ''));
                if ($central !== '' && $central !== $id) {
                    $ids[] = $central;
                }
            }
        }
    }
    foreach ($ids as $cid) {
        $found = null;
        if (function_exists('flow_contacts_sole_linked_contact')) {
            $found = flow_contacts_sole_linked_contact($cid);
        } elseif (function_exists('flow_kontakt_get')) {
            $found = flow_reminder_contacts()->get($cid);
        }
        if (is_array($found)) {
            return $found;
        }
    }

    $emails = [];
    $lead = is_array($meta['lead_customer'] ?? null) ? $meta['lead_customer'] : [];
    foreach ([(string) ($meta['customer_email'] ?? ''), (string) ($lead['email'] ?? '')] as $raw) {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($raw) : strtolower(trim($raw));
        if ($email !== '') {
            $emails[$email] = true;
        }
    }
    foreach (array_keys($emails) as $email) {
        $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        if (is_object($store) && method_exists($store, 'findByEmail')) {
            try {
                $hits = $store->findByEmail($email);
            } catch (Throwable) {
                $hits = [];
            }
            foreach (is_array($hits) ? $hits : [] as $hit) {
                if (is_array($hit)) {
                    return $hit;
                }
            }
            continue;
        }
        if (function_exists('flow_kontakter_load') && function_exists('flow_kontakt_find')) {
            $all = flow_kontakter_load();
            $foundId = flow_kontakt_find($all, '', '', $email, '', false);
            if (is_string($foundId) && $foundId !== '' && isset($all[$foundId]) && is_array($all[$foundId])) {
                return $all[$foundId];
            }
        }
    }

    return null;
}

/**
 * E-post och adress som en automatisk krok ska bedöma.
 * En kopplad påminnelse använder kontakten. Annars den egna kopian.
 *
 * @param array<string, mixed> $row
 * @return array{linked:bool,email:string,address:string,ort:string,postal:string}
 */
function flow_reminder_automation_customer(array $row): array
{
    $contact = flow_reminder_linked_contact($row);
    if ($contact === null) {
        return [
            'linked' => false,
            'email' => trim((string) ($row['email'] ?? '')),
            'address' => trim((string) ($row['address'] ?? '')),
            'ort' => trim((string) ($row['ort'] ?? '')),
            'postal' => trim((string) ($row['postal'] ?? '')),
        ];
    }
    $shown = flow_reminder_shown_customer($row);
    $street = trim((string) ($shown['street'] ?? ''));
    $city = trim((string) ($shown['city'] ?? ''));
    $address = $street;
    if ($city !== '') {
        $address = $address === '' ? $city : $address . ', ' . $city;
    }
    return [
        'linked' => true,
        'email' => trim((string) ($shown['email'] ?? '')),
        'address' => $address,
        'ort' => $city,
        'postal' => trim((string) ($shown['postal'] ?? '')),
    ];
}

/**
 * Utan formulärskrivning fylls bara tomma fält. En annan adress fyller inget.
 *
 * @param array<string, mixed> $contact
 * @param array<string, string> $patch
 * @return array<string, string>
 */
function flow_reminder_contact_fill_patch(array $contact, array $patch, bool $overwrite): array
{
    if ($overwrite) {
        return $patch;
    }
    $streetIn = trim((string) ($patch['street'] ?? ''));
    $cityIn = trim((string) ($patch['city'] ?? ''));
    $haveStreet = trim((string) ($contact['street'] ?? ''));
    $havePostal = trim((string) ($contact['postal_code'] ?? ''));
    $haveCity = function_exists('flow_kontakt_city_name')
        ? flow_kontakt_city_name((string) ($contact['city'] ?? ''))
        : trim((string) ($contact['city'] ?? ''));
    $placeholder = function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder($havePostal, (string) ($contact['city'] ?? ''), $haveStreet, $contact);
    $patchPostal = trim((string) ($patch['postal'] ?? ''));
    $incomingPlaceholder = function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder($patchPostal, $cityIn, $streetIn, $patch);
    if ($placeholder && ($streetIn !== '' || (($patchPostal !== '' || $cityIn !== '') && !$incomingPlaceholder))) {
        $havePostal = '';
        $haveCity = '';
    }
    $haveKey = function_exists('flow_kontakt_effective_street_key')
        ? flow_kontakt_effective_street_key($haveStreet, (string) ($contact['street_key'] ?? ''))
        : $haveStreet;
    $wantKey = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($streetIn) : $streetIn;
    $sameStreet = $haveStreet !== '' && $streetIn !== '' && function_exists('flow_kontakt_street_keys_equal')
        && flow_kontakt_street_keys_equal($haveKey, $wantKey);
    $cityDiffers = $haveCity !== '' && $cityIn !== '' && function_exists('flow_kontakt_city_key')
        && flow_kontakt_city_key($haveCity) !== flow_kontakt_city_key($cityIn);
    if ($haveStreet !== '' && $streetIn !== '' && (!$sameStreet || $cityDiffers)) {
        unset($patch['street'], $patch['city'], $patch['postal']);
    }
    $empty = [
        'name' => (function_exists('flow_kontakt_row_name') && flow_kontakt_row_name($contact) === '')
            || str_contains(trim((string) ($contact['name'] ?? '')), '@'),
        'email' => function_exists('flow_kontakt_row_email') && flow_kontakt_row_email($contact) === '',
        'phone' => function_exists('flow_kontakt_row_phone') && flow_kontakt_row_phone($contact) === '',
        'street' => $haveStreet === '',
        'postal' => $havePostal === '',
        'city' => $haveCity === '',
    ];
    foreach ($patch as $key => $value) {
        if (!array_key_exists($key, $empty) || !$empty[$key] || trim((string) $value) === '') {
            unset($patch[$key]);
        }
    }
    return $patch;
}

/**
 * Skriver namn, gata, postnummer, ort, telefon och e-post på kontakten.
 * Andra ägare och övriga fält lämnas.
 *
 * @param array<string, string> $patch
 * @return array<string, mixed>|null
 */
function flow_reminder_save_contact_customer(string $id, array $patch): ?array
{
    $id = trim($id);
    if ($id === '' || $patch === [] || !function_exists('flow_kontakter_mutate')) {
        return null;
    }
    // Bara den egna raden: aldrig hela registret på orderns Spara (minnesfel live 23–24/11).
    $saved = flow_kontakter_mutate_ids([$id], function (array &$contacts) use ($id, $patch): ?array {
        if (!isset($contacts[$id]) || !is_array($contacts[$id])) {
            return null;
        }
        $row = $contacts[$id];
        $wasPlaceholder = function_exists('flow_adress_region_is_placeholder')
            && flow_adress_region_is_placeholder(
                trim((string) ($row['postal_code'] ?? '')),
                (string) ($row['city'] ?? ''),
                trim((string) ($row['street'] ?? '')),
                $row
            );
        $owners = [];
        foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $owners[] = $owner;
            }
        }
        $index = 0;
        foreach ($owners as $i => $owner) {
            if (!empty($owner['contact'])) {
                $index = $i;
                break;
            }
        }
        // Bara när namn, mejl eller telefon skrivs: en ren adressändring får inte göra
        // owners[0] till kontaktperson (då döljs mejl/telefon som låg på toppnivån eller på en annan ägare),
        // och en ägarlös kontakt får ingen tom kontaktperson som döljer mejl/telefon på toppnivån.
        $writesPerson = array_intersect_key($patch, ['name' => 1, 'email' => 1, 'phone' => 1]) !== [];
        if ($owners === [] && $writesPerson) {
            $owners[] = ['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => ''];
        }
        if ($writesPerson) {
            $owners[$index]['contact'] = true;
        }
        if (array_key_exists('name', $patch)) {
            $owners[$index]['name'] = trim($patch['name']);
        }
        if (array_key_exists('email', $patch)) {
            $owners[$index]['email'] = function_exists('flow_kontakt_email')
                ? flow_kontakt_email($patch['email'])
                : trim($patch['email']);
        }
        if (array_key_exists('phone', $patch)) {
            $rawPhone = (string) $patch['phone'];
            if (function_exists('flow_contacts_gap_phone')) {
                $owners[$index]['phone'] = flow_contacts_gap_phone($rawPhone);
            } elseif (function_exists('flow_kontakt_phone')) {
                $owners[$index]['phone'] = flow_kontakt_phone($rawPhone);
            } else {
                $owners[$index]['phone'] = trim($rawPhone);
            }
        }
        if ($owners !== []) {
            $row['owners'] = $owners;
        }
        if (array_key_exists('street', $patch)) {
            $street = trim($patch['street']);
            $row['street'] = $street;
            $row['street_key'] = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
        }
        if (array_key_exists('postal', $patch)) {
            $row['postal_code'] = function_exists('flow_kontakt_postal')
                ? flow_kontakt_postal($patch['postal'])
                : trim($patch['postal']);
        }
        if (array_key_exists('city', $patch)) {
            $row['city'] = function_exists('flow_kontakt_city_name')
                ? flow_kontakt_city_name($patch['city'])
                : trim($patch['city']);
        }
        if ($wasPlaceholder && function_exists('flow_kontakt_region_clear_marker')) {
            $wroteStreet = array_key_exists('street', $patch) && trim((string) $patch['street']) !== '';
            $wrotePostal = array_key_exists('postal', $patch) && trim((string) $patch['postal']) !== '';
            $wroteCity = array_key_exists('city', $patch) && trim((string) $patch['city']) !== '';
            $streetNow = trim((string) ($row['street'] ?? ''));
            $pairNow = function_exists('flow_adress_region_pair_kind')
                ? flow_adress_region_pair_kind((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''))
                : '';
            if (($wroteStreet || $wrotePostal || $wroteCity) && ($streetNow !== '' || $pairNow === '')) {
                $row = flow_kontakt_region_clear_marker($row);
            }
        }
        $row['id'] = $id;
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $contacts[$id] = $row;
        return $row;
    });
    flow_reminder_contacts_bump();
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget($id);
    }
    return is_array($saved) ? $saved : null;
}

/**
 * Kopplar en ny påminnelse till en kontakt och fyller tom ort och postnummer.
 * Den egna kundkopian skrivs inte om.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_reminder_same_party(array $existing, array $details, string $postal, string $address): bool
{
    $wantEmail = mb_strtolower(trim((string) ($details['email'] ?? '')));
    $haveEmail = mb_strtolower(trim((string) ($existing['email'] ?? '')));
    if ($wantEmail !== '' && $haveEmail !== '' && $wantEmail === $haveEmail) {
        return true;
    }
    $wantPhone = flow_reminder_phone_key((string) ($details['phone'] ?? ''));
    $havePhone = flow_reminder_phone_key((string) ($existing['phone'] ?? ''));
    if ($wantPhone !== '' && $havePhone !== '' && $wantPhone === $havePhone) {
        return true;
    }
    $wantPostal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : '';
    if ($wantPostal === '') {
        $wantPostal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($details['address'] ?? $address)) : '';
    }
    $havePostal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($existing['postal'] ?? '')) : '';
    if ($wantPostal === '' || $havePostal === '' || $wantPostal !== $havePostal) {
        return false;
    }
    if (!function_exists('flow_kontakt_parse_address') || !function_exists('flow_norm_street_key')) {
        return false;
    }
    $wantParsed = flow_kontakt_parse_address(trim((string) ($details['address'] ?? $address)));
    $haveParsed = flow_kontakt_parse_address(trim((string) ($existing['address'] ?? '')));
    $wantKey = flow_norm_street_key((string) ($wantParsed['street'] ?? ''), $wantPostal, '');
    $haveKey = flow_norm_street_key((string) ($haveParsed['street'] ?? ''), $havePostal, '');

    return $wantKey !== '' && $wantKey === $haveKey && preg_match('/\|\d{5}$/', $wantKey) === 1;
}

function flow_reminder_bind_contact(FlowStore $store, array $row, array $hint = []): array
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_kontakt_find_or_create')) {
        return $row;
    }
    $requirePostal = !empty($hint['require_postal']) || !empty($GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL']);
    $prevRequire = $GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL'] ?? null;
    if ($requirePostal) {
        $GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL'] = true;
    }
    try {
        $preset = trim((string) ($row['contact_id'] ?? ''));
        if ($preset === '') {
            $preset = trim((string) ($hint['contact_id'] ?? ''));
        }
        $contact = null;
        if ($preset !== '') {
            if (trim((string) ($row['contact_id'] ?? '')) === '' && function_exists('flow_kontakt_stamp_reminder')) {
                flow_kontakt_stamp_reminder($store, $id, $preset);
            }
            $contact = flow_reminder_contacts()->get($preset);
        } else {
            $lookup = !array_key_exists('lookup', $hint)
                || !($hint['lookup'] === false || $hint['lookup'] === 0 || (string) $hint['lookup'] === '0');
            $contact = flow_kontakt_find_or_create([
                'name' => trim((string) ($hint['name'] ?? $row['customer_name'] ?? '')),
                'email' => trim((string) ($hint['email'] ?? $row['email'] ?? '')),
                'phone' => trim((string) ($hint['phone'] ?? $row['phone'] ?? '')),
                'address' => trim((string) ($hint['address'] ?? $row['address'] ?? '')),
                'city' => trim((string) ($hint['city'] ?? $row['ort'] ?? '')),
                'postal_code' => trim((string) ($hint['postal_code'] ?? $row['postal'] ?? '')),
                'company' => (string) ($hint['company'] ?? $row['company'] ?? ''),
                'thread_id' => (string) ($hint['thread_id'] ?? $row['thread_id'] ?? ''),
                'require_postal' => $requirePostal,
                'email_link' => true,
            ], $lookup, false, true);
            if (is_array($contact) && (string) ($contact['id'] ?? '') !== '' && function_exists('flow_kontakt_stamp_reminder')) {
                flow_kontakt_stamp_reminder($store, $id, (string) $contact['id']);
            }
        }
        flow_reminder_contacts_bump();
        $fresh = $store->getReminder($id);
        if (!is_array($fresh)) {
            return $row;
        }
        $linkedId = trim((string) ($fresh['contact_id'] ?? ''));
        if ($linkedId === '' && is_array($contact)) {
            $linkedId = trim((string) ($contact['id'] ?? ''));
        }
        if ($linkedId !== '' && function_exists('flow_kontakt_note_reminder_address')) {
            $noted = flow_kontakt_note_reminder_address($linkedId, $id, [
                'name' => trim((string) ($hint['name'] ?? $fresh['customer_name'] ?? '')),
                'email' => trim((string) ($hint['email'] ?? $fresh['email'] ?? '')),
                'phone' => trim((string) ($hint['phone'] ?? $fresh['phone'] ?? '')),
                'address' => trim((string) ($hint['address'] ?? $fresh['address'] ?? '')),
                'city' => trim((string) ($hint['city'] ?? $fresh['ort'] ?? '')),
                'postal_code' => trim((string) ($hint['postal_code'] ?? $fresh['postal'] ?? '')),
            ]);
            if (is_array($noted)) {
                $contact = $noted;
            }
        }
        $extra = [];
        $city = is_array($contact) ? flow_address_town((string) ($contact['city'] ?? '')) : '';
        $postal = is_array($contact) && function_exists('flow_kontakt_postal')
            ? flow_kontakt_postal((string) ($contact['postal_code'] ?? ''))
            : '';
        if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
            if (trim((string) ($fresh['ort'] ?? '')) === '' && $city !== '') {
                $extra['ort'] = $city;
            }
            if (trim((string) ($fresh['postal'] ?? '')) === '' && $postal !== '') {
                $extra['postal'] = $postal;
            }
            if ($extra !== []) {
                $fresh = $store->saveReminder($id, $extra);
            }
        }
        if (is_array($fresh) && function_exists('flow_contacts_sole_link_record') && flow_contacts_sole() && trim((string) ($fresh['contact_id'] ?? '')) === '') {
            $fresh = flow_contacts_sole_link_record($store, 'reminder', $fresh);
        }
        return is_array($fresh) ? $fresh : $row;
    } catch (Throwable) {
        return $row;
    } finally {
        if ($prevRequire === null) {
            unset($GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL']);
        } else {
            $GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL'] = $prevRequire;
        }
    }
}
