<?php

declare(strict_types=1);

/**
 * Fyllning av tomma fält och ägarfält samt adress från påminnelse.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fyll bara tomma adressfält. Rör inte namn, e-post eller telefon på en träff.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_kontakt_fill_blanks(array $row, array $hint): array
{
    $streetNow = trim((string) ($row['street'] ?? ''));
    $cityNow = trim((string) ($row['city'] ?? ''));
    $postalNow = trim((string) ($row['postal_code'] ?? ''));
    $hintStreet = trim((string) ($hint['street'] ?? ''));
    $hintPostal = trim((string) ($hint['postal_code'] ?? ''));
    $postalForCity = $hintPostal !== '' ? $hintPostal : $postalNow;
    if (function_exists('flow_name_address_prepare_street')) {
        $hintStreet = flow_name_address_prepare_street($hintStreet);
    }
    if ($hintStreet !== '' && function_exists('flow_name_address_street_real') && !flow_name_address_street_real($hintStreet)) {
        $hintStreet = '';
    }
    $hintCity = trim((string) ($hint['city'] ?? ''));
    if (function_exists('flow_name_address_accept_city')) {
        $hintCity = flow_name_address_accept_city($hintCity, $postalForCity);
    } elseif (function_exists('flow_name_address_clean_city')) {
        $hintCity = flow_name_address_clean_city($hintCity);
    }
    if (function_exists('flow_kontakt_region_prepare_fill')) {
        $hint['street'] = $hintStreet;
        $hint['city'] = $hintCity;
        [$row, $hint] = flow_kontakt_region_prepare_fill($row, $hint);
        $streetNow = trim((string) ($row['street'] ?? ''));
        $cityNow = trim((string) ($row['city'] ?? ''));
        $postalNow = trim((string) ($row['postal_code'] ?? ''));
        $hintStreet = trim((string) ($hint['street'] ?? ''));
        $hintPostal = trim((string) ($hint['postal_code'] ?? ''));
        $hintCity = trim((string) ($hint['city'] ?? ''));
        $postalForCity = $hintPostal !== '' ? $hintPostal : $postalNow;
    }
    $streetKind = function_exists('flow_name_address_street_kind') ? flow_name_address_street_kind($streetNow) : ($streetNow === '' ? 'empty' : 'real');
    $cityKind = function_exists('flow_name_address_city_kind') ? flow_name_address_city_kind($cityNow) : ($cityNow === '' ? 'empty' : 'real');
    if ($streetKind === 'real' && function_exists('flow_name_address_prepare_street')) {
        $prepared = flow_name_address_prepare_street($streetNow);
        if ($prepared !== '' && $prepared !== $streetNow && flow_name_address_street_kind($prepared) === 'real') {
            $row['street'] = $prepared;
            $row['street_key'] = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($prepared) : (string) ($row['street_key'] ?? '');
            $streetNow = $prepared;
        }
    }
    if ($cityKind === 'placeholder' && function_exists('flow_name_address_accept_city')) {
        $cleaned = flow_name_address_accept_city($cityNow, $postalForCity);
        if ($cleaned !== '') {
            $row['city'] = $cleaned;
            $cityNow = $cleaned;
            $cityKind = flow_name_address_city_kind($cleaned);
        }
    }
    $streetOpen = in_array($streetKind, ['empty', 'placeholder', 'product_title'], true);
    $cityOpen = in_array($cityKind, ['empty', 'placeholder'], true);
    if ($streetOpen && $streetNow !== '' && $hintStreet !== '') {
        $row['street'] = '';
        $row['street_key'] = '';
    }
    if ($cityOpen && $cityNow !== '' && $hintCity !== '' && $hintCity !== $cityNow) {
        $row['city'] = '';
    }
    $hint['street'] = $hintStreet;
    $hint['city'] = $hintCity;
    if ($hintStreet !== '' && function_exists('flow_kontakt_street_key')) {
        $hint['street_key'] = flow_kontakt_street_key($hintStreet);
    }
    foreach (['street' => 'street', 'postal_code' => 'postal_code', 'city' => 'city', 'fastighetsbeteckning' => 'fastighetsbeteckning', 'street_key' => 'street_key'] as $field => $from) {
        if (($field === 'street' || $field === 'street_key') && !$streetOpen) {
            continue;
        }
        if ($field === 'city' && !$cityOpen) {
            continue;
        }
        $incoming = trim((string) ($hint[$from] ?? ''));
        if ($field === 'street' && $incoming !== '' && function_exists('flow_name_address_street_real') && !flow_name_address_street_real($incoming)) {
            continue;
        }
        if ($field === 'city' && function_exists('flow_name_address_accept_city')) {
            $incoming = flow_name_address_accept_city($incoming, $postalForCity);
        }
        if (trim((string) ($row[$field] ?? '')) === '' && $incoming !== '') {
            $row[$field] = $incoming;
        }
    }
    if (trim((string) ($row['postal_code'] ?? '')) !== '') {
        $row['postal_code'] = flow_kontakt_postal((string) $row['postal_code']);
    }

    return $row;
}

/**
 * Fyller bara tomt namn, tom e-post och tom telefon på kontaktpersonen.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_kontakt_fill_owner_blanks(array $row, array $hint): array
{
    $name = trim((string) ($hint['name'] ?? ''));
    $email = flow_kontakt_email((string) ($hint['email'] ?? ''));
    if (flow_kontakt_address_blocked($email) && !(flow_kontakt_hint_is_test_lead($hint) && flow_kontakt_test_email_kept($email))) {
        $email = '';
    }
    $phone = flow_kontakt_phone((string) ($hint['phone'] ?? ''));
    if (flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    $existingName = flow_kontakt_row_name($row);
    $nameEmails = [];
    if ($email !== '') {
        $nameEmails[] = $email;
    }
    $rowEmail = flow_kontakt_row_email($row);
    if ($rowEmail !== '') {
        $nameEmails[] = $rowEmail;
    }
    $existingReal = function_exists('flow_name_address_name_real')
        ? flow_name_address_name_real($existingName, $nameEmails)
        : $existingName !== '';
    $hintReal = function_exists('flow_name_address_name_real')
        ? flow_name_address_name_real($name, $nameEmails)
        : $name !== '';
    if ($existingReal && $name !== '' && !flow_kontakt_party_names_agree($existingName, $name)) {
        return $row;
    }
    if (!$existingReal && $existingName !== '' && $name !== '' && !$hintReal && !flow_kontakt_party_names_agree($existingName, $name)) {
        return $row;
    }
    if ($name === '' && $email === '' && $phone === '') {
        return $row;
    }
    $owners = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    $index = 0;
    $found = false;
    foreach ($owners as $i => $owner) {
        if (!empty($owner['contact'])) {
            $index = $i;
            $found = true;
            break;
        }
    }
    if ($owners === []) {
        $owners[] = ['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => ''];
    } elseif (!$found) {
        $index = 0;
    }
    $changed = false;
    $ownerName = trim((string) ($owners[$index]['name'] ?? ''));
    $ownerReal = function_exists('flow_name_address_name_real')
        ? flow_name_address_name_real($ownerName, $nameEmails)
        : $ownerName !== '';
    if ($name !== '' && ($ownerName === '' || (!$ownerReal && $hintReal))) {
        $owners[$index]['name'] = $name;
        $changed = true;
    }
    if (trim((string) ($owners[$index]['email'] ?? '')) === '' && $email !== '') {
        $owners[$index]['email'] = $email;
        $changed = true;
    }
    if (trim((string) ($owners[$index]['phone'] ?? '')) === '' && $phone !== '') {
        $owners[$index]['phone'] = $phone;
        $changed = true;
    }
    if (!$changed) {
        return $row;
    }
    $owners[$index]['contact'] = true;
    $row['owners'] = $owners;
    return $row;
}

/**
 * Påminnelseväg: fyll tom adress, och anteckna en annan adress i Övrigt.
 * En träff på e-post eller telefon skriver inte över gata, postnummer eller ort.
 *
 * @param array<string, mixed> $hint
 * @return array<string, mixed>|null
 */
function flow_kontakt_note_reminder_address(string $contactId, int $reminderId, array $hint): ?array
{
    $contactId = trim($contactId);
    if ($contactId === '' || $reminderId <= 0) {
        return null;
    }
    if (flow_kontakt_address_placeholder((string) ($hint['street'] ?? ''))) {
        $hint['street'] = '';
    }
    $parsed = flow_kontakt_parse_address((string) ($hint['address'] ?? ''));
    if ($parsed['street'] === '' && trim((string) ($hint['street'] ?? '')) !== '') {
        $parsed['street'] = trim((string) $hint['street']);
        $parsed['street_key'] = flow_kontakt_street_key($parsed['street']);
    }
    if ($parsed['postal'] === '' && trim((string) ($hint['postal_code'] ?? '')) !== '') {
        $scan = flow_kontakt_postal_scan((string) $hint['postal_code']);
        if (!$scan['invalid'] && $scan['postal'] !== '') {
            $parsed['postal'] = $scan['postal'];
        }
    }
    $city = $parsed['city'] !== ''
        ? flow_kontakt_city_name($parsed['city'])
        : flow_kontakt_city_name(trim((string) ($hint['city'] ?? '')));
    $street = trim((string) $parsed['street']);
    $street = preg_replace('/\s*,?\s*(?:sverige|sweden|suede|suède)\s*$/iu', '', $street) ?? $street;
    $street = trim($street, " ,");
    $place = [
        'street' => $street,
        'street_key' => (string) ($parsed['street_key'] ?? ''),
        'postal_code' => (string) ($parsed['postal'] ?? ''),
        'city' => $city,
        'name' => trim((string) ($hint['name'] ?? '')),
        'email' => (string) ($hint['email'] ?? ''),
        'phone' => (string) ($hint['phone'] ?? ''),
    ];
    $saved = flow_kontakter_mutate_ids([$contactId], function (array &$contacts) use ($contactId, $reminderId, $place, $street, $city): ?array {
        if (!isset($contacts[$contactId]) || !is_array($contacts[$contactId])) {
            return null;
        }
        $row = $contacts[$contactId];
        $before = $row;
        $hadStreet = trim((string) ($row['street'] ?? '')) !== '';
        $haveKey = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        $wantKey = (string) ($place['street_key'] ?? '');
        if ($wantKey === '' && $street !== '') {
            $wantKey = flow_kontakt_street_key($street);
        }
        $sameStreet = $hadStreet && $street !== '' && flow_kontakt_street_keys_equal($haveKey, $wantKey);
        $haveCity = flow_kontakt_city_name((string) ($row['city'] ?? ''));
        $cityDiffers = $haveCity !== '' && $city !== '' && flow_kontakt_city_key($haveCity) !== flow_kontakt_city_key($city);
        $otherAddress = $hadStreet && $street !== '' && (!$sameStreet || $cityDiffers);
        if (!$otherAddress) {
            $row = flow_kontakt_fill_blanks($row, $place);
        }
        $row = flow_kontakt_fill_owner_blanks($row, $place);
        if ($otherAddress && function_exists('flow_kontakt_append_ovrigt')) {
            $lineCity = $city;
            $line = 'Annan adress från påminnelse ' . $reminderId . ': ' . $street;
            if ($lineCity !== '') {
                $line .= ', ' . $lineCity;
            }
            $row['ovrigt'] = flow_kontakt_append_ovrigt((string) ($row['ovrigt'] ?? ''), $line);
        }
        $row['id'] = $contactId;
        $unchanged = $before;
        $next = $row;
        unset($unchanged['updated_at'], $next['updated_at']);
        if ($unchanged === $next) {
            return $before;
        }
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $contacts[$contactId] = $row;
        return $row;
    });
    return is_array($saved) ? $saved : null;
}
