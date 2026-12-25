<?php

declare(strict_types=1);

/**
 * Namnklassning: platshållare, lokal del, riktigt namn, e-post och visningsdelar.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * «Kund», «Namn» och annat som inte är en person.
 */
function flow_contacts_sole_name_is_placeholder(string $name): bool
{
    // Ren funktion av texten och kodtabellerna. Visningsbygget frågar samma text flera gånger per rad (#1413).
    // Minnet gäller en request och töms över 5000 poster; flow_contacts_sole_name_is_placeholder_reset() nollar det.
    $mem = &$GLOBALS['_FLOW_SOLE_NAME_PLACEHOLDER'];
    if (!is_array($mem) || count($mem) > 5000) {
        $mem = [];
    }
    if (!isset($mem[$name])) {
        $mem[$name] = flow_contacts_sole_name_is_placeholder_uncached($name);
    }

    return $mem[$name];
}

function flow_contacts_sole_name_is_placeholder_reset(): void
{
    unset($GLOBALS['_FLOW_SOLE_NAME_PLACEHOLDER']);
}

function flow_contacts_sole_name_is_placeholder_uncached(string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $fold = preg_replace('/\s+/u', ' ', $fold) ?? $fold;
    if (in_array($fold, ['kund', 'kundnamn', 'namn', 'name', 'customer', 'okänd', 'okand', 'unknown'], true)) {
        return true;
    }
    if (function_exists('flow_reminder_placeholder_name') && flow_reminder_placeholder_name($name)) {
        return true;
    }
    if (function_exists('flow_kontakt_name_is_garbage') && flow_kontakt_name_is_garbage($name)) {
        return true;
    }

    return false;
}

/**
 * Namnet är e-postens lokaldel, till exempel Disastrom eller Siri.
 * Ett namn med mellanslag räknas inte.
 *
 * @param list<string> $emails
 */
function flow_contacts_sole_name_is_local_part(string $name, array $emails): bool
{
    $name = trim($name);
    if ($name === '' || preg_match('/\s/u', $name) === 1) {
        return false;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $compact = preg_replace('/[._+\-]+/u', '', $fold) ?? $fold;
    foreach (flow_contacts_sole_clean_emails($emails) as $email) {
        $at = strrpos($email, '@');
        if ($at === false) {
            continue;
        }
        $local = function_exists('mb_strtolower') ? mb_strtolower(substr($email, 0, $at), 'UTF-8') : strtolower(substr($email, 0, $at));
        if ($local === '') {
            continue;
        }
        if ($fold === $local) {
            return true;
        }
        $localCompact = preg_replace('/[._+\-]+/u', '', $local) ?? $local;
        if ($compact !== '' && $compact === $localCompact) {
            return true;
        }
    }

    return false;
}

/**
 * Ett namn som får visas: inte tomt, inte platshållare, inte en e-postadress
 * och inte lokaldelen av en länkad adress.
 *
 * @param list<string> $emails
 */
function flow_contacts_sole_name_is_real(string $name, array $emails): bool
{
    $name = trim($name);
    if ($name === '' || str_contains($name, '@')) {
        return false;
    }
    if (function_exists('flow_kontakt_name_is_email') && flow_kontakt_name_is_email($name)) {
        return false;
    }
    if (flow_contacts_sole_name_is_placeholder($name) || flow_contacts_sole_name_is_local_part($name, $emails)) {
        return false;
    }

    return true;
}

function flow_contacts_sole_name_is_full(string $name): bool
{
    return trim($name) !== '' && preg_match('/\s/u', trim($name)) === 1;
}

/**
 * @param list<string> $emails
 * @return list<string>
 */
function flow_contacts_sole_clean_emails(array $emails): array
{
    $out = [];
    foreach ($emails as $email) {
        if (!is_scalar($email)) {
            continue;
        }
        $email = trim((string) $email);
        if ($email === '' || !str_contains($email, '@')) {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($email, 'UTF-8') : strtolower($email);
        $out[$key] = $email;
    }

    return array_values($out);
}

/**
 * @param array<string, mixed> $contact
 * @return list<string>
 */
function flow_contacts_sole_contact_emails(array $contact): array
{
    $emails = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $emails[] = trim((string) ($owner['email'] ?? ''));
    }
    $emails[] = trim((string) ($contact['email'] ?? ''));
    if (function_exists('flow_kontakt_row_email')) {
        $emails[] = flow_kontakt_row_email($contact);
    }
    if (function_exists('flow_kontakt_row_emails')) {
        foreach (flow_kontakt_row_emails($contact) as $email) {
            $emails[] = (string) $email;
        }
    }

    return flow_contacts_sole_clean_emails($emails);
}

/**
 * Kontaktpersonens namn först, sedan övriga ägare. Ett riktigt fullständigt
 * namn vinner över «Kund» och en e-postlokaldel.
 *
 * @param array<string, mixed> $contact
 * @param list<string> $emails
 */
function flow_contacts_sole_best_owner_name(array $contact, array $emails): string
{
    $person = '';
    $others = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if (!empty($owner['contact']) && $person === '') {
            $person = $name;
            continue;
        }
        $others[] = $name;
    }
    $full = static function (string $name) use ($emails): bool {
        return flow_contacts_sole_name_is_real($name, $emails) && flow_contacts_sole_name_is_full($name);
    };
    $real = static function (string $name) use ($emails): bool {
        return flow_contacts_sole_name_is_real($name, $emails);
    };
    if ($person !== '' && $full($person)) {
        return $person;
    }
    foreach ($others as $name) {
        if ($full($name)) {
            return $name;
        }
    }
    if ($person !== '' && $real($person)) {
        return $person;
    }
    foreach ($others as $name) {
        if ($real($name)) {
            return $name;
        }
    }
    if ($person !== '') {
        return $person;
    }

    return $others[0] ?? (function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($contact) : '');
}

/**
 * @param list<string> $names
 * @param list<string> $emails
 */
function flow_contacts_sole_first_real_name(array $names, array $emails, bool $fullOnly): string
{
    foreach ($names as $name) {
        $name = trim((string) $name);
        if ($name === '' || !flow_contacts_sole_name_is_real($name, $emails)) {
            continue;
        }
        if ($fullOnly && !flow_contacts_sole_name_is_full($name)) {
            continue;
        }

        return $name;
    }

    return '';
}

/**
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_contacts_sole_row_stored_names(array $row): array
{
    $names = [];
    foreach (['huvudsokande', 'customer_name', 'name'] as $key) {
        $names[] = trim((string) ($row[$key] ?? ''));
    }
    $applicant = is_array($row['applicant'] ?? null) ? $row['applicant'] : [];
    $names[] = trim((string) ($applicant['name'] ?? ''));

    return $names;
}

/**
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_contacts_sole_row_emails(array $row): array
{
    $emails = [trim((string) ($row['email'] ?? ''))];
    $applicant = is_array($row['applicant'] ?? null) ? $row['applicant'] : [];
    $emails[] = trim((string) ($applicant['email'] ?? ''));

    return $emails;
}

/**
 * Förberedelse till visningsnamnet. Samma e-post och kandidater som
 * flow_contacts_sole_resolve_display_name använde innan uppslaget.
 *
 * @param array<string, mixed>|null $contact
 * @param list<string> $stored
 * @param list<string> $emails
 * @return array{0:string,1:list<string>,2:string,3:list<string>}
 */
function flow_contacts_sole_display_parts(?array $contact, string $contactName, array $stored, array $emails, string $contactId): array
{
    $emails = flow_contacts_sole_clean_emails($emails);
    if (is_array($contact)) {
        foreach (flow_contacts_sole_contact_emails($contact) as $email) {
            $emails[] = $email;
        }
        $emails = flow_contacts_sole_clean_emails($emails);
        if ($contactId === '') {
            $contactId = trim((string) ($contact['id'] ?? ''));
        }
        $best = flow_contacts_sole_best_owner_name($contact, $emails);
        if ($best !== '') {
            $contactName = $best;
        }
    }
    $candidates = [];
    foreach ($stored as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $candidates[] = $name;
        }
    }

    return [trim($contactName), $emails, trim($contactId), $candidates];
}
