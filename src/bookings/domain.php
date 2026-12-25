<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Bokningens regler: kalender, bokade jobb, avbokning, heldag och vardagar.
 * Ånger av en borttagen rad och av en orderlänk ligger i delete_one och link_order.
 */

require_once dirname(__DIR__) . '/bookings_delete_one.php';
require_once dirname(__DIR__) . '/bookings_link_order.php';
require_once __DIR__ . '/series.php'; // återkommande bokningar (kö punkt 8): serie-förekomster räknas fram i minnet

function flow_calendar_share_reads(bool $on): void
{
    $GLOBALS['_FLOW_CAL_SHARE'] = $on;
    if ($on) {
        return;
    }
    unset($GLOBALS['_FLOW_CAL_MEMO']);
}

function flow_calendar_memo_key(string $kind, string $parts): string
{
    if (empty($GLOBALS['_FLOW_CAL_SHARE'])) {
        return '';
    }

    return $kind . '|' . (string) ($GLOBALS['_FLOW_CAL_MEMO_GEN'] ?? 0) . '|' . $parts;
}

function flow_calendar_read_tally(string $kind): void
{
    if (!isset($GLOBALS['_FLOW_CAL_READS']) || !is_array($GLOBALS['_FLOW_CAL_READS'])) {
        $GLOBALS['_FLOW_CAL_READS'] = [];
    }
    $GLOBALS['_FLOW_CAL_READS'][$kind] = (int) ($GLOBALS['_FLOW_CAL_READS'][$kind] ?? 0) + 1;
}

/** Närmaste vardag: steg 0 = samma dag eller nästa vardag, ±1 = föregående/nästa vardag. */
function flow_calendar_weekday_step(DateTimeImmutable $day, int $step): DateTimeImmutable
{
    $day = $day->setTime(0, 0);
    if ($step === 0) {
        while ((int) $day->format('N') >= 6) {
            $day = $day->modify('+1 day');
        }
        return $day;
    }
    $dir = $step > 0 ? '+1 day' : '-1 day';
    do {
        $day = $day->modify($dir);
    } while ((int) $day->format('N') >= 6);
    return $day;
}


function flow_calendar_compact_text(string $value): string
{
    $value = str_replace("\u{00a0}", ' ', $value);
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    $value = strtr($value, [
        'å' => 'a',
        'ä' => 'a',
        'ö' => 'o',
        'é' => 'e',
        'ü' => 'u',
    ]);
    return preg_replace('/[^a-z0-9]+/u', '', $value) ?? $value;
}


function flow_calendar_intervals_overlap(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
{
    try {
        $as = new DateTimeImmutable($aStart);
        $ae = new DateTimeImmutable($aEnd);
        $bs = new DateTimeImmutable($bStart);
        $be = new DateTimeImmutable($bEnd);
    } catch (Exception) {
        return false;
    }
    return $as < $be && $bs < $ae;
}


/**
 * Dubbelbokningar bland redan lästa (tenant-filtrerade) bokningar: samma person, överlappande tid, ej avbokade.
 * Resurs saknas på bokningar, så v1 gäller bara person.
 * @return list<list<string>> par av boknings-id
 */
function flow_calendar_double_bookings(array $bookings): array
{
    $live = [];
    foreach ($bookings as $r) {
        if (is_array($r) && ($r['status'] ?? 'booked') !== 'cancelled' && (int) ($r['id'] ?? 0) > 0
            && ($r['starts_at'] ?? '') !== '' && ($r['ends_at'] ?? '') !== '') {
            $live[] = $r;
        }
    }
    $pairs = [];
    for ($i = 0, $n = count($live); $i < $n; $i++) {
        $a = array_map(static fn ($x): string => strtolower(trim((string) $x)), flow_assignees_from_row($live[$i]));
        for ($j = $i + 1; $j < $n; $j++) {
            $b = array_map(static fn ($x): string => strtolower(trim((string) $x)), flow_assignees_from_row($live[$j]));
            if (array_filter(array_intersect($a, $b), static fn (string $x): bool => $x !== '') !== []
                && flow_calendar_intervals_overlap((string) $live[$i]['starts_at'], (string) $live[$i]['ends_at'], (string) $live[$j]['starts_at'], (string) $live[$j]['ends_at'])) {
                $pairs[] = [(string) (int) $live[$i]['id'], (string) (int) $live[$j]['id']];
            }
        }
    }
    return $pairs;
}

/** AV: väntar på Jonathans ja (KRAV.md, mejlinnehåll). Ingen tolkning. Anropas inte av sidan. */
function flow_calendar_mail_suggestions(): array
{
    return [];
}


function flow_calendar_outlook_who_on_booking(array $event, array $row): bool
{
    $who = trim((string) ($event['who'] ?? ''));
    if ($who === '') {
        return false;
    }
    $company = function_exists('flow_booking_company') ? flow_booking_company($row) : null;
    $resolved = flow_resolve_person_name($who, $company);
    if ($resolved === null) {
        $resolved = flow_resolve_person_name($who);
    }
    $want = $resolved ?? $who;
    foreach (flow_assignees_from_row($row) as $name) {
        if (strcasecmp((string) $name, $want) === 0 || strcasecmp((string) $name, $who) === 0) {
            return true;
        }
    }
    return false;
}


/**
 * strong: ämnet är bokningen (synkad titel, gata, ort, kund, anteckning).
 * weak: bara jobbets namn som eget ord. Det kräver samma person.
 */
function flow_calendar_outlook_text_kind(array $event, array $row): string
{
    $titleKey = flow_calendar_compact_text((string) ($event['title'] ?? ''));
    if ($titleKey === '') {
        return '';
    }
    // Kontakten kan bära orten som Outlook-ämnet visar, medan raden i lagret
    // bara har gatan. Båda texterna får räknas.
    if (function_exists('flow_contacts_sole_paint_booking')) {
        $painted = flow_contacts_sole_paint_booking($row);
        foreach (['address', 'customer_name'] as $key) {
            $raw = trim((string) ($row[$key] ?? ''));
            $alt = trim((string) ($painted[$key] ?? ''));
            if ($alt !== '' && $alt !== $raw) {
                $row[$key] = trim($raw . ' ' . $alt);
            }
        }
    }
    $pushed = '';
    if (function_exists('flow_gp_event_title')) {
        $pushed = flow_calendar_compact_text(flow_gp_event_title($row));
    }
    if ($pushed !== '' && ($titleKey === $pushed || (strlen($pushed) >= 10 && str_contains($titleKey, $pushed)))) {
        return 'strong';
    }
    $address = flow_calendar_compact_text((string) ($row['address'] ?? ''));
    if (strlen($address) >= 8 && str_contains($titleKey, $address)) {
        return 'strong';
    }
    $street = flow_calendar_compact_text(flow_booking_street($row['address'] ?? null));
    if ($street !== '' && strlen($street) >= 8 && str_contains($titleKey, $street)) {
        return 'strong';
    }
    $city = flow_calendar_compact_text(flow_booking_city($row['address'] ?? null));
    if (($street !== '' && strlen($street) >= 4 && $titleKey === $street)
        || ($city !== '' && strlen($city) >= 4 && $titleKey === $city)) {
        return 'strong';
    }
    $customer = flow_calendar_compact_text((string) ($row['customer_name'] ?? ''));
    if ((strlen($customer) >= 8 && str_contains($titleKey, $customer))
        || ($customer !== '' && strlen($customer) >= 4 && $titleKey === $customer)) {
        return 'strong';
    }
    $notes = flow_calendar_compact_text((string) ($row['notes'] ?? ''));
    if (strlen($titleKey) >= 8 && $notes !== '' && (str_contains($notes, $titleKey) || (strlen($notes) >= 8 && str_contains($titleKey, $notes)))) {
        return 'strong';
    }
    // Kopian saknar kundnamnet. «Ps 10» står i anteckningen. «Ivan Maxborn»
    // kan ligga i anteckning eller adress utan att vara customer_name.
    $title = (string) ($event['title'] ?? '');
    $notesRaw = (string) ($row['notes'] ?? '');
    // Bara «Batteri» är jobbnamnet, även om ordet står i anteckningen.
    $titleIsJob = false;
    foreach (flow_job_types_from_row($row) as $job) {
        $label = flow_job_types()[$job] ?? '';
        if ($label !== '' && strcasecmp(trim($title), $label) === 0) {
            $titleIsJob = true;
            break;
        }
    }
    if (!$titleIsJob && flow_calendar_outlook_phrase_in($title, $notesRaw)) {
        return 'strong';
    }
    $addressRaw = (string) ($row['address'] ?? '');
    if (strlen($titleKey) >= 8 && flow_calendar_outlook_phrase_in($title, $addressRaw)) {
        return 'strong';
    }
    if ($customer !== '' && strlen($titleKey) >= 8 && str_contains($customer, $titleKey)) {
        return 'strong';
    }
    // «Batteri, Testköping»: jobbets namn och orten, utan kund. Det är bokningen
    // även när händelsen ligger i en kollegas kalender.
    $cityRaw = flow_booking_city($row['address'] ?? null);
    $cityHit = $cityRaw !== '' && flow_calendar_outlook_phrase_in($cityRaw, $title);
    $jobHit = false;
    foreach (flow_job_types_from_row($row) as $job) {
        $label = flow_job_types()[$job] ?? '';
        if ($label !== '' && flow_calendar_outlook_phrase_in($label, $title)) {
            $jobHit = true;
            break;
        }
    }
    if ($jobHit && !$cityHit) {
        $placeBlob = $addressRaw . ' ' . $cityRaw;
        if (preg_match_all('/\p{L}[\p{L}-]{3,}/u', $placeBlob, $placeWords)) {
            foreach ($placeWords[0] as $word) {
                if (flow_calendar_outlook_phrase_in((string) $word, $title)) {
                    return 'strong';
                }
            }
        }
    }
    if ($cityHit && $jobHit) {
        return 'strong';
    }
    if ($jobHit) {
        return 'weak';
    }
    return '';
}



/**
 * Ett ämnesord som eget ord. «Ps 10» i en anteckning räknas.
 * «Sol» inuti «Solkund» gör det inte.
 */
function flow_calendar_outlook_phrase_in(string $needle, string $haystack): bool
{
    $needle = trim((string) (preg_replace('/\s+/u', ' ', $needle) ?? $needle));
    $haystack = trim($haystack);
    if ($needle === '' || $haystack === '') {
        return false;
    }
    $len = function_exists('mb_strlen') ? mb_strlen($needle, 'UTF-8') : strlen($needle);
    if ($len < 3 || preg_match('/\p{L}/u', $needle) !== 1) {
        return false;
    }
    $bits = preg_split('/\s+/u', $needle) ?: [];
    $quoted = [];
    foreach ($bits as $bit) {
        if ($bit !== '') {
            $quoted[] = preg_quote($bit, '/');
        }
    }
    if ($quoted === []) {
        return false;
    }
    $pattern = '/(?<![\p{L}\p{N}])' . implode('\s+', $quoted) . '(?![\p{L}\p{N}])/ui';

    return preg_match($pattern, $haystack) === 1;
}


/**
 * Outlook-sync som är samma jobb som en FLOW-bokning ska inte ritas extra.
 * Gata, ort, kund, anteckning eller jobb plus ort räcker även när
 * kalenderns ägare inte är tilldelad. Bara jobbnamnet kräver samma person,
 * så ett privat «Sol»-möte blir kvar.
 */
function flow_calendar_outlook_is_duplicate(array $event, array $row): bool
{
    if (!flow_calendar_intervals_overlap(
        (string) ($event['starts_at'] ?? ''),
        (string) ($event['ends_at'] ?? ''),
        (string) ($row['starts_at'] ?? ''),
        (string) ($row['ends_at'] ?? '')
    )) {
        return false;
    }
    $kind = flow_calendar_outlook_text_kind($event, $row);
    if ($kind === 'strong') {
        return true;
    }
    if ($kind !== 'weak') {
        return false;
    }
    return flow_calendar_outlook_who_on_booking($event, $row);
}


function flow_calendar_debug_redact(string $value): string
{
    $value = preg_replace('/\b(?:19|20)?\d{6}[-+]?\d{4}\b/u', '[pnr]', $value) ?? $value;
    $value = preg_replace('/\b\d{10,12}\b/u', '[pnr]', $value) ?? $value;

    return $value;
}


/**
 * Varför en lagrad rad inte blir klickbar kopia. Samma villkor som
 * flow_calendar_outlook_is_duplicate, plus status och kontor som vågen
 * filtrerar bort innan jämförelsen.
 *
 * @return array{match:bool,why:list<string>,overlap:bool,text:string,who_on_booking:bool,in_wave_pool:bool}
 */
function flow_calendar_match_reject(array $event, array $row, bool $inWavePool): array
{
    $why = [];
    $status = (string) ($row['status'] ?? '');
    if ($status !== 'booked') {
        $why[] = 'status';
    }
    if (flow_booking_company($row) !== flow_selected_company()) {
        $why[] = 'office';
    }
    if (!$inWavePool && $status === 'booked' && flow_booking_company($row) === flow_selected_company()) {
        $why[] = 'window';
    }
    $overlap = flow_calendar_intervals_overlap(
        (string) ($event['starts_at'] ?? ''),
        (string) ($event['ends_at'] ?? ''),
        (string) ($row['starts_at'] ?? ''),
        (string) ($row['ends_at'] ?? '')
    );
    if (!$overlap) {
        $why[] = 'time';
    }
    $kind = flow_calendar_outlook_text_kind($event, $row);
    $whoOn = flow_calendar_outlook_who_on_booking($event, $row);
    if ($kind === '') {
        $why[] = 'text';
    } elseif ($kind === 'weak' && !$whoOn) {
        $why[] = 'who';
    }
    $match = $status === 'booked'
        && flow_booking_company($row) === flow_selected_company()
        && $inWavePool
        && flow_calendar_outlook_is_duplicate($event, $row);

    return [
        'match' => $match,
        'why' => $match ? [] : $why,
        'overlap' => $overlap,
        'text' => $kind === '' ? 'none' : $kind,
        'who_on_booking' => $whoOn,
        'in_wave_pool' => $inWavePool,
    ];
}


/**
 * Kundnamn i ämnet. «huvuds väg» och «Huvudsväg» blir samma compact-text.
 */
function flow_calendar_title_has_name(string $title, string $customer): bool
{
    $name = flow_calendar_compact_text($customer);
    if (strlen($name) < 8) {
        return false;
    }
    $titleKey = flow_calendar_compact_text($title);

    return $titleKey !== '' && str_contains($titleKey, $name);
}


/** Gata plus husnummer. Ort ensam räcker inte. */
function flow_calendar_title_has_street(string $title, ?string $address): bool
{
    $street = flow_calendar_compact_text(flow_booking_street($address));
    if ($street === '' || strlen($street) < 4 || preg_match('/\d/', $street) !== 1 || preg_match('/[a-z]/', $street) !== 1) {
        return false;
    }
    $titleKey = flow_calendar_compact_text($title);

    return $titleKey !== '' && str_contains($titleKey, $street);
}


/**
 * @return array{name:bool,street:bool}
 */
function flow_calendar_outlook_signals(string $title, array $row): array
{
    $painted = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
    $name = flow_calendar_title_has_name($title, (string) ($row['customer_name'] ?? ''))
        || flow_calendar_title_has_name($title, (string) ($painted['customer_name'] ?? ''));
    $street = flow_calendar_title_has_street($title, isset($row['address']) ? (string) $row['address'] : null)
        || flow_calendar_title_has_street($title, isset($painted['address']) ? (string) $painted['address'] : null);

    return ['name' => $name, 'street' => $street];
}


/**
 * @return array{from:DateTimeImmutable,to:DateTimeImmutable}
 */
function flow_calendar_outlook_span(array $event): array
{
    $tz = new DateTimeZone(date_default_timezone_get());
    try {
        $start = new DateTimeImmutable((string) ($event['starts_at'] ?? ''), $tz);
    } catch (Exception) {
        $start = new DateTimeImmutable('today', $tz);
    }
    $day = $start->setTime(0, 0);

    return ['from' => $day->modify('-7 days'), 'to' => $day->modify('+8 days')];
}


function flow_calendar_row_in_span(array $row, DateTimeImmutable $from, DateTimeImmutable $to): bool
{
    $start = trim((string) ($row['starts_at'] ?? ''));

    return $start !== '' && $start >= $from->format('Y-m-d H:i:s') && $start < $to->format('Y-m-d H:i:s');
}


/**
 * @param list<int> $eventIds
 * @return array<string, list<array<string,mixed>>>
 */
function flow_calendar_graph_bookings(FlowStore $store, array $eventIds): array
{
    $want = [];
    foreach ($eventIds as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $want[$id] = true;
        }
    }
    if ($want === [] || !function_exists('flow_outlook_booking_ids_for_graph')) {
        return [];
    }
    $out = [];
    foreach (array_keys($want) as $eventId) {
        $rows = [];
        foreach (flow_outlook_booking_ids_for_graph($eventId) as $bookingId) {
            $row = flow_get_booking($store, $bookingId);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        $out[$eventId] = $rows;
    }

    return $out;
}


/**
 * Graph-id först. Annars namn och/eller gata+nummer inom ±7 dagar, samma
 * kontor, inte avbokad. Båda signalerna vinner över en. Flera på samma
 * nivå öppnar inget.
 *
 * @param list<array<string,mixed>> $rows
 * @param list<array<string,mixed>> $graphRows
 * @return array{row:?array<string,mixed>,via:string,ambiguous:bool,tied:list<int>,tier:string}
 */
function flow_calendar_outlook_pick(array $event, array $rows, array $graphRows): array
{
    $empty = ['row' => null, 'via' => '', 'ambiguous' => false, 'tied' => [], 'tier' => ''];
    if (str_starts_with((string) ($event['event_id'] ?? ''), 'extbusy')) {
        return $empty; // extern kalender (flow_mail_calendar_busy_events): aldrig en bokning, vad titeln än säger
    }
    $office = flow_selected_company();
    $liveGraph = [];
    foreach ($graphRows as $row) {
        if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
            continue;
        }
        if ((string) ($row['status'] ?? '') === 'cancelled') {
            continue;
        }
        if (flow_booking_company($row) !== $office) {
            continue;
        }
        $liveGraph[(int) $row['id']] = $row;
    }
    if (count($liveGraph) === 1) {
        return ['row' => array_values($liveGraph)[0], 'via' => 'graph', 'ambiguous' => false, 'tied' => [], 'tier' => 'graph'];
    }
    if (count($liveGraph) > 1) {
        return ['row' => null, 'via' => 'graph', 'ambiguous' => true, 'tied' => array_keys($liveGraph), 'tier' => 'graph'];
    }
    $span = flow_calendar_outlook_span($event);
    $title = (string) ($event['title'] ?? '');
    $both = [];
    $one = [];
    foreach ($rows as $row) {
        if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
            continue;
        }
        if ((string) ($row['status'] ?? '') === 'cancelled') {
            continue;
        }
        if (flow_booking_company($row) !== $office) {
            continue;
        }
        if (!flow_calendar_row_in_span($row, $span['from'], $span['to'])) {
            continue;
        }
        $signals = flow_calendar_outlook_signals($title, $row);
        $id = (int) $row['id'];
        if ($signals['name'] && $signals['street']) {
            $both[$id] = $row;
        } elseif ($signals['name'] || $signals['street']) {
            $one[$id] = $row;
        }
    }
    $pool = $both !== [] ? $both : $one;
    $tier = $both !== [] ? 'both' : ($one !== [] ? 'one' : '');
    if (count($pool) === 1) {
        return ['row' => array_values($pool)[0], 'via' => 'near', 'ambiguous' => false, 'tied' => [], 'tier' => $tier];
    }
    if (count($pool) > 1) {
        return ['row' => null, 'via' => 'near', 'ambiguous' => true, 'tied' => array_keys($pool), 'tier' => $tier];
    }

    return $empty;
}


/**
 * @param array{row:?array<string,mixed>,via:string,ambiguous:bool,tied:list<int>,tier:string} $pick
 * @return array<string,mixed>
 */
function flow_calendar_match_candidate(array $event, array $row, bool $inWavePool, array $pick): array
{
    $painted = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
    $storedAssignee = trim((string) ($row['_assignee_stored'] ?? ''));
    if ($storedAssignee === '') {
        $storedAssignee = trim((string) ($row['assignee'] ?? ''));
    }
    $storedCompany = array_key_exists('_company_stored', $row)
        ? trim((string) $row['_company_stored'])
        : trim((string) ($row['company'] ?? ''));
    $address = flow_calendar_debug_redact(trim((string) ($row['address'] ?? '')));
    $paintedAddress = flow_calendar_debug_redact(trim((string) ($painted['address'] ?? '')));
    $customer = flow_calendar_debug_redact(trim((string) ($row['customer_name'] ?? '')));
    $paintedCustomer = flow_calendar_debug_redact(trim((string) ($painted['customer_name'] ?? '')));
    $title = (string) ($event['title'] ?? '');
    $notes = (string) ($row['notes'] ?? '');
    $signals = flow_calendar_outlook_signals($title, $row);
    $verdict = flow_calendar_match_reject($event, $row, $inWavePool);
    $id = (int) ($row['id'] ?? 0);
    $pickedId = (int) (($pick['row']['id'] ?? 0));
    $match = $pickedId > 0 && $pickedId === $id;
    $why = [];
    if (!$match) {
        $status = (string) ($row['status'] ?? '');
        if ($status === 'cancelled') {
            $why[] = 'status';
        } elseif (flow_booking_company($row) !== flow_selected_company()) {
            $why[] = 'office';
        } elseif (in_array($id, $pick['tied'] ?? [], true)) {
            $why[] = 'ambiguous';
        } elseif ($signals['name'] || $signals['street']) {
            $why[] = 'rank';
        } else {
            $why[] = 'text';
        }
    }
    $local = static function (string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($value))->format('c');
        } catch (Exception) {
            return $value;
        }
    };
    $out = [
        'id' => (int) ($row['id'] ?? 0),
        'customer_name' => $customer,
        'address' => $address,
        'city' => flow_calendar_debug_redact(flow_booking_city($row['address'] ?? null)),
        'job_type' => (string) ($row['job_type'] ?? ''),
        'job_labels' => array_values(array_map(
            static fn(string $job): string => (string) (flow_job_types()[$job] ?? $job),
            flow_job_types_from_row($row)
        )),
        'assignee_raw' => flow_calendar_debug_redact($storedAssignee),
        'assignees' => flow_assignees_from_row($row),
        'company_raw' => flow_calendar_debug_redact($storedCompany),
        'company' => flow_booking_company($row),
        'starts_at' => (string) ($row['starts_at'] ?? ''),
        'ends_at' => (string) ($row['ends_at'] ?? ''),
        'starts_local' => $local((string) ($row['starts_at'] ?? '')),
        'ends_local' => $local((string) ($row['ends_at'] ?? '')),
        'status' => (string) ($row['status'] ?? ''),
        'notes_has_title' => $title !== '' && $notes !== '' && flow_calendar_outlook_phrase_in($title, $notes),
        'name' => $signals['name'],
        'street' => $signals['street'],
        'via' => $match ? (string) ($pick['via'] ?? '') : '',
        'match' => $match,
        'why' => $match ? [] : $why,
        'overlap' => $verdict['overlap'],
        'text' => ($signals['name'] || $signals['street']) ? 'strong' : 'none',
        'who_on_booking' => $verdict['who_on_booking'],
        'in_wave_pool' => $verdict['in_wave_pool'],
    ];
    if ($paintedAddress !== '' && $paintedAddress !== $address) {
        $out['painted_address'] = $paintedAddress;
    }
    if ($paintedCustomer !== '' && $paintedCustomer !== $customer) {
        $out['painted_customer'] = $paintedCustomer;
    }

    return $out;
}


/**
 * @return list<array<string,mixed>>
 */
function flow_calendar_debug_day_rows_query(FlowStore $store, string $fromSql, string $toSql): array
{
    if (method_exists($store, 'pdo')) {
        $mode = function_exists('flow_booking_query_mode') ? flow_booking_query_mode($store->pdo()) : ['ends_sort' => false];
        $rows = [];
        foreach (flow_booking_repository($store->pdo())->debugDay($toSql, $fromSql, !empty($mode['ends_sort'])) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $storedAssignee = trim((string) ($row['assignee'] ?? ''));
            $storedCompany = trim((string) ($row['company'] ?? ''));
            $hydrated = flow_hydrate_booking($row);
            $hydrated['_assignee_stored'] = $storedAssignee;
            $hydrated['_company_stored'] = $storedCompany;
            $rows[] = $hydrated;
        }

        return $rows;
    }

    return flow_bookings_between($store, $fromSql, $toSql);
}

/**
 * @return list<array<string,mixed>>
 */
function flow_calendar_debug_day_rows(FlowStore $store, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $to->format('Y-m-d H:i:s');
    $memoKey = flow_calendar_memo_key('span', $fromSql . '|' . $toSql);
    if ($memoKey !== '' && isset($GLOBALS['_FLOW_CAL_MEMO'][$memoKey]) && is_array($GLOBALS['_FLOW_CAL_MEMO'][$memoKey])) {
        return $GLOBALS['_FLOW_CAL_MEMO'][$memoKey];
    }
    flow_calendar_read_tally('span');
    $rows = flow_calendar_debug_day_rows_query($store, $fromSql, $toSql);
    if ($memoKey !== '') {
        if (!isset($GLOBALS['_FLOW_CAL_MEMO']) || !is_array($GLOBALS['_FLOW_CAL_MEMO'])) {
            $GLOBALS['_FLOW_CAL_MEMO'] = [];
        }
        $GLOBALS['_FLOW_CAL_MEMO'][$memoKey] = $rows;
    }

    return $rows;
}


/** Diagnosen är ett adminverktyg hos kunderna (#1914). Flow (tenant 1) är oförändrad. */
function flow_calendar_match_debug_allowed(): bool
{
    return flow_tenant_param() === 1 || flow_is_admin();
}

/**
 * Läsning: för ett datum, varje Outlook-händelse och varför ingen bokning
 * öppnas. date=ÅÅÅÅ-MM-DD, who tomt eller all = alla den dagen.
 * Inga personnummer, telefoner, e-post eller anteckningstext.
 *
 * @param list<array<string,mixed>>|null $events null hämtar veckans Outlook
 * @return array<string,mixed>
 */
function flow_calendar_match_debug(FlowStore $store, string $date, string $who = '', ?array $events = null): array
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $date = trim($date);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('date ska vara ÅÅÅÅ-MM-DD.');
    }
    $day = $parsed->setTime(0, 0);
    $next = $day->modify('+1 day');
    $who = trim($who);
    $whoAll = $who === '' || strcasecmp($who, 'all') === 0;
    $monday = flow_monday_of($day);
    $weekTo = $monday->modify('+5 days');
    $pool = flow_calendar_office_bookings($store, $monday, $weekTo, false); // Outlook-matchning mot riktiga bokningar, aldrig serie-förekomster
    $poolIds = [];
    foreach ($pool as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
            $poolIds[(int) $row['id']] = true;
        }
    }
    $graphError = '';
    if ($events === null) {
        $events = [];
        if (function_exists('flow_gp_week_events_cached')) {
            try {
                // Skip-kontrollen laddar även inkorg_graph.php, där flow_graph_api() finns (#1914).
                if (flow_gp_week_refresh_skip() === '') {
                    $events = flow_gp_week_events_cached($monday, null, null);
                } else {
                    $graphError = 'Outlook är inte anslutet.';
                }
            } catch (Throwable $e) {
                flow_log_uncaught('calendar-match-debug', $e);
                $graphError = 'Outlook kunde inte läsas.';
                $events = [];
            }
        }
    }
    $dayEvents = [];
    foreach ($events as $event) {
        if (!is_array($event)) {
            continue;
        }
        if (!flow_calendar_intervals_overlap(
            (string) ($event['starts_at'] ?? ''),
            (string) ($event['ends_at'] ?? ''),
            $day->format('Y-m-d H:i:s'),
            $next->format('Y-m-d H:i:s')
        )) {
            continue;
        }
        if (!$whoAll) {
            $eventWho = trim((string) ($event['who'] ?? ''));
            $resolved = flow_resolve_person_name($eventWho, flow_selected_company()) ?? $eventWho;
            $want = flow_resolve_person_name($who, flow_selected_company()) ?? $who;
            if (strcasecmp($eventWho, $who) !== 0 && strcasecmp($eventWho, $want) !== 0 && strcasecmp($resolved, $want) !== 0) {
                continue;
            }
        }
        $dayEvents[] = $event;
    }
    $spanFrom = $day->modify('-7 days');
    $spanTo = $day->modify('+8 days');
    $rows = flow_calendar_debug_day_rows($store, $spanFrom, $spanTo);
    $graphByEvent = flow_calendar_graph_bookings($store, array_map(
        static fn(array $event): string => (string) ($event['event_id'] ?? ''),
        $dayEvents
    ));
    $local = static function (string $value): string {
        try {
            return (new DateTimeImmutable($value))->format('c');
        } catch (Exception) {
            return $value;
        }
    };
    $outEvents = [];
    foreach ($dayEvents as $event) {
        $eventId = trim((string) ($event['event_id'] ?? ''));
        $graphRows = $eventId !== '' ? ($graphByEvent[$eventId] ?? []) : [];
        $eventRows = $rows;
        $seen = [];
        foreach ($eventRows as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $seen[(int) $row['id']] = true;
            }
        }
        foreach ($graphRows as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0 && !isset($seen[(int) $row['id']])) {
                $eventRows[] = $row;
                $seen[(int) $row['id']] = true;
            }
        }
        $pick = flow_calendar_outlook_pick($event, $eventRows, $graphRows);
        $eventSpan = flow_calendar_outlook_span($event);
        $candidates = [];
        foreach ($eventRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!flow_calendar_row_in_span($row, $eventSpan['from'], $eventSpan['to'])
                && (int) ($row['id'] ?? 0) !== (int) (($pick['row']['id'] ?? 0))) {
                $isGraph = false;
                foreach ($graphRows as $graphRow) {
                    if (is_array($graphRow) && (int) ($graphRow['id'] ?? 0) === (int) ($row['id'] ?? 0)) {
                        $isGraph = true;
                        break;
                    }
                }
                if (!$isGraph) {
                    continue;
                }
            }
            $id = (int) ($row['id'] ?? 0);
            $candidates[] = flow_calendar_match_candidate($event, $row, isset($poolIds[$id]), $pick);
        }
        $matched = (int) (($pick['row']['id'] ?? 0));
        $outEvents[] = [
            'who' => (string) ($event['who'] ?? ''),
            'event_id' => $eventId,
            'via' => $matched > 0 ? (string) ($pick['via'] ?? '') : '',
            'span_from' => $eventSpan['from']->format('Y-m-d'),
            'span_to' => $eventSpan['to']->format('Y-m-d'),
            'title' => flow_calendar_debug_redact((string) ($event['title'] ?? '')),
            'starts_at' => (string) ($event['starts_at'] ?? ''),
            'ends_at' => (string) ($event['ends_at'] ?? ''),
            'starts_local' => $local((string) ($event['starts_at'] ?? '')),
            'ends_local' => $local((string) ($event['ends_at'] ?? '')),
            'all_day' => !empty($event['all_day']),
            'matched_id' => $matched > 0 ? $matched : null,
            'candidates' => $candidates,
        ];
    }

    return [
        'ok' => true,
        'read_only' => true,
        'date' => $day->format('Y-m-d'),
        'who' => $whoAll ? 'all' : $who,
        'company' => flow_selected_company(),
        'tz' => $tz->getName(),
        'week_from' => $monday->format('Y-m-d H:i:s'),
        'week_to' => $weekTo->format('Y-m-d H:i:s'),
        'pool' => count($poolIds),
        'graph_error' => $graphError,
        'compares' => [
            'graph' => 'Ett sparat Graph-id som pekar på en bokning öppnas först. Kopian på en annan postlåda har ett annat id.',
            'span' => 'Utan id söks bokningar vars start ligger inom ±7 dagar från händelsen. Klockslaget behöver inte överlappa.',
            'office' => 'Bara valt kontor. Huvudkontor, hq och flow är samma nyckel.',
            'text' => 'Träff kräver kundnamn eller gata plus husnummer i ämnet. «huvuds väg 23» och «Huvudsväg 23» är samma. Ort, jobbnamn eller «Ps 10» räcker inte.',
            'rank' => 'Namn och gata tillsammans vinner över bara en av dem. why=rank är en svagare träff. why=ambiguous betyder flera likvärdiga, och då öppnas inget.',
            'status' => 'Avbokad rad öppnas inte, varken via id eller via text.',
            'paint' => 'Adress och kundnamn läses också från kontakten när flow_contacts_sole_paint_booking fyller i dem.',
        ],
        'events' => $outEvents,
    ];
}


/**
 * @param list<array<string,mixed>> $outlookEvents
 * @param list<array<string,mixed>> $bookings
 * @return list<array<string,mixed>>
 */
function flow_calendar_drop_duplicate_outlook(array $outlookEvents, array $bookings): array
{
    if ($outlookEvents === [] || $bookings === []) {
        return array_values($outlookEvents);
    }
    $out = [];
    foreach ($outlookEvents as $event) {
        if (!is_array($event)) {
            continue;
        }
        $dup = false;
        foreach ($bookings as $row) {
            if (is_array($row) && flow_calendar_outlook_is_duplicate($event, $row)) {
                $dup = true;
                break;
            }
        }
        if (!$dup) {
            $out[] = $event;
        }
    }
    return $out;
}



function flow_calendar_outlook_booking_row(array $event): ?array
{
    $row = $event['booking'] ?? null;
    if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
        return null;
    }
    return $row;
}


/**
 * Kopian behåller sitt ämne («Batteri, Testköping») men bär bokningens id
 * så klicket öppnar dialogen. Filter Alla använder samma kontorslista.
 *
 * @param list<array<string,mixed>> $outlookEvents
 * @param list<array<string,mixed>> $bookings
 * @return list<array<string,mixed>>
 */
function flow_calendar_outlook_with_bookings(array $outlookEvents, array $bookings): array
{
    unset($bookings);
    $store = null;
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
        } catch (Throwable) {
            $store = null;
        }
    }
    $events = [];
    foreach ($outlookEvents as $event) {
        if (is_array($event)) {
            $events[] = $event;
        }
    }
    $rows = [];
    $graphByEvent = [];
    if ($store instanceof FlowStore && $events !== []) {
        $from = null;
        $to = null;
        foreach ($events as $event) {
            $span = flow_calendar_outlook_span($event);
            if (!$from instanceof DateTimeImmutable || $span['from'] < $from) {
                $from = $span['from'];
            }
            if (!$to instanceof DateTimeImmutable || $span['to'] > $to) {
                $to = $span['to'];
            }
        }
        if ($from instanceof DateTimeImmutable && $to instanceof DateTimeImmutable) {
            $rows = flow_calendar_debug_day_rows($store, $from, $to);
        }
        $graphByEvent = flow_calendar_graph_bookings($store, array_map(
            static fn(array $event): string => (string) ($event['event_id'] ?? ''),
            $events
        ));
    }
    $out = [];
    foreach ($events as $event) {
        $eventId = trim((string) ($event['event_id'] ?? ''));
        $graphRows = $eventId !== '' ? ($graphByEvent[$eventId] ?? []) : [];
        $pick = flow_calendar_outlook_pick($event, $rows, $graphRows);
        if (is_array($pick['row'] ?? null)) {
            $event['booking'] = $pick['row'];
        }
        $out[] = $event;
    }

    return $out;
}


/**
 * @param list<array<string,mixed>> $bookings
 * @param list<array<string,mixed>> $outlookEvents
 * @return list<array<string,mixed>>
 */
function flow_calendar_bookings_without_linked_outlook(array $bookings, array $outlookEvents): array
{
    $linked = [];
    foreach ($outlookEvents as $event) {
        if (!is_array($event)) {
            continue;
        }
        $row = flow_calendar_outlook_booking_row($event);
        if ($row !== null && flow_calendar_intervals_overlap(
            (string) ($event['starts_at'] ?? ''),
            (string) ($event['ends_at'] ?? ''),
            (string) ($row['starts_at'] ?? ''),
            (string) ($row['ends_at'] ?? '')
        )) {
            $linked[(int) $row['id']] = true;
        }
    }
    if ($linked === []) {
        return array_values($bookings);
    }
    $out = [];
    foreach ($bookings as $row) {
        if (!is_array($row) || isset($linked[(int) ($row['id'] ?? 0)])) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}


/**
 * Synlig lista plus kontorets bokningar. Gäller who=all (Alla) likaväl som
 * ett personfilter. Kopian blir knappen; bokningskortet ritas inte en gång till.
 *
 * @param list<array<string,mixed>> $visible
 * @param list<array<string,mixed>> $office
 * @param list<array<string,mixed>> $outlookEvents
 * @return array{bookings:list<array<string,mixed>>,outlook:list<array<string,mixed>>}
 */
function flow_calendar_prepare_visible(array $visible, array $office, array $outlookEvents): array
{
    unset($office);
    $outlookEvents = flow_calendar_outlook_with_bookings(flow_calendar_merge_outlook($outlookEvents), []);
    $byId = [];
    foreach ($visible as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
            $byId[(int) $row['id']] = $row;
        }
    }
    foreach ($outlookEvents as $event) {
        if (!is_array($event)) {
            continue;
        }
        $row = flow_calendar_outlook_booking_row($event);
        if ($row !== null) {
            $byId[(int) $row['id']] = $row;
        }
    }
    $visible = flow_calendar_bookings_without_linked_outlook(array_values($byId), $outlookEvents);

    return ['bookings' => $visible, 'outlook' => $outlookEvents];
}


/**
 * Död Outlook först, bokningskort sen, kopian som är knappen sist.
 * Sist i DOM ligger över och tar klicket.
 *
 * @param list<array<string,mixed>> $entries
 * @return list<array<string,mixed>>
 */
function flow_calendar_paint_order(array $entries): array
{
    $dead = [];
    $cards = [];
    $linked = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        if (($entry['kind'] ?? '') === 'outlook') {
            $event = is_array($entry['event'] ?? null) ? $entry['event'] : [];
            if (flow_calendar_outlook_booking_row($event) !== null) {
                $linked[] = $entry;
            } else {
                $dead[] = $entry;
            }
            continue;
        }
        $cards[] = $entry;
    }
    return array_merge($dead, $cards, $linked);
}


function flow_calendar_filter_next(?string $whoFilter, ?string $jobFilter, string $kind, string $value, ?string $company = null): array
{
    unset($company);
    if ($kind === 'who') {
        if ($whoFilter === $value && $jobFilter === null) {
            return ['who' => 'all', 'job' => 'all'];
        }
        return ['who' => $value, 'job' => 'all'];
    }
    if ($jobFilter === $value && $whoFilter === null) {
        return ['who' => 'all', 'job' => 'all'];
    }
    return ['who' => 'all', 'job' => $value];
}


function flow_booking_matches_filter(array $row, ?string $who, ?string $job): bool
{
    if ($who !== null && $who !== '') {
        $hit = false;
        foreach (preg_split('/\s*,\s*/', $who) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            $want = flow_resolve_person_name($part, flow_booking_company($row));
            if ($want !== null && in_array($want, flow_assignees_from_row($row), true)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    if ($job !== null && $job !== '') {
        $hit = false;
        foreach (preg_split('/\s*,\s*/', $job) ?: [] as $part) {
            $key = flow_normalize_job_key(trim((string) $part));
            if ($key !== null && flow_booking_has_job($row, $key)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    return true;
}


function flow_filter_bookings(array $rows, ?string $who, ?string $job): array
{
    if ($who === null && $job === null) {
        return $rows;
    }
    return array_values(array_filter(
        $rows,
        static fn(array $row): bool => flow_booking_matches_filter($row, $who, $job)
    ));
}


function flow_normalize_job_type(?string $job): ?string
{
    if ($job === null) {
        return null;
    }
    $job = strtolower(trim($job));
    return isset(flow_job_types()[$job]) ? $job : null;
}


/** @return list<string> */
function flow_parse_job_types(mixed $raw): array
{
    $keys = [];
    if (is_array($raw)) {
        foreach ($raw as $item) {
            if (is_array($item)) {
                $keys = array_merge($keys, flow_parse_job_types($item));
                continue;
            }
            $keys = array_merge($keys, flow_parse_job_types((string) $item));
        }
    } else {
        $text = trim((string) $raw);
        if ($text !== '') {
            foreach (preg_split('/\s*,\s*/', $text) ?: [] as $item) {
                $key = flow_normalize_job_type($item !== '' ? $item : null);
                if ($key !== null) {
                    $keys[] = $key;
                }
            }
        }
    }
    $picked = [];
    foreach (array_keys(flow_job_types()) as $key) {
        if (in_array($key, $keys, true)) {
            $picked[] = $key;
        }
    }
    return $picked;
}


/** @return list<string> */
function flow_job_types_from_row(array $row): array
{
    return flow_parse_job_types($row['job_type'] ?? null);
}


function flow_job_types_join(array $jobs): ?string
{
    $jobs = flow_parse_job_types($jobs);
    return $jobs !== [] ? implode(',', $jobs) : null;
}


function flow_job_types_label(array $row): string
{
    $labels = [];
    foreach (flow_job_types_from_row($row) as $job) {
        $labels[] = flow_job_types()[$job];
    }
    return implode(' · ', $labels);
}


function flow_booking_has_job(array $row, string $job): bool
{
    $job = flow_normalize_job_type($job);
    return $job !== null && in_array($job, flow_job_types_from_row($row), true);
}


/**
 * Klick i kalendern med produktfilter. Tiden kommer ur kundens jobbtyp (src/job_types.php): halvdag, dag eller vecka.
 * Sparade bokningar lämnas orörda.
 *
 * @return array{0: string, 1: string}|null
 */
function flow_booking_product_click_span(?string $job, string $startIso): ?array
{
    $job = flow_normalize_job_type($job);
    $day = substr($startIso, 0, 10);
    if ($job === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        return null;
    }
    $cfg = flow_job_config()[$job];
    if ($cfg['span'] === 'halvdag') {
        $minutes = (int) substr($startIso . 'T00', 11, 2) * 60;
        if (preg_match('/T\d{2}:(\d{2})/', $startIso, $m) === 1) {
            $minutes += (int) $m[1];
        }
        [$midH, $midM] = array_map('intval', explode(':', (string) $cfg['mid']));
        if ($minutes < $midH * 60 + $midM) {
            return [$day . 'T' . $cfg['start'], $day . 'T' . $cfg['mid']];
        }
        return [$day . 'T' . $cfg['mid'], $day . 'T' . $cfg['end']];
    }
    if ($cfg['span'] === 'dag') {
        return [$day . 'T' . $cfg['start'], $day . 'T' . $cfg['end']];
    }
    if ($cfg['span'] === 'vecka') {
        $clicked = new DateTimeImmutable($day . ' 00:00:00');
        $monday = $clicked->modify('-' . ((int) $clicked->format('N') - 1) . ' days')->setTime(0, 0);
        $saturday = $monday->modify('+5 days');
        return [$monday->format('Y-m-d') . 'T00:00', $saturday->format('Y-m-d') . 'T00:00'];
    }
    return null;
}


/** @return list<string> Klockslag HH:MM i halvtimmessteg. */
function flow_booking_half_hour_labels(): array
{
    $labels = [];
    for ($minutes = 0; $minutes < 24 * 60; $minutes += 30) {
        $labels[] = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
    return $labels;
}


/**
 * Namn som redan har en bokning som överlappar intervallet.
 * Varning, inte spärr: den nya tiden sparas ändå.
 *
 * @param list<string> $names
 * @return list<string>
 */
function flow_booking_assignee_overlap(FlowStore $store, array $names, string $starts, string $ends, int $ignoreId = 0): array
{
    $want = [];
    foreach ($names as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $want[strtolower($name)] = $name;
        }
    }
    if ($want === [] || $starts === '' || $ends === '') {
        return [];
    }
    $hits = [];
    foreach ($store->bookingsBetween($starts, $ends) as $row) {
        if (!is_array($row) || (int) ($row['id'] ?? 0) === $ignoreId) {
            continue;
        }
        if (($row['status'] ?? 'booked') === 'cancelled') {
            continue;
        }
        foreach (flow_assignees_from_row($row) as $name) {
            $key = strtolower(trim((string) $name));
            if ($key !== '' && isset($want[$key])) {
                $hits[$key] = $want[$key];
            }
        }
    }
    return array_values($hits);
}


function flow_booking_note_overlap(FlowStore $store, array $names, string $starts, string $ends, int $ignoreId = 0): void
{
    unset($GLOBALS['_FLOW_BOOKING_OVERLAP_NOTE']);
    if (flow_booking_assignee_overlap($store, $names, $starts, $ends, $ignoreId) !== []) {
        $GLOBALS['_FLOW_BOOKING_OVERLAP_NOTE'] = 'Samma person är redan bokad då.';
    }
}


function flow_booking_assert_schedule(string $starts, string $ends): void
{
    if (flow_booking_is_all_day($starts, $ends)) {
        return;
    }
    try {
        $start = new DateTimeImmutable($starts);
        $end = new DateTimeImmutable($ends);
    } catch (Exception) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    $startMin = (int) $start->format('i');
    $endMin = (int) $end->format('i');
    if (!in_array($startMin, [0, 30], true) || !in_array($endMin, [0, 30], true)) {
        throw new InvalidArgumentException('Välj hel- eller halvtimme.');
    }
    $minutes = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
    if ($minutes < 60) {
        throw new InvalidArgumentException('Bokningen måste vara minst en timme.');
    }
}


/**
 * Kundens bokningsregler (etapp 11h): katalognyckeln `booking_rules` (callable eller array). Kärnan har inga egna:
 * `company` (bolag som reglerna gäller), `crew_region` (ansvarsmatrisens region för arbetslaget), `wednesday_names`
 * (namn som aldrig bokas en onsdag), `wednesday_message`, `span_job` (jobbtyp vars tid tvingas till ett fast par dagar)
 * och `span_from` (callable: startdatum => [starts_at, ends_at]). Kund utan nyckeln har inga sådana regler.
 *
 * @return array<string, mixed>
 */
function flow_booking_rules(): array
{
    $rules = flow_customer_catalog('booking_rules');
    return is_array($rules) ? $rules : [];
}


/** True när kundens bokningsregler gäller bolaget. Tomt regelbolag gäller aldrig. */
function flow_booking_rules_apply(string $company): bool
{
    $own = trim((string) (flow_booking_rules()['company'] ?? ''));
    return $own !== '' && $company === $own;
}


function flow_booking_span_job(): string
{
    return (string) (flow_booking_rules()['span_job'] ?? '');
}


function flow_booking_rules_wednesday_message(): string
{
    return (string) (flow_booking_rules()['wednesday_message'] ?? 'Den personen bokas inte på en onsdag.');
}


function flow_branch_names_block_wednesday(array $names): bool
{
    $blocked = flow_booking_rules()['wednesday_names'] ?? [];
    if (!is_array($blocked) || $blocked === []) {
        return false;
    }
    foreach ($names as $name) {
        if (in_array($name, $blocked, true)) {
            return true;
        }
    }
    return false;
}


/**
 * Fast dagpar för kundens `span_job` (Flow: Filial-sol, se kunder/flow/bokning_regler.php).
 *
 * @return array{starts_at:string,ends_at:string}
 */
function flow_branch_sol_span_from(string $starts): array
{
    $from = flow_booking_rules()['span_from'] ?? null;
    if (!is_callable($from)) {
        throw new InvalidArgumentException(flow_booking_rules_wednesday_message());
    }
    return $from($starts);
}


/**
 * One path for who stays on a Filial job. Extra names are dropped.
 * Sol spans are forced onto Monday–Tuesday or Thursday–Friday.
 *
 * @param list<string> $names
 * @return array{names:list<string>,starts:string,ends:string}
 */
function flow_branch_lock_booking(string $company, mixed $job, array $names, string $starts, string $ends): array
{
    if (!flow_booking_rules_apply($company)) {
        return ['names' => $names, 'starts' => $starts, 'ends' => $ends];
    }
    $jobs = flow_parse_job_types($job);
    $kind = $jobs[0] ?? '';
    $crew = $kind !== '' ? flow_branch_job_crew($kind) : [];
    if ($crew !== []) {
        $names = $crew;
    }
    if ($kind !== '' && $kind === flow_booking_span_job()) {
        $pair = flow_branch_sol_span_from($starts);
        $starts = $pair['starts_at'];
        $ends = $pair['ends_at'];
    } elseif (flow_branch_names_block_wednesday($names) && flow_branch_span_hits_wednesday($starts, $ends)) {
        throw new InvalidArgumentException(flow_booking_rules_wednesday_message());
    }
    return ['names' => $names, 'starts' => $starts, 'ends' => $ends];
}

/**
 * Kalenderkortet behåller den ikryssade montören ovanpå arbetslaget.
 * Orderbokning skickar inte flaggan och tappar fortfarande extra namn.
 *
 * @param list<string> $locked
 * @param list<string> $posted
 * @param array<string, mixed> $fields
 * @return list<string>
 */
function flow_booking_with_posted_names(array $locked, array $posted, array $fields): array
{
    if (empty($fields['keep_posted_assignees'])) {
        return $locked;
    }
    foreach ($posted as $name) {
        if ($name !== '' && !in_array($name, $locked, true)) {
            $locked[] = $name;
        }
    }
    return $locked;
}


/**
 * Namn på bokningen, eller platshållarkunden «·» när namnet är tomt. «·» lagras
 * aldrig som kundnamn på bokningsraden (anroparen sätter tomt namn).
 *
 * @return array<string, mixed>
 */
function flow_booking_customer_for_name(FlowStore $store, string $name): array
{
    if (trim($name) !== '') {
        return flow_find_or_create_customer($store, $name);
    }
    flow_booking_load_contacts_copies();

    return flow_contacts_copies_placeholder_customer($store);
}

/** Popuptexten när e-posten tillhör en befintlig kontakt (Jonathans ordalydelse 5/12 2026, ändra inte ett tecken). */
function flow_booking_contact_popup_text(): string
{
    return 'Nu hämtar vi alla kontaktuppgifter från kontakten som tillhör den mejl du angivit. Om du ändrar någon av kontaktuppgifterna i bokningen så kommer det också sparas i kontakten.';
}

/**
 * Kontakten som hör till en e-postadress hos samma kund (tenant), för bokningsformulärets uppslag (#1120).
 * Läser bara. Skapar aldrig en kontakt. Tvetydig eller saknad träff ger null.
 *
 * @return array{contact_id:string,name:string,email:string,phone:string,address:string,postal_code:string,city:string}|null
 */
function flow_booking_contact_by_email(string $email): ?array
{
    $email = trim($email);
    if ($email === '' || !function_exists('flow_contacts_sole_unique_channel_contact') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return null;
    }
    $contact = flow_contacts_sole_unique_channel_contact($email, '');
    if (!is_array($contact)) {
        return null;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $id = trim((string) ($contact['id'] ?? $view['id'] ?? ''));
    if ($id === '') {
        return null;
    }
    $street = trim((string) ($contact['street'] ?? ''));

    return [
        'contact_id' => $id,
        'name' => (string) ($view['name'] ?? ''),
        'email' => (string) ($view['email'] ?? ''),
        'phone' => (string) ($view['phone'] ?? ''),
        'address' => $street !== '' ? $street : (string) ($view['display'] ?? ''),
        'postal_code' => (string) ($view['postal'] ?? ''),
        'city' => (string) ($view['city'] ?? ''),
    ];
}

/**
 * Boka från Att göra (?kontakt=<id>): samma seed som from_reminder, ur kontakten. Id:t är klientstyrt: kontakten läses tenant-scopat
 * (flow_kontakt_fetch) och ett bolag användaren saknar ger null (inget seed). Läser bara; GET skriver ingen bokning.
 *
 * @return array<string, mixed>|null
 */
function flow_booking_kontakt_seed(string $id): ?array
{
    $id = trim($id);
    if ($id === '' || strlen($id) > 100 || !function_exists('flow_kontakt_fetch') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return null;
    }
    $contact = flow_kontakt_fetch($id);
    if (!is_array($contact) || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($contact['company'] ?? null))) {
        return null;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $street = trim((string) ($contact['street'] ?? ''));

    return [
        'id' => 0,
        'contact_id' => $id,
        'name' => (string) ($view['name'] ?? ''),
        'email' => (string) ($view['email'] ?? ''),
        'phone' => (string) ($view['phone'] ?? ''),
        'address' => $street !== '' ? $street : (string) ($view['display'] ?? ''),
        'postal' => (string) ($view['postal'] ?? ''),
        'city' => (string) ($view['city'] ?? ''),
    ];
}

function flow_create_booking(
    FlowStore $store,
    string $customerName,
    array|string $assignees,
    string $startsAt,
    ?string $endsAt = null,
    mixed $jobType = null,
    array $details = [],
    bool $notifyCustomer = true
): array {
    $explicitCompany = flow_normalize_company($details['company'] ?? null);
    // Automatisk bokning via order: hård spärr mot dubbelbokning av samma person. Manuell bokning varnar bara.
    $blockOverlap = !empty($details['block_overlap']);
    $names = flow_assignees_from_input($details);
    if (!$names) {
        $names = $assignees;
    }
    $unscoped = flow_parse_assignees($names);
    $company = $explicitCompany ?? flow_infer_company_from_names($unscoped) ?? flow_selected_company();
    $names = flow_parse_assignees($names, $company);
    $names = flow_require_installers($names);
    $starts = flow_parse_datetime($startsAt);
    if (!$starts) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    $ends = flow_parse_datetime($endsAt);
    if (!$ends) {
        $ends = (new DateTimeImmutable($starts))->modify('+60 minutes')->format('Y-m-d H:i:s');
    }
    [$starts, $ends] = flow_booking_clamp_allday($starts, $ends);
    $postedNames = $names;
    $locked = flow_branch_lock_booking($company, $jobType, $names, $starts, $ends);
    $names = flow_require_installers(flow_booking_with_posted_names($locked['names'], $postedNames, $details));
    $starts = $locked['starts'];
    $ends = $locked['ends'];
    flow_booking_assert_schedule($starts, $ends);
    flow_booking_note_overlap($store, $names, $starts, $ends, 0);
    unset($GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE']);
    $inheritContact = trim((string) ($details['contact_id'] ?? ''));
    if ($inheritContact === '') {
        $fromReminder = (int) ($details['reminder_id'] ?? 0);
        if ($fromReminder > 0) {
            $inheritContact = flow_booking_reminder_contact($store, $fromReminder);
        }
    }
    $now = flow_now();
    $testSubmission = !empty($details['is_test']) || !empty($details['test'])
        || (function_exists('flow_test_submission_marked') && flow_test_submission_marked($details));
    $postedCity = trim((string) ($details['city'] ?? $details['ort'] ?? ''));
    $postedPostal = trim((string) ($details['postal_code'] ?? $details['postal'] ?? ''));
    if (!function_exists('flow_kontakt_form_requested') && is_file(dirname(__DIR__) . '/kontakt_paste.php')) {
        require_once dirname(__DIR__) . '/kontakt_paste.php';
    }
    $manualForm = function_exists('flow_kontakt_form_requested') && flow_kontakt_form_requested($details);
    $details = flow_booking_details_from_input($details);
    $linkFields = [
        'name' => $customerName,
        'email' => (string) ($details['email'] ?? ''),
        'phone' => (string) ($details['phone'] ?? ''),
        'address' => (string) ($details['address'] ?? ''),
        'city' => $postedCity,
        'postal_code' => $postedPostal,
        'company' => $company,
        'contact_id' => $inheritContact,
    ];
    $writeBooking = function () use ($store, &$inheritContact, $manualForm, $linkFields, $customerName, $postedCity, $postedPostal, $details, $names, $company, $jobType, $starts, $ends, $now): array {
        // Bokningsformuläret skapar aldrig en kontakt: antingen en befintlig vald kontakt, eller ett möte utan kontakt (#1120).
        if (function_exists('flow_contacts_strict_prepare_link')) {
            $inheritContact = flow_contacts_strict_prepare_link('booking', $inheritContact, $linkFields + [
                'customer_name' => $customerName,
                'ort' => $postedCity,
                'postal' => $postedPostal,
            ]);
        }
        $storeName = $customerName;
        $storeEmail = $details['email'];
        $storePhone = $details['phone'];
        $storeAddress = $details['address'];
        if ($inheritContact !== '' && flow_booking_contacts_hold_copy()) {
            $customer = flow_booking_customer_for_contact($store, $inheritContact);
            $storeName = '';
            $storeEmail = null;
            $storePhone = null;
            $storeAddress = null;
        } else {
            $customer = flow_booking_customer_for_name($store, $customerName);
            $storeName = trim($customerName) === '' ? '' : (string) ($customer['name'] ?? $customerName);
        }

        return $store->insertBooking([
            'customer_id' => $customer['id'],
            'customer_name' => $storeName,
            'heading' => $inheritContact === '' ? trim($customerName) : '',
            'email' => $storeEmail,
            'phone' => $storePhone,
            'address' => $storeAddress,
            'notes' => $details['notes'],
            'contact_id' => $inheritContact !== '' ? $inheritContact : null,
            'assignees' => $names,
            'assignee' => flow_assignees_join($names),
            'company' => $company,
            'job_type' => flow_job_types_join(flow_parse_job_types($jobType)),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'status' => 'booked',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    };
    // Kontroll och insert under samma lås, så två samtidiga order inte båda tar tiden.
    $save = function () use ($store, $names, $starts, $ends, $blockOverlap, $manualForm, $writeBooking): array {
        if ($blockOverlap && flow_booking_assignee_overlap($store, $names, $starts, $ends) !== []) {
            throw new InvalidArgumentException('Samma person är redan bokad då. Välj en annan tid.');
        }
        if ($manualForm && $store instanceof FlowPdoStore && function_exists('flow_pdo_transaction')) {
            return flow_pdo_transaction($store->pdo(), $writeBooking);
        }
        return $writeBooking();
    };
    $row = $blockOverlap ? flow_file_lock(flow_data_dir() . '/locks/booking-overlap.lock', $save) : $save();
    // Bokningen är redan sparad. Ett fel i kopplingen får inte bubbla, annars ser
    // användaren ett fel och sparar om, och en dubblett skapas.
    if (function_exists('flow_contacts_sole_link_record') && flow_contacts_sole()) {
        try {
            // Testkrok: låter ett beteendetest kasta här. Inert i drift.
            if (isset($GLOBALS['_FLOW_BOOKING_LINK_HOOK']) && $GLOBALS['_FLOW_BOOKING_LINK_HOOK'] instanceof Closure) {
                $GLOBALS['_FLOW_BOOKING_LINK_HOOK']();
            }
            $linked = flow_contacts_sole_link_record($store, 'booking', $row, false);
            if (is_array($linked)) {
                $row = $linked;
            }
        } catch (Throwable $e) {
            error_log('booking contact link ' . $e::class);
        }
    }
    flow_calendar_log_append('booked', $row, $now, 'web');
    flow_remember_assignees($names);
    if (!$testSubmission) {
        flow_booking_ports()->webhook($store, 'booking.created', $row);
        try {
            flow_booking_ports()->syncCalendar($store, $row);
        } catch (Throwable $e) {
            flow_calendar_sync_outlook_log($e);
            $GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE'] = 'Outlook-synken misslyckades.';
        }
    }
    // $notifyCustomer skickar inte mejl. Bekräftelsen väntar i flow_sms_tick
    // tills bokningen varit orörd minst två timmar (updated_at). Flaggan
    // finns kvar så befintliga anrop (hook, ordrar) inte går sönder.
    unset($notifyCustomer);
    return $row;
}


function flow_update_booking(FlowStore $store, int $id, array $fields, bool $silent = false): array
{
    $row = $store->getBooking($id);
    if (!$row) {
        throw new InvalidArgumentException('Bokningen finns inte.');
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($row))) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if ($row['status'] === 'cancelled') {
        throw new InvalidArgumentException('Bokningen är avbokad.');
    }

    $company = flow_normalize_company($fields['company'] ?? null) ?? flow_booking_company($row);
    if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $customerName = array_key_exists('customer', $fields) ? trim((string) $fields['customer']) : ($row['customer_name'] ?? ($row['heading'] ?? ''));
    if (array_key_exists('assignees', $fields) || array_key_exists('assignee', $fields)) {
        $names = flow_require_installers(flow_parse_assignees(flow_assignees_from_input($fields), $company));
    } else {
        $names = flow_assignees_from_row($row);
    }
    $starts = array_key_exists('starts_at', $fields)
        ? flow_parse_datetime((string) $fields['starts_at'])
        : $row['starts_at'];
    $ends = $row['ends_at'];
    if (array_key_exists('ends_at', $fields)) {
        $parsedEnd = flow_parse_datetime((string) ($fields['ends_at'] ?? ''));
        if ($parsedEnd) {
            $ends = $parsedEnd;
        }
    }
    if (array_key_exists('job_types', $fields) || array_key_exists('job_type', $fields)) {
        $job = flow_job_types_join(flow_parse_job_types($fields['job_types'] ?? $fields['job_type'] ?? null));
    } else {
        $job = $row['job_type'];
    }

    $linkedContact = trim((string) ($row['contact_id'] ?? ''));
    if (!$starts) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    if (!$ends) {
        $ends = (new DateTimeImmutable($starts))->modify('+60 minutes')->format('Y-m-d H:i:s');
    }
    [$starts, $ends] = flow_booking_clamp_allday($starts, $ends);
    $timeTouched = array_key_exists('starts_at', $fields) || array_key_exists('ends_at', $fields);
    $staffTouched = array_key_exists('assignees', $fields) || array_key_exists('assignee', $fields)
        || array_key_exists('job_types', $fields) || array_key_exists('job_type', $fields);
    if (flow_booking_rules_apply((string) $company) && $staffTouched) {
        $postedNames = $names;
        $locked = flow_branch_lock_booking($company, $job, $names, $starts, $ends);
        if ($locked['starts'] !== $starts || $locked['ends'] !== $ends) {
            $timeTouched = true;
        }
        $names = flow_require_installers(flow_booking_with_posted_names($locked['names'], $postedNames, $fields));
        $starts = $locked['starts'];
        $ends = $locked['ends'];
    } elseif (flow_booking_rules_apply((string) $company) && $timeTouched) {
        $kind = flow_parse_job_types($job)[0] ?? '';
        $oldHit = flow_branch_span_hits_wednesday((string) $row['starts_at'], (string) ($row['ends_at'] ?? ''));
        $newHit = flow_branch_span_hits_wednesday($starts, $ends);
        if (!$oldHit && $newHit && (($kind !== '' && $kind === flow_booking_span_job()) || flow_branch_names_block_wednesday($names))) {
            if ($kind === flow_booking_span_job()) {
                $pair = flow_branch_sol_span_from($starts);
                $starts = $pair['starts_at'];
                $ends = $pair['ends_at'];
            } else {
                throw new InvalidArgumentException(flow_booking_rules_wednesday_message());
            }
        }
    }
    if ($timeTouched) {
        flow_booking_assert_schedule($starts, $ends);
    }
    if ($timeTouched || $staffTouched) {
        flow_booking_note_overlap($store, $names, $starts, $ends, $id);
    } else {
        unset($GLOBALS['_FLOW_BOOKING_OVERLAP_NOTE']);
    }
    unset($GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE']);

    $details = flow_booking_details_from_input($fields);
    $picked = function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_booking_pick')
        ? flow_contacts_sole_booking_pick($row)
        : null;
    $soleContact = is_array($picked) && is_array($picked['contact'] ?? null) ? $picked['contact'] : null;
    if (is_array($soleContact) && function_exists('flow_reminder_save_contact_customer')) {
        $patch = [];
        if (array_key_exists('customer', $fields) && trim((string) $fields['customer']) !== '') {
            $patch['name'] = trim((string) $fields['customer']);
        }
        if (array_key_exists('email', $fields)) {
            $patch['email'] = trim((string) ($details['email'] ?? ''));
        }
        if (array_key_exists('phone', $fields)) {
            $patch['phone'] = trim((string) ($details['phone'] ?? ''));
        }
        if (array_key_exists('address', $fields)) {
            $parsed = flow_address_parts((string) $fields['address']); // postnummer och ort i egna fält läses nedan
            $street = $parsed['street'] !== '' ? $parsed['street'] : trim((string) $fields['address']);
            if ($street !== '') {
                $patch['street'] = $street;
            }
            if ($parsed['city'] !== '') {
                $patch['city'] = $parsed['city'];
            }
            if ($parsed['postal'] !== '') {
                $patch['postal'] = $parsed['postal'];
            }
        }
        foreach (['postal_code' => 'postal', 'city' => 'city'] as $in => $out) {
            if (array_key_exists($in, $fields) && trim((string) $fields[$in]) !== '') {
                $patch[$out] = trim((string) $fields[$in]);
            }
        }
        if ($patch !== []) {
            flow_reminder_save_contact_customer((string) ($soleContact['id'] ?? ''), $patch);
        }
    }
    $storedName = trim((string) ($row['customer_name'] ?? ''));
    if ($linkedContact !== '' && ($storedName === '' || trim((string) $customerName) === '')) {
        $customer = flow_booking_customer_for_contact($store, $linkedContact);
    } else {
        $customer = flow_booking_customer_for_name($store, (string) $customerName);
    }
    $timeChanged = (string) $row['starts_at'] !== (string) $starts || (string) $row['ends_at'] !== (string) $ends;
    $prevStarts = (string) $row['starts_at'];
    $prevEnds = (string) ($row['ends_at'] ?? '');
    $saveFields = [
        'customer_id' => $customer['id'],
        'customer_name' => is_array($soleContact) ? ($row['customer_name'] ?? null) : (trim((string) $customerName) === '' ? '' : $customer['name']),
        'email' => is_array($soleContact) ? ($row['email'] ?? null) : (array_key_exists('email', $fields) ? $details['email'] : ($row['email'] ?? null)),
        'phone' => is_array($soleContact) ? ($row['phone'] ?? null) : (array_key_exists('phone', $fields) ? $details['phone'] : ($row['phone'] ?? null)),
        'address' => is_array($soleContact) ? ($row['address'] ?? null) : (array_key_exists('address', $fields) ? $details['address'] : ($row['address'] ?? null)),
        'notes' => array_key_exists('notes', $fields) ? $details['notes'] : ($row['notes'] ?? null),
        'assignees' => $names,
        'assignee' => flow_assignees_join($names),
        'company' => $company,
        'job_type' => $job,
        'starts_at' => $starts,
        'ends_at' => $ends,
        'updated_at' => flow_now(),
    ];
    if (is_array($picked) && !empty($picked['repoint'])) {
        $nextContact = trim((string) ($picked['id'] ?? ''));
        if ($nextContact !== '') {
            $saveFields['contact_id'] = $nextContact;
        }
    }
    if ($linkedContact === '' && !is_array($soleContact) && !isset($saveFields['contact_id']) && array_key_exists('customer', $fields)) {
        $saveFields['heading'] = trim((string) $customerName); // Ingen kontakt: rubriken bärs av bokningen själv (#1120).
    }
    $row = $store->saveBooking($id, $saveFields);
    if ($timeChanged) {
        flow_calendar_log_append('rescheduled', $row, null, 'web', [
            'prev_starts_at' => $prevStarts,
            'prev_ends_at' => $prevEnds,
        ]);
        if (!$silent) { // Dra och släpp (flow_booking_move): inget flyttmejl, ingen rad i booking_move_queue.
            flow_booking_ports()->queueMoveMail((int) $row['id'], (string) $row['starts_at'], $row);
        }
    }
    flow_booking_order_sync_time($row);
    flow_remember_assignees($names);
    flow_booking_ports()->webhook($store, 'booking.updated', $row);
    try {
        flow_booking_ports()->syncCalendar($store, $row);
    } catch (Throwable $e) {
        flow_calendar_sync_outlook_log($e);
        $GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE'] = 'Outlook-synken misslyckades.';
    }
    // Ingen kundbekräftelse vid ändring. updated_at flyttas, så sms-cronens
    // tvåtimmarsklocka startar om. Har bekräftelsemejlet redan gått skickas
    // det inte igen. Med BOOKING_MOVE_MAIL och ändrad tid skrivs bara en
    // väntande flyttpost. En vitlistad testbokning
    // (BOOKING_MOVE_MAIL_TEST_IDS) skrivs även när flaggan är av.
    // Samma sms-cron som skickar bekräftelserna tar
    // sluttiden. Sparningen skickar inget mejl.
    return $row;
}


/**
 * Flytta en bokning till ny tid med oförändrad längd (dra och släpp i kalendern).
 * Rör inga andra fält och köar inget flyttmejl. Krock är en varning, inte ett nej.
 *
 * @return array<string, mixed>
 */
function flow_booking_move(FlowStore $store, int $id, string $starts, string $ends): array
{
    $row = $store->getBooking($id);
    if (!$row) {
        throw new InvalidArgumentException('Bokningen finns inte.');
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($row))) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (($row['status'] ?? '') === 'cancelled') {
        throw new InvalidArgumentException('Bokningen är avbokad.');
    }
    $oldStart = (string) ($row['starts_at'] ?? '');
    $oldEnd = (string) ($row['ends_at'] ?? '');
    if ($oldEnd === '') {
        throw new InvalidArgumentException('Bokningen saknar sluttid och kan inte flyttas med dra och släpp.');
    }
    if (flow_booking_is_all_day($oldStart, $oldEnd)) {
        throw new InvalidArgumentException('Heldagsbokningar kan inte flyttas så.');
    }
    $newStart = flow_parse_datetime($starts);
    $newEnd = flow_parse_datetime($ends);
    if (!$newStart || !$newEnd) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    if (strtotime($newEnd) - strtotime($newStart) !== strtotime($oldEnd) - strtotime($oldStart)) {
        throw new InvalidArgumentException('Längden får inte ändras vid flytt.');
    }
    $saved = flow_update_booking($store, $id, ['starts_at' => $newStart, 'ends_at' => $newEnd], true);
    flow_booking_move_silence_pending($id, (string) ($saved['starts_at'] ?? $newStart)); // servern kan ha skrivit om tiden (Filial-regeln)
    return $saved;
}

/**
 * Tyst flytt: en flyttpost från en tidigare vanlig ändring får inte skickas med den nya tiden.
 * Köposten tas bort och move_pending nollställs (notified_starts_at behåller den aviserade tiden).
 */
function flow_booking_move_silence_pending(int $id, string $newStart = ''): void
{
    $prev = flow_sms_sent_store()[(string) $id] ?? null;
    $dirty = false;
    if (is_array($prev) && !empty($prev['move_pending'])) {
        if (trim((string) ($prev['notified_starts_at'] ?? '')) === '') {
            $prev['notified_starts_at'] = flow_booking_move_mail_notified_at($prev);
        }
        $prev['move_pending'] = false;
        $dirty = true;
    }
    // SMS-raden hör till en starttid (flow_sms_sent_row). Utan detta ser sms-cron den nya tiden som utan SMS och skickar igen.
    if (is_array($prev) && !empty($prev['sms']) && $newStart !== '' && (string) ($prev['starts_at'] ?? '') !== $newStart) {
        if (trim((string) ($prev['notified_starts_at'] ?? '')) === '') {
            $prev['notified_starts_at'] = flow_booking_move_mail_notified_at($prev); // notified_at läser annars starts_at
        }
        $prev['starts_at'] = $newStart;
        $dirty = true;
    }
    if ($dirty) {
        flow_sms_save_sent($id, $prev);
    }
    flow_booking_move_mail_queue_delete($id);
}


function flow_cancel_booking(FlowStore $store, int $id, ?string $logSource = 'web', ?array $meta = null): array
{
    $row = $store->getBooking($id);
    if (!$row) {
        throw new InvalidArgumentException('Bokningen finns inte.');
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($row))) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $alreadyCancelled = ($row['status'] ?? '') === 'cancelled';
    $row = $store->saveBooking($id, [
        'status' => 'cancelled',
        'updated_at' => flow_now(),
    ]);
    if (!$alreadyCancelled) {
        flow_calendar_log_append('cancelled', $row, null, $logSource, $meta);
    }
    flow_booking_ports()->queueMoveMail((int) $row['id'], (string) ($row['starts_at'] ?? ''), $row);
    flow_booking_order_clear_time($row);
    flow_booking_ports()->webhook($store, 'booking.cancelled', $row);
    try {
        flow_booking_ports()->syncCalendar($store, $row);
    } catch (Throwable $e) {
        flow_calendar_sync_outlook_log($e);
    }
    return $row;
}


function flow_booking_is_all_day(string $startsAt, string $endsAt): bool
{
    try {
        $start = new DateTimeImmutable($startsAt);
        $end = new DateTimeImmutable($endsAt);
    } catch (Exception) {
        return false;
    }
    return $start->format('H:i') === '00:00'
        && $end->format('H:i') === '00:00'
        && $end > $start;
}


function flow_booking_weekday_count(string $startsAt, string $endsAt): int
{
    try {
        $start = (new DateTimeImmutable($startsAt))->setTime(0, 0);
        $end = (new DateTimeImmutable($endsAt))->setTime(0, 0);
    } catch (Exception) {
        return 0;
    }
    $n = 0;
    for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
        if ((int) $day->format('N') <= 5) {
            $n++;
        }
    }
    return $n;
}


function flow_booking_add_weekdays(string $startsAt, int $days): string
{
    try {
        $cursor = (new DateTimeImmutable($startsAt))->setTime(0, 0);
    } catch (Exception) {
        $cursor = new DateTimeImmutable('today');
    }
    $days = max(1, min(10, $days));
    while ((int) $cursor->format('N') >= 6) {
        $cursor = $cursor->modify('+1 day');
    }
    $seen = 0;
    while ($seen < $days) {
        if ((int) $cursor->format('N') <= 5) {
            $seen++;
            if ($seen === $days) {
                return $cursor->modify('+1 day')->setTime(0, 0)->format('Y-m-d H:i:s');
            }
        }
        $cursor = $cursor->modify('+1 day');
    }
    return $cursor->setTime(0, 0)->format('Y-m-d H:i:s');
}


function flow_booking_clamp_allday(string $startsAt, string $endsAt): array
{
    if (!flow_booking_is_all_day($startsAt, $endsAt)) {
        return [$startsAt, $endsAt];
    }
    $n = flow_booking_weekday_count($startsAt, $endsAt);
    if ($n < 1) {
        $n = 1;
    }
    if ($n > 10) {
        $n = 10;
    }
    return [$startsAt, flow_booking_add_weekdays($startsAt, $n)];
}


function flow_booking_allday_placement(string $startsAt, string $endsAt, DateTimeImmutable $monday, int $cols = 5): ?array
{
    if (!flow_booking_is_all_day($startsAt, $endsAt)) {
        return null;
    }
    $tz = $monday->getTimezone();
    try {
        $start = (new DateTimeImmutable($startsAt, $tz))->setTime(0, 0);
        $end = (new DateTimeImmutable($endsAt, $tz))->setTime(0, 0);
    } catch (Exception) {
        return null;
    }
    $weekStart = $monday->setTime(0, 0);
    $weekEnd = $monday->modify('+' . $cols . ' days')->setTime(0, 0);
    if ($end <= $weekStart || $start >= $weekEnd) {
        return null;
    }
    if ($start < $weekStart) {
        $start = $weekStart;
    }
    if ($end > $weekEnd) {
        $end = $weekEnd;
    }
    $offset = (int) $weekStart->diff($start)->days;
    $span = (int) $start->diff($end)->days;
    if ($span < 1) {
        return null;
    }
    return ['col' => $offset + 2, 'span' => $span];
}


function flow_booking_grid_placement(string $startsAt, string $endsAt, DateTimeImmutable $day): ?array
{
    if (flow_booking_is_all_day($startsAt, $endsAt)) {
        return null;
    }
    $tz = $day->getTimezone();
    try {
        $start = new DateTimeImmutable($startsAt, $tz);
        $end = new DateTimeImmutable($endsAt, $tz);
    } catch (Exception) {
        return null;
    }
    $gridStart = $day->setTime(7, 0);
    $gridEnd = $day->setTime(17, 0);
    if ($end <= $gridStart || $start >= $gridEnd) {
        return null;
    }
    if ($start < $gridStart) {
        $start = $gridStart;
    }
    if ($end > $gridEnd) {
        $end = $gridEnd;
    }
    if ($end <= $start) {
        $end = $start->modify('+30 minutes');
    }
    $base = 7 * 60;
    $startMin = ((int) $start->format('H') * 60) + (int) $start->format('i') - $base;
    $endMin = ((int) $end->format('H') * 60) + (int) $end->format('i') - $base;
    $row = (int) floor($startMin / 30) + 1;
    $span = max(1, (int) ceil($endMin / 30) - (int) floor($startMin / 30));
    $last = 20;
    if ($row > $last) {
        return null;
    }
    if ($row + $span - 1 > $last) {
        $span = $last - $row + 1;
    }
    return ['row' => $row, 'span' => $span];
}


function flow_calendar_pack_lanes(array $items): array
{
    $clean = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = (string) ($item['key'] ?? '');
        $start = (int) ($item['start'] ?? 0);
        $end = (int) ($item['end'] ?? 0);
        if ($key === '' || $end <= $start) {
            continue;
        }
        $clean[] = ['key' => $key, 'start' => $start, 'end' => $end];
    }
    if ($clean === []) {
        return [];
    }
    usort($clean, static function (array $a, array $b): int {
        if ($a['start'] !== $b['start']) {
            return $a['start'] <=> $b['start'];
        }
        return ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']);
    });

    $used = [];
    foreach ($clean as $i => $item) {
        $lane = 0;
        while (true) {
            $hit = false;
            foreach ($used[$lane] ?? [] as $range) {
                if ($item['start'] < $range[1] && $range[0] < $item['end']) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                break;
            }
            $lane++;
        }
        $used[$lane][] = [$item['start'], $item['end']];
        $clean[$i]['lane'] = $lane;
    }

    $n = count($clean);
    $parent = range(0, $n - 1);
    $find = static function (int $i) use (&$parent, &$find): int {
        if ($parent[$i] !== $i) {
            $parent[$i] = $find($parent[$i]);
        }
        return $parent[$i];
    };
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if ($clean[$i]['start'] < $clean[$j]['end'] && $clean[$j]['start'] < $clean[$i]['end']) {
                $a = $find($i);
                $b = $find($j);
                if ($a !== $b) {
                    $parent[$b] = $a;
                }
            }
        }
    }
    $clusterLanes = [];
    $clusterSize = [];
    for ($i = 0; $i < $n; $i++) {
        $root = $find($i);
        $clusterLanes[$root] = max($clusterLanes[$root] ?? 0, (int) $clean[$i]['lane'] + 1);
        $clusterSize[$root] = ($clusterSize[$root] ?? 0) + 1;
    }
    $out = [];
    foreach ($clean as $i => $item) {
        $root = $find($i);
        $out[$item['key']] = [
            'key' => $item['key'],
            'start' => $item['start'],
            'end' => $item['end'],
            'lane' => (int) $item['lane'],
            'lanes' => max(1, (int) ($clusterLanes[$root] ?? 1)),
            'overlap' => ($clusterSize[$root] ?? 1) > 1,
        ];
    }
    return $out;
}


/**
 * Kontorets bokningar i intervallet. $withSeries lägger till förekomster av återkommande bokningar (räknas fram i minnet,
 * finns aldrig i bookings). Outlook-matchningen ska ha false.
 */
function flow_calendar_office_bookings(FlowStore $store, DateTimeImmutable $from, DateTimeImmutable $to, bool $withSeries = true): array
{
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $to->format('Y-m-d H:i:s');
    $company = flow_selected_company();
    $memoKey = flow_calendar_memo_key('office', $company . '|' . $fromSql . '|' . $toSql . ($withSeries ? '' : '|noseries'));
    if ($memoKey !== '' && isset($GLOBALS['_FLOW_CAL_MEMO'][$memoKey]) && is_array($GLOBALS['_FLOW_CAL_MEMO'][$memoKey])) {
        return $GLOBALS['_FLOW_CAL_MEMO'][$memoKey];
    }
    flow_calendar_read_tally('office');
    if ($store instanceof FlowPdoStore && function_exists('flow_booking_query_mode') && !empty(flow_booking_query_mode($store->pdo())['company'])) {
        $rows = $store->bookingsBetween($fromSql, $toSql, $company);
    } else {
        $rows = flow_bookings_between($store, $fromSql, $toSql);
    }
    if ($withSeries) {
        $series = flow_series_rows_for_window($store, $from, $to);
        if ($series !== []) {
            $rows = array_merge($rows, $series);
            usort($rows, static fn(array $a, array $b): int => strcmp((string) $a['starts_at'], (string) $b['starts_at']) ?: ((int) $a['id'] <=> (int) $b['id']));
        }
    }
    $rows = flow_filter_bookings_for_company($rows, $company);
    if ($memoKey !== '') {
        if (!isset($GLOBALS['_FLOW_CAL_MEMO']) || !is_array($GLOBALS['_FLOW_CAL_MEMO'])) {
            $GLOBALS['_FLOW_CAL_MEMO'] = [];
        }
        $GLOBALS['_FLOW_CAL_MEMO'][$memoKey] = $rows;
    }

    return $rows;
}


/**
 * Kontorets bokningar en gång. Who/job filtreras i PHP på samma lista.
 *
 * @return array{rows:list<array<string,mixed>>,office:list<array<string,mixed>>}
 */
function flow_calendar_loaded_bookings(FlowStore $store, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $flowReadStarted = microtime(true);
    $office = flow_calendar_office_bookings($store, $from, $to);
    if (function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('bookings_read', microtime(true) - $flowReadStarted);
    }

    $rows = flow_filter_bookings($office, flow_booking_who_filter(), flow_booking_job_filter());
    // Restiden (src/calendar/smart.php) räknas ur alla bokningar: med filter saknas annars mellanliggande bokningar.
    $GLOBALS['_FLOW_CAL_TRAVEL'] = [];
    $GLOBALS['_FLOW_CAL_TRAVEL_ROWS'] = flow_copy_core() ? $office : null;

    return ['office' => $office, 'rows' => $rows];
}


function flow_calendar_filtered_bookings(FlowStore $store, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $rows = flow_calendar_office_bookings($store, $from, $to);
    return flow_filter_bookings($rows, flow_booking_who_filter(), flow_booking_job_filter());
}

