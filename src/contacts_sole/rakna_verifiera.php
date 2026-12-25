<?php

declare(strict_types=1);

/**
 * Räkningar och verifiering av länkar och målningskonflikter.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @return array{reminders:int,orders:int,bookings:int}
 */
function flow_contacts_sole_counts(FlowStore $store): array
{
    $orders = function_exists('flow_purchase_all') ? flow_purchase_all() : [];

    return [
        'reminders' => count($store->listReminders(true)),
        'orders' => is_array($orders) ? count($orders) : 0,
        'bookings' => count($store->listAllBookings()),
    ];
}

/**
 * @return array{reminders:list<int>,orders:list<int>,bookings:list<int>}
 */
function flow_contacts_sole_ids(FlowStore $store): array
{
    $reminders = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $reminders[] = (int) ($row['id'] ?? 0);
        }
    }
    $orders = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $orders[] = (int) ($row['reminder_id'] ?? 0);
            }
        }
    }
    $bookings = [];
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $bookings[] = (int) ($row['id'] ?? 0);
        }
    }
    sort($reminders);
    sort($orders);
    sort($bookings);

    return ['reminders' => $reminders, 'orders' => $orders, 'bookings' => $bookings];
}

/**
 * @return array{reminders:int,orders:int,bookings:int}
 */
function flow_contacts_sole_missing(FlowStore $store): array
{
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    $missing = ['reminders' => 0, 'orders' => 0, 'bookings' => 0];
    foreach ($store->listReminders(true) as $row) {
        if (!is_array($row) || !flow_contacts_sole_row_linked($row, $contacts)) {
            $missing['reminders']++;
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row) || !flow_contacts_sole_row_linked($row, $contacts)) {
                $missing['orders']++;
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (!is_array($row) || !flow_contacts_sole_row_linked($row, $contacts)) {
            $missing['bookings']++;
        }
    }

    return $missing;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $contacts
 */
function flow_contacts_sole_row_linked(array $row, array $contacts): bool
{
    $id = trim((string) ($row['contact_id'] ?? ''));

    return $id !== '' && isset($contacts[$id]) && is_array($contacts[$id]);
}

/**
 * Läser före-bilden som migreringen sparade. Utan den är svaret ok:false.
 *
 * @return array<string, mixed>
 */
function flow_contacts_sole_verify(FlowStore $store): array
{
    $counts = flow_contacts_sole_counts($store);
    $ids = flow_contacts_sole_ids($store);
    $missing = flow_contacts_sole_missing($store);
    $empty = flow_contacts_sole_empty($store);
    $extra = flow_contacts_sole_verify_extra($store);
    $snap = flow_contacts_sole_snapshot();
    if ($snap === null) {
        return [
            'ok' => false,
            'skipped' => false,
            'match' => false,
            'counts' => ['before' => null, 'after' => $counts],
            'missing' => $missing,
            'empty' => $empty,
            'ids_same' => false,
            'links_same' => false,
            'error' => 'Före-ögonblicksbilden saknas.',
        ] + $extra;
    }
    $beforeCounts = is_array($snap['counts'] ?? null) ? $snap['counts'] : [];
    $beforeIds = is_array($snap['ids'] ?? null) ? $snap['ids'] : [];
    $beforeLinks = is_array($snap['links'] ?? null) ? $snap['links'] : [];
    $sameCounts = (int) ($beforeCounts['reminders'] ?? -1) === $counts['reminders']
        && (int) ($beforeCounts['orders'] ?? -1) === $counts['orders']
        && (int) ($beforeCounts['bookings'] ?? -1) === $counts['bookings'];
    $sameIds = $beforeIds === $ids;
    $sameLinks = flow_contacts_sole_links_kept($store, $beforeLinks);
    $filled = $empty === ['reminders' => 0, 'orders' => 0, 'bookings' => 0];
    $ok = $sameCounts && $sameIds && $sameLinks && $filled;

    return [
        'ok' => $ok,
        'skipped' => false,
        'match' => $ok,
        'counts' => ['before' => $beforeCounts, 'after' => $counts],
        'missing' => $missing,
        'empty' => $empty,
        'ids_same' => $sameIds,
        'links_same' => $sameLinks,
        'error' => $ok ? '' : 'Kontrollen av contact_id eller antalet rader stoppades.',
    ] + $extra;
}

/**
 * Räknare utan värden. inflow_errors är misslyckade inflödesstämplingar.
 * property_would_create är nya kontakter som divert_property skulle skapa.
 * pnr_name_ambiguous är ordrar där tomt personnummer eller tom adress
 * inte kan fyllas från exakt ett normaliserat namn.
 * paint_conflicts är per fält antal ordrar där kontakt och kopia skiljer sig (S0-1).
 * legacy_json_writes är env-värdet och det effektiva läget. Bara
 * LEGACY_JSON_WRITES styr, och standard är på.
 *
 * @return array{inflow_errors:int,property_would_create:array{orders:int,bookings:int,contacts:int},pnr_name_ambiguous:int,paint_conflicts:array{orders:int,fields:array<string,int>},legacy_json_writes:array{env:?string,effective:bool}}
 */
function flow_contacts_sole_verify_extra(FlowStore $store): array
{
    $flag = function_exists('flow_legacy_json_writes_state')
        ? flow_legacy_json_writes_state()
        : ['env' => null, 'effective' => true];

    $gaps = function_exists('flow_contacts_gap_summary') ? flow_contacts_gap_summary($store) : ['reminders' => 0, 'bookings' => 0, 'orders' => 0, 'rows' => 0, 'fields' => []];
    unset($gaps['_items']);

    return [
        'inflow_errors' => flow_contacts_sole_inflow_error_count(),
        'property_would_create' => flow_contacts_sole_property_would_create($store),
        'pnr_name_ambiguous' => flow_contacts_sole_pnr_name_ambiguous_count($store),
        'paint_conflicts' => flow_contacts_sole_paint_conflicts($store),
        'legacy_json_writes' => $flag,
        'gaps' => $gaps,
    ];
}

/**
 * S0-1: båda sidor har värde men skiljer sig. Tomt kontaktfält är ingen konflikt;
 * orderns visning lämnar det tomt och loggar luckan.
 * Bara antal, inga värden. Jämförelsen normaliserar skiftläge, mellanslag och siffror.
 *
 * @return array{orders:int,fields:array<string,int>}
 */
function flow_contacts_sole_paint_conflicts(FlowStore $store): array
{
    $fields = ['email' => 0, 'phone' => 0, 'address' => 0, 'gata' => 0, 'ort' => 0, 'postnummer' => 0];
    $orders = 0;
    if (!function_exists('flow_purchase_all')) {
        return ['orders' => 0, 'fields' => $fields];
    }
    foreach (flow_purchase_all() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['contact_id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $contact = flow_contacts_sole_linked_contact($id);
        if (!is_array($contact)) {
            continue;
        }
        $hit = flow_contacts_sole_paint_conflict_fields($row, flow_contacts_sole_view_from_contact($contact));
        foreach ($hit as $f) {
            $fields[$f]++;
        }
        if ($hit !== []) {
            $orders++;
        }
    }

    return ['orders' => $orders, 'fields' => $fields];
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $view
 * @return list<string>
 */
function flow_contacts_sole_paint_conflict_fields(array $row, array $view): array
{
    $pairs = [
        'email' => [(string) ($row['email'] ?? ''), (string) ($view['email'] ?? ''), 'text'],
        'phone' => [(string) ($row['phone'] ?? ''), (string) ($view['phone'] ?? ''), 'digits'],
        'gata' => [(string) ($row['gata'] ?? ''), (string) ($view['street'] ?? ''), 'text'],
        'ort' => [(string) ($row['ort'] ?? ''), (string) ($view['city'] ?? ''), 'text'],
        'postnummer' => [(string) ($row['postnummer'] ?? $row['postnr'] ?? ''), (string) ($view['postal'] ?? ''), 'digits'],
    ];
    $out = [];
    foreach ($pairs as $field => [$copy, $live, $mode]) {
        $a = flow_contacts_sole_paint_cmp($copy, $mode);
        $b = flow_contacts_sole_paint_cmp($live, $mode);
        if ($a !== '' && $b !== '' && $a !== $b) {
            $out[] = $field;
        }
    }
    if (flow_contacts_sole_paint_address_conflict((string) ($row['address'] ?? ''), $view)) {
        $out[] = 'address';
    }
    $order = ['email' => 0, 'phone' => 1, 'address' => 2, 'gata' => 3, 'ort' => 4, 'postnummer' => 5];
    usort($out, static function (string $a, string $b) use ($order): int {
        return ($order[$a] ?? 9) <=> ($order[$b] ?? 9);
    });

    return $out;
}

/** Ort som visningen: flow_address_town, och flow_kontakt_city_name när den är tom. */
function flow_contacts_sole_paint_town(string $raw): string
{
    $town = function_exists('flow_address_town') ? flow_address_town($raw) : trim($raw);
    if ($town === '' && function_exists('flow_kontakt_city_name')) {
        $town = flow_kontakt_city_name($raw);
    }

    return $town;
}

/**
 * Trim, skiftläge, mellanslag, postnummer som siffror, ort som visningen.
 *
 * @return array{street:string,postal:string,town:string}
 */
function flow_contacts_sole_paint_address_norm(string $street, string $postal, string $town): array
{
    $digits = preg_replace('/\D+/', '', $postal) ?? '';

    return [
        'street' => flow_contacts_sole_paint_cmp($street, 'text'),
        'postal' => $digits,
        'town' => flow_contacts_sole_paint_cmp(flow_contacts_sole_paint_town($town), 'text'),
    ];
}

/**
 * Delar som går att läsa ur orderns adresskopia. Tomma delar saknas.
 *
 * @return array{street:string,postal:string,town:string}
 */
function flow_contacts_sole_paint_address_order_parts(string $raw): array
{
    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($raw)
        : ['street' => trim($raw), 'postal' => '', 'city' => ''];
    $street = trim((string) ($parsed['street'] ?? ''));
    $postal = preg_replace('/\D+/', '', (string) ($parsed['postal'] ?? '')) ?? '';
    $town = flow_contacts_sole_paint_town((string) ($parsed['city'] ?? ''));
    $norm = flow_contacts_sole_paint_address_norm($street, $postal, $town);

    return [
        'street' => $norm['street'] === '' ? '' : $street,
        'postal' => $norm['postal'] === '' ? '' : $postal,
        'town' => $norm['town'] === '' ? '' : $town,
    ];
}

/**
 * Orderns adress mot kontaktens visning. Delar ordern saknar jämförs inte.
 *
 * @param array<string, mixed> $view
 */
function flow_contacts_sole_paint_address_conflict(string $orderAddress, array $view): bool
{
    $parts = flow_contacts_sole_paint_address_order_parts($orderAddress);
    $order = flow_contacts_sole_paint_address_norm($parts['street'], $parts['postal'], $parts['town']);
    $live = flow_contacts_sole_paint_address_norm(
        (string) ($view['street'] ?? ''),
        (string) ($view['postal'] ?? ''),
        (string) ($view['city'] ?? '')
    );
    foreach (['street', 'postal', 'town'] as $part) {
        if ($order[$part] === '') {
            continue;
        }
        if ($order[$part] !== $live[$part]) {
            return true;
        }
    }

    return false;
}

function flow_contacts_sole_paint_cmp(string $value, string $mode): string
{
    if ($mode === 'digits') {
        $d = preg_replace('/\D+/', '', $value) ?? '';
        if (str_starts_with($d, '46') && strlen($d) >= 11) {
            $d = '0' . substr($d, 2);
        }

        return $d;
    }

    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
}
