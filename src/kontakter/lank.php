<?php

declare(strict_types=1);

/**
 * Länkning av kontakter.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakter_link(array $input, ?FlowStore $store = null, ?array $groupOverride = null): array
{
    $skipLog = function_exists('flow_kontakt_merge_skip_guard') ? flow_kontakt_merge_skip_guard(flow_kontakt_dry($input)) : null;
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.'];
    }
    $run = static function () use ($input, $store, $groupOverride): array {
        return flow_kontakter_link_inner($input, $store, $groupOverride);
    };
    if (function_exists('flow_kontakt_quiet_call')) {
        $result = flow_kontakt_quiet_call($run);
        return is_array($result) ? $result : ['ok' => false, 'error' => 'Ingen lagring.'];
    }
    return $run();
}

/**
 * @param array<string, mixed> $input
 * @param list<array<string, mixed>>|null $groupOverride
 * @return array<string, mixed>
 */
function flow_kontakter_link_inner(array $input, FlowStore $store, ?array $groupOverride = null): array
{
    $dry = flow_kontakt_dry($input);
    $skipConflicts = flow_kontakt_skip_conflicts($input);
    $onlyKinds = flow_kontakt_only_kinds($input);
    $collected = flow_kontakt_collect_sources($store);
    $sourceCount = 0;
    foreach ($collected as $collectedItem) {
        if (is_array($collectedItem)) {
            $sourceCount++;
        }
    }
    $prepared = flow_kontakt_prepare_sources($collected);
    $skipped = (int) $prepared['skipped'];
    $skippedInternal = (int) ($prepared['skipped_internal'] ?? 0);
    $skippedNonperson = (int) ($prepared['skipped_nonperson'] ?? 0);
    $skippedSharedPhone = (int) ($prepared['skipped_shared_phone'] ?? 0);
    $skippedSharedEmail = (int) ($prepared['skipped_shared_email'] ?? 0);
    $unlinked = [];
    foreach ((array) ($prepared['unlinked'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $unlinked[] = [
            'kind' => (string) ($row['kind'] ?? ''),
            'id' => (string) ($row['id'] ?? ''),
            'reason' => (string) ($row['reason'] ?? 'tom'),
        ];
    }
    $groups = is_array($groupOverride)
        ? $groupOverride
        : flow_kontakt_expand_channel_splits(flow_kontakt_group_sources(flow_kontakt_enrich_missing_postal($prepared['items'])));
    $existing = flow_kontakter_load();
    $priorIds = [];
    foreach ($existing as $priorId => $priorRow) {
        if (is_array($priorRow)) {
            $priorIds[(string) $priorId] = true;
        }
    }
    $skippedInternalSources = [];
    foreach ((array) ($prepared['skipped_internal_sources'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $skippedInternalSources[] = [
            'kind' => (string) ($row['kind'] ?? ''),
            'id' => (string) ($row['id'] ?? ''),
            'name' => trim((string) ($row['name'] ?? '')),
        ];
    }
    $report = [];
    $conflicts = [];
    $created = 0;
    $linked = ['reminders' => 0, 'orders' => 0, 'bookings' => 0];
    $ovrigtBefore = [];
    foreach ($existing as $priorId => $priorRow) {
        if (is_array($priorRow)) {
            $ovrigtBefore[(string) $priorId] = flow_kontakt_ovrigt($priorRow);
        }
    }
    $nonpersonKeys = [];
    $unplacedRows = [];
    $placed = [];
    $backupFile = null;
    if (!$dry) {
        $backupFile = flow_kontakter_backup_snapshot($store);
        if ($backupFile === '') {
            return ['ok' => false, 'error' => 'Kunde inte spara säkerhetskopia.', 'dry' => false];
        }
    }
    foreach ($groups as $group) {
        $members = $group['members'];
        if ($members === []) {
            continue;
        }
        $streetKey = '';
        $postal = '';
        $street = '';
        $city = '';
        $fastighet = '';
        foreach ($members as $member) {
            if ($streetKey === '' && (string) $member['street_key'] !== '') {
                $streetKey = (string) $member['street_key'];
                $street = (string) $member['street'];
            }
            if ($postal === '' && (string) $member['postal'] !== '') {
                $postal = (string) $member['postal'];
            }
            if ($city === '' && (string) $member['city'] !== '') {
                $city = (string) $member['city'];
            }
            if ($fastighet === '' && (string) $member['fastighet'] !== '') {
                $fastighet = (string) $member['fastighet'];
            }
        }
        if (!empty($group['postal_invalid'])) {
            $streetKey = '';
        }
        $built = flow_kontakt_owners_from_members($members, (string) $group['key'], flow_kontakt_group_place((string) $group['key']));
        $namedOwners = [];
        foreach ($built['owners'] as $owner) {
            if (trim((string) ($owner['name'] ?? '')) !== '') {
                $namedOwners[] = $owner;
            }
        }
        if ($namedOwners === []) {
            $skippedNonperson += count($members);
            foreach ($members as $member) {
                if (is_array($member)) {
                    $nonpersonKeys[flow_kontakt_member_key($member)] = true;
                }
            }
            continue;
        }
        $hasNamedContact = false;
        foreach ($namedOwners as $owner) {
            if (!empty($owner['contact'])) {
                $hasNamedContact = true;
                break;
            }
        }
        if (!$hasNamedContact) {
            $namedOwners[0]['contact'] = true;
        }
        $kind = 'person';
        $company = flow_kontakt_company_label($members);
        if ($company !== '') {
            $email = '';
            $phone = '';
            $pnr = '';
            foreach ($namedOwners as $owner) {
                if ($email === '' && (string) ($owner['email'] ?? '') !== '') {
                    $email = (string) $owner['email'];
                }
                if ($phone === '' && (string) ($owner['phone'] ?? '') !== '') {
                    $phone = (string) $owner['phone'];
                }
                if ($pnr === '' && flow_kontakt_company_name((string) ($owner['name'] ?? ''))) {
                    $pnr = (string) ($owner['personnummer'] ?? '');
                }
            }
            foreach ($members as $member) {
                if ($email === '') {
                    $email = (string) ($member['email'] ?? '');
                }
                if ($phone === '') {
                    $phone = (string) ($member['phone'] ?? '');
                }
            }
            $namedOwners = [[
                'name' => $company,
                'personnummer' => $pnr,
                'contact' => true,
                'email' => $email,
                'phone' => $phone,
            ]];
            $kind = 'company';
        }
        $built['owners'] = $namedOwners;
        $groupConflicts = array_merge($group['conflicts'], $built['conflicts']);
        $matchName = '';
        foreach ($built['owners'] as $owner) {
            if ($matchName === '' || !empty($owner['contact'])) {
                $matchName = (string) ($owner['name'] ?? '');
            }
        }
        $pinned = [];
        foreach ($members as $member) {
            $have = trim((string) ($member['contact_id'] ?? ''));
            if ($have !== '' && isset($existing[$have]) && is_array($existing[$have])) {
                $pinned[$have] = true;
            }
        }
        $contactId = null;
        $action = 'create';
        if (count($pinned) === 1) {
            $contactId = (string) array_key_first($pinned);
            $action = 'reuse';
        } elseif (count($pinned) > 1) {
            $action = 'conflict';
            foreach (array_keys($pinned) as $pinnedId) {
                $groupConflicts[] = [
                    'address_key' => (string) $group['key'],
                    'kind' => 'already_linked',
                    'name' => $matchName,
                    'source' => (string) $pinnedId,
                ];
            }
        } else {
            $contactId = flow_kontakt_find(
                $existing,
                $streetKey,
                $postal,
                flow_kontakt_group_email($members),
                flow_kontakt_group_phone($members),
                empty($group['postal_invalid']),
                $matchName,
                $city
            );
            if ($contactId === null) {
                $bareHits = flow_kontakt_bare_name_hits(
                    $existing,
                    $priorIds,
                    $matchName,
                    $streetKey,
                    flow_kontakt_group_email($members),
                    flow_kontakt_group_phone($members)
                );
                if (count($bareHits) === 1) {
                    $contactId = $bareHits[0];
                } elseif (count($bareHits) > 1) {
                    $action = 'conflict';
                }
            }
            if ($action !== 'conflict') {
                $action = $contactId !== null ? 'reuse' : 'create';
            }
        }
        $ids = ['reminders' => [], 'orders' => [], 'orders_skipped_closed' => [], 'bookings' => [], 'inbox_contacts' => []];
        foreach ($members as $member) {
            $bucket = match ((string) $member['kind']) {
                'reminder' => 'reminders',
                'order' => !empty($member['closed']) ? 'orders_skipped_closed' : 'orders',
                'booking' => 'bookings',
                'inbox' => 'inbox_contacts',
                default => '',
            };
            if ($bucket === '') {
                continue;
            }
            $ids[$bucket][] = (string) $member['id'];
            if ((string) $member['contact_id'] !== '' && $contactId !== null && (string) $member['contact_id'] !== $contactId) {
                $groupConflicts[] = [
                    'address_key' => (string) $group['key'],
                    'kind' => 'already_linked',
                    'name' => (string) $member['name'],
                    'source' => $member['kind'] . ':' . $member['id'],
                ];
            }
        }
        $noteLines = [];
        $conflictKinds = [];
        foreach ($groupConflicts as $conflictRow) {
            if (is_array($conflictRow)) {
                $conflictKinds[(string) ($conflictRow['kind'] ?? '')] = true;
            }
        }
        $keepChannels = flow_kontakt_kind_selected($onlyKinds, 'owner_channel');
        if (isset($conflictKinds['unplaced'])) {
            foreach ($members as $member) {
                if (!is_array($member)) {
                    continue;
                }
                $unplacedRows[] = [
                    'kind' => (string) ($member['kind'] ?? ''),
                    'id' => (string) ($member['id'] ?? ''),
                    'reason' => 'unplaced',
                ];
            }
            $action = 'held';
            $contactId = null;
        } elseif (isset($conflictKinds['ambiguous_channel']) && flow_kontakt_kind_selected($onlyKinds, 'ambiguous_channel')) {
            $matchKeys = [];
            foreach ($groupConflicts as $conflictRow) {
                if (!is_array($conflictRow) || (string) ($conflictRow['kind'] ?? '') !== 'ambiguous_channel') {
                    continue;
                }
                foreach ((array) ($conflictRow['matches'] ?? []) as $matchKey) {
                    $matchKey = (string) $matchKey;
                    if ($matchKey !== '') {
                        $matchKeys[$matchKey] = true;
                    }
                }
            }
            $picked = flow_kontakt_pick_newest_placed($placed, array_keys($matchKeys));
            if (is_array($picked) && (string) ($picked['contact_id'] ?? '') !== '') {
                $contactId = (string) $picked['contact_id'];
                $action = 'reuse';
                foreach (array_keys($matchKeys) as $matchKey) {
                    if ($matchKey === (string) ($picked['key'] ?? '')) {
                        continue;
                    }
                    $line = flow_kontakt_other_place_line($placed[$matchKey] ?? [], $picked);
                    if ($line !== '') {
                        $noteLines[] = $line;
                    }
                }
            } elseif ($skipConflicts) {
                $action = 'held';
                $contactId = null;
            }
        }
        if ($action === 'create') {
            $sameTown = flow_kontakt_find_same_town($existing, $streetKey, $city);
            if ($sameTown !== null) {
                $contactId = $sameTown;
                $action = 'reuse';
            }
        }
        if ($action === 'create' && flow_kontakt_fold_text(flow_kontakt_city_name($city)) === '') {
            // Utan postnummer räcker inte samma telefon. E-post på gatan får fortfarande träffa.
            $channelPhone = !empty($group['needs_postnr']) ? '' : flow_kontakt_group_phone($members);
            $channelHit = flow_kontakt_find_same_street_channel(
                $existing,
                $streetKey,
                flow_kontakt_group_email($members),
                $channelPhone,
                $postal,
                $street
            );
            if ($channelHit !== null) {
                $contactId = $channelHit;
                $action = 'reuse';
            }
        }
        if (flow_kontakt_kind_selected($onlyKinds, 'extra_email') || flow_kontakt_kind_selected($onlyKinds, 'extra_phone')) {
            foreach ($groupConflicts as $conflictRow) {
                if (!is_array($conflictRow)) {
                    continue;
                }
                $conflictKind = (string) ($conflictRow['kind'] ?? '');
                if ($conflictKind === 'extra_email' && flow_kontakt_kind_selected($onlyKinds, 'extra_email')) {
                    $extraEmail = trim((string) ($conflictRow['email'] ?? ''));
                    if ($extraEmail !== '') {
                        $noteLines[] = 'E-post: ' . $extraEmail;
                    }
                }
                if ($conflictKind === 'extra_phone' && flow_kontakt_kind_selected($onlyKinds, 'extra_phone')) {
                    $extraPhone = trim((string) ($conflictRow['phone'] ?? ''));
                    if ($extraPhone !== '') {
                        $noteLines[] = 'Tel: ' . $extraPhone;
                    }
                }
            }
        }
        if (!$dry && $action === 'create') {
            $contactOwner = null;
            $otherOwner = null;
            foreach ($built['owners'] as $owner) {
                if ($contactOwner === null && !empty($owner['contact'])) {
                    $contactOwner = $owner;
                    continue;
                }
                if ($otherOwner === null) {
                    $otherOwner = $owner;
                }
            }
            if ($contactOwner === null) {
                $contactOwner = $built['owners'][0] ?? ['name' => '', 'personnummer' => '', 'email' => '', 'phone' => ''];
            }
            $row = flow_kontakt_blank([
                'name' => (string) ($contactOwner['name'] ?? ''),
                'email' => (string) ($contactOwner['email'] ?? ''),
                'phone' => (string) ($contactOwner['phone'] ?? ''),
                'personnummer' => (string) ($contactOwner['personnummer'] ?? ''),
                'street' => $street,
                'street_key' => $streetKey,
                'postal_code' => $postal,
                'city' => $city,
                'fastighetsbeteckning' => $fastighet,
                'kind' => $kind,
                'source' => 'link',
            ]);
            if ($kind !== 'company' && is_array($otherOwner)) {
                $row['owners'][] = [
                    'name' => (string) ($otherOwner['name'] ?? ''),
                    'personnummer' => (string) ($otherOwner['personnummer'] ?? ''),
                    'contact' => false,
                    'email' => $keepChannels ? (string) ($otherOwner['email'] ?? '') : '',
                    'phone' => $keepChannels ? (string) ($otherOwner['phone'] ?? '') : '',
                ];
            }
            $contactId = (string) $row['id'];
            flow_kontakter_mutate_ids([(string) $row['id']], function (array &$contacts) use ($row): void {
                $contacts[(string) $row['id']] = $row;
            });
            $existing[$contactId] = $row;
            $created++;
        } elseif (!$dry && $contactId !== null && isset($existing[$contactId]) && is_array($existing[$contactId])) {
            $filled = flow_kontakt_fill_blanks($existing[$contactId], [
                'street' => $street,
                'street_key' => $streetKey,
                'postal_code' => $postal,
                'city' => $city,
                'fastighetsbeteckning' => $fastighet,
            ]);
            if ($filled !== $existing[$contactId]) {
                $existing[$contactId] = $filled;
                flow_kontakter_mutate_ids([$contactId], function (array &$contacts) use ($contactId, $filled): void {
                    if (isset($contacts[$contactId]) && is_array($contacts[$contactId])) {
                        $contacts[$contactId] = flow_kontakt_fill_blanks($contacts[$contactId], $filled);
                    }
                });
            }
        }
        if (!$dry && $action !== 'held' && $contactId !== null && isset($existing[$contactId]) && is_array($existing[$contactId])) {
            $row = $existing[$contactId];
            $changed = false;
            if ($keepChannels) {
                $nextOwners = flow_kontakt_keep_owner_channels($row, $built['owners']);
                if ($nextOwners !== $row) {
                    $row = $nextOwners;
                    $changed = true;
                }
            }
            foreach (array_values(array_unique($noteLines)) as $line) {
                $line = trim((string) $line);
                $before = flow_kontakt_ovrigt($row);
                if ($line === '' || ($before !== '' && str_contains($before, $line))) {
                    continue;
                }
                $row['ovrigt'] = function_exists('flow_kontakt_append_ovrigt')
                    ? flow_kontakt_append_ovrigt($before, $line)
                    : ($before === '' ? $line : $before . "\n" . $line);
                $changed = true;
            }
            if ($changed) {
                $existing[$contactId] = $row;
                flow_kontakt_patch_saved($contactId, $row);
            }
        }
        $inboxOnly = $members !== [];
        foreach ($members as $member) {
            if (!is_array($member) || (string) ($member['kind'] ?? '') !== 'inbox') {
                $inboxOnly = false;
                break;
            }
        }
        if (!$dry && $action !== 'held' && $contactId !== null) {
            foreach ($members as $member) {
                if ((string) $member['contact_id'] !== '') {
                    continue;
                }
                $mid = (int) $member['id'];
                if ($member['kind'] === 'reminder' && flow_kontakt_stamp_reminder($store, $mid, $contactId)) {
                    $linked['reminders']++;
                } elseif ($member['kind'] === 'order' && empty($member['closed']) && flow_kontakt_stamp_order($mid, $contactId)) {
                    $linked['orders']++;
                } elseif ($member['kind'] === 'booking' && flow_kontakt_stamp_booking($store, $mid, $contactId)) {
                    $linked['bookings']++;
                } elseif ($inboxOnly && $member['kind'] === 'inbox') {
                    flow_kontakt_stamp_inbox((string) $member['id'], $contactId);
                }
            }
        }
        $newest = 0;
        foreach ($members as $member) {
            if (is_array($member)) {
                $newest = max($newest, flow_kontakt_member_time($member));
            }
        }
        $placed[(string) $group['key']] = [
            'contact_id' => $action === 'held' ? '' : (string) ($contactId ?? ''),
            'newest' => $newest,
            'street' => $street,
            'postal' => $postal,
            'city' => $city,
            'email' => flow_kontakt_group_email($members),
            'phone' => flow_kontakt_group_phone($members),
        ];
        foreach ($groupConflicts as $conflict) {
            if (!is_array($conflict)) {
                continue;
            }
            if ((string) ($conflict['kind'] ?? '') === 'unplaced') {
                $conflicts[] = [
                    'address_key' => (string) ($conflict['address_key'] ?? $group['key']),
                    'kind' => 'unplaced',
                    'source' => (string) ($conflict['source'] ?? ''),
                ];
                continue;
            }
            $conflicts[] = $conflict;
        }
        $report[] = [
            'address_key' => (string) $group['key'],
            'street' => $street,
            'postal_code' => $postal,
            'city' => $city,
            'fastighetsbeteckning' => $fastighet,
            'contact_id' => $contactId,
            'action' => $action,
            'kind' => $kind,
            'owners' => array_map(static function (array $owner): array {
                return [
                    'name' => (string) ($owner['name'] ?? ''),
                    'contact' => !empty($owner['contact']),
                    'email' => (string) ($owner['email'] ?? ''),
                    'phone' => (string) ($owner['phone'] ?? ''),
                    'personnummer_finns' => trim((string) ($owner['personnummer'] ?? '')) !== '',
                ];
            }, $built['owners']),
            'flagged' => $built['flagged'],
            'reminders' => $ids['reminders'],
            'orders' => $ids['orders'],
            'orders_skipped_closed' => $ids['orders_skipped_closed'],
            'bookings' => $ids['bookings'],
            'inbox_contacts' => $ids['inbox_contacts'],
            'needs_postnr' => !empty($group['needs_postnr']),
        ];
    }
    $hits = [];
    foreach ($report as $group) {
        foreach (['reminders' => 'reminder', 'orders' => 'order', 'orders_skipped_closed' => 'order', 'bookings' => 'booking', 'inbox_contacts' => 'inbox'] as $bucket => $kind) {
            foreach ((array) ($group[$bucket] ?? []) as $id) {
                $hits[$kind . ':' . (string) $id] = ($hits[$kind . ':' . (string) $id] ?? 0) + 1;
            }
        }
    }
    $linkedSources = 0;
    foreach ((array) ($prepared['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = flow_kontakt_member_key($item);
        if (($hits[$key] ?? 0) >= 1) {
            $linkedSources++;
            continue;
        }
        if (isset($nonpersonKeys[$key])) {
            continue;
        }
        $unlinked[] = [
            'kind' => (string) ($item['kind'] ?? ''),
            'id' => (string) ($item['id'] ?? ''),
            'reason' => 'osorterad',
        ];
    }
    $balanceOk = $sourceCount === $linkedSources + $skipped + $skippedInternal + $skippedNonperson + count($unlinked);
    $unplaced = [];
    $seenUnplaced = [];
    foreach ($unplacedRows as $row) {
        $key = (string) ($row['kind'] ?? '') . ':' . (string) ($row['id'] ?? '');
        if (isset($seenUnplaced[$key])) {
            continue;
        }
        $seenUnplaced[$key] = true;
        $unplaced[] = [
            'kind' => (string) ($row['kind'] ?? ''),
            'id' => (string) ($row['id'] ?? ''),
            'reason' => 'unplaced',
        ];
    }
    if (!$dry && function_exists('flow_kontakt_dedupe_fold')) {
        // Hopslagningen är beslutad. Taket i flow_kontakter_decided_remove gäller
        // i stället för den allmänna spärren; över taket tas ingenting bort.
        $folded = flow_kontakter_decided_remove(static function (array &$contacts) use ($store): array {
            return flow_kontakt_dedupe_fold($contacts, $store);
        }, 'kontakter.dedupe');
        if (is_array($folded) && $folded !== []) {
            flow_kontakt_dedupe_finish($folded, $store);
        }
    }
    $createdNet = 0;
    $ovrigtLines = 0;
    $ovrigtContacts = 0;
    if (!$dry) {
        foreach (flow_kontakter_load() as $afterId => $afterRow) {
            if (!is_array($afterRow)) {
                continue;
            }
            $afterId = (string) $afterId;
            if (!isset($priorIds[$afterId])) {
                $createdNet++;
            }
            $addedLines = flow_kontakt_ovrigt_added_lines($ovrigtBefore[$afterId] ?? '', flow_kontakt_ovrigt($afterRow));
            if ($addedLines > 0) {
                $ovrigtLines += $addedLines;
                $ovrigtContacts++;
            }
        }
    }
    return flow_kontakt_strip_secrets([
        'ok' => true,
        'dry' => $dry,
        'sources' => $sourceCount,
        'linked_sources' => $linkedSources,
        'skipped' => $skipped,
        'skipped_internal' => $skippedInternal,
        'skipped_internal_sources' => $skippedInternalSources,
        'skipped_nonperson' => $skippedNonperson,
        'skipped_shared_phone' => $skippedSharedPhone,
        'skipped_shared_email' => $skippedSharedEmail,
        'unlinked' => $unlinked,
        'unplaced' => $unplaced,
        'backup_file' => $backupFile,
        'balance_ok' => $balanceOk,
        'groups' => flow_kontakt_fold_link_report_groups($report),
        'conflicts' => $conflicts,
        'company' => flow_kontakter_company_review($store),
        'created' => $dry ? 0 : $created,
        'created_net' => $dry ? 0 : $createdNet,
        'ovrigt_lines' => $dry ? 0 : $ovrigtLines,
        'ovrigt_contacts' => $dry ? 0 : $ovrigtContacts,
        'linked' => $dry ? ['reminders' => 0, 'orders' => 0, 'bookings' => 0] : $linked,
    ]);
}
