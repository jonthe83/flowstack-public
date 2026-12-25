<?php

declare(strict_types=1);

/**
 * Normalisering av e-post och telefon.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Alias med det nya namnet. Samma regel som flow_kontakt_email. */
function flow_contact_email_key(string $raw): string
{
    return flow_kontakt_email($raw);
}

/**
 * Alla normaliserade mejl på en kontaktrad (ägare, email, email2, email3).
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_kontakt_row_email_keys(array $row): array
{
    $out = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $out[] = flow_kontakt_email((string) ($owner['email'] ?? ''));
        }
    }
    foreach (['email', 'email2', 'email3'] as $col) {
        $out[] = flow_kontakt_email((string) ($row[$col] ?? ''));
    }
    $out = array_values(array_unique(array_filter($out, static fn(string $e): bool => $e !== '')));
    return $out;
}

/**
 * Namnet är en e-postadress. Gäller både konsumentpost och en privat domän.
 * En sådan sträng är aldrig ett varumärke eller ett bolag.
 */
function flow_kontakt_name_is_email(string $name): bool
{
    $name = trim($name);
    if ($name === '' || !str_contains($name, '@')) {
        return false;
    }
    if (filter_var($name, FILTER_VALIDATE_EMAIL) !== false) {
        return true;
    }
    return preg_match('/\s/u', $name) !== 1;
}

/**
 * Förnamnsdelen har mer än ett ord och inget av orden är en ort.
 * «Anna Maria» är ett dubbelt förnamn. «Anna Berg» är förnamn och efternamn.
 */
function flow_kontakt_double_first_name(string $name): bool
{
    $tokens = flow_kontakt_name_tokens($name);
    if (count($tokens) < 2) {
        return false;
    }
    foreach ($tokens as $token) {
        if (flow_kontakt_place_canon($token) !== '') {
            return false;
        }
    }
    return true;
}

function flow_kontakt_phone(string $raw): string
{
    return flow_norm_phone($raw);
}
