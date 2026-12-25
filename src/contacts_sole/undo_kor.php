<?php

declare(strict_types=1);

/**
 * Själva ångerkörningen.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_undo(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $batch = trim((string) ($input['batch_id'] ?? ''));
    if ($batch === '') {
        $batch = flow_contacts_sole_latest_batch();
    }
    $rows = [];
    foreach (flow_contacts_sole_undo_all() as $row) {
        if ((string) ($row['batch_id'] ?? '') === $batch && (int) ($row['undone'] ?? 0) === 0) {
            $rows[] = $row;
        }
    }
    $propertyOnly = $rows !== [];
    $gapOnly = $rows !== [];
    foreach ($rows as $row) {
        $undoKind = (string) ($row['kind'] ?? '');
        if ($undoKind !== 'property') {
            $propertyOnly = false;
        }
        if ($undoKind !== 'gap') {
            $gapOnly = false;
        }
    }
    if (!$dry && !$propertyOnly && !$gapOnly) {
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
    if ($batch === '' || $rows === []) {
        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => $dry,
            'written' => false,
            'batch_id' => $batch,
            'error' => 'Ingen körning att ångra.',
        ]);
    }
    usort($rows, static fn(array $a, array $b): int => (int) ($b['seq'] ?? 0) <=> (int) ($a['seq'] ?? 0));
    $links = 0;
    $contacts = 0;
    $properties = 0;
    $owners = 0;
    $snapshots = 0;
    $paints = 0;
    foreach ($rows as $row) {
        $kind = (string) ($row['kind'] ?? '');
        if ($kind === 'link') {
            $links++;
        } elseif ($kind === 'contact') {
            $contacts++;
        } elseif ($kind === 'property') {
            $properties++;
        } elseif ($kind === 'owner') {
            $owners++;
        } elseif ($kind === 'snapshot') {
            $snapshots++;
        } elseif ($kind === 'paint') {
            $paints++;
        } elseif ($kind === 'gap') {
            $contacts++;
        }
    }
    if ($dry) {
        return flow_contacts_sole_public([
            'ok' => true,
            'dry' => true,
            'written' => false,
            'batch_id' => $batch,
            'links' => $links,
            'contacts' => $contacts,
            'properties' => $properties,
            'owners' => $owners,
            'snapshots' => $snapshots,
            'paints' => $paints,
        ]);
    }
    $links = 0;
    $contacts = 0;
    $properties = 0;
    $owners = 0;
    $snapshots = 0;
    $paints = 0;
    $linkFailed = false;
    $keptReferenced = [];
    foreach ($rows as $row) {
        $kind = (string) ($row['kind'] ?? '');
        if ($kind === 'snapshot') {
            $snapshots++;
            continue;
        }
        if ($kind === 'paint') {
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $contactId = is_array($before) ? trim((string) ($before['contact_id'] ?? '')) : '';
            $slots = is_array($before) && is_array($before['slots'] ?? null) ? $before['slots'] : [];
            $clean = [];
            foreach ($slots as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $clean[$key] = $value;
                }
            }
            if ($contactId !== '' && flow_contacts_sole_paint_apply($contactId, $clean)) {
                $paints++;
            }
            continue;
        }
        if ($kind === 'owner') {
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $contactId = trim((string) ($row['entity_id'] ?? ''));
            if ($contactId === '' || !is_array($before) || !is_array($before['owners'] ?? null) || !function_exists('flow_fastighet_write_contact')) {
                continue;
            }
            $live = function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
            $currentOwners = [];
            if (is_array($live)) {
                foreach (is_array($live['owners'] ?? null) ? $live['owners'] : [] as $liveOwner) {
                    if (is_array($liveOwner)) {
                        $currentOwners[] = $liveOwner;
                    }
                }
            }
            $sliceOwners = flow_contacts_sole_undo_owner_fields(
                array_values(array_filter($before['owners'], 'is_array')),
                $currentOwners
            );
            if (flow_contacts_sole()) {
                flow_contacts_sole_pnr_digits_push();
            }
            try {
                $wroteOwner = flow_fastighet_write_contact($contactId, ['owners' => $sliceOwners]);
            } finally {
                if (flow_contacts_sole()) {
                    flow_contacts_sole_pnr_digits_pop();
                }
            }
            if ($wroteOwner) {
                $owners++;
            }
            continue;
        }
        if ($kind === 'property') {
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $contactId = trim((string) ($row['entity_id'] ?? ''));
            if ($contactId === '' || !is_array($before) || !function_exists('flow_fastighet_write_contact')) {
                continue;
            }
            $slice = ['id' => $contactId];
            $live = function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
            $currentOwners = [];
            if (is_array($live)) {
                foreach (is_array($live['owners'] ?? null) ? $live['owners'] : [] as $liveOwner) {
                    if (is_array($liveOwner)) {
                        $currentOwners[] = $liveOwner;
                    }
                }
            }
            if (array_key_exists('fastighetsbeteckning', $before)) {
                $slice['fastighetsbeteckning'] = (string) $before['fastighetsbeteckning'];
            }
            if (array_key_exists('owners', $before) && is_array($before['owners'])) {
                $slice['owners'] = flow_contacts_sole_undo_owners_keep_pnr(
                    array_values(array_filter($before['owners'], 'is_array')),
                    $currentOwners
                );
            }
            $rootHmac = trim((string) ($before['pnr_hmac'] ?? ''));
            if (array_key_exists('personnummer', $before) || $rootHmac !== '') {
                $restoredTop = flow_contacts_sole_undo_pnr_restore(
                    $rootHmac,
                    array_key_exists('personnummer', $before) ? (string) $before['personnummer'] : '',
                    $currentOwners,
                    is_array($live) && array_key_exists('personnummer', $live) ? (string) $live['personnummer'] : null
                );
                if ($restoredTop !== null) {
                    $slice['personnummer'] = $restoredTop;
                }
            }
            if (flow_contacts_sole()) {
                flow_contacts_sole_pnr_digits_push();
            }
            try {
                $wroteProperty = flow_fastighet_write_contact($contactId, $slice);
            } finally {
                if (flow_contacts_sole()) {
                    flow_contacts_sole_pnr_digits_pop();
                }
            }
            if ($wroteProperty) {
                $properties++;
            }
            continue;
        }
        if ($kind === 'gap') {
            if (function_exists('flow_contacts_gap_restore') && flow_contacts_gap_restore($row)) {
                $contacts++;
            }
            continue;
        }
        if ($kind === 'prune_orphan' && function_exists('flow_kontakter_mutate')) {
            $contactId = (string) ($row['entity_id'] ?? '');
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $live = $contactId !== '' && function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
            // Mjukt raderad: arkivraden läggs tillbaka hel (personnumret följer med). Äldre batchar utan arkiv använder kopian.
            if ($contactId !== '' && !is_array($live) && function_exists('flow_kontakter_restore_deleted') && flow_kontakter_restore_deleted($contactId)) {
                $contacts++;
                continue;
            }
            if ($contactId !== '' && is_array($before) && !is_array($live)) {
                $before['id'] = $contactId;
                flow_kontakter_mutate(static function (array &$all) use ($contactId, $before): bool {
                    if (isset($all[$contactId])) {
                        return false;
                    }
                    $all[$contactId] = $before;

                    return true;
                }, true);
                $contacts++;
            }
            continue;
        }
        if ($kind === 'link') {
            $after = json_decode((string) ($row['after_json'] ?? ''), true);
            $before = json_decode((string) ($row['before_json'] ?? ''), true);
            $expect = is_array($after) ? flow_contacts_sole_cid($after['contact_id'] ?? null) : '';
            $back = is_array($before) ? flow_contacts_sole_cid($before['contact_id'] ?? null) : '';
            $id = (int) ($row['entity_id'] ?? 0);
            if ($expect !== '' && flow_contacts_sole_stamp($store, (string) ($row['entity'] ?? ''), $id, $back, $expect)) {
                $links++;
            } elseif ($expect !== '') {
                $linkFailed = true;
            }
            continue;
        }
        if ($kind !== 'contact' || !function_exists('flow_kontakter_mutate')) {
            continue;
        }
        $contactId = (string) ($row['entity_id'] ?? '');
        if ($contactId === '') {
            continue;
        }
        $refs = flow_contacts_sole_contact_ref_count($store, $contactId);
        if ($refs > 0 || $linkFailed) {
            $keptReferenced[] = $contactId;
            continue;
        }
        // En kontakt som körningen skapade ska bort även i ett litet register.
        // Spärren för massradering skulle annars lämna den kvar.
        flow_kontakter_mutate(static function (array &$all) use ($contactId): bool {
            unset($all[$contactId]);

            return true;
        }, true);
        $contacts++;
    }
    flow_contacts_sole_undo_restore_clocks($rows);
    flow_contacts_sole_undo_mark($batch);
    if (function_exists('flow_reminder_contacts_bump')) {
        flow_reminder_contacts_bump();
    }
    if (function_exists('flow_purchase_cache_forget')) {
        flow_purchase_cache_forget();
    }
    flow_contacts_sole_cache_forget(null);

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => false,
        'written' => true,
        'batch_id' => $batch,
        'links' => $links,
        'contacts' => $contacts,
        'properties' => $properties,
        'owners' => $owners,
        'snapshots' => $snapshots,
        'paints' => $paints,
        'kept_referenced' => $keptReferenced,
    ]);
}
