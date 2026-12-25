<?php

declare(strict_types=1);

/**
 * Före-bild, differens, ägarfält och klockor för ångring.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_contacts_sole_snapshot(): ?array
{
    $found = null;
    foreach (flow_contacts_sole_undo_all() as $row) {
        if ((string) ($row['kind'] ?? '') !== 'snapshot' || (int) ($row['undone'] ?? 0) === 1) {
            continue;
        }
        $found = $row;
    }
    if (!is_array($found)) {
        return null;
    }
    $data = json_decode((string) ($found['before_json'] ?? ''), true);

    return is_array($data) ? $data : null;
}

function flow_contacts_sole_snapshot_address_text(string $address): string
{
    $address = trim($address);
    if ($address === '') {
        return '';
    }
    $stripped = preg_replace('/\d{6,8}-?\d{4}/', '', $address);
    $address = trim(preg_replace('/\s+/u', ' ', is_string($stripped) ? $stripped : '') ?? '');

    return $address;
}

/**
 * Adress för en order som fanns i ögonblicksbilden. Bara gata.
 */
function flow_contacts_sole_snapshot_order_address(?FlowStore $store, int $id, array $snap): string
{
    $address = '';
    if ($store instanceof FlowStore && function_exists('flow_get_reminder')) {
        $reminder = flow_get_reminder($store, $id);
        if (is_array($reminder)) {
            if (function_exists('flow_ordrar_vunnen_source')) {
                $source = flow_ordrar_vunnen_source($reminder);
                $address = trim((string) ($source['address'] ?? ''));
            }
            if ($address === '') {
                $address = trim((string) ($reminder['address'] ?? ''));
            }
        }
    }
    if ($address === '') {
        $links = is_array($snap['links']['orders'] ?? null) ? $snap['links']['orders'] : [];
        $cid = trim((string) ($links[(string) $id] ?? ''));
        if ($cid !== '' && function_exists('flow_kontakt_get')) {
            $contact = flow_kontakt_get($cid);
            if (is_array($contact)) {
                $address = trim((string) ($contact['street'] ?? $contact['gata'] ?? ''));
                if ($address === '') {
                    $address = trim((string) ($contact['address'] ?? ''));
                }
            }
        }
    }

    return flow_contacts_sole_snapshot_address_text($address);
}

/**
 * kontakter.sole_snapshot_diff. Bara läsning.
 * Order-id som finns i ögonblicksbilden (ångerloggen) men inte bland ordrarna nu.
 * Adress och ordrar_deleted (at, hs, booking_id). Inget personnummer.
 *
 * @return array<string, mixed>
 */
function flow_contacts_sole_snapshot_diff(?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    $snap = flow_contacts_sole_snapshot();
    $live = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['reminder_id'] ?? 0);
            if ($id > 0) {
                $live[$id] = true;
            }
        }
    }
    $deletedDoc = function_exists('flow_ordrar_deleted_doc') ? flow_ordrar_deleted_doc() : ['ids' => []];
    $deletedIds = is_array($deletedDoc['ids'] ?? null) ? $deletedDoc['ids'] : [];
    $orders = [];
    $seen = [];
    $snapIds = is_array($snap) && is_array($snap['ids']['orders'] ?? null) ? $snap['ids']['orders'] : [];
    foreach ($snapIds as $rawId) {
        $id = (int) $rawId;
        if ($id <= 0 || isset($seen[$id]) || isset($live[$id])) {
            continue;
        }
        $seen[$id] = true;
        $entry = $deletedIds[(string) $id] ?? null;
        $tomb = null;
        if (is_array($entry)) {
            $hs = [];
            foreach (is_array($entry['hs'] ?? null) ? $entry['hs'] : [] as $one) {
                $hsId = trim((string) $one);
                if ($hsId !== '') {
                    $hs[] = $hsId;
                }
            }
            $tomb = [
                'at' => trim((string) ($entry['at'] ?? '')),
                'hs' => $hs,
                'booking_id' => (int) ($entry['booking_id'] ?? 0),
            ];
        }
        $orders[] = [
            'id' => $id,
            'address' => flow_contacts_sole_snapshot_order_address($store instanceof FlowStore ? $store : null, $id, is_array($snap) ? $snap : []),
            'ordrar_deleted' => $tomb,
        ];
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'action' => 'kontakter.sole_snapshot_diff',
        'read_only' => true,
        'dry' => true,
        'written' => false,
        'snapshot' => is_array($snap),
        'orders' => $orders,
        'count' => count($orders),
    ]);
}

function flow_contacts_sole_latest_batch(): string
{
    $batch = '';
    foreach (flow_contacts_sole_undo_all() as $row) {
        if ((int) ($row['undone'] ?? 0) === 1 || (string) ($row['kind'] ?? '') !== 'snapshot') {
            continue;
        }
        $batch = (string) ($row['batch_id'] ?? '');
    }

    return $batch;
}

function flow_contacts_sole_undo_mark(string $batch): void
{
    $pdo = flow_contacts_sole_undo_pdo();
    if ($pdo instanceof PDO) {
        $pdo->prepare('UPDATE contacts_sole_undo SET undone = 1 WHERE tenant_id = ? AND batch_id = ?')->execute([flow_tenant_param(), $batch]);
    }
}

/**
 * Återställda ägare får personnumret från den nuvarande ägare vars
 * normaliserade nummer har samma HMAC. Annars från exakt en namnträff.
 * Ett tomt värde skriver inte över ett som finns, utom när före-bilden har pnr_clear.
 * pnr_hmac skrivs inte tillbaka.
 *
 * @param list<array<string, mixed>> $restored
 * @param list<array<string, mixed>> $current
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_undo_owners_keep_pnr(array $restored, array $current): array
{
    $sole = flow_contacts_sole();
    $keep = static function (string $raw) use ($sole): string {
        return $sole ? flow_contacts_sole_pnr_store_value($raw) : flow_contacts_sole_pnr_text($raw);
    };
    $byName = [];
    foreach ($current as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $key = flow_contacts_sole_name_key((string) ($owner['name'] ?? $owner['namn'] ?? ''));
        if ($key === '') {
            continue;
        }
        $byName[$key][] = $owner;
    }
    $out = [];
    foreach ($restored as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $hmac = trim((string) ($owner['pnr_hmac'] ?? ''));
        unset($owner['pnr_hmac']);
        if (!empty($owner['pnr_clear'])) {
            unset($owner['pnr_clear'], $owner['personnummer']);
            $out[] = $owner;
            continue;
        }
        $have = $keep((string) ($owner['personnummer'] ?? ''));
        $live = '';
        if ($sole && $hmac !== '') {
            foreach ($current as $cand) {
                if (!is_array($cand)) {
                    continue;
                }
                $candPnr = $keep((string) ($cand['personnummer'] ?? ''));
                if (flow_contacts_sole_pnr_hmac_matches($candPnr, $hmac)) {
                    $live = $candPnr;
                    break;
                }
            }
        }
        if ($live === '') {
            $key = flow_contacts_sole_name_key((string) ($owner['name'] ?? $owner['namn'] ?? ''));
            $matches = ($key !== '' && isset($byName[$key])) ? $byName[$key] : [];
            if (count($matches) === 1) {
                $live = $keep((string) ($matches[0]['personnummer'] ?? ''));
            }
        }
        if ($live !== '') {
            $owner['personnummer'] = $live;
        } elseif ($have !== '') {
            $owner['personnummer'] = $have;
        } else {
            unset($owner['personnummer']);
        }
        $out[] = $owner;
    }

    return $out;
}

/**
 * Kontaktens eget personnummer. HMAC mot nuvarande nummer först, annars
 * före-bildens värde när det finns. Tomt skrivs inte. null lämnar fältet orört.
 *
 * @param list<array<string, mixed>> $currentOwners
 */
function flow_contacts_sole_undo_pnr_restore(string $hmac, string $have, array $currentOwners, ?string $liveTop): ?string
{
    $sole = flow_contacts_sole();
    $keep = static function (string $raw) use ($sole): string {
        return $sole ? flow_contacts_sole_pnr_store_value($raw) : flow_contacts_sole_pnr_text($raw);
    };
    $hmac = trim($hmac);
    if ($sole && $hmac !== '') {
        $cands = [];
        if ($liveTop !== null) {
            $cands[] = $liveTop;
        }
        foreach ($currentOwners as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $cands[] = (string) ($owner['personnummer'] ?? '');
        }
        foreach ($cands as $cand) {
            $stored = $keep($cand);
            if (flow_contacts_sole_pnr_hmac_matches($stored, $hmac)) {
                return $stored;
            }
        }
    }
    $snapshot = $keep($have);
    if ($snapshot !== '') {
        return $snapshot;
    }

    return null;
}

/** Antal påminnelser, ordrar och bokningar som pekar på kontakten. */
function flow_contacts_sole_contact_ref_count(FlowStore $store, string $contactId): int
{
    $contactId = trim($contactId);
    if ($contactId === '') {
        return 0;
    }
    $n = 0;
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === $contactId) {
            $n++;
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === $contactId) {
                $n++;
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row) && flow_contacts_sole_cid($row['contact_id'] ?? null) === $contactId) {
            $n++;
        }
    }

    return $n;
}

/**
 * Återställer ägare från ångerloggens före-bild. Tomt personnummer skrivs tomt.
 * Ett nummer som fanns kvar och har samma HMAC behålls. Numret skrivs inte i svaret.
 *
 * @param list<array<string, mixed>> $beforeOwners
 * @param list<array<string, mixed>> $currentOwners
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_undo_owner_fields(array $beforeOwners, array $currentOwners): array
{
    $out = [];
    foreach ($beforeOwners as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $hmac = trim((string) ($owner['pnr_hmac'] ?? ''));
        unset($owner['pnr_hmac']);
        $live = '';
        $current = $currentOwners[$i] ?? null;
        if ($hmac !== '' && is_array($current)) {
            $cand = (string) ($current['personnummer'] ?? '');
            if (flow_contacts_sole_pnr_hmac_matches($cand, $hmac)) {
                $live = $cand;
            }
        }
        $owner['personnummer'] = $live;
        $out[] = $owner;
    }

    return $out;
}

/** Sätter updated_at till det värde som gällde före en ångrad batch. */
function flow_contacts_sole_set_updated_at(string $contactId, string $updatedAt): void
{
    $contactId = trim($contactId);
    if ($contactId === '' || !function_exists('flow_kontakter_mutate')) {
        return;
    }
    flow_kontakter_mutate(static function (array &$contacts) use ($contactId, $updatedAt): void {
        if (!isset($contacts[$contactId]) || !is_array($contacts[$contactId])) {
            return;
        }
        $contacts[$contactId]['id'] = $contactId;
        $contacts[$contactId]['updated_at'] = $updatedAt;
    });
}

/**
 * Lägger tillbaka det äldsta sparade updated_at per kontakt i batchen.
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_contacts_sole_undo_restore_clocks(array $rows): void
{
    $best = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $kind = (string) ($row['kind'] ?? '');
        if (!in_array($kind, ['paint', 'owner', 'property'], true)) {
            continue;
        }
        $before = json_decode((string) ($row['before_json'] ?? ''), true);
        if (!is_array($before) || !array_key_exists('updated_at', $before)) {
            continue;
        }
        $id = $kind === 'paint'
            ? trim((string) ($before['contact_id'] ?? ''))
            : trim((string) ($row['entity_id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $seq = (int) ($row['seq'] ?? 0);
        if (!isset($best[$id]) || $seq < $best[$id]['seq']) {
            $best[$id] = ['seq' => $seq, 'at' => trim((string) $before['updated_at'])];
        }
    }
    foreach ($best as $id => $item) {
        flow_contacts_sole_set_updated_at((string) $id, (string) $item['at']);
    }
}
