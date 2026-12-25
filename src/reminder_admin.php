<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * reminder.set_owner, reminder.set_address, reminder.set_email, reminder.create_manual
 * och reminder.set_contact.
 * dry=1 är standard och skriver inget. dry=0 skriver påminnelsen och,
 * för adress, den kopplade kontakten. create_manual skapar påminnelse och
 * kontakt samma väg som ett lead, utan offert, bekräftelse eller sms.
 * Gamla värden ligger i reminder_admin_audit (skalära kolumner) så raden kan ångras.
 */

function flow_reminder_admin_wants_dry(array $input): bool
{
    if (function_exists('flow_ordrar_backfill_wants_dry')) {
        return flow_ordrar_backfill_wants_dry($input);
    }
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];

    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_reminder_admin_audit_pdo(): ?PDO
{
    if (!function_exists('flow_inbox_contact_set_email_audit_pdo')) {
        return null;
    }
    $pdo = flow_inbox_contact_set_email_audit_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_ensure_reminder_admin_audit')) {
        return null;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    flow_ensure_reminder_admin_audit($pdo, $driver === 'mysql' ? 'mysql' : 'sqlite');

    return $pdo;
}

/**
 * En träff i personalistan. Tomt, okänt eller tvetydigt namn ger ingen rad.
 *
 * @return array{ok:bool, error?:string, person?:array<string, mixed>}
 */
function flow_reminder_admin_staff(string $given): array
{
    $given = trim($given);
    if ($given === '') {
        return ['ok' => false, 'error' => 'ange ägare'];
    }
    $hits = [];
    foreach (flow_people() as $row) {
        if (flow_person_alias_matches($row, $given)) {
            $hits[(string) $row['email']] = $row;
        }
    }
    if ($hits === []) {
        return ['ok' => false, 'error' => 'ägaren finns inte i personalistan'];
    }
    if (count($hits) !== 1) {
        return ['ok' => false, 'error' => 'ägaren är inte entydig i personalistan'];
    }

    return ['ok' => true, 'person' => array_values($hits)[0]];
}

function flow_reminder_admin_owner_label(array $row): string
{
    $raw = trim((string) ($row['person'] ?? ''));
    if ($raw === '') {
        return '';
    }
    $match = flow_reminder_admin_staff($raw);

    return !empty($match['ok']) && is_array($match['person'] ?? null)
        ? trim((string) ($match['person']['name'] ?? ''))
        : $raw;
}

/**
 * @param array<string, mixed> $row
 * @return array{street:string, zip:string, city:string}
 */
function flow_reminder_admin_place(array $row): array
{
    $parts = function_exists('flow_address_parts')
        ? flow_address_parts((string) ($row['address'] ?? ''))
        : ['street' => trim((string) ($row['address'] ?? '')), 'postal' => '', 'city' => ''];
    $street = trim((string) ($parts['street'] ?? ''));
    if ($street === '') {
        $street = trim((string) ($row['address'] ?? ''));
    }
    $zip = trim((string) ($row['postal'] ?? ''));
    if ($zip === '') {
        $zip = trim((string) ($parts['postal'] ?? ''));
    }
    $city = trim((string) ($row['ort'] ?? ''));
    if ($city === '') {
        $city = trim((string) ($parts['city'] ?? ''));
    }
    if ($zip !== '' && function_exists('flow_kontakt_postal')) {
        $norm = flow_kontakt_postal($zip);
        if ($norm !== '') {
            $zip = $norm;
        }
    }
    if ($city !== '' && function_exists('flow_address_town')) {
        $city = flow_address_town($city);
    }

    return ['street' => $street, 'zip' => $zip, 'city' => $city];
}

/**
 * @param array<string, mixed> $contact
 * @return array{street:string, zip:string, city:string}
 */
function flow_reminder_admin_contact_place(array $contact): array
{
    $street = trim((string) ($contact['street'] ?? ''));
    $zip = trim((string) ($contact['postal_code'] ?? ''));
    if ($zip !== '' && function_exists('flow_kontakt_postal')) {
        $norm = flow_kontakt_postal($zip);
        if ($norm !== '') {
            $zip = $norm;
        }
    }
    $city = trim((string) ($contact['city'] ?? ''));
    if ($city !== '' && function_exists('flow_address_town')) {
        $city = flow_address_town($city);
    }

    return ['street' => $street, 'zip' => $zip, 'city' => $city];
}

/** @param array{street:string, zip:string, city:string} $place */
function flow_reminder_admin_place_text(array $place): string
{
    $street = $place['street'];
    $tail = trim($place['zip'] . ' ' . $place['city']);
    if ($street === '') {
        return $tail;
    }
    if ($tail === '') {
        return $street;
    }

    return $street . ', ' . $tail;
}

/** @param array{street:string, zip:string, city:string} $a @param array{street:string, zip:string, city:string} $b */
function flow_reminder_admin_place_same(array $a, array $b): bool
{
    return $a['street'] === $b['street'] && $a['zip'] === $b['zip'] && $a['city'] === $b['city'];
}

/**
 * Påminnelsen har en egen adresskopia. När kopiorna är avstängda och
 * contact_id finns är adressen bara kontaktens, och de fälten skrivs inte.
 */
function flow_reminder_admin_owns_address(array $row): bool
{
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    if ($contactId !== '' && function_exists('flow_contacts_copies_hold') && flow_contacts_copies_hold()) {
        return false;
    }
    if ($contactId === '') {
        return true;
    }

    return trim((string) ($row['address'] ?? '')) !== ''
        || trim((string) ($row['postal'] ?? '')) !== ''
        || trim((string) ($row['ort'] ?? '')) !== '';
}

function flow_reminder_admin_note(array $row, string $line): string
{
    $text = function_exists('flow_reminder_notes_text')
        ? flow_reminder_notes_text($row)
        : trim((string) ($row['note'] ?? ''));
    $text = trim($text);

    return $text === '' ? $line : $text . "\n" . $line;
}

/**
 * @param array<string, string> $fields
 */
function flow_reminder_admin_audit(int $id, string $action, array $fields): bool
{
    if ($id <= 0 || !in_array($action, ['set_owner', 'set_address', 'set_email', 'create_manual', 'set_contact'], true)) {
        return false;
    }
    $pdo = flow_reminder_admin_audit_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    ReminderRepository::prepare($pdo, 'rf6fa9704ed')->execute([
        $at,
        $id,
        $action,
        $fields['old_owner'] ?? '',
        $fields['new_owner'] ?? '',
        $fields['old_street'] ?? '',
        $fields['new_street'] ?? '',
        $fields['old_zip'] ?? '',
        $fields['new_zip'] ?? '',
        $fields['old_city'] ?? '',
        $fields['new_city'] ?? '',
        $fields['contact_id'] ?? '',
        $fields['old_contact_street'] ?? '',
        $fields['old_contact_zip'] ?? '',
        $fields['old_contact_city'] ?? '',
        $fields['new_contact_street'] ?? '',
        $fields['new_contact_zip'] ?? '',
        $fields['new_contact_city'] ?? '',
        $fields['old_email'] ?? '',
        $fields['new_email'] ?? '',
    ]);

    return true;
}

/** @return list<array<string, mixed>> */
function flow_reminder_admin_audit_list(): array
{
    $pdo = flow_reminder_admin_audit_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $rows = ReminderRepository::query($pdo, 'r66fede3c98')->fetchAll();

    return is_array($rows) ? $rows : [];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_set_owner(FlowStore $store, array $input): array
{
    $dry = flow_reminder_admin_wants_dry($input);
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'id saknas', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 422];
    }
    if (!array_key_exists('owner', $input) || is_array($input['owner'])) {
        return ['ok' => false, 'error' => 'ange ägare', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 422];
    }
    $match = flow_reminder_admin_staff((string) $input['owner']);
    if (empty($match['ok']) || !is_array($match['person'] ?? null)) {
        return [
            'ok' => false,
            'error' => (string) ($match['error'] ?? 'ägaren finns inte i personalistan'),
            'action' => 'reminder.set_owner',
            'would_send' => false,
            'status' => 422,
        ];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'action' => 'reminder.set_owner', 'id' => $id, 'would_send' => false, 'status' => 404];
    }
    $before = flow_reminder_admin_owner_label($row);
    $after = trim((string) ($match['person']['name'] ?? ''));
    $afterId = trim((string) ($match['person']['id'] ?? ''));
    $changed = $before !== $after;
    $links = [
        'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        'thread_id' => trim((string) ($row['thread_id'] ?? '')),
        'booking_id' => (int) ($row['booking_id'] ?? 0),
        'list_id' => (int) ($row['list_id'] ?? 0),
    ];
    $out = [
        'ok' => true,
        'action' => 'reminder.set_owner',
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'before' => $before,
        'after' => $after,
        'written' => 0,
        'would_send' => false,
        'contact_id' => $links['contact_id'],
        'thread_id' => $links['thread_id'],
        'booking_id' => $links['booking_id'],
        'list_id' => $links['list_id'],
        'status' => 200,
    ];
    if ($dry || !$changed) {
        return $out;
    }
    if (flow_reminder_admin_audit_pdo() === null) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 500];
    }
    $line = 'Ägare: ' . ($before !== '' ? $before : '(tom)') . ' → ' . $after;
    $saved = $store->saveReminder($id, [
        'person' => $afterId !== '' ? $afterId : $after,
        'note' => flow_reminder_admin_note($row, $line),
        'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
    ]);
    $fresh = is_array($saved) ? $saved : $store->getReminder($id);
    if (!is_array($fresh) || flow_reminder_admin_owner_label($fresh) !== $after) {
        return ['ok' => false, 'error' => 'ägaren skrevs inte', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 409];
    }
    if (
        trim((string) ($fresh['contact_id'] ?? '')) !== $links['contact_id']
        || trim((string) ($fresh['thread_id'] ?? '')) !== $links['thread_id']
        || (int) ($fresh['booking_id'] ?? 0) !== $links['booking_id']
        || (int) ($fresh['list_id'] ?? 0) !== $links['list_id']
    ) {
        return ['ok' => false, 'error' => 'länkarna rördes', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 409];
    }
    if (!flow_reminder_admin_audit($id, 'set_owner', [
        'old_owner' => $before,
        'new_owner' => $after,
        'contact_id' => $links['contact_id'],
    ])) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_owner', 'would_send' => false, 'status' => 500];
    }
    $out['written'] = 1;

    return $out;
}

/**
 * @param array<string, mixed> $input
 * @return array{ok:bool, error?:string, place?:array{street:string, zip:string, city:string}}
 */
function flow_reminder_admin_address_input(array $input): array
{
    foreach (['street', 'zip', 'city'] as $key) {
        if (!array_key_exists($key, $input) || is_array($input[$key])) {
            return ['ok' => false, 'error' => 'ange gata, postnummer och ort'];
        }
    }
    $street = trim(preg_replace('/\s+/u', ' ', (string) $input['street']) ?? (string) $input['street']);
    $street = preg_replace('/\s*,?\s*(?:sverige|sweden)\s*$/iu', '', $street) ?? $street;
    $street = trim($street, " ,");
    if ($street === '') {
        return ['ok' => false, 'error' => 'ange gata'];
    }
    $zipRaw = trim((string) $input['zip']);
    $zip = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($zipRaw) : preg_replace('/\s+/', '', $zipRaw);
    $zip = is_string($zip) ? $zip : '';
    if ($zip === '' || preg_match('/^\d{5}$/', $zip) !== 1) {
        return ['ok' => false, 'error' => 'ogiltigt postnummer'];
    }
    $city = trim((string) $input['city']);
    $city = function_exists('flow_address_town') ? flow_address_town($city) : trim($city);
    if ($city === '') {
        return ['ok' => false, 'error' => 'ange ort'];
    }

    return ['ok' => true, 'place' => ['street' => $street, 'zip' => $zip, 'city' => $city]];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_set_address(FlowStore $store, array $input): array
{
    $dry = flow_reminder_admin_wants_dry($input);
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'id saknas', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 422];
    }
    $parsed = flow_reminder_admin_address_input($input);
    if (empty($parsed['ok']) || !is_array($parsed['place'] ?? null)) {
        return [
            'ok' => false,
            'error' => (string) ($parsed['error'] ?? 'ange gata, postnummer och ort'),
            'action' => 'reminder.set_address',
            'would_send' => false,
            'status' => 422,
        ];
    }
    $next = $parsed['place'];
    $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'action' => 'reminder.set_address', 'id' => $id, 'would_send' => false, 'status' => 404];
    }
    $before = flow_reminder_admin_place($row);
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    $contact = $contactId !== '' && function_exists('flow_reminder_linked_contact')
        ? flow_reminder_linked_contact($row)
        : null;
    if ($contactId !== '' && !is_array($contact)) {
        return ['ok' => false, 'error' => 'kontakten saknas', 'action' => 'reminder.set_address', 'id' => $id, 'would_send' => false, 'status' => 404];
    }
    $contactBefore = is_array($contact) ? flow_reminder_admin_contact_place($contact) : ['street' => '', 'zip' => '', 'city' => ''];
    $reminderSame = flow_reminder_admin_place_same($before, $next);
    $contactSame = !is_array($contact) || flow_reminder_admin_place_same($contactBefore, $next);
    $changed = !$reminderSame || !$contactSame;
    $links = [
        'contact_id' => $contactId,
        'thread_id' => trim((string) ($row['thread_id'] ?? '')),
        'booking_id' => (int) ($row['booking_id'] ?? 0),
        'list_id' => (int) ($row['list_id'] ?? 0),
    ];
    $out = [
        'ok' => true,
        'action' => 'reminder.set_address',
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'before' => $before,
        'after' => $next,
        'contact_before' => is_array($contact) ? $contactBefore : null,
        'contact_after' => is_array($contact) ? $next : null,
        'written' => 0,
        'would_send' => false,
        'contact_id' => $links['contact_id'],
        'thread_id' => $links['thread_id'],
        'booking_id' => $links['booking_id'],
        'list_id' => $links['list_id'],
        'status' => 200,
    ];
    if ($dry || !$changed) {
        return $out;
    }
    if (flow_reminder_admin_audit_pdo() === null) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 500];
    }
    $ownsAddress = flow_reminder_admin_owns_address($row);
    $savedContact = null;
    if (is_array($contact) && function_exists('flow_reminder_save_contact_customer')) {
        $savedContact = flow_reminder_save_contact_customer($contactId, [
            'street' => $next['street'],
            'postal' => $next['zip'],
            'city' => $next['city'],
        ]);
        if (!is_array($savedContact) || !flow_reminder_admin_place_same(flow_reminder_admin_contact_place($savedContact), $next)) {
            return ['ok' => false, 'error' => 'kontakten skrevs inte', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
        }
    } elseif (is_array($contact)) {
        return ['ok' => false, 'error' => 'kontakten skrevs inte', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
    }
    $patch = ['updated_at' => function_exists('flow_now') ? flow_now() : date('c')];
    if ($ownsAddress) {
        $patch['address'] = $next['street'];
        $patch['postal'] = $next['zip'];
        $patch['ort'] = $next['city'];
    }
    $saved = $store->saveReminder($id, $patch);
    $fresh = is_array($saved) ? $saved : $store->getReminder($id);
    if (!is_array($fresh)) {
        return ['ok' => false, 'error' => 'adressen skrevs inte', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
    }
    if ($ownsAddress && !flow_reminder_admin_place_same(flow_reminder_admin_place($fresh), $next)) {
        return ['ok' => false, 'error' => 'adressen skrevs inte', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
    }
    if (
        trim((string) ($fresh['contact_id'] ?? '')) !== $links['contact_id']
        || trim((string) ($fresh['thread_id'] ?? '')) !== $links['thread_id']
        || (int) ($fresh['booking_id'] ?? 0) !== $links['booking_id']
        || (int) ($fresh['list_id'] ?? 0) !== $links['list_id']
        || flow_reminder_admin_owner_label($fresh) !== flow_reminder_admin_owner_label($row)
    ) {
        return ['ok' => false, 'error' => 'länkarna rördes', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
    }
    $lines = ['Adress: ' . flow_reminder_admin_place_text($before) . ' → ' . flow_reminder_admin_place_text($next)];
    if (is_array($contact)) {
        $lines[] = 'Kontakt: ' . flow_reminder_admin_place_text($contactBefore) . ' → ' . flow_reminder_admin_place_text($next);
    }
    $note = trim((string) ($fresh['note'] ?? ''));
    foreach ($lines as $line) {
        $note = flow_reminder_admin_note(['note' => $note], $line);
    }
    $noted = $store->saveReminder($id, [
        'note' => $note,
        'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
    ]);
    $fresh = is_array($noted) ? $noted : $store->getReminder($id);
    if (!is_array($fresh) || !str_contains((string) ($fresh['note'] ?? ''), flow_reminder_admin_place_text($next))) {
        return ['ok' => false, 'error' => 'adressen skrevs inte', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 409];
    }
    if (!flow_reminder_admin_audit($id, 'set_address', [
        'old_owner' => flow_reminder_admin_owner_label($row),
        'new_owner' => flow_reminder_admin_owner_label($row),
        'old_street' => $before['street'],
        'new_street' => $next['street'],
        'old_zip' => $before['zip'],
        'new_zip' => $next['zip'],
        'old_city' => $before['city'],
        'new_city' => $next['city'],
        'contact_id' => $contactId,
        'old_contact_street' => $contactBefore['street'],
        'old_contact_zip' => $contactBefore['zip'],
        'old_contact_city' => $contactBefore['city'],
        'new_contact_street' => is_array($contact) ? $next['street'] : '',
        'new_contact_zip' => is_array($contact) ? $next['zip'] : '',
        'new_contact_city' => is_array($contact) ? $next['city'] : '',
    ])) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_address', 'would_send' => false, 'status' => 500];
    }
    $out['written'] = 1;

    return $out;
}

function flow_reminder_admin_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $action = (string) ($input['action'] ?? '');
    if ($action === 'reminder.set_owner') {
        return flow_reminder_set_owner($store, $input);
    }
    if ($action === 'reminder.set_address') {
        return flow_reminder_set_address($store, $input);
    }
    if ($action === 'reminder.set_email') {
        return flow_reminder_set_email($store, $input);
    }
    if ($action === 'reminder.create_manual') {
        return flow_reminder_create_manual($store, $input);
    }
    if ($action === 'reminder.set_contact') {
        return flow_reminder_set_contact($store, $input);
    }
    if ($action === 'reminders.zero_id_check') {
        return flow_reminders_zero_id_check($store, $input);
    }

    return ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
}

/**
 * Kopplar om en påminnelse till rätt kontakt utan att skriva om den gamla.
 * dry=1 är standard. Utan contact_id matchas adress+ort (38 A = 38A), inte e-post.
 * Med contact_id kopplas den kontakten. Ångra: samma anrop med contact_id=old_contact_id.
 * Inget utskick.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_set_contact(FlowStore $store, array $input): array
{
    $dry = flow_reminder_admin_wants_dry($input);
    $fail = static function (string $error, int $status, int $id = 0) use ($dry): array {
        $out = [
            'ok' => false,
            'error' => $error,
            'action' => 'reminder.set_contact',
            'dry' => $dry ? 1 : 0,
            'would_send' => false,
            'created' => false,
            'status' => $status,
        ];
        if ($id > 0) {
            $out['id'] = $id;
        }

        return $out;
    };
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        return $fail('id saknas', 422);
    }
    $office = flow_reminder_set_contact_office($input);
    if ($office['error'] !== '') {
        return $fail($office['error'], 422, $id);
    }
    $co = $office['office'];
    $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
    if (!is_array($row)) {
        return $fail('not_found', 404, $id);
    }
    $reminderOffice = function_exists('flow_address_company')
        ? flow_address_company((string) ($row['company'] ?? ''))
        : '';
    if ($reminderOffice !== '' && $reminderOffice !== $co) {
        return $fail('bolaget stämmer inte', 422, $id);
    }
    $email = flow_reminder_set_contact_optional($input, 'email', 200);
    if ($email['error'] !== '') {
        return $fail($email['error'], 422, $id);
    }
    $phone = flow_reminder_set_contact_optional($input, 'phone', 40);
    if ($phone['error'] !== '') {
        return $fail($phone['error'], 422, $id);
    }
    $titleIn = flow_reminder_set_contact_optional($input, 'title', 500);
    if ($titleIn['error'] !== '') {
        return $fail($titleIn['error'], 422, $id);
    }
    $beforeTitle = trim((string) ($row['title'] ?? ''));
    $afterTitle = $titleIn['given'] && $titleIn['value'] !== '' ? $titleIn['value'] : $beforeTitle;
    $beforePlace = flow_reminder_set_contact_shown_place($row);
    $oldId = trim((string) ($row['contact_id'] ?? ''));
    $threadId = trim((string) ($row['thread_id'] ?? ''));
    $threadStored = $threadId !== '' && function_exists('flow_inkorg_thread_stored') && flow_inkorg_thread_stored($threadId);
    $threadBefore = '';
    if ($threadStored && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($threadId);
        $threadBefore = trim((string) ($meta['contact_id'] ?? ''));
    }
    $order = function_exists('flow_purchase_get') ? flow_purchase_get($id) : null;
    $orderBefore = is_array($order) ? trim((string) ($order['contact_id'] ?? '')) : '';
    $explicit = flow_reminder_set_contact_explicit($input);
    if ($explicit['error'] !== '') {
        return $fail($explicit['error'], $explicit['status'], $id);
    }
    $created = false;
    $wouldCreate = false;
    $target = $explicit['contact'];
    if (!is_array($target)) {
        $parsed = flow_reminder_set_contact_place($input);
        if ($parsed['error'] !== '') {
            return $fail($parsed['error'], 422, $id);
        }
        $name = flow_reminder_set_contact_optional($input, 'name', 200);
        if ($name['error'] !== '' || !$name['given'] || $name['value'] === '') {
            return $fail($name['error'] !== '' ? $name['error'] : 'ange namn', 422, $id);
        }
        $found = flow_reminder_set_contact_find($parsed['place']['street'], $parsed['place']['city'], $co);
        if ($found['error'] !== '') {
            return $fail($found['error'], $found['status'], $id);
        }
        if (is_array($found['contact'])) {
            $target = $found['contact'];
        } else {
            $oldRow = $oldId !== '' && function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($oldId) : null;
            $oldPlaceholder = is_array($oldRow)
                && trim((string) ($oldRow['street'] ?? '')) === ''
                && function_exists('flow_kontakt_is_region_placeholder')
                && flow_kontakt_is_region_placeholder((string) ($oldRow['postal_code'] ?? ''), (string) ($oldRow['city'] ?? ''), (string) ($oldRow['street'] ?? ''), $oldRow)
                && function_exists('flow_kontakt_fill_blanks');
            if ($oldPlaceholder) {
                $target = flow_kontakt_fill_blanks($oldRow, [
                    'street' => $parsed['place']['street'],
                    'street_key' => function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($parsed['place']['street']) : '',
                    'postal_code' => $parsed['place']['zip'],
                    'city' => $parsed['place']['city'],
                    'name' => $name['value'],
                    'email' => $email['value'],
                    'phone' => $phone['value'],
                ]);
                $target['id'] = $oldId;
                $target['_replace_placeholder'] = true;
            } else {
                $wouldCreate = true;
                $target = [
                    'id' => '',
                    'street' => $parsed['place']['street'],
                    'postal_code' => $parsed['place']['zip'],
                    'city' => $parsed['place']['city'],
                    '_name' => $name['value'],
                    '_email' => $email['value'],
                    '_phone' => $phone['value'],
                ];
            }
        }
    }
    if (!$wouldCreate && is_array($target)) {
        $targetOffice = function_exists('flow_address_company')
            ? flow_address_company((string) ($target['company'] ?? ''))
            : '';
        if ($targetOffice !== '' && $targetOffice !== $co) {
            return $fail('kontakten tillhör annat bolag', 422, $id);
        }
    }
    $newId = trim((string) ($target['id'] ?? ''));
    $afterPlace = flow_reminder_admin_contact_place($target);
    $replacedPlaceholder = !empty($target['_replace_placeholder']);
    $contactChanges = $newId !== $oldId || $wouldCreate || $replacedPlaceholder;
    $titleChanges = $afterTitle !== $beforeTitle;
    $orderChanges = is_array($order) && ($wouldCreate || $orderBefore !== $newId);
    $threadChanges = $threadStored && ($wouldCreate || $threadBefore !== $newId);
    $changed = $contactChanges || $titleChanges || $orderChanges || $threadChanges;
    $out = [
        'ok' => true,
        'action' => 'reminder.set_contact',
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'co' => $co,
        'old_contact_id' => $oldId,
        'new_contact_id' => $newId,
        'created' => false,
        'would_create' => $wouldCreate,
        'before' => ['address' => $beforePlace, 'title' => $beforeTitle],
        'after' => ['address' => $afterPlace, 'title' => $afterTitle],
        'order_contact_before' => is_array($order) ? $orderBefore : null,
        'order_contact_after' => is_array($order) ? ($wouldCreate ? '' : $newId) : null,
        'thread_id' => $threadId,
        'thread_contact_before' => $threadStored ? $threadBefore : null,
        'thread_contact_after' => $threadStored ? ($wouldCreate ? '' : $newId) : null,
        'written' => 0,
        'would_send' => false,
        'status' => 200,
    ];
    if ($dry || !$changed) {
        return $out;
    }
    if (flow_reminder_admin_audit_pdo() === null) {
        return $fail('auditen gick inte att spara', 500, $id);
    }
    if ($replacedPlaceholder && function_exists('flow_contact_store')) {
        $contactStore = flow_contact_store();
        if (is_object($contactStore) && method_exists($contactStore, 'upsert')) {
            unset($target['_replace_placeholder']);
            $contactStore->upsert($oldId, $target);
            $savedContact = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($oldId) : null;
            if (is_array($savedContact)) {
                $target = $savedContact;
                $afterPlace = flow_reminder_admin_contact_place($savedContact);
            }
        }
    }
    if ($wouldCreate) {
        $made = flow_reminder_set_contact_create(
            $afterPlace,
            (string) ($target['_name'] ?? ''),
            (string) ($target['_email'] ?? ''),
            (string) ($target['_phone'] ?? ''),
            $co
        );
        if (!is_array($made)) {
            return $fail('kontakten skapades inte', 409, $id);
        }
        $target = $made;
        $newId = trim((string) ($made['id'] ?? ''));
        $afterPlace = flow_reminder_admin_contact_place($made);
        $created = $newId !== '';
        if ($newId === '') {
            return $fail('kontakten skapades inte', 409, $id);
        }
    }
    $lines = [];
    if ($oldId !== $newId) {
        $lines[] = 'Kontakt: ' . ($oldId !== '' ? $oldId : '(ingen)') . ' → ' . $newId;
    }
    if (!flow_reminder_admin_place_same($beforePlace, $afterPlace)) {
        $lines[] = 'Adress: ' . flow_reminder_admin_place_text($beforePlace) . ' → ' . flow_reminder_admin_place_text($afterPlace);
    }
    if ($titleChanges) {
        $lines[] = 'Titel: ' . ($beforeTitle !== '' ? $beforeTitle : '(tom)') . ' → ' . $afterTitle;
    }
    $note = trim((string) ($row['note'] ?? ''));
    foreach ($lines as $line) {
        $note = flow_reminder_admin_note(['note' => $note], $line);
    }
    $patch = [
        'contact_id' => $newId,
        'note' => $note,
        'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
    ];
    if ($titleChanges) {
        $patch['title'] = $afterTitle;
    }
    $saved = $store->saveReminder($id, $patch);
    $fresh = is_array($saved) ? $saved : $store->getReminder($id);
    if (!is_array($fresh) || trim((string) ($fresh['contact_id'] ?? '')) !== $newId || trim((string) ($fresh['title'] ?? '')) !== $afterTitle) {
        return $fail('påminnelsen skrevs inte', 409, $id);
    }
    // Radens egen kopia hör till den gamla kontakten. Den fyller bara en ny kontakt när raden saknade kontakt.
    if ($newId !== '' && ($oldId === '' || $oldId === $newId) && function_exists('flow_contacts_fill_empty_from_row')) {
        flow_contacts_fill_empty_from_row($newId, $row, 'set_contact');
    }
    if (is_array($order) && $orderBefore !== $newId && function_exists('flow_purchase_patch')) {
        $patched = flow_purchase_patch($id, static function (array $purchase) use ($newId): array {
            $purchase['contact_id'] = $newId;

            return $purchase;
        });
        $orderNow = is_array($patched) ? trim((string) ($patched['contact_id'] ?? '')) : '';
        if ($orderNow !== $newId) {
            return $fail('ordern skrevs inte', 409, $id);
        }
    }
    if ($threadStored && $threadBefore !== $newId && function_exists('flow_inkorg_thread_write')) {
        flow_inkorg_thread_write($threadId, static function (array $thread) use ($newId): array {
            $thread['contact_id'] = $newId;

            return $thread;
        });
        $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($threadId) : [];
        if (trim((string) ($meta['contact_id'] ?? '')) !== $newId) {
            return $fail('tråden skrevs inte', 409, $id);
        }
        if (!function_exists('flow_kontakter_relink_case_list_mirror') && is_file(__DIR__ . '/kontakter_relink_case.php')) {
            require_once __DIR__ . '/kontakter_relink_case.php';
        }
        if (function_exists('flow_kontakter_relink_case_list_mirror')) {
            flow_kontakter_relink_case_list_mirror($threadId, $newId);
        }
    }
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    $clip = static function (string $text): string {
        return function_exists('mb_substr') ? mb_substr($text, 0, 191) : substr($text, 0, 191);
    };
    if (!flow_reminder_admin_audit($id, 'set_contact', [
        'old_owner' => $clip($beforeTitle),
        'new_owner' => $clip($afterTitle),
        'old_street' => $beforePlace['street'],
        'new_street' => $afterPlace['street'],
        'old_zip' => $beforePlace['zip'],
        'new_zip' => $afterPlace['zip'],
        'old_city' => $beforePlace['city'],
        'new_city' => $afterPlace['city'],
        'contact_id' => $newId,
        'old_contact_street' => $beforePlace['street'],
        'old_contact_zip' => $beforePlace['zip'],
        'old_contact_city' => $beforePlace['city'],
        'new_contact_street' => $afterPlace['street'],
        'new_contact_zip' => $afterPlace['zip'],
        'new_contact_city' => $afterPlace['city'],
        'old_email' => $oldId,
        'new_email' => $newId,
    ])) {
        return $fail('auditen gick inte att spara', 500, $id);
    }
    $out['new_contact_id'] = $newId;
    $out['created'] = $created;
    $out['would_create'] = false;
    $out['after'] = ['address' => $afterPlace, 'title' => $afterTitle];
    $out['order_contact_after'] = is_array($order) ? $newId : null;
    $out['thread_contact_after'] = $threadStored ? $newId : null;
    $out['written'] = 1;

    return $out;
}

/**
 * @param array<string, mixed> $input
 * @return array{error:string,office:string}
 */
function flow_reminder_set_contact_office(array $input): array
{
    $raw = $input['co'] ?? $input['company'] ?? $input['bolag'] ?? null;
    if (is_array($raw) || is_object($raw)) {
        return ['error' => 'bolaget är ogiltigt', 'office' => ''];
    }
    $office = function_exists('flow_address_company') ? flow_address_company(trim((string) $raw)) : '';
    if ($office !== 'hq' && $office !== 'branch') {
        return ['error' => 'ange bolag hq eller branch', 'office' => ''];
    }

    return ['error' => '', 'office' => $office];
}

/**
 * @param array<string, mixed> $input
 * @return array{error:string,given:bool,value:string}
 */
function flow_reminder_set_contact_optional(array $input, string $key, int $max): array
{
    if (!array_key_exists($key, $input)) {
        return ['error' => '', 'given' => false, 'value' => ''];
    }
    if (is_array($input[$key]) || is_object($input[$key])) {
        return ['error' => $key . ' är ogiltigt', 'given' => true, 'value' => ''];
    }
    $text = trim(preg_replace('/\s+/u', ' ', (string) $input[$key]) ?? (string) $input[$key]);
    if ($text === '') {
        return ['error' => '', 'given' => true, 'value' => ''];
    }
    $len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if ($len > $max) {
        return ['error' => $key . ' är för långt', 'given' => true, 'value' => ''];
    }
    if ($key === 'email') {
        $norm = function_exists('flow_kontakt_email') ? flow_kontakt_email($text) : $text;
        if ($norm === '' || filter_var($norm, FILTER_VALIDATE_EMAIL) === false) {
            return ['error' => 'ogiltig e-post', 'given' => true, 'value' => ''];
        }

        return ['error' => '', 'given' => true, 'value' => $norm];
    }
    if ($key === 'phone') {
        $norm = (string) (flow_normalize_phone_store($text) ?? '');

        return ['error' => '', 'given' => true, 'value' => $norm];
    }

    return ['error' => '', 'given' => true, 'value' => $text];
}

/**
 * @param array<string, mixed> $row
 * @return array{street:string,zip:string,city:string}
 */
function flow_reminder_set_contact_shown_place(array $row): array
{
    $shown = function_exists('flow_reminder_shown_customer_build') ? flow_reminder_shown_customer_build($row) : [];
    $zip = trim((string) ($shown['postal'] ?? ''));
    if ($zip !== '' && function_exists('flow_kontakt_postal')) {
        $norm = flow_kontakt_postal($zip);
        if ($norm !== '') {
            $zip = $norm;
        }
    }
    $city = trim((string) ($shown['city'] ?? ''));
    if ($city !== '' && function_exists('flow_address_town')) {
        $city = flow_address_town($city);
    }

    return [
        'street' => trim((string) ($shown['street'] ?? '')),
        'zip' => $zip,
        'city' => $city,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array{error:string,status:int,contact:?array<string,mixed>}
 */
function flow_reminder_set_contact_explicit(array $input): array
{
    if (!array_key_exists('contact_id', $input) || is_array($input['contact_id']) || is_object($input['contact_id'])) {
        if (array_key_exists('contact_id', $input)) {
            return ['error' => 'contact_id är ogiltigt', 'status' => 422, 'contact' => null];
        }

        return ['error' => '', 'status' => 200, 'contact' => null];
    }
    $id = trim((string) $input['contact_id']);
    if ($id === '') {
        return ['error' => '', 'status' => 200, 'contact' => null];
    }
    $row = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($id) : null;
    if (!is_array($row)) {
        return ['error' => 'kontakten saknas', 'status' => 404, 'contact' => null];
    }

    return ['error' => '', 'status' => 200, 'contact' => $row];
}

/**
 * @param array<string, mixed> $input
 * @return array{error:string,place:array{street:string,zip:string,city:string}}
 */
function flow_reminder_set_contact_place(array $input): array
{
    $copy = $input;
    if (array_key_exists('address', $input) && !array_key_exists('street', $copy)) {
        $copy['street'] = $input['address'];
    }
    $parsed = flow_reminder_admin_address_input($copy);
    if (empty($parsed['ok']) || !is_array($parsed['place'] ?? null)) {
        return [
            'error' => (string) ($parsed['error'] ?? 'ange gata, postnummer och ort'),
            'place' => ['street' => '', 'zip' => '', 'city' => ''],
        ];
    }
    $place = $parsed['place'];
    if (function_exists('flow_norm_street_letter')) {
        $place['street'] = flow_norm_street_letter($place['street']);
    }

    return ['error' => '', 'place' => $place];
}

/**
 * @return array{error:string,status:int,contact:?array<string,mixed>}
 */
function flow_reminder_set_contact_find(string $street, string $city, string $office): array
{
    $want = function_exists('flow_contact_address_key') ? flow_contact_address_key($street, $city) : '';
    if ($want === '') {
        return ['error' => 'ange adress och ort', 'status' => 422, 'contact' => null];
    }
    $store = function_exists('flow_contact_store') ? flow_contact_store() : null;
    if (!$store instanceof FlowContactStore) {
        return ['error' => 'kontakterna gick inte att läsa', 'status' => 500, 'contact' => null];
    }
    try {
        $all = $store->all();
    } catch (Throwable $e) {
        unset($e);

        return ['error' => 'kontakterna gick inte att läsa', 'status' => 500, 'contact' => null];
    }
    $same = [];
    $blank = [];
    foreach ($all as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = flow_contact_address_key((string) ($row['street'] ?? ''), (string) ($row['city'] ?? ''));
        if ($key === '' || $key !== $want) {
            continue;
        }
        $co = function_exists('flow_address_company') ? flow_address_company((string) ($row['company'] ?? '')) : '';
        if ($co === $office) {
            $same[] = $row;
        } elseif ($co === '') {
            $blank[] = $row;
        }
    }
    $pool = $same !== [] ? $same : $blank;
    if (count($pool) > 1) {
        return ['error' => 'flera kontakter har samma adress', 'status' => 409, 'contact' => null];
    }

    return ['error' => '', 'status' => 200, 'contact' => $pool[0] ?? null];
}

/**
 * @param array{street:string,zip:string,city:string} $place
 * @return array<string, mixed>|null
 */
function flow_reminder_set_contact_create(array $place, string $name, string $email, string $phone, string $office): ?array
{
    if (!function_exists('flow_kontakt_blank') || !function_exists('flow_contact_store')) {
        return null;
    }
    $hint = [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'street' => $place['street'],
        'street_key' => function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($place['street']) : '',
        'postal_code' => $place['zip'],
        'city' => $place['city'],
        'company' => $office,
        'kind' => 'person',
        'source' => 'reminder.set_contact',
    ];
    $row = flow_kontakt_blank($hint);
    if (function_exists('flow_contact_apply_street_letter')) {
        $row = flow_contact_apply_street_letter($row);
    }
    try {
        $ids = flow_contact_store()->insertMany([$row]);
    } catch (Throwable $e) {
        unset($e);

        return null;
    }
    $id = trim((string) ($ids[0] ?? ''));
    if ($id === '') {
        return null;
    }
    $saved = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($id) : null;

    return is_array($saved) ? $saved : $row;
}

/**
 * Sätter e-post på den kopplade kontakten. dry=1 skriver inget. Skickar inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_set_email(FlowStore $store, array $input): array
{
    $dry = flow_reminder_admin_wants_dry($input);
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'id saknas', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 422];
    }
    if (!array_key_exists('email', $input) || is_array($input['email'])) {
        return ['ok' => false, 'error' => 'ange e-post', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 422];
    }
    $after = function_exists('flow_kontakt_email')
        ? flow_kontakt_email((string) $input['email'])
        : trim((string) $input['email']);
    if ($after === '' || filter_var($after, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'ogiltig e-post', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 422];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'action' => 'reminder.set_email', 'id' => $id, 'would_send' => false, 'status' => 404];
    }
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    $contact = $contactId !== '' && function_exists('flow_reminder_linked_contact')
        ? flow_reminder_linked_contact($row)
        : null;
    if ($contactId === '' || !is_array($contact)) {
        return ['ok' => false, 'error' => 'kontakten saknas', 'action' => 'reminder.set_email', 'id' => $id, 'would_send' => false, 'status' => 404];
    }
    $before = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $ownEmail = trim((string) ($row['email'] ?? ''));
    $links = [
        'contact_id' => $contactId,
        'thread_id' => trim((string) ($row['thread_id'] ?? '')),
        'booking_id' => (int) ($row['booking_id'] ?? 0),
        'list_id' => (int) ($row['list_id'] ?? 0),
    ];
    $changed = strcasecmp($before, $after) !== 0;
    $out = [
        'ok' => true,
        'action' => 'reminder.set_email',
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'before' => $before,
        'after' => $after,
        'written' => 0,
        'would_send' => false,
        'contact_id' => $links['contact_id'],
        'thread_id' => $links['thread_id'],
        'booking_id' => $links['booking_id'],
        'list_id' => $links['list_id'],
        'status' => 200,
    ];
    if ($dry || !$changed) {
        return $out;
    }
    if (flow_reminder_admin_audit_pdo() === null || !function_exists('flow_reminder_save_contact_customer')) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 500];
    }
    $line = 'E-post: ' . ($before !== '' ? $before : '(tom)') . ' → ' . $after;
    $saved = $store->saveReminder($id, [
        'note' => flow_reminder_admin_note($row, $line),
        'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
    ]);
    $fresh = is_array($saved) ? $saved : $store->getReminder($id);
    if (
        !is_array($fresh)
        || trim((string) ($fresh['contact_id'] ?? '')) !== $links['contact_id']
        || trim((string) ($fresh['thread_id'] ?? '')) !== $links['thread_id']
        || (int) ($fresh['booking_id'] ?? 0) !== $links['booking_id']
        || (int) ($fresh['list_id'] ?? 0) !== $links['list_id']
        || trim((string) ($fresh['email'] ?? '')) !== $ownEmail
    ) {
        return ['ok' => false, 'error' => 'länkarna rördes', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 409];
    }
    $savedContact = flow_reminder_save_contact_customer($contactId, ['email' => $after]);
    $nowEmail = is_array($savedContact) && function_exists('flow_kontakt_row_email')
        ? flow_kontakt_row_email($savedContact)
        : '';
    if ($nowEmail !== $after) {
        return ['ok' => false, 'error' => 'e-posten skrevs inte', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 409];
    }
    if (!flow_reminder_admin_audit($id, 'set_email', [
        'old_email' => $before,
        'new_email' => $after,
        'contact_id' => $contactId,
        'old_owner' => flow_reminder_admin_owner_label($row),
        'new_owner' => flow_reminder_admin_owner_label($row),
    ])) {
        return ['ok' => false, 'error' => 'auditen gick inte att spara', 'action' => 'reminder.set_email', 'would_send' => false, 'status' => 500];
    }
    $out['written'] = 1;

    return $out;
}

/**
 * Produktetikett som leadflödet. «okänd produkt» är tillåten.
 */
function flow_reminder_manual_product_label(string $product): ?string
{
    $raw = trim($product);
    if ($raw === '') {
        return null;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($raw, 'UTF-8') : strtolower($raw);
    if ($fold === 'okänd produkt' || $fold === 'okand produkt') {
        return 'okänd produkt';
    }
    if ($fold === 'sol+batteri' || $fold === 'sol + batteri') {
        return 'Sol+batteri';
    }
    $labels = [
        'laddbox' => 'Elbilsladdare',
        'batteri' => 'Batteri',
        'sol' => 'Solceller med batteri',
    ];
    foreach ($labels as $label) {
        $labelFold = function_exists('mb_strtolower') ? mb_strtolower($label, 'UTF-8') : strtolower($label);
        if ($fold === $labelFold) {
            return $label;
        }
    }
    $token = function_exists('flow_inkorg_product_token') ? flow_inkorg_product_token($raw) : '';
    if ($token === '' && function_exists('flow_auto_offer_is') && flow_auto_offer_is($fold)) {
        $token = $fold;
    }

    return $labels[$token] ?? null;
}

function flow_reminder_manual_text(mixed $value): ?string
{
    if (is_array($value)) {
        return null;
    }

    return trim((string) $value);
}

/** Gata och postnummer, samma tolkning som kontakter. */
function flow_reminder_manual_address_key(string $address, string $postal = ''): string
{
    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($address)
        : ['street_key' => '', 'postal' => ''];
    $street = trim((string) ($parsed['street_key'] ?? ''));
    $street = function_exists('mb_strtolower') ? mb_strtolower($street, 'UTF-8') : strtolower($street);
    $zip = trim((string) ($parsed['postal'] ?? ''));
    if ($zip === '' && trim($postal) !== '' && function_exists('flow_kontakt_postal')) {
        $zip = flow_kontakt_postal($postal);
    }
    if ($street === '') {
        $flat = trim(preg_replace('/\s+/u', ' ', $address) ?? $address);
        $street = function_exists('mb_strtolower') ? mb_strtolower($flat, 'UTF-8') : strtolower($flat);
    }

    return $street . '|' . $zip;
}

function flow_reminder_manual_scrub(string $text, string $phone = ''): string
{
    $text = preg_replace_callback(
        '/(?<!\d)(?:(?:19|20)\d{6}[-+]?\d{4}|\d{6}[-+]\d{4})(?!\d)/',
        static fn(array $m): string => function_exists('flow_mask_pnr') ? flow_mask_pnr((string) $m[0]) : '••••',
        $text
    ) ?? $text;
    $text = preg_replace_callback(
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu',
        static function (array $m): string {
            $email = (string) $m[0];
            if (function_exists('flow_lead_mask_email')) {
                $masked = flow_lead_mask_email($email);
                if ($masked !== '') {
                    return $masked;
                }
            }

            return '***';
        },
        $text
    ) ?? $text;
    $phone = trim($phone);
    if ($phone !== '') {
        $masked = function_exists('flow_test_lead_mask_phone') ? flow_test_lead_mask_phone($phone) : '***';
        $text = str_replace($phone, $masked !== '' ? $masked : '***', $text);
    }

    return $text;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_manual_public(array $row, string $product, string $phone = ''): array
{
    $email = trim((string) ($row['email'] ?? ''));
    $storedPhone = trim((string) ($row['phone'] ?? ''));
    $maskPhone = $storedPhone !== '' ? $storedPhone : $phone;
    $note = (string) ($row['note'] ?? '');

    return [
        'id' => (int) ($row['id'] ?? 0),
        'title' => flow_reminder_manual_scrub((string) ($row['title'] ?? ''), $maskPhone),
        'customer_name' => flow_reminder_manual_scrub((string) ($row['customer_name'] ?? ''), $maskPhone),
        'email' => function_exists('flow_lead_mask_email') ? flow_lead_mask_email($email) : '',
        'phone' => function_exists('flow_test_lead_mask_phone') ? flow_test_lead_mask_phone($maskPhone) : '',
        'address' => flow_reminder_manual_scrub((string) ($row['address'] ?? ''), $maskPhone),
        'ort' => flow_reminder_manual_scrub((string) ($row['ort'] ?? ''), $maskPhone),
        'postal' => (string) ($row['postal'] ?? ''),
        'office' => (string) ($row['company'] ?? ''),
        'owner' => flow_reminder_admin_owner_label($row),
        'product' => $product,
        'note' => flow_reminder_manual_scrub($note, $maskPhone),
        'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        'due_at' => (string) ($row['due_at'] ?? ''),
    ];
}

/**
 * Samma e-post och adress skapad de senaste 24 timmarna.
 *
 * @return array<string, mixed>|null
 */
function flow_reminder_manual_recent(FlowStore $store, string $email, string $address): ?array
{
    $wantEmail = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower(trim($email));
    $wantKey = flow_reminder_manual_address_key($address);
    if ($wantEmail === '' || $wantKey === '|') {
        return null;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $cutoff = new DateTimeImmutable('-24 hours', $tz);
    $best = null;
    $bestAt = null;
    foreach (flow_reminders_every($store) as $row) {
        if (!is_array($row) || (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($row))) {
            continue;
        }
        $rowEmail = function_exists('flow_kontakt_email')
            ? flow_kontakt_email((string) ($row['email'] ?? ''))
            : strtolower(trim((string) ($row['email'] ?? '')));
        if ($rowEmail === '' || $rowEmail !== $wantEmail) {
            continue;
        }
        $rowKey = flow_reminder_manual_address_key((string) ($row['address'] ?? ''), (string) ($row['postal'] ?? ''));
        if ($rowKey !== $wantKey) {
            continue;
        }
        $stamp = trim((string) ($row['created_at'] ?? ''));
        $created = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $stamp, $tz);
        if (!$created instanceof DateTimeImmutable) {
            try {
                $created = new DateTimeImmutable($stamp, $tz);
            } catch (Throwable) {
                continue;
            }
        }
        if ($created < $cutoff) {
            continue;
        }
        if ($best === null || ($bestAt instanceof DateTimeImmutable && $created > $bestAt)) {
            $best = $row;
            $bestAt = $created;
        }
    }

    return $best;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_manual_input(array $input): array
{
    $office = flow_reminder_manual_text($input['office'] ?? null);
    $ownerRaw = flow_reminder_manual_text($input['owner'] ?? null);
    $productRaw = flow_reminder_manual_text($input['product'] ?? null);
    $name = flow_reminder_manual_text($input['name'] ?? null);
    $emailRaw = flow_reminder_manual_text($input['email'] ?? null);
    $address = flow_reminder_manual_text($input['address'] ?? null);
    $note = array_key_exists('note', $input) ? flow_reminder_manual_text($input['note']) : '';
    $phoneRaw = array_key_exists('phone', $input) ? flow_reminder_manual_text($input['phone']) : '';
    if ($office === null || $ownerRaw === null || $productRaw === null || $name === null || $emailRaw === null || $address === null || $note === null || $phoneRaw === null) {
        return ['ok' => false, 'error' => 'fälten ska vara text'];
    }
    $office = flow_normalize_company($office);
    if ($office !== 'hq' && $office !== 'branch') {
        return ['ok' => false, 'error' => 'kontoret ska vara hq eller branch'];
    }
    if ($name === '') {
        return ['ok' => false, 'error' => 'ange namn'];
    }
    if ($address === '') {
        return ['ok' => false, 'error' => 'ange adress'];
    }
    $product = flow_reminder_manual_product_label($productRaw);
    if ($product === null) {
        return ['ok' => false, 'error' => 'produkten ska vara en känd produkt eller okänd produkt'];
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($emailRaw) : strtolower($emailRaw);
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'ogiltig e-post'];
    }
    $staff = flow_reminder_admin_staff($ownerRaw);
    if (empty($staff['ok']) || !is_array($staff['person'] ?? null)) {
        return ['ok' => false, 'error' => (string) ($staff['error'] ?? 'ägaren finns inte i personalistan')];
    }
    $person = $staff['person'];
    if ((string) ($person['company'] ?? '') !== $office) {
        return ['ok' => false, 'error' => 'ägaren hör inte till kontoret'];
    }
    $phone = (string) (flow_normalize_reminder_phone($phoneRaw) ?? '');
    if (function_exists('mb_strlen') && mb_strlen($note, 'UTF-8') > 8000) {
        return ['ok' => false, 'error' => 'anteckningen är för lång'];
    }

    return [
        'ok' => true,
        'office' => $office,
        'owner' => trim((string) ($person['name'] ?? '')),
        'owner_id' => trim((string) ($person['id'] ?? '')),
        'product' => $product,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => $address,
        'note' => $note,
    ];
}

/**
 * @param array<string, mixed> $parsed
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_manual_result(array $parsed, array $row, bool $dry, int $created, int $reused): array
{
    $public = flow_reminder_manual_public($row, (string) $parsed['product'], (string) $parsed['phone']);
    if ($public['owner'] === '') {
        $public['owner'] = (string) $parsed['owner'];
    }
    if ($public['office'] === '') {
        $public['office'] = (string) $parsed['office'];
    }

    return [
        'ok' => true,
        'action' => 'reminder.create_manual',
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'written' => $created,
        'created' => $created,
        'reused' => $reused,
        'reminder' => $public,
        'contact_id' => (string) ($public['contact_id'] ?? ''),
        'status' => 200,
    ];
}

/**
 * Skapar en påminnelse och kontakt utan att skicka offert, bekräftelse eller sms.
 * dry=1 är standard och skriver inget. Samma e-post och adress inom 24 timmar
 * lämnar tillbaka den befintliga påminnelsen.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_create_manual(FlowStore $store, array $input): array
{
    $dry = flow_reminder_admin_wants_dry($input);
    $fail = static function (string $error, int $status) use ($dry): array {
        return [
            'ok' => false,
            'error' => $error,
            'action' => 'reminder.create_manual',
            'dry' => $dry ? 1 : 0,
            'sent' => 0,
            'would_send' => false,
            'status' => $status,
        ];
    };
    $parsed = flow_reminder_manual_input($input);
    if (empty($parsed['ok'])) {
        return $fail((string) ($parsed['error'] ?? 'ogiltiga fält'), 422);
    }
    $existing = flow_reminder_manual_recent($store, (string) $parsed['email'], (string) $parsed['address']);
    if (is_array($existing)) {
        return flow_reminder_manual_result($parsed, $existing, $dry, 0, 1);
    }
    $place = function_exists('flow_inkorg_reminder_place_fields')
        ? flow_inkorg_reminder_place_fields((string) $parsed['address'])
        : ['address' => (string) $parsed['address'], 'ort' => '', 'postal' => ''];
    $storedAddress = trim((string) ($place['address'] ?? ''));
    if ($storedAddress === '') {
        $storedAddress = (string) $parsed['address'];
    }
    $preview = [
        'id' => 0,
        'title' => (string) $parsed['name'] . ' – ' . (string) $parsed['product'],
        'customer_name' => (string) $parsed['name'],
        'email' => (string) $parsed['email'],
        'phone' => (string) $parsed['phone'],
        'address' => $storedAddress,
        'ort' => (string) ($place['ort'] ?? ''),
        'postal' => (string) ($place['postal'] ?? ''),
        'company' => (string) $parsed['office'],
        'person' => (string) $parsed['owner_id'],
        'note' => (string) $parsed['note'],
        'contact_id' => '',
        'due_at' => function_exists('flow_today_start') ? (string) flow_today_start() : '',
    ];
    if ($dry) {
        $matchId = '';
        if (function_exists('flow_kontakter_load') && function_exists('flow_kontakt_find') && function_exists('flow_kontakt_parse_address')) {
            $parsedAddress = flow_kontakt_parse_address((string) $parsed['address']);
            $found = flow_kontakt_find(
                flow_kontakter_load(),
                (string) ($parsedAddress['street_key'] ?? ''),
                (string) ($parsedAddress['postal'] ?? ''),
                (string) $parsed['email'],
                (string) $parsed['phone'],
                true,
                (string) $parsed['name'],
                (string) ($parsedAddress['city'] ?? '')
            );
            $matchId = is_string($found) ? $found : '';
        }
        $preview['contact_id'] = $matchId;

        return flow_reminder_manual_result($parsed, $preview, true, 0, 0);
    }
    if (flow_reminder_admin_audit_pdo() === null) {
        return $fail('auditen gick inte att spara', 500);
    }
    try {
        $created = flow_create_reminder($store, (string) $preview['title'], (string) $preview['due_at'], null, null, [
            'customer' => (string) $parsed['name'],
            'email' => (string) $parsed['email'],
            'phone' => (string) $parsed['phone'],
            'address' => $storedAddress,
            'company' => (string) $parsed['office'],
            'who' => (string) $parsed['owner'],
            'note' => (string) $parsed['note'],
        ]);
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (str_contains($message, '@') || preg_match('/\d{6,}/', $message) === 1) {
            $message = 'påminnelsen skapades inte';
        }

        return $fail($message !== '' ? $message : 'påminnelsen skapades inte', 422);
    }
    if (!is_array($created) || (int) ($created['id'] ?? 0) < 1) {
        return $fail('påminnelsen skapades inte', 500);
    }
    if (!empty($created['reused'])) {
        return flow_reminder_manual_result($parsed, $created, false, 0, 1);
    }
    $id = (int) $created['id'];
    $extra = [];
    if ((string) ($place['ort'] ?? '') !== '') {
        $extra['ort'] = (string) $place['ort'];
    }
    if ((string) ($place['postal'] ?? '') !== '') {
        $extra['postal'] = (string) $place['postal'];
    }
    if ($extra !== []) {
        $saved = $store->saveReminder($id, $extra);
        if (is_array($saved)) {
            $created = $saved;
        }
    }
    if (function_exists('flow_kontakt_attach_reminder')) {
        flow_kontakt_attach_reminder($store, $created, [
            'name' => (string) $parsed['name'],
            'email' => (string) $parsed['email'],
            'phone' => (string) $parsed['phone'],
            'address' => (string) $parsed['address'],
            'city' => (string) ($place['ort'] ?? ''),
            'postal_code' => (string) ($place['postal'] ?? ''),
        ]);
    }
    $fresh = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
    if (!is_array($fresh)) {
        $fresh = $created;
    }
    $parts = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address((string) $parsed['address'])
        : ['street' => $storedAddress, 'postal' => (string) ($place['postal'] ?? ''), 'city' => (string) ($place['ort'] ?? '')];
    if (!flow_reminder_admin_audit($id, 'create_manual', [
        'new_owner' => (string) $parsed['owner'],
        'new_email' => (string) $parsed['email'],
        'new_street' => (string) ($parts['street'] ?? ''),
        'new_zip' => (string) ($parts['postal'] ?? ''),
        'new_city' => (string) ($parts['city'] ?? ''),
        'contact_id' => trim((string) ($fresh['contact_id'] ?? '')),
    ])) {
        return $fail('auditen gick inte att spara', 500);
    }

    return flow_reminder_manual_result($parsed, $fresh, false, 1, 0);
}

/**
 * Fönster runt 2026-10-30 12:53 Europe/Stockholm. center i anropet kan flytta det.
 *
 * @param array<string, mixed> $input
 * @return array{center:string,from:string,to:string,tz:string}
 */
function flow_reminders_zero_id_window(array $input): array
{
    $tz = new DateTimeZone('Europe/Stockholm');
    $center = trim((string) ($input['center'] ?? '2026-10-30 12:53:00'));
    $at = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $center, $tz);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$at instanceof DateTimeImmutable || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))) {
        $center = '2026-10-30 12:53:00';
        $at = new DateTimeImmutable($center, $tz);
    }
    $minutes = (int) ($input['minutes'] ?? 10);
    if ($minutes < 1 || $minutes > 60) {
        $minutes = 10;
    }

    return [
        'center' => $at->format('Y-m-d H:i:s'),
        'from' => $at->modify('-' . $minutes . ' minutes')->format('Y-m-d H:i:s'),
        'to' => $at->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s'),
        'tz' => 'Europe/Stockholm',
    ];
}

/**
 * Läser rader med id 0, och rader i fönstret vars titel är tom.
 * Skriver inget.
 *
 * @param array{from:string,to:string} $window
 * @return list<array<string, mixed>>
 */
function flow_reminders_zero_id_rows(PDO $pdo, array $window): array
{
    $sql = 'SELECT id, title, ' . flow_copy_select($pdo, 'reminders', ['customer_name']) . flow_reminder_sql('r25adeb7bc6')
        . ' AND (id = 0 OR (created_at >= ? AND created_at <= ? AND (title IS NULL OR TRIM(title) = ?)))'
        . ' ORDER BY created_at ASC, id ASC LIMIT 50';
    $stmt = ReminderRepository::prepareLiteral($pdo, $sql);
    $stmt->execute([flow_tenant_param(), $window['from'], $window['to'], '']);
    $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $rows = [];
    foreach (is_array($fetched) ? $fetched : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $title = trim((string) ($row['title'] ?? ''));
        $why = [];
        if ($id === 0) {
            $why[] = 'zero_id';
        }
        if ($title === '') {
            $why[] = 'empty_title';
        }
        $rows[] = [
            'id' => $id,
            'title' => (string) ($row['title'] ?? ''),
            'customer_name' => isset($row['customer_name']) ? (string) $row['customer_name'] : '',
            'company' => isset($row['company']) ? (string) $row['company'] : '',
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'why' => $why,
        ];
    }

    return $rows;
}

/**
 * reminders.zero_id_check. Bara läsning. Raderar inget och skickar inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_zero_id_check(FlowStore $store, array $input = []): array
{
    $action = 'reminders.zero_id_check';
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'action' => $action, 'read_only' => true, 'deleted' => 0, 'status' => 401];
    }
    if (!$store instanceof FlowPdoStore) {
        return ['ok' => false, 'error' => 'SQL-lager saknas.', 'action' => $action, 'read_only' => true, 'deleted' => 0, 'status' => 409];
    }
    $window = flow_reminders_zero_id_window($input);
    $pdo = $store->pdo();
    $before = (int) ReminderRepository::query($pdo, 'r5518a10300')->fetchColumn();
    $rows = flow_reminders_zero_id_rows($pdo, $window);
    $after = (int) ReminderRepository::query($pdo, 'r5518a10300')->fetchColumn();

    return [
        'ok' => true,
        'action' => $action,
        'read_only' => true,
        'deleted' => 0,
        'changed' => 0,
        'count_before' => $before,
        'count_after' => $after,
        'window' => $window,
        'count' => count($rows),
        'rows' => $rows,
    ];
}
