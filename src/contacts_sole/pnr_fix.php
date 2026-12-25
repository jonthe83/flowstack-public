<?php

declare(strict_types=1);

/**
 * Rättning av tvetydigt personnummer från Fortnox.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skriver Fortnox personnummer till en ägarplats. Bara när ordern ingår i
 * pnr_name_ambiguous, contact_id är orderns kontakt och fortnox_kundnr är ett
 * kundnummer som redan ligger på ordern eller kontakten. Plats 1 eller 2.
 * Numret valideras och skrivs bara i det fältet, via flow_kontakt_save_input.
 * Det lämnar inte svaret, varken maskat eller i logg. dry=1 skriver inte.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_pnr_fix(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    $dry = flow_contacts_sole_wants_dry($input);
    if (!$store instanceof FlowStore) {
        return flow_contacts_sole_pnr_fix_response(false, 'Ingen lagring.', $dry, false);
    }
    $slot = flow_contacts_sole_pnr_fix_slot($input['slot'] ?? null);
    if ($slot === 0) {
        return flow_contacts_sole_pnr_fix_response(false, 'Ägarplatsen ska vara 1 eller 2.', $dry, false);
    }
    $orderId = (int) ($input['order_id'] ?? 0);
    $contactId = trim((string) ($input['contact_id'] ?? ''));
    $kundnr = trim((string) ($input['fortnox_kundnr'] ?? ''));
    $order = flow_contacts_sole_pnr_fix_order($orderId);
    if ($order === null) {
        return flow_contacts_sole_pnr_fix_response(false, 'Ordern är inte tvetydig.', $dry, false);
    }
    $orderContact = trim((string) ($order['contact_id'] ?? ''));
    if ($contactId === '' || $orderContact === '' || $contactId !== $orderContact) {
        return flow_contacts_sole_pnr_fix_response(false, 'Kontakten hör inte till ordern.', $dry, false);
    }
    $contact = flow_contacts_sole_linked_contact($contactId);
    if (!is_array($contact)) {
        return flow_contacts_sole_pnr_fix_response(false, 'Kontakten hör inte till ordern.', $dry, false);
    }
    $storedNumbers = array_merge(
        flow_contacts_sole_pnr_fix_fortnox_numbers($order),
        flow_contacts_sole_pnr_fix_fortnox_numbers($contact)
    );
    $storedNumbers = array_values(array_unique($storedNumbers));
    if ($storedNumbers === []) {
        return flow_contacts_sole_pnr_fix_response(false, 'Fortnox-kundnummer saknas.', $dry, false);
    }
    if ($kundnr === '' || !flow_contacts_sole_pnr_fix_same($kundnr, $storedNumbers)) {
        return flow_contacts_sole_pnr_fix_response(false, 'Fortnox-kundnumret stämmer inte.', $dry, false);
    }
    $index = $slot - 1;
    $owners = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $i => $owner) {
        if (is_array($owner)) {
            $owners[(int) $i] = $owner;
        }
    }
    if (!isset($owners[$index]) || !is_array($owners[$index])) {
        return flow_contacts_sole_pnr_fix_response(false, 'Ägarplatsen finns inte.', $dry, false);
    }
    if (flow_contacts_sole_pnr_text((string) ($owners[$index]['personnummer'] ?? '')) !== '') {
        return flow_contacts_sole_pnr_fix_response(false, 'Ägarplatsen har redan ett nummer.', $dry, false);
    }
    $fromFortnox = flow_contacts_sole_pnr_fix_fetch($order, $kundnr);
    if ($fromFortnox === null) {
        return flow_contacts_sole_pnr_fix_response(false, 'Fortnox-kunden kunde inte läsas.', $dry, false);
    }
    $digits = function_exists('flow_norm_pnr') ? flow_norm_pnr($fromFortnox) : '';
    if ($digits === '') {
        return flow_contacts_sole_pnr_fix_response(false, 'Personnumret har fel format.', $dry, false);
    }
    $stored = flow_contacts_sole_pnr_owner_store($digits);
    if ($stored === '' || (function_exists('flow_norm_pnr') && flow_norm_pnr($stored) === '')) {
        return flow_contacts_sole_pnr_fix_response(false, 'Personnumret har fel format.', $dry, false);
    }
    if ($dry) {
        return flow_contacts_sole_pnr_fix_response(true, '', true, true);
    }
    if (!function_exists('flow_kontakt_save_input')) {
        return flow_contacts_sole_pnr_fix_response(false, 'Numret kunde inte skrivas.', false, false);
    }
    $beforeOwners = $owners;
    $audit = [
        'who' => flow_contacts_sole_pnr_fix_who(),
        'time' => function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'),
        'order_id' => $orderId,
        'contact_id' => $contactId,
        'slot' => $slot,
        'result' => 'wrote',
    ];
    $batch = flow_contacts_sole_batch();
    $logged = flow_contacts_sole_undo_add($batch, 1, 'owner', 'contact', $contactId, [
        'owners' => $beforeOwners,
        'updated_at' => trim((string) ($contact['updated_at'] ?? '')),
        'audit' => $audit,
    ], [
        'owners' => $beforeOwners,
        'audit' => $audit,
    ]);
    if (!$logged) {
        return flow_contacts_sole_pnr_fix_response(false, 'Ångerloggen kunde inte skrivas. Inget skrevs.', false, false);
    }
    if (flow_contacts_sole()) {
        flow_contacts_sole_pnr_digits_push();
    }
    try {
        $wrote = flow_contacts_sole_pnr_fix_save($contactId, $contact, $owners, $slot, $stored);
    } catch (Throwable) {
        $wrote = false;
    } finally {
        if (flow_contacts_sole()) {
            flow_contacts_sole_pnr_digits_pop();
        }
    }
    if (!$wrote) {
        flow_contacts_sole_undo_mark($batch);

        return flow_contacts_sole_pnr_fix_response(false, 'Numret kunde inte skrivas.', false, false);
    }
    flow_contacts_sole_cache_forget($contactId);

    return flow_contacts_sole_pnr_fix_response(true, '', false, false);
}

/**
 * Skriver numret genom ägarsparningen. Plats 1 och 2. Övriga platser lämnas.
 * En mask på den andra platsen behåller det som redan ligger där.
 *
 * @param array<string, mixed> $contact
 * @param array<int, array<string, mixed>> $owners
 */
function flow_contacts_sole_pnr_fix_save(string $contactId, array $contact, array $owners, int $slot, string $stored): bool
{
    if (!function_exists('flow_kontakt_save_input') || $stored === '') {
        return false;
    }
    foreach ($owners as $i => $owner) {
        if (!is_array($owner) || (int) $i < 2) {
            continue;
        }
        $busy = trim((string) ($owner['name'] ?? ''))
            . trim((string) ($owner['email'] ?? ''))
            . trim((string) ($owner['phone'] ?? ''))
            . trim((string) ($owner['personnummer'] ?? ''));
        if ($busy !== '') {
            return false;
        }
    }
    $input = [
        'id' => $contactId,
        'street' => trim((string) ($contact['street'] ?? '')),
        'postal_code' => trim((string) ($contact['postal_code'] ?? '')),
        'city' => trim((string) ($contact['city'] ?? '')),
        'fastighetsbeteckning' => trim((string) ($contact['fastighetsbeteckning'] ?? '')),
        'contact_person' => '1',
    ];
    if (array_key_exists('ovrigt', $contact)) {
        $input['ovrigt'] = (string) $contact['ovrigt'];
    }
    $company = function_exists('flow_normalize_company') ? flow_normalize_company($contact['company'] ?? null) : null;
    if (is_string($company) && $company !== '') {
        $input['company'] = $company;
    }
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '';
    $input['email'] = $email;
    $input['phone'] = $phone;
    foreach ([1, 2] as $n) {
        $owner = $owners[$n - 1] ?? null;
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $have = trim((string) ($owner['personnummer'] ?? ''));
        $posted = $n === $slot ? $stored : ($have !== '' ? '******' : '');
        if ($name === '' && $posted === '') {
            continue;
        }
        $input['owner_name_' . $n] = $name;
        $input['owner_pnr_' . $n] = $posted;
        if (!empty($owner['contact'])) {
            $input['contact_person'] = (string) $n;
        }
    }
    if (!isset($input['owner_name_' . $slot]) || trim((string) $input['owner_name_' . $slot]) === '') {
        return false;
    }
    try {
        $saved = flow_kontakt_save_input($input);
    } catch (Throwable) {
        return false;
    }

    return is_array($saved) && trim((string) ($saved['id'] ?? '')) === $contactId;
}

function flow_contacts_sole_pnr_fix_slot(mixed $slot): int
{
    if ($slot === 1 || $slot === '1') {
        return 1;
    }
    if ($slot === 2 || $slot === '2') {
        return 2;
    }

    return 0;
}

/** @return array<string, mixed>|null */
function flow_contacts_sole_pnr_fix_order(int $orderId): ?array
{
    if ($orderId <= 0 || !function_exists('flow_purchase_all')) {
        return null;
    }
    foreach (flow_purchase_all() as $row) {
        if (!is_array($row) || (int) ($row['reminder_id'] ?? 0) !== $orderId) {
            continue;
        }
        if (flow_contacts_sole_row_pnr_name_ambiguous($row)) {
            return $row;
        }
    }

    return null;
}

/**
 * Lagrade kundnummer, även sådana som listan inte visar.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_contacts_sole_pnr_fix_fortnox_numbers(array $row): array
{
    $out = [];
    foreach (['fortnox_customer', 'fortnox_customer_number', 'fortnox_kundnummer', 'CustomerNumber'] as $key) {
        if (!array_key_exists($key, $row) || is_array($row[$key])) {
            continue;
        }
        $value = trim((string) $row[$key]);
        if ($value === '' || in_array($value, $out, true)) {
            continue;
        }
        $out[] = $value;
    }

    return $out;
}

/** @param list<string> $stored */
function flow_contacts_sole_pnr_fix_same(string $input, array $stored): bool
{
    foreach ($stored as $have) {
        if (strlen($have) === strlen($input) && hash_equals($have, $input)) {
            return true;
        }
    }

    return false;
}

/** Tomt när Fortnox inte kan läsas. Returvärdet loggas inte. */
function flow_contacts_sole_pnr_fix_fetch(array $order, string $kundnr): ?string
{
    if (!function_exists('flow_fortnox_pnr_client')) {
        require_once dirname(__DIR__) . '/fortnox_pnr.php';
    }
    if (!function_exists('flow_fortnox_pnr_id') || flow_fortnox_pnr_id($kundnr) === '') {
        return null;
    }
    $account = function_exists('flow_ordrar_fortnox_account')
        ? flow_ordrar_fortnox_account(isset($order['company']) ? (string) $order['company'] : null)
        : 'Hq';
    try {
        $api = flow_fortnox_pnr_client($account);
        $customer = $api->getCustomer($kundnr);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($customer)) {
        return null;
    }
    $raw = function_exists('flow_fortnox_pnr_org_field') ? flow_fortnox_pnr_org_field($customer) : '';
    if ($raw === '') {
        foreach (['SocialSecurityNumber', 'personnummer'] as $key) {
            $value = $customer[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $raw = trim($value);
                break;
            }
        }
    }
    $raw = trim($raw);

    return $raw === '' ? null : $raw;
}

function flow_contacts_sole_pnr_fix_who(): string
{
    $who = 'agent';
    if (function_exists('flow_who_me_person')) {
        $person = flow_who_me_person();
        if (is_array($person)) {
            $name = trim((string) ($person['name'] ?? ''));
            if ($name !== '' && !flow_contacts_sole_pnr_list_blocked($name)) {
                $who = $name;
            }
        }
    }

    return $who;
}

function flow_contacts_sole_pnr_fix_response(bool $ok, string $error, bool $dry, bool $wouldWrite): array
{
    if (!$ok) {
        $error = trim($error);
        if ($error === '' || flow_contacts_sole_pnr_list_blocked($error)) {
            $error = 'Det gick inte.';
        }
        $out = ['ok' => false, 'error' => $error];
        if ($dry) {
            $out['dry'] = true;
            $out['would_write'] = false;
        }

        return $out;
    }
    if ($dry) {
        return ['ok' => true, 'dry' => true, 'would_write' => $wouldWrite];
    }

    return ['ok' => true];
}

/** @param array<string, mixed> $row */
function flow_contacts_sole_row_pnr_name_ambiguous(array $row): bool
{
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '') {
        return false;
    }
    $contact = flow_contacts_sole_linked_contact($id);
    if (!is_array($contact)) {
        return false;
    }
    $ambiguous = false;
    flow_contacts_sole_recipient_owners_from($row, $contact, $ambiguous);

    return $ambiguous;
}
