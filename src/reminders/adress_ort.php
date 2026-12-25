<?php

declare(strict_types=1);

/**
 * Adress och ort: uppdelning, uppslag och ortscache (läsa).
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminder_strip_postnummer(string $text): string
{
    $text = preg_replace('/\b\d{3}\s?\d{2}\b/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s*,\s*,+/u', ',', $text) ?? $text;
    return trim($text, " \t\n\r\0\x0B,");
}

function flow_reminder_address_source(array $row): string
{
    $address = trim((string) ($row['address'] ?? ''));
    if ($address !== '') {
        return $address;
    }
    $title = trim((string) ($row['title'] ?? ''));
    if ($title === '') {
        return '';
    }
    if (function_exists('flow_ordrar_looks_like_street') && flow_ordrar_looks_like_street($title)) {
        return $title;
    }
    if (preg_match('/\d/u', $title) && !preg_match('/^\+?\d[\d\s-]{5,}$/u', $title)) {
        return $title;
    }
    return '';
}

/**
 * Påminnelsens egen gata, ort och postnummer, innan kontakten ritas över.
 *
 * @param array<string, mixed> $row
 * @return array{street:string,city:string,postal:string}
 */
function flow_reminder_own_place(array $row): array
{
    $address = trim((string) ($row['address'] ?? ''));
    $parts = flow_address_parts($address);
    $street = $parts['street'] !== '' ? $parts['street'] : ($address !== '' ? flow_reminder_street($address) : '');
    $city = $parts['city'] !== '' ? $parts['city'] : flow_address_town(trim((string) ($row['ort'] ?? '')));
    $postal = $parts['postal'] !== '' ? $parts['postal'] : trim((string) ($row['postal'] ?? ''));

    return ['street' => $street, 'city' => $city, 'postal' => $postal];
}

/** Påminnelsens gata behålls. Platshållarkontaktens ort blir regionetiketten. */
function flow_reminder_placeholder_sheet_address(array $row): string
{
    $label = flow_address_town('gissad region');
    $street = flow_reminder_own_place($row)['street'];

    return $street !== '' ? $street . ', ' . $label : $label;
}

/** Påminnelsens postnummer följer med bara när gata och ort är samma som kontaktens. */
function flow_reminder_postal_if_same_place(string $contactStreet, string $contactCity, string $reminderStreet, string $reminderCity, string $reminderPostal): string
{
    $reminderPostal = trim($reminderPostal);
    if ($reminderPostal === '') {
        return '';
    }
    $streetKey = static function (string $value): string {
        return function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($value) : mb_strtolower(trim($value), 'UTF-8');
    };
    $cityKey = static function (string $value): string {
        if (function_exists('flow_kontakt_city_key')) {
            return flow_kontakt_city_key($value);
        }

        return function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($value) : mb_strtolower(trim($value), 'UTF-8');
    };
    $leftStreet = $streetKey($contactStreet);
    $rightStreet = $streetKey($reminderStreet);
    $leftCity = $cityKey($contactCity);
    $rightCity = $cityKey($reminderCity);
    if ($leftStreet === '' || $leftStreet !== $rightStreet || $leftCity === '' || $leftCity !== $rightCity) {
        return '';
    }

    return $reminderPostal;
}

function flow_reminder_street(string $address): string
{
    $address = flow_reminder_strip_postnummer($address);
    if ($address === '') {
        return '';
    }
    if (str_contains($address, ',')) {
        return trim((string) explode(',', $address, 2)[0]);
    }
    if (preg_match('/^(.+?\s+\d+\w*)\s+(\p{Lu}[\p{L}-]+(?:\s+\p{Lu}[\p{L}-]+)?)$/u', $address, $m)) {
        return trim($m[1]);
    }
    return $address;
}

/** Ort med versal, utan «Sverige». Känd ort från kontakter vinner. */
function flow_address_town(string $town): string
{
    $town = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($town) : trim($town);
    $town = trim($town, " ,");
    if ($town === '') {
        return '';
    }
    if (function_exists('flow_kontakt_place_canon')) {
        $canon = flow_kontakt_place_canon($town);
        if ($canon !== '') {
            return $canon;
        }
    }
    return mb_convert_case($town, MB_CASE_TITLE, 'UTF-8');
}

/**
 * Gata, postnummer och ort. Visningen är «Gata nr, Ort» utan land och utan postnummer.
 *
 * @return array{street:string,postal:string,city:string,display:string,name:string}
 */
function flow_address_parts(string $raw): array
{
    $empty = ['street' => '', 'postal' => '', 'city' => '', 'display' => '', 'name' => ''];
    $raw = function_exists('flow_address_repair_number') ? flow_address_repair_number($raw) : trim($raw);
    if ($raw === '') {
        return $empty;
    }
    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($raw)
        : ['street' => $raw, 'postal' => '', 'city' => ''];
    $city = flow_address_town((string) ($parsed['city'] ?? ''));
    $street = trim((string) ($parsed['street'] ?? ''));
    $street = preg_replace('/\s*,?\s*(?:sverige|sweden|suede|suède)\s*$/iu', '', $street) ?? $street;
    $street = trim($street, " ,");
    if ($city !== '' && preg_match('/,\s*' . preg_quote($city, '/') . '\s*$/iu', $street) === 1) {
        $street = trim((string) preg_replace('/,\s*' . preg_quote($city, '/') . '\s*$/iu', '', $street), " ,");
    }
    $display = $street;
    if ($city !== '') {
        $display = $street === '' ? $city : $street . ', ' . $city;
    }
    return [
        'street' => $street,
        'postal' => (string) ($parsed['postal'] ?? ''),
        'city' => $city,
        'display' => $display,
        'name' => trim((string) ($parsed['name'] ?? '')),
    ];
}

function flow_reminder_parse_city(string $address): string
{
    $clean = flow_reminder_strip_postnummer($address);
    if ($clean === '') {
        return '';
    }
    $street = flow_reminder_street($address);
    if (str_contains($clean, ',')) {
        $parts = array_values(array_filter(array_map('trim', explode(',', $clean)), static fn(string $p): bool => $p !== ''));
        $last = $parts !== [] ? (string) $parts[count($parts) - 1] : '';
        if ($last !== '' && $last !== $street && !preg_match('/\d/u', $last)) {
            return $last;
        }
    }
    if (preg_match('/^.+?\s+\d+\w*\s+(\p{Lu}[\p{L}-]+(?:\s+\p{Lu}[\p{L}-]+)?)$/u', $clean, $m)) {
        $city = trim($m[1]);
        if ($city !== '' && $city !== $street) {
            return $city;
        }
    }
    return '';
}

function flow_reminder_lookup_city(string $query, array $row = []): string
{
    $query = trim($query);
    if ($query === '') {
        return '';
    }
    $stub = $GLOBALS['_FLOW_REMINDER_CITY_LOOKUP'] ?? null;
    if (is_callable($stub)) {
        return trim((string) $stub($query));
    }
    if (function_exists('flow_address_extract')) {
        $parts = function_exists('flow_address_parts') ? flow_address_parts($query) : ['street' => $query, 'city' => '', 'postal' => ''];
        $company = function_exists('flow_reminder_company') ? flow_reminder_company($row) : '';
        $started = microtime(true);
        $result = flow_address_extract([
            'company' => $company,
            'street' => (string) ($parts['street'] ?? '') !== '' ? (string) $parts['street'] : $query,
            'city' => (string) ($parts['city'] ?? ''),
            'postal' => (string) ($parts['postal'] ?? '') !== '' ? (string) $parts['postal'] : (string) ($row['postal'] ?? ''),
            'name' => (string) ($row['customer_name'] ?? ''),
            'thread_id' => (string) ($row['thread_id'] ?? ''),
            'no_defer' => true, // påminnelser har egen tidsbox och egna jobb; tom ort får aldrig tolkas som svar
        ]);
        flow_reminder_log_slow('ort', microtime(true) - $started, flow_reminder_ort_mode());
        return (string) ($result['city'] ?? '');
    }
    if (!function_exists('flow_ordrar_address_lookup')) {
        return '';
    }
    try {
        $found = flow_ordrar_address_lookup($query);
    } catch (Throwable) {
        return '';
    }
    return flow_reminder_parse_city((string) ($found['address'] ?? ''));
}

function flow_reminder_resolve_city(array $row, bool $lookup = true): string
{
    $source = flow_reminder_address_source($row);
    $parsed = flow_reminder_parse_city($source);
    $company = function_exists('flow_reminder_company') ? flow_reminder_company($row) : '';
    if ($parsed !== '' && $company !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($company, $parsed) === 'outside') {
        $parsed = '';
    }
    if ($parsed !== '') {
        return $parsed;
    }
    $saved = array_key_exists('ort', $row) && $row['ort'] !== null ? trim((string) $row['ort']) : '';
    if ($saved !== '' && !($company !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($company, $saved) === 'outside')) {
        return $saved;
    }
    if (!$lookup || $source === '') {
        return '';
    }
    // Hela uppslaget (gatan och namnet) inom en tidsbox. Nätanropen tar tiden som är kvar.
    return flow_reminder_ort_timebox(static function () use ($source, $row): string {
        $city = flow_reminder_lookup_city($source, $row);
        if ($city !== '') {
            return $city;
        }
        $name = trim((string) ($row['customer_name'] ?? ''));

        return $name !== '' ? flow_reminder_lookup_city(trim($name . ' ' . $source), $row) : '';
    });
}

/**
 * Ort vid sparning. Adressen och den sparade cachen räcker när de träffar.
 * Ett nätuppslag (ArcGIS, grok, Lantmäteriet) väntar inte på svaret: det körs
 * efter fastcgi_finish_request, annars av tickens flow_reminders_tick_one_ort.
 * En redan sparad ort skrivs inte över med tomt när uppslaget skjuts upp.
 */
function flow_reminder_city_for_save(array $probe): string
{
    $city = flow_reminder_resolve_city($probe, false);
    if ($city !== '') {
        return $city;
    }
    $cached = flow_reminder_ort_cache_get(flow_reminder_ort_cache_key($probe));
    if ($cached !== null) {
        return $cached;
    }
    $stub = $GLOBALS['_FLOW_REMINDER_CITY_LOOKUP'] ?? null;
    $network = function_exists('flow_address_extract_network') && flow_address_extract_network();
    if (is_callable($stub) || !$network) {
        return flow_reminder_resolve_city($probe, true);
    }
    flow_reminder_ort_after_response((int) ($probe['id'] ?? 0), $probe);

    return '';
}

/**
 * Ett uppslag efter att klienten fått svaret. Utan fastcgi_finish_request
 * lämnas raden, och tick fyller en saknad ort per varv.
 */
function flow_reminder_ort_after_response(int $id, array $probe): void
{
    if ($id <= 0 || !flow_background_enabled()) {
        return;
    }
    $GLOBALS['_FLOW_ORT_AFTER'] = ['id' => $id, 'probe' => $probe];
    if (!empty($GLOBALS['_FLOW_ORT_AFTER_ARMED'])) {
        return;
    }
    $GLOBALS['_FLOW_ORT_AFTER_ARMED'] = true;
    register_shutdown_function(static function (): void {
        $job = $GLOBALS['_FLOW_ORT_AFTER'] ?? null;
        unset($GLOBALS['_FLOW_ORT_AFTER']);
        if (!is_array($job)) {
            return;
        }
        $flushed = function_exists('fastcgi_finish_request') && @fastcgi_finish_request();
        if (!$flushed) {
            return;
        }
        if (function_exists('flow_release_session')) {
            flow_release_session();
        }
        $id = (int) ($job['id'] ?? 0);
        $probe = is_array($job['probe'] ?? null) ? $job['probe'] : [];
        if ($id <= 0) {
            return;
        }
        try {
            $prev = flow_reminder_ort_lookup_budget();
            flow_reminder_ort_lookup_budget(1);
            $prevMode = flow_reminder_ort_mode_set('efter_svar');
            try {
                $city = flow_reminder_cached_city($probe);
            } finally {
                flow_reminder_ort_mode_set($prevMode);
                flow_reminder_ort_lookup_budget($prev);
            }
            if ($city === '') {
                return;
            }
            $store = flow_store();
            $fresh = $store->getReminder($id);
            if (!is_array($fresh) || trim((string) ($fresh['ort'] ?? '')) !== '') {
                return;
            }
            $fields = [
                'ort' => $city,
                'updated_at' => (string) ($fresh['updated_at'] ?? flow_now()),
            ];
            $last = $GLOBALS['_FLOW_ADDRESS_EXTRACT_LAST'] ?? null;
            if (is_array($last) && trim((string) ($fresh['postal'] ?? '')) === '' && (string) ($last['postal'] ?? '') !== '' && (string) ($last['city'] ?? '') === $city) {
                $fields['postal'] = (string) $last['postal'];
            }
            $store->saveReminder($id, $fields);
        } catch (Throwable) {
        }
    });
}

function flow_reminder_ensure_ort(FlowStore $store, array $row): array
{
    $source = flow_reminder_address_source($row);
    $parsed = flow_reminder_parse_city($source);
    $company = function_exists('flow_reminder_company') ? flow_reminder_company($row) : '';
    if ($parsed !== '' && $company !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($company, $parsed) === 'outside') {
        $parsed = '';
    }
    $hasOrt = array_key_exists('ort', $row) && $row['ort'] !== null;
    $saved = $hasOrt ? trim((string) $row['ort']) : null;
    if ($saved !== null && $saved !== '' && $company !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($company, $saved) === 'outside') {
        $saved = null;
        $hasOrt = false;
    }
    $city = $parsed !== '' ? $parsed : (string) ($saved ?? '');
    if ($parsed === '' && $saved === null && $source !== '') {
        $city = flow_reminder_cached_city($row);
    }
    if ($hasOrt && $saved === $city) {
        $row['ort'] = $city;
        return $row;
    }
    $row['ort'] = $city;
    $last = $GLOBALS['_FLOW_ADDRESS_EXTRACT_LAST'] ?? null;
    if (is_array($last) && trim((string) ($row['postal'] ?? '')) === '' && (string) ($last['postal'] ?? '') !== '' && (string) ($last['city'] ?? '') === $city) {
        $row['postal'] = (string) $last['postal'];
    }
    return $row;
}

/**
 * Listan och dess ajax ska inte skanna ort_-nycklar. Tick får göra det.
 */
function flow_reminder_ort_skip_key_scan(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_PAGE_REQUEST'])) {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));

    return in_array($intent, ['sync', 'more', 'page', 'pulse'], true);
}

function flow_reminder_ort_cache_path(): string
{
    return flow_data_dir() . '/reminder-ort-cache.json';
}

function flow_reminder_ort_cache_key(array $row): string
{
    $source = flow_reminder_address_source($row);
    $name = trim((string) ($row['customer_name'] ?? ''));
    $raw = $source . '|' . $name;
    $raw = function_exists('mb_strtolower') ? mb_strtolower($raw, 'UTF-8') : strtolower($raw);
    return sha1($raw);
}

/**
 * Sparade ortuppslag (adress → ort). Tom sträng = hittades inte.
 *
 * @return array<string, array{c:string,t:int}>
 */
function flow_reminder_ort_cache_read(): array
{
    if (isset($GLOBALS['_FLOW_REMINDER_ORT_CACHE']) && is_array($GLOBALS['_FLOW_REMINDER_ORT_CACHE'])) {
        return $GLOBALS['_FLOW_REMINDER_ORT_CACHE'];
    }
    $data = [];
    if (!function_exists('flow_biz_doc_load')) {
        require_once dirname(__DIR__) . '/biz_doc_store.php';
    }
    // Utan SQL är cachen tom: ingen fil läses (körläge har ingen JSON på disk).
    $decoded = function_exists('flow_biz_doc_use_sql') && flow_biz_doc_use_sql('reminder_ort_cache')
        ? flow_biz_doc_load('reminder_ort_cache')
        : null;
    if (is_array($decoded)) {
        foreach ($decoded as $key => $item) {
            if (is_string($key) && is_array($item) && isset($item['c'], $item['t'])) {
                $data[$key] = ['c' => (string) $item['c'], 't' => (int) $item['t']];
            }
        }
    }
    // Sidvisning och listans ajax (sync, more, page, pulse) läser det samlade
    // dokumentet. LIKE över alla ort_-rader hör hemma på tick, inte på en poll (B-023).
    // Uppslagsbudget 0 ska inte skanna ort_-nycklarna den heller.
    $ortBudget = (int) ($GLOBALS['_FLOW_REMINDER_ORT_BUDGET'] ?? FLOW_REMINDER_ORT_LOOKUPS_PER_REQUEST);
    if (!flow_reminder_ort_skip_key_scan() && $ortBudget > 0 && function_exists('flow_biz_doc_use_sql') && flow_biz_doc_use_sql('reminder_ort_cache') && function_exists('flow_biz_doc_store_pdo')) {
        $GLOBALS['_FLOW_REMINDER_ORT_LIKE'] = (int) ($GLOBALS['_FLOW_REMINDER_ORT_LIKE'] ?? 0) + 1;
        $pdo = flow_biz_doc_store_pdo();
        if ($pdo instanceof PDO) {
            try {
                foreach (ReminderRepository::ortKeyRows($pdo) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $docKey = (string) ($row['doc_key'] ?? '');
                    if (!str_starts_with($docKey, 'ort_')) {
                        continue;
                    }
                    $item = json_decode((string) ($row['payload'] ?? ''), true);
                    $cacheKey = substr($docKey, 4);
                    if ($cacheKey !== '' && is_array($item) && isset($item['c'], $item['t'])) {
                        $data[$cacheKey] = ['c' => (string) $item['c'], 't' => (int) $item['t']];
                    }
                }
            } catch (Throwable) {
                // Hela dokumentet ovan räcker om per-nyckel-raderna saknas.
            }
        }
    }
    $GLOBALS['_FLOW_REMINDER_ORT_CACHE'] = $data;
    return $data;
}

/** null = okänt eller för gammalt, '' = hittades inte nyligen. */
function flow_reminder_ort_cache_get(string $key, ?int $now = null): ?string
{
    $cache = flow_reminder_ort_cache_read();
    if (!isset($cache[$key])) {
        return null;
    }
    $item = $cache[$key];
    if ($item['c'] !== '') {
        return $item['c'];
    }
    $now ??= time();
    return ($now - (int) $item['t']) < FLOW_REMINDER_ORT_MISS_TTL ? '' : null;
}
