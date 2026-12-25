<?php

declare(strict_types=1);

/**
 * Migreringsplan, markör, fyllnadsnycklar och migreringen.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @return array{reminders:int,orders:int,bookings:int}
 */
function flow_contacts_sole_empty(FlowStore $store): array
{
    $empty = ['reminders' => 0, 'orders' => 0, 'bookings' => 0];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === '') {
            $empty['reminders']++;
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === '') {
                $empty['orders']++;
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === '') {
            $empty['bookings']++;
        }
    }

    return $empty;
}

function flow_contacts_sole_cid(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    $text = (string) $value;

    return $text === '' ? '' : $text;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_plan_limit(array $input): int
{
    $raw = $input['limit'] ?? 2000;
    $limit = is_numeric($raw) ? (int) $raw : 2000;
    if ($limit < 1) {
        return 1;
    }
    if ($limit > 5000) {
        return 5000;
    }

    return $limit;
}

/**
 * @param array<string, mixed> $input
 * @return array{at:int,phantoms:list<array<string,mixed>>}
 */
function flow_contacts_sole_plan_cursor(array $input): array
{
    $empty = ['at' => 0, 'phantoms' => []];
    $raw = $input['cursor'] ?? null;
    if ($raw === null || $raw === '') {
        return $empty;
    }
    if (is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', $raw) === 1)) {
        return ['at' => max(0, (int) $raw), 'phantoms' => []];
    }
    $data = null;
    if (is_array($raw)) {
        $data = $raw;
    } elseif (is_string($raw)) {
        $pad = strlen($raw) % 4;
        $b64 = strtr($raw, '-_', '+/');
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $json = base64_decode($b64, true);
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $data = is_array($decoded) ? $decoded : null;
    }
    if (!is_array($data)) {
        return $empty;
    }
    $phantoms = [];
    foreach (array_slice(is_array($data['phantoms'] ?? null) ? $data['phantoms'] : [], 0, 5000) as $phantom) {
        $clean = flow_contacts_sole_plan_phantom($phantom);
        if ($clean !== null) {
            $phantoms[] = $clean;
        }
    }

    return ['at' => max(0, (int) ($data['at'] ?? 0)), 'phantoms' => $phantoms];
}

/**
 * @param list<array<string, mixed>> $phantoms
 */
function flow_contacts_sole_plan_encode(int $at, array $phantoms): string
{
    $payload = json_encode([
        'at' => $at,
        'phantoms' => array_values($phantoms),
    ], JSON_UNESCAPED_UNICODE);
    $raw = base64_encode(is_string($payload) ? $payload : '{}');

    return rtrim(strtr($raw, '+/', '-_'), '=');
}

/**
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_plan_phantom(mixed $row): ?array
{
    if (!is_array($row)) {
        return null;
    }
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '' || strlen($id) > 80) {
        return null;
    }
    $owners = [];
    foreach (array_slice(is_array($row['owners'] ?? null) ? $row['owners'] : [], 0, 4) as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $owners[] = [
            'name' => trim((string) ($owner['name'] ?? '')),
            'contact' => !empty($owner['contact']),
            'email' => trim((string) ($owner['email'] ?? '')),
            'phone' => trim((string) ($owner['phone'] ?? '')),
        ];
    }

    return [
        'id' => $id,
        'street' => trim((string) ($row['street'] ?? '')),
        'street_key' => trim((string) ($row['street_key'] ?? '')),
        'postal_code' => trim((string) ($row['postal_code'] ?? '')),
        'city' => trim((string) ($row['city'] ?? '')),
        'owners' => $owners,
    ];
}

function flow_contacts_sole_fill_key(string $kind): string
{
    return match ($kind) {
        'order' => 'orders',
        'booking' => 'bookings',
        default => 'reminders',
    };
}

/**
 * @return array{reminders:int,orders:int,bookings:int}
 */
function flow_contacts_sole_fill_blank(): array
{
    return ['reminders' => 0, 'orders' => 0, 'bookings' => 0];
}

function flow_contacts_sole_migrate(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $skipLog = function_exists('flow_kontakt_merge_skip_guard') ? flow_kontakt_merge_skip_guard($dry) : null;
    if (!$dry && !flow_contacts_sole()) {
        return [
            'ok' => false,
            'dry' => false,
            'skipped' => false,
            'written' => false,
            'flag' => false,
            'error' => 'kontakter.sole dry=0 kräver CONTACTS_SOLE=1. Inget skrevs.',
            'created' => 0,
            'linked' => 0,
            'kept' => 0,
            'repaired' => 0,
            'fill' => flow_contacts_sole_fill_blank(),
            'deviations' => [],
        ];
    }
    if (!$dry) {
        $block = flow_contacts_sole_write_error($store);
        if ($block !== '') {
            return [
                'ok' => false,
                'dry' => false,
                'skipped' => false,
                'written' => false,
                'error' => $block,
                'created' => 0,
                'linked' => 0,
                'kept' => 0,
                'repaired' => 0,
                'deviations' => [],
            ];
        }
    }
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    $index = flow_contacts_sole_index($contacts);
    $created = 0;
    $linked = 0;
    $kept = 0;
    $fill = flow_contacts_sole_fill_blank();
    $deviations = [];
    $plan = $dry ? flow_contacts_sole_plan_cursor($input) : ['at' => 0, 'phantoms' => []];
    $phantoms = $plan['phantoms'];
    if ($dry) {
        foreach ($phantoms as $phantom) {
            $contacts[$phantom['id']] = $phantom;
            flow_contacts_sole_index_add($index, $phantom);
        }
    }
    $rows = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $rows[] = ['kind' => 'reminder', 'row' => $row];
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $rows[] = ['kind' => 'order', 'row' => $row];
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $rows[] = ['kind' => 'booking', 'row' => $row];
        }
    }
    $batch = $dry ? '' : flow_contacts_sole_batch();
    $seq = 1;
    $limit = $dry ? flow_contacts_sole_plan_limit($input) : count($rows);
    $start = $dry ? min($plan['at'], count($rows)) : 0;
    $deadline = microtime(true) + 20.0;
    $scanned = 0;
    if (!$dry) {
        if (!flow_contacts_sole_undo_add($batch, $seq, 'snapshot', 'census', $batch, flow_contacts_sole_census($store), null)) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'batch_id' => $batch,
                'error' => 'Ångerloggen kunde inte skrivas. Inget skrevs.',
                'created' => 0,
                'linked' => 0,
                'kept' => 0,
                'repaired' => 0,
                'deviations' => [],
            ]);
        }
        $seq++;
    }
    $total = count($rows);
    for ($i = $start; $i < $total; $i++) {
        if ($dry && $scanned >= $limit) {
            break;
        }
        if ($dry && $scanned > 0 && microtime(true) >= $deadline) {
            break;
        }
        $scanned++;
        $item = $rows[$i];
        $kind = (string) $item['kind'];
        $row = $item['row'];
        $hint = flow_contacts_sole_hint($kind, $row);
        $existing = flow_contacts_sole_cid($row['contact_id'] ?? null);
        $recordId = $kind === 'order' ? (int) ($row['reminder_id'] ?? 0) : (int) ($row['id'] ?? 0);
        if ($existing !== '') {
            $without = $hint;
            $without['contact_id'] = '';
            $resolved = flow_contacts_sole_resolve($contacts, $index, $without);
            $known = isset($contacts[$existing]) && is_array($contacts[$existing]);
            if (!$known || ($resolved !== null && $resolved !== $existing)) {
                $deviations[] = [
                    'kind' => $kind,
                    'id' => $recordId,
                    'contact_id' => $existing,
                    'reason' => $known ? 'annan' : 'saknad',
                ];
            } else {
                $kept++;
            }
            continue;
        }
        $resolved = flow_contacts_sole_resolve($contacts, $index, $hint);
        $made = null;
        if ($resolved === null) {
            if ($dry) {
                $phantom = 'dry-' . $kind . '-' . (string) ($recordId > 0 ? $recordId : $created);
                $contacts[$phantom] = [
                    'id' => $phantom,
                    'street' => $hint['street'],
                    'street_key' => $hint['street_key'],
                    'postal_code' => $hint['postal'],
                    'city' => $hint['city'],
                    'owners' => [[
                        'name' => $hint['name'],
                        'contact' => true,
                        'email' => $hint['email'],
                        'phone' => $hint['phone'],
                    ]],
                ];
                flow_contacts_sole_index_add($index, $contacts[$phantom]);
                $clean = flow_contacts_sole_plan_phantom($contacts[$phantom]);
                if ($clean !== null) {
                    $phantoms[] = $clean;
                }
                $created++;
                $linked++;
                $fill[flow_contacts_sole_fill_key($kind)]++;
                continue;
            }
            $made = flow_contacts_sole_create($hint);
            if (!is_array($made) || trim((string) ($made['id'] ?? '')) === '') {
                return flow_contacts_sole_public([
                    'ok' => false,
                    'dry' => false,
                    'written' => $linked > 0,
                    'batch_id' => $batch,
                    'error' => 'En kontakt kunde inte skapas. Inga rader togs bort.',
                    'created' => $created,
                    'linked' => $linked,
                    'kept' => $kept,
                    'repaired' => 0,
                    'deviations' => $deviations,
                ] + flow_contacts_sole_verify($store));
            }
            $resolved = (string) $made['id'];
            $contacts[$resolved] = $made;
            flow_contacts_sole_index_add($index, $made);
            if (!flow_contacts_sole_undo_add($batch, $seq, 'contact', 'contact', $resolved, null, flow_contacts_sole_undo_contact($made))) {
                return flow_contacts_sole_public([
                    'ok' => false,
                    'dry' => false,
                    'written' => true,
                    'batch_id' => $batch,
                    'error' => 'Ångerloggen kunde inte skrivas. Inga rader togs bort.',
                    'created' => $created,
                    'linked' => $linked,
                    'kept' => $kept,
                    'repaired' => 0,
                    'deviations' => $deviations,
                ] + flow_contacts_sole_verify($store));
            }
            $seq++;
            $created++;
        }
        if ($dry) {
            $linked++;
            $fill[flow_contacts_sole_fill_key($kind)]++;
            continue;
        }
        if ($recordId <= 0 || !flow_contacts_sole_write_link($store, $kind, $recordId, $resolved)) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => true,
                'batch_id' => $batch,
                'error' => 'contact_id kunde inte sättas. Inga rader togs bort.',
                'created' => $created,
                'linked' => $linked,
                'kept' => $kept,
                'repaired' => 0,
                'deviations' => $deviations,
            ] + flow_contacts_sole_verify($store));
        }
        if (!flow_contacts_sole_undo_add($batch, $seq, 'link', $kind, (string) $recordId, ['contact_id' => ''], ['contact_id' => $resolved])) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => true,
                'batch_id' => $batch,
                'error' => 'Ångerloggen kunde inte skrivas. Inga rader togs bort.',
                'created' => $created,
                'linked' => $linked,
                'kept' => $kept,
                'repaired' => 0,
                'deviations' => $deviations,
            ] + flow_contacts_sole_verify($store));
        }
        $seq++;
        $linked++;
        $fill[flow_contacts_sole_fill_key($kind)]++;
        unset($made);
    }
    $next = null;
    if ($dry && $i < $total) {
        $next = flow_contacts_sole_plan_encode($i, $phantoms);
    }
    if (function_exists('flow_reminder_contacts_bump')) {
        flow_reminder_contacts_bump();
    }
    if (function_exists('flow_purchase_cache_forget')) {
        flow_purchase_cache_forget();
    }
    $verify = $dry ? ['ids_same' => true, 'match' => true] : flow_contacts_sole_verify($store);

    return flow_contacts_sole_public([
        'ok' => $dry ? true : !empty($verify['ok']),
        'dry' => $dry,
        'skipped' => false,
        'written' => !$dry,
        'flag' => flow_contacts_sole(),
        'batch_id' => $batch,
        'created' => $created,
        'linked' => $linked,
        'kept' => $kept,
        'repaired' => 0,
        'fill' => $fill,
        'scanned' => $scanned,
        'limit' => $dry ? $limit : null,
        'cursor' => $dry ? $start : null,
        'next_cursor' => $next,
        'deviations' => $deviations,
    ] + $verify);
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function flow_contacts_sole_public(array $result): array
{
    if (function_exists('flow_kontakt_strip_secrets')) {
        $clean = flow_kontakt_strip_secrets($result);

        return is_array($clean) ? $clean : $result;
    }

    return $result;
}
