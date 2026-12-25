<?php

declare(strict_types=1);

/**
 * Delning av grupper som delar kanal.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * En grupp som bara hålls ihop av e-post eller telefon delas när efternamnen skiljer sig.
 *
 * @param list<array<string, mixed>> $members
 * @return list<list<array<string, mixed>>>
 */
function flow_kontakt_split_channel_members(array $members): array
{
    $buckets = [];
    foreach ($members as $member) {
        if (!is_array($member)) {
            continue;
        }
        $placed = false;
        foreach ($buckets as $i => $bucket) {
            $ok = true;
            foreach ($bucket as $have) {
                if (!flow_kontakt_records_channel_compatible($member, $have)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $buckets[$i][] = $member;
                $placed = true;
                break;
            }
        }
        if (!$placed) {
            $buckets[] = [$member];
        }
    }
    return $buckets;
}

/**
 * En källa som efternamnsregeln stöter bort från en e-post- eller telefon-grupp
 * får en egen grupp. Den får inte försvinna.
 *
 * @param list<array<string, mixed>> $groups
 * @return list<array<string, mixed>>
 */
function flow_kontakt_expand_channel_splits(array $groups): array
{
    $out = [];
    foreach ($groups as $group) {
        if (!is_array($group)) {
            continue;
        }
        $key = (string) ($group['key'] ?? '');
        if (flow_kontakt_group_place($key) !== 'channel') {
            $out[] = $group;
            continue;
        }
        $members = [];
        foreach ((array) ($group['members'] ?? []) as $member) {
            if (is_array($member)) {
                $members[] = $member;
            }
        }
        $built = flow_kontakt_owners_from_members($members, $key, 'channel');
        $rejected = array_fill_keys((array) ($built['rejected_sources'] ?? []), true);
        if ($rejected === []) {
            $out[] = $group;
            continue;
        }
        $stay = [];
        $leave = [];
        foreach ($members as $member) {
            $src = (string) ($member['kind'] ?? '') . ':' . (string) ($member['id'] ?? '');
            if (isset($rejected[$src])) {
                $leave[] = $member;
            } else {
                $stay[] = $member;
            }
        }
        if ($leave === []) {
            $out[] = $group;
            continue;
        }
        if ($stay !== []) {
            $group['members'] = $stay;
            $out[] = $group;
        }
        foreach ($leave as $member) {
            $partKey = 'loose:' . (string) ($member['kind'] ?? 'post') . ':' . (string) ($member['id'] ?? '');
            $source = (string) ($member['kind'] ?? '') . ':' . (string) ($member['id'] ?? '');
            $out[] = [
                'key' => $partKey,
                'members' => [$member],
                'conflicts' => [[
                    'address_key' => $partKey,
                    'kind' => 'surname_split',
                    'name' => (string) ($member['name'] ?? ''),
                    'source' => $source,
                ]],
                'needs_postnr' => false,
                'city' => flow_kontakt_members_city([$member]),
            ];
        }
    }
    return $out;
}

/** @param array<string, mixed> $member */
function flow_kontakt_member_key(array $member): string
{
    return (string) ($member['kind'] ?? '') . ':' . (string) ($member['id'] ?? '');
}
