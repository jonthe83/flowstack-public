<?php

declare(strict_types=1);

/**
 * Ångerrader och länkjämförelse.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Läser en ångerbatch. Varje rad har slag, rad-id och contact_id före och efter.
 * Skapade kontakter listas som id. Inget personnummer och inga kontaktvärden.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_undo_rows(array $input, ?FlowStore $store = null): array
{
    $batch = trim((string) ($input['batch_id'] ?? ''));
    if ($batch === '') {
        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => true,
            'written' => false,
            'error' => 'batch_id saknas.',
            'rows' => [],
            'created' => [],
        ]);
    }
    flow_contacts_sole_undo_pdo($store);
    $rows = [];
    $created = [];
    foreach (flow_contacts_sole_undo_all() as $row) {
        if ((string) ($row['batch_id'] ?? '') !== $batch) {
            continue;
        }
        $before = json_decode((string) ($row['before_json'] ?? ''), true);
        $after = json_decode((string) ($row['after_json'] ?? ''), true);
        $beforeId = is_array($before) ? trim((string) ($before['contact_id'] ?? '')) : '';
        $afterId = is_array($after) ? trim((string) ($after['contact_id'] ?? '')) : '';
        $kind = trim((string) ($row['kind'] ?? ''));
        $entityId = trim((string) ($row['entity_id'] ?? ''));
        if ($kind === 'contact' && $entityId !== '') {
            $created[$entityId] = $entityId;
        }
        $listed = [
            'kind' => $kind,
            'entity' => trim((string) ($row['entity'] ?? '')),
            'id' => $entityId,
            'before_contact_id' => $beforeId,
            'after_contact_id' => $afterId,
        ];
        $field = is_array($before) ? trim((string) ($before['field'] ?? '')) : '';
        if (in_array($field, ['email', 'phone', 'address', 'gata', 'ort', 'postnummer'], true)) {
            $listed['field'] = $field;
        }
        $rows[] = $listed;
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => true,
        'written' => false,
        'batch_id' => $batch,
        'rows' => $rows,
        'created' => array_values($created),
    ]);
}

/**
 * @return array{kind:string,id:string}
 */
function flow_contacts_sole_link_parse_ref(mixed $ref): array
{
    if (is_array($ref)) {
        $kind = strtolower(trim((string) ($ref['kind'] ?? 'contact')));
        $id = trim((string) ($ref['id'] ?? ''));
    } else {
        $raw = trim((string) $ref);
        $colon = strpos($raw, ':');
        if ($colon === false) {
            $kind = 'contact';
            $id = $raw;
        } else {
            $kind = strtolower(trim(substr($raw, 0, $colon)));
            $id = trim(substr($raw, $colon + 1));
        }
    }
    $map = [
        'order' => 'order',
        'purchase' => 'order',
        'bestallning' => 'order',
        'reminder' => 'reminder',
        'paminnelse' => 'reminder',
        'booking' => 'booking',
        'bokning' => 'booking',
        'contact' => 'contact',
        'kontakt' => 'contact',
    ];
    if (!isset($map[$kind])) {
        return ['kind' => 'contact', 'id' => trim((string) (is_array($ref) ? ($ref['id'] ?? '') : $ref))];
    }

    return ['kind' => $map[$kind], 'id' => $id];
}

function flow_contacts_sole_link_record_contact(FlowStore $store, string $kind, string $id): string
{
    if ($kind === 'contact') {
        return trim($id);
    }
    $recordId = (int) $id;
    if ($recordId <= 0) {
        return '';
    }
    $row = null;
    if ($kind === 'order' && function_exists('flow_purchase_get')) {
        $row = flow_purchase_get($recordId);
    } elseif ($kind === 'booking') {
        $row = $store->getBooking($recordId);
    } elseif ($kind === 'reminder') {
        $row = $store->getReminder($recordId);
    }

    return is_array($row) ? trim((string) ($row['contact_id'] ?? '')) : '';
}

/**
 * Jämförelsenycklar. De lämnar inte funktionen.
 *
 * @param array<string, mixed> $contact
 * @return array{email:string,phone:string,street:string,postcode:string}
 */
function flow_contacts_sole_link_keys(array $contact): array
{
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '';
    $street = trim((string) ($contact['street'] ?? ''));
    $postal = trim((string) ($contact['postal_code'] ?? ''));
    $address = trim((string) ($contact['address'] ?? ''));
    if (($street === '' || $postal === '') && $address !== '' && function_exists('flow_kontakt_parse_address')) {
        $parsed = flow_kontakt_parse_address($address);
        if ($street === '') {
            $street = trim((string) ($parsed['street'] ?? ''));
        }
        if ($postal === '') {
            $postal = trim((string) ($parsed['postal'] ?? ''));
        }
    }
    $streetKey = $street !== '' && function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
    if (function_exists('flow_norm_postal')) {
        $postal = flow_norm_postal($postal);
    } elseif (function_exists('flow_kontakt_postal')) {
        $postal = flow_kontakt_postal($postal);
    }

    return [
        'email' => $email,
        'phone' => $phone,
        'street' => $streetKey,
        'postcode' => $postal,
    ];
}

function flow_contacts_sole_link_same(string $left, string $right): bool
{
    return $left !== '' && $right !== '' && $left === $right;
}

/**
 * Jämför par av kind:id eller kontakt-id. Svaret har contact_id och ja/nej
 * för mejl, telefon, gata och postnummer. Själva värdena skrivs inte ut.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_link_compare(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $rawPairs = $input['pairs'] ?? null;
    if (!is_array($rawPairs) && isset($input['a'], $input['b'])) {
        $rawPairs = [[$input['a'], $input['b']]];
    }
    if (!is_array($rawPairs)) {
        return flow_contacts_sole_public([
            'ok' => false,
            'dry' => true,
            'written' => false,
            'error' => 'pairs saknas.',
            'pairs' => [],
        ]);
    }
    $pairs = [];
    foreach ($rawPairs as $pair) {
        $left = null;
        $right = null;
        if (is_string($pair)) {
            $parts = preg_split('/\s+\+\s+/', $pair) ?: [];
            if (count($parts) === 2) {
                $left = $parts[0];
                $right = $parts[1];
            }
        } elseif (is_array($pair)) {
            if (array_key_exists('a', $pair) && array_key_exists('b', $pair)) {
                $left = $pair['a'];
                $right = $pair['b'];
            } elseif (array_key_exists(0, $pair) && array_key_exists(1, $pair)) {
                $left = $pair[0];
                $right = $pair[1];
            }
        }
        if ($left === null || $right === null) {
            continue;
        }
        $a = flow_contacts_sole_link_parse_ref($left);
        $b = flow_contacts_sole_link_parse_ref($right);
        $aContact = flow_contacts_sole_link_record_contact($store, $a['kind'], $a['id']);
        $bContact = flow_contacts_sole_link_record_contact($store, $b['kind'], $b['id']);
        $aRow = $aContact !== '' ? flow_contacts_sole_linked_contact($aContact) : null;
        $bRow = $bContact !== '' ? flow_contacts_sole_linked_contact($bContact) : null;
        $aKeys = is_array($aRow) ? flow_contacts_sole_link_keys($aRow) : ['email' => '', 'phone' => '', 'street' => '', 'postcode' => ''];
        $bKeys = is_array($bRow) ? flow_contacts_sole_link_keys($bRow) : ['email' => '', 'phone' => '', 'street' => '', 'postcode' => ''];
        $pairs[] = [
            'items' => [
                ['kind' => $a['kind'], 'id' => $a['id'], 'contact_id' => $aContact],
                ['kind' => $b['kind'], 'id' => $b['id'], 'contact_id' => $bContact],
            ],
            'same_email' => flow_contacts_sole_link_same($aKeys['email'], $bKeys['email']),
            'same_phone' => flow_contacts_sole_link_same($aKeys['phone'], $bKeys['phone']),
            'same_street' => flow_contacts_sole_link_same($aKeys['street'], $bKeys['street']),
            'same_postcode' => flow_contacts_sole_link_same($aKeys['postcode'], $bKeys['postcode']),
        ];
    }

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => true,
        'written' => false,
        'pairs' => $pairs,
    ]);
}
