<?php

declare(strict_types=1);

/**
 * Fyllning av tomma fält och ny ögonblicksbild.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Spärr före skrivning. Ojämna antal stoppar allt.
 * $moves får bara innehålla rader som körningen själv skulle skriva
 * (tom eller trasig contact_id) och som skulle byta en levande kontakt.
 * Giltiga länkar som pekar om hör inte hemma här.
 *
 * @param array<string, int> $before
 * @param array<string, int> $after
 * @param list<array<string, mixed>> $moves
 */
function flow_contacts_sole_fill_empty_guard(array $before, array $after, array $moves): string
{
    foreach (['reminders', 'orders', 'bookings'] as $key) {
        if ((int) ($before[$key] ?? -1) !== (int) ($after[$key] ?? -2)) {
            return 'Antalet rader skulle ändras. Inget skrevs.';
        }
    }
    if ($moves !== []) {
        return 'En befintlig länk skulle flyttas. Inget skrevs.';
    }

    return '';
}

/**
 * Giltiga länkar som skulle peka på en annan kontakt skrivs inte.
 * De rapporteras som move_candidates. moves är bara rader som skulle skrivas
 * och som samtidigt har en levande kontakt som skulle bytas.
 *
 * @param list<array{kind:string,row:array<string,mixed>}> $items
 * @param array<string, mixed> $contacts
 * @param array{email:array<string,string>,phone:array<string,string>} $index
 * @return array{moves:list<array{kind:string,id:int}>,move_candidates:list<array{kind:string,id:int,contact_id:string,resolved:string}>}
 */
function flow_contacts_sole_fill_empty_moves(array $items, array $contacts, array $index): array
{
    $moves = [];
    $candidates = [];
    foreach ($items as $item) {
        $kind = (string) $item['kind'];
        $row = $item['row'];
        $existing = flow_contacts_sole_cid($row['contact_id'] ?? null);
        $recordId = $kind === 'order' ? (int) ($row['reminder_id'] ?? 0) : (int) ($row['id'] ?? 0);
        if ($recordId <= 0) {
            continue;
        }
        $known = $existing !== '' && isset($contacts[$existing]) && is_array($contacts[$existing]);
        $hint = flow_contacts_sole_hint($kind, $row);
        $hint['contact_id'] = '';
        $resolved = flow_contacts_sole_resolve($contacts, $index, $hint);
        if ($known) {
            if ($resolved !== null && $resolved !== $existing) {
                $candidates[] = [
                    'kind' => $kind,
                    'id' => $recordId,
                    'contact_id' => $existing,
                    'resolved' => $resolved,
                ];
            }
            continue;
        }
        if ($existing !== '' && isset($contacts[$existing]) && is_array($contacts[$existing]) && $resolved !== null && $resolved !== $existing) {
            $moves[] = ['kind' => $kind, 'id' => $recordId];
        }
    }

    return ['moves' => $moves, 'move_candidates' => $candidates];
}

/**
 * Fyller bara tom contact_id eller en länk till en kontakt som inte finns.
 * En giltig länk som skulle peka om skrivs inte och stoppar inte körningen.
 * Den listas i move_candidates. Ett ändrat antal rader skriver inget.
 * Kräver inte CONTACTS_SOLE. dry=0 stoppas av flow_contacts_sole_write_error.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_fill_empty(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $dry = flow_contacts_sole_wants_dry($input);
    $skipLog = function_exists('flow_kontakt_merge_skip_guard') ? flow_kontakt_merge_skip_guard($dry) : null;
    if (!$dry) {
        $block = flow_contacts_sole_write_error($store);
        if ($block !== '') {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'error' => $block,
                'counts' => ['before' => flow_contacts_sole_fill_blank(), 'after' => flow_contacts_sole_fill_blank()],
                'rows' => [],
            ]);
        }
    }
    $countsBefore = flow_contacts_sole_counts($store);
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    $index = flow_contacts_sole_index($contacts);
    $items = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $items[] = ['kind' => 'reminder', 'row' => $row];
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $items[] = ['kind' => 'order', 'row' => $row];
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $items[] = ['kind' => 'booking', 'row' => $row];
        }
    }
    $classified = flow_contacts_sole_fill_empty_moves($items, $contacts, $index);
    $moves = $classified['moves'];
    $moveCandidates = $classified['move_candidates'];
    $guard = flow_contacts_sole_fill_empty_guard($countsBefore, $countsBefore, $moves);
    if ($guard !== '') {
        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => $dry,
            'written' => false,
            'error' => $guard,
            'counts' => ['before' => $countsBefore, 'after' => $countsBefore],
            'rows' => [],
            'blocked' => $moves,
            'move_candidates' => $moveCandidates,
        ]);
    }
    $listed = [];
    $batch = '';
    $seq = 1;
    $created = 0;
    $linked = 0;
    foreach ($items as $item) {
        $kind = (string) $item['kind'];
        $row = $item['row'];
        $existing = flow_contacts_sole_cid($row['contact_id'] ?? null);
        $known = $existing !== '' && isset($contacts[$existing]) && is_array($contacts[$existing]);
        if ($known) {
            continue;
        }
        $recordId = $kind === 'order' ? (int) ($row['reminder_id'] ?? 0) : (int) ($row['id'] ?? 0);
        if ($recordId <= 0) {
            continue;
        }
        $hint = flow_contacts_sole_hint($kind, $row);
        $resolved = flow_contacts_sole_resolve($contacts, $index, $hint);
        $action = 'link';
        if ($resolved === null) {
            $action = 'create';
            if ($dry) {
                $phantom = 'dry-' . $kind . '-' . (string) $recordId;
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
                $resolved = $phantom;
            } else {
                if ($batch === '') {
                    $batch = flow_contacts_sole_batch();
                }
                $made = flow_contacts_sole_create($hint);
                if (!is_array($made) || trim((string) ($made['id'] ?? '')) === '') {
                    return flow_contacts_sole_public([
                        'ok' => false,
                        'dry' => false,
                        'written' => $linked > 0,
                        'batch_id' => $batch,
                        'error' => 'En kontakt kunde inte skapas. Inga rader togs bort.',
                        'counts' => ['before' => $countsBefore, 'after' => flow_contacts_sole_counts($store)],
                    'rows' => $listed,
                    'created' => $created,
                    'linked' => $linked,
                    'move_candidates' => $moveCandidates,
                ]);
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
                        'counts' => ['before' => $countsBefore, 'after' => flow_contacts_sole_counts($store)],
                        'rows' => $listed,
                        'created' => $created,
                        'linked' => $linked,
                        'move_candidates' => $moveCandidates,
                    ]);
                }
                $seq++;
            }
            $created++;
        }
        if (!$dry) {
            if ($batch === '') {
                $batch = flow_contacts_sole_batch();
            }
            $wrote = $existing === ''
                ? flow_contacts_sole_write_link($store, $kind, $recordId, $resolved)
                : flow_contacts_sole_stamp($store, $kind, $recordId, $resolved, $existing);
            if (!$wrote) {
                return flow_contacts_sole_public([
                    'ok' => false,
                    'dry' => false,
                    'written' => $linked > 0,
                    'batch_id' => $batch,
                    'error' => 'contact_id kunde inte sättas. Inga rader togs bort.',
                    'counts' => ['before' => $countsBefore, 'after' => flow_contacts_sole_counts($store)],
                    'rows' => $listed,
                    'created' => $created,
                    'linked' => $linked,
                    'move_candidates' => $moveCandidates,
                ]);
            }
            if (!flow_contacts_sole_undo_add($batch, $seq, 'link', $kind, (string) $recordId, ['contact_id' => $existing], ['contact_id' => $resolved])) {
                return flow_contacts_sole_public([
                    'ok' => false,
                    'dry' => false,
                    'written' => true,
                    'batch_id' => $batch,
                    'error' => 'Ångerloggen kunde inte skrivas. Inga rader togs bort.',
                    'counts' => ['before' => $countsBefore, 'after' => flow_contacts_sole_counts($store)],
                    'rows' => $listed,
                    'created' => $created,
                    'linked' => $linked,
                    'move_candidates' => $moveCandidates,
                ]);
            }
            $seq++;
        }
        $listed[] = ['kind' => $kind, 'id' => $recordId, 'action' => $action];
        $linked++;
    }
    $countsAfter = $countsBefore;
    if (!$dry && $batch !== '') {
        if (function_exists('flow_reminder_contacts_bump')) {
            flow_reminder_contacts_bump();
        }
        if (function_exists('flow_purchase_cache_forget')) {
            flow_purchase_cache_forget();
        }
        $countsAfter = flow_contacts_sole_counts($store);
        $late = flow_contacts_sole_fill_empty_guard($countsBefore, $countsAfter, []);
        if ($late !== '') {
            $rolled = flow_contacts_sole_undo(['dry' => 0, 'batch_id' => $batch], $store);
            $countsAfter = flow_contacts_sole_counts($store);
            $kept = [];
            foreach ((array) ($rolled['kept_referenced'] ?? []) as $keptId) {
                $keptId = trim((string) $keptId);
                if ($keptId !== '') {
                    $kept[] = $keptId;
                }
            }

            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'batch_id' => $batch,
                'error' => $late,
                'counts' => ['before' => $countsBefore, 'after' => $countsAfter],
                'rows' => [],
                'created' => 0,
                'linked' => 0,
                'kept_referenced' => $kept,
                'move_candidates' => $moveCandidates,
            ]);
        }
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => $dry,
        'written' => !$dry && $listed !== [],
        'batch_id' => $batch,
        'counts' => ['before' => $countsBefore, 'after' => $countsAfter],
        'rows' => $listed,
        'created' => $created,
        'linked' => $linked,
        'move_candidates' => $moveCandidates,
    ]);
}

/**
 * Ny ögonblicksbild av nuvarande antal, id och länkar. Flyttar inga rader.
 * Ångra markerar raden så verifieringen jämför mot den föregående bilden.
 * Kräver inte CONTACTS_SOLE. dry=0 stoppas av flow_contacts_sole_write_error.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_resnapshot(array $input, ?FlowStore $store = null): array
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
            ]);
        }
    }
    $census = flow_contacts_sole_census($store);
    $counts = is_array($census['counts'] ?? null) ? $census['counts'] : flow_contacts_sole_fill_blank();
    $ids = is_array($census['ids'] ?? null) ? $census['ids'] : ['reminders' => [], 'orders' => [], 'bookings' => []];
    if ($dry) {
        return flow_contacts_sole_public([
            'ok' => true,
            'dry' => true,
            'written' => false,
            'counts' => $counts,
            'ids' => $ids,
        ]);
    }
    $batch = flow_contacts_sole_batch();
    if (!flow_contacts_sole_undo_add($batch, 1, 'snapshot', 'census', $batch, $census, null)) {
        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => false,
            'written' => false,
            'batch_id' => $batch,
            'error' => 'Ångerloggen kunde inte skrivas. Inget skrevs.',
            'counts' => $counts,
        ]);
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => false,
        'written' => true,
        'batch_id' => $batch,
        'counts' => $counts,
        'ids' => $ids,
    ]);
}
