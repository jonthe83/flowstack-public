<?php

declare(strict_types=1);

/**
 * Källor per grupp.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param list<array<string, mixed>> $items
 * @return list<array{key:string,members:list<array<string,mixed>>,conflicts:list<array<string,mixed>>,needs_postnr:bool}>
 */
function flow_kontakt_group_sources(array $items): array
{
    $byStreet = [];
    $loose = [];
    foreach ($items as $item) {
        if ((string) $item['street_key'] !== '') {
            $byStreet[(string) $item['street_key']][] = $item;
        } else {
            $loose[] = $item;
        }
    }
    $groups = [];
    $openGroup = static function (string $key, array $members, bool $needsPostnr) use (&$groups): void {
        $groups[$key] = [
            'key' => $key,
            'members' => $members,
            'conflicts' => [],
            'needs_postnr' => $needsPostnr,
            'city' => flow_kontakt_members_city($members),
        ];
    };
    foreach ($byStreet as $streetKey => $members) {
        $withPostal = [];
        $noPostal = [];
        foreach ($members as $member) {
            if (!empty($member['postal_invalid'])) {
                $key = $streetKey . '|ogiltigt:' . (string) $member['kind'] . ':' . (string) $member['id'];
                $openGroup($key, [$member], true);
                $groups[$key]['postal_invalid'] = true;
                continue;
            }
            if ((string) ($member['postal'] ?? '') !== '') {
                $withPostal[] = $member;
            } else {
                $noPostal[] = $member;
            }
        }
        foreach ($withPostal as $member) {
            $key = $streetKey . '|' . (string) $member['postal'];
            if (!isset($groups[$key])) {
                $openGroup($key, [], false);
            }
            $groups[$key]['members'][] = $member;
            $city = flow_kontakt_city_name((string) ($member['city'] ?? ''));
            if ($city !== '' && (string) ($groups[$key]['city'] ?? '') === '') {
                $groups[$key]['city'] = $city;
            }
        }
        $cityBuckets = [];
        foreach ($noPostal as $member) {
            $cityFold = flow_kontakt_fold_text(flow_kontakt_city_name((string) ($member['city'] ?? '')));
            $cityBuckets[$cityFold][] = $member;
        }
        foreach ($cityBuckets as $cityFold => $bucket) {
            $placed = false;
            if ($cityFold === '') {
                foreach ($bucket as $member) {
                    $key = $streetKey . '|saknar:' . (string) ($member['kind'] ?? '') . ':' . (string) ($member['id'] ?? '');
                    if (!isset($groups[$key])) {
                        $openGroup($key, [$member], true);
                    }
                }
                continue;
            }
            $hits = [];
            foreach ($groups as $key => $group) {
                if (!str_starts_with((string) $key, $streetKey . '|') || !empty($group['needs_postnr'])) {
                    continue;
                }
                $groupCity = flow_kontakt_fold_text(flow_kontakt_city_name((string) ($group['city'] ?? '')));
                if ($groupCity === '' || $groupCity !== $cityFold) {
                    continue;
                }
                $hits[] = (string) $key;
            }
            if (count($hits) === 1) {
                $key = $hits[0];
                $groups[$key]['members'] = array_merge($groups[$key]['members'], $bucket);
                if ((string) ($groups[$key]['city'] ?? '') === '') {
                    $groups[$key]['city'] = flow_kontakt_members_city($bucket);
                }
                $placed = true;
            }
            if ($placed) {
                continue;
            }
            $key = $streetKey . '|' . ($cityFold !== '' ? 'ort:' . $cityFold : '');
            if (isset($groups[$key])) {
                $groups[$key]['members'] = array_merge($groups[$key]['members'], $bucket);
                $groups[$key]['needs_postnr'] = true;
                continue;
            }
            $openGroup($key, $bucket, true);
        }
    }
    foreach ($loose as $item) {
        $matched = [];
        foreach ($groups as $key => $group) {
            $addressGroup = flow_kontakt_group_has_address($group);
            foreach ($group['members'] as $member) {
                $emailHit = $item['email'] !== ''
                    && !flow_kontakt_address_blocked((string) $item['email'])
                    && !flow_kontakt_address_blocked((string) $member['email'])
                    && $item['email'] === $member['email'];
                $phoneHit = $item['phone'] !== ''
                    && !flow_kontakt_phone_blocked((string) $item['phone'])
                    && !flow_kontakt_phone_blocked((string) $member['phone'])
                    && $item['phone'] === $member['phone'];
                if (!$emailHit && !$phoneHit) {
                    continue;
                }
                // Efternamnsregeln gäller bara en grupp som enbart hålls ihop av e-post eller telefon.
                if ($addressGroup || flow_kontakt_records_channel_compatible($item, $member)) {
                    $matched[$key] = true;
                    break;
                }
            }
        }
        if (count($matched) === 1) {
            $key = (string) array_key_first($matched);
            $groups[$key]['members'][] = $item;
            continue;
        }
        if (count($matched) > 1) {
            $channel = (string) $item['email'];
            if ($channel === '' || flow_kontakt_address_blocked($channel)) {
                $channel = (string) $item['phone'];
                if (flow_kontakt_phone_blocked($channel)) {
                    $channel = '';
                }
            }
            $itemKey = 'loose:' . ($channel !== '' ? $channel : (string) $item['kind'] . ':' . (string) $item['id']);
            $groups[$itemKey] = [
                'key' => $itemKey,
                'members' => [$item],
                'conflicts' => [[
                    'address_key' => $itemKey,
                    'kind' => 'ambiguous_channel',
                    'name' => (string) $item['name'],
                    'source' => $item['kind'] . ':' . $item['id'],
                    'channel' => $channel,
                    'matches' => array_keys($matched),
                ]],
                'needs_postnr' => false,
            ];
            continue;
        }
        $emailKey = (string) $item['email'];
        if (flow_kontakt_address_blocked($emailKey)) {
            $emailKey = '';
        }
        $phoneKey = (string) $item['phone'];
        if (flow_kontakt_phone_blocked($phoneKey)) {
            $phoneKey = '';
        }
        $itemKey = $emailKey !== '' ? 'email:' . $emailKey : ($phoneKey !== '' ? 'phone:' . $phoneKey : 'name:' . flow_kontakt_fold_text((string) $item['name']) . ':' . $item['kind'] . ':' . $item['id']);
        if (!isset($groups[$itemKey])) {
            $groups[$itemKey] = ['key' => $itemKey, 'members' => [], 'conflicts' => [], 'needs_postnr' => false];
        }
        $groups[$itemKey]['members'][] = $item;
    }
    $split = [];
    foreach ($groups as $group) {
        $key = (string) ($group['key'] ?? '');
        if (!str_starts_with($key, 'email:') && !str_starts_with($key, 'phone:')) {
            $split[] = $group;
            continue;
        }
        $parts = flow_kontakt_split_channel_members((array) ($group['members'] ?? []));
        if (count($parts) <= 1) {
            $split[] = $group;
            continue;
        }
        foreach ($parts as $i => $members) {
            $partKey = $key;
            if ($i > 0) {
                $first = $members[0] ?? [];
                $partKey = 'loose:' . (string) ($first['kind'] ?? 'post') . ':' . (string) ($first['id'] ?? $i);
            }
            $split[] = [
                'key' => $partKey,
                'members' => $members,
                'conflicts' => $group['conflicts'] ?? [],
                'needs_postnr' => !empty($group['needs_postnr']),
                'city' => flow_kontakt_members_city($members),
            ];
        }
    }
    $seen = [];
    foreach ($split as $group) {
        foreach ((array) ($group['members'] ?? []) as $member) {
            if (!is_array($member)) {
                continue;
            }
            $seen[(string) ($member['kind'] ?? '') . ':' . (string) ($member['id'] ?? '')] = true;
        }
    }
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = (string) ($item['kind'] ?? '') . ':' . (string) ($item['id'] ?? '');
        if (isset($seen[$id])) {
            continue;
        }
        $key = 'loose:' . $id;
        $split[] = [
            'key' => $key,
            'members' => [$item],
            'conflicts' => [[
                'address_key' => $key,
                'kind' => 'unplaced',
                'name' => (string) ($item['name'] ?? ''),
                'source' => $id,
            ]],
            'needs_postnr' => false,
            'city' => flow_kontakt_members_city([$item]),
        ];
        $seen[$id] = true;
    }
    return $split;
}

/** En grupp med gatunyckel är en adress, även om en lös källa senare hänger på via e-post eller telefon. */
function flow_kontakt_group_has_address(array $group): bool
{
    foreach ((array) ($group['members'] ?? []) as $member) {
        if (is_array($member) && (string) ($member['street_key'] ?? '') !== '') {
            return true;
        }
    }
    $key = (string) ($group['key'] ?? '');
    return $key !== ''
        && !str_starts_with($key, 'email:')
        && !str_starts_with($key, 'phone:')
        && !str_starts_with($key, 'name:')
        && !str_starts_with($key, 'loose:');
}
