<?php

declare(strict_types=1);

/**
 * Förberedelse av källor, ortuppslag och personnummer-hjälpare.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param list<array<string, mixed>> $items
 * @return array{items:list<array<string,mixed>>,skipped:int,skipped_internal:int,skipped_internal_sources:list<array{kind:string,id:string}>,skipped_nonperson:int,skipped_shared_phone:int,skipped_shared_email:int,unlinked:list<array{kind:string,id:string,reason:string}>}
 */
function flow_kontakt_prepare_sources(array $items): array
{
    $pending = [];
    $skipped = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $norm = flow_kontakt_normalize_person_name((string) ($item['name'] ?? ''), trim((string) ($item['city'] ?? '')));
        $item['name'] = $norm['name'];
        if ($norm['city'] !== '' && trim((string) ($item['city'] ?? '')) === '') {
            $item['city'] = flow_kontakt_city_name($norm['city']);
        }
        if (flow_kontakt_source_is_test($item)) {
            $skipped++;
            continue;
        }
        $pending[] = $item;
    }
    $rows = [];
    foreach ($pending as $item) {
        $rows[] = ['raw' => $item, 'clean' => flow_kontakt_sanitize_source($item)];
    }
    $shared = flow_kontakt_shared_channels(array_map(static fn(array $row): array => $row['clean'], $rows));
    $blockedPhones = array_fill_keys(array_merge(flow_kontakt_own_phones(), $shared['phones']), true);
    $sharedEmails = array_fill_keys($shared['emails'], true);
    $kept = [];
    $skippedInternal = 0;
    $skippedInternalSources = [];
    $skippedNonperson = 0;
    $skippedSharedPhone = 0;
    $skippedSharedEmail = 0;
    $unlinked = [];
    foreach ($rows as $row) {
        $clean = $row['clean'];
        $raw = is_array($row['raw'] ?? null) ? $row['raw'] : [];
        $phone = (string) ($clean['phone'] ?? '');
        if ($phone !== '' && isset($blockedPhones[$phone])) {
            $clean['phone'] = '';
            $skippedSharedPhone++;
        }
        $email = (string) ($clean['email'] ?? '');
        if ($email !== '' && isset($sharedEmails[$email])) {
            $clean['email'] = '';
            $skippedSharedEmail++;
        }
        if (flow_kontakt_source_is_staff($raw) || flow_kontakt_event_name((string) ($raw['name'] ?? '')) || flow_kontakt_address_is_fake($clean) || flow_kontakt_source_internal($clean)) {
            $skippedInternal++;
            $label = trim((string) ($raw['name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($raw['title'] ?? ''));
            }
            if (preg_match('/\d{6,}/', $label) === 1) {
                $label = '';
            }
            $skippedInternalSources[] = [
                'kind' => (string) ($raw['kind'] ?? ''),
                'id' => (string) ($raw['id'] ?? ''),
                'name' => $label,
            ];
            continue;
        }
        if (flow_kontakt_source_skip_nonperson($row['raw'], $clean)) {
            $skippedNonperson++;
            continue;
        }
        if (!flow_kontakt_source_usable($clean)) {
            $unlinked[] = [
                'kind' => (string) ($clean['kind'] ?? ''),
                'id' => (string) ($clean['id'] ?? ''),
                'reason' => 'tom',
            ];
            continue;
        }
        $kept[] = $clean;
    }
    return [
        'items' => $kept,
        'skipped' => $skipped,
        'skipped_internal' => $skippedInternal,
        'skipped_internal_sources' => $skippedInternalSources,
        'skipped_nonperson' => $skippedNonperson,
        'skipped_shared_phone' => $skippedSharedPhone,
        'skipped_shared_email' => $skippedSharedEmail,
        'unlinked' => $unlinked,
    ];
}

function flow_kontakt_lookup_budget(): float
{
    $override = $GLOBALS['_FLOW_KONTAKT_LOOKUP_BUDGET'] ?? null;
    if (is_int($override) || is_float($override) || (is_string($override) && is_numeric($override))) {
        return (float) $override;
    }
    return 2.0;
}

/**
 * Fyller postnummer där det saknas. Samma gata i olika orter slås inte ihop av uppslaget.
 * Budgeten gäller hela körningen. Träffar cachas på gata och ort.
 *
 * @param list<array<string, mixed>> $items
 * @return list<array<string, mixed>>
 */
function flow_kontakt_enrich_missing_postal(array $items): array
{
    $deadline = microtime(true) + flow_kontakt_lookup_budget();
    $cache = [];
    foreach ($items as $i => $item) {
        if (!empty($item['postal_invalid']) || (string) ($item['street_key'] ?? '') === '' || (string) ($item['postal'] ?? '') !== '') {
            continue;
        }
        $cacheKey = (string) $item['street_key'] . '|' . flow_kontakt_fold_text((string) ($item['city'] ?? ''));
        if (!array_key_exists($cacheKey, $cache)) {
            if (microtime(true) >= $deadline) {
                continue;
            }
            $cache[$cacheKey] = flow_kontakt_lookup_postort((string) ($item['street'] ?? ''), '');
        }
        $found = $cache[$cacheKey];
        if (!is_array($found) || (string) ($found['postal_code'] ?? '') === '') {
            continue;
        }
        $foundCity = flow_kontakt_city_name((string) ($found['city'] ?? ''));
        $haveCity = flow_kontakt_city_name((string) ($item['city'] ?? ''));
        if ($haveCity !== '' && $foundCity !== '' && flow_kontakt_fold_text($haveCity) !== flow_kontakt_fold_text($foundCity)) {
            continue;
        }
        $items[$i]['postal'] = (string) $found['postal_code'];
        if ($haveCity === '' && $foundCity !== '') {
            $items[$i]['city'] = $foundCity;
        }
        if (trim((string) ($item['fastighet'] ?? '')) === '' && trim((string) ($found['fastighetsbeteckning'] ?? '')) !== '') {
            $items[$i]['fastighet'] = trim((string) $found['fastighetsbeteckning']);
        }
    }
    return $items;
}

function flow_kontakt_pnr_valid(string $raw): bool
{
    return flow_norm_pnr($raw) !== '';
}

function flow_kontakt_pnr_mask(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($digits) === 12) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) < 6) {
        return '';
    }
    return substr($digits, 0, 6) . '-****';
}

function flow_kontakt_pnr_is_masked(string $raw): bool
{
    return str_contains($raw, '•') || str_contains($raw, '*');
}

function flow_kontakt_pnr_store(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || flow_kontakt_pnr_is_masked($raw)) {
        return '';
    }
    $digits = flow_norm_pnr($raw);
    if ($digits === '') {
        return '';
    }
    return substr($digits, 0, 8) . '-' . substr($digits, 8);
}

/**
 * @return array{postal_code:string,city:string,fastighetsbeteckning:string}
 */
function flow_kontakt_lookup_postort(string $street, string $postal = ''): array
{
    $empty = ['postal_code' => '', 'city' => '', 'fastighetsbeteckning' => ''];
    $street = trim($street);
    if ($street === '') {
        return $empty;
    }
    try {
        $stub = $GLOBALS['_FLOW_KONTAKT_POSTORT_LOOKUP'] ?? null;
        if (is_callable($stub)) {
            $found = $stub($street, $postal);
            return flow_kontakt_lookup_shape(is_array($found) ? $found : []);
        }

        unset($GLOBALS['_FLOW_LM_TIME_LOW_HIT']);
        $property = flow_contacts_property_lookup();
        // Cache per kund och adress (träff 90 dygn, miss 24 h). Bara det riktiga Lantmäteriet-uppslaget; stubbar och av-läge rörs inte.
        $cacheQuery = trim($street . ($postal !== '' ? ' ' . $postal : ''));
        $useCache = ($property instanceof FlowRotPropertyLookup || ($GLOBALS['_FLOW_LM_LOOKUP_CACHE'] ?? null) === true) && function_exists('flow_lm_cache_get');
        $cached = $useCache ? flow_lm_cache_get('postal_fill', $cacheQuery) : null;
        if (is_array($cached)) {
            return flow_kontakt_lookup_shape($cached['found'] ? $cached['data'] : []);
        }
        $failBefore = function_exists('flow_lm_net_fail_count') ? flow_lm_net_fail_count() : 0;
        $callsBefore = (int) ($GLOBALS['_FLOW_LM_SEARCH_CALLS'] ?? 0);
        $answeredBefore = function_exists('flow_lm_free_answered_count') ? flow_lm_free_answered_count() : 0;
        $found = $property->lookup($street, $postal);
        // Gjort anrop: betalt anrop räknat, eller fritexten svarade (inskrivningsläget räknar inte en tom träff som betald).
        $made = (int) ($GLOBALS['_FLOW_LM_SEARCH_CALLS'] ?? 0) > $callsBefore
            || (function_exists('flow_lm_free_answered_count') && flow_lm_free_answered_count() > $answeredBefore);
        if ($useCache && !$made && !isset($GLOBALS['_FLOW_LM_QUEUE_DEADLINE']) && trim((string) ($found['postal_code'] ?? '')) === '' && trim((string) ($found['fastighetsbeteckning'] ?? '')) === '') {
            $GLOBALS['_FLOW_LM_TIME_LOW_HIT'] = true; // inget nätanrop gjordes: märks som nekat så kontakten köas (inte inne i köns egen körning), aldrig cachad miss
        }
        if ($useCache && flow_lm_cache_run_clean($failBefore, $callsBefore, $answeredBefore)) {
            $hit = trim((string) ($found['postal_code'] ?? '')) !== '' || trim((string) ($found['fastighetsbeteckning'] ?? '')) !== '';
            flow_lm_cache_put('postal_fill', $cacheQuery, $hit, $hit ? [
                'postal_code' => (string) ($found['postal_code'] ?? ''),
                'city' => (string) ($found['city'] ?? ''),
                'fastighetsbeteckning' => (string) ($found['fastighetsbeteckning'] ?? ''),
            ] : []);
        }
        // Tidsbudgeten stoppade uppslaget (inte «hittades inte»): kontakten köas, annars blir ortuppslaget tomt för alltid.
        $ref = (string) ($GLOBALS['_FLOW_LM_CONTACT_REF'] ?? '');
        if ($ref !== '' && !empty($GLOBALS['_FLOW_LM_TIME_LOW_HIT']) && function_exists('flow_kontaktort_queue_add')) {
            flow_kontaktort_queue_add($ref);
        }

        return $found;
    } catch (Throwable) {
        return $empty;
    }
}

/** @param array<string, mixed> $found */
function flow_kontakt_lookup_shape(array $found): array
{
    return [
        'postal_code' => flow_kontakt_postal((string) ($found['postal_code'] ?? $found['postnummer'] ?? '')),
        'city' => trim((string) ($found['city'] ?? $found['ort'] ?? '')),
        'fastighetsbeteckning' => trim((string) ($found['fastighetsbeteckning'] ?? '')),
    ];
}
