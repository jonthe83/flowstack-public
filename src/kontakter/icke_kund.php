<?php

declare(strict_types=1);

/**
 * Källor som inte är kunder: engångs, personal, domäner och skäl.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Skräp, testdata eller personal. Samma personalregel som kopplingen. */
function flow_kontakt_source_is_disposable(array $item): bool
{
    return flow_kontakt_source_is_test($item) || flow_kontakt_source_is_staff($item);
}

/** Personnummer på kontakten själv. En sådan kontakt tas aldrig bort. */
function flow_kontakt_row_has_personnummer(array $row): bool
{
    if (trim((string) ($row['personnummer'] ?? '')) !== '') {
        return true;
    }
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (is_array($owner) && trim((string) ($owner['personnummer'] ?? '')) !== '') {
            return true;
        }
    }
    return false;
}

/** Kontakten själv är personal enligt samma regel som en källa. */
function flow_kontakt_row_is_staff(array $row): bool
{
    $item = ['name' => '', 'email' => '', 'phone' => ''];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($item['name'] === '' || !empty($owner['contact'])) {
            $item['name'] = $name;
            $item['email'] = (string) ($owner['email'] ?? '');
            $item['phone'] = (string) ($owner['phone'] ?? '');
        }
    }
    return $item['name'] !== '' && flow_kontakt_source_is_staff($item);
}

/**
 * Samma hopp som kopplingen lägger i skipped_internal:
 * personal, händelsenamn, fejkadress eller intern plats.
 */
function flow_kontakt_source_is_skipped_internal(array $item): bool
{
    if (flow_kontakt_source_is_staff($item) || flow_kontakt_event_name((string) ($item['name'] ?? ''))) {
        return true;
    }
    $clean = flow_kontakt_sanitize_source($item);
    return flow_kontakt_address_is_fake($clean) || flow_kontakt_source_internal($clean);
}

/** @return list<string> */
function flow_kontakt_configured_domains(string $key): array
{
    $raw = [];
    if (function_exists('flow_config')) {
        $app = flow_config();
        $raw = $app[$key] ?? ($app['kontakter'][$key] ?? []);
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $dom) {
        $dom = mb_strtolower(trim((string) $dom));
        $dom = ltrim($dom, '@');
        if ($dom !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $dom) === 1) {
            $out[] = $dom;
        }
    }
    return array_values(array_unique($out));
}

function flow_kontakt_email_domain(string $email): string
{
    $email = flow_kontakt_email($email);
    if (!str_contains($email, '@')) {
        return '';
    }
    return mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
}

function flow_kontakt_domain_matches(string $domain, array $list): bool
{
    foreach ($list as $blocked) {
        if ($domain === $blocked || str_ends_with($domain, '.' . $blocked)) {
            return true;
        }
    }
    return false;
}

/** Demo Energi Huvudkontor, Demo Energi Filial och formuläravsändare. En e-postadress är inget av det. */
function flow_kontakt_brand_or_form_name(string $name): bool
{
    if (flow_kontakt_name_is_email($name)) {
        return false;
    }
    $fold = flow_kontakt_fold_text($name);
    if ($fold === '') {
        return false;
    }
    $brand = flow_kontakt_ext('kontakt_brand_pattern', '');
    if (is_string($brand) && $brand !== '' && preg_match($brand, $fold) === 1) {
        return true;
    }
    return flow_kontakt_platform_name($name);
}

/**
 * Personal som bara ska ligga kvar när en riktig kund är kopplad.
 * Förnamn och efternamn från config, plus de korta personalnamnen.
 */
function flow_kontakt_named_staff(string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    if (flow_kontakt_source_is_staff(['name' => $name, 'email' => '', 'phone' => ''])) {
        return true;
    }
    $fold = flow_kontakt_fold_text($name);
    if ($fold === 'sam l') {
        return true;
    }
    $tokens = flow_kontakt_name_tokens($name);
    return in_array('demo', $tokens, true) || in_array('Demo', $tokens, true);
}

/**
 * Leverantör, nyhetsbrev, eget varumärke, formulär eller intern händelse.
 * Tom sträng när kontakten kan vara en kund.
 */
function flow_kontakt_noncustomer_reason(array $row): string
{
    $email = flow_kontakt_row_email($row);
    $domain = flow_kontakt_email_domain($email);
    $local = str_contains($email, '@') ? (string) strstr($email, '@', true) : '';
    $hay = $domain . ' ' . $local;
    if ($hay !== ' ' && preg_match('/newsletter|nyhetsbrev|noreply|no-reply|donotreply|do-not-reply/', $hay) === 1) {
        return 'newsletter';
    }
    $blocked = array_merge(
        flow_kontakt_configured_domains('import_supplier_domains'),
        flow_kontakt_configured_domains('kontakter_exclude_domains')
    );
    if ($domain !== '' && flow_kontakt_domain_matches($domain, $blocked)) {
        return 'supplier';
    }
    $name = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $candidate = trim((string) ($owner['name'] ?? ''));
        if ($candidate !== '' && ($name === '' || !empty($owner['contact']))) {
            $name = $candidate;
        }
    }
    if (flow_kontakt_brand_or_form_name($name)) {
        return 'brand';
    }
    if (flow_kontakt_event_name($name) || flow_kontakt_text_is_internal($name)) {
        return 'event';
    }
    if ($local !== '' && preg_match('/products|sam/', $local) === 1) {
        return 'test';
    }
    return '';
}

/**
 * @param list<array<string, mixed>> $sources
 */
function flow_kontakt_sources_are_internal(array $sources): bool
{
    if ($sources === []) {
        return true;
    }
    foreach ($sources as $source) {
        if (!is_array($source)) {
            continue;
        }
        $kind = (string) ($source['kind'] ?? '');
        if (in_array($kind, ['reminder', 'order', 'booking'], true)) {
            if (!flow_kontakt_source_is_disposable($source) && !flow_kontakt_source_is_skipped_internal($source)) {
                return false;
            }
            continue;
        }
        if ($kind === 'inbox') {
            $internal = flow_kontakt_source_is_staff($source)
                || flow_kontakt_source_is_skipped_internal($source)
                || flow_kontakt_brand_or_form_name((string) ($source['name'] ?? ''))
                || flow_kontakt_event_name((string) ($source['name'] ?? ''))
                || flow_kontakt_text_is_internal((string) ($source['name'] ?? ''));
            if (!$internal) {
                return false;
            }
        }
    }
    return true;
}

/** Visningsnamnet på kontaktpersonen. Tomt när ingen ägare har namn. */
function flow_kontakt_row_display_name(array $row): string
{
    $name = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $candidate = trim((string) ($owner['name'] ?? ''));
        if ($candidate !== '' && ($name === '' || !empty($owner['contact']))) {
            $name = $candidate;
        }
    }
    return $name;
}

/** Varje ägarnamn är ett bolag. En person, eller bara en e-postadress, räknas inte. */
function flow_kontakt_row_company_without_person(array $row): bool
{
    $saw = false;
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '' || flow_kontakt_name_is_email($name)) {
            continue;
        }
        if (flow_kontakt_obvious_company_name($name)) {
            $saw = true;
            continue;
        }
        return false;
    }
    return $saw;
}
