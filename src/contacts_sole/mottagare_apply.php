<?php

declare(strict_types=1);

/**
 * Tillämpning av mottagare, personnummer och fastighet samt omdirigering av order.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kopia med kontaktens mottagarfält. Flaggan av, saknad kontakt eller blank
 * kontakt lämnar samma rad. Skriver inte tillbaka till ordern eller bokningen.
 * Personnummer, produkt, nätägare, fastighet och pris rörs inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_recipient_apply(array $row): array
{
    if (!flow_contacts_sole()) {
        return $row;
    }
    $contact = flow_contacts_sole_recipient_contact($row);
    if (!is_array($contact)) {
        return $row;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $rec = flow_contacts_sole_recipient($row);
    $out = $row;
    $changed = false;
    $strict = flow_contacts_strict();
    if ($strict || trim((string) ($view['name'] ?? '')) !== '') {
        $out['name'] = $rec['name'];
        $out['huvudsokande'] = $rec['name'];
        $out['customer_name'] = $rec['name'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['email'] ?? '')) !== '') {
        $out['email'] = $rec['email'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['phone'] ?? '')) !== '') {
        $out['phone'] = $rec['phone'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['street'] ?? '')) !== '') {
        $out['gata'] = $rec['street'];
        $out['street'] = $rec['street'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['city'] ?? '')) !== '') {
        $out['ort'] = $rec['city'];
        $out['city'] = $rec['city'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['postal'] ?? '')) !== '') {
        $out['postnummer'] = $rec['postal'];
        $out['postal'] = $rec['postal'];
        $fmt = trim((string) ($view['postal_fmt'] ?? ''));
        $out['postnr'] = $fmt !== '' ? $fmt : $rec['postal'];
        $changed = true;
    }
    if ($strict || trim((string) ($view['display'] ?? '')) !== '') {
        $out['address'] = $rec['display'];
        $out['huvudsokande_address'] = $rec['display'];
        $changed = true;
    }
    if (trim((string) ($view['region_label'] ?? '')) !== '') {
        $out['gata'] = '';
        $out['street'] = '';
        $out['ort'] = '';
        $out['city'] = '';
        $out['postnummer'] = '';
        $out['postal'] = '';
        $out['postnr'] = '';
        $out['address'] = '';
        $out['huvudsokande_address'] = '';
        $changed = true;
    }
    $ambiguous = false;
    if ($strict && function_exists('flow_contacts_strict_owners')) {
        $owners = flow_contacts_strict_owners($contact);
        $ambiguous = false;
    } else {
        $owners = flow_contacts_sole_recipient_owners_from($row, $contact, $ambiguous);
    }
    if ($strict || ($owners !== null && $owners !== [])) {
        $owners = is_array($owners) ? $owners : [];
        $huvud = trim((string) ($out['huvudsokande'] ?? $row['huvudsokande'] ?? $row['customer_name'] ?? $row['name'] ?? ''));
        $out['owners'] = $owners;
        $out['medsokande'] = flow_contacts_sole_recipient_med_owners($owners, $huvud);
        $changed = true;
    }
    if ($ambiguous) {
        $out['pnr_name_ambiguous'] = true;
        $changed = true;
    }

    return $changed ? $out : $row;
}

/**
 * Kontaktpersonens personnummer i visningsform. Tomt när ingen ägare har ett.
 * Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $contact
 */
function flow_contacts_sole_contact_person_pnr(array $contact): string
{
    $owners = is_array($contact['owners'] ?? null) ? $contact['owners'] : [];
    $picked = null;
    foreach ($owners as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if (!empty($owner['contact'])) {
            $picked = $owner;
            break;
        }
        if ($picked === null && trim((string) ($owner['name'] ?? '')) !== '') {
            $picked = $owner;
        }
    }
    if (!is_array($picked)) {
        return '';
    }

    return flow_contacts_sole_pnr_text((string) ($picked['personnummer'] ?? ''));
}

/**
 * Ägarens personnummer när namnet finns på exakt en person. Annars tomt.
 *
 * @param array<string, mixed> $contact
 */
function flow_contacts_sole_contact_owner_pnr(array $contact, string $name): string
{
    $nameKey = flow_contacts_sole_name_key($name);
    if ($nameKey === '') {
        return '';
    }
    $hits = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if (flow_contacts_sole_name_key((string) ($owner['name'] ?? '')) === $nameKey) {
            $hits[] = $owner;
        }
    }
    if (count($hits) !== 1) {
        return '';
    }

    return flow_contacts_sole_pnr_text((string) ($hits[0]['personnummer'] ?? ''));
}

/**
 * Kontaktens personnummer när flaggan är på och kontakten har ett. Annars tomt,
 * så anroparen behåller sin nuvarande källa.
 *
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_preferred_pnr(array $row): string
{
    if (!flow_contacts_sole()) {
        return '';
    }
    $contact = flow_contacts_sole_recipient_contact($row);
    if (!is_array($contact)) {
        return '';
    }

    return flow_contacts_sole_contact_person_pnr($contact);
}

/**
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_preferred_owner_pnr(array $row, string $name): string
{
    if (!flow_contacts_sole()) {
        return '';
    }
    $contact = flow_contacts_sole_recipient_contact($row);
    if (!is_array($contact)) {
        return '';
    }

    return flow_contacts_sole_contact_owner_pnr($contact, $name);
}

/**
 * Kontaktens fastighetsbeteckning när flaggan är på och fältet är ifyllt.
 *
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_preferred_fastighet(array $row): string
{
    if (!flow_contacts_sole()) {
        return '';
    }
    $contact = flow_contacts_sole_recipient_contact($row);
    if (!is_array($contact)) {
        return '';
    }

    return trim((string) ($contact['fastighetsbeteckning'] ?? ''));
}

/**
 * Skriver ändrade kundfält till kontakten. När kontakten finns lämnas
 * namn, e-post, telefon och adress kvar bara som contact_id på ordern.
 * Personnummer och Fortnox-fält lämnas.
 *
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 * @return array<string, mixed>
 */
function flow_contacts_sole_divert_order(array $before, array $after): array
{
    if (!flow_contacts_sole() || !function_exists('flow_reminder_save_contact_customer') || !function_exists('flow_kontakt_get')) {
        return $after;
    }
    $id = trim((string) ($before['contact_id'] ?? $after['contact_id'] ?? ''));
    $contact = $id !== '' ? flow_kontakt_get($id) : null;
    if (!is_array($contact)) {
        return $after;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $patch = [];
    $name = trim((string) ($after['huvudsokande'] ?? $after['name'] ?? ''));
    $beforeName = trim((string) ($before['huvudsokande'] ?? $before['name'] ?? ''));
    if ($name !== '' && $name !== $beforeName && $name !== $view['name']) {
        $patch['name'] = $name;
    }
    $email = trim((string) ($after['email'] ?? ''));
    $beforeEmail = trim((string) ($before['email'] ?? ''));
    if ($email !== $beforeEmail && strcasecmp($email, $view['email']) !== 0) {
        $patch['email'] = $email;
    }
    $phone = trim((string) ($after['phone'] ?? ''));
    $beforePhone = trim((string) ($before['phone'] ?? ''));
    if ($phone !== $beforePhone && $phone !== $view['phone']) {
        $patch['phone'] = $phone;
    }
    $address = trim((string) ($after['address'] ?? ''));
    $beforeAddress = trim((string) ($before['address'] ?? ''));
    $gata = trim((string) ($after['gata'] ?? ''));
    $beforeGata = trim((string) ($before['gata'] ?? ''));
    if ($address !== $beforeAddress || $gata !== $beforeGata || trim((string) ($after['ort'] ?? '')) !== trim((string) ($before['ort'] ?? ''))) {
        $source = $gata !== '' ? $gata : $address;
        $parsed = function_exists('flow_address_parts') ? flow_address_parts($source !== '' ? $source : $address) : ['street' => $source, 'city' => '', 'postal' => ''];
        $street = trim((string) ($parsed['street'] ?? ''));
        if ($street === '') {
            $street = $gata !== '' ? $gata : $address;
        }
        $city = trim((string) ($after['ort'] ?? ''));
        if ($city === '') {
            $city = trim((string) ($parsed['city'] ?? ''));
        }
        $postal = trim((string) ($after['postnummer'] ?? $after['postnr'] ?? ''));
        if ($postal === '') {
            $postal = trim((string) ($parsed['postal'] ?? ''));
        }
        if ($street !== '' && $street !== $view['street']) {
            $patch['street'] = $street;
        }
        if ($city !== '' && strcasecmp($city, $view['city']) !== 0) {
            $patch['city'] = $city;
        }
        $postalNorm = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : $postal;
        if ($postalNorm !== '' && $postalNorm !== $view['postal']) {
            $patch['postal'] = $postalNorm;
        }
    }
    if ($patch !== []) {
        flow_reminder_save_contact_customer($id, $patch);
    }

    return flow_contacts_sole_order_strip_customer($after);
}

/**
 * Skriver ändrade kontaktfält från offert eller e-signering till kontakten med exakt
 * den e-posten i aktuell tenant. Ingen träff, tvetydig träff eller flaggan av: skriver inget.
 * Skapar aldrig kontakt. Tomma fält och oförändrade fält lämnas. E-posten skrivs inte.
 *
 * @param array{name?:string,email?:string,phone?:string,street?:string,postal?:string,city?:string} $in
 * @return string|null kontakt-id som fick skrivningen, annars null
 */
function flow_contacts_sole_tillbaka_by_email(array $in): ?string
{
    if (!flow_contacts_sole() || !function_exists('flow_reminder_save_contact_customer') || !function_exists('flow_kontakt_get')) {
        return null;
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) ($in['email'] ?? '')) : strtolower(trim((string) ($in['email'] ?? '')));
    if ($email === '' || (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email))) {
        return null;
    }
    $found = flow_contacts_sole_channel_lookup('email', $email);
    if (!is_array($found)) {
        return null;
    }
    $id = trim((string) ($found['id'] ?? ''));
    if ($id === '') {
        return null;
    }
    $view = flow_contacts_sole_view_from_contact($found);
    $patch = [];
    foreach (['name', 'street', 'postal', 'city'] as $key) {
        $value = trim((string) ($in[$key] ?? ''));
        if ($value !== '' && strcasecmp($value, (string) ($view[$key] ?? '')) !== 0) {
            $patch[$key] = $value;
        }
    }
    $phone = trim((string) ($in['phone'] ?? ''));
    if ($phone !== '') {
        $phoneNorm = function_exists('flow_kontakt_phone') ? flow_kontakt_phone($phone) : $phone;
        $viewPhone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone((string) ($view['phone'] ?? '')) : (string) ($view['phone'] ?? '');
        if ($phoneNorm !== '' && $phoneNorm !== $viewPhone) {
            $patch['phone'] = $phone;
        }
    }
    if ($patch !== []) {
        flow_reminder_save_contact_customer($id, $patch);
    }

    return $id;
}
