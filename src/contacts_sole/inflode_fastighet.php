<?php

declare(strict_types=1);

/**
 * Inflöde: fastighetsutfall, felräknare och fel.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Samma beslut som find_or_create med lookup av, utan att skriva.
 * new = en ny kontakt skulle skapas. Adressuttag mot nätet körs inte.
 *
 * @param array<string, mixed> $hint
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_contacts_sole_property_outcome(array $hint, array &$contacts): string
{
    $skipLog = function_exists('flow_kontakt_merge_skip_guard') ? flow_kontakt_merge_skip_guard(true) : null;
    if (!function_exists('flow_kontakt_parse_address') || !function_exists('flow_kontakt_find') || !function_exists('flow_kontakt_blank') || !function_exists('flow_kontakt_email') || !function_exists('flow_kontakt_phone')) {
        return 'skip';
    }
    $extract = function_exists('flow_address_extract_network') ? !flow_address_extract_network() : false;
    $hint = flow_contacts_sole_inflow_place($hint, $extract);
    $parsed = flow_kontakt_parse_address((string) ($hint['address'] ?? ''));
    if (!is_array($parsed)) {
        $parsed = ['street' => '', 'street_key' => '', 'postal' => '', 'city' => ''];
    }
    if (($parsed['street'] ?? '') === '' && trim((string) ($hint['street'] ?? '')) !== '') {
        $parsed['street'] = trim((string) $hint['street']);
        $parsed['street_key'] = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key((string) $parsed['street']) : '';
    }
    if (($parsed['postal'] ?? '') === '' && trim((string) ($hint['postal_code'] ?? '')) !== '' && function_exists('flow_kontakt_postal_scan')) {
        $scan = flow_kontakt_postal_scan((string) $hint['postal_code']);
        if (!empty($scan['invalid'])) {
            $parsed['postal_invalid'] = true;
        } elseif (($scan['postal'] ?? '') !== '') {
            $parsed['postal'] = $scan['postal'];
        }
    }
    if (trim((string) ($parsed['city'] ?? '')) === '') {
        $parsed['city'] = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name(trim((string) ($hint['city'] ?? ''))) : trim((string) ($hint['city'] ?? ''));
    } elseif (function_exists('flow_kontakt_city_name')) {
        $parsed['city'] = flow_kontakt_city_name((string) $parsed['city']);
    }
    $email = flow_kontakt_email((string) ($hint['email'] ?? ''));
    if ($email !== '' && function_exists('flow_kontakt_secondary_holder') && flow_kontakt_secondary_holder($contacts, $email) !== '') {
        return 'have';
    }
    $testHint = $hint;
    $testHint['email'] = $email;
    $testLead = function_exists('flow_kontakt_hint_is_test_lead') && flow_kontakt_hint_is_test_lead($testHint);
    if (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email) && !($testLead && function_exists('flow_kontakt_test_email_kept') && flow_kontakt_test_email_kept($email))) {
        $email = '';
    }
    $phone = flow_kontakt_phone((string) ($hint['phone'] ?? ''));
    if (function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    $name = trim((string) ($hint['name'] ?? ''));
    if (function_exists('flow_kontakt_normalize_person_name')) {
        $norm = flow_kontakt_normalize_person_name($name, (string) ($parsed['city'] ?? ''));
        $name = (string) ($norm['name'] ?? $name);
        if (trim((string) ($parsed['city'] ?? '')) === '' && trim((string) ($norm['city'] ?? '')) !== '' && function_exists('flow_kontakt_city_name')) {
            $parsed['city'] = flow_kontakt_city_name((string) $norm['city']);
        }
    }
    $streetKey = (string) ($parsed['street_key'] ?? '');
    $city = (string) ($parsed['city'] ?? '');
    $street = (string) ($parsed['street'] ?? '');
    if ((function_exists('flow_kontakt_text_is_internal') && flow_kontakt_text_is_internal($name))
        || (function_exists('flow_kontakt_is_internal_place') && flow_kontakt_is_internal_place($streetKey, $city))
        || (function_exists('flow_kontakt_is_po_box') && flow_kontakt_is_po_box($street))
        || (function_exists('flow_kontakt_nonperson_name') && flow_kontakt_nonperson_name($name))) {
        return 'skip';
    }
    if (function_exists('flow_kontakt_platform_name') && flow_kontakt_platform_name($name)) {
        $name = '';
    }
    if ($streetKey === '' && $email === '' && $phone === '' && $name === '') {
        return 'skip';
    }
    if (!empty($parsed['postal_invalid'])) {
        $streetKey = '';
    }
    $extractCompany = function_exists('flow_address_company') ? flow_address_company((string) ($hint['company'] ?? '')) : '';
    if ($extractCompany !== '' && $city !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($extractCompany, $city) === 'outside') {
        $city = '';
        if (function_exists('flow_address_postal_kind') && flow_address_postal_kind($extractCompany, (string) ($parsed['postal'] ?? '')) !== 'inside') {
            $parsed['postal'] = '';
        }
        $hint['address_review'] = true;
    } elseif ($city !== '') {
        unset($hint['address_review']);
    }
    $hintOut = [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'personnummer' => '',
        'street' => $street,
        'street_key' => $streetKey,
        'postal_code' => (string) ($parsed['postal'] ?? ''),
        'city' => $city,
        'fastighetsbeteckning' => trim((string) ($hint['fastighetsbeteckning'] ?? '')),
        'kind' => function_exists('flow_kontakt_company_name') && flow_kontakt_company_name($name) ? 'company' : 'person',
        'address_review' => !empty($hint['address_review']),
        'company' => $extractCompany,
        'test_lead' => $testLead,
    ];
    $allowStreet = empty($parsed['postal_invalid']);
    $id = null;
    if ($testLead) {
        if ($email !== '' && function_exists('flow_kontakt_row_email') && function_exists('flow_kontakt_party_names_agree') && function_exists('flow_kontakt_row_name')) {
            foreach ($contacts as $cid => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowEmail = flow_kontakt_row_email($row);
                if ($rowEmail === '' || $rowEmail !== $email) {
                    continue;
                }
                if (!flow_kontakt_party_names_agree($name, flow_kontakt_row_name($row))) {
                    continue;
                }
                $id = (string) $cid;
                break;
            }
        }
    } else {
        $id = flow_kontakt_find($contacts, $streetKey, (string) $hintOut['postal_code'], $email, $phone, $allowStreet, $name, $city);
    }
    if ($id === null && !$testLead && function_exists('flow_kontakt_dedupe_match_contact')) {
        $id = flow_kontakt_dedupe_match_contact($contacts, [
            'street' => $street,
            'street_key' => $streetKey,
            'city' => $city,
            'kind' => (string) $hintOut['kind'],
            'owners' => [[
                'name' => $name,
                'personnummer' => '',
                'contact' => true,
                'email' => $email,
                'phone' => $phone,
            ]],
        ]);
    }
    if (is_string($id) && $id !== '' && isset($contacts[$id]) && is_array($contacts[$id])) {
        if (function_exists('flow_kontakt_fill_blanks')) {
            $contacts[$id] = flow_kontakt_fill_blanks($contacts[$id], $hintOut);
        }

        return 'have';
    }
    if ($name === '' || ($streetKey === '' && $email === '' && $phone === '')) {
        return 'skip';
    }
    $made = flow_kontakt_blank($hintOut);
    $madeId = trim((string) ($made['id'] ?? ''));
    if ($madeId === '') {
        return 'skip';
    }
    $contacts[$madeId] = $made;

    return 'new';
}

/**
 * Hur många nya kontakter divert_property skulle skapa för ordrar och bokningar utan contact_id.
 * Bara räknare. Skriver inget. Två rader som träffar samma nya person räknas som en kontakt.
 *
 * @return array{orders:int,bookings:int,contacts:int}
 */
function flow_contacts_sole_property_would_create(FlowStore $store): array
{
    $out = ['orders' => 0, 'bookings' => 0, 'contacts' => 0];
    $seen = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    if (!is_array($seen)) {
        $seen = [];
    }
    $scan = static function (array $row, string $kind) use (&$seen, &$out): void {
        if (flow_contacts_sole_cid($row['contact_id'] ?? null) !== '') {
            return;
        }
        if (flow_contacts_sole_property_outcome(flow_contacts_sole_property_hint($row), $seen) !== 'new') {
            return;
        }
        $out['contacts']++;
        if ($kind === 'booking') {
            $out['bookings']++;
        } else {
            $out['orders']++;
        }
    };
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $scan($row, 'order');
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $scan($row, 'booking');
        }
    }

    return $out;
}

function flow_contacts_sole_inflow_error_count(): int
{
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_INFLOW_ERRORS'])) {
        return max(0, (int) $GLOBALS['_FLOW_CONTACTS_SOLE_INFLOW_ERRORS']);
    }
    $n = 0;
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $raw = flow_settings_value($pdo, $driver, 'contacts_sole_inflow_errors');
        if (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1) {
            $n = (int) $raw;
        }
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_INFLOW_ERRORS'] = $n;

    return $n;
}

function flow_contacts_sole_inflow_error_bump(): void
{
    $n = flow_contacts_sole_inflow_error_count() + 1;
    $GLOBALS['_FLOW_CONTACTS_SOLE_INFLOW_ERRORS'] = $n;
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_settings_put')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_settings_put($pdo, $driver, 'contacts_sole_inflow_errors', (string) $n);
    }
}

/** Loggar bara surface, id och felklass. Inget felmeddelande och ingen kunddata. */
function flow_contacts_sole_inflow_fail(string $surface, string $ref, Throwable $e): void
{
    $surface = strtolower(trim($surface));
    $surface = preg_replace('/[^a-z0-9._-]/', '', $surface) ?? '';
    if ($surface === '') {
        $surface = 'contacts_sole';
    }
    $class = $e::class;
    $pos = strrpos($class, '\\');
    $class = $pos === false ? $class : substr($class, $pos + 1);
    $class = preg_replace('/[^A-Za-z0-9_]/', '', $class) ?? '';
    if ($class === '') {
        $class = 'Throwable';
    }
    $ref = preg_replace('/[^A-Za-z0-9_-]/', '', $ref) ?? '';
    if (strlen($ref) > 64) {
        $ref = substr($ref, 0, 64);
    }
    try {
        if (function_exists('flow_log_app_error')) {
            $context = ['no_webhook' => true, 'skip_request' => true];
            if ($ref !== '') {
                $context['ref'] = $ref;
            }
            flow_log_app_error($surface, $class, $context);
        }
    } catch (Throwable) {
    }
    flow_contacts_sole_inflow_error_bump();
}
