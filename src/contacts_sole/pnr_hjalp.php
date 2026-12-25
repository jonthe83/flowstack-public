<?php

declare(strict_types=1);

/**
 * Personnummerhjälpare: nyckel, format, lagring, siffror och HMAC.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * 12 siffror utan bindestreck, för jämförelse. Ogiltig form ger tomt.
 * flow_norm_pnr_digits lägger till sekel och tar bort bindestreck.
 */
function flow_contacts_sole_pnr_key(string $raw): string
{
    if (function_exists('flow_norm_pnr_digits')) {
        return flow_norm_pnr_digits($raw);
    }

    return '';
}

/**
 * Visning och utgående flöden (Fortnox, fullmakt, UI): ÅÅÅÅMMDD-NNNN.
 * Ogiltig form lämnas trimmad. Maskerade värden rörs inte.
 */
function flow_contacts_sole_pnr_format(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || str_contains($raw, '•') || str_contains($raw, '*')) {
        return $raw;
    }
    if (function_exists('flow_pnr_normalize')) {
        $norm = flow_pnr_normalize($raw);

        return $norm !== '' ? $norm : $raw;
    }
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($raw) : '';
    if (strlen($digits) === 12) {
        return substr($digits, 0, 8) . '-' . substr($digits, 8);
    }

    return $raw;
}

/** Samma som flow_contacts_sole_pnr_format. Utgående anropare läser den här. */
function flow_contacts_sole_pnr_text(string $raw): string
{
    return flow_contacts_sole_pnr_format($raw);
}

/**
 * Lagring på kontakten: 12 siffror utan bindestreck via flow_norm_pnr_digits.
 * Organisationsnummer (tio siffror, tredje siffran 2–9) behåller NNNNNN-NNNN.
 * Ogiltig form lagras trimmad, oförändrad. Maskerade värden rörs inte.
 */
function flow_contacts_sole_pnr_store_value(string $raw): string
{
    $trimmed = trim($raw);
    if ($trimmed === '' || str_contains($trimmed, '•') || str_contains($trimmed, '*')) {
        return $trimmed;
    }
    $clean = function_exists('flow_idnr_clean') ? flow_idnr_clean($trimmed) : $trimmed;
    $only = preg_replace('/\D+/', '', $clean) ?? '';
    if (strlen($only) === 10 && (int) $only[2] >= 2 && function_exists('flow_orgnr_normalize')) {
        return flow_orgnr_normalize($trimmed);
    }
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($trimmed) : '';

    return $digits !== '' ? $digits : $trimmed;
}

/** Sant bara medan contacts_sole själv skriver ett personnummer och flaggan är på. */
function flow_contacts_sole_pnr_digits_store(): bool
{
    return flow_contacts_sole() && !empty($GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS']);
}

function flow_contacts_sole_pnr_digits_push(): void
{
    $depth = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS_DEPTH'] ?? 0);
    $GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS_DEPTH'] = $depth + 1;
    $GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS'] = true;
}

function flow_contacts_sole_pnr_digits_pop(): void
{
    $depth = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS_DEPTH'] ?? 0);
    $depth = max(0, $depth - 1);
    $GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS_DEPTH'] = $depth;
    if ($depth === 0) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS']);
    }
}

/** Nyckel från FLOW_PNR_HMAC_KEY, annars dirname(webbrot)/privat/pnr-hmac.key. Tom om båda saknas. */
function flow_contacts_sole_pnr_hmac_key(): string
{
    $env = getenv('FLOW_PNR_HMAC_KEY');
    if (is_string($env)) {
        $env = trim($env);
        if ($env !== '') {
            return $env;
        }
    }
    $path = flow_outside_privat_dir() . '/pnr-hmac.key';
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return '';
    }
    $raw = file_get_contents($path);
    if (!is_string($raw)) {
        return '';
    }
    $lines = preg_split('/\R/', trim($raw), 2) ?: [];
    $key = trim((string) ($lines[0] ?? ''));

    return $key;
}

/**
 * HMAC-nyckel för en tenant. Tenant 1 får installationsnyckeln oförändrad (gamla rader i contacts_sole_undo matchar).
 * Tenant >= 2: HKDF-SHA256 av installationsnyckeln med info "flowstack-pnr-hmac-v1|tenant:<id>".
 * Fail closed: saknad nyckel, okänd eller ogiltig tenant (undantag, id < 1) ger tom sträng.
 */
function flow_contacts_sole_pnr_hmac_tenant_key(?int $tenantId = null): string
{
    return flow_contacts_sole_pnr_hmac_tenant_key_from(flow_contacts_sole_pnr_hmac_key(), $tenantId);
}

/** Som flow_contacts_sole_pnr_hmac_tenant_key, men med redan läst installationsnyckel (läses en gång per jämförelse). */
function flow_contacts_sole_pnr_hmac_tenant_key_from(string $base, ?int $tenantId): string
{
    if ($base === '') {
        return '';
    }
    if ($tenantId === null) {
        // Fail closed: medan tenanten ännu inte är vald (preliminärt tenant 1) får ingen nyckel användas.
        if (function_exists('flow_tenant_mode') && flow_tenant_mode()
            && (!empty($GLOBALS['_FLOW_TENANT_RESOLVING']) || !empty($GLOBALS['_FLOW_STORE_OPENING'])
                || (function_exists('flow_tenant_preliminary') && flow_tenant_preliminary()))) {
            return '';
        }
        try {
            $tenantId = function_exists('flow_tenant_id') ? flow_tenant_id() : 1; // utan tenant.php finns bara tenant 1
        } catch (\Throwable) {
            return '';
        }
        // Det preliminära läget sätts först inne i flow_tenant_id(), så det måste kontrolleras igen efter valet.
        if (function_exists('flow_tenant_mode') && flow_tenant_mode()
            && function_exists('flow_tenant_preliminary') && flow_tenant_preliminary()) {
            return '';
        }
    }
    if ($tenantId < 1) {
        return '';
    }
    if ($tenantId === 1) {
        return $base;
    }

    return hash_hkdf('sha256', $base, 32, 'flowstack-pnr-hmac-v1|tenant:' . $tenantId);
}

/** HMAC-SHA256 av det normaliserade numret. Tom nyckel, okänd tenant eller ogiltig form ger tom sträng. */
function flow_contacts_sole_pnr_hmac(string $raw, ?int $tenantId = null): string
{
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($raw) : '';
    if ($digits === '') {
        return '';
    }
    $key = flow_contacts_sole_pnr_hmac_tenant_key($tenantId);
    if ($key === '') {
        return '';
    }

    return hash_hmac('sha256', $digits, $key);
}

/** Jämför lagrad HMAC med numret. Tenant >= 2 godtar även gamla formatet (installationsnyckeln direkt). Skrivning använder alltid nya nyckeln. */
function flow_contacts_sole_pnr_hmac_matches(string $raw, string $storedHmac, ?int $tenantId = null): bool
{
    $storedHmac = trim($storedHmac);
    if ($storedHmac === '') {
        return false;
    }
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($raw) : '';
    $base = flow_contacts_sole_pnr_hmac_key();
    $key = $digits === '' ? '' : flow_contacts_sole_pnr_hmac_tenant_key_from($base, $tenantId);
    if ($key === '') {
        return false; // ogiltigt nummer, okänd tenant eller saknad nyckel: ingen läsväg
    }
    if (hash_equals(hash_hmac('sha256', $digits, $key), $storedHmac)) {
        return true;
    }
    if ($key === $base) {
        return false; // tenant 1: ny och gammal nyckel är samma
    }

    return hash_equals(hash_hmac('sha256', $digits, $base), $storedHmac);
}
