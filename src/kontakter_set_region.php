<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

// Region helpers live in flow src/kontakter.php. That file is owned by inbox #81,
// so they are defined here until that copy lands. function_exists keeps a later
// kontakter.php definition from fatalling when it is loaded first.

if (!defined('FLOW_KONTAKT_REGION_PLACEHOLDER_STOCKHOLM')) {
    define('FLOW_KONTAKT_REGION_PLACEHOLDER_STOCKHOLM', [
        'region' => 'stockholm',
        'company' => 'hq',
        'postal' => '11111',
        'city' => 'Stockholm',
    ]);
}
if (!defined('FLOW_KONTAKT_REGION_PLACEHOLDER_SKANE')) {
    define('FLOW_KONTAKT_REGION_PLACEHOLDER_SKANE', [
        'region' => 'skane',
        'company' => 'branch',
        'postal' => '22222',
        'city' => 'Skåne',
    ]);
}

if (!function_exists('flow_kontakt_region_postal_digits')) {
function flow_kontakt_region_postal_digits(string $postnr): string
{
    $via = flow_kontakt_postal($postnr);
    if ($via === '11111' || $via === '22222') {
        return $via;
    }
    $digits = preg_replace('/\s+/u', '', trim($postnr)) ?? '';

    return ($digits === '11111' || $digits === '22222') ? $digits : '';
}

function flow_kontakt_region_city_fold(string $ort): string
{
    $fold = function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($ort) : strtolower(trim($ort));

    return str_replace(' ', '', $fold);
}

/** stockholm eller skane nar paret stammer, oavsett gata och markor. */
function flow_adress_region_pair_kind(string $postnr, string $ort): string
{
    $postal = flow_kontakt_region_postal_digits($postnr);
    $city = flow_kontakt_region_city_fold($ort);
    if ($postal === FLOW_KONTAKT_REGION_PLACEHOLDER_STOCKHOLM['postal'] && $city === 'stockholm') {
        return 'stockholm';
    }
    if ($postal === FLOW_KONTAKT_REGION_PLACEHOLDER_SKANE['postal'] && $city === 'skane') {
        return 'skane';
    }

    return '';
}

/**
 * Markoren som set_region_bulk skriver: identity_source pa postnummer och ort med src=region.
 * $marked kan vara true, en identity_source-karta, eller en kontaktrad.
 */
function flow_kontakt_region_has_marker(mixed $marked, string $postnr, string $ort): bool
{
    if ($marked === true) {
        return flow_adress_region_pair_kind($postnr, $ort) !== '';
    }
    if (!is_array($marked)) {
        return false;
    }
    $source = is_array($marked['identity_source'] ?? null) ? $marked['identity_source'] : $marked;
    $postalMark = is_array($source['postal_code'] ?? null) ? $source['postal_code'] : null;
    $cityMark = is_array($source['city'] ?? null) ? $source['city'] : null;
    if ($postalMark === null || $cityMark === null) {
        return false;
    }
    if ((string) ($postalMark['src'] ?? '') !== 'region' || (string) ($cityMark['src'] ?? '') !== 'region') {
        return false;
    }
    $postal = flow_kontakt_region_postal_digits($postnr);
    $city = flow_kontakt_region_city_fold($ort);
    $markedPostal = flow_kontakt_region_postal_digits((string) ($postalMark['value'] ?? ''));
    if ($markedPostal === '') {
        $markedPostal = flow_kontakt_postal((string) ($postalMark['value'] ?? ''));
    }
    $markedCity = flow_kontakt_region_city_fold((string) ($cityMark['value'] ?? ''));

    return $postal !== '' && $postal === $markedPostal && $city !== '' && $city === $markedCity;
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakt_region_clear_marker(array $row): array
{
    $marks = is_array($row['identity_source'] ?? null) ? $row['identity_source'] : [];
    foreach (['postal_code', 'city'] as $field) {
        if (is_array($marks[$field] ?? null) && (string) ($marks[$field]['src'] ?? '') === 'region') {
            unset($marks[$field]);
        }
    }
    if ($marks === []) {
        unset($row['identity_source']);
    } else {
        $row['identity_source'] = $marks;
    }

    return $row;
}

/**
 * Platshallare bara nar gatan ar tom, paret stammer, och raden bar region-markoren.
 * Utan markor ar 111 11 Stockholm en riktig adress.
 */
function flow_adress_region_placeholder_kind(string $postnr, string $ort, string $street = '', mixed $marked = null): string
{
    if (trim($street) !== '') {
        return '';
    }
    $pair = flow_adress_region_pair_kind($postnr, $ort);
    if ($pair === '' || !flow_kontakt_region_has_marker($marked, $postnr, $ort)) {
        return '';
    }

    return $pair;
}

function flow_adress_region_is_placeholder(string $postnr, string $ort, string $street = '', mixed $marked = null): bool
{
    return flow_adress_region_placeholder_kind($postnr, $ort, $street, $marked) !== '';
}

/**
 * Fritext utan markor ar en riktig adress. Markoren maste hora till raden
 * som anropet galler.
 */
function flow_kontakt_query_region_placeholder(string $query, mixed $marked = null): string
{
    $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
    $postal = flow_kontakt_region_postal_digits($query);
    if ($postal === '') {
        return '';
    }
    $rest = preg_replace('/(?<!\d)' . substr($postal, 0, 3) . '\s?' . substr($postal, 3, 2) . '(?!\d)/u', ' ', $query) ?? $query;
    $rest = trim(preg_replace('/[,\s]+/u', ' ', $rest) ?? $rest);
    if (flow_adress_region_pair_kind($postal, $rest) === '') {
        return '';
    }
    if (is_array($marked)) {
        $marked = flow_kontakt_region_marker_from_row($marked);
    }

    return flow_adress_region_placeholder_kind($postal, $rest, '', $marked);
}

/**
 * Nyckel for sammanslagning. Bara en markerad platshallare raknas som tom adress.
 */
function flow_kontakt_match_address_key(string $street, string $city, string $postal = '', mixed $marked = null): string
{
    if ($postal !== '' && flow_adress_region_is_placeholder($postal, $city, $street, $marked)) {
        return '';
    }

    return function_exists('flow_contact_address_key') ? flow_contact_address_key($street, $city) : '';
}
}

// Own guards: if inbox #81 later defines flow_kontakt_region_postal_digits
// first, the block above is skipped. These two still load when the helpers
// they call are present and #81 has not defined them yet.

if (!function_exists('flow_kontakt_region_marker_from_row') && function_exists('flow_kontakt_region_has_marker')) {
/**
 * Markoren hor till just den har raden. contact_id hamtar den kontakten,
 * aldrig en annan kontakt med samma postnummer.
 *
 * @return mixed
 */
function flow_kontakt_region_marker_from_row(mixed $marked): mixed
{
    if (!is_array($marked)) {
        return $marked;
    }
    $post = trim((string) ($marked['postal_code'] ?? $marked['postnummer'] ?? $marked['postnr'] ?? $marked['postal'] ?? ''));
    $city = trim((string) ($marked['city'] ?? $marked['ort'] ?? ''));
    if ($post !== '' && $city !== '' && flow_kontakt_region_has_marker($marked, $post, $city)) {
        return $marked;
    }
    $contactId = trim((string) ($marked['contact_id'] ?? ''));
    $ownId = trim((string) ($marked['id'] ?? ''));
    if ($contactId === '' || $contactId === $ownId || !function_exists('flow_kontakt_get')) {
        return $marked;
    }
    try {
        $contact = flow_kontakt_get($contactId);
    } catch (Throwable) {
        return $marked;
    }

    return is_array($contact) ? $contact : $marked;
}
}

if (!function_exists('flow_kontakt_region_export_place') && function_exists('flow_adress_region_is_placeholder')) {
/**
 * Visning och export av postnummer och ort.
 * En markerad platshallare blir tom. Etiketten «gissad region» ar for intern visning.
 *
 * @return array{postal:string,city:string,placeholder:bool,label:string}
 */
function flow_kontakt_region_export_place(string $postal, string $city, string $street = '', mixed $marked = null, bool $internal = false): array
{
    $postal = trim($postal);
    $city = trim($city);
    $street = trim($street);
    if (is_array($marked)) {
        $marked = flow_kontakt_region_marker_from_row($marked);
    }
    if (!flow_adress_region_is_placeholder($postal, $city, $street, $marked)) {
        return ['postal' => $postal, 'city' => $city, 'placeholder' => false, 'label' => ''];
    }
    $label = 'gissad region';

    return [
        'postal' => '',
        'city' => $internal ? $label : '',
        'placeholder' => true,
        'label' => $label,
    ];
}
}

require_once __DIR__ . '/kontakter_apply_suggestions.php';

/**
 * kontakter.set_region_bulk
 *
 * Sätter bolag där det saknas, och ort+postnummer-platshållare där adress saknas.
 * dry=1 är standard. En riktig körning journalförs som bfr_ så
 * kontakter.backfill_undo kan lägga tillbaka bolag, postnummer och ort.
 * Riktig gata, ort eller postnummer skrivs inte över. Pågående order med bolag hoppas över.
 */

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_kontakter_set_region_bulk(array $input): array
{
    $pdo = flow_kontakter_backfill_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    flow_kontakter_backfill_ensure($pdo);
    if (function_exists('flow_kontakter_pdo_store')) {
        flow_kontakter_pdo_store();
    }
    $rows = flow_kontakter_suggestions_rows($input);
    if (isset($rows['error'])) {
        return ['ok' => false, 'error' => (string) $rows['error'], 'status' => 400];
    }
    $dry = flow_kontakter_backfill_dry($input);
    $counts = flow_kontakter_set_region_blank_counts();
    $plans = [];
    $outRows = [];
    foreach ($rows['rows'] as $row) {
        if (!is_array($row)) {
            $counts['invalid']++;
            $outRows[] = flow_kontakter_set_region_row_result('', '', '', 'invalid');
            continue;
        }
        $plan = flow_kontakter_set_region_plan($pdo, $row);
        $kind = (string) ($plan['result'] ?? 'invalid');
        if ($kind === 'not_found') {
            $counts['not_found']++;
        } elseif ($kind === 'skipped_open_order') {
            $counts['skipped_open_order']++;
        } elseif ($kind === 'invalid') {
            $counts['invalid']++;
        } else {
            if (!empty($plan['set_company'])) {
                $counts['set_company']++;
                $company = (string) ($plan['company'] ?? '');
                if (isset($counts['by_company'][$company])) {
                    $counts['by_company'][$company]['set_company']++;
                }
            } elseif (!empty($plan['skipped_has_company'])) {
                $counts['skipped_has_company']++;
            }
            if (!empty($plan['set_placeholder'])) {
                $counts['set_placeholder']++;
                $company = (string) ($plan['company'] ?? '');
                $region = (string) ($plan['region'] ?? '');
                if (isset($counts['by_company'][$company])) {
                    $counts['by_company'][$company]['set_placeholder']++;
                }
                if (isset($counts['by_region'][$region])) {
                    $counts['by_region'][$region]++;
                }
            } elseif (!empty($plan['skipped_real_address'])) {
                $counts['skipped_real_address']++;
            }
            if (!empty($plan['write'])) {
                $plans[] = $plan;
            }
        }
        $outRows[] = flow_kontakter_set_region_row_result(
            (string) ($plan['contact_id'] ?? ''),
            (string) ($plan['company'] ?? ''),
            (string) ($plan['region'] ?? ''),
            $kind
        );
    }
    $runId = '';
    if (!$dry && $plans !== []) {
        $runId = 'bfr_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
        flow_kontakter_backfill_tx($pdo, static function (PDO $tx) use ($plans, $runId): void {
            foreach ($plans as $plan) {
                $before = is_array($plan['before'] ?? null) ? $plan['before'] : null;
                $after = is_array($plan['after'] ?? null) ? $plan['after'] : null;
                if ($before === null || $after === null) {
                    continue;
                }
                $after = flow_kontakter_set_region_stamp($after, $runId);
                $id = (string) ($after['id'] ?? '');
                flow_kontakter_backfill_journal($tx, $runId, 'upsert', $id, '', $before, $after, [
                    'source' => 'set_region_bulk',
                    'reason' => (string) ($plan['reason'] ?? ''),
                    'company' => (string) ($plan['company'] ?? ''),
                    'region' => (string) ($plan['region'] ?? ''),
                ]);
                flow_kontakter_backfill_save($tx, $after);
            }
        });
    }

    return [
        'ok' => true,
        'dry' => $dry,
        'run_id' => $runId,
        'counts' => $counts,
        'rows' => $outRows,
    ];
}

/** @return array<string, mixed> */
function flow_kontakter_set_region_blank_counts(): array
{
    return [
        'set_company' => 0,
        'set_placeholder' => 0,
        'skipped_has_company' => 0,
        'skipped_real_address' => 0,
        'skipped_open_order' => 0,
        'not_found' => 0,
        'invalid' => 0,
        'by_company' => [
            ...array_fill_keys(flow_company_ids(), ['set_company' => 0, 'set_placeholder' => 0]),
        ],
        'by_region' => [
            'stockholm' => 0,
            'skane' => 0,
        ],
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_set_region_plan(PDO $pdo, array $input): array
{
    $id = trim((string) ($input['contact_id'] ?? ''));
    $company = flow_kontakter_set_region_company($input['company'] ?? '');
    $region = flow_kontakter_set_region_region($input['region'] ?? null);
    $reason = trim((string) ($input['reason'] ?? ''));
    $base = [
        'contact_id' => $id,
        'company' => $company,
        'region' => $region['region'],
        'reason' => $reason,
        'result' => 'unchanged',
        'write' => false,
        'set_company' => false,
        'set_placeholder' => false,
        'skipped_has_company' => false,
        'skipped_real_address' => false,
    ];
    if ($id === '') {
        $base['result'] = 'not_found';
        return $base;
    }
    if ($company === '' || $region['invalid']) {
        $base['result'] = 'invalid';
        return $base;
    }
    $row = flow_kontakter_backfill_load($pdo, $id);
    if (!is_array($row)) {
        $base['result'] = 'not_found';
        return $base;
    }
    $row['id'] = $id;
    $haveCompany = function_exists('flow_address_company')
        ? flow_address_company((string) ($row['company'] ?? ''))
        : (function_exists('flow_normalize_company') ? (string) (flow_normalize_company($row['company'] ?? null) ?? '') : '');
    if ($haveCompany !== '' && flow_kontakter_suggestions_open_orders($pdo, [$id]) !== []) {
        $base['result'] = 'skipped_open_order';
        $base['company'] = $haveCompany;
        return $base;
    }
    $next = $row;
    $changed = false;
    if ($haveCompany === '') {
        $next['company'] = $company;
        $next = flow_kontakter_backfill_mark($next, 'company', $company, 'region', '');
        $base['set_company'] = true;
        $changed = true;
    } else {
        $base['skipped_has_company'] = true;
        $base['company'] = $haveCompany;
    }
    if ($region['region'] === '') {
        $base['result'] = $changed ? 'set_company' : 'skipped_has_company';
    } elseif (!flow_kontakter_set_region_address_open($row)) {
        $base['skipped_real_address'] = true;
        $base['result'] = $changed ? 'set_company' : 'skipped_real_address';
    } else {
        $spec = $region['region'] === 'skane'
            ? FLOW_KONTAKT_REGION_PLACEHOLDER_SKANE
            : FLOW_KONTAKT_REGION_PLACEHOLDER_STOCKHOLM;
        $samePostal = flow_kontakt_region_postal_digits((string) ($row['postal_code'] ?? '')) === $spec['postal'];
        $sameCity = flow_kontakt_region_city_fold((string) ($row['city'] ?? '')) === flow_kontakt_region_city_fold((string) $spec['city']);
        if (!$samePostal || !$sameCity) {
            $next = flow_kontakter_backfill_put_value($next, 'postal_code', (string) $spec['postal']);
            $next = flow_kontakter_backfill_mark($next, 'postal_code', (string) $spec['postal'], 'region', '');
            $next = flow_kontakter_backfill_put_value($next, 'city', (string) $spec['city']);
            $next = flow_kontakter_backfill_mark($next, 'city', (string) $spec['city'], 'region', '');
            $base['set_placeholder'] = true;
            $changed = true;
        }
        if ($base['set_company'] && $base['set_placeholder']) {
            $base['result'] = 'set_company_and_placeholder';
        } elseif ($base['set_placeholder']) {
            $base['result'] = 'set_placeholder';
        } elseif ($base['set_company']) {
            $base['result'] = 'set_company';
        } else {
            $base['result'] = 'unchanged';
        }
    }
    if (!$changed) {
        return $base;
    }
    $next['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $next['id'] = $id;
    $base['write'] = true;
    $base['before'] = $row;
    $base['after'] = $next;

    return $base;
}

/** @param array<string, mixed> $row */
function flow_kontakter_set_region_address_open(array $row): bool
{
    if (trim((string) ($row['street'] ?? '')) !== '') {
        return false;
    }
    $postal = trim((string) ($row['postal_code'] ?? ''));
    $city = trim((string) ($row['city'] ?? ''));
    if ($postal === '' && $city === '') {
        return true;
    }
    if (flow_adress_region_is_placeholder($postal, $city, '', $row)) {
        return true;
    }

    return false;
}

function flow_kontakter_set_region_company(mixed $raw): string
{
    if (is_array($raw) || is_object($raw)) {
        return '';
    }
    if (function_exists('flow_address_company')) {
        return flow_address_company((string) $raw);
    }
    $text = strtolower(trim((string) $raw));
    $text = strtr($text, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);

    return in_array($text, flow_company_ids(), true) ? $text : '';
}

/** @return array{region:string,invalid:bool} */
function flow_kontakter_set_region_region(mixed $raw): array
{
    if ($raw === null) {
        return ['region' => '', 'invalid' => false];
    }
    if (is_array($raw) || is_object($raw)) {
        return ['region' => '', 'invalid' => true];
    }
    $text = strtolower(trim((string) $raw));
    if ($text === '' || $text === 'null') {
        return ['region' => '', 'invalid' => false];
    }
    $text = strtr($text, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    if ($text === 'stockholm') {
        return ['region' => 'stockholm', 'invalid' => false];
    }
    if ($text === 'skane') {
        return ['region' => 'skane', 'invalid' => false];
    }

    return ['region' => '', 'invalid' => true];
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_set_region_stamp(array $row, string $runId): array
{
    $marks = is_array($row['identity_source'] ?? null) ? $row['identity_source'] : [];
    foreach ($marks as $field => $mark) {
        if (!is_array($mark) || (string) ($mark['src'] ?? '') !== 'region' || (string) ($mark['run_id'] ?? '') !== '') {
            continue;
        }
        $mark['run_id'] = $runId;
        $marks[$field] = $mark;
    }
    $row['identity_source'] = $marks;

    return $row;
}

/** @return array<string, string> */
function flow_kontakter_set_region_row_result(string $contactId, string $company, string $region, string $result): array
{
    return [
        'contact_id' => $contactId,
        'company' => $company,
        'region' => $region,
        'result' => $result,
    ];
}
