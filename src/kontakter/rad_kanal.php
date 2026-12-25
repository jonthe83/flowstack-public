<?php

declare(strict_types=1);

/**
 * Radens kanaler, nytt id och tom kontakt.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Testlead enligt flow_inkorg_msg_is_test_lead. Ett sådant lead får en egen kontakt.
 *
 * @param array<string, mixed> $hint
 */
function flow_kontakt_hint_is_test_lead(array $hint): bool
{
    if (!empty($hint['test_lead'])) {
        return true;
    }
    $email = trim((string) ($hint['email'] ?? ''));
    $name = trim((string) ($hint['name'] ?? ''));
    $phone = trim((string) ($hint['phone'] ?? ''));
    $thread = [];
    $tid = trim((string) ($hint['thread_id'] ?? ''));
    if ($tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        try {
            $meta = flow_inkorg_thread_meta($tid);
        } catch (Throwable) {
            $meta = null;
        }
        if (is_array($meta)) {
            $thread = $meta;
        }
    }
    $msg = [
        'from' => $email,
        'from_name' => $name,
        'customer_email' => $email,
        'customer_name' => $name,
        'phone' => $phone,
        'subject' => (string) ($hint['subject'] ?? ''),
        'body' => (string) ($hint['body'] ?? ''),
        'labels' => ['is_test' => !empty($hint['is_test'])],
    ];
    if (function_exists('flow_inkorg_msg_is_test_lead')) {
        return flow_inkorg_msg_is_test_lead($msg, $thread);
    }
    if (function_exists('flow_test_lead_fields')) {
        return !empty(flow_test_lead_fields($msg, $thread)['test']);
    }

    return false;
}

/** En träff på bara e-post eller telefon kräver samma person eller samma efternamn. */
function flow_kontakt_row_channel_ok(array $row, string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return true;
    }
    $have = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $ownerName = trim((string) ($owner['name'] ?? ''));
        if ($ownerName !== '') {
            $have[] = $ownerName;
        }
    }
    if ($have === []) {
        return true;
    }
    foreach ($have as $ownerName) {
        if (flow_kontakt_names_channel_compatible($name, $ownerName)) {
            return true;
        }
    }
    return false;
}

/**
 * E-post för den ägare som är kontaktperson.
 * Finns flaggan contact används den ägaren även när mejlet är tomt.
 * Saknas flaggan används första icke-tomma mejlet, samma person som kontakter-sidan visar.
 *
 * @param array<string, mixed> $row
 */
function flow_kontakt_row_email(array $row): string
{
    $fallback = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $email = flow_kontakt_email((string) ($owner['email'] ?? ''));
        if (!empty($owner['contact'])) {
            return $email;
        }
        if ($fallback === '' && $email !== '') {
            $fallback = $email;
        }
    }
    if ($fallback === '') {
        $fallback = flow_kontakt_email((string) ($row['email'] ?? ''));
    }

    return $fallback;
}

/**
 * Telefon för den ägare som är kontaktperson.
 * Finns flaggan contact används den ägaren även när telefonen är tom.
 * Saknas flaggan används första icke-tomma telefonen.
 *
 * @param array<string, mixed> $row
 */
function flow_kontakt_row_phone(array $row): string
{
    $fallback = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $phone = flow_kontakt_phone((string) ($owner['phone'] ?? ''));
        if (!empty($owner['contact'])) {
            return $phone;
        }
        if ($fallback === '' && $phone !== '') {
            $fallback = $phone;
        }
    }
    if ($fallback === '') {
        $fallback = flow_kontakt_phone((string) ($row['phone'] ?? ''));
    }
    if ($fallback === '') {
        $fallback = flow_kontakt_phone((string) ($row['phone2'] ?? ''));
    }

    return $fallback;
}

/** Namn på kontaktpersonen. Saknas flaggan används första ägaren som har ett namn. */
function flow_kontakt_row_name(array $row): string
{
    $fallback = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if ($fallback === '') {
            $fallback = $name;
        }
        if (!empty($owner['contact'])) {
            return $name;
        }
    }
    return $fallback;
}

function flow_kontakt_new_id(): string
{
    return 'kt_' . bin2hex(random_bytes(8));
}

/**
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_kontakt_blank(array $hint): array
{
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $name = trim((string) ($hint['name'] ?? ''));
    $pnr = flow_kontakt_pnr_store((string) ($hint['personnummer'] ?? ''));
    $owner = [
        'name' => $name,
        'personnummer' => $pnr,
        'contact' => true,
        'email' => flow_kontakt_email((string) ($hint['email'] ?? '')),
        'phone' => flow_kontakt_phone((string) ($hint['phone'] ?? '')),
    ];
    $row = [
        'id' => flow_kontakt_new_id(),
        'street' => flow_kontakt_address_placeholder((string) ($hint['street'] ?? '')) ? '' : trim((string) ($hint['street'] ?? '')),
        'street_key' => flow_kontakt_address_placeholder((string) ($hint['street'] ?? '')) ? '' : (string) ($hint['street_key'] ?? ''),
        'postal_code' => flow_kontakt_postal((string) ($hint['postal_code'] ?? '')),
        'city' => trim((string) ($hint['city'] ?? '')),
        'fastighetsbeteckning' => trim((string) ($hint['fastighetsbeteckning'] ?? '')),
        'owners' => [$owner],
        'kind' => (string) ($hint['kind'] ?? 'person') === 'company' ? 'company' : 'person',
        'ovrigt' => '',
        'created_at' => $now,
        'updated_at' => $now,
    ];
    $office = function_exists('flow_address_company') ? flow_address_company((string) ($hint['company'] ?? $hint['bolag'] ?? $hint['co'] ?? '')) : '';
    if ($office !== '') {
        $row['company'] = $office;
    }
    $phone2 = flow_kontakt_phone((string) ($hint['phone2'] ?? ''));
    if ($phone2 !== '') {
        $row['phone2'] = $phone2;
    }
    if (!empty($hint['name_missing'])) {
        $row['name_missing'] = true;
    }
    $source = trim((string) ($hint['source'] ?? ''));
    if ($source !== '') {
        $row['source'] = $source;
    }
    return $row;
}
