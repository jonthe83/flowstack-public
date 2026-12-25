<?php

declare(strict_types=1);

/**
 * Ägare ur gruppmedlemmar och gruppens ort.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param list<array<string, mixed>> $members
 * @return array{owners:list<array<string,mixed>>,flagged:list<array<string,mixed>>,conflicts:list<array<string,mixed>>,rejected_sources:list<string>}
 */
function flow_kontakt_owners_from_members(array $members, string $addressKey, string $place = 'address'): array
{
    $owners = [];
    $flagged = [];
    $conflicts = [];
    $pending = [];
    $accepted = [];
    $rejected = [];
    $giveChannel = static function (int $i, string $email, string $phone, string $source) use (&$owners, &$conflicts, $addressKey): void {
        if ($email !== '' && $owners[$i]['email'] !== '' && $email !== $owners[$i]['email']) {
            $conflicts[] = ['address_key' => $addressKey, 'kind' => 'extra_email', 'name' => (string) $owners[$i]['name'], 'email' => $email, 'source' => $source];
        } elseif ($email !== '' && $owners[$i]['email'] === '') {
            $owners[$i]['email'] = $email;
        }
        if ($phone !== '' && $owners[$i]['phone'] !== '' && $phone !== $owners[$i]['phone']) {
            $conflicts[] = ['address_key' => $addressKey, 'kind' => 'extra_phone', 'name' => (string) $owners[$i]['name'], 'phone' => $phone, 'source' => $source];
        } elseif ($phone !== '' && $owners[$i]['phone'] === '') {
            $owners[$i]['phone'] = $phone;
        }
    };
    $add = static function (string $name, string $pnr, string $email, string $phone, string $source) use (&$owners, &$flagged, &$conflicts, &$pending, &$accepted, &$rejected, $addressKey, $place, $giveChannel): void {
        $name = trim($name);
        if (flow_kontakt_platform_name($name) || flow_kontakt_nonperson_name($name)) {
            $name = '';
        }
        if (flow_kontakt_address_blocked($email)) {
            $email = '';
        }
        if (flow_kontakt_phone_blocked($phone)) {
            $phone = '';
        }
        if ($name === '' && $email === '' && $phone === '') {
            return;
        }
        if ($name === '') {
            $pending[] = ['email' => $email, 'phone' => $phone, 'source' => $source];
            $accepted[$source] = true;
            return;
        }
        foreach ($owners as $i => $owner) {
            $ownerPnr = (string) $owner['pnr'];
            $bothPnr = $pnr !== '' && $ownerPnr !== '';
            if ($bothPnr && flow_kontakt_pnr_digits($pnr) !== flow_kontakt_pnr_digits($ownerPnr)) {
                continue;
            }
            $samePnr = $bothPnr && flow_kontakt_pnr_digits($pnr) === flow_kontakt_pnr_digits($ownerPnr);
            $sameName = (string) $owner['name'] !== '' && flow_kontakt_names_same($name, (string) $owner['name']);
            $sameFirst = ($place === 'address' || $place === 'channel')
                && (string) $owner['name'] !== ''
                && flow_kontakt_firstname_only_same($name, (string) $owner['name']);
            if (!$samePnr && !$sameName && !$sameFirst) {
                continue;
            }
            if (flow_kontakt_name_longer($name, (string) $owner['name'])) {
                $owners[$i]['name'] = $name;
            }
            if ($ownerPnr === '' && $pnr !== '') {
                $owners[$i]['pnr'] = $pnr;
            }
            $giveChannel($i, $email, $phone, $source);
            $accepted[$source] = true;
            return;
        }
        if ($place === 'channel') {
            foreach ($owners as $owner) {
                if (!flow_kontakt_names_channel_compatible($name, (string) $owner['name'])) {
                    $conflicts[] = ['address_key' => $addressKey, 'kind' => 'surname_split', 'name' => $name, 'source' => $source];
                    $rejected[$source] = true;
                    return;
                }
            }
        }
        if (count($owners) >= 2) {
            $flagged[] = ['name' => $name, 'source' => $source, 'reason' => 'max två ägare'];
            $conflicts[] = ['address_key' => $addressKey, 'kind' => 'extra_owner', 'name' => $name, 'source' => $source];
            $accepted[$source] = true;
            return;
        }
        $owners[] = ['name' => $name, 'pnr' => $pnr, 'email' => $email, 'phone' => $phone, 'source' => $source];
        $accepted[$source] = true;
    };
    foreach ($members as $member) {
        $source = (string) $member['kind'] . ':' . (string) $member['id'];
        $add((string) $member['name'], (string) ($member['pnr'] ?? ''), (string) $member['email'], (string) $member['phone'], $source);
        foreach ((array) ($member['extra_owners'] ?? []) as $extra) {
            if (!is_array($extra)) {
                continue;
            }
            $add((string) ($extra['name'] ?? ''), (string) ($extra['pnr'] ?? ''), '', '', $source);
        }
    }
    if (count($owners) === 1) {
        foreach ($pending as $channel) {
            $giveChannel(0, (string) $channel['email'], (string) $channel['phone'], (string) $channel['source']);
        }
    }
    $owners = array_values(array_filter($owners, static fn(array $owner): bool => trim((string) ($owner['name'] ?? '')) !== ''));
    $contactAt = 0;
    foreach ($owners as $i => $owner) {
        if ($owner['email'] !== '' || $owner['phone'] !== '') {
            $contactAt = $i;
            break;
        }
    }
    $stored = [];
    foreach ($owners as $i => $owner) {
        $isContact = $i === $contactAt;
        $stored[] = [
            'name' => (string) $owner['name'],
            'personnummer' => (string) $owner['pnr'],
            'contact' => $isContact,
            'email' => (string) $owner['email'],
            'phone' => (string) $owner['phone'],
        ];
        if (!$isContact && ((string) $owner['email'] !== '' || (string) $owner['phone'] !== '')) {
            $conflicts[] = [
                'address_key' => $addressKey,
                'kind' => 'owner_channel',
                'name' => (string) $owner['name'],
                'email' => (string) $owner['email'],
                'phone' => (string) $owner['phone'],
                'source' => (string) $owner['source'],
            ];
        }
    }
    $rejectedSources = [];
    foreach ($rejected as $source => $_) {
        if (!isset($accepted[$source])) {
            $rejectedSources[] = (string) $source;
        }
    }
    return ['owners' => $stored, 'flagged' => $flagged, 'conflicts' => $conflicts, 'rejected_sources' => $rejectedSources];
}

/** @param list<array<string, mixed>> $members */
function flow_kontakt_members_city(array $members): string
{
    foreach ($members as $member) {
        $city = flow_kontakt_city_name((string) ($member['city'] ?? ''));
        if ($city !== '') {
            return $city;
        }
    }
    return '';
}
