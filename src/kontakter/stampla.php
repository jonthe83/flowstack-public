<?php

declare(strict_types=1);

/**
 * Stämpling och rensning av kontakt-id på påminnelse, bokning, order och inkorg.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakt_stamp_reminder(FlowStore $store, int $id, string $contactId): bool
{
    if ($id <= 0 || $contactId === '') {
        return false;
    }
    $row = $store->getReminder($id);
    $existing = trim((string) ($row['contact_id'] ?? ''));
    if (!$row || ($existing !== '' && $existing !== $contactId)) {
        return false;
    }
    if ($existing === $contactId) {
        return true;
    }
    if ($store instanceof FlowPdoStore) {
        ReminderRepository::prepare($store->pdo(), 'rcfcaef531e')->execute([$contactId, flow_tenant_param(), $id]);
        return true;
    }
    $store->saveReminder($id, ['contact_id' => $contactId]);
    return true;
}

function flow_kontakt_stamp_booking(FlowStore $store, int $id, string $contactId): bool
{
    if ($id <= 0 || $contactId === '') {
        return false;
    }
    $row = $store->getBooking($id);
    if (!$row || (string) ($row['contact_id'] ?? '') !== '') {
        return false;
    }
    if ($store instanceof FlowPdoStore) {
        flow_booking_repository($store->pdo())->setContactIfEmpty($id, $contactId);
        return true;
    }
    $store->saveBooking($id, ['contact_id' => $contactId]);
    return true;
}

/** @param array<string, mixed> $order */
function flow_kontakt_order_is_closed(array $order): bool
{
    if (!empty($order['allt_klart'])) {
        return true;
    }
    return trim((string) ($order['closed_at'] ?? '')) !== '';
}

/** Sätter contact_id på en öppen order via radlås. Skriver inte om övriga ordrar. */
function flow_kontakt_stamp_order(int $reminderId, string $contactId): bool
{
    if ($reminderId <= 0 || $contactId === '' || (!flow_kontakt_orders_enabled() || !function_exists('flow_purchase_patch'))) {
        return false;
    }
    $changed = false;
    $result = flow_purchase_patch($reminderId, function (array $row) use ($contactId, &$changed): ?array {
        if (flow_kontakt_order_is_closed($row) || (string) ($row['contact_id'] ?? '') !== '') {
            return null;
        }
        $row['contact_id'] = $contactId;
        $changed = true;
        return $row;
    });
    return $changed && is_array($result);
}

/** Sätter contact_id på en inkorgskontakt. Övriga fält lämnas. Redan satt id rörs inte. */
function flow_kontakt_stamp_inbox(string $id, string $contactId): bool
{
    $id = trim($id);
    $contactId = trim($contactId);
    if ($id === '' || $contactId === '') {
        return false;
    }
    if (function_exists('flow_inkorg_contacts_archived') && flow_inkorg_contacts_archived()) {
        return false;
    }
    if (!function_exists('flow_inkorg_contacts') || !function_exists('flow_inkorg_locked')) {
        return false;
    }
    $row = flow_inkorg_contacts()[$id] ?? null;
    if (!is_array($row) || trim((string) ($row['contact_id'] ?? '')) !== '') {
        return false;
    }
    $wrote = false;
    flow_kontakt_inbox_locked(static function (?array $data) use ($id, $contactId, &$wrote): array {
        $data = is_array($data) ? $data : ['contacts' => []];
        $contacts = is_array($data['contacts'] ?? null) ? $data['contacts'] : [];
        if (!isset($contacts[$id]) || !is_array($contacts[$id]) || trim((string) ($contacts[$id]['contact_id'] ?? '')) !== '') {
            return [false, null];
        }
        $contacts[$id]['contact_id'] = $contactId;
        $data['contacts'] = $contacts;
        $wrote = true;
        return [true, $data];
    });
    return $wrote;
}

/** Tar bara bort contact_id. Övriga fält, tider och stängda ordrar lämnas orörda. */
function flow_kontakt_clear_reminder(FlowStore $store, int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    if (function_exists('flow_contacts_strict_assert_link')) {
        flow_contacts_strict_assert_link('reminder', '');
    }
    $row = $store->getReminder($id);
    if (!$row || trim((string) ($row['contact_id'] ?? '')) === '') {
        return false;
    }
    if ($store instanceof FlowPdoStore) {
        ReminderRepository::prepare($store->pdo(), 'r7594c4f311')->execute([flow_tenant_param(), $id]);
        return true;
    }
    $store->saveReminder($id, ['contact_id' => null]);
    return true;
}

/** Tar bara bort contact_id. Bokningens tid och egna fält lämnas orörda. Bokning får sakna kontakt, även under STRICT. */
function flow_kontakt_clear_booking(FlowStore $store, int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $row = $store->getBooking($id);
    if (!$row || trim((string) ($row['contact_id'] ?? '')) === '') {
        return false;
    }
    if ($store instanceof FlowPdoStore) {
        flow_booking_repository($store->pdo())->clearContact($id);
        return true;
    }
    $store->saveBooking($id, ['contact_id' => null]);
    return true;
}

/** Tar bara bort contact_id, även på en stängd order. Övriga orderfält rörs inte. */
function flow_kontakt_clear_order(int $reminderId): bool
{
    if ($reminderId <= 0 || (!flow_kontakt_orders_enabled() || !function_exists('flow_purchase_patch'))) {
        return false;
    }
    if (function_exists('flow_contacts_strict_assert_link')) {
        flow_contacts_strict_assert_link('order', '');
    }
    $changed = false;
    $result = flow_purchase_patch($reminderId, function (array $row) use (&$changed): ?array {
        if (trim((string) ($row['contact_id'] ?? '')) === '') {
            return null;
        }
        $row['contact_id'] = '';
        $changed = true;
        return $row;
    });
    return $changed && is_array($result);
}

/**
 * Fyller tom gata, postnummer och ort på en redan kopplad kontakt.
 * Namn, e-post och telefon lämnas. Ingenting skrivs om inget fattas.
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $hint
 * @param array<string, mixed> $reminder
 * @return array<string, mixed>
 */
function flow_kontakt_fill_reminder_place(string $id, array $existing, array $hint, array $reminder): array
{
    $address = trim((string) ($hint['address'] ?? ''));
    if ($address === '') {
        $address = trim((string) ($reminder['address'] ?? ''));
    }
    $parsed = flow_kontakt_parse_address($address);
    $city = $parsed['city'] !== ''
        ? flow_kontakt_city_name($parsed['city'])
        : flow_kontakt_city_name(trim((string) ($hint['city'] ?? $reminder['ort'] ?? '')));
    $postal = $parsed['postal'] !== ''
        ? $parsed['postal']
        : flow_kontakt_postal((string) ($hint['postal_code'] ?? $reminder['postal'] ?? ''));
    $place = [
        'street' => $parsed['street'],
        'street_key' => $parsed['street_key'],
        'postal_code' => $postal,
        'city' => $city,
        'fastighetsbeteckning' => trim((string) ($hint['fastighetsbeteckning'] ?? '')),
    ];
    $hadStreet = trim((string) ($existing['street'] ?? '')) !== '';
    $haveKey = flow_kontakt_effective_street_key((string) ($existing['street'] ?? ''), (string) ($existing['street_key'] ?? ''));
    $wantKey = (string) ($place['street_key'] ?? '');
    $sameStreet = $hadStreet && $wantKey !== '' && flow_kontakt_street_keys_equal($haveKey, $wantKey);
    $haveCity = flow_kontakt_city_name((string) ($existing['city'] ?? ''));
    $cityDiffers = $haveCity !== '' && $city !== '' && flow_kontakt_city_key($haveCity) !== flow_kontakt_city_key($city);
    if ($hadStreet && trim((string) ($place['street'] ?? '')) !== '' && (!$sameStreet || $cityDiffers)) {
        return $existing;
    }
    $filled = flow_kontakt_fill_blanks($existing, $place);
    $same = (string) ($filled['street'] ?? '') === (string) ($existing['street'] ?? '')
        && (string) ($filled['street_key'] ?? '') === (string) ($existing['street_key'] ?? '')
        && (string) ($filled['postal_code'] ?? '') === (string) ($existing['postal_code'] ?? '')
        && (string) ($filled['city'] ?? '') === (string) ($existing['city'] ?? '')
        && (string) ($filled['fastighetsbeteckning'] ?? '') === (string) ($existing['fastighetsbeteckning'] ?? '');
    if ($same) {
        return $existing;
    }
    $saved = flow_kontakter_mutate_ids([$id], function (array &$contacts) use ($id, $filled): ?array {
        if (!isset($contacts[$id]) || !is_array($contacts[$id])) {
            return null;
        }
        $contacts[$id] = array_merge($contacts[$id], [
            'street' => (string) ($filled['street'] ?? ''),
            'street_key' => (string) ($filled['street_key'] ?? ''),
            'postal_code' => (string) ($filled['postal_code'] ?? ''),
            'city' => (string) ($filled['city'] ?? ''),
            'fastighetsbeteckning' => (string) ($filled['fastighetsbeteckning'] ?? ''),
            'updated_at' => function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'),
        ]);
        return $contacts[$id];
    });
    return is_array($saved) ? $saved : $filled;
}

/**
 * Kopplar en påminnelse som just skapats från inkorgen. Skriver bara contact_id
 * på påminnelsen. Saknat uppslag stoppar inte påminnelsen.
 *
 * @param array<string, mixed> $reminder
 * @param array<string, mixed> $hint
 */
function flow_kontakt_attach_reminder(FlowStore $store, array $reminder, array $hint = []): ?array
{
    $id = (int) ($reminder['id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    if (function_exists('flow_contacts_sole') && flow_contacts_sole()) {
        if (trim((string) ($hint['city'] ?? '')) === '') {
            $hint['city'] = trim((string) ($reminder['ort'] ?? ''));
        }
        if (trim((string) ($hint['postal_code'] ?? '')) === '') {
            $hint['postal_code'] = trim((string) ($reminder['postal'] ?? ''));
        }
    }
    if ((string) ($reminder['contact_id'] ?? '') !== '') {
        $existingId = (string) $reminder['contact_id'];
        $existing = flow_kontakt_fetch($existingId);
        if (!is_array($existing)) {
            return null;
        }
        return flow_kontakt_fill_reminder_place($existingId, $existing, $hint, $reminder);
    }
    try {
        $address = trim((string) ($hint['address'] ?? ''));
        if ($address === '') {
            $address = trim((string) ($reminder['address'] ?? ''));
        }
        $contact = flow_kontakt_find_or_create([
            'name' => trim((string) ($hint['name'] ?? $reminder['customer_name'] ?? '')),
            'email' => trim((string) ($hint['email'] ?? $reminder['email'] ?? '')),
            'phone' => trim((string) ($hint['phone'] ?? $reminder['phone'] ?? '')),
            'address' => $address,
            'city' => trim((string) ($hint['city'] ?? $reminder['ort'] ?? '')),
            'postal_code' => (string) ($hint['postal_code'] ?? ''),
            'company' => (string) ($hint['company'] ?? $reminder['company'] ?? ''),
            'thread_id' => (string) ($hint['thread_id'] ?? $reminder['thread_id'] ?? ''),
            'personnummer' => (string) ($hint['personnummer'] ?? ''),
            'fastighetsbeteckning' => (string) ($hint['fastighetsbeteckning'] ?? ''),
            'require_postal' => !empty($hint['require_postal']),
        ], function_exists('flow_lead_classify_attach_flags') ? flow_lead_classify_attach_flags($hint)['lookup'] : true, false, true);
        if (!is_array($contact) || (string) ($contact['id'] ?? '') === '') {
            return null;
        }
        flow_kontakt_stamp_reminder($store, $id, (string) $contact['id']);
        if (function_exists('flow_contacts_sole') && flow_contacts_sole()) {
            $current = flow_kontakt_fetch((string) $contact['id']);
            if (is_array($current)) {
                $contact = flow_kontakt_fill_reminder_place((string) $contact['id'], $current, $hint, $reminder);
            }
        }
        $noted = flow_kontakt_note_reminder_address((string) $contact['id'], $id, [
            'name' => trim((string) ($hint['name'] ?? $reminder['customer_name'] ?? '')),
            'email' => trim((string) ($hint['email'] ?? $reminder['email'] ?? '')),
            'phone' => trim((string) ($hint['phone'] ?? $reminder['phone'] ?? '')),
            'address' => $address,
            'city' => trim((string) ($hint['city'] ?? $reminder['ort'] ?? '')),
            'postal_code' => (string) ($hint['postal_code'] ?? $reminder['postal'] ?? ''),
        ]);
        return is_array($noted) ? $noted : $contact;
    } catch (Throwable) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('kontakter', 'Kunde inte koppla kontakt till påminnelse ' . $id);
        }
        return null;
    }
}
