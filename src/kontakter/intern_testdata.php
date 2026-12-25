<?php

declare(strict_types=1);

/**
 * Spärrade telefoner, delade kanaler, interna platser, personal och användbara källor.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Standardlista. Config `kontakter.blocked_phones` lägger till fler, den här ligger kvar. */
function flow_kontakt_default_blocked_phones(): array
{
    return ['+46700000003'];
}

/** Bolagets och personalens nummer, normaliserade till E.164. De är aldrig en kontaktnyckel. */
function flow_kontakt_own_phones(): array
{
    $nums = [];
    $add = static function (string $raw) use (&$nums): void {
        $norm = flow_kontakt_phone($raw);
        if ($norm !== '') {
            $nums[$norm] = true;
        }
    };
    foreach (flow_kontakt_default_blocked_phones() as $phone) {
        $add($phone);
    }
    foreach ((array) flow_kontakt_ext('kontakt_own_phones', []) as $own) {
        $add((string) $own);
    }
    if (function_exists('flow_suresms_config')) {
        $sms = flow_suresms_config();
        foreach (['from', 'from_branch', 'sender', 'phone', 'telefon'] as $key) {
            if (isset($sms[$key]) && is_string($sms[$key])) {
                $add($sms[$key]);
            }
        }
    }
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $kontakter = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
    $listedPhones = $kontakter['blocked_phones'] ?? null;
    if (is_array($listedPhones)) {
        foreach ($listedPhones as $row) {
            if (is_string($row)) {
                $add($row);
            }
        }
    }
    foreach (['sms', 'suresms', 'settings'] as $section) {
        $block = $cfg[$section] ?? null;
        if (!is_array($block)) {
            continue;
        }
        foreach (['from', 'from_branch', 'sender', 'phone', 'telefon', 'mobil'] as $key) {
            if (isset($block[$key]) && is_string($block[$key])) {
                $add($block[$key]);
            }
        }
    }
    foreach (['people', 'staff', 'users'] as $section) {
        $rows = $cfg[$section] ?? null;
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['phone', 'telefon', 'mobile', 'mobil'] as $key) {
                if (isset($row[$key]) && is_string($row[$key])) {
                    $add($row[$key]);
                }
            }
        }
    }
    return array_keys($nums);
}

function flow_kontakt_phone_blocked(string $phone): bool
{
    $phone = flow_kontakt_phone($phone);
    if ($phone === '') {
        return false;
    }
    return in_array($phone, flow_kontakt_own_phones(), true);
}

/** @param array<string, mixed> $item @return list<string> */
function flow_kontakt_record_names(array $item): array
{
    $names = [];
    $push = static function (string $name) use (&$names): void {
        $name = trim($name);
        if ($name !== '') {
            $names[] = $name;
        }
    };
    $push((string) ($item['name'] ?? ''));
    foreach ((array) ($item['extra_owners'] ?? []) as $extra) {
        if (is_array($extra)) {
            $push((string) ($extra['name'] ?? ''));
        }
    }
    return $names;
}

/**
 * Antal olika personer enligt namnregeln. Samma person i flera stavningar räknas en gång.
 *
 * @param list<string> $names
 */
function flow_kontakt_distinct_people(array $names): int
{
    $reps = [];
    foreach ($names as $name) {
        $name = trim($name);
        if ($name === '' || flow_kontakt_name_tokens($name) === []) {
            continue;
        }
        $joined = false;
        foreach ($reps as $i => $rep) {
            if (flow_kontakt_names_same($name, $rep)) {
                if (flow_kontakt_name_longer($name, $rep)) {
                    $reps[$i] = $name;
                }
                $joined = true;
                break;
            }
        }
        if (!$joined) {
            $reps[] = $name;
        }
    }
    return count($reps);
}

/**
 * E-post eller telefon på fler än två personer som inte är samma enligt namnregeln
 * är en delad kanal. Den används inte som nyckel.
 *
 * @param list<array<string, mixed>> $items
 * @return array{phones:list<string>,emails:list<string>}
 */
function flow_kontakt_shared_channels(array $items): array
{
    $own = array_fill_keys(flow_kontakt_own_phones(), true);
    $phones = [];
    $emails = [];
    foreach ($items as $item) {
        $names = flow_kontakt_record_names($item);
        if ($names === []) {
            continue;
        }
        $phone = flow_kontakt_phone((string) ($item['phone'] ?? ''));
        if ($phone !== '' && !isset($own[$phone])) {
            foreach ($names as $name) {
                $phones[$phone][] = $name;
            }
        }
        $email = flow_kontakt_email((string) ($item['email'] ?? ''));
        if ($email !== '' && !flow_kontakt_address_blocked($email)) {
            foreach ($names as $name) {
                $emails[$email][] = $name;
            }
        }
    }
    $outPhones = [];
    foreach ($phones as $phone => $names) {
        if (flow_kontakt_distinct_people($names) > 2) {
            $outPhones[] = (string) $phone;
        }
    }
    $outEmails = [];
    foreach ($emails as $email => $names) {
        if (flow_kontakt_distinct_people($names) > 2) {
            $outEmails[] = (string) $email;
        }
    }
    return ['phones' => $outPhones, 'emails' => $outEmails];
}

/** Kundens egna kontorsadresser (kroken `templates`, kontakt_internal_addresses). Config `kontakter.internal_addresses` lägger till fler. */
function flow_kontakt_default_internal_addresses(): array
{
    return array_values(array_map('strval', (array) flow_kontakt_ext('kontakt_internal_addresses', [])));
}

/** @return list<array{street_key:string,city:string}> */
function flow_kontakt_internal_places(): array
{
    $places = [];
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $blobs = flow_kontakt_default_internal_addresses();
    foreach (['company', 'settings'] as $section) {
        $block = $cfg[$section] ?? null;
        if (!is_array($block)) {
            continue;
        }
        foreach (['address', 'adress', 'street', 'gata'] as $key) {
            if (isset($block[$key]) && is_string($block[$key]) && trim($block[$key]) !== '') {
                $blobs[] = $block[$key];
            }
        }
    }
    $kontakter = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
    foreach (['address', 'adress', 'office_address', 'company_address'] as $key) {
        if (isset($kontakter[$key]) && is_string($kontakter[$key]) && trim($kontakter[$key]) !== '') {
            $blobs[] = $kontakter[$key];
        }
    }
    $listed = $kontakter['internal_addresses'] ?? null;
    if (is_array($listed)) {
        foreach ($listed as $row) {
            if (is_string($row) && trim($row) !== '') {
                $blobs[] = $row;
            } elseif (is_array($row)) {
                $street = trim((string) ($row['street'] ?? $row['address'] ?? $row['adress'] ?? ''));
                if ($street !== '') {
                    $blobs[] = $street;
                }
            }
        }
    }
    foreach ($blobs as $blob) {
        $parsed = flow_kontakt_parse_address($blob);
        if ($parsed['street_key'] === '') {
            continue;
        }
        $places[] = [
            'street_key' => $parsed['street_key'],
            'city' => flow_kontakt_fold_text($parsed['city']),
        ];
    }
    return $places;
}

function flow_kontakt_is_internal_place(string $streetKey, string $city): bool
{
    if ($streetKey === '') {
        return false;
    }
    $cityFold = flow_kontakt_fold_text(flow_kontakt_city_name($city));
    foreach (flow_kontakt_internal_places() as $place) {
        if (!flow_kontakt_street_keys_equal($place['street_key'], $streetKey)) {
            continue;
        }
        $placeCity = (string) $place['city'];
        if ($placeCity === '' || $cityFold === '' || $placeCity === $cityFold) {
            return true;
        }
    }
    return false;
}

/**
 * Personal från config (users, staff, people).
 * Förnamn och efternamn måste båda stämma. Ett ensamt förnamn räcker bara
 * tillsammans med samma e-post eller telefon som personalen.
 *
 * @return list<array{name:string,email:string,phone:string}>
 */
function flow_kontakt_staff_directory(): array
{
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $out = [];
    foreach (['users', 'staff', 'people'] as $section) {
        $rows = $cfg[$section] ?? null;
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = trim(trim((string) ($row['first_name'] ?? $row['firstname'] ?? '')) . ' ' . trim((string) ($row['last_name'] ?? $row['lastname'] ?? '')));
            }
            $email = flow_kontakt_email((string) ($row['email'] ?? ''));
            $phone = '';
            foreach (['phone', 'telefon', 'mobile', 'mobil'] as $key) {
                if (!isset($row[$key]) || !is_string($row[$key])) {
                    continue;
                }
                $phone = flow_kontakt_phone($row[$key]);
                if ($phone !== '') {
                    break;
                }
            }
            if ($name === '' && $email === '' && $phone === '') {
                continue;
            }
            $out[] = ['name' => $name, 'email' => $email, 'phone' => $phone];
        }
    }
    return $out;
}

/** @param array<string, mixed> $item */
function flow_kontakt_source_is_staff(array $item): bool
{
    $names = [];
    $push = static function (string $name) use (&$names): void {
        $name = trim($name);
        if ($name !== '') {
            $names[] = $name;
        }
    };
    $push((string) ($item['name'] ?? ''));
    $push((string) ($item['customer_name'] ?? ''));
    if ($names === []) {
        return false;
    }
    $email = flow_kontakt_email((string) ($item['email'] ?? ''));
    $phone = flow_kontakt_phone((string) ($item['phone'] ?? ''));
    foreach (flow_kontakt_staff_directory() as $staff) {
        $staffTokens = flow_kontakt_name_tokens((string) $staff['name']);
        $staffFirst = $staffTokens[0] ?? '';
        $staffLast = count($staffTokens) >= 2 ? $staffTokens[count($staffTokens) - 1] : '';
        foreach ($names as $name) {
            $tokens = flow_kontakt_name_tokens($name);
            if ($tokens === [] || $staffFirst === '' || $tokens[0] !== $staffFirst) {
                continue;
            }
            if ($staffLast !== '' && count($tokens) >= 2 && $tokens[count($tokens) - 1] === $staffLast) {
                return true;
            }
            $emailHit = $email !== '' && (string) $staff['email'] !== '' && $email === (string) $staff['email'];
            $phoneHit = $phone !== '' && (string) $staff['phone'] !== '' && $phone === (string) $staff['phone'];
            if ($emailHit || $phoneHit) {
                return true;
            }
        }
    }
    return false;
}

/** Husnummer 999, eller en gata som uppenbart är påhittad. */
function flow_kontakt_address_is_fake(array $item): bool
{
    $street = (string) ($item['street'] ?? '');
    $streetKey = (string) ($item['street_key'] ?? '');
    if ($streetKey === '') {
        $streetKey = flow_kontakt_street_key($street);
    }
    if (preg_match('/\s999[a-z]?$/u', $streetKey) === 1) {
        return true;
    }
    $fold = flow_kontakt_fold_text($street);
    $fold = str_replace([',', ';', '.'], ' ', $fold);
    $fold = trim(preg_replace('/\s+/u', ' ', $fold) ?? $fold);
    if ($fold === '') {
        return false;
    }
    return preg_match('/(?:^|\s)(?:fejk\w*|fake\w*|pahittad\w*|hittepa\w*)(?:\s|$)/u', $fold) === 1;
}

/** «Ladda batterier med …», «Möte», «Utbildning», «Mässa». Ett personnamn lämnas kvar. */
function flow_kontakt_event_name(string $name): bool
{
    $fold = flow_kontakt_fold_text($name);
    $fold = trim(preg_replace('/\s+/u', ' ', $fold) ?? $fold);
    if ($fold === '') {
        return false;
    }
    if (preg_match('/^ladda batterier med\b/u', $fold) === 1) {
        return true;
    }
    return preg_match('/^(?:mote|utbildning|massa)(?:\s|$)/u', $fold) === 1;
}

/** «lagret», «filmning» eller «internt» i ett namn eller en titel. */
function flow_kontakt_text_is_internal(string $text): bool
{
    $fold = flow_kontakt_fold_text($text);
    if ($fold === '') {
        return false;
    }
    foreach (['lagret', 'filmning', 'internt'] as $word) {
        if (str_contains($fold, $word)) {
            return true;
        }
    }
    return false;
}

/** @return list<string> */
function flow_kontakt_internal_job_types(): array
{
    $types = ['internt', 'filmning', 'lager', 'lagret'];
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $kontakter = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
    $listed = $kontakter['internal_job_types'] ?? null;
    if (is_array($listed)) {
        foreach ($listed as $row) {
            if (!is_string($row)) {
                continue;
            }
            $fold = flow_kontakt_fold_text($row);
            if ($fold !== '') {
                $types[] = $fold;
            }
        }
    }
    return array_values(array_unique($types));
}

function flow_kontakt_job_is_internal(string $job): bool
{
    $fold = flow_kontakt_fold_text($job);
    if ($fold === '') {
        return false;
    }
    if (flow_kontakt_text_is_internal($fold)) {
        return true;
    }
    return in_array($fold, flow_kontakt_internal_job_types(), true);
}

/** @param array<string, mixed> $item */
function flow_kontakt_source_internal(array $item): bool
{
    foreach (['name', 'title'] as $field) {
        if (flow_kontakt_text_is_internal((string) ($item[$field] ?? ''))) {
            return true;
        }
    }
    if (flow_kontakt_job_is_internal((string) ($item['job_type'] ?? ''))) {
        return true;
    }
    $streetKey = (string) ($item['street_key'] ?? '');
    if ($streetKey === '') {
        $streetKey = flow_kontakt_street_key((string) ($item['street'] ?? ''));
    }
    return flow_kontakt_is_internal_place($streetKey, (string) ($item['city'] ?? ''));
}

/**
 * Plattform utan kundkanal, kursavsändare, bolag på AB och boxadress hoppas över helt.
 *
 * @param array<string, mixed> $raw
 * @param array<string, mixed> $clean
 */
function flow_kontakt_source_skip_nonperson(array $raw, array $clean): bool
{
    $rawName = trim((string) ($raw['name'] ?? ''));
    if (flow_kontakt_nonperson_name($rawName)) {
        return true;
    }
    foreach ([(string) ($clean['street'] ?? ''), (string) ($raw['street'] ?? '')] as $street) {
        if (flow_kontakt_is_po_box($street)) {
            return true;
        }
    }
    if (flow_kontakt_platform_name($rawName) && (string) ($clean['email'] ?? '') === '' && (string) ($clean['phone'] ?? '') === '') {
        return true;
    }
    return false;
}

/** @param array<string, mixed> $item */
function flow_kontakt_sanitize_source(array $item): array
{
    $item['city'] = flow_kontakt_city_name((string) ($item['city'] ?? ''));
    $email = flow_kontakt_email((string) ($item['email'] ?? ''));
    $item['email'] = flow_kontakt_address_blocked($email) ? '' : $email;
    $item['phone'] = flow_kontakt_phone((string) ($item['phone'] ?? ''));
    $name = trim((string) ($item['name'] ?? ''));
    $item['name'] = (flow_kontakt_platform_name($name) || flow_kontakt_nonperson_name($name)) ? '' : $name;
    $extras = [];
    foreach ((array) ($item['extra_owners'] ?? []) as $extra) {
        if (!is_array($extra)) {
            continue;
        }
        $extraName = trim((string) ($extra['name'] ?? ''));
        if ($extraName === '' || flow_kontakt_platform_name($extraName) || flow_kontakt_nonperson_name($extraName)) {
            continue;
        }
        $extra['name'] = $extraName;
        $extras[] = $extra;
    }
    $item['extra_owners'] = $extras;
    return $item;
}

/** @param array<string, mixed> $item */
function flow_kontakt_source_usable(array $item): bool
{
    return (string) ($item['street_key'] ?? '') !== ''
        || (string) ($item['email'] ?? '') !== ''
        || (string) ($item['phone'] ?? '') !== ''
        || trim((string) ($item['name'] ?? '')) !== '';
}
