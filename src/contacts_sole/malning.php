<?php

declare(strict_types=1);

/**
 * Målning: tidsjämförelse, vinnare, platser, tillämpning och upplösning.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * order_ts är köpets updated_at, annars created_at.
 * contact_ts är senaste riktiga ändringen: kontaktens updated_at, eller created_at
 * på en ångerrad som fortfarande gäller (paint, owner, property, contact).
 * sole_resnapshot är en snapshot-rad och räknas inte. sole_undo sätter undone=1
 * och skriver tillbaka före-bildens updated_at, så den klockan inte blir en ny
 * ändring. En redan ångrad batch utan sparat updated_at lämnar kvar en klocka
 * som bara är nyare än batchen; den ignoreras, och ordern vinner om den har en tid.
 * Ordern vinner bara när dess tid är strikt nyare. Lika eller saknad ordertid lämnar kontakten.
 */
function flow_contacts_sole_paint_ts_cmp(string $left, string $right): int
{
    $a = strtotime($left);
    $b = strtotime($right);
    if ($a !== false && $b !== false) {
        return $a <=> $b;
    }

    return strcmp($left, $right);
}

function flow_contacts_sole_paint_order_ts(array $row): string
{
    $updated = trim((string) ($row['updated_at'] ?? ''));
    if ($updated !== '') {
        return $updated;
    }

    return trim((string) ($row['created_at'] ?? ''));
}

/**
 * @param array<string, array{real:string,undone:string}> $clocks
 */
function flow_contacts_sole_paint_contact_ts(array $contact, array $clocks): string
{
    $id = trim((string) ($contact['id'] ?? ''));
    $updated = trim((string) ($contact['updated_at'] ?? ''));
    $clock = $id !== '' && isset($clocks[$id]) && is_array($clocks[$id]) ? $clocks[$id] : ['real' => '', 'undone' => ''];
    $real = trim((string) ($clock['real'] ?? ''));
    $undone = trim((string) ($clock['undone'] ?? ''));
    if ($updated !== '' && $undone !== '' && flow_contacts_sole_paint_ts_cmp($updated, $undone) >= 0) {
        $realCovers = $real !== '' && flow_contacts_sole_paint_ts_cmp($real, $updated) >= 0;
        if (!$realCovers) {
            $updated = '';
        }
    }
    if ($updated === '') {
        return $real;
    }
    if ($real === '') {
        return $updated;
    }

    return flow_contacts_sole_paint_ts_cmp($updated, $real) >= 0 ? $updated : $real;
}

/** @return array<string, array{real:string,undone:string}> */
function flow_contacts_sole_paint_undo_times(): array
{
    $best = [];
    foreach (flow_contacts_sole_undo_all() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $kind = (string) ($row['kind'] ?? '');
        if (!in_array($kind, ['contact', 'property', 'owner', 'paint'], true)) {
            continue;
        }
        $at = trim((string) ($row['created_at'] ?? ''));
        if ($at === '') {
            continue;
        }
        $ids = [];
        $entityId = trim((string) ($row['entity_id'] ?? ''));
        if ($entityId !== '' && in_array($kind, ['contact', 'property', 'owner'], true)) {
            $ids[] = $entityId;
        }
        if ($kind === 'paint') {
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $cid = is_array($before) ? trim((string) ($before['contact_id'] ?? '')) : '';
            if ($cid !== '') {
                $ids[] = $cid;
            }
        }
        $slot = ((int) ($row['undone'] ?? 0) === 1 && $kind !== 'contact') ? 'undone' : 'real';
        if ((int) ($row['undone'] ?? 0) === 1 && $kind === 'contact') {
            continue;
        }
        foreach ($ids as $id) {
            if (!isset($best[$id])) {
                $best[$id] = ['real' => '', 'undone' => ''];
            }
            $have = $best[$id][$slot];
            if ($have === '' || flow_contacts_sole_paint_ts_cmp($at, $have) > 0) {
                $best[$id][$slot] = $at;
            }
        }
    }

    return $best;
}

/** @return array<string, true>|null null betyder alla ordrar. */
function flow_contacts_sole_paint_order_filter(array $input): ?array
{
    if (!array_key_exists('order_ids', $input)) {
        return null;
    }
    $raw = $input['order_ids'];
    if (is_string($raw)) {
        $raw = preg_split('/\s*,\s*/', $raw) ?: [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $ids = [];
    foreach ($raw as $id) {
        $n = (int) $id;
        if ($n > 0) {
            $ids[$n] = true;
        }
    }

    return $ids;
}

function flow_contacts_sole_paint_winner(string $orderTs, string $contactTs): string
{
    if ($orderTs === '') {
        return 'contact';
    }
    if ($contactTs === '') {
        return 'order';
    }

    return flow_contacts_sole_paint_ts_cmp($orderTs, $contactTs) > 0 ? 'order' : 'contact';
}

/**
 * @param list<array<string, mixed>> $owners
 */
function flow_contacts_sole_paint_owner_index(array $owners): int
{
    foreach ($owners as $i => $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            return (int) $i;
        }
    }
    foreach ($owners as $i => $owner) {
        if (is_array($owner)) {
            return (int) $i;
        }
    }

    return -1;
}

/**
 * @param array<string, mixed> $contact
 * @return array<string, string>
 */
function flow_contacts_sole_paint_read_slots(array $contact, string $field): array
{
    $owners = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    $idx = flow_contacts_sole_paint_owner_index($owners);
    $owner = $idx >= 0 ? $owners[$idx] : [];
    if ($field === 'email') {
        return ['owner_email' => trim((string) ($owner['email'] ?? ''))];
    }
    if ($field === 'phone') {
        return ['owner_phone' => trim((string) ($owner['phone'] ?? ''))];
    }
    if ($field === 'gata') {
        return ['street' => trim((string) ($contact['street'] ?? ''))];
    }
    if ($field === 'ort') {
        return ['city' => trim((string) ($contact['city'] ?? ''))];
    }
    if ($field === 'postnummer') {
        return ['postal_code' => trim((string) ($contact['postal_code'] ?? ''))];
    }
    if ($field === 'address') {
        return [
            'address' => trim((string) ($contact['address'] ?? '')),
            'street' => trim((string) ($contact['street'] ?? '')),
            'postal_code' => trim((string) ($contact['postal_code'] ?? '')),
            'city' => trim((string) ($contact['city'] ?? '')),
        ];
    }

    return [];
}

/**
 * @param array<string, string> $before
 * @return array<string, string>
 */
function flow_contacts_sole_paint_order_slots(string $field, string $raw, array $before): array
{
    $raw = trim($raw);
    if ($field === 'email') {
        return ['owner_email' => $raw];
    }
    if ($field === 'phone') {
        return ['owner_phone' => $raw];
    }
    if ($field === 'gata') {
        return ['street' => $raw];
    }
    if ($field === 'ort') {
        return ['city' => $raw];
    }
    if ($field === 'postnummer') {
        return ['postal_code' => $raw];
    }
    if ($field !== 'address') {
        return [];
    }
    $parts = flow_contacts_sole_paint_address_order_parts($raw);
    $after = [];
    if ($parts['street'] !== '') {
        $after['street'] = $parts['street'];
    }
    if ($parts['postal'] !== '') {
        $after['postal_code'] = $parts['postal'];
    }
    if ($parts['town'] !== '') {
        $after['city'] = $parts['town'];
    }

    return $after;
}

function flow_contacts_sole_paint_order_value(array $row, string $field): string
{
    if ($field === 'email') {
        return trim((string) ($row['email'] ?? ''));
    }
    if ($field === 'phone') {
        return trim((string) ($row['phone'] ?? ''));
    }
    if ($field === 'address') {
        return trim((string) ($row['address'] ?? ''));
    }
    if ($field === 'gata') {
        return trim((string) ($row['gata'] ?? ''));
    }
    if ($field === 'ort') {
        return trim((string) ($row['ort'] ?? ''));
    }
    if ($field === 'postnummer') {
        return trim((string) ($row['postnummer'] ?? $row['postnr'] ?? ''));
    }

    return '';
}

/**
 * @param array<string, string> $slots
 */
function flow_contacts_sole_paint_apply(string $contactId, array $slots): bool
{
    $contactId = trim($contactId);
    if ($contactId === '' || $slots === [] || !function_exists('flow_kontakter_mutate')) {
        return false;
    }
    $allowed = ['street' => true, 'postal_code' => true, 'city' => true, 'address' => true, 'owner_email' => true, 'owner_phone' => true];
    $clean = [];
    foreach ($slots as $key => $value) {
        if (isset($allowed[(string) $key]) && is_string($value)) {
            $clean[(string) $key] = $value;
        }
    }
    if ($clean === []) {
        return false;
    }
    $wrote = false;
    flow_kontakter_mutate(static function (array &$contacts) use ($contactId, $clean, &$wrote): void {
        $row = $contacts[$contactId] ?? null;
        if (!is_array($row)) {
            return;
        }
        $owners = [];
        foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $owners[] = $owner;
            }
        }
        $idx = flow_contacts_sole_paint_owner_index($owners);
        $touchOwner = array_key_exists('owner_email', $clean) || array_key_exists('owner_phone', $clean);
        if ($touchOwner && $idx < 0) {
            $owners[] = ['name' => '', 'email' => '', 'phone' => '', 'contact' => true];
            $idx = count($owners) - 1;
        }
        if ($idx >= 0) {
            if (array_key_exists('owner_email', $clean)) {
                $owners[$idx]['email'] = $clean['owner_email'];
            }
            if (array_key_exists('owner_phone', $clean)) {
                $owners[$idx]['phone'] = $clean['owner_phone'];
            }
            $row['owners'] = $owners;
        }
        foreach (['street', 'postal_code', 'city', 'address'] as $key) {
            if (array_key_exists($key, $clean)) {
                $row[$key] = $clean[$key];
            }
        }
        $row['id'] = $contactId;
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $contacts[$contactId] = $row;
        $wrote = true;
    });
    if ($wrote) {
        flow_contacts_sole_cache_forget($contactId);
    }

    return $wrote;
}

/**
 * @param array<string, array<string, string>> $before
 * @param array<string, array<string, string>> $after
 */
function flow_contacts_sole_paint_links_same(array $before, array $after): bool
{
    foreach (['reminders', 'orders', 'bookings'] as $kind) {
        $prev = is_array($before[$kind] ?? null) ? $before[$kind] : [];
        $now = is_array($after[$kind] ?? null) ? $after[$kind] : [];
        if (count($prev) !== count($now)) {
            return false;
        }
        foreach ($prev as $id => $cid) {
            $key = (string) $id;
            if (!array_key_exists($key, $now)) {
                return false;
            }
            if (flow_contacts_sole_cid($cid) !== flow_contacts_sole_cid($now[$key])) {
                return false;
            }
        }
    }

    return true;
}

/**
 * Listar paint_conflicts. Skriver orderns värde till kontakten bara där ordern är nyare.
 * Fälten är samma som paint_conflicts: email, phone, address, gata, ort, postnummer.
 * address skriver bara de delar ordern faktiskt har. Saknat postnummer eller ort
 * lämnas kvar på kontakten.
 * En ångerbatch med före- och eftervärde per order och fält. Inget personnummer i svaret.
 * Kräver inte CONTACTS_SOLE. dry=0 stoppas av flow_contacts_sole_write_error.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_paint_resolve(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $dry = flow_contacts_sole_wants_dry($input);
    if (!$dry) {
        $block = flow_contacts_sole_write_error($store);
        if ($block !== '') {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'error' => $block,
                'rows' => [],
                'batch_id' => '',
            ]);
        }
    }
    $filter = flow_contacts_sole_paint_order_filter($input);
    $undoTs = flow_contacts_sole_paint_undo_times();
    $rows = [];
    $jobs = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $orderId = (int) ($row['reminder_id'] ?? 0);
            if ($orderId <= 0 || ($filter !== null && !isset($filter[$orderId]))) {
                continue;
            }
            $contactId = trim((string) ($row['contact_id'] ?? ''));
            if ($contactId === '') {
                continue;
            }
            $contact = flow_contacts_sole_linked_contact($contactId);
            if (!is_array($contact)) {
                continue;
            }
            $fields = flow_contacts_sole_paint_conflict_fields($row, flow_contacts_sole_view_from_contact($contact));
            if ($fields === []) {
                continue;
            }
            $orderTs = flow_contacts_sole_paint_order_ts($row);
            $contactTs = flow_contacts_sole_paint_contact_ts($contact, $undoTs);
            $winner = flow_contacts_sole_paint_winner($orderTs, $contactTs);
            foreach ($fields as $field) {
                $rows[] = [
                    'order_id' => $orderId,
                    'contact_id' => $contactId,
                    'field' => $field,
                    'order_ts' => $orderTs,
                    'contact_ts' => $contactTs,
                    'winner' => $winner,
                ];
                if ($winner === 'order') {
                    $jobs[] = [
                        'order_id' => $orderId,
                        'contact_id' => $contactId,
                        'field' => $field,
                        'order_ts' => $orderTs,
                        'value' => flow_contacts_sole_paint_order_value($row, $field),
                    ];
                }
            }
        }
    }
    usort($rows, static function (array $a, array $b): int {
        $byOrder = ((int) $a['order_id']) <=> ((int) $b['order_id']);
        if ($byOrder !== 0) {
            return $byOrder;
        }

        return strcmp((string) $a['field'], (string) $b['field']);
    });
    if ($dry || $jobs === []) {
        return flow_contacts_sole_public([
            'ok' => true,
            'dry' => $dry,
            'written' => false,
            'batch_id' => '',
            'rows' => $rows,
        ]);
    }
    usort($jobs, static function (array $a, array $b): int {
        $byTime = flow_contacts_sole_paint_ts_cmp((string) $a['order_ts'], (string) $b['order_ts']);
        if ($byTime !== 0) {
            return $byTime;
        }
        $byOrder = ((int) $a['order_id']) <=> ((int) $b['order_id']);
        if ($byOrder !== 0) {
            return $byOrder;
        }

        return strcmp((string) $a['field'], (string) $b['field']);
    });
    $countsBefore = flow_contacts_sole_counts($store);
    $linksBefore = flow_contacts_sole_link_map($store);
    $batch = flow_contacts_sole_batch();
    $seq = 1;
    foreach ($jobs as $job) {
        $contact = flow_contacts_sole_linked_contact((string) $job['contact_id']);
        if (!is_array($contact)) {
            flow_contacts_sole_undo(['dry' => 0, 'batch_id' => $batch], $store);

            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'batch_id' => $batch,
                'error' => 'Kontakten finns inte. Inget skrevs.',
                'rows' => [],
            ]);
        }
        $beforeSlots = flow_contacts_sole_paint_read_slots($contact, (string) $job['field']);
        $afterSlots = flow_contacts_sole_paint_order_slots((string) $job['field'], (string) $job['value'], $beforeSlots);
        if ($afterSlots === [] || $afterSlots === $beforeSlots) {
            continue;
        }
        if (!flow_contacts_sole_undo_add($batch, $seq, 'paint', 'order', (string) $job['order_id'], [
            'contact_id' => (string) $job['contact_id'],
            'field' => (string) $job['field'],
            'updated_at' => trim((string) ($contact['updated_at'] ?? '')),
            'slots' => $beforeSlots,
        ], [
            'contact_id' => (string) $job['contact_id'],
            'field' => (string) $job['field'],
            'slots' => $afterSlots,
        ])) {
            flow_contacts_sole_undo(['dry' => 0, 'batch_id' => $batch], $store);

            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'batch_id' => $batch,
                'error' => 'Ångerloggen kunde inte skrivas. Inget skrevs.',
                'rows' => [],
            ]);
        }
        $seq++;
        if (!flow_contacts_sole_paint_apply((string) $job['contact_id'], $afterSlots)) {
            flow_contacts_sole_undo(['dry' => 0, 'batch_id' => $batch], $store);

            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'batch_id' => $batch,
                'error' => 'Kontakten kunde inte skrivas. Inget skrevs.',
                'rows' => [],
            ]);
        }
    }
    if (function_exists('flow_purchase_cache_forget')) {
        flow_purchase_cache_forget();
    }
    $countsAfter = flow_contacts_sole_counts($store);
    $guard = flow_contacts_sole_fill_empty_guard($countsBefore, $countsAfter, []);
    $linksAfter = flow_contacts_sole_link_map($store);
    if ($guard !== '' || !flow_contacts_sole_paint_links_same($linksBefore, $linksAfter)) {
        flow_contacts_sole_undo(['dry' => 0, 'batch_id' => $batch], $store);

        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => false,
            'written' => false,
            'batch_id' => $batch,
            'error' => $guard !== '' ? $guard : 'En contact_id ändrades. Inget skrevs.',
            'rows' => [],
        ]);
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => false,
        'written' => $seq > 1,
        'batch_id' => $batch,
        'rows' => $rows,
    ]);
}
