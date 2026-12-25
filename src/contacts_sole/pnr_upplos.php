<?php

declare(strict_types=1);

/**
 * Upplösning av tvetydiga personnummer.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Jämförelsenyckel. Tom sträng när värdet saknas. Skrivs inte ut. */
function flow_contacts_sole_pnr_distinct_key(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($raw) : '';

    return $digits !== '' ? $digits : $raw;
}

/**
 * Nyaste ordern för samma kontakt där namnet finns på exakt en person
 * och den personen har personnummer eller adress.
 * Andra kunders ordrar ingår inte. Den aktuella ordern får ingå även
 * när contact_id ännu inte är densamma.
 * Flera olika nummer ger conflict och bara order-id.
 *
 * @param list<array<string, mixed>> $orders
 * @return array{personnummer:string,address:string}|array{conflict:true,order_ids:list<int>}|null
 */
function flow_contacts_sole_pnr_name_source(array $orders, string $nameKey, string $contactId, int $orderId): ?array
{
    if ($nameKey === '' || $contactId === '') {
        return null;
    }
    $cands = [];
    foreach ($orders as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowId = (int) ($row['reminder_id'] ?? 0);
        $rowContact = trim((string) ($row['contact_id'] ?? ''));
        if ($rowContact !== $contactId && $rowId !== $orderId) {
            continue;
        }
        $hits = [];
        foreach (flow_contacts_sole_order_people($row) as $person) {
            $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
            if (flow_contacts_sole_name_key($personName) === $nameKey) {
                $hits[] = $person;
            }
        }
        if (count($hits) !== 1) {
            continue;
        }
        $person = $hits[0];
        $pnr = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
        $address = trim((string) ($person['address'] ?? $person['adress'] ?? ''));
        if ($pnr === '' && $address === '') {
            continue;
        }
        $cands[] = [
            'created_at' => trim((string) ($row['created_at'] ?? '')),
            'reminder_id' => $rowId,
            'personnummer' => $pnr,
            'address' => $address,
            'pnr_key' => flow_contacts_sole_pnr_distinct_key($pnr),
        ];
    }
    if ($cands === []) {
        return null;
    }
    $distinct = [];
    $conflictIds = [];
    foreach ($cands as $cand) {
        $key = (string) $cand['pnr_key'];
        if ($key === '') {
            continue;
        }
        $distinct[$key] = true;
        $id = (int) $cand['reminder_id'];
        if ($id > 0) {
            $conflictIds[$id] = $id;
        }
    }
    if (count($distinct) > 1) {
        $ids = array_values($conflictIds);
        sort($ids);

        return ['conflict' => true, 'order_ids' => $ids];
    }
    usort($cands, static function (array $a, array $b): int {
        $byTime = strcmp((string) $b['created_at'], (string) $a['created_at']);
        if ($byTime !== 0) {
            return $byTime;
        }

        return ((int) $b['reminder_id']) <=> ((int) $a['reminder_id']);
    });
    $pick = $cands[0];

    return [
        'personnummer' => (string) $pick['personnummer'],
        'address' => (string) $pick['address'],
    ];
}

/**
 * Ägarindex på kontakten där tomt personnummer eller tom adress inte kan
 * fyllas från exakt ett namn på just den här ordern.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $contact
 * @return list<int>
 */
function flow_contacts_sole_pnr_ambiguous_indexes(array $row, array $contact): array
{
    $raw = $contact['owners'] ?? null;
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $pnr = flow_contacts_sole_pnr_text((string) ($owner['personnummer'] ?? ''));
        $address = trim((string) ($owner['address'] ?? $owner['adress'] ?? ''));
        if ($pnr !== '' && $address !== '') {
            continue;
        }
        if (is_array(flow_contacts_sole_recipient_order_person($row, $name))) {
            continue;
        }
        $out[] = (int) $i;
    }

    return $out;
}

/**
 * Lagringsform. Flaggan på ger tolv siffror, annars dagens format.
 */
function flow_contacts_sole_pnr_owner_store(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (flow_contacts_sole()) {
        return flow_contacts_sole_pnr_store_value($raw);
    }

    return flow_contacts_sole_pnr_text($raw);
}

/**
 * Fyller ägarens tomma personnummer och adress från den nyaste ordern med samma namn.
 * Bara rader som räknas som pnr_name_ambiguous. Torrlistan har order-id, kontakt-id och ägarindex.
 * Före-värden ligger bara i ångerloggen. Kräver inte CONTACTS_SOLE.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_pnr_ambiguous_resolve(array $input, ?FlowStore $store = null): array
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
            ]);
        }
    }
    $orders = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $orders[] = $row;
            }
        }
    }
    $publicRows = [];
    $skipped = [];
    $jobs = [];
    foreach ($orders as $row) {
        if (!flow_contacts_sole_row_pnr_name_ambiguous($row)) {
            continue;
        }
        $contactId = trim((string) ($row['contact_id'] ?? ''));
        $contact = $contactId !== '' ? flow_contacts_sole_linked_contact($contactId) : null;
        if (!is_array($contact)) {
            continue;
        }
        $orderId = (int) ($row['reminder_id'] ?? 0);
        if ($orderId <= 0) {
            continue;
        }
        foreach (flow_contacts_sole_pnr_ambiguous_indexes($row, $contact) as $index) {
            $owners = is_array($contact['owners'] ?? null) ? $contact['owners'] : [];
            $owner = $owners[$index] ?? null;
            if (!is_array($owner)) {
                continue;
            }
            $nameKey = flow_contacts_sole_name_key((string) ($owner['name'] ?? ''));
            $source = flow_contacts_sole_pnr_name_source($orders, $nameKey, $contactId, $orderId);
            if ($source === null) {
                continue;
            }
            if (!empty($source['conflict'])) {
                $ids = [];
                foreach ((array) ($source['order_ids'] ?? []) as $sourceId) {
                    $sourceId = (int) $sourceId;
                    if ($sourceId > 0) {
                        $ids[$sourceId] = $sourceId;
                    }
                }
                $ids = array_values($ids);
                sort($ids);
                $skipped[] = [
                    'order_id' => $orderId,
                    'contact_id' => $contactId,
                    'owner_index' => $index,
                    'order_ids' => $ids,
                ];
                continue;
            }
            $needPnr = flow_contacts_sole_pnr_text((string) ($owner['personnummer'] ?? '')) === '';
            $needAddress = trim((string) ($owner['address'] ?? $owner['adress'] ?? '')) === '';
            $pnr = $needPnr ? flow_contacts_sole_pnr_owner_store((string) $source['personnummer']) : '';
            $address = $needAddress ? trim((string) $source['address']) : '';
            if ($pnr === '' && $address === '') {
                continue;
            }
            $publicRows[] = [
                'order_id' => $orderId,
                'contact_id' => $contactId,
                'owner_index' => $index,
            ];
            $jobs[$contactId][$index] = ['pnr' => $pnr, 'address' => $address];
        }
    }
    if ($dry) {
        return flow_contacts_sole_public([
            'ok' => true,
            'dry' => true,
            'written' => false,
            'rows' => $publicRows,
            'skipped' => $skipped,
        ]);
    }
    $batch = '';
    $seq = 1;
    $filled = 0;
    foreach ($jobs as $contactId => $fills) {
        $contact = function_exists('flow_kontakt_get') ? flow_kontakt_get((string) $contactId) : null;
        if (!is_array($contact) || !function_exists('flow_fastighet_write_contact')) {
            continue;
        }
        $owners = [];
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $owners[] = $owner;
            }
        }
        $beforeOwners = $owners;
        $changed = false;
        foreach ($fills as $index => $fill) {
            if (!is_array($fill) || !isset($owners[$index]) || !is_array($owners[$index])) {
                continue;
            }
            if ((string) ($fill['pnr'] ?? '') !== '' && trim((string) ($owners[$index]['personnummer'] ?? '')) === '') {
                $owners[$index]['personnummer'] = (string) $fill['pnr'];
                $changed = true;
            }
            if ((string) ($fill['address'] ?? '') !== '' && trim((string) ($owners[$index]['address'] ?? $owners[$index]['adress'] ?? '')) === '') {
                $owners[$index]['address'] = (string) $fill['address'];
                $changed = true;
            }
        }
        if (!$changed) {
            continue;
        }
        if ($batch === '') {
            $batch = flow_contacts_sole_batch();
        }
        if (!flow_contacts_sole_undo_add($batch, $seq, 'owner', 'contact', (string) $contactId, [
            'owners' => $beforeOwners,
            'updated_at' => trim((string) ($contact['updated_at'] ?? '')),
        ], ['owners' => $owners])) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => $filled > 0,
                'batch_id' => $batch,
                'error' => 'Ångerloggen kunde inte skrivas. Inget mer skrevs.',
                'rows' => $publicRows,
                'skipped' => $skipped,
            ]);
        }
        $seq++;
        if (flow_contacts_sole()) {
            flow_contacts_sole_pnr_digits_push();
        }
        try {
            $wrote = flow_fastighet_write_contact((string) $contactId, ['owners' => $owners]);
        } catch (Throwable) {
            $wrote = false;
        } finally {
            if (flow_contacts_sole()) {
                flow_contacts_sole_pnr_digits_pop();
            }
        }
        if (!$wrote) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => $filled > 0,
                'batch_id' => $batch,
                'error' => 'Ägarfältet kunde inte skrivas. Inget mer skrevs.',
                'rows' => $publicRows,
                'skipped' => $skipped,
            ]);
        }
        $filled++;
        flow_contacts_sole_cache_forget((string) $contactId);
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => false,
        'written' => $filled > 0,
        'batch_id' => $batch,
        'rows' => $publicRows,
        'skipped' => $skipped,
        'filled' => $filled,
    ]);
}
