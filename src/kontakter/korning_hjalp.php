<?php

declare(strict_types=1);

/**
 * Körningshjälpare: torrkörning, massraderingsspärr, säkerhetskopior och patch.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakt_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];
    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

function flow_kontakt_allow_mass(array $input): bool
{
    if (!array_key_exists('allow_mass', $input)) {
        return false;
    }
    $value = $input['allow_mass'];

    return $value === true || $value === 1 || $value === '1';
}

function flow_kontakter_mass_delete_blocked(int $total, int $drop): bool
{
    if ($drop <= 0) {
        return false;
    }

    return $drop > 20 || ($total > 0 && ($drop / $total) > 0.05);
}

function flow_kontakter_mass_delete_error(int $total, int $drop): string
{
    return 'Raderingen stoppades: ' . $drop . ' av ' . $total . ' kontakter. Skicka allow_mass=1 för att ta bort dem.';
}

/**
 * @param array<string, mixed> $value
 * @return array<string, mixed>
 */
function flow_kontakt_strip_secrets(array $value): array
{
    $drop = ['personnummer', 'pnr', 'SocialSecurityNumber', 'OrganisationNumber'];
    $out = [];
    foreach ($value as $key => $item) {
        if (in_array((string) $key, $drop, true)) {
            $out['personnummer_finns'] = trim((string) $item) !== '';
            continue;
        }
        if (is_array($item)) {
            $out[$key] = flow_kontakt_strip_secrets($item);
            continue;
        }
        $out[$key] = $item;
    }
    return $out;
}

function flow_kontakt_skip_conflicts(array $input): bool
{
    if (!array_key_exists('skip_conflicts', $input)) {
        return true;
    }
    $value = $input['skip_conflicts'];
    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/** @return list<string>|null */
function flow_kontakt_only_kinds(array $input): ?array
{
    if (!array_key_exists('only_kinds', $input)) {
        return null;
    }
    $raw = $input['only_kinds'];
    if (is_string($raw)) {
        $raw = explode(',', $raw);
    }
    if (!is_array($raw)) {
        return null;
    }
    $out = [];
    foreach ($raw as $kind) {
        $kind = trim((string) $kind);
        if ($kind !== '') {
            $out[] = $kind;
        }
    }
    return $out;
}

function flow_kontakt_kind_selected(?array $onlyKinds, string $kind): bool
{
    return $onlyKinds === null || in_array($kind, $onlyKinds, true);
}

function flow_kontakt_member_time(array $member): int
{
    $raw = trim((string) ($member['at'] ?? ''));
    if ($raw === '') {
        return 0;
    }
    $ts = strtotime($raw);
    return $ts === false ? 0 : $ts;
}

/**
 * Samma gata, nummer och ort. Postnummer får skilja. Tom ort matchar inte.
 *
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_find_same_town(array $contacts, string $streetKey, string $city): ?string
{
    $streetKey = trim($streetKey);
    $cityFold = flow_kontakt_fold_text(flow_kontakt_city_name($city));
    if ($streetKey === '' || $cityFold === '') {
        return null;
    }
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $have = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if (!flow_kontakt_street_keys_equal($have, $streetKey)) {
            continue;
        }
        $haveCity = flow_kontakt_fold_text(flow_kontakt_city_name((string) ($row['city'] ?? '')));
        if ($haveCity === $cityFold) {
            return (string) $id;
        }
    }
    return null;
}

/**
 * @param array<string, array<string, mixed>> $placed
 * @param list<string> $keys
 * @return array<string, mixed>|null
 */
function flow_kontakt_pick_newest_placed(array $placed, array $keys): ?array
{
    $best = null;
    $bestTs = -1;
    foreach ($keys as $key) {
        $key = (string) $key;
        if (!isset($placed[$key]) || !is_array($placed[$key])) {
            continue;
        }
        $row = $placed[$key];
        if (trim((string) ($row['contact_id'] ?? '')) === '') {
            continue;
        }
        $ts = (int) ($row['newest'] ?? 0);
        if ($best === null || $ts > $bestTs) {
            $bestTs = $ts;
            $row['key'] = $key;
            $best = $row;
        }
    }
    return $best;
}

/** @param array<string, mixed> $meta @param array<string, mixed> $target */
function flow_kontakt_other_place_line(array $meta, array $target): string
{
    $ts = (int) ($meta['newest'] ?? 0);
    $date = $ts > 0
        ? date('Y-m-d', $ts)
        : substr((function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')), 0, 10);
    $street = trim((string) ($meta['street'] ?? ''));
    $tail = trim(trim((string) ($meta['postal'] ?? '')) . ' ' . trim((string) ($meta['city'] ?? '')));
    $place = $street;
    if ($tail !== '') {
        $place = $place === '' ? $tail : $place . ', ' . $tail;
    }
    $parts = [];
    if ($place !== '') {
        $parts[] = $place;
    }
    $email = trim((string) ($meta['email'] ?? ''));
    $phone = trim((string) ($meta['phone'] ?? ''));
    if ($email !== '' && $email !== trim((string) ($target['email'] ?? ''))) {
        $parts[] = 'E-post: ' . $email;
    }
    if ($phone !== '' && $phone !== trim((string) ($target['phone'] ?? ''))) {
        $parts[] = 'Tel: ' . $phone;
    }
    if ($parts === []) {
        return '';
    }
    return $date . ' ' . implode(', ', $parts);
}

/**
 * Ägare 2 behåller e-post och telefon. Tomma fält fylls. Ifyllda fält rörs inte.
 *
 * @param array<string, mixed> $row
 * @param list<array<string, mixed>> $owners
 * @return array<string, mixed>
 */
function flow_kontakt_keep_owner_channels(array $row, array $owners): array
{
    $stored = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $stored[] = $owner;
        }
    }
    foreach ($owners as $owner) {
        if (!is_array($owner) || !empty($owner['contact'])) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $email = trim((string) ($owner['email'] ?? ''));
        $phone = trim((string) ($owner['phone'] ?? ''));
        if ($name === '' || ($email === '' && $phone === '')) {
            continue;
        }
        $found = false;
        foreach ($stored as $i => $have) {
            if (trim((string) ($have['name'] ?? '')) !== $name) {
                continue;
            }
            $found = true;
            if (trim((string) ($have['email'] ?? '')) === '' && $email !== '') {
                $stored[$i]['email'] = $email;
            }
            if (trim((string) ($have['phone'] ?? '')) === '' && $phone !== '') {
                $stored[$i]['phone'] = $phone;
            }
            break;
        }
        if ($found || count($stored) >= 2) {
            continue;
        }
        $stored[] = [
            'name' => $name,
            'personnummer' => (string) ($owner['personnummer'] ?? ''),
            'contact' => false,
            'email' => $email,
            'phone' => $phone,
        ];
    }
    $row['owners'] = $stored;
    return $row;
}

/** @param array<string, mixed> $value @return array<string, mixed> */
function flow_kontakt_mask_backup(array $value): array
{
    $drop = ['password', 'secret', 'token', 'api_key', 'apikey'];
    $mask = ['personnummer', 'pnr', 'SocialSecurityNumber', 'OrganisationNumber'];
    $out = [];
    foreach ($value as $key => $item) {
        $name = (string) $key;
        if (in_array($name, $drop, true)) {
            continue;
        }
        if (in_array($name, $mask, true)) {
            $out[$name] = is_string($item) ? flow_kontakt_pnr_mask($item) : '';
            continue;
        }
        if (is_array($item)) {
            $out[$key] = flow_kontakt_mask_backup($item);
            continue;
        }
        $out[$key] = $item;
    }
    return $out;
}

/**
 * @param array<int|string, mixed> $rows
 * @return list<array{id:string,contact_id:string}>
 */
function flow_kontakt_backup_pairs(array $rows, string $idKey): array
{
    $out = [];
    foreach ($rows as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rid = $idKey !== '' ? trim((string) ($row[$idKey] ?? '')) : '';
        if ($rid === '') {
            $rid = trim((string) $id);
        }
        $out[] = [
            'id' => $rid,
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        ];
    }
    return $out;
}

/**
 * Filnamn i datakatalogen, eller tom sträng om kopian inte gick att skriva.
 * När LEGACY_JSON_WRITES är av och kontakterna är i SQL-läge skrivs ingen
 * JSON-fil. Då tas en SQL-snapshot i samma databas och id:t returneras.
 * Tom sträng betyder att skrivningen ska nekas.
 */
function flow_kontakter_backup_snapshot(FlowStore $store): string
{
    if (function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('contacts')) {
        return function_exists('flow_kontakter_sql_snapshot_take')
            ? flow_kontakter_sql_snapshot_take($store)
            : '';
    }
    $dir = flow_data_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return '';
    }
    $stamp = date('Ymd-His');
    $name = 'kontakter.bak-' . $stamp . '.json';
    $path = $dir . '/' . $name;
    $n = 2;
    while (is_file($path)) {
        $name = 'kontakter.bak-' . $stamp . '-' . $n . '.json';
        $path = $dir . '/' . $name;
        $n++;
    }
    $contacts = [];
    foreach (flow_kontakter_load() as $id => $row) {
        if (is_array($row)) {
            $contacts[(string) $id] = flow_kontakt_mask_backup($row);
        }
    }
    $orders = flow_kontakt_orders_enabled() && function_exists('flow_purchase_all') ? flow_purchase_all() : [];
    $inbox = function_exists('flow_inkorg_contacts') ? flow_inkorg_contacts() : [];
    $payload = [
        'contacts' => $contacts,
        'reminders' => flow_kontakt_backup_pairs($store->listReminders(true), 'id'),
        'orders' => flow_kontakt_backup_pairs(is_array($orders) ? $orders : [], 'reminder_id'),
        'bookings' => flow_kontakt_backup_pairs($store->listAllBookings(), 'id'),
        'inbox_contacts' => flow_kontakt_backup_pairs(is_array($inbox) ? $inbox : [], ''),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($path, $json) === false) {
        return '';
    }
    @chmod($path, 0600);
    return $name;
}

/** @param array<string, mixed> $row */
function flow_kontakt_patch_saved(string $contactId, array $row): void
{
    flow_kontakter_mutate_ids([$contactId], static function (array &$contacts) use ($contactId, $row): void {
        if (!isset($contacts[$contactId]) || !is_array($contacts[$contactId])) {
            return;
        }
        $contacts[$contactId]['ovrigt'] = (string) ($row['ovrigt'] ?? '');
        if (isset($row['owners']) && is_array($row['owners'])) {
            $contacts[$contactId]['owners'] = $row['owners'];
        }
    });
}
