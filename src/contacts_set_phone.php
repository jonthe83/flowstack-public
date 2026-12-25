<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/inbox_undo_store.php';
flow_deny_if_direct(__FILE__);

/**
 * contacts.set_phone sätter telefon på en kontakt.
 * dry=1 är standard. dry=0 skriver ångringsfil chmod 0600 under data/.private/
 * och uppdaterar bara den raden. Inget mejl, inget SMS och ingen kundwebhook.
 * contacts.set_phone_undo läser samma fil och sätter tillbaka telefonen.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return flow_contacts_set_phone_result([
            'ok' => false,
            'error' => 'Fel token.',
            'status' => 401,
            'action' => flow_contacts_set_phone_action($input),
        ]);
    }
    $undo = flow_contacts_set_phone_action($input) === 'contacts.set_phone_undo';
    try {
        $result = $undo ? flow_contacts_set_phone_undo($input) : flow_contacts_set_phone($input);
    } catch (InvalidArgumentException $e) {
        return flow_contacts_set_phone_result([
            'ok' => false,
            'error' => $e->getMessage(),
            'status' => 422,
            'action' => flow_contacts_set_phone_action($input),
            'dry' => function_exists('flow_kontakt_dry') && !flow_kontakt_dry($input) ? 0 : 1,
        ]);
    }
    if (!isset($result['status'])) {
        $result['status'] = !empty($result['ok']) ? 200 : 400;
    }
    $result['action'] = flow_contacts_set_phone_action($input);

    return flow_contacts_set_phone_result($result);
}

/**
 * @param array<string, mixed> $input
 */
function flow_contacts_set_phone_action(array $input): string
{
    $action = trim((string) ($input['action'] ?? ''));

    return $action === 'contacts.set_phone_undo' ? 'contacts.set_phone_undo' : 'contacts.set_phone';
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_result(array $result): array
{
    $result['sent'] = 0;
    $result['webhook'] = 0;

    return $result;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_set_phone(array $input): array
{
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $base = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'changed' => 0,
        'batch' => '',
        'contact_id' => '',
        'phone_hash' => flow_contacts_set_phone_hash(''),
        'previous_hash' => flow_contacts_set_phone_hash(''),
    ];
    if (!function_exists('flow_kontakter_use_sql') || !flow_kontakter_use_sql()) {
        return [
            'ok' => false,
            'error' => 'Kontakterna ligger inte i SQL.',
            'status' => 409,
            'dry' => $dry ? 1 : 0,
            'written' => 0,
            'changed' => 0,
        ];
    }
    if (!array_key_exists('contact_id', $input) || (!is_string($input['contact_id']) && !is_int($input['contact_id']))) {
        throw new InvalidArgumentException('Skriv contact_id.');
    }
    $id = trim((string) $input['contact_id']);
    if ($id === '') {
        throw new InvalidArgumentException('Skriv contact_id.');
    }
    if (!array_key_exists('phone', $input) || is_array($input['phone'])) {
        throw new InvalidArgumentException('Skriv telefon.');
    }
    $phone = (string) (flow_normalize_phone_store($input['phone']) ?? '');
    $row = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($id) : null;
    if (!is_array($row)) {
        return [
            'ok' => false,
            'error' => 'Kontakten finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'written' => 0,
            'changed' => 0,
            'contact_id' => $id,
        ];
    }
    $row['id'] = $id;
    $previous = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
    $before = flow_contacts_set_phone_capture($row);
    $next = flow_contacts_set_phone_apply($row, $phone);
    $after = flow_contacts_set_phone_capture($next);
    $changed = $before !== $after;
    $base['contact_id'] = $id;
    $base['changed'] = $changed ? 1 : 0;
    $base['phone_hash'] = flow_contacts_set_phone_hash($phone);
    $base['previous_hash'] = flow_contacts_set_phone_hash($previous);
    if ($dry || !$changed) {
        return $base;
    }
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$store instanceof FlowPdoContactStore) {
        return [
            'ok' => false,
            'error' => 'Kontakterna ligger inte i SQL.',
            'status' => 409,
            'dry' => 0,
            'written' => 0,
            'changed' => 1,
            'contact_id' => $id,
        ];
    }
    $batch = bin2hex(random_bytes(16));
    $payload = [
        'v' => 1,
        'contact_id' => $id,
        'before' => $before,
    ];
    try {
        flow_contacts_set_phone_write_undo($batch, $payload);
        $store->upsert($id, $next);
    } catch (Throwable) {
        flow_contacts_set_phone_drop_undo($batch);

        return [
            'ok' => false,
            'error' => 'Kontakten kunde inte skrivas.',
            'status' => 409,
            'dry' => 0,
            'written' => 0,
            'changed' => 1,
            'contact_id' => $id,
            'batch' => '',
        ];
    }
    $base['written'] = 1;
    $base['batch'] = $batch;

    return $base;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_undo(array $input): array
{
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $batch = trim((string) ($input['batch'] ?? ''));
    if (preg_match('/^[a-f0-9]{32}$/', $batch) !== 1) {
        throw new InvalidArgumentException('Ogiltig batch.');
    }
    if (!function_exists('flow_kontakter_use_sql') || !flow_kontakter_use_sql()) {
        return [
            'ok' => false,
            'error' => 'Kontakterna ligger inte i SQL.',
            'status' => 409,
            'dry' => $dry ? 1 : 0,
            'written' => 0,
            'batch' => $batch,
        ];
    }
    $saved = flow_contacts_set_phone_read_undo($batch);
    if ($saved === null) {
        return [
            'ok' => false,
            'error' => 'Ångringen finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'written' => 0,
            'batch' => $batch,
        ];
    }
    $id = trim((string) ($saved['contact_id'] ?? ''));
    $before = is_array($saved['before'] ?? null) ? $saved['before'] : [];
    $row = $id !== '' && function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($id) : null;
    if (!is_array($row)) {
        return [
            'ok' => false,
            'error' => 'Kontakten finns inte.',
            'status' => 404,
            'dry' => $dry ? 1 : 0,
            'written' => 0,
            'batch' => $batch,
            'contact_id' => $id,
        ];
    }
    $row['id'] = $id;
    $next = flow_contacts_set_phone_restore($row, $before);
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($next) : '';
    $base = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'batch' => $batch,
        'contact_id' => $id,
        'phone_hash' => flow_contacts_set_phone_hash($phone),
    ];
    if ($dry) {
        return $base;
    }
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$store instanceof FlowPdoContactStore) {
        return [
            'ok' => false,
            'error' => 'Kontakterna ligger inte i SQL.',
            'status' => 409,
            'dry' => 0,
            'written' => 0,
            'batch' => $batch,
            'contact_id' => $id,
        ];
    }
    try {
        $store->upsert($id, $next);
    } catch (Throwable) {
        return [
            'ok' => false,
            'error' => 'Kontakten kunde inte skrivas.',
            'status' => 409,
            'dry' => 0,
            'written' => 0,
            'batch' => $batch,
            'contact_id' => $id,
        ];
    }
    flow_contacts_set_phone_drop_undo($batch);
    $base['written'] = 1;

    return $base;
}

function flow_contacts_set_phone_hash(string $phone): string
{
    return hash('sha256', $phone);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_capture(array $row): array
{
    $owners = [];
    foreach (array_values(is_array($row['owners'] ?? null) ? $row['owners'] : []) as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $one = [
            'i' => $i,
            'phone' => (string) ($owner['phone'] ?? ''),
        ];
        if (array_key_exists('mobile', $owner)) {
            $one['mobile'] = (string) $owner['mobile'];
        }
        $owners[] = $one;
    }
    $out = [
        'row_phone' => (string) ($row['phone'] ?? ''),
        'owners' => $owners,
    ];
    if (array_key_exists('mobile', $row)) {
        $out['row_mobile'] = (string) $row['mobile'];
    }

    return $out;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_apply(array $row, string $phone): array
{
    $owners = array_values(is_array($row['owners'] ?? null) ? $row['owners'] : []);
    $idx = null;
    foreach ($owners as $i => $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            $idx = $i;
            break;
        }
    }
    if ($idx === null && $owners !== []) {
        $idx = 0;
    }
    if ($idx !== null && is_array($owners[$idx])) {
        $owners[$idx]['phone'] = $phone;
        if (array_key_exists('mobile', $owners[$idx])) {
            $owners[$idx]['mobile'] = $phone;
        }
        $row['owners'] = $owners;
    }
    $row['phone'] = $phone;
    if (array_key_exists('mobile', $row)) {
        $row['mobile'] = $phone;
    }
    $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');

    return $row;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $saved
 * @return array<string, mixed>
 */
function flow_contacts_set_phone_restore(array $row, array $saved): array
{
    if (array_key_exists('row_phone', $saved)) {
        $row['phone'] = (string) $saved['row_phone'];
    }
    if (array_key_exists('row_mobile', $saved)) {
        $row['mobile'] = (string) $saved['row_mobile'];
    }
    $owners = array_values(is_array($row['owners'] ?? null) ? $row['owners'] : []);
    foreach (is_array($saved['owners'] ?? null) ? $saved['owners'] : [] as $savedOwner) {
        if (!is_array($savedOwner)) {
            continue;
        }
        $i = (int) ($savedOwner['i'] ?? -1);
        if (!isset($owners[$i]) || !is_array($owners[$i])) {
            continue;
        }
        $owners[$i]['phone'] = (string) ($savedOwner['phone'] ?? '');
        if (array_key_exists('mobile', $savedOwner)) {
            $owners[$i]['mobile'] = (string) $savedOwner['mobile'];
        }
    }
    $row['owners'] = $owners;
    $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');

    return $row;
}

function flow_contacts_set_phone_dir(): string
{
    return flow_data_dir() . '/contacts-set-phone';
}

function flow_contacts_set_phone_path(string $batch): string
{
    if (preg_match('/^[a-f0-9]{32}$/', $batch) !== 1) {
        throw new InvalidArgumentException('Ogiltig batch.');
    }

    return flow_contacts_set_phone_dir() . '/' . $batch . '.json';
}

/**
 * @param array<string, mixed> $payload
 */
function flow_contacts_set_phone_write_undo(string $batch, array $payload): void
{
    flow_contacts_set_phone_path($batch);
    $pdo = flow_inbox_undo_default_pdo();
    // Ångerposten ligger i SQL per kund (inbox_undo_data); gamla filer läses som reserv (src/inbox_undo_store.php).
    if (!$pdo instanceof PDO || !flow_inbox_undo_save($pdo, 'set_phone', $batch, $payload)) {
        throw new RuntimeException('Kunde inte spara ångringen.');
    }
}

/** @return array<string, mixed>|null */
function flow_contacts_set_phone_read_undo(string $batch): ?array
{
    flow_contacts_set_phone_path($batch);
    $pdo = flow_inbox_undo_default_pdo();

    return $pdo instanceof PDO ? flow_inbox_undo_load($pdo, 'set_phone', $batch, flow_contacts_set_phone_dir()) : null;
}

function flow_contacts_set_phone_drop_undo(string $batch): void
{
    if (preg_match('/^[a-f0-9]{32}$/', $batch) !== 1) {
        return;
    }
    $pdo = flow_inbox_undo_default_pdo();
    if ($pdo instanceof PDO) {
        flow_inbox_undo_delete($pdo, 'set_phone', $batch, flow_contacts_set_phone_dir());
    }
}
