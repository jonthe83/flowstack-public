<?php

declare(strict_types=1);

/**
 * Länkpost: index, ledtråd, skapa, skriv länk och stämpling.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kopplar en ny rad när flaggan är på. Kopian rörs inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_link_record(FlowStore $store, string $kind, array $row, bool $create = true): array
{
    if (!flow_contacts_sole() || flow_contacts_sole_write_error($store) !== '') {
        return $row;
    }
    // Redan satt länk lämnas, innan någon ny kontakt skapas.
    $existing = flow_contacts_sole_cid($row['contact_id'] ?? null);
    if ($existing !== '') {
        return $row;
    }
    $hint = flow_contacts_sole_hint($kind, $row);
    if ($kind === 'booking' && flow_contacts_sole_booking_link_skips_create($hint)) {
        $siblingIds = flow_contacts_sole_booking_sibling_ids((int) ($row['id'] ?? 0));
        $recordId = (int) ($row['id'] ?? 0);
        if (count($siblingIds) === 1 && $recordId > 0 && flow_contacts_sole_write_link($store, 'booking', $recordId, $siblingIds[0])) {
            if (function_exists('flow_reminder_contacts_bump')) {
                flow_reminder_contacts_bump();
            }
            $fresh = $store->getBooking($recordId);

            return is_array($fresh) ? $fresh : $row;
        }

        return $row;
    }
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    $index = flow_contacts_sole_index($contacts);
    $resolved = flow_contacts_sole_resolve($contacts, $index, $hint);
    if ($resolved === null && !$create) {
        return $row; // Bokningsformuläret länkar bara till befintlig kontakt (#1120).
    }
    if ($resolved === null) {
        $fresh = flow_contacts_sole_create($hint);
        $resolved = is_array($fresh) ? trim((string) ($fresh['id'] ?? '')) : '';
    }
    if ($resolved === '') {
        return $row;
    }
    $recordId = $kind === 'order' ? (int) ($row['reminder_id'] ?? 0) : (int) ($row['id'] ?? 0);
    if ($recordId <= 0 || !flow_contacts_sole_write_link($store, $kind, $recordId, $resolved)) {
        return $row;
    }
    if (function_exists('flow_reminder_contacts_bump')) {
        flow_reminder_contacts_bump();
    }
    if ($kind === 'reminder') {
        $fresh = $store->getReminder($recordId);

        return is_array($fresh) ? $fresh : $row;
    }
    if ($kind === 'booking') {
        $fresh = $store->getBooking($recordId);

        return is_array($fresh) ? $fresh : $row;
    }
    if ($kind === 'order' && function_exists('flow_purchase_get')) {
        $fresh = flow_purchase_get($recordId);

        return is_array($fresh) ? $fresh : $row;
    }

    return $row;
}

/**
 * @param array<string, mixed> $contacts
 * @return array{email:array<string,string>,phone:array<string,string>}
 */
function flow_contacts_sole_index(array $contacts): array
{
    $index = ['email' => [], 'phone' => []];
    foreach ($contacts as $row) {
        if (is_array($row)) {
            flow_contacts_sole_index_add($index, $row);
        }
    }

    return $index;
}

/**
 * @param array{email:array<string,string>,phone:array<string,string>} $index
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_index_add(array &$index, array $row): void
{
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '') {
        return;
    }
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
    if ($email !== '' && !isset($index['email'][$email]) && (!function_exists('flow_kontakt_address_blocked') || !flow_kontakt_address_blocked($email))) {
        $index['email'][$email] = $id;
    }
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
    if ($phone !== '' && !isset($index['phone'][$phone]) && (!function_exists('flow_kontakt_phone_blocked') || !flow_kontakt_phone_blocked($phone))) {
        $index['phone'][$phone] = $id;
    }
}

/**
 * @param array<string, mixed> $row
 * @return array{contact_id:string,name:string,email:string,phone:string,street:string,street_key:string,postal:string,city:string}
 */
function flow_contacts_sole_hint(string $kind, array $row): array
{
    if ($kind === 'order') {
        $name = trim((string) ($row['huvudsokande'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($row['name'] ?? ''));
        }
        if ($name === '') {
            $applicant = is_array($row['applicant'] ?? null) ? $row['applicant'] : [];
            $name = trim((string) ($applicant['name'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($row['customer_name'] ?? ''));
        }
        $email = trim((string) ($row['email'] ?? ''));
        $phone = trim((string) ($row['phone'] ?? ''));
        $address = trim((string) ($row['address'] ?? ''));
        if ($address === '') {
            $address = trim((string) ($row['huvudsokande_address'] ?? $row['gata'] ?? ''));
        }
        $city = trim((string) ($row['ort'] ?? $row['city'] ?? ''));
        $postal = trim((string) ($row['postnummer'] ?? $row['postnr'] ?? $row['postal'] ?? ''));
    } elseif ($kind === 'booking') {
        $name = trim((string) ($row['customer_name'] ?? ''));
        $email = trim((string) ($row['email'] ?? ''));
        $phone = trim((string) ($row['phone'] ?? ''));
        $address = trim((string) ($row['address'] ?? ''));
        $city = '';
        $postal = '';
    } else {
        $name = trim((string) ($row['customer_name'] ?? ''));
        $email = trim((string) ($row['email'] ?? ''));
        $phone = trim((string) ($row['phone'] ?? ''));
        $address = trim((string) ($row['address'] ?? ''));
        $city = trim((string) ($row['ort'] ?? ''));
        $postal = trim((string) ($row['postal'] ?? ''));
    }
    $parsed = function_exists('flow_kontakt_parse_address') ? flow_kontakt_parse_address($address) : ['street' => $address, 'street_key' => '', 'postal' => '', 'city' => ''];
    $street = trim((string) ($parsed['street'] ?? ''));
    if ($street === '' && $kind === 'order') {
        $street = trim((string) ($row['gata'] ?? ''));
    }
    if ($city === '') {
        $city = trim((string) ($parsed['city'] ?? ''));
    }
    if ($postal === '') {
        $postal = trim((string) ($parsed['postal'] ?? ''));
    }
    if (function_exists('flow_kontakt_email')) {
        $email = flow_kontakt_email($email);
    }
    if ($email !== '' && function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
        $email = '';
    }
    if (function_exists('flow_kontakt_phone')) {
        $phone = flow_kontakt_phone($phone);
    }
    if ($phone !== '' && function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    if (function_exists('flow_kontakt_city_name')) {
        $city = flow_kontakt_city_name($city);
    }
    if (function_exists('flow_kontakt_postal')) {
        $postal = flow_kontakt_postal($postal);
    }
    $streetKey = trim((string) ($parsed['street_key'] ?? ''));
    if ($streetKey === '' && $street !== '' && function_exists('flow_kontakt_street_key')) {
        $streetKey = flow_kontakt_street_key($street);
    }

    return [
        'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'street' => $street,
        'street_key' => $streetKey,
        'postal' => $postal,
        'city' => $city,
    ];
}

/**
 * Befintlig länk, sedan mejl, telefon och adress.
 *
 * @param array<string, mixed> $contacts
 * @param array{email:array<string,string>,phone:array<string,string>} $index
 * @param array{contact_id:string,name:string,email:string,phone:string,street:string,street_key:string,postal:string,city:string} $hint
 */
function flow_contacts_sole_resolve(array $contacts, array $index, array $hint): ?string
{
    $existing = $hint['contact_id'];
    if ($existing !== '' && isset($contacts[$existing]) && is_array($contacts[$existing])) {
        return $existing;
    }
    if ($hint['email'] !== '' && isset($index['email'][$hint['email']])) {
        return $index['email'][$hint['email']];
    }
    if ($hint['phone'] !== '' && isset($index['phone'][$hint['phone']])) {
        return $index['phone'][$hint['phone']];
    }
    if ($hint['street_key'] !== '' && function_exists('flow_kontakt_find')) {
        $found = flow_kontakt_find($contacts, $hint['street_key'], $hint['postal'], '', '', true, $hint['name'], $hint['city']);
        if (is_string($found) && $found !== '') {
            return $found;
        }
    }

    return null;
}

/**
 * @param array{contact_id:string,name:string,email:string,phone:string,street:string,street_key:string,postal:string,city:string} $hint
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_create(array $hint): ?array
{
    if (!function_exists('flow_kontakt_blank') || !function_exists('flow_kontakter_mutate')) {
        return null;
    }
    $made = flow_kontakt_blank([
        'name' => $hint['name'],
        'email' => $hint['email'],
        'phone' => $hint['phone'],
        'street' => $hint['street'],
        'street_key' => $hint['street_key'],
        'postal_code' => $hint['postal'],
        'city' => $hint['city'],
        'source' => 'contacts_sole',
    ]);
    $saved = flow_kontakter_mutate(static function (array &$contacts) use ($made): ?array {
        $id = trim((string) ($made['id'] ?? ''));
        if ($id === '') {
            return null;
        }
        $contacts[$id] = $made;

        return $made;
    });
    if (is_array($saved)) {
        $createdId = trim((string) ($saved['id'] ?? ''));
        flow_contacts_sole_cache_forget($createdId !== '' ? $createdId : null);
    }

    return is_array($saved) ? $saved : null;
}

function flow_contacts_sole_write_link(FlowStore $store, string $kind, int $id, string $contactId): bool
{
    $ok = flow_contacts_sole_stamp($store, $kind, $id, $contactId, null);
    if ($ok) {
        flow_contacts_sole_fill_after_link($store, $kind, $id, $contactId);
    }

    return $ok;
}

/**
 * Länkad rad: kontaktens tomma fält fylls från radens kopia (aldrig överskrivning,
 * se flow_contacts_fill_empty_from_row). Kastar aldrig. Länken är redan skriven.
 */
function flow_contacts_sole_fill_after_link(FlowStore $store, string $kind, int $id, string $contactId): void
{
    if (!function_exists('flow_contacts_fill_empty_from_row') || !function_exists('flow_contacts_gap_reload')) {
        return;
    }
    try {
        $table = $kind === 'order' ? 'orders' : ($kind === 'booking' ? 'bookings' : 'reminders');
        $row = flow_contacts_gap_reload($store, $table, $id);
        if ($row !== []) {
            flow_contacts_fill_empty_from_row($contactId, flow_contacts_gap_source_row($store, $table, $id, $row), 'link');
        }
    } catch (Throwable) {
        // Länken är redan skriven. Påfyllnaden är en bonus.
    }
}

/**
 * Sätter bara contact_id. updated_at lämnas. $expect null betyder att fältet måste vara tomt.
 */
function flow_contacts_sole_stamp(FlowStore $store, string $kind, int $id, string $next, ?string $expect): bool
{
    if ($id <= 0 || ($expect === null && $next === '')) {
        return false;
    }
    if ($kind === 'order') {
        return flow_contacts_sole_stamp_order($id, $next, $expect);
    }
    if ($kind !== 'reminder' && $kind !== 'booking' || !$store instanceof FlowPdoStore) {
        return false;
    }
    try {
        $pdo = $store->pdo();
    } catch (Throwable) {
        return false;
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return false;
    }
    $table = $kind === 'booking' ? 'bookings' : 'reminders';
    if ($expect === null) {
        $sqlText = 'UPDATE ' . $table . ' SET contact_id = ? WHERE ' . flow_tenant_and($table) . 'id = ? AND (contact_id IS NULL OR contact_id = \'\')';
        $stmt = $pdo->prepare($sqlText);
        $stmt->execute(array_merge([$next], flow_tenant_args($table, [$id])));
    } else {
        $sqlText = 'UPDATE ' . $table . ' SET contact_id = ? WHERE ' . flow_tenant_and($table) . 'id = ? AND contact_id = ?';
        $stmt = $pdo->prepare($sqlText);
        $stmt->execute(array_merge([$next], flow_tenant_args($table, [$id, $expect])));
    }

    return $stmt->rowCount() === 1;
}

function flow_contacts_sole_stamp_order(int $id, string $next, ?string $expect): bool
{
    $pdo = function_exists('flow_purchase_sql_pdo') ? flow_purchase_sql_pdo() : null;
    if (!$pdo instanceof PDO || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return false;
    }

    return flow_contacts_sole_stamp_order_sql($pdo, $id, $next, $expect);
}

function flow_contacts_sole_stamp_order_sql(PDO $pdo, int $id, string $next, ?string $expect): bool
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $payload = flow_order_repository()->lockPayload($pdo, $id, $mysql);
        $row = is_string($payload) ? json_decode($payload, true) : null;
        if (!is_array($row)) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return false;
        }
        $current = flow_contacts_sole_cid($row['contact_id'] ?? null);
        if (($expect === null && $current !== '') || ($expect !== null && $current !== $expect)) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return false;
        }
        $row['contact_id'] = $next;
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return false;
        }
        $listJson = function_exists('flow_sql_purchases_list_json') ? flow_sql_purchases_list_json($row) : $json;
        flow_order_repository()->updateStampedContact($pdo, $json, mb_substr($next, 0, 64), $listJson, $id);
        if ($own) {
            $pdo->commit();
        }
        if (function_exists('flow_purchase_cache_note')) {
            flow_purchase_cache_note($id, $row);
        }

        return true;
    } catch (Throwable) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return false;
    }
}
