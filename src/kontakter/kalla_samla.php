<?php

declare(strict_types=1);

/**
 * Källor ur påminnelse, order, bokning och inkorg samt insamling.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @return array<string, mixed>
 */
function flow_kontakt_source_base(): array
{
    return [
        'kind' => '',
        'id' => '',
        'closed' => false,
        'contact_id' => '',
        'street' => '',
        'street_key' => '',
        'postal' => '',
        'postal_invalid' => false,
        'city' => '',
        'fastighet' => '',
        'name' => '',
        'title' => '',
        'job_type' => '',
        'email' => '',
        'phone' => '',
        'pnr' => '',
        'at' => '',
    ];
}

/** Senaste datumet bland källans egna tidsfält. */
function flow_kontakt_source_best_at(array $row, array $keys): string
{
    $best = 0;
    $bestRaw = '';
    foreach ($keys as $key) {
        $raw = trim((string) ($row[$key] ?? ''));
        if ($raw === '') {
            continue;
        }
        $ts = strtotime($raw);
        if ($ts === false || $ts < $best) {
            continue;
        }
        $best = $ts;
        $bestRaw = $raw;
    }
    return $bestRaw;
}

/** @param array<string, mixed> $row */
function flow_kontakt_source_from_reminder(array $row): array
{
    $parsed = flow_kontakt_parse_address((string) ($row['address'] ?? ''));
    if ($parsed['city'] === '') {
        $parsed['city'] = flow_kontakt_city_name(trim((string) ($row['ort'] ?? '')));
    }
    $src = flow_kontakt_source_base();
    $src['kind'] = 'reminder';
    $src['id'] = (string) ($row['id'] ?? '');
    $src['contact_id'] = trim((string) ($row['contact_id'] ?? ''));
    $src['street'] = $parsed['street'];
    $src['street_key'] = $parsed['street_key'];
    $src['postal'] = $parsed['postal'];
    $src['postal_invalid'] = !empty($parsed['postal_invalid']);
    $src['city'] = $parsed['city'];
    $src['name'] = trim((string) ($row['customer_name'] ?? ''));
    $src['title'] = trim((string) ($row['title'] ?? ''));
    $src['email'] = flow_kontakt_email((string) ($row['email'] ?? ''));
    $src['phone'] = flow_kontakt_phone((string) ($row['phone'] ?? ''));
    $src['at'] = flow_kontakt_source_best_at($row, ['updated_at', 'created_at', 'due_at']);
    return $src;
}

/** Första ifyllda texten bland fälten. */
function flow_kontakt_first_text(array $row, array $keys): string
{
    foreach ($keys as $key) {
        $value = trim((string) ($row[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }
    return '';
}

/**
 * Adressraden först. Saknar den gatunummer används orderns egna fält
 * (street/gata, postnummer, ort) innan källan faller tillbaka på e-post.
 *
 * @param array<string, mixed> $row
 * @return array{street:string,street_key:string,postal:string,city:string,postal_invalid:bool}
 */
function flow_kontakt_order_parsed_address(array $row): array
{
    $parsed = flow_kontakt_parse_address((string) ($row['address'] ?? ''));
    if ($parsed['street_key'] === '') {
        $street = flow_kontakt_first_text($row, ['street', 'gata']);
        $postal = flow_kontakt_first_text($row, ['postal_code', 'postnummer', 'postnr']);
        $city = flow_kontakt_first_text($row, ['city', 'ort']);
        if ($street !== '') {
            $alt = flow_kontakt_parse_address(trim($street . ' ' . $postal . ' ' . $city));
            if ($alt['street_key'] !== '') {
                $parsed = $alt;
            }
        }
    }
    if ($parsed['postal'] === '') {
        $postalRaw = flow_kontakt_first_text($row, ['postnummer', 'postnr', 'postal_code']);
        if ($postalRaw !== '') {
            $scan = flow_kontakt_postal_scan($postalRaw);
            if ($scan['invalid']) {
                $parsed['postal_invalid'] = true;
            } elseif ($scan['postal'] !== '') {
                $parsed['postal'] = $scan['postal'];
            }
        }
    }
    if ($parsed['city'] === '') {
        $parsed['city'] = flow_kontakt_city_name(flow_kontakt_first_text($row, ['city', 'ort']));
    }
    return $parsed;
}

/** @param array<string, mixed> $row */
function flow_kontakt_source_from_order(array $row): array
{
    $parsed = flow_kontakt_order_parsed_address($row);
    $name = trim((string) ($row['name'] ?? ''));
    $pnr = flow_kontakt_pnr_store((string) ($row['personnummer'] ?? ''));
    $owners = is_array($row['owners'] ?? null) ? $row['owners'] : [];
    if ($name === '' && isset($owners[0]) && is_array($owners[0])) {
        $name = trim((string) ($owners[0]['name'] ?? ''));
    }
    if ($pnr === '' && isset($owners[0]) && is_array($owners[0])) {
        $pnr = flow_kontakt_pnr_store((string) ($owners[0]['personnummer'] ?? ''));
    }
    $src = flow_kontakt_source_base();
    $src['kind'] = 'order';
    $src['id'] = (string) ($row['reminder_id'] ?? '');
    $src['closed'] = flow_kontakt_order_is_closed($row);
    $src['contact_id'] = trim((string) ($row['contact_id'] ?? ''));
    $src['street'] = $parsed['street'];
    $src['street_key'] = $parsed['street_key'];
    $src['postal'] = $parsed['postal'];
    $src['postal_invalid'] = !empty($parsed['postal_invalid']);
    $src['city'] = $parsed['city'];
    $src['fastighet'] = trim((string) ($row['fastighetsbeteckning'] ?? ''));
    $src['name'] = $name;
    $src['email'] = flow_kontakt_email((string) ($row['email'] ?? ''));
    $src['phone'] = flow_kontakt_phone((string) ($row['phone'] ?? ''));
    $src['pnr'] = $pnr;
    $src['extra_owners'] = [];
    foreach ($owners as $i => $owner) {
        if ($i === 0 || !is_array($owner)) {
            continue;
        }
        $extraName = trim((string) ($owner['name'] ?? ''));
        if ($extraName === '') {
            continue;
        }
        $src['extra_owners'][] = [
            'name' => $extraName,
            'pnr' => flow_kontakt_pnr_store((string) ($owner['personnummer'] ?? '')),
        ];
    }
    $src['at'] = flow_kontakt_source_best_at($row, ['updated_at', 'created_at', 'closed_at']);
    return $src;
}

/** @param array<string, mixed> $row */
function flow_kontakt_source_from_booking(array $row): array
{
    $parsed = flow_kontakt_parse_address((string) ($row['address'] ?? ''));
    $src = flow_kontakt_source_base();
    $src['kind'] = 'booking';
    $src['id'] = (string) ($row['id'] ?? '');
    $src['contact_id'] = trim((string) ($row['contact_id'] ?? ''));
    $src['street'] = $parsed['street'];
    $src['street_key'] = $parsed['street_key'];
    $src['postal'] = $parsed['postal'];
    $src['postal_invalid'] = !empty($parsed['postal_invalid']);
    $src['city'] = $parsed['city'];
    $src['name'] = trim((string) ($row['customer_name'] ?? ''));
    $src['job_type'] = trim((string) ($row['job_type'] ?? ''));
    $src['email'] = flow_kontakt_email((string) ($row['email'] ?? ''));
    $src['phone'] = flow_kontakt_phone((string) ($row['phone'] ?? ''));
    $src['at'] = flow_kontakt_source_best_at($row, ['starts_at', 'updated_at', 'created_at']);
    return $src;
}

/** @param array<string, mixed> $row */
function flow_kontakt_source_from_inbox(string $id, array $row): array
{
    $parsed = flow_kontakt_parse_address((string) ($row['address'] ?? ''));
    if ($parsed['city'] === '') {
        $parsed['city'] = flow_kontakt_city_name(trim((string) ($row['town'] ?? '')));
    }
    $email = '';
    foreach ((array) ($row['emails'] ?? []) as $one) {
        $email = flow_kontakt_email((string) $one);
        if ($email === '') {
            continue;
        }
        if (flow_kontakt_address_blocked($email) || (function_exists('flow_lead_partner_address') && flow_lead_partner_address($email))) {
            $email = '';
            continue;
        }
        break;
    }
    $src = flow_kontakt_source_base();
    $src['kind'] = 'inbox';
    $src['id'] = $id;
    $src['street'] = $parsed['street'];
    $src['street_key'] = $parsed['street_key'];
    $src['postal'] = $parsed['postal'];
    $src['postal_invalid'] = !empty($parsed['postal_invalid']);
    $src['city'] = $parsed['city'];
    $src['name'] = trim((string) ($row['name'] ?? ''));
    $src['email'] = $email;
    $src['phone'] = flow_kontakt_phone((string) ($row['mobile'] ?? ''));
    $src['contact_id'] = trim((string) ($row['contact_id'] ?? ''));
    $src['at'] = flow_kontakt_source_best_at($row, ['updated_at', 'created_at']);
    return $src;
}

/** @return list<array<string, mixed>> */
function flow_kontakt_collect_sources(FlowStore $store): array
{
    $items = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $items[] = flow_kontakt_source_from_reminder($row);
        }
    }
    if (flow_kontakt_orders_enabled() && function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $items[] = flow_kontakt_source_from_order($row);
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $items[] = flow_kontakt_source_from_booking($row);
        }
    }
    if (function_exists('flow_inkorg_contacts')) {
        foreach (flow_inkorg_contacts() as $id => $row) {
            if (is_array($row)) {
                $items[] = flow_kontakt_source_from_inbox((string) $id, $row);
            }
        }
    }
    return $items;
}
