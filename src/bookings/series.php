<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/series_repository.php';

/**
 * Återkommande bokningar (kö punkt 8). En serie är en regel i booking_series (plus undantag per gång). Det skapas
 * aldrig rader i bookings: förekomsterna räknas fram i minnet för det intervall kalendern ritar. Därför kan inget som
 * läser bookings (SMS-tick, flyttkö, bekräftelser, Outlook-synk, webhook) se en förekomst, och den här filen anropar
 * aldrig något som skickar utåt (källtest: tests/bokning_serie_inga_utskick_test.php).
 *
 * Datum är Y-m-d, tider H:i i Europe/Stockholm. Veckodagar är ISO 1 (måndag) till 7 (söndag).
 */

const FLOW_SERIES_ID_BASE = 1000000000000;
const FLOW_SERIES_MAX_COUNT = 366;
const FLOW_SERIES_MAX_STEPS = 5000;
const FLOW_SERIES_MAX_YEARS = 5;

/** Formuläret ber om en serie (rep_freq satt och inte «none»). Testinlämning (is_test) blir en vanlig bokning. @param array<string, mixed> $posted */
function flow_series_wants(array $posted): bool
{
    return in_array((string) ($posted['rep_freq'] ?? ''), ['day', 'week', 'biweek', 'month'], true)
        && empty($posted['is_test']) && empty($posted['test']);
}

/** Syntetiskt, positivt id för en förekomst. Servern litar aldrig på det: åtgärder tar series_id + occ_date. */
function flow_series_synthetic_id(int $seriesId, int $no): int
{
    return FLOW_SERIES_ID_BASE + $seriesId * 100000 + $no;
}

function flow_series_is_synthetic_id(int $id): bool
{
    return $id >= FLOW_SERIES_ID_BASE;
}

/** @return array<int, array{0:string,1:string}> ISO-dag => [lång, kort] */
function flow_series_weekday_names(): array
{
    return [1 => ['måndag', 'mån'], 2 => ['tisdag', 'tis'], 3 => ['onsdag', 'ons'], 4 => ['torsdag', 'tors'], 5 => ['fredag', 'fre'], 6 => ['lördag', 'lör'], 7 => ['söndag', 'sön']];
}

function flow_series_date(string $ymd): DateTimeImmutable
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
    if (!$dt || $dt->format('Y-m-d') !== substr($ymd, 0, 10)) {
        throw new InvalidArgumentException('Ogiltigt datum.');
    }

    return $dt;
}

/** @return list<int> sorterade, unika ISO-dagar */
function flow_series_parse_days(mixed $raw): array
{
    if (is_string($raw)) {
        $raw = preg_split('/[\s,]+/', $raw) ?: [];
    }
    $days = [];
    foreach (is_array($raw) ? $raw : [] as $d) {
        $n = (int) $d;
        if ($n >= 1 && $n <= 7) {
            $days[$n] = $n;
        }
    }
    ksort($days);

    return array_values($days);
}

/** Första dag på eller efter $start som träffar regeln (vecka: en vald veckodag i en aktiv vecka räknat från startveckan). */
function flow_series_first_date(string $freq, int $interval, array $days, DateTimeImmutable $start): DateTimeImmutable
{
    if ($freq !== 'week') {
        return $start;
    }
    $mon = $start->modify('-' . ((int) $start->format('N') - 1) . ' days');
    for ($i = 0; $i < 7 * 2 * $interval + 7; $i++) {
        $d = $start->modify('+' . $i . ' days');
        $weeks = intdiv((int) $mon->diff($d->modify('-' . ((int) $d->format('N') - 1) . ' days'))->format('%a'), 7);
        if (in_array((int) $d->format('N'), $days, true) && $weeks % $interval === 0) {
            return $d;
        }
    }

    return $start;
}

/**
 * Regeln ur formuläret: rep_freq (day|week|biweek|month), rep_days[], rep_end (never|count|until), rep_count, rep_until.
 * Kastar InvalidArgumentException med svensk text. $startsAt/$endsAt är första tillfällets tider (Y-m-d H:i:s).
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed> kolumner för booking_series (freq, interval_n, weekdays, anchor_date, start_time, end_time, end_kind, end_count, until_date)
 */
function flow_series_rule_from_input(array $in, string $startsAt, string $endsAt): array
{
    $form = (string) ($in['rep_freq'] ?? '');
    if (!in_array($form, ['day', 'week', 'biweek', 'month'], true)) {
        throw new InvalidArgumentException('Välj hur ofta det upprepas.');
    }
    if (flow_booking_is_all_day($startsAt, $endsAt)) {
        throw new InvalidArgumentException('Heldagsbokningar kan inte upprepas.');
    }
    $start = new DateTimeImmutable($startsAt);
    $end = new DateTimeImmutable($endsAt);
    if ($start->format('Y-m-d') !== $end->format('Y-m-d')) {
        throw new InvalidArgumentException('Bokningar över flera dygn kan inte upprepas.');
    }
    $freq = $form === 'biweek' ? 'week' : $form;
    $interval = $form === 'biweek' ? 2 : 1;
    $days = [];
    if ($freq === 'week') {
        $days = flow_series_parse_days($in['rep_days'] ?? []);
        if ($days === []) {
            throw new InvalidArgumentException('Välj minst en veckodag.');
        }
    }
    $anchor = flow_series_first_date($freq, $interval, $days, $start->setTime(0, 0));
    $endKind = (string) ($in['rep_end'] ?? 'never');
    $endCount = null;
    $until = null;
    if ($endKind === 'count') {
        $endCount = (int) ($in['rep_count'] ?? 0);
        if ($endCount < 2 || $endCount > FLOW_SERIES_MAX_COUNT) {
            throw new InvalidArgumentException('Antal gånger måste vara mellan 2 och ' . FLOW_SERIES_MAX_COUNT . '.');
        }
    } elseif ($endKind === 'until') {
        try {
            $untilDt = flow_series_date((string) ($in['rep_until'] ?? ''));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Välj ett slutdatum.');
        }
        if ($untilDt < $anchor) {
            throw new InvalidArgumentException('Slutdatum måste vara efter första gången.');
        }
        if ($untilDt > $start->modify('+' . FLOW_SERIES_MAX_YEARS . ' years')) {
            throw new InvalidArgumentException('Slutdatum får ligga högst ' . FLOW_SERIES_MAX_YEARS . ' år fram.');
        }
        $until = $untilDt->format('Y-m-d');
    } else {
        $endKind = 'never';
    }

    $rule = [
        'freq' => $freq,
        'interval_n' => $interval,
        'weekdays' => implode(',', $days),
        'anchor_date' => $anchor->format('Y-m-d'),
        'start_time' => $start->format('H:i'),
        'end_time' => $end->format('H:i'),
        'end_kind' => $endKind,
        'end_count' => $endCount,
        'until_date' => $until,
    ];
    if ($endKind === 'count') {
        // Sista gången lagras också för «antal gånger»: annars ser alla avslutade serier ut som aktiva för alltid (activeInWindow).
        $rule['until_date'] = flow_series_last_date($rule);
    }

    return $rule;
}

/**
 * Datum (och löpnummer i den här serieraden) som regeln ger i [$fromDate, $toDate]. Räknar från ankaret för att få rätt
 * löpnummer och stoppar vid slut, fönstrets slut eller FLOW_SERIES_MAX_STEPS. En serie utan slut är bara en regel.
 *
 * @param array<string, mixed> $s
 * @return list<array{0:string,1:int}> [datum, n] (n räknas från 1)
 */
function flow_series_dates(array $s, string $fromDate, string $toDate): array
{
    try {
        $anchor = flow_series_date((string) ($s['anchor_date'] ?? ''));
    } catch (InvalidArgumentException) {
        return [];
    }
    $interval = max(1, (int) ($s['interval_n'] ?? 1));
    $max = ($s['end_kind'] ?? '') === 'count' ? max(0, (int) ($s['end_count'] ?? 0)) : PHP_INT_MAX;
    $hardTo = $toDate;
    if (($s['end_kind'] ?? '') === 'until' && trim((string) ($s['until_date'] ?? '')) !== '' && (string) $s['until_date'] < $hardTo) {
        $hardTo = substr((string) $s['until_date'], 0, 10);
    }
    $anchorStr = $anchor->format('Y-m-d');
    $out = [];
    $freq = (string) ($s['freq'] ?? 'week');
    if ($freq === 'day') {
        $k = $fromDate > $anchorStr ? (int) $anchor->diff(flow_series_date($fromDate))->format('%a') : 0;
        for ($steps = 0; $steps < FLOW_SERIES_MAX_STEPS; $steps++, $k++) {
            if ($k + 1 > $max) {
                break;
            }
            $ds = $anchor->modify('+' . $k . ' days')->format('Y-m-d');
            if ($ds > $hardTo) {
                break;
            }
            $out[] = [$ds, $k + 1];
        }

        return $out;
    }
    $n = 0;
    if ($freq === 'week') {
        $days = flow_series_parse_days($s['weekdays'] ?? '');
        if ($days === []) {
            $days = [(int) $anchor->format('N')];
        }
        $mon0 = $anchor->modify('-' . ((int) $anchor->format('N') - 1) . ' days');
        for ($w = 0, $steps = 0; $steps < FLOW_SERIES_MAX_STEPS; $w += $interval, $steps++) {
            $weekStart = $mon0->modify('+' . ($w * 7) . ' days');
            if ($weekStart->format('Y-m-d') > $hardTo) {
                break;
            }
            foreach ($days as $wd) {
                $ds = $weekStart->modify('+' . ($wd - 1) . ' days')->format('Y-m-d');
                if ($ds < $anchorStr) {
                    continue;
                }
                if (++$n > $max || $ds > $hardTo) {
                    break 2;
                }
                if ($ds >= $fromDate) {
                    $out[] = [$ds, $n];
                }
            }
        }

        return $out;
    }
    if ($freq === 'month') {
        $ay = (int) $anchor->format('Y');
        $am = (int) $anchor->format('n') - 1;
        $ad = (int) $anchor->format('j');
        for ($m = 0; $m < FLOW_SERIES_MAX_STEPS; $m++) {
            $idx = $am + $m * $interval;
            $y = $ay + intdiv($idx, 12);
            $mo = $idx % 12 + 1;
            $dim = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mo)))->format('t');
            $ds = sprintf('%04d-%02d-%02d', $y, $mo, min($ad, $dim));
            if (++$n > $max || $ds > $hardTo) {
                break;
            }
            if ($ds >= $fromDate) {
                $out[] = [$ds, $n];
            }
        }
    }

    return $out;
}

/** Sista gången (Y-m-d) eller null för en serie utan slut. */
function flow_series_last_date(array $s): ?string
{
    if (($s['end_kind'] ?? '') === 'never') {
        return null;
    }
    $far = flow_series_date((string) $s['anchor_date'])->modify('+40 years')->format('Y-m-d');
    $all = flow_series_dates($s, (string) $s['anchor_date'], $far);

    return $all === [] ? null : $all[count($all) - 1][0];
}

/** «14:e», «1:a», «22:a». */
function flow_series_ordinal(int $n): string
{
    return $n . (in_array($n % 100, [11, 12, 13], true) || !in_array($n % 10, [1, 2], true) ? ':e' : ':a');
}

/** «Varje vecka på måndag och onsdag» (kort: «mån och ons»). */
function flow_series_freq_text(array $s, bool $short = false): string
{
    $names = flow_series_weekday_names();
    $idx = $short ? 1 : 0;
    $freq = (string) ($s['freq'] ?? 'week');
    if ($freq === 'day') {
        return 'Varje dag';
    }
    if ($freq === 'month') {
        return 'Varje månad den ' . flow_series_ordinal((int) substr((string) $s['anchor_date'], 8, 2));
    }
    $days = flow_series_parse_days($s['weekdays'] ?? '');
    if ($days === []) {
        $days = [(int) flow_series_date((string) $s['anchor_date'])->format('N')];
    }
    $list = array_map(static fn(int $d): string => $names[$d][$idx], $days);
    $last = array_pop($list);
    $who = $list === [] ? $last : implode(', ', $list) . ' och ' . $last;

    return ((int) ($s['interval_n'] ?? 1) === 2 ? 'Varannan vecka' : 'Varje vecka') . ' på ' . $who;
}

/** «Varje vecka på måndag och onsdag · 10 gånger, till ons 13 jan 2027». */
function flow_series_summary(array $s): string
{
    $text = flow_series_freq_text($s);
    $kind = (string) ($s['end_kind'] ?? 'never');
    $last = flow_series_last_date($s);
    if ($kind === 'count') {
        $text .= ' · ' . ((int) ($s['seq_offset'] ?? 0) + (int) ($s['end_count'] ?? 0)) . ' gånger';
        if ($last !== null) {
            $text .= ', till ' . flow_calendar_sv_date($last, true);
        }
    } elseif ($kind === 'until' && $last !== null) {
        $text .= ' · till ' . flow_calendar_sv_date($last, true);
    } else {
        $text .= ' · utan slut';
    }

    return $text;
}

/** Värdena arket förifylls med (rep_*-fälten i formuläret). @return array<string, string> */
function flow_series_form_values(array $s): array
{
    $form = (string) ($s['freq'] ?? 'week') === 'week' && (int) ($s['interval_n'] ?? 1) === 2 ? 'biweek' : (string) ($s['freq'] ?? 'week');
    $end = (string) ($s['end_kind'] ?? 'never');

    return [
        'freq' => $form,
        'days' => implode(',', flow_series_parse_days($s['weekdays'] ?? '')),
        'end' => $end,
        // Bara värdet som hör till slutet: kvarliggande end_count/until_date efter delning ska inte se ut som en regeländring.
        'count' => $end === 'count' ? (string) (int) ($s['end_count'] ?? 0) : '0',
        'until' => $end === 'until' ? substr((string) ($s['until_date'] ?? ''), 0, 10) : '',
    ];
}

/** De postade rep_*-fälten på samma form som flow_series_form_values (för jämförelse: oförändrad regel valideras inte om). @param array<string, mixed> $in @return array<string, string> */
function flow_series_posted_form_values(array $in): array
{
    $freq = (string) ($in['rep_freq'] ?? '');
    $end = (string) ($in['rep_end'] ?? 'never');
    $end = in_array($end, ['count', 'until'], true) ? $end : 'never';

    return [
        'freq' => $freq,
        'days' => in_array($freq, ['week', 'biweek'], true) ? implode(',', flow_series_parse_days($in['rep_days'] ?? [])) : '',
        'end' => $end,
        'count' => $end === 'count' ? (string) (int) ($in['rep_count'] ?? 0) : '0',
        'until' => $end === 'until' ? substr(trim((string) ($in['rep_until'] ?? '')), 0, 10) : '',
    ];
}

/** Det som är lika för alla gånger i en serie: sammanfattning, kortform och rep_*-värden. Räknas en gång per serie. @return array<string, mixed> */
function flow_series_meta(array $s): array
{
    return ['form' => flow_series_form_values($s), 'text' => flow_series_summary($s), 'short' => flow_series_freq_text($s, true)];
}

/**
 * En förekomst som bokningsrad (samma nycklar som bookings-rader) plus series_*-nycklar.
 *
 * @param array<string, mixed> $s serieraden
 * @param array<string, mixed>|null $exc undantag för gången (kind changed)
 * @return array<string, mixed>
 */
function flow_series_row(array $s, ?array $exc, string $occDate, int $n, ?array $meta = null): array
{
    $meta ??= flow_series_meta($s);
    $pick = static function (string $col) use ($s, $exc): mixed {
        return $exc !== null && $exc[$col] !== null ? $exc[$col] : ($s[$col] ?? null);
    };
    $starts = $exc !== null && trim((string) ($exc['starts_at'] ?? '')) !== '' ? (string) $exc['starts_at'] : $occDate . ' ' . $s['start_time'] . ':00';
    $ends = $exc !== null && trim((string) ($exc['ends_at'] ?? '')) !== '' ? (string) $exc['ends_at'] : $occDate . ' ' . $s['end_time'] . ':00';
    $no = (int) ($s['seq_offset'] ?? 0) + $n;
    $row = flow_hydrate_booking([
        'id' => flow_series_synthetic_id((int) $s['id'], $no),
        'customer_id' => (int) ($s['customer_id'] ?? 0),
        'customer_name' => (string) $pick('customer_name'),
        'heading' => $s['heading'] ?? null,
        'email' => $pick('email'),
        'phone' => $pick('phone'),
        'address' => $pick('address'),
        'notes' => $pick('notes'),
        'assignees' => $pick('assignees'),
        'assignee' => (string) $pick('assignee'),
        'company' => $s['company'] ?? null,
        'job_type' => $pick('job_type'),
        'starts_at' => $starts,
        'ends_at' => $ends,
        'status' => 'booked',
        'contact_id' => $pick('contact_id'),
        'created_at' => (string) ($s['created_at'] ?? ''),
        'updated_at' => (string) ($exc['updated_at'] ?? $s['updated_at'] ?? ''),
    ]);
    $form = $meta['form'];

    return $row + [
        'series_id' => (int) $s['id'],
        'series_occ' => $occDate,
        'series_no' => $no,
        'series_total' => ($s['end_kind'] ?? '') === 'count' ? (int) ($s['seq_offset'] ?? 0) + (int) $s['end_count'] : null,
        'series_text' => $meta['text'],
        'series_short' => $meta['short'],
        'rep_freq' => $form['freq'],
        'rep_days' => $form['days'],
        'rep_end' => $form['end'],
        'rep_count' => $form['count'],
        'rep_until' => $form['until'],
    ];
}

/** Nästa gång efter $occ som inte är avbokad, «mån 21 dec 10:00–11:00», till frågan vid avbokning. Tom när det inte finns någon. */
function flow_series_next_label(array $s, array $exceptions, string $occ): string
{
    $from = flow_series_date($occ)->modify('+1 day')->format('Y-m-d');
    foreach (flow_series_dates($s, $from, flow_series_date($occ)->modify('+62 days')->format('Y-m-d')) as [$ds]) {
        $e = $exceptions[$ds] ?? null;
        if ($e !== null && ($e['kind'] ?? '') === 'cancelled') {
            continue;
        }

        return flow_series_label($s, $e, $ds);
    }

    return '';
}

/** «mån 21 dec 10:00–11:00» för en gång. */
function flow_series_label(array $s, ?array $e, string $ds): string
{
    $st = $e !== null && trim((string) ($e['starts_at'] ?? '')) !== '' ? substr((string) $e['starts_at'], 11, 5) : (string) $s['start_time'];
    $en = $e !== null && trim((string) ($e['ends_at'] ?? '')) !== '' ? substr((string) $e['ends_at'], 11, 5) : (string) $s['end_time'];

    return flow_calendar_sv_date($ds, true) . ' ' . $st . '–' . $en;
}

/**
 * Förekomsterna av en serie som överlappar [$from, $to). Avbokade gånger utelämnas, ändrade gånger ritas på sin egen tid.
 * Undantag vars datum regeln inte genererar ignoreras.
 *
 * @param array<string, mixed> $s
 * @param array<string, array<string, mixed>> $exceptions occ_date => rad
 * @return list<array<string, mixed>>
 */
function flow_series_occurrences(array $s, array $exceptions, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    if (($s['status'] ?? 'active') !== 'active') {
        return [];
    }
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $to->format('Y-m-d H:i:s');
    // En gång kan ha flyttats in i fönstret från en annan dag: räkna 31 dagar åt vardera håll och filtrera på tiden efter överskrivning.
    $dates = flow_series_dates($s, $from->modify('-31 days')->format('Y-m-d'), $to->modify('+31 days')->format('Y-m-d'));
    $rows = [];
    $meta = flow_series_meta($s);
    foreach ($dates as $i => [$ds, $n]) {
        $exc = $exceptions[$ds] ?? null;
        if ($exc !== null && ($exc['kind'] ?? '') === 'cancelled') {
            continue;
        }
        $row = flow_series_row($s, $exc, $ds, $n, $meta);
        if ((string) $row['starts_at'] < $toSql && (string) $row['ends_at'] > $fromSql) {
            // Nästa gång ur den redan räknade listan; bara när listan tar slut räknas det om från regeln.
            $next = null;
            for ($j = $i + 1; $j < count($dates); $j++) {
                $e = $exceptions[$dates[$j][0]] ?? null;
                if ($e === null || ($e['kind'] ?? '') !== 'cancelled') {
                    $next = flow_series_label($s, $e, $dates[$j][0]);
                    break;
                }
            }
            $row['series_next'] = $next ?? flow_series_next_label($s, $exceptions, $ds);
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * Förekomster för kalenderns intervall, alla aktiva serier hos aktuell kund. Tabell saknas eller store utan SQL: tom lista.
 *
 * @return list<array<string, mixed>>
 */
function flow_series_rows_for_window(FlowStore $store, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    if (!$store instanceof FlowPdoStore) {
        return [];
    }
    $repo = flow_booking_series_repo($store->pdo());
    $lo = $from->modify('-31 days')->format('Y-m-d');
    $hi = $to->modify('+31 days')->format('Y-m-d');
    $series = $repo->activeInWindow($lo, $hi);
    if ($series === []) {
        return [];
    }
    $exc = $repo->exceptionsFor(array_map(static fn(array $s): int => (int) $s['id'], $series), $lo, $hi);
    $rows = [];
    foreach ($series as $s) {
        array_push($rows, ...flow_series_occurrences($s, $exc[(int) $s['id']] ?? [], $from, $to));
    }

    return $rows;
}

// ---------------------------------------------------------------------------------------------------------------
// Skriv-åtgärder. Ingen utskicksväg: inga portar, inga mejl, inga SMS, ingen webhook, ingen Outlook-synk.
// ---------------------------------------------------------------------------------------------------------------

function flow_series_repo_for(FlowStore $store): FlowBookingSeriesRepository
{
    if (!$store instanceof FlowPdoStore) {
        throw new InvalidArgumentException('Återkommande bokningar kräver databasen.');
    }

    return flow_booking_series_repo($store->pdo());
}

/** Serien för aktuell kund eller «Serien finns inte.». Annat bolag än det man får använda: «Inte behörig.». */
function flow_series_load(FlowStore $store, int $seriesId, bool $allowCancelled = false): array
{
    $s = flow_series_repo_for($store)->find($seriesId);
    if ($s === null) {
        throw new InvalidArgumentException('Serien finns inte.');
    }
    $company = flow_booking_company(['company' => $s['company'] ?? null, 'starts_at' => $s['anchor_date'] . ' 00:00:00']);
    if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if (!$allowCancelled && ($s['status'] ?? '') === 'cancelled') {
        throw new InvalidArgumentException('Serien är avbokad.');
    }

    return $s;
}

function flow_series_scope(mixed $raw): string
{
    $scope = is_string($raw) ? $raw : '';
    if (!in_array($scope, ['this', 'following', 'all'], true)) {
        throw new InvalidArgumentException('Välj vilka gånger det gäller.');
    }

    return $scope;
}

/** Datumet måste vara en gång som regeln ger (och inte avbokad), annars «Den gången finns inte i serien.». */
function flow_series_assert_occurrence(FlowStore $store, array $s, string $occ): array
{
    try {
        $hit = flow_series_dates($s, flow_series_date($occ)->format('Y-m-d'), $occ);
    } catch (InvalidArgumentException) {
        $hit = [];
    }
    if ($hit === []) {
        throw new InvalidArgumentException('Den gången finns inte i serien.');
    }
    $exc = flow_series_repo_for($store)->exception((int) $s['id'], $occ);
    if ($exc !== null && ($exc['kind'] ?? '') === 'cancelled') {
        throw new InvalidArgumentException('Den gången är avbokad.');
    }

    return ['n' => $hit[0][1], 'exc' => $exc];
}

/** Antal gånger före $occ i den här serieraden. */
function flow_series_count_before(array $s, string $occ): int
{
    $before = flow_series_date($occ)->modify('-1 day')->format('Y-m-d');
    if ($before < (string) $s['anchor_date']) {
        return 0;
    }

    return count(flow_series_dates($s, (string) $s['anchor_date'], $before));
}

function flow_series_in_tx(FlowStore $store, callable $fn): mixed
{
    $pdo = flow_series_repo_for($store)->pdo();

    return function_exists('flow_pdo_transaction') ? flow_pdo_transaction($pdo, $fn) : $fn();
}

/**
 * Skapa en serie. $posted är formuläret: customer, assignees, starts_at, ends_at, job_type(s), email, phone, address, notes,
 * company, contact_id och rep_*. Skriver bara booking_series. Returnerar första förekomsten.
 *
 * @param array<string, mixed> $posted
 * @return array<string, mixed>
 */
function flow_series_create(FlowStore $store, array $posted): array
{
    $repo = flow_series_repo_for($store);
    $explicitCompany = flow_normalize_company($posted['company'] ?? null);
    $names = flow_assignees_from_input($posted);
    $unscoped = flow_parse_assignees($names);
    $company = $explicitCompany ?? flow_infer_company_from_names($unscoped) ?? flow_selected_company();
    if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $names = flow_require_installers(flow_parse_assignees($names, $company));
    $starts = flow_parse_datetime((string) ($posted['starts_at'] ?? ''));
    if (!$starts) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    $ends = flow_parse_datetime((string) ($posted['ends_at'] ?? ''));
    if (!$ends) {
        $ends = (new DateTimeImmutable($starts))->modify('+60 minutes')->format('Y-m-d H:i:s');
    }
    if (flow_booking_is_all_day($starts, $ends)) {
        throw new InvalidArgumentException('Heldagsbokningar kan inte upprepas.');
    }
    $jobType = $posted['job_types'] ?? ($posted['job_type'] ?? null);
    $locked = flow_branch_lock_booking($company, $jobType, $names, $starts, $ends);
    $names = flow_require_installers(flow_booking_with_posted_names($locked['names'], $names, $posted + ['keep_posted_assignees' => '1']));
    $starts = $locked['starts'];
    $ends = $locked['ends'];
    flow_booking_assert_schedule($starts, $ends);
    $rule = flow_series_rule_from_input($posted, $starts, $ends);
    flow_booking_note_overlap($store, $names, $rule['anchor_date'] . ' ' . $rule['start_time'] . ':00', $rule['anchor_date'] . ' ' . $rule['end_time'] . ':00', 0);
    $details = flow_booking_details_from_input($posted);
    $customerName = (string) ($posted['customer'] ?? '');
    $contactId = trim((string) ($posted['contact_id'] ?? ''));
    if (function_exists('flow_contacts_strict_prepare_link')) {
        $contactId = flow_contacts_strict_prepare_link('booking', $contactId, ['name' => $customerName, 'customer_name' => $customerName, 'company' => $company] + $details);
    }
    $storeName = $customerName;
    $copy = $details;
    if ($contactId !== '' && flow_booking_contacts_hold_copy()) {
        $customer = flow_booking_customer_for_contact($store, $contactId);
        $storeName = '';
        $copy = ['email' => null, 'phone' => null, 'address' => null] + $details;
    } else {
        $customer = flow_booking_customer_for_name($store, $customerName);
        $storeName = trim($customerName) === '' ? '' : (string) ($customer['name'] ?? $customerName);
    }
    $now = flow_now();
    $by = function_exists('flow_auth_user_email') ? (string) (flow_auth_user_email() ?? '') : '';
    $data = $rule + [
        'status' => 'active',
        'seq_offset' => 0,
        'customer_id' => (int) ($customer['id'] ?? 0),
        'contact_id' => $contactId !== '' ? $contactId : null,
        'customer_name' => $storeName,
        'heading' => $contactId === '' ? trim($customerName) : null,
        'email' => $copy['email'],
        'phone' => $copy['phone'],
        'address' => $copy['address'],
        'notes' => $details['notes'],
        'assignee' => flow_assignees_join($names),
        'assignees' => implode(', ', $names),
        'company' => $company,
        'job_type' => flow_job_types_join(flow_parse_job_types($jobType)),
        'created_by' => $by !== '' ? mb_substr($by, 0, 191) : null,
        'created_at' => $now,
        'updated_at' => $now,
    ];
    $repo->ensure();
    $id = flow_series_in_tx($store, static fn(): int => $repo->insertSeries($data));
    flow_remember_assignees($names);
    $series = $repo->find($id);
    $rows = $series === null ? [] : flow_series_occurrences($series, [], new DateTimeImmutable($rule['anchor_date'] . ' 00:00:00'), new DateTimeImmutable($rule['anchor_date'] . ' 23:59:59'));
    if ($rows === []) {
        throw new RuntimeException('Serien kunde inte sparas.');
    }

    return $rows[0];
}

/**
 * Det som har ändrats i formuläret jämfört med gången som den visas nu. Nyckel = kolumn i serie/undantag.
 *
 * @param array<string, mixed> $shown gångens nuvarande rad (flow_series_row, målad av flow_booking_shown_row)
 * @param array<string, mixed> $fields formulärets fält
 * @return array<string, string|null>
 */
function flow_series_changed_fields(array $shown, array $fields): array
{
    $shown = flow_booking_shown_row($shown);
    $out = [];
    $details = flow_booking_details_from_input($fields);
    $same = static fn(mixed $a, mixed $b): bool => trim((string) $a) === trim((string) $b);
    if (array_key_exists('customer', $fields) && !$same($fields['customer'], $shown['customer_name'] ?? '')) {
        $out['customer_name'] = trim((string) $fields['customer']);
    }
    foreach (['email', 'phone', 'address', 'notes'] as $col) {
        if (array_key_exists($col, $fields) && !$same($details[$col] ?? '', $shown[$col] ?? '')) {
            $out[$col] = (string) ($details[$col] ?? '');
        }
    }
    if (array_key_exists('assignees', $fields) || array_key_exists('assignee', $fields)) {
        $company = flow_booking_company($shown);
        $names = flow_require_installers(flow_parse_assignees(flow_assignees_from_input($fields), $company));
        if (flow_assignees_join($names) !== flow_assignees_join(flow_assignees_from_row($shown))) {
            $out['assignee'] = flow_assignees_join($names);
            $out['assignees'] = implode(', ', $names);
        }
    }
    if (array_key_exists('job_types', $fields) || array_key_exists('job_type', $fields)) {
        $job = (string) flow_job_types_join(flow_parse_job_types($fields['job_types'] ?? $fields['job_type'] ?? null));
        if ($job !== (string) ($shown['job_type'] ?? '')) {
            $out['job_type'] = $job;
        }
    }

    return $out;
}

/**
 * Ändra en serie (bokningsarket). $fields som booking.update plus ev. rep_* (regeländring bara för following/all).
 * Returnerar gångens rad efteråt (för «Uppdaterad.»).
 *
 * @param array<string, mixed> $fields
 * @return array<string, mixed>
 */
function flow_series_update(FlowStore $store, int $seriesId, string $occ, string $scope, array $fields): array
{
    $scope = flow_series_scope($scope);
    $repo = flow_series_repo_for($store);
    $s = flow_series_load($store, $seriesId);
    $hit = flow_series_assert_occurrence($store, $s, $occ);
    $shown = flow_series_row($s, $hit['exc'], $occ, $hit['n']);
    $oldStart = (string) $shown['starts_at'];
    $oldEnd = (string) $shown['ends_at'];

    $newStart = array_key_exists('starts_at', $fields) ? flow_parse_datetime((string) $fields['starts_at']) : $oldStart;
    $newEnd = array_key_exists('ends_at', $fields) ? (flow_parse_datetime((string) ($fields['ends_at'] ?? '')) ?: $oldEnd) : $oldEnd;
    if (!$newStart) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    $timeChanged = $newStart !== $oldStart || $newEnd !== $oldEnd;
    $dateChanged = substr($newStart, 0, 10) !== substr($oldStart, 0, 10);
    if ($timeChanged) {
        if (flow_booking_is_all_day($newStart, $newEnd)) {
            throw new InvalidArgumentException('Heldagsbokningar kan inte upprepas.');
        }
        if (substr($newStart, 0, 10) !== substr($newEnd, 0, 10)) {
            throw new InvalidArgumentException('Bokningar över flera dygn kan inte upprepas.');
        }
        flow_booking_assert_schedule($newStart, $newEnd);
        if ($dateChanged && $scope !== 'this') {
            throw new InvalidArgumentException('Byt dag för en gång i taget.');
        }
        // Undantaget läses på gångens ursprungsdatum ±31 dagar: längre bort skulle gången inte synas någonstans.
        if (abs((int) flow_series_date($occ)->diff(flow_series_date($newStart))->format('%r%a')) > 31) {
            throw new InvalidArgumentException('Flytta högst 31 dagar åt gången.');
        }
    }
    $changed = flow_series_changed_fields($shown, $fields);
    $ruleChange = null;
    // Arket postar alltid rep_*. Bara när de skiljer från seriens egna värden är det en regeländring (och bara då valideras de).
    if (($fields['rep_freq'] ?? '') !== '' && ($fields['rep_freq'] ?? 'none') !== 'none' && flow_series_posted_form_values($fields) !== flow_series_form_values($s)) {
        if ($scope === 'this') {
            throw new InvalidArgumentException('Upprepningen kan bara ändras för «Den här och kommande gånger» eller «Hela serien».');
        }
        if ($scope === 'following') {
            $fields = flow_series_keep_chain_end($fields, $s, $repo->laterParts((int) $s['id'], $occ));
        }
        // «Hela serien» räknar från seriens ankare (tidigare gånger ska finnas kvar), «kommande» från den här gången. Tiden är seriens om den inte ändrats nu.
        $baseDay = $scope === 'all' ? (string) $s['anchor_date'] : $occ;
        $baseStart = $timeChanged ? substr($newStart, 11, 5) : (string) $s['start_time'];
        $baseEnd = $timeChanged ? substr($newEnd, 11, 5) : (string) $s['end_time'];
        $ruleChange = flow_series_rule_from_input($fields, $baseDay . ' ' . $baseStart . ':00', $baseDay . ' ' . $baseEnd . ':00');
    }
    $now = flow_now();

    $target = flow_series_in_tx($store, function () use ($repo, $s, $occ, $scope, $changed, $ruleChange, $newStart, $newEnd, $timeChanged, $now): int {
        if ($scope === 'this') {
            $exc = [];
            foreach ($changed as $col => $val) {
                $exc[$col] = (string) ($s[$col] ?? '') === (string) $val ? null : $val; // lika med serien = ärv
            }
            if ($timeChanged) {
                $ruleStart = $occ . ' ' . $s['start_time'] . ':00';
                $ruleEnd = $occ . ' ' . $s['end_time'] . ':00';
                $same = $newStart === $ruleStart && $newEnd === $ruleEnd;
                $exc['starts_at'] = $same ? null : $newStart;
                $exc['ends_at'] = $same ? null : $newEnd;
            }
            if ($exc !== []) {
                $repo->upsertException((int) $s['id'], $occ, ['kind' => 'changed'] + $exc, $now);
            }

            return (int) $s['id'];
        }
        $patch = $changed;
        if ($timeChanged) {
            $patch['start_time'] = substr($newStart, 11, 5);
            $patch['end_time'] = substr($newEnd, 11, 5);
        }
        $clear = array_keys($changed);
        if ($timeChanged) {
            array_push($clear, 'starts_at', 'ends_at');
        }
        if ($ruleChange !== null) {
            $patch = array_merge($patch, array_diff_key($ruleChange, ['anchor_date' => 1]));
            $patch['updated_at'] = $now;
        }
        $patch['updated_at'] = $now;
        // Senare delar av en redan delad serie hör till «kommande». Hämtas före en ev. delning (den nya raden pekar också på $s).
        $later = $scope === 'following' ? array_map(static fn(array $p): int => (int) $p['id'], $repo->laterParts((int) $s['id'], $occ)) : [];
        if ($scope === 'following' && $occ !== (string) $s['anchor_date']) {
            $target = flow_series_split($repo, $s, $occ, $patch, $ruleChange, $clear, $now);
        } else {
            // Hela serien (eller den första gången): alla delar av en delad serie får innehållet och tiden, regeln bara en hel serie.
            $chain = $repo->chain((int) $s['id']);
            if ($ruleChange !== null && $scope === 'all' && count($chain) > 1) {
                throw new InvalidArgumentException('Upprepningen kan ändras för «Den här och kommande gånger».');
            }
            if ($ruleChange !== null) {
                $patch['anchor_date'] = $ruleChange['anchor_date'];
            }
            foreach ($scope === 'all' ? $chain : [(int) $s['id']] as $id) {
                $repo->updateSeries($id, $patch);
                $repo->clearExceptionFields($id, $clear, $now);
            }
            $target = (int) $s['id'];
        }
        foreach ($later as $id) {
            if ($ruleChange !== null) {
                $repo->updateSeries($id, ['status' => 'cancelled', 'updated_at' => $now]); // den nya regeln ersätter dem
            } else {
                $repo->updateSeries($id, $patch);
                $repo->clearExceptionFields($id, $clear, $now);
            }
        }

        return $target;
    });
    // Efter en delning ligger gången i den nya serieraden.
    $fresh = $repo->find((int) $target);
    $again = $fresh === null ? [] : flow_series_dates($fresh, $occ, $occ);

    return $again === [] ? $shown : flow_series_row($fresh, $repo->exception((int) $target, $occ), $occ, $again[0][1]);
}

/**
 * Ny regel för «kommande» utan att användaren ändrat slutet: slutet i arket är då bara delningens (gamla delen slutar dagen före
 * nästa del). Den nya regeln ska i stället sluta där kedjan slutar, annars försvinner de senare gångerna. $later = senare delar.
 *
 * @param array<string, mixed> $fields
 * @param array<string, mixed> $s
 * @param list<array<string, mixed>> $later
 * @return array<string, mixed> $fields med rep_end/rep_until/rep_count satta efter kedjans slut
 */
function flow_series_keep_chain_end(array $fields, array $s, array $later): array
{
    $posted = flow_series_posted_form_values($fields);
    $own = flow_series_form_values($s);
    $active = array_values(array_filter($later, static fn(array $p): bool => (string) ($p['status'] ?? '') === 'active'));
    if ($active === [] || array_diff_assoc(['end' => $posted['end'], 'count' => $posted['count'], 'until' => $posted['until']], $own) !== []) {
        return $fields;
    }
    $endless = array_filter($active, static fn(array $p): bool => (string) ($p['end_kind'] ?? '') === 'never') !== [];
    $days = array_map(static fn(array $p): string => (string) ($p['until_date'] ?? '') !== '' ? substr((string) $p['until_date'], 0, 10) : (string) flow_series_last_date($p), $active);
    $last = max($days);
    $endless = $endless || $last === '';

    return ['rep_end' => $endless ? 'never' : 'until', 'rep_until' => $endless ? '' : $last, 'rep_count' => '0'] + $fields;
}

/**
 * «Den här och kommande»: gamla raden slutar dagen före, en ny rad tar över från $occ med ändringarna. Undantag från
 * $occ flyttas till den nya raden. Inget raderas.
 *
 * @param array<string, mixed> $s
 * @param array<string, mixed> $patch
 * @param array<string, mixed>|null $ruleChange
 * @param list<string> $clear
 */
function flow_series_split(FlowBookingSeriesRepository $repo, array $s, string $occ, array $patch, ?array $ruleChange, array $clear, string $now): int
{
    $before = flow_series_count_before($s, $occ);
    $new = array_intersect_key($s, array_flip(FlowBookingSeriesRepository::SERIES_COLUMNS));
    $new = array_merge($new, $patch);
    $new['status'] = 'active';
    $new['anchor_date'] = $occ;
    $new['split_from'] = (int) $s['id'];
    $new['created_at'] = $now;
    $new['updated_at'] = $now;
    if ($ruleChange !== null) {
        // Ny regel från den här gången: räkna om från första träffen på eller efter $occ.
        $new['anchor_date'] = flow_series_first_date((string) $ruleChange['freq'], (int) $ruleChange['interval_n'], flow_series_parse_days($ruleChange['weekdays']), flow_series_date($occ))->format('Y-m-d');
        $new['seq_offset'] = (int) ($s['seq_offset'] ?? 0) + $before;
    } else {
        $new['seq_offset'] = (int) ($s['seq_offset'] ?? 0) + $before;
        if (($s['end_kind'] ?? '') === 'count') {
            $new['end_count'] = max(1, (int) $s['end_count'] - $before);
            $new['until_date'] = flow_series_last_date($new);
        }
    }
    $newId = $repo->insertSeries($new);
    $repo->updateSeries((int) $s['id'], [
        'end_kind' => 'until',
        'until_date' => flow_series_date($occ)->modify('-1 day')->format('Y-m-d'),
        'updated_at' => $now,
    ]);
    $repo->moveExceptions((int) $s['id'], $newId, $occ);
    $repo->clearExceptionFields($newId, $clear, $now);

    return $newId;
}

/**
 * Dra och släpp: ny tid för en gång (längden behålls). «this» får byta dag, «following» och «all» bara klockslag.
 *
 * @return array<string, mixed>
 */
function flow_series_move(FlowStore $store, int $seriesId, string $occ, string $scope, string $starts, string $ends): array
{
    $s = flow_series_load($store, $seriesId);
    $hit = flow_series_assert_occurrence($store, $s, $occ);
    $shown = flow_series_row($s, $hit['exc'], $occ, $hit['n']);
    $newStart = flow_parse_datetime($starts);
    $newEnd = flow_parse_datetime($ends);
    if (!$newStart || !$newEnd) {
        throw new InvalidArgumentException('När ska det ske?');
    }
    if (strtotime($newEnd) - strtotime($newStart) !== strtotime((string) $shown['ends_at']) - strtotime((string) $shown['starts_at'])) {
        throw new InvalidArgumentException('Längden får inte ändras vid flytt.');
    }

    return flow_series_update($store, $seriesId, $occ, $scope, ['starts_at' => $newStart, 'ends_at' => $newEnd]);
}

/**
 * Avboka en gång, den här och kommande, eller hela serien. Mjukt: ingenting raderas.
 *
 * @return array<string, mixed> gångens rad före avbokningen
 */
function flow_series_cancel(FlowStore $store, int $seriesId, string $occ, string $scope): array
{
    $scope = flow_series_scope($scope);
    $repo = flow_series_repo_for($store);
    $s = flow_series_load($store, $seriesId);
    $hit = flow_series_assert_occurrence($store, $s, $occ);
    $shown = flow_series_row($s, $hit['exc'], $occ, $hit['n']);
    $now = flow_now();
    flow_series_in_tx($store, function () use ($repo, $s, $occ, $scope, $now): void {
        if ($scope === 'this') {
            $repo->upsertException((int) $s['id'], $occ, ['kind' => 'cancelled'], $now);

            return;
        }
        if ($scope === 'following' && $occ !== (string) $s['anchor_date']) {
            $repo->updateSeries((int) $s['id'], ['end_kind' => 'until', 'until_date' => flow_series_date($occ)->modify('-1 day')->format('Y-m-d'), 'updated_at' => $now]);
            // Senare delar av en delad serie hör till «kommande»: de avbokas också.
            foreach ($repo->laterParts((int) $s['id'], $occ) as $p) {
                $repo->updateSeries((int) $p['id'], ['status' => 'cancelled', 'updated_at' => $now]);
            }

            return;
        }
        foreach ($scope === 'all' ? $repo->chain((int) $s['id']) : [(int) $s['id']] as $id) {
            $repo->updateSeries($id, ['status' => 'cancelled', 'updated_at' => $now]);
        }
        if ($scope === 'following') {
            foreach ($repo->laterParts((int) $s['id'], $occ) as $p) {
                $repo->updateSeries((int) $p['id'], ['status' => 'cancelled', 'updated_at' => $now]);
            }
        }
    });

    return $shown;
}

/** Texten efter en lyckad serie-åtgärd, med krockvarning för skapa. */
function flow_series_flash(string $base): string
{
    $overlap = trim((string) ($GLOBALS['_FLOW_BOOKING_OVERLAP_NOTE'] ?? ''));

    return $overlap !== '' ? $base . ' ' . $overlap : $base;
}
