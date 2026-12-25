<?php

declare(strict_types=1);

/**
 * Mottagarens kopia: ägarkopia och namnnyckel.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Radens egen kopia av de fält utgående flöden läser.
 *
 * @param array<string, mixed> $row
 * @return array{name:string,email:string,phone:string,street:string,postal:string,city:string,display:string,owners:list<array<string,mixed>>}
 */
function flow_contacts_sole_recipient_copy(array $row): array
{
    $name = '';
    foreach (['huvudsokande', 'customer_name', 'name'] as $key) {
        $value = trim((string) ($row[$key] ?? ''));
        if ($value !== '') {
            $name = $value;
            break;
        }
    }
    $email = trim((string) ($row['email'] ?? ''));
    $phone = trim((string) ($row['phone'] ?? ''));
    $street = trim((string) ($row['gata'] ?? ''));
    if ($street === '') {
        $street = trim((string) ($row['street'] ?? ''));
    }
    $city = trim((string) ($row['ort'] ?? ''));
    if ($city === '') {
        $city = trim((string) ($row['city'] ?? ''));
    }
    $postal = trim((string) ($row['postnummer'] ?? ''));
    if ($postal === '') {
        $postal = trim((string) ($row['postal'] ?? ''));
    }
    if ($postal === '') {
        $postal = trim((string) ($row['postnr'] ?? ''));
    }
    $display = trim((string) ($row['address'] ?? ''));
    if ($display === '') {
        $display = trim((string) ($row['huvudsokande_address'] ?? ''));
    }
    if ($display === '') {
        $tail = trim($postal . ($city !== '' ? ' ' . $city : ''));
        if ($street !== '' && $tail !== '') {
            $display = $street . ', ' . $tail;
        } elseif ($street !== '') {
            $display = $street;
        } else {
            $display = $tail;
        }
    }

    return [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'street' => $street,
        'postal' => $postal,
        'city' => $city,
        'display' => $display,
        'owners' => flow_contacts_sole_recipient_owner_copy($row),
    ];
}

/**
 * Ägarlistan på raden. owners om den har poster, annars medsokande.
 *
 * @param array<string, mixed> $row
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_recipient_owner_copy(array $row): array
{
    foreach (['owners', 'medsokande'] as $key) {
        if (!isset($row[$key]) || !is_array($row[$key]) || $row[$key] === []) {
            continue;
        }
        $out = [];
        foreach ($row[$key] as $item) {
            if (is_array($item)) {
                $out[] = $item;
                continue;
            }
            if (is_string($item) || is_numeric($item)) {
                $name = trim((string) $item);
                if ($name !== '') {
                    $out[] = ['name' => $name, 'personnummer' => '', 'email' => '', 'phone' => '', 'address' => ''];
                }
            }
        }
        if ($out !== []) {
            return $out;
        }
    }

    return [];
}

function flow_contacts_sole_recipient_same_name(string $a, string $b): bool
{
    if (function_exists('flow_ordrar_same_person')) {
        return flow_ordrar_same_person($a, $b);
    }
    $a = trim($a);
    $b = trim($b);

    return $a !== '' && $b !== '' && strcasecmp($a, $b) === 0;
}

/** Trim, gemener och ett mellanslag mellan orden. Tomt namn ger tom nyckel. */
function flow_contacts_sole_name_key(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
    $name = trim($name);
    if ($name === '') {
        return '';
    }

    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}
