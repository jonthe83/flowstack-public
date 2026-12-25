<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AddressRepository.php';
require_once __DIR__ . '/ExtractIntegration.php';


/**
 * Ort och postnummer från formulär eller mejl till kontakt och påminnelse.
 * En känd ort utanför bolagets område godkänns aldrig automatiskt.
 * Ifyllnad sker bara inom bolagets län (FLOW Stockholms län, BRANCH Skåne län).
 * Källor i ordning: formulär, postnummer till ort, geokod, gratis Referens
 * Uppslag Adress (Inskrivning används inte), sist Grok utan sökning som reserv.
 * Tomt är bättre än en gissning.
 */

const FLOW_ADDRESS_LM_RATIO = 1;

const FLOW_ADDRESS_LM_DAILY_MAX = 200;


/** @return array{city:string,postal:string,source:string,certain:bool,review:bool,label:string,trace:list<string>,lm_locked:bool} */
function flow_address_extract_empty(): array
{
    return [
        'city' => '',
        'postal' => '',
        'source' => '',
        'certain' => false,
        'review' => false,
        'label' => '',
        'lm_denied' => false,
        'trace' => [],
        'lm_locked' => false,
    ];
}


function flow_address_extract_network(): bool
{
    if (array_key_exists('_FLOW_ADDRESS_EXTRACT_NETWORK', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_ADDRESS_EXTRACT_NETWORK'];
    }
    if (PHP_SAPI === 'cli') {
        return false;
    }
    if (function_exists('flow_ordrar_external_live') && !flow_ordrar_external_live()) {
        return false;
    }
    return true;
}


function flow_address_fold(string $value): string
{
    $value = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($value) : trim($value);
    if (function_exists('flow_kontakt_fold_text')) {
        return flow_kontakt_fold_text($value);
    }
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}


function flow_address_company(string $raw): string
{
    if (!function_exists('flow_normalize_company')) {
        return '';
    }
    return flow_normalize_company($raw) ?? '';
}


/** Kundens del av kontaktkodens områdesdata för ett bolag (kroken `templates[kontakt_region]`), tom för kund utan. */
function flow_address_region_data(string $company): array
{
    $data = function_exists('flow_kontakt_ext') ? flow_kontakt_ext('kontakt_region', [], $company) : [];
    return is_array($data) ? $data : [];
}


/** @return list<array{0:int,1:int}> */
function flow_address_postal_ranges(string $company): array
{
    $ranges = flow_address_region_data($company)['postal_ranges'] ?? [];
    return is_array($ranges) ? array_values($ranges) : [];
}


/** @return array<string, string> fold => visningsnamn */
function flow_address_region_cities(string $company): array
{
    static $cache = [];
    $cacheKey = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . '|' . $company;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $names = flow_address_region_data($company)['cities'] ?? [];
    $out = [];
    foreach ($names as $name) {
        $out[flow_address_fold($name)] = $name;
    }
    $cache[$cacheKey] = $out;
    return $out;
}


/** @return list<string> orter, postnummer eller intervall från config och SQL */
function flow_address_extra_tokens(string $company): array
{
    $tokens = [];
    if (function_exists('flow_config')) {
        $cfg = flow_config();
        $block = is_array($cfg['address_extract']['extra'][$company] ?? null) ? $cfg['address_extract']['extra'][$company] : [];
        foreach ($block as $item) {
            $text = trim((string) $item);
            if ($text !== '') {
                $tokens[] = $text;
            }
        }
    }
    $pdo = flow_address_extract_pdo();
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $raw = flow_settings_value($pdo, $driver, 'address_extract_extra_' . $company);
        if (is_string($raw) && $raw !== '') {
            foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $item) {
                $text = trim((string) $item);
                if ($text !== '') {
                    $tokens[] = $text;
                }
            }
        }
    }
    return $tokens;
}


function flow_address_postal_digits(string $raw): string
{
    if (function_exists('flow_kontakt_postal')) {
        $postal = flow_kontakt_postal($raw);
        if ($postal !== '') {
            return $postal;
        }
    }
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    return preg_match('/^\d{5}$/', $digits) === 1 ? $digits : '';
}


/** inside, outside eller unknown. Tom sträng är empty. */
function flow_address_postal_kind(string $company, string $postal): string
{
    $company = flow_address_company($company);
    $digits = flow_address_postal_digits($postal);
    if ($company === '' || $digits === '') {
        return $digits === '' ? 'empty' : 'unknown';
    }
    $n = (int) $digits;
    foreach (flow_address_postal_ranges($company) as $range) {
        if ($n >= $range[0] && $n <= $range[1]) {
            return 'inside';
        }
    }
    foreach (flow_address_extra_tokens($company) as $token) {
        if (preg_match('/^(\d{5})\s*-\s*(\d{5})$/', $token, $m) === 1) {
            if ($n >= (int) $m[1] && $n <= (int) $m[2]) {
                return 'inside';
            }
            continue;
        }
        if (flow_address_postal_digits($token) === $digits) {
            return 'inside';
        }
    }
    return 'outside';
}


/** inside, outside, unknown eller empty. Okänd text är inte en ort utanför området. */
function flow_address_city_kind(string $company, string $city): string
{
    $company = flow_address_company($company);
    $clean = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : trim($city);
    if ($company === '' || $clean === '') {
        return $clean === '' ? 'empty' : 'unknown';
    }
    $fold = flow_address_fold($clean);
    $regions = flow_address_region_cities($company);
    if (isset($regions[$fold])) {
        return 'inside';
    }
    if (function_exists('flow_kontakt_postal_towns') && function_exists('flow_kontakt_city_fold')) {
        $mun = (string) (flow_kontakt_postal_towns()[flow_kontakt_city_fold($clean)] ?? '');
        if ($mun !== '' && isset($regions[flow_address_fold($mun)])) {
            return 'inside';
        }
    }
    foreach (flow_address_extra_tokens($company) as $token) {
        if (preg_match('/^\d{5}/', $token) === 1) {
            continue;
        }
        if (flow_address_fold($token) === $fold) {
            return 'inside';
        }
    }
    $canon = function_exists('flow_kontakt_place_canon') ? flow_kontakt_place_canon($clean) : '';
    if ($canon !== '' || (function_exists('flow_kontakt_postal_towns') && function_exists('flow_kontakt_city_fold') && isset(flow_kontakt_postal_towns()[flow_kontakt_city_fold($clean)]))) {
        return 'outside';
    }
    return 'unknown';
}


function flow_address_city_title(string $city): string
{
    $city = trim(preg_replace('/\s+/u', ' ', $city) ?? $city);
    if ($city === '') {
        return '';
    }
    $parts = preg_split('/([\s-]+)/u', $city, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $out = '';
    foreach ($parts as $part) {
        if ($part === '' || preg_match('/^[\s-]+$/u', $part) === 1) {
            $out .= $part;
            continue;
        }
        $first = function_exists('mb_substr') ? mb_substr($part, 0, 1, 'UTF-8') : substr($part, 0, 1);
        $rest = function_exists('mb_substr') ? mb_substr($part, 1, null, 'UTF-8') : substr($part, 1);
        $upper = function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);
        $lower = function_exists('mb_strtolower') ? mb_strtolower($rest, 'UTF-8') : strtolower($rest);
        $out .= $upper . $lower;
    }
    return $out;
}


function flow_address_city_label(string $company, string $city): string
{
    $company = flow_address_company($company);
    $clean = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : trim($city);
    $clean = flow_address_city_title($clean);
    if ($clean === '') {
        return '';
    }
    $regions = flow_address_region_cities($company);
    $fold = flow_address_fold($clean);
    if (isset($regions[$fold])) {
        return $regions[$fold];
    }
    if (function_exists('flow_kontakt_place_canon')) {
        $canon = flow_kontakt_place_canon($clean);
        if ($canon !== '') {
            return $canon;
        }
    }
    return $clean;
}


/** Länet för uppslaget: kundens `county`, annars hela regionen. Tomt när kunden saknar område. */
function flow_address_county_data(string $company): array
{
    $data = flow_address_region_data($company);
    $county = is_array($data['county'] ?? null) ? $data['county'] : $data;
    return [
        'postal_ranges' => is_array($county['postal_ranges'] ?? null) ? array_values($county['postal_ranges']) : [],
        'cities' => is_array($county['cities'] ?? null) ? array_values($county['cities']) : [],
    ];
}


function flow_address_city_in_county(string $company, string $city): bool
{
    $clean = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : trim($city);
    if ($clean === '') {
        return false;
    }
    $folds = [];
    foreach (flow_address_county_data($company)['cities'] as $name) {
        $folds[flow_address_fold((string) $name)] = true;
    }
    if (isset($folds[flow_address_fold($clean)])) {
        return true;
    }
    if (function_exists('flow_kontakt_postal_towns') && function_exists('flow_kontakt_city_fold')) {
        $mun = (string) (flow_kontakt_postal_towns()[flow_kontakt_city_fold($clean)] ?? '');
        return $mun !== '' && isset($folds[flow_address_fold($mun)]);
    }
    return false;
}


function flow_address_postal_in_county(string $company, string $postal): bool
{
    $digits = flow_address_postal_digits($postal);
    if ($digits === '') {
        return false;
    }
    foreach (flow_address_county_data($company)['postal_ranges'] as $range) {
        if ((int) $digits >= (int) $range[0] && (int) $digits <= (int) $range[1]) {
            return true;
        }
    }
    return false;
}


/** Sant när varje ifyllt värde (ort, postnummer) ligger i bolagets län. Okänd ort räknas som utanför. Kund utan område: alltid sant. */
function flow_address_in_county(string $company, string $city, string $postal): bool
{
    $data = flow_address_county_data($company);
    if ($data['cities'] === [] && $data['postal_ranges'] === []) {
        return true;
    }
    if (trim($city) !== '' && !flow_address_city_in_county($company, $city)) {
        return false;
    }
    if (trim($postal) !== '' && !flow_address_postal_in_county($company, $postal)) {
        return false;
    }
    return trim($city) !== '' || trim($postal) !== '';
}


/** @return array{0:float,1:float,2:float,3:float} xmin, ymin, xmax, ymax */
function flow_address_bbox(string $company): array
{
    $box = flow_address_region_data($company)['bbox'] ?? null;
    // Utan kundens område: hela Sverige.
    return is_array($box) && count($box) === 4 ? [(float) $box[0], (float) $box[1], (float) $box[2], (float) $box[3]] : [10.9, 55.3, 24.2, 69.1];
}


function flow_address_in_bbox(string $company, float $lon, float $lat): bool
{
    [$xmin, $ymin, $xmax, $ymax] = flow_address_bbox($company);
    return $lon >= $xmin && $lon <= $xmax && $lat >= $ymin && $lat <= $ymax;
}


/**
 * @param array<string, mixed> $in
 * @return array{city:string,postal:string,source:string,certain:bool,review:bool,label:string,trace:list<string>,lm_locked:bool}
 */
function flow_address_extract(array $in): array
{
    $company = flow_address_company((string) ($in['company'] ?? ''));
    $street = trim((string) ($in['street'] ?? ''));
    $name = trim((string) ($in['name'] ?? ''));
    $cityIn = trim((string) ($in['city'] ?? ''));
    $postalIn = flow_address_postal_digits((string) ($in['postal'] ?? ''));
    $threadId = trim((string) ($in['thread_id'] ?? ''));
    $out = flow_address_extract_empty();
    if ($company === '') {
        $out['city'] = $cityIn;
        $out['postal'] = $postalIn;
        return $out;
    }
    if (empty($in['quota_counted'])) { // efter-svaret-jobbet räknades redan i requesten (ett verkligt uppslag, en räkning)
        flow_address_quota_begin();
    }
    $trace = ['form'];
    $cityKind = flow_address_city_kind($company, $cityIn);
    $postalKind = flow_address_postal_kind($company, $postalIn);
    $sawOutside = $cityKind === 'outside' || $postalKind === 'outside';
    $formCity = '';
    if ($cityKind === 'inside') {
        $formCity = flow_address_city_label($company, $cityIn);
    } elseif ($cityKind === 'unknown') {
        $formCity = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($cityIn) : $cityIn;
    }
    $formPostal = $postalKind === 'inside' ? $postalIn : '';
    if ($formCity !== '' && $formPostal !== '') {
        return flow_address_extract_hit($out, $formCity, $formPostal, 'form', $trace, $threadId, false, $company);
    }

    // Postnummer utan ort: ortstabellen, bara när orten och postnumret ligger i länet.
    if ($formPostal !== '' && $formCity === '') {
        $tableCity = function_exists('flow_name_address_postal_city') ? flow_name_address_postal_city($formPostal) : '';
        if ($tableCity !== '' && flow_address_in_county($company, $tableCity, $formPostal)) {
            $trace[] = 'postal_table';
            return flow_address_extract_hit($out, $tableCity, $formPostal, 'postal_table', $trace, $threadId, false, $company);
        }
    }

    // Inkorgssidan väntar aldrig på ArcGIS/Grok: uppslaget skjuts upp, utan sidoeffekter (ingen granskningsmärkning, inget lm_denied).
    if (($street !== '' || ($name !== '' && $formCity === '' && $formPostal === '')) && empty($in['no_defer']) && flow_address_inkorg_should_defer()) {
        $out['trace'] = array_merge($trace, ['deferred']);
        $out['deferred'] = true;
        return $out;
    }

    $sawCandidate = false;
    $trace[] = 'geocode';
    $geo = flow_address_geocode($company, $street, $formCity, $formPostal);
    if (!empty($geo['candidate'])) {
        $sawCandidate = true;
    }
    if (!empty($geo['certain']) && ($formCity === '' || flow_address_fold($formCity) === flow_address_fold((string) $geo['city']))) {
        $geoCity = $formCity !== '' ? $formCity : (string) $geo['city'];
        return flow_address_extract_hit($out, $geoCity, (string) $geo['postal'], $formCity !== '' ? 'form' : 'geocode', $trace, $threadId, false, $company);
    }
    if ($formCity !== '' && $formPostal === '' && (string) ($geo['postal'] ?? '') !== '' && flow_address_postal_kind($company, (string) $geo['postal']) === 'inside' && ((string) ($geo['city'] ?? '') === '' || flow_address_fold((string) $geo['city']) === flow_address_fold($formCity))) {
        return flow_address_extract_hit($out, $formCity, flow_address_postal_digits((string) $geo['postal']), 'form', $trace, $threadId, false, $company);
    }
    if ($formPostal !== '' && $formCity === '' && (string) ($geo['city'] ?? '') !== '' && flow_address_city_kind($company, (string) $geo['city']) === 'inside') {
        $zip = (string) ($geo['postal'] ?? '') !== '' ? flow_address_postal_digits((string) $geo['postal']) : $formPostal;
        if ($zip === '' || flow_address_postal_kind($company, $zip) === 'inside') {
            return flow_address_extract_hit($out, flow_address_city_label($company, (string) $geo['city']), $zip !== '' ? $zip : $formPostal, 'geocode', $trace, $threadId, false, $company);
        }
    }
    if ($formCity !== '' && $formPostal !== '') {
        return flow_address_extract_hit($out, $formCity, $formPostal, 'form', $trace, $threadId, false, $company);
    }

    $placeholder = ($street !== '' && function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder($postalIn, $cityIn, $street, $in))
        || (function_exists('flow_kontakt_query_region_placeholder') && flow_kontakt_query_region_placeholder(trim($street . ' ' . $postalIn . ' ' . $cityIn), $in) !== '');
    // Granskning som förut: bara när en träff utanför området eller en osäker kandidat setts.
    $needReview = $street !== '' && ($sawOutside || $sawCandidate) && !$placeholder;

    if ($street !== '' && !$placeholder) {
        if (!flow_address_quota_take_lm()) {
            $trace[] = 'lm_locked';
        } else {
            $trace[] = 'lm';
            $lm = flow_address_lm_call($street, $name);
            $pick = flow_address_lm_pick($company, (array) ($lm['candidates'] ?? []), $formCity, $formPostal !== '' ? $formPostal : $postalIn);
            if ($pick !== null) {
                return flow_address_extract_hit($out, flow_address_city_label($company, $pick['city']), $pick['postal'], 'lm', $trace, $threadId, false, $company);
            }
            if (!empty($lm['denied'])) {
                // Uppslaget nekades (tak, deadline, tidsbudget, nätfel): inte «hittades inte». Märks bara med lm_denied
                // för kontaktens Lantmäteri-kö (flow_kontakt_find_or_create). Aldrig needs_review på tråden: klassarens domän.
                $trace[] = 'lm_denied';
                if (function_exists('flow_rot_lookup_log')) {
                    flow_rot_lookup_log('adressuppslag nekat', 'Lantmäteriet nekades (tak/tid/nät), kontakten köas för uppslag senare om kunden har Lantmäteri-nyckel', ['level' => 'info', 'dedupe_seconds' => 3600]);
                }
            }
        }
    }

    // Grok är reserv, utan sökning. Inte när bara ort eller bara postnummer finns och ingen kandidat setts (som förut).
    $grokAllowed = !(($formPostal !== '' || $formCity !== '') && !$sawCandidate);
    if ($grokAllowed) {
        $trace[] = 'grok';
        $grok = flow_address_grok($company, $name, $street);
        if (!empty($grok['candidate'])) {
            $sawCandidate = true;
            $needReview = $needReview || ($street !== '' && !$placeholder);
        }
        if (!empty($grok['certain']) && ($formCity === '' || flow_address_fold($formCity) === flow_address_fold((string) $grok['city']))) {
            $grokCity = $formCity !== '' ? $formCity : (string) $grok['city'];
            return flow_address_extract_hit($out, $grokCity, (string) $grok['postal'], 'grok', $trace, $threadId, false, $company);
        }
    }

    if ($needReview) {
        return flow_address_extract_hit($out, '', '', '', $trace, $threadId, true, $company);
    }
    if ($formCity !== '' || $formPostal !== '') {
        return flow_address_extract_hit($out, $formCity, $formPostal, 'form', $trace, $threadId, false, $company);
    }
    $out['trace'] = $trace;
    $out['lm_locked'] = in_array('lm_locked', $trace, true);
    $out['lm_denied'] = in_array('lm_denied', $trace, true);
    $GLOBALS['_FLOW_ADDRESS_EXTRACT_LAST'] = $out;
    return $out;
}


/**
 * Väljer en LM-träff som ligger i länet. Exakt en träff i länet: den. Flera: bara den som stämmer med
 * postnummer eller ort från mejlet/formuläret. Annars null (ingen gissning).
 *
 * @param list<array{city?:string,postal?:string}> $candidates
 * @return array{city:string,postal:string}|null
 */
function flow_address_lm_pick(string $company, array $candidates, string $hintCity, string $hintPostal): ?array
{
    $inside = [];
    foreach ($candidates as $c) {
        $city = trim((string) ($c['city'] ?? ''));
        $postal = flow_address_postal_digits((string) ($c['postal'] ?? ''));
        if ($city === '' && $postal === '') {
            continue;
        }
        if (!flow_address_in_county($company, $city, $postal)) {
            continue;
        }
        $inside[] = ['city' => $city, 'postal' => $postal];
    }
    if (count($inside) === 1) {
        return $inside[0];
    }
    $hintPostal = flow_address_postal_digits($hintPostal);
    $matches = [];
    foreach ($inside as $c) {
        if (($hintPostal !== '' && $c['postal'] === $hintPostal)
            || ($hintCity !== '' && $c['city'] !== '' && flow_address_fold($c['city']) === flow_address_fold($hintCity))) {
            $matches[] = $c;
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}


/**
 * @param array{city:string,postal:string,source:string,certain:bool,review:bool,label:string,trace:list<string>,lm_locked:bool} $out
 * @param list<string> $trace
 * @return array{city:string,postal:string,source:string,certain:bool,review:bool,label:string,trace:list<string>,lm_locked:bool}
 */
function flow_address_extract_hit(array $out, string $city, string $postal, string $source, array $trace, string $threadId, bool $review, string $company = ''): array
{
    $company = flow_address_company($company);
    if (!$review && $company !== '') {
        if ($city !== '') {
            $city = flow_address_city_label($company, $city);
        }
        if ($postal !== '') {
            $postal = flow_address_postal_digits($postal);
        }
        $cityOutside = $city !== '' && flow_address_city_kind($company, $city) === 'outside';
        $postalOutside = $postal !== '' && flow_address_postal_kind($company, $postal) === 'outside';
        if ($cityOutside || $postalOutside) {
            $review = true;
            $city = '';
            $postal = '';
            $source = '';
        }
    }
    $out['city'] = $review ? '' : $city;
    $out['postal'] = $review ? '' : $postal;
    $out['source'] = $review ? '' : $source;
    $out['certain'] = !$review && ($city !== '' || $postal !== '');
    $out['review'] = $review;
    $out['label'] = $review ? 'Behöver granskas' : '';
    $out['trace'] = $trace;
    $out['lm_locked'] = in_array('lm_locked', $trace, true);
    $out['lm_denied'] = in_array('lm_denied', $trace, true);
    $GLOBALS['_FLOW_ADDRESS_EXTRACT_LAST'] = $out;
    if ($review && $threadId !== '') {
        flow_address_mark_review($threadId);
    }
    return $out;
}


/** @return array{certain:bool,candidate:bool,city:string,postal:string} */
function flow_address_geocode(string $company, string $street, string $city, string $postal): array
{
    $empty = ['certain' => false, 'candidate' => false, 'city' => '', 'postal' => ''];
    $street = trim($street);
    if ($street === '') {
        return $empty;
    }
    $stub = $GLOBALS['_FLOW_ADDRESS_GEOCODE'] ?? null;
    $rows = [];
    if (is_callable($stub)) {
        $got = $stub($street, $company);
        $rows = is_array($got) && array_is_list($got) ? $got : (is_array($got) ? [$got] : []);
    } elseif (flow_address_extract_network()) {
        $rows = flow_address_extract_remote()->geocode($company, trim($street . ' ' . $postal . ' ' . $city));
    }
    $best = null;
    $cities = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $hitCity = trim((string) ($row['city'] ?? ''));
        $hitPostal = flow_address_postal_digits((string) ($row['postal'] ?? ''));
        $score = (float) ($row['score'] ?? 0);
        $lon = isset($row['lon']) ? (float) $row['lon'] : null;
        $lat = isset($row['lat']) ? (float) $row['lat'] : null;
        if ($lon !== null && $lat !== null && ($lon !== 0.0 || $lat !== 0.0) && !flow_address_in_bbox($company, $lon, $lat)) {
            continue;
        }
        if (flow_address_city_kind($company, $hitCity) !== 'inside' || flow_address_postal_kind($company, $hitPostal) !== 'inside' || !flow_address_in_county($company, $hitCity, $hitPostal)) {
            continue;
        }
        $cities[flow_address_fold($hitCity)] = true;
        if ($best === null || $score > (float) $best['score']) {
            $best = ['score' => $score, 'city' => flow_address_city_label($company, $hitCity), 'postal' => $hitPostal];
        }
    }
    if ($best === null) {
        return $empty;
    }
    $certain = (float) $best['score'] >= 80 && count($cities) === 1;
    return [
        'certain' => $certain,
        'candidate' => true,
        'city' => (string) $best['city'],
        'postal' => (string) $best['postal'],
    ];
}


/** @return array{certain:bool,candidate:bool,city:string,postal:string} */
function flow_address_grok(string $company, string $name, string $street): array
{
    $empty = ['certain' => false, 'candidate' => false, 'city' => '', 'postal' => ''];
    if (trim($street) === '' && trim($name) === '') {
        return $empty;
    }
    $stub = $GLOBALS['_FLOW_ADDRESS_GROK'] ?? null;
    $hit = [];
    if (is_callable($stub)) {
        $got = $stub($name, $street, $company);
        $hit = is_array($got) ? $got : [];
    } elseif (flow_address_extract_network()) {
        $hit = flow_address_extract_remote()->grok($company, $name, $street);
    }
    $city = trim((string) ($hit['city'] ?? ''));
    $postal = flow_address_postal_digits((string) ($hit['postal'] ?? ''));
    $confidence = (float) ($hit['confidence'] ?? 0);
    if (flow_address_city_kind($company, $city) !== 'inside' || flow_address_postal_kind($company, $postal) !== 'inside' || !flow_address_in_county($company, $city, $postal)) {
        return $empty;
    }
    $certain = $confidence >= 0.8;
    return [
        'certain' => $certain,
        'candidate' => true,
        'city' => flow_address_city_label($company, $city),
        'postal' => $postal,
    ];
}


/** @param array<string, mixed> $decoded */
function flow_address_grok_text(array $decoded): string
{
    $chunks = [];
    foreach (is_array($decoded['output'] ?? null) ? $decoded['output'] : [] as $item) {
        if (!is_array($item)) {
            continue;
        }
        foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $part) {
            if (is_array($part) && isset($part['text'])) {
                $chunks[] = (string) $part['text'];
            }
        }
    }
    if ($chunks === [] && isset($decoded['output_text'])) {
        $chunks[] = (string) $decoded['output_text'];
    }
    return implode("\n", $chunks);
}


/**
 * Nödfall för ort och postnummer. Bara Referens Uppslag Adress, aldrig inskrivning.
 *
 * @return array{matched:bool,city:string,postal:string,candidates:list<array{city:string,postal:string}>}
 */
function flow_address_lm_call(string $street, string $name): array
{
    $empty = ['matched' => false, 'city' => '', 'postal' => '', 'candidates' => [], 'denied' => false];
    $stub = $GLOBALS['_FLOW_ADDRESS_LM'] ?? null;
    if (is_callable($stub)) {
        $got = $stub($street, $name);
        if (!is_array($got)) {
            return $empty;
        }
        $one = [
            'matched' => !empty($got['matched']),
            'city' => trim((string) ($got['city'] ?? '')),
            'postal' => flow_address_postal_digits((string) ($got['postal'] ?? '')),
            'denied' => !empty($got['denied']),
        ];
        $list = is_array($got['candidates'] ?? null) ? $got['candidates'] : ($one['matched'] ? [$one] : []);
        $one['candidates'] = flow_address_lm_candidates($list);
        return $one;
    }
    if (!flow_address_extract_network()) {
        return $empty;
    }
    $lookup = dirname(__DIR__) . '/address_lookup.php';
    if (is_file($lookup)) {
        require_once $lookup;
    }
    $paid = dirname(__DIR__) . '/lm_paid.php';
    if (is_file($paid)) {
        require_once $paid;
    }
    if (!function_exists('flow_lm_free_pick_postal')) {
        return $empty;
    }
    // Cache per kund och adress: träff 90 dygn, miss 24 h, aldrig efter nätfel eller tidsstopp.
    $cached = function_exists('flow_lm_cache_get') ? flow_lm_cache_get('extract', $street) : null;
    $denied = false;
    if (is_array($cached)) {
        $groups = $cached['found'] && is_array($cached['data']['c'] ?? null) ? $cached['data']['c'] : [];
        $fromCache = true;
    } else {
        $failBefore = function_exists('flow_lm_net_fail_count') ? flow_lm_net_fail_count() : 0;
        // Flaggorna nollas per uppslag (som kallor_forbered): ett tidigare nekat uppslag i varvet ska inte hindra cachning av ett rent.
        $flags = ['_FLOW_LM_TIME_LOW_HIT', '_FLOW_LM_PAID_ERROR'];
        $prev = [];
        foreach ($flags as $f) {
            if (array_key_exists($f, $GLOBALS)) {
                $prev[$f] = $GLOBALS[$f];
            }
            unset($GLOBALS[$f]);
        }
        $restore = static function () use ($flags, $prev): void {
            foreach ($flags as $f) {
                if (empty($GLOBALS[$f]) && array_key_exists($f, $prev)) {
                    $GLOBALS[$f] = $prev[$f]; // anroparens flagga tappas inte; en ny nekning behålls
                }
            }
        };
        try {
            $groups = function_exists('flow_lm_free_postal_groups') ? flow_lm_free_postal_groups($street) : [];
        } catch (Throwable) {
            $restore();
            $empty['denied'] = true;
            return $empty;
        }
        $fromCache = false;
        $clean = function_exists('flow_lm_cache_run_clean') ? flow_lm_cache_run_clean($failBefore) : true;
        $denied = !$clean;
    }
    $candidates = flow_address_lm_candidates($groups);
    if (!$fromCache) {
        if ($clean && function_exists('flow_lm_cache_put')) {
            flow_lm_cache_put('extract', $street, $candidates !== [], ['c' => array_slice($candidates, 0, 8)]);
        }
        $restore();
    }
    if ($candidates === []) {
        $empty['denied'] = $denied;
        return $empty;
    }
    $first = count($candidates) === 1 ? $candidates[0] : ['city' => '', 'postal' => ''];

    return [
        'matched' => count($candidates) === 1,
        'city' => $first['city'],
        'postal' => $first['postal'],
        'candidates' => $candidates,
        'denied' => false,
    ];
}


/**
 * @param array<int, mixed> $rows
 * @return list<array{city:string,postal:string}>
 */
function flow_address_lm_candidates(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $city = trim((string) ($row['city'] ?? ''));
        $postal = flow_address_postal_digits((string) ($row['postal'] ?? ''));
        if ($city !== '' || $postal !== '') {
            $out[] = ['city' => $city, 'postal' => $postal];
        }
    }
    return $out;
}


function flow_address_mark_review(string $threadId): void
{
    $threadId = trim($threadId);
    if ($threadId === '' || !function_exists('flow_inkorg_messages') || !function_exists('flow_inkorg_update')) {
        return;
    }
    foreach (flow_inkorg_messages() as $message) {
        if (!is_array($message)) {
            continue;
        }
        $id = (string) ($message['id'] ?? '');
        $tid = (string) ($message['thread_id'] ?? '');
        if ($id !== $threadId && $tid !== $threadId) {
            continue;
        }
        flow_inkorg_update($id, static function (array $row): array {
            $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
            if (function_exists('flow_inkorg_form_offer_sure') && flow_inkorg_form_offer_sure($row, $labels) !== '') {
                return $row;
            }
            $labels['needs_review'] = true;
            $labels['reason'] = 'Behöver granskas';
            $row['labels'] = $labels;
            return $row;
        });
    }
}


function flow_address_quota_day(): string
{
    $over = $GLOBALS['_FLOW_ADDRESS_QUOTA_DAY'] ?? '';
    if (is_string($over) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $over) === 1) {
        return $over;
    }
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
}


function flow_address_lm_daily_max(): int
{
    $over = $GLOBALS['_FLOW_ADDRESS_LM_DAILY_MAX'] ?? null;
    if (is_int($over) || (is_string($over) && is_numeric($over))) {
        return max(0, (int) $over);
    }
    return FLOW_ADDRESS_LM_DAILY_MAX;
}


function flow_address_lm_ratio(): int
{
    $over = $GLOBALS['_FLOW_ADDRESS_LM_RATIO'] ?? null;
    if (is_int($over) || (is_string($over) && is_numeric($over))) {
        return max(1, (int) $over);
    }
    return FLOW_ADDRESS_LM_RATIO;
}


/**
 * Bolag på kontakten. flow/hq och branch/branch är samma kontor.
 * Fältet kan heta company, bolag, brand, office eller co.
 *
 * @param array<string, mixed> $row
 * @param array<string, true> $linked
 * @return array<string, true>
 */
function flow_address_row_offices(array $row, array $linked = []): array
{
    $offices = [];
    foreach (['company', 'bolag', 'brand', 'office', 'co'] as $key) {
        $one = flow_address_company((string) ($row[$key] ?? ''));
        if ($one !== '') {
            $offices[$one] = true;
        }
    }
    foreach ($linked as $raw => $flag) {
        unset($flag);
        $one = flow_address_company((string) $raw);
        if ($one !== '') {
            $offices[$one] = true;
        }
    }
    return $offices;
}


/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_address_recheck(array $input): array
{
    $company = flow_address_company((string) ($input['co'] ?? $input['company'] ?? ''));
    if ($company === '') {
        return ['ok' => false, 'error' => 'ange co', 'status' => 422];
    }
    $dry = true;
    if (array_key_exists('dry', $input)) {
        $value = $input['dry'];
        $dry = !($value === false || $value === 0 || $value === '0' || $value === 0.0);
    }
    $limit = (int) ($input['limit'] ?? 50);
    if ($limit < 1) {
        $limit = 50;
    }
    if ($limit > 500) {
        $limit = 500;
    }
    if (!function_exists('flow_contact_store')) {
        return ['ok' => false, 'error' => 'Kontakter ligger inte i SQL.', 'status' => 409];
    }
    $store = flow_contact_store();
    if (!$store instanceof FlowPdoContactStore) {
        return ['ok' => false, 'error' => 'Kontakter ligger inte i SQL.', 'status' => 409];
    }
    $rows = $store->sqlAll();
    $linked = flow_address_linked_offices();
    $matched = [];
    foreach ($rows as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $offices = flow_address_row_offices($row, $linked[(string) $id] ?? []);
        if (!isset($offices[$company])) {
            continue;
        }
        if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
            continue;
        }
        $city = flow_address_city_label($company, (string) ($row['city'] ?? ''));
        if (flow_address_city_kind($company, $city) !== 'outside') {
            continue;
        }
        $matched[(string) $id] = $row;
    }
    $by = [];
    $ids = array_slice(array_keys($matched), 0, $limit);
    foreach ($ids as $id) {
        $label = flow_address_city_label($company, (string) ($matched[$id]['city'] ?? ''));
        $by[$label] = ($by[$label] ?? 0) + 1;
    }
    ksort($by);
    $updated = 0;
    $review = 0;
    if (!$dry) {
        foreach ($ids as $id) {
            $row = $matched[$id];
            $beforeCity = trim((string) ($row['city'] ?? ''));
            $beforePostal = flow_address_postal_digits((string) ($row['postal_code'] ?? ''));
            $name = '';
            foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
                if (is_array($owner) && trim((string) ($owner['name'] ?? '')) !== '') {
                    $name = trim((string) $owner['name']);
                    break;
                }
            }
            $result = flow_address_extract([
                'company' => $company,
                'street' => (string) ($row['street'] ?? ''),
                'city' => $beforeCity,
                'postal' => $beforePostal,
                'name' => $name,
                'thread_id' => (string) ($row['thread_id'] ?? ''),
                'no_defer' => true, // admin-åtgärden skriver resultatet direkt: aldrig uppskjutet
            ]);
            $afterCity = flow_address_city_label($company, (string) ($result['city'] ?? ''));
            $afterPostal = flow_address_postal_digits((string) ($result['postal'] ?? ''));
            $rejected = !empty($result['review'])
                || ($afterCity !== '' && flow_address_city_kind($company, $afterCity) === 'outside')
                || ($afterPostal !== '' && flow_address_postal_kind($company, $afterPostal) === 'outside');
            if ($rejected) {
                $afterCity = '';
                $afterPostal = '';
                $row['city'] = '';
                $row['postal_code'] = '';
                $row['address_review'] = true;
                $review++;
            } else {
                $row['city'] = $afterCity;
                $row['postal_code'] = $afterPostal;
                unset($row['address_review']);
            }
            $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
            $store->upsert($id, $row);
            flow_address_audit($id, $company, flow_address_city_label($company, $beforeCity), $beforePostal, $afterCity, $afterPostal, $rejected ? '' : (string) $result['source'], $rejected);
            $updated++;
            flow_address_recheck_mark_threads($id);
        }
    }
    return [
        'ok' => true,
        'action' => 'contacts.address_recheck',
        'dry' => $dry ? 1 : 0,
        'co' => $company,
        'count' => count($ids),
        'matched' => count($matched),
        'by_ort' => $by,
        'updated' => $dry ? 0 : $updated,
        'review' => $dry ? 0 : $review,
        'limit' => $limit,
        'status' => 200,
    ];
}


function flow_address_recheck_mark_threads(string $contactId): void
{
    if ($contactId === '' || !function_exists('flow_store')) {
        return;
    }
    try {
        $app = flow_store();
        if (!method_exists($app, 'listReminders')) {
            return;
        }
        foreach ($app->listReminders(true) as $reminder) {
            if (!is_array($reminder) || (string) ($reminder['contact_id'] ?? '') !== $contactId) {
                continue;
            }
            $thread = trim((string) ($reminder['thread_id'] ?? ''));
            if ($thread !== '') {
                flow_address_mark_review($thread);
            }
        }
    } catch (Throwable) {
    }
}


/** Inkorgssidans request (index.php sätter flaggan): nätuppslag (ArcGIS, Grok) skjuts upp till efter svaret. Stubbar (tester) räknas som nät; av-/testfjärren skjuter inte upp. Bara i läget request. */
function flow_address_inkorg_should_defer(): bool
{
    return !empty($GLOBALS['_FLOW_INKORG_PAGE_NO_SYNC_ADDRESS'])
        && function_exists('flow_reminder_ort_mode') && flow_reminder_ort_mode() === 'request'
        && flow_address_extract_network()
        && (is_callable($GLOBALS['_FLOW_ADDRESS_GEOCODE'] ?? null) || is_callable($GLOBALS['_FLOW_ADDRESS_GROK'] ?? null)
            || !in_array(flow_address_extract_remote()::class, [FlowAddressExtractRemoteOff::class, FlowAddressExtractRemoteTest::class], true));
}

/**
 * Registrerar ett uppskjutet uppslag för en känd kontakt. Körs efter svaret (fastcgi_finish_request) och fyller bara tomma fält.
 * Utan fastcgi_finish_request köas kontakten för lm_lookup i stället (bara utan postnummer).
 *
 * @param array<string, mixed> $in samma indata som gavs till flow_address_extract
 */
function flow_address_inkorg_defer_register(array $in, string $contactId): void
{
    if ($contactId === '') {
        return;
    }
    if (!function_exists('fastcgi_finish_request')) {
        flow_address_inkorg_defer_lost($contactId, 'ingen_finish');
        return;
    }
    $tenant = function_exists('flow_tenant_param') ? flow_tenant_param() : null;
    if (!empty($GLOBALS['_FLOW_INKORG_ADDRESS_RAN'])) { // svaret är redan skickat (shutdown-jobb): kör direkt, annars tappas uppslaget
        flow_address_inkorg_defer_job(['in' => $in, 'contact_id' => $contactId, 'tenant' => $tenant]);
        return;
    }
    $list = $GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED'] ?? [];
    if (count($list) >= 5) { // tak per request (högst ca 6 s start + 8 s tidsbox), under Loopias 25 s
        flow_address_inkorg_defer_lost($contactId, 'tak');
        return;
    }
    $list[] = ['in' => $in, 'contact_id' => $contactId, 'tenant' => $tenant];
    $GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED'] = $list;
    if (!empty($GLOBALS['_FLOW_INKORG_ADDRESS_ARMED'])) {
        return;
    }
    $GLOBALS['_FLOW_INKORG_ADDRESS_ARMED'] = true;
    register_shutdown_function('flow_address_inkorg_defer_run');
}

function flow_address_inkorg_defer_run(): void
{
    $jobs = $GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED'] ?? [];
    unset($GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED']);
    if ($jobs === []) {
        return;
    }
    if (!function_exists('fastcgi_finish_request') || !@fastcgi_finish_request()) {
        foreach ($jobs as $job) { // svaret kan inte skickas först: kön/loggen tar över i stället för att tappa kontakten
            flow_address_inkorg_defer_lost((string) $job['contact_id'], 'finish_false');
        }
        return;
    }
    if (function_exists('flow_release_session')) {
        flow_release_session();
    }
    $GLOBALS['_FLOW_INKORG_ADDRESS_RAN'] = true;
    $started = microtime(true);
    try {
        foreach ($jobs as $i => $job) {
            if (microtime(true) - $started > 6.0) { // ett jobb till tar högst 8 s: totalt under ca 15 s
                foreach (array_slice($jobs, $i) as $rest) {
                    flow_address_inkorg_defer_lost((string) $rest['contact_id'], 'tid');
                }
                break;
            }
            flow_address_inkorg_defer_job($job);
        }
    } catch (Throwable) {
    }
}

/** Ett uppskjutet uppslag, efter svaret. Delas av shutdown-körningen och sena registreringar. Hoppar över skrivningen om tenant ändrats sedan registreringen. */
function flow_address_inkorg_defer_job(array $job): void
{
    $prevMode = flow_reminder_ort_mode_set('efter_svar');
    try {
        $in = (array) $job['in'];
        $in['quota_counted'] = true;
        $res = [];
        flow_reminder_ort_timebox(static function () use ($in, &$res): string {
            $res = flow_address_extract($in);

            return '';
        });
        if (isset($job['tenant']) && function_exists('flow_tenant_param') && (int) $job['tenant'] !== flow_tenant_param()) {
            return;
        }
        if (!empty($res['review'])) { // som synkrona vägen: kortet märks (tråden märks redan i extract_hit via thread_id)
            flow_address_inkorg_mark_card((string) $job['contact_id']);
            return;
        }
        if (empty($res['certain'])) {
            return;
        }
        // Samma konfliktregel som flow_kontakt_find_or_create: given ort/postnummer som strider mot svaret ger ingen skrivning.
        $key = static fn (string $c): string => function_exists('flow_kontakt_city_key') ? flow_kontakt_city_key($c) : flow_address_fold($c);
        $givenPostal = flow_address_postal_digits((string) ($in['postal'] ?? ''));
        $givenCity = trim((string) ($in['city'] ?? ''));
        $postal = flow_address_postal_digits((string) ($res['postal'] ?? ''));
        $city = (string) ($res['city'] ?? '');
        if (($givenPostal !== '' && $postal !== '' && $givenPostal !== $postal)
            || ($givenCity !== '' && $city !== '' && $key($givenCity) !== '' && $key($givenCity) !== $key($city))) {
            return;
        }
        flow_address_inkorg_fill_blanks((string) $job['contact_id'], $postal, $city);
    } catch (Throwable) {
    } finally {
        flow_reminder_ort_mode_set($prevMode);
    }
}

/** Fyller bara tom postal_code/city på kortet (kundens egna register via flow_kontakter_mutate_ids). Ort som strider mot kortets ort ger ingen skrivning. */
function flow_address_inkorg_fill_blanks(string $contactId, string $postalRaw, string $cityRaw): void
{
    $postal = flow_kontakt_postal($postalRaw);
    $city = flow_kontakt_city_name($cityRaw);
    flow_kontakter_mutate_ids([$contactId], static function (array &$contacts) use ($contactId, $postal, $city): void {
        $row = $contacts[$contactId] ?? null;
        if (!is_array($row)) {
            return;
        }
        $haveCity = flow_kontakt_city_name((string) ($row['city'] ?? ''));
        if ($haveCity !== '' && $city !== '' && flow_kontakt_fold_text($haveCity) !== flow_kontakt_fold_text($city)) {
            return;
        }
        if (trim((string) ($row['postal_code'] ?? '')) === '' && $postal !== '') {
            $contacts[$contactId]['postal_code'] = $postal;
        }
        if ($haveCity === '' && $city !== '') {
            $contacts[$contactId]['city'] = $city;
        }
    });
}


/** Ett uppskjutet uppslag som inte kan köras efter svaret: köa kontakten (bara flow, kräver LM-nyckel), annars en info-rad utan persondata. */
function flow_address_inkorg_defer_lost(string $contactId, string $reason): void
{
    if (function_exists('flow_kontaktort_queue_add') && flow_kontaktort_queue_add($contactId)) {
        return;
    }
    if (function_exists('flow_log_app_error')) {
        try {
            flow_log_app_error('inkorg', 'uppskjutet adressuppslag kördes inte (' . $reason . ')', [
                'level' => 'info', 'skip_request' => true,
                'fingerprint' => hash('sha256', 'inkorg-adress-defer|' . $reason), 'dedupe_seconds' => 3600,
            ]);
        } catch (Throwable) {
        }
    }
}

/** Märker kortet address_review, samma fält som flow_kontakt_find_or_create sätter via hint. */
function flow_address_inkorg_mark_card(string $contactId): void
{
    flow_kontakter_mutate_ids([$contactId], static function (array &$contacts) use ($contactId): void {
        if (is_array($contacts[$contactId] ?? null)) {
            $contacts[$contactId]['address_review'] = true;
        }
    });
}
