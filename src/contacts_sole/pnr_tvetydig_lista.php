<?php

declare(strict_types=1);

/**
 * Lista över tvetydiga personnummer och orsaker.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Antal ordrar som skulle flaggas. Bara räknaren, inga värden. */
function flow_contacts_sole_pnr_name_ambiguous_count(FlowStore $store): int
{
    $n = 0;
    if (!function_exists('flow_purchase_all')) {
        return 0;
    }
    foreach (flow_purchase_all() as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_contacts_sole_row_pnr_name_ambiguous($row)) {
            $n++;
        }
    }

    return $n;
}

/**
 * Läser ordrar som sole_verify räknar som pnr_name_ambiguous.
 * Samma loop och samma villkor som flow_contacts_sole_pnr_name_ambiguous_count.
 * Varje rad har order-id, kontakt, gata, postnummer, ort, ägarnamn med index,
 * om personnummer eller adress saknas, Fortnox-kundnummer som ligger på
 * ordern eller kontakten, och reason med orsak per olöst ägarplats.
 * Själva numret lämnas inte, inte maskat, och loggas inte.
 * dry ignoreras. Funktionen skriver aldrig.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_pnr_ambiguous_list(array $input, ?FlowStore $store = null): array
{
    unset($input);
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false, 'count' => 0, 'rows' => []];
    }
    $rows = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!flow_contacts_sole_row_pnr_name_ambiguous($row)) {
                continue;
            }
            $rows[] = flow_contacts_sole_pnr_ambiguous_list_row($row);
        }
    }
    usort($rows, static function (array $a, array $b): int {
        $byId = ((int) ($a['reminder_id'] ?? 0)) <=> ((int) ($b['reminder_id'] ?? 0));
        if ($byId !== 0) {
            return $byId;
        }

        return strcmp((string) ($a['contact_id'] ?? ''), (string) ($b['contact_id'] ?? ''));
    });

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => true,
        'written' => false,
        'count' => count($rows),
        'rows' => $rows,
    ]);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_pnr_ambiguous_list_row(array $row): array
{
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    $contact = $contactId !== '' ? flow_contacts_sole_linked_contact($contactId) : null;
    $view = is_array($contact) ? flow_contacts_sole_view_from_contact($contact) : [];
    $owners = is_array($contact) ? flow_contacts_sole_pnr_list_owners($contact) : [
        'owners' => [],
        'pnr_missing' => false,
        'address_missing' => false,
    ];
    $reasons = [];
    if (is_array($contact)) {
        $flag = false;
        flow_contacts_sole_recipient_owners_from($row, $contact, $flag, $reasons);
    }
    $byIndex = [];
    $safeReasons = [];
    foreach ($reasons as $item) {
        if (!is_array($item)) {
            continue;
        }
        $idx = (int) ($item['index'] ?? -1);
        $safe = flow_contacts_sole_pnr_list_text((string) ($item['reason'] ?? ''));
        if ($safe === '') {
            $safe = 'Orsaken saknas.';
        }
        $byIndex[$idx] = $safe;
        $safeReasons[] = ['index' => $idx, 'reason' => $safe];
    }
    $reasons = $safeReasons;
    foreach ($owners['owners'] as $n => $ownerRow) {
        if (!is_array($ownerRow)) {
            continue;
        }
        $idx = (int) ($ownerRow['index'] ?? -1);
        $owners['owners'][$n]['reason'] = $byIndex[$idx] ?? '';
    }
    $reminderId = (int) ($row['reminder_id'] ?? 0);
    $fortnox = [
        'order' => flow_contacts_sole_pnr_list_fortnox($row),
        'contact' => is_array($contact) ? flow_contacts_sole_pnr_list_fortnox($contact) : [],
    ];

    return [
        'reminder_id' => $reminderId,
        'order_id' => $reminderId,
        'contact_id' => $contactId,
        'street' => flow_contacts_sole_pnr_list_text((string) ($view['street'] ?? '')),
        'postal_code' => flow_contacts_sole_pnr_list_text((string) ($view['postal'] ?? '')),
        'city' => flow_contacts_sole_pnr_list_text((string) ($view['city'] ?? '')),
        'owners' => $owners['owners'],
        'pnr_missing' => $owners['pnr_missing'],
        'address_missing' => $owners['address_missing'],
        'reason' => $reasons,
        'fortnox_customer' => $fortnox,
    ];
}

/**
 * Ägarens lagrade lucka. Tomt personnummer och tom adress är booleska.
 * Numret själv kopieras inte.
 *
 * @param array<string, mixed> $contact
 * @return array{owners:list<array{index:int,name:string,pnr_missing:bool,address_missing:bool,reason?:string}>,pnr_missing:bool,address_missing:bool}
 */
function flow_contacts_sole_pnr_list_owners(array $contact): array
{
    $raw = $contact['owners'] ?? null;
    $owners = [];
    $pnrMissing = false;
    $addressMissing = false;
    if (!is_array($raw)) {
        return ['owners' => [], 'pnr_missing' => false, 'address_missing' => false];
    }
    foreach ($raw as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $pnr = flow_contacts_sole_pnr_text((string) ($owner['personnummer'] ?? ''));
        $address = trim((string) ($owner['address'] ?? $owner['adress'] ?? ''));
        $missPnr = $pnr === '';
        $missAddress = $address === '';
        if ($missPnr) {
            $pnrMissing = true;
        }
        if ($missAddress) {
            $addressMissing = true;
        }
        $owners[] = [
            'index' => (int) $i,
            'name' => flow_contacts_sole_pnr_list_text((string) ($owner['name'] ?? '')),
            'pnr_missing' => $missPnr,
            'address_missing' => $missAddress,
        ];
    }

    return [
        'owners' => $owners,
        'pnr_missing' => $pnrMissing,
        'address_missing' => $addressMissing,
    ];
}

/**
 * Kundnummer som ligger på raden. Ett värde som ser ut som personnummer utelämnas.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_contacts_sole_pnr_list_fortnox(array $row): array
{
    $out = [];
    foreach (['fortnox_customer', 'fortnox_customer_number', 'fortnox_kundnummer', 'CustomerNumber'] as $key) {
        if (!array_key_exists($key, $row) || is_array($row[$key])) {
            continue;
        }
        $value = flow_contacts_sole_pnr_list_text(trim((string) $row[$key]));
        if ($value === '' || in_array($value, $out, true)) {
            continue;
        }
        $out[] = $value;
    }

    return $out;
}

/** Tom sträng när värdet innehåller ett personnummer eller en mask. */
function flow_contacts_sole_pnr_list_text(string $value): string
{
    $value = trim($value);
    if ($value === '' || flow_contacts_sole_pnr_list_blocked($value)) {
        return '';
    }

    return $value;
}

function flow_contacts_sole_pnr_list_blocked(string $value): bool
{
    if ((str_contains($value, '*') || str_contains($value, '•')) && preg_match('/\d{6}/', $value) === 1) {
        return true;
    }
    if (preg_match('/\d{12}/', $value) === 1) {
        return true;
    }
    if (preg_match('/(?<!\d)\d{10}(?!\d)/', $value) === 1) {
        return true;
    }
    if (preg_match('/(?<!\d)\d{8}\s*[-+]\s*\d{4}(?!\d)/', $value) === 1) {
        return true;
    }
    if (preg_match('/(?<!\d)\d{6}\s*[-+]\s*\d{4}(?!\d)/', $value) === 1) {
        return true;
    }

    return false;
}
