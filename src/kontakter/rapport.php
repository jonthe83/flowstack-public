<?php

declare(strict_types=1);

/**
 * Rapporter över ägarnamn, samma personer och grupper.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Hook kontakter.link. dry=1 är standard och skriver inget.
 * dry=0 skapar kontakter och sätter contact_id. Källposternas egna fält, stängda ordrar och bokningstider rörs inte.
 * En grupp som bara består av inkorgskontakter får contact_id på inkorgskontakten, så nästa torrkörning inte föreslår create.
 * created är antalet skapade rader före den tysta dubblettstädningen. created_net är raderna som finns kvar.
 * skip_conflicts=1 håller unplaced och olösta ambiguous_channel. Körningen är tyst mot Fortnox, SMS, mejl och offert.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
/** Första och sista namnet. Mellannamn ingår inte. */
function flow_kontakt_name_first_last_same(string $a, string $b): bool
{
    $left = flow_kontakt_name_tokens($a);
    $right = flow_kontakt_name_tokens($b);
    if (count($left) < 2 || count($right) < 2) {
        return false;
    }

    return $left[0] === $right[0] && $left[count($left) - 1] === $right[count($right) - 1];
}

/** @param array<string, mixed> $group @return list<string> */
function flow_kontakt_report_owner_names(array $group): array
{
    $names = [];
    foreach ((array) ($group['owners'] ?? []) as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name !== '') {
            $names[] = $name;
        }
    }

    return $names;
}

/** @param array<string, mixed> $left @param array<string, mixed> $right */
function flow_kontakt_report_same_people(array $left, array $right): bool
{
    $a = flow_kontakt_report_owner_names($left);
    $b = flow_kontakt_report_owner_names($right);
    if ($a === [] || $b === []) {
        return false;
    }
    $covers = static function (array $need, array $have): bool {
        foreach ($need as $name) {
            $hit = false;
            foreach ($have as $other) {
                if (flow_kontakt_name_first_last_same($name, $other)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return false;
            }
        }

        return true;
    };

    return $covers($a, $b) && $covers($b, $a);
}

/**
 * Samma kontakt, eller samma person på samma gata, när exakt en grupp saknar fastighet.
 * Två olika fastigheter lämnas. Länkarna slås ihop.
 *
 * @param array<string, mixed> $left
 * @param array<string, mixed> $right
 */
function flow_kontakt_report_groups_same(array $left, array $right): bool
{
    $fastA = trim((string) ($left['fastighetsbeteckning'] ?? ''));
    $fastB = trim((string) ($right['fastighetsbeteckning'] ?? ''));
    if ($fastA !== '' && $fastB !== '' && strcasecmp($fastA, $fastB) !== 0) {
        return false;
    }
    if ($fastA === '' && $fastB === '') {
        return false;
    }
    $idA = trim((string) ($left['contact_id'] ?? ''));
    $idB = trim((string) ($right['contact_id'] ?? ''));
    if ($idA !== '' && $idA === $idB) {
        return true;
    }
    if (!flow_kontakt_report_same_people($left, $right)) {
        return false;
    }
    $streetA = flow_kontakt_street_key((string) ($left['street'] ?? ''));
    $streetB = flow_kontakt_street_key((string) ($right['street'] ?? ''));
    if ($streetA === '' || $streetB === '' || !flow_kontakt_street_keys_equal($streetA, $streetB)) {
        return false;
    }

    return true;
}

/**
 * @param list<array<string, mixed>> $groups
 * @return array<string, mixed>
 */
function flow_kontakt_report_merge_groups(array $groups): array
{
    $base = $groups[0];
    foreach (array_slice($groups, 1) as $group) {
        $fast = trim((string) ($group['fastighetsbeteckning'] ?? ''));
        $baseFast = trim((string) ($base['fastighetsbeteckning'] ?? ''));
        if ($baseFast === '' && $fast !== '') {
            $base['fastighetsbeteckning'] = $fast;
            foreach (['street', 'postal_code', 'city', 'address_key'] as $key) {
                $value = trim((string) ($group[$key] ?? ''));
                if ($value !== '') {
                    $base[$key] = $value;
                }
            }
        }
        $id = trim((string) ($group['contact_id'] ?? ''));
        if (trim((string) ($base['contact_id'] ?? '')) === '' && $id !== '') {
            $base['contact_id'] = $id;
            $base['action'] = (string) ($group['action'] ?? 'reuse');
        }
        foreach (['reminders', 'orders', 'orders_skipped_closed', 'bookings', 'inbox_contacts'] as $key) {
            $have = [];
            foreach (array_merge((array) ($base[$key] ?? []), (array) ($group[$key] ?? [])) as $memberId) {
                $memberId = (string) $memberId;
                if ($memberId !== '' && !in_array($memberId, $have, true)) {
                    $have[] = $memberId;
                }
            }
            $base[$key] = $have;
        }
        $owners = [];
        foreach (array_merge((array) ($base['owners'] ?? []), (array) ($group['owners'] ?? [])) as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $name = trim((string) ($owner['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $placed = false;
            foreach ($owners as $i => $have) {
                if (!flow_kontakt_name_first_last_same($name, (string) ($have['name'] ?? ''))) {
                    continue;
                }
                if (flow_kontakt_name_longer($name, (string) ($have['name'] ?? ''))) {
                    $owners[$i]['name'] = $name;
                }
                if (empty($owners[$i]['personnummer_finns']) && !empty($owner['personnummer_finns'])) {
                    $owners[$i]['personnummer_finns'] = true;
                }
                $placed = true;
                break;
            }
            if (!$placed && count($owners) < 2) {
                $owners[] = $owner;
            }
        }
        if ($owners !== []) {
            $base['owners'] = $owners;
        }
    }
    if (trim((string) ($base['contact_id'] ?? '')) !== '' && (string) ($base['action'] ?? '') === 'create') {
        $base['action'] = 'reuse';
    }
    if (trim((string) ($base['postal_code'] ?? '')) !== '') {
        $base['needs_postnr'] = false;
    }

    return $base;
}

/**
 * link_report visar samma kontakt en gång. Källornas id följer med.
 *
 * @param list<array<string, mixed>> $groups
 * @return list<array<string, mixed>>
 */
function flow_kontakt_fold_link_report_groups(array $groups): array
{
    $items = [];
    foreach ($groups as $group) {
        if (is_array($group)) {
            $items[] = $group;
        }
    }
    $count = count($items);
    if ($count < 2) {
        return $items;
    }
    $parent = range(0, $count - 1);
    $find = static function (int $index) use (&$parent, &$find): int {
        if ($parent[$index] !== $index) {
            $parent[$index] = $find($parent[$index]);
        }

        return $parent[$index];
    };
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            if (flow_kontakt_report_groups_same($items[$i], $items[$j])) {
                $parent[$find($j)] = $find($i);
            }
        }
    }
    $buckets = [];
    for ($i = 0; $i < $count; $i++) {
        $buckets[$find($i)][] = $items[$i];
    }
    $out = [];
    foreach ($buckets as $bucket) {
        $out[] = flow_kontakt_report_merge_groups($bucket);
    }

    return $out;
}
