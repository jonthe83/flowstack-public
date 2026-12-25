<?php

/**
 * Loggmaskning, testledsprov och indata för Fortnox-skrivningar.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Maskerar personnummer, bankkonto och bokföringskonto innan text når Fellogg. */
function flow_fortnox_mask_log_text(string $message): string
{
    if (function_exists('flow_log_mask_text')) {
        $message = flow_log_mask_text($message);
    }
    $message = preg_replace('/"(AccountNumber|account|konto)"\s*:\s*"?\d{3,12}"?/i', '"$1":"****"', $message) ?? $message;
    $message = preg_replace('/\b(AccountNumber|account|konto)\b\s*[:=]?\s*\d{3,12}\b/i', '$1 ****', $message) ?? $message;
    return preg_replace('/\d{7,}/', '****', $message) ?? $message;
}

/**
 * @param array<string, mixed> $lead
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_fortnox_test_lead_probe(array $lead): array
{
    $empty = ['test' => false, 'reason' => '', 'email' => '', 'phone' => ''];
    $match = function_exists('flow_test_lead_strict') ? flow_test_lead_strict($lead) : $empty;
    if (!empty($match['test'])) {
        return $match;
    }
    foreach (['fortnox_order', 'fortnox_customer', 'orderNumber', 'customerNumber'] as $key) {
        if (strcasecmp(trim((string) ($lead[$key] ?? '')), 'TEST') === 0) {
            return [
                'test' => true,
                'reason' => 'fortnox test',
                'email' => (string) ($match['email'] ?? ''),
                'phone' => (string) ($match['phone'] ?? ''),
            ];
        }
    }

    return $match;
}

/** @param array<string, mixed>|null $body */
function flow_fortnox_body_lead(?array $body): array
{
    $lead = ['emails' => [], 'names' => [], 'phones' => []];
    if (!is_array($body)) {
        return $lead;
    }
    $nodes = [$body];
    foreach (['Customer', 'Order', 'Invoice', 'Offer', 'TaxReduction'] as $key) {
        if (isset($body[$key]) && is_array($body[$key])) {
            $nodes[] = $body[$key];
        }
    }
    foreach ($nodes as $node) {
        foreach (['Email', 'email'] as $key) {
            if (isset($node[$key]) && is_scalar($node[$key]) && trim((string) $node[$key]) !== '') {
                $lead['emails'][] = (string) $node[$key];
            }
        }
        foreach (['Name', 'YourReference', 'CustomerName', 'name'] as $key) {
            if (isset($node[$key]) && is_scalar($node[$key]) && trim((string) $node[$key]) !== '') {
                $lead['names'][] = (string) $node[$key];
            }
        }
        foreach (['Phone1', 'Phone2', 'Phone', 'phone'] as $key) {
            if (isset($node[$key]) && is_scalar($node[$key]) && trim((string) $node[$key]) !== '') {
                $lead['phones'][] = (string) $node[$key];
            }
        }
        foreach (['CustomerNumber', 'customerNumber'] as $key) {
            if (isset($node[$key]) && strcasecmp(trim((string) $node[$key]), 'TEST') === 0) {
                $lead['fortnox_customer'] = 'TEST';
            }
        }
        foreach (['DocumentNumber', 'documentNumber'] as $key) {
            if (isset($node[$key]) && strcasecmp(trim((string) $node[$key]), 'TEST') === 0) {
                $lead['fortnox_order'] = 'TEST';
            }
        }
    }

    return $lead;
}

function flow_fortnox_path_is_test(string $path): bool
{
    $only = (string) (parse_url($path, PHP_URL_PATH) ?: $path);

    return preg_match('#/(?:customers|orders|invoices|offers)/test(?:/|$)#i', $only) === 1;
}

/** @return array<string, mixed> */
function flow_fortnox_test_fake(string $path): array
{
    $only = strtolower((string) (parse_url($path, PHP_URL_PATH) ?: $path));
    if (str_contains($only, '/customers')) {
        return ['Customer' => ['CustomerNumber' => 'TEST', 'Name' => 'TEST'], 'TEST' => true];
    }
    if (str_contains($only, '/invoices')) {
        return ['Invoice' => ['DocumentNumber' => 'TEST', 'CustomerNumber' => 'TEST'], 'TEST' => true];
    }
    if (str_contains($only, '/offers')) {
        return ['Offer' => ['DocumentNumber' => 'TEST'], 'TEST' => true];
    }
    if (str_contains($only, '/taxreductions')) {
        return ['TaxReduction' => ['Id' => 'TEST'], 'TEST' => true];
    }

    return ['Order' => ['DocumentNumber' => 'TEST', 'CustomerNumber' => 'TEST'], 'TEST' => true];
}

/** @return array{customerNumber:string,orderNumber:string,taxReductions:int,taxReductionError:string,test:bool,updated:bool} */
function flow_fortnox_test_order_result(): array
{
    return [
        'customerNumber' => 'TEST',
        'orderNumber' => 'TEST',
        'taxReductions' => 0,
        'taxReductionError' => '',
        'test' => true,
        'updated' => true,
    ];
}

/** @param array<string, mixed> $match */
function flow_fortnox_log_test_skip(array $match): void
{
    if (!isset($GLOBALS['_FLOW_FORTNOX_TEST_LOG']) || !is_array($GLOBALS['_FLOW_FORTNOX_TEST_LOG'])) {
        $GLOBALS['_FLOW_FORTNOX_TEST_LOG'] = [];
    }
    $GLOBALS['_FLOW_FORTNOX_TEST_LOG'][] = 'test lead, Fortnox skipped';
    if (function_exists('flow_test_lead_log')) {
        flow_test_lead_log(
            'fortnox',
            (string) (($match['reason'] ?? '') !== '' ? $match['reason'] : 'test'),
            (string) ($match['email'] ?? ''),
            (string) ($match['phone'] ?? ''),
            'test lead, Fortnox skipped'
        );
    }
}

/**
 * Namn, e-post, telefon och adress från kontakten när raden har contact_id.
 * Flaggan av eller saknad kontakt lämnar input orörd. Personnummer rörs inte.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_fortnox_sole_customer_input(array $input): array
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_contacts_sole_recipient_contact') || !function_exists('flow_contacts_sole_recipient')) {
        return $input;
    }
    if (trim((string) ($input['contact_id'] ?? '')) === '') {
        return $input;
    }
    $contact = flow_contacts_sole_recipient_contact($input);
    if (!is_array($contact) || !function_exists('flow_contacts_sole_view_from_contact')) {
        return $input;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $rec = flow_contacts_sole_recipient($input);
    $out = $input;
    $strict = function_exists('flow_contacts_strict') && flow_contacts_strict();
    if ($strict || trim((string) ($view['name'] ?? '')) !== '') {
        $out['name'] = $rec['name'];
        $out['huvudsokande'] = $rec['name'];
        $out['customer_name'] = $rec['name'];
    }
    if ($strict || trim((string) ($view['email'] ?? '')) !== '') {
        $out['email'] = $rec['email'];
    }
    if ($strict || trim((string) ($view['phone'] ?? '')) !== '') {
        $out['phone'] = $rec['phone'];
    }
    if ($strict || trim((string) ($view['street'] ?? '')) !== '') {
        $out['gata'] = $rec['street'];
    }
    if ($strict || trim((string) ($view['city'] ?? '')) !== '') {
        $out['ort'] = $rec['city'];
    }
    if ($strict || trim((string) ($view['postal'] ?? '')) !== '') {
        $out['postnummer'] = $rec['postal'];
        $fmt = trim((string) ($view['postal_fmt'] ?? ''));
        $out['postnr'] = $fmt !== '' ? $fmt : $rec['postal'];
    }
    if ($strict || trim((string) ($view['display'] ?? '')) !== '') {
        if (!is_array($out['address'] ?? null)) {
            $out['address'] = $rec['display'];
        }
        $out['huvudsokande_address'] = $rec['display'];
    }
    if (function_exists('flow_kontakt_region_export_place')) {
        $place = flow_kontakt_region_export_place(
            (string) ($out['postnummer'] ?? $out['postnr'] ?? $out['postal'] ?? ''),
            (string) ($out['ort'] ?? $out['city'] ?? ''),
            (string) ($out['gata'] ?? $out['street'] ?? ''),
            $contact,
            false
        );
        if ($place['placeholder']) {
            $out['ort'] = '';
            $out['city'] = '';
            $out['postnummer'] = '';
            $out['postnr'] = '';
            $out['postal'] = '';
            $display = trim((string) ($out['huvudsokande_address'] ?? ''));
            if (!is_array($out['address'] ?? null)) {
                $display = trim((string) ($out['address'] ?? $display));
            }
            if ($display === '' || (function_exists('flow_kontakt_query_region_placeholder') && flow_kontakt_query_region_placeholder($display, $contact) !== '')) {
                if (!is_array($out['address'] ?? null)) {
                    $out['address'] = '';
                }
                $out['huvudsokande_address'] = '';
            }
        }
    }

    return $out;
}

/** @param array<string, mixed> $input */
function flow_fortnox_strict_throw(array $input): void
{
    if (trim((string) ($input['contact_id'] ?? '')) === '' || !function_exists('flow_contacts_strict_block')) {
        return;
    }
    $block = flow_contacts_strict_block($input, 'fortnox');
    if ($block !== '') {
        throw new InvalidArgumentException($block);
    }
}

/** @param array<string, mixed> $row */
function flow_fortnox_row_is_test(array $row): array
{
    $painted = flow_fortnox_sole_customer_input($row);
    if ($painted !== $row) {
        $raw = flow_fortnox_row_is_test_inner($row);
        if (!empty($raw['test'])) {
            return $raw;
        }
    }

    return flow_fortnox_row_is_test_inner($painted);
}

/** @param array<string, mixed> $row */
function flow_fortnox_row_is_test_inner(array $row): array
{
    $names = [];
    foreach (['huvudsokande', 'customer_name', 'customer', 'name'] as $key) {
        if (isset($row[$key]) && is_scalar($row[$key]) && trim((string) $row[$key]) !== '') {
            $names[] = (string) $row[$key];
        }
    }

    return flow_fortnox_test_lead_probe([
        'email' => (string) ($row['email'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'names' => $names,
        'fortnox_order' => (string) ($row['fortnox_order'] ?? ''),
        'fortnox_customer' => (string) ($row['fortnox_customer'] ?? ''),
        'is_test' => !empty($row['is_test']),
        'flag_reason' => (string) ($row['flag_reason'] ?? ''),
    ]);
}

/**
 * @param array<string, mixed> $input
 * @return array{test:bool,reason:string,email:string,phone:string}
 */
function flow_fortnox_input_is_test(array $input, string $orderNumber = ''): array
{
    $names = [];
    foreach (['name', 'huvudsokande', 'customer_name', 'customer'] as $key) {
        if (isset($input[$key]) && is_scalar($input[$key]) && trim((string) $input[$key]) !== '') {
            $names[] = (string) $input[$key];
        }
    }
    foreach (['owners', 'medsokande', 'agare'] as $list) {
        if (!isset($input[$list]) || !is_array($input[$list])) {
            continue;
        }
        foreach ($input[$list] as $person) {
            if (is_array($person) && isset($person['name']) && is_scalar($person['name']) && trim((string) $person['name']) !== '') {
                $names[] = (string) $person['name'];
            }
        }
    }
    $order = $orderNumber !== '' ? $orderNumber : (string) ($input['fortnox_order'] ?? $input['orderNumber'] ?? '');

    return flow_fortnox_test_lead_probe([
        'email' => (string) ($input['email'] ?? ''),
        'phone' => (string) ($input['phone'] ?? ''),
        'names' => $names,
        'fortnox_order' => $order,
        'fortnox_customer' => (string) ($input['fortnox_customer'] ?? $input['customerNumber'] ?? ''),
        'is_test' => !empty($input['is_test']),
        'flag_reason' => (string) ($input['flag_reason'] ?? ''),
    ]);
}
