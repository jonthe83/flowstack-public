<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Högst två sekundära adresser per kontakt (email2, email3).
 * Normaliseras med trim och gemener. En adress tillhör högst en kontakt,
 * som primär eller sekundär. Utskick läser bara den primära adressen.
 */

function flow_kontakt_secondary_norm(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (function_exists('flow_kontakt_email')) {
        return flow_kontakt_email($raw);
    }
    $norm = function_exists('flow_norm_email') ? flow_norm_email($raw) : strtolower($raw);

    return str_contains($norm, '@') ? $norm : '';
}

/**
 * @param array<string, mixed> $row
 * @return array{0:string,1:string}
 */
function flow_kontakt_secondary_pair(array $row): array
{
    return [
        flow_kontakt_secondary_norm((string) ($row['email2'] ?? '')),
        flow_kontakt_secondary_norm((string) ($row['email3'] ?? '')),
    ];
}

/**
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_kontakt_secondary_list(array $row): array
{
    $out = [];
    foreach (flow_kontakt_secondary_pair($row) as $email) {
        if ($email !== '' && !isset($out[$email])) {
            $out[$email] = true;
        }
    }

    return array_keys($out);
}

/**
 * Primära ägaradresser plus sekundära. Dubblettkollen använder listan.
 * Dedupe-planen som slår ihop kontakter gör det inte.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_kontakt_dup_emails(array $row): array
{
    $out = [];
    $primary = function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($row) : [];
    foreach (array_merge($primary, flow_kontakt_secondary_list($row)) as $email) {
        $email = flow_kontakt_secondary_norm((string) $email);
        if ($email !== '') {
            $out[$email] = true;
        }
    }

    return array_keys($out);
}

/**
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_secondary_holder(array $contacts, string $email, string $exceptId = ''): string
{
    $email = flow_kontakt_secondary_norm($email);
    if ($email === '') {
        return '';
    }
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = trim((string) ($row['id'] ?? $id));
        if ($cid === '' || $cid === $exceptId || (string) $id === $exceptId) {
            continue;
        }
        if (in_array($email, flow_kontakt_secondary_list($row), true)) {
            return $cid;
        }
    }

    return '';
}

/**
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_primary_holder(array $contacts, string $email, string $exceptId = ''): string
{
    $email = flow_kontakt_secondary_norm($email);
    if ($email === '' || !function_exists('flow_kontakt_row_emails')) {
        return '';
    }
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = trim((string) ($row['id'] ?? $id));
        if ($cid === '' || $cid === $exceptId || (string) $id === $exceptId) {
            continue;
        }
        if (in_array($email, flow_kontakt_row_emails($row), true)) {
            return $cid;
        }
    }

    return '';
}

/**
 * Offert, faktura och övriga utskick. Bara kontaktpersonens primära adress.
 * Ett fryst utskick (frozen + to/email) lämnas som det sparades.
 *
 * @param array<string, mixed> $contact
 * @param array<string, mixed> $snapshot
 */
function flow_kontakt_outgoing_email(array $contact): string
{
    return function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
}

/** @param array<string, mixed> $contact @param array<string, mixed> $snapshot */
function flow_quote_invoice_recipient(array $contact, array $snapshot = []): string
{
    if (!empty($snapshot['frozen'])) {
        $to = (string) ($snapshot['to'] ?? $snapshot['email'] ?? '');

        return flow_kontakt_secondary_norm($to);
    }

    return flow_kontakt_outgoing_email($contact);
}

/**
 * Sekundär e-post från formuläret. Saknade nycklar lämnar de sparade värdena.
 * En upptagen adress avvisas. Kontakter slås inte ihop.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed>|null $existing
 * @param list<array<string, mixed>> $owners
 * @param array<string, array<string, mixed>> $contacts
 * @return array{0:string,1:string}
 */
function flow_kontakt_secondary_from_input(array $input, ?array $existing, string $primary, array $owners, array $contacts, string $selfId): array
{
    $posted = array_key_exists('email2', $input) || array_key_exists('email3', $input);
    $have = is_array($existing) ? flow_kontakt_secondary_pair($existing) : ['', ''];
    $primary = flow_kontakt_secondary_norm($primary);
    if ($primary !== '') {
        if (in_array($primary, $have, true)) {
            throw new InvalidArgumentException('E-post är samma som en adress som redan finns på kontakten.');
        }
        $takenPrimary = flow_kontakt_secondary_holder($contacts, $primary, $selfId);
        if ($takenPrimary !== '') {
            throw new InvalidArgumentException('E-postadressen används redan av en annan kontakt.');
        }
    }
    if (!$posted) {
        return $have;
    }
    $labels = ['email2' => 'Sekundär e-post 1', 'email3' => 'Sekundär e-post 2'];
    $pair = ['', ''];
    foreach (['email2', 'email3'] as $i => $key) {
        if (!array_key_exists($key, $input)) {
            $pair[$i] = $have[$i];
            continue;
        }
        $raw = trim((string) $input[$key]);
        if ($raw === '') {
            $pair[$i] = '';
            continue;
        }
        $norm = flow_kontakt_secondary_norm($raw);
        if ($norm === '') {
            throw new InvalidArgumentException($labels[$key] . ' är inte en giltig adress.');
        }
        $pair[$i] = $norm;
    }
    $own = [];
    if ($primary !== '') {
        $own[$primary] = true;
    }
    foreach ($owners as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $ownerEmail = flow_kontakt_secondary_norm((string) ($owner['email'] ?? ''));
        if ($ownerEmail !== '') {
            $own[$ownerEmail] = true;
        }
    }
    if ($pair[0] !== '' && $pair[1] !== '' && $pair[0] === $pair[1]) {
        throw new InvalidArgumentException('Sekundär e-post 2 är samma som sekundär e-post 1.');
    }
    foreach ([0, 1] as $i) {
        $email = $pair[$i];
        if ($email === '') {
            continue;
        }
        $label = $i === 0 ? 'Sekundär e-post 1' : 'Sekundär e-post 2';
        if (isset($own[$email])) {
            throw new InvalidArgumentException($label . ' är samma som en adress som redan finns på kontakten.');
        }
        $takenSecondary = flow_kontakt_secondary_holder($contacts, $email, $selfId);
        $takenPrimary = flow_kontakt_primary_holder($contacts, $email, $selfId);
        if ($takenSecondary !== '' || $takenPrimary !== '') {
            throw new InvalidArgumentException('E-postadressen används redan av en annan kontakt.');
        }
        if (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email) && $email !== $have[$i]) {
            throw new InvalidArgumentException('E-postadressen tillhör inte en kund.');
        }
        $own[$email] = true;
    }

    return $pair;
}

function flow_contact_secondary_columns_ready(PDO $pdo): bool
{
    $gen = (int) ($GLOBALS['_FLOW_CONTACT_SECONDARY_GEN'] ?? 0);
    $seen = flow_pdo_cache('contact_secondary_columns_ready');
    $mine = $seen[$pdo] ?? [];
    if (array_key_exists($gen, $mine)) {
        return $mine[$gen];
    }
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ok = flow_contacts_repo($pdo)->secondaryColumnsReady();
    } catch (Throwable) {
        $ok = false;
    }
    $mine[$gen] = $ok;
    $seen[$pdo] = $mine;

    return $ok;
}

/** @param array<string, mixed> $row */
function flow_contact_secondary_write_columns(PDO $pdo, string $id, array $row): void
{
    $id = trim($id);
    if ($id === '' || !flow_contact_secondary_columns_ready($pdo)) {
        return;
    }
    $pair = flow_kontakt_secondary_pair($row);
    try {
        flow_contacts_repo($pdo)->updateRow('contacts', [
            'email2' => mb_substr($pair[0], 0, 191),
            'email3' => mb_substr($pair[1], 0, 191),
        ], 'id = ?', [$id]);
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    } catch (Throwable) {
    }
}

/**
 * Lägger sekundära adresser i mejlindexet. Slår inte ihop kontakter.
 *
 * @param array<string, array<string, true>> $byEmail
 * @param array<string, true> $contactIds
 */
function flow_contact_secondary_index(PDO $pdo, array &$byEmail, array $contactIds): void
{
    $add = static function (string $id, string $raw) use (&$byEmail, $contactIds): void {
        if ($id === '' || !isset($contactIds[$id])) {
            return;
        }
        $email = function_exists('flow_norm_email') ? flow_norm_email($raw) : strtolower(trim($raw));
        if ($email === '' || !str_contains($email, '@')) {
            return;
        }
        $byEmail[$email][$id] = true;
    };
    if (flow_contact_secondary_columns_ready($pdo)) {
        try {
            $rows = flow_contacts_repo($pdo)->select('contacts', ['id', 'email2', 'email3']);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (string) ($row['id'] ?? '');
                $add($id, (string) ($row['email2'] ?? ''));
                $add($id, (string) ($row['email3'] ?? ''));
            }
        } catch (Throwable) {
        }
    }
    try {
        $list = flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json']);
    } catch (Throwable) {
        return;
    }
    foreach ($list as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        $json = json_decode((string) ($row['row_json'] ?? ''), true);
        if (!is_array($json)) {
            continue;
        }
        $add($id, (string) ($json['email2'] ?? ''));
        $add($id, (string) ($json['email3'] ?? ''));
    }
}
