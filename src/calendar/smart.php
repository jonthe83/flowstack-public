<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kalenderns smarta delar: färg per person, restid och buffert, Hitta tid, snabbinmatning och mötesförberedelse.
 * Bara kund (tenant ≥ 2, flow_copy_core): laddas lat av anroparna, så Flows kalender får ingen fil till.
 * Läser bara. Undantaget är bufferten (flow_calendar_buffer_save), en rad i kundens tenant_settings. Ingen SQL här och inga utskick.
 */

const FLOW_CAL_PERSON_COLORS = 8; // antal --cal-p* i assets/css/kalender-smart.css
const FLOW_CAL_BUFFERS = [0, 15, 30, 45, 60];
const FLOW_CAL_FIND_LENGTHS = [60, 90, 120, 180, 240, 480];
const FLOW_CAL_FIND_DAYS = 14;
const FLOW_CAL_FIND_MAX = 5;
const FLOW_CAL_FIND_SECONDS = 16; // därefter börjar ingen ny Outlook-hämtning
const FLOW_CAL_QUICK_SPAN = 'Det går bara att boka en dag i taget här. Skriv en dag, till exempel «mån 9-16».';

/** Ungefärlig mittpunkt (lat, long) per postnummerområde (två första siffrorna). */
const FLOW_CAL_POSTAL_AREAS = [
    '10' => [59.33, 18.06], '11' => [59.33, 18.06], '12' => [59.28, 18.05], '13' => [59.28, 18.25], '14' => [59.20, 17.90],
    '15' => [59.17, 17.60], '16' => [59.38, 17.90], '17' => [59.36, 17.95], '18' => [59.44, 18.15], '19' => [59.55, 17.90],
    '20' => [55.60, 13.00], '21' => [55.60, 13.00], '22' => [55.70, 13.19], '23' => [55.55, 13.15], '24' => [55.82, 13.35],
    '25' => [56.05, 12.70], '26' => [56.15, 12.80], '27' => [55.50, 13.90], '28' => [56.16, 13.77], '29' => [56.03, 14.16],
    '30' => [56.67, 12.86], '31' => [56.75, 12.80], '33' => [57.19, 14.04], '34' => [56.70, 14.10], '35' => [56.88, 14.81],
    '36' => [56.75, 15.10], '37' => [56.18, 15.35], '38' => [56.75, 16.25], '39' => [56.66, 16.36], '40' => [57.71, 11.97],
    '41' => [57.71, 11.97], '42' => [57.75, 11.95], '43' => [57.45, 12.10], '44' => [57.95, 12.10], '45' => [58.45, 11.70],
    '46' => [58.30, 12.30], '47' => [58.15, 11.65], '50' => [57.72, 12.94], '51' => [57.50, 12.85], '52' => [57.95, 13.40],
    '53' => [58.45, 13.20], '54' => [58.45, 13.90], '55' => [57.78, 14.16], '56' => [57.70, 14.20], '57' => [57.55, 15.30],
    '58' => [58.41, 15.62], '59' => [58.30, 15.50], '60' => [58.59, 16.18], '61' => [58.70, 16.80], '62' => [57.50, 18.45],
    '63' => [59.37, 16.51], '64' => [59.10, 16.50], '65' => [59.38, 13.50], '66' => [59.30, 12.90], '67' => [59.65, 12.60],
    '68' => [59.85, 13.70], '69' => [59.10, 14.80], '70' => [59.27, 15.21], '71' => [59.50, 15.10], '72' => [59.61, 16.55],
    '73' => [59.70, 16.10], '74' => [59.80, 17.20], '75' => [59.86, 17.64], '76' => [59.76, 18.70], '77' => [60.20, 15.50],
    '78' => [60.45, 15.20], '79' => [60.80, 15.00], '80' => [60.67, 17.14], '81' => [60.55, 16.80], '82' => [61.50, 16.50],
    '83' => [63.18, 14.64], '84' => [62.40, 14.90], '85' => [62.39, 17.31], '86' => [62.45, 17.20], '87' => [62.75, 17.85],
    '88' => [63.17, 17.27], '89' => [63.29, 18.72], '90' => [63.83, 20.26], '91' => [63.90, 19.60], '92' => [64.80, 17.80],
    '93' => [64.75, 20.95], '94' => [65.40, 21.00], '95' => [65.80, 22.80], '96' => [66.00, 21.30], '97' => [65.58, 22.15],
    '98' => [67.50, 21.00],
];

/** Personens färgnummer (plats i hela personalen, inte i filtret, så färgen är densamma i alla vyer). Null utan känd person. @param list<string> $names */
function flow_calendar_person_color(array $names): ?int
{
    $staff = array_map(static fn ($n): string => mb_strtolower((string) $n, 'UTF-8'), array_values(flow_filter_staff(flow_selected_company())));
    foreach ($names as $name) {
        $i = array_search(mb_strtolower(trim((string) $name), 'UTF-8'), $staff, true);
        if ($i !== false) {
            return (int) $i % FLOW_CAL_PERSON_COLORS;
        }
    }

    return null;
}

/** Kundens buffert i minuter mellan bokningar med adress. 0 tills någon valt en. */
function flow_calendar_buffer(): int
{
    $v = (int) (flow_tenant_config_load()['settings']['calendar_buffer'] ?? 0);

    return in_array($v, FLOW_CAL_BUFFERS, true) ? $v : 0;
}

function flow_calendar_buffer_save(mixed $raw): int
{
    $v = is_scalar($raw) && preg_match('/^\d{1,2}$/', (string) $raw) === 1 ? (int) $raw : -1;
    $pdo = flow_tenant_config_pdo();
    $tenant = flow_tenant_config_tenant();
    if (!in_array($v, FLOW_CAL_BUFFERS, true)) {
        throw new InvalidArgumentException('Välj en buffert i listan.');
    }
    if ($tenant <= 1 || !$pdo instanceof PDO || flow_restricted_is_limited()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    (new FlowTenantConfigRepository($pdo))->putSetting($tenant, 'calendar_buffer', (string) $v);
    flow_tenant_config_reset();

    return $v;
}

/**
 * Uppskattad restid i minuter mellan två adresser, ur postnummer och ort. 0 = samma adress, null = går inte att uppskatta.
 * shortcut: fågelvägen mellan postnummerområden × 1,3 i 70 km/h, inga vägar eller köer; byt mot en karttjänst om en sådan beslutas.
 */
function flow_calendar_travel_minutes(string $a, string $b): ?int
{
    $norm = static fn (string $s): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s, 'UTF-8'));
    if ($norm($a) === '' || $norm($b) === '') {
        return null;
    }
    if ($norm($a) === $norm($b)) {
        return 0;
    }
    $postal = static fn (string $s): string => preg_match('/(?<!\d)(\d{3})\s?(\d{2})(?!\d)/', $s, $m) === 1 ? $m[1] . $m[2] : '';
    $pa = $postal($a);
    $pb = $postal($b);
    if ($pa === '' || $pb === '') {
        $ca = str_contains($a, ',') ? $norm(flow_booking_city($a)) : '';

        return $ca !== '' && str_contains($b, ',') && $ca === $norm(flow_booking_city($b)) ? 15 : null;
    }
    if ($pa === $pb) {
        return 10;
    }
    if (substr($pa, 0, 3) === substr($pb, 0, 3)) {
        return 15;
    }
    if (substr($pa, 0, 2) === substr($pb, 0, 2)) {
        return 25;
    }
    $from = FLOW_CAL_POSTAL_AREAS[substr($pa, 0, 2)] ?? null;
    $to = FLOW_CAL_POSTAL_AREAS[substr($pb, 0, 2)] ?? null;
    if ($from === null || $to === null) {
        return null;
    }
    [$la1, $lo1, $la2, $lo2] = array_map('deg2rad', [$from[0], $from[1], $to[0], $to[1]]);
    $h = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(($lo2 - $lo1) / 2) ** 2;
    $km = 2 * 6371 * asin(min(1.0, sqrt($h)));

    return max(30, (int) (ceil(($km * 1.3 / 70 * 60 + 10) / 5) * 5));
}

/** «25 min», «1 h», «2 h 30 min». */
function flow_calendar_minutes_text(int $min): string
{
    $h = intdiv($min, 60);
    $m = $min % 60;

    return trim(($h > 0 ? $h . ' h' : '') . ($m > 0 || $h === 0 ? ' ' . $m . ' min' : ''));
}

/**
 * Restid till varje bokning från den av samma persons tidigare bokningar samma dag som slutar senast. Bara tidsatta bokningar med adress.
 *
 * @param list<array<string,mixed>> $rows
 * @return array<int,array{text:string,short:bool}> boknings-id => text; short när luckan inte räcker till restid plus buffert
 */
function flow_calendar_travel_map(array $rows, int $buffer): array
{
    $byPerson = [];
    foreach ($rows as $row) {
        $starts = (string) ($row['starts_at'] ?? '');
        $ends = (string) ($row['ends_at'] ?? '');
        $address = trim((string) ($row['address'] ?? ''));
        if ($address === '' || $ends === '' || ($row['status'] ?? '') === 'cancelled' || flow_booking_is_all_day($starts, $ends)) {
            continue;
        }
        foreach (flow_assignees_from_row($row) as $name) {
            $byPerson[mb_strtolower((string) $name, 'UTF-8') . '|' . substr($starts, 0, 10)][] = [
                'id' => (int) ($row['id'] ?? 0), 's' => strtotime($starts), 'e' => strtotime($ends), 'address' => $address,
            ];
        }
    }
    $out = [];
    foreach ($byPerson as $list) {
        usort($list, static fn (array $a, array $b): int => $a['s'] <=> $b['s']);
        $prev = $list[0]; // den tidigare bokning som slutar senast; vid överlapp är det inte alltid den närmast före
        for ($i = 1, $n = count($list); $i < $n; $i++) {
            $gap = intdiv($list[$i]['s'] - $prev['e'], 60);
            $min = flow_calendar_travel_minutes($prev['address'], $list[$i]['address']) ?? 0; // okänd restid: bufferten gäller ändå
            $prev = $list[$i]['e'] >= $prev['e'] ? $list[$i] : $prev;
            if ($gap < 0) {
                continue; // överlapp visas redan som dubbelbokning
            }
            $short = $gap < $min + $buffer;
            if ($min === 0 && !$short) {
                continue;
            }
            $text = $min > 0 ? 'Restid ca ' . flow_calendar_minutes_text($min) : 'Buffert ' . $buffer . ' min';
            if ($short) {
                $text .= ($min > 0 && $buffer > 0 ? ' + ' . $buffer . ' min buffert' : '') . ' · bara ' . flow_calendar_minutes_text($gap) . ' emellan';
            }
            // Åker flera personer på bokningen gäller den som har det trängst.
            if (!isset($out[$list[$i]['id']]) || ($short && !$out[$list[$i]['id']]['short'])) {
                $out[$list[$i]['id']] = ['text' => $text, 'short' => $short];
            }
        }
    }

    return $out;
}

/** Restiden för en bokning i det laddade fönstret (flow_calendar_loaded_bookings lämnar raderna). Räknas en gång, när kontakterna är lästa. @return array{text:string,short:bool}|null */
function flow_calendar_travel_for(int $id): ?array
{
    if (is_array($GLOBALS['_FLOW_CAL_TRAVEL_ROWS'] ?? null)) {
        $rows = $GLOBALS['_FLOW_CAL_TRAVEL_ROWS'];
        $GLOBALS['_FLOW_CAL_TRAVEL_ROWS'] = null;
        flow_calendar_warm_contacts($rows); // sidan har bara läst de synliga radernas kontakter
        $GLOBALS['_FLOW_CAL_TRAVEL'] = flow_calendar_travel_map(array_map('flow_booking_shown_row', $rows), flow_calendar_buffer());
    }

    return $GLOBALS['_FLOW_CAL_TRAVEL'][$id] ?? null;
}

/** data-p (färg) och data-travel för en bokning. */
function flow_calendar_smart_attrs(array $row): string
{
    $p = flow_calendar_person_color(array_map('strval', flow_assignees_from_row($row)));
    $t = flow_calendar_travel_for((int) ($row['id'] ?? 0));

    return ($p !== null ? ' data-p="' . $p . '"' : '')
        . ($t !== null ? ' data-travel="' . e($t['text']) . '"' . ($t['short'] ? ' data-travel-short="1"' : '') : '');
}

/**
 * Lediga tider: vardagar 08–17 som inte är röda dagar, de närmaste 14 dagarna, högst en på förmiddagen och en på eftermiddagen per dag.
 * Har både den nya bokningen och en upptagen tid adress krävs restid plus buffert emellan.
 *
 * @param list<array{start:DateTimeImmutable,end:DateTimeImmutable,address:string}> $busy
 * @param array<string,string> $red Y-m-d => namn
 * @return list<array{start:DateTimeImmutable,end:DateTimeImmutable}>
 */
function flow_calendar_find_slots(array $busy, DateTimeImmutable $now, int $minutes, array $red = [], string $address = '', int $buffer = 0): array
{
    foreach ($busy as $i => $b) {
        $pad = 0;
        if (trim($address) !== '' && trim($b['address']) !== '') {
            $pad = (int) flow_calendar_travel_minutes($address, $b['address']) + $buffer;
        }
        $busy[$i]['start'] = $b['start']->modify('-' . $pad . ' minutes');
        $busy[$i]['end'] = $b['end']->modify('+' . $pad . ' minutes');
    }
    $out = [];
    for ($d = 0; $d < FLOW_CAL_FIND_DAYS; $d++) {
        $day = $now->setTime(0, 0)->modify('+' . $d . ' days');
        if ((int) $day->format('N') > 5 || isset($red[$day->format('Y-m-d')])) {
            continue;
        }
        $close = $day->setTime(17, 0);
        $half = '';
        for ($s = $day->setTime(8, 0); ($e = $s->modify('+' . $minutes . ' minutes')) <= $close; $s = $s->modify('+30 minutes')) {
            $part = (int) $s->format('G') < 12 ? 'fm' : 'em';
            if ($s < $now || $part === $half || ($out !== [] && $s < $out[count($out) - 1]['end'])) {
                continue;
            }
            foreach ($busy as $b) {
                if ($s < $b['end'] && $e > $b['start']) {
                    continue 2;
                }
            }
            $out[] = ['start' => $s, 'end' => $e];
            $half = $part;
            if (count($out) === FLOW_CAL_FIND_MAX) {
                return $out;
            }
        }
    }

    return $out;
}

/**
 * Upptagna tider i kundens kopplade kalendrar för personerna. Ett konto som hör till en annan i personalen räknas inte;
 * ett konto utan känd ägare räknas för alla. Växlarna av (standard) ger tom lista och inget nätanrop.
 *
 * @param list<string> $names
 * @param bool|null $failed sant när ett konto som räknas inte kunde läsas
 * @return list<array{start:DateTimeImmutable,end:DateTimeImmutable,address:string}>
 */
function flow_calendar_find_external(array $names, DateTimeImmutable $from, DateTimeImmutable $to, ?bool &$failed = null): array
{
    require_once dirname(__DIR__) . '/mail_calendar/Busy.php';
    $tenant = flow_tenant_config_tenant();
    $blocks = flow_mail_calendar_busy($tenant, $from->format('c'), $to->format('c'), null, $lost);
    $failed = $lost !== [];
    $pdo = flow_tenant_config_pdo();
    if (($blocks === [] && !$failed) || !$pdo instanceof PDO) {
        return [];
    }
    $company = flow_selected_company();
    $mails = static function (array $people) use ($company): array {
        $out = [];
        foreach ($people as $n) {
            $p = flow_person_by_name((string) $n, $company);
            $out[] = strtolower(trim(is_array($p) ? (string) ($p['email'] ?? '') : ''));
        }

        return array_filter($out);
    };
    $others = array_diff($mails(flow_filter_staff($company)), $mails($names));
    $skip = [];
    foreach ((new FlowMailAccountsRepository($pdo))->listForTenant($tenant) as $a) {
        if (in_array(strtolower((string) $a['address']), $others, true)) {
            $skip[(string) $a['id']] = true;
        }
    }
    $failed = array_diff($lost, array_map('strval', array_keys($skip))) !== [];
    $out = [];
    foreach ($blocks as $b) {
        if (!isset($skip[$b['account']]) && empty($b['elsewhere'])) { // «arbetar på annan plats» går att boka
            $out[] = [
                'start' => (new DateTimeImmutable($b['start']))->setTimezone($from->getTimezone()),
                'end' => (new DateTimeImmutable($b['end']))->setTimezone($from->getTimezone()),
                'address' => '',
            ];
        }
    }

    return $out;
}

/**
 * Personernas Outlook-händelser, samma läsning och cache som kalenderns Outlook-våg. Flaggan graph_person_calendar av ger tom lista och inget nätanrop.
 * En person i taget: hela bolagets hämtning kan klippas och då sparas ingen. $unread får dem vars kalender inte gick att läsa färskt.
 *
 * @param list<string> $names
 * @param list<string>|null $unread
 * @return list<array{start:DateTimeImmutable,end:DateTimeImmutable,address:string}>
 */
function flow_calendar_find_outlook(array $names, DateTimeImmutable $from, DateTimeImmutable $to, ?array &$unread = null): array
{
    $out = [];
    $unread = [];
    $stop = microtime(true) + FLOW_CAL_FIND_SECONDS;
    require_once dirname(__DIR__) . '/graph_person.php';
    require_once dirname(__DIR__) . '/datastore.php'; // flow_data_pdo: kalendersidan laddar den inte
    // Utan e-post finns ingen kalender att läsa. Avgörs före första hämtningen, som släpper databasen.
    $company = flow_selected_company();
    $names = array_filter($names, static fn (string $n): bool => flow_gp_week_targets($company, $n) !== []);
    foreach ($names as $name) {
        try {
            if (flow_calendar_outlook_skip() !== '') {
                return [];
            }
            if (microtime(true) >= $stop) {
                $unread[] = $name;
                continue;
            }
            flow_data_pdo(); // förra personens hämtning släppte anslutningen, och bolaget läses ur databasen
            $read = flow_calendar_outlook_refresh($from, $name, $to, false); // sökningen tränger inte undan veckor i tickjobbets önskelista
            if (!empty($read['stale']) || !empty($read['partial'])) {
                $unread[] = $name; // en misslyckad hämtning (refresh.skipped) lämnar alltid raden gammal
            }
            foreach ($read['events'] as $ev) {
                if (empty($ev['free']) && (string) ($ev['who'] ?? '') === $name) {
                    $out[] = [
                        'start' => new DateTimeImmutable((string) $ev['starts_at'], $from->getTimezone()),
                        'end' => new DateTimeImmutable((string) $ev['ends_at'], $from->getTimezone()),
                        'address' => '',
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('calendar find outlook ' . $e::class);
            $unread[] = $name;
        }
    }
    $unread = array_values(array_unique($unread));

    return $out;
}

/** Bokningens tid. Utan sluttid räknas en timme. @return array{start:DateTimeImmutable,end:DateTimeImmutable} */
function flow_calendar_busy_span(array $row, DateTimeZone $tz): array
{
    $s = new DateTimeImmutable((string) $row['starts_at'], $tz);
    $e = trim((string) ($row['ends_at'] ?? '')) !== '' ? new DateTimeImmutable((string) $row['ends_at'], $tz) : $s;

    return ['start' => $s, 'end' => $e > $s ? $e : $s->modify('+1 hour')];
}

/**
 * Tider då personerna är bokade i kundens andra bolag, även återkommande bokningar. Samma person = samma e-post i personregistret.
 * Bara start och slut lämnar funktionen: kund, titel, adress och bolag får inte synas i det valda bolaget.
 *
 * @param list<string> $names personer i det valda bolaget
 * @param int $exclude bokningen som ändras
 * @return list<array{start:DateTimeImmutable,end:DateTimeImmutable,address:string}>
 */
function flow_calendar_busy_elsewhere(FlowStore $store, array $names, DateTimeImmutable $from, DateTimeImmutable $to, int $exclude = 0): array
{
    $company = flow_selected_company();
    $mails = array_filter(array_map(static fn (string $n): string => (string) (flow_person_by_name($n, $company)['email'] ?? ''), $names));
    if (array_filter(flow_people(), static fn (array $p): bool => $p['company'] !== $company && in_array($p['email'], $mails, true)) === []) {
        return []; // ingen av dem finns i ett annat bolag: ingen extra läsning
    }
    $out = [];
    foreach (array_merge(flow_bookings_between($store, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')), flow_series_rows_for_window($store, $from, $to)) as $r) {
        $co = flow_booking_company($r);
        if ($co === $company || ($r['status'] ?? '') === 'cancelled' || ($exclude !== 0 && (int) ($r['id'] ?? 0) === $exclude)) {
            continue;
        }
        foreach (flow_assignees_from_row($r) as $n) {
            if (in_array((string) (flow_person_by_name((string) $n, $co)['email'] ?? ''), $mails, true)) {
                $out[] = flow_calendar_busy_span($r, $from->getTimezone()) + ['address' => ''];
                break;
            }
        }
    }

    return $out;
}

/** Samma tider som grå block i kalendervyn, utan person som de externa kalendrarnas block. @param string|null $who personfiltret @return list<array<string,mixed>> */
function flow_calendar_busy_elsewhere_events(FlowStore $store, ?string $who, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $names = array_map('strval', flow_filter_staff(flow_selected_company()));
    if ($who !== null) {
        $names = array_values(array_intersect($names, array_map('trim', explode(',', $who))));
    }
    $out = [];
    foreach (flow_calendar_busy_elsewhere($store, $names, $from, $to) as $i => $b) {
        $s = $b['start']->format('Y-m-d H:i:s');
        $e = $b['end']->format('Y-m-d H:i:s');
        $out[] = ['who' => '', 'title' => 'Upptaget', 'event_id' => 'cobusy' . $i, 'all_day' => flow_booking_is_all_day($s, $e), 'starts_at' => $s, 'ends_at' => $e];
    }

    return $out;
}

/** Svaret för ?intent=calendar-find. Personer utanför bolagets personal räknas inte. @return array<string,mixed> */
function flow_calendar_find_payload(FlowStore $store, array $q, ?DateTimeImmutable $now = null): array
{
    $now ??= flow_clock_now();
    $company = flow_selected_company();
    $staff = array_map('strval', flow_filter_staff($company));
    $names = array_values(array_intersect($staff, array_map('trim', explode(',', is_string($q['people'] ?? null) ? $q['people'] : ''))));
    $minutes = (int) ($q['minutes'] ?? 60);
    if ($names === []) {
        throw new InvalidArgumentException('Välj minst en person.');
    }
    if (!in_array($minutes, FLOW_CAL_FIND_LENGTHS, true)) {
        throw new InvalidArgumentException('Välj en längd i listan.');
    }
    $from = $now->setTime(0, 0);
    $to = $from->modify('+' . FLOW_CAL_FIND_DAYS . ' days');
    $exclude = (int) ($q['exclude'] ?? 0);
    $rows = array_values(array_filter(
        flow_calendar_office_bookings($store, $from, $to),
        static fn (array $r): bool => ($r['status'] ?? '') !== 'cancelled' && ($exclude === 0 || (int) ($r['id'] ?? 0) !== $exclude)
            && array_intersect($names, array_map('strval', flow_assignees_from_row($r))) !== []
    ));
    flow_calendar_warm_contacts($rows);
    $busy = [];
    foreach ($rows as $r) {
        $busy[] = flow_calendar_busy_span($r, $from->getTimezone()) + ['address' => (string) (flow_booking_shown_row($r)['address'] ?? '')];
    }
    array_push($busy, ...flow_calendar_busy_elsewhere($store, $names, $from, $to, $exclude));
    $address = mb_substr(is_string($q['address'] ?? null) ? trim($q['address']) : '', 0, 300);
    $slots = flow_calendar_find_slots(
        array_merge($busy, flow_calendar_find_external($names, $from, $to, $failed), flow_calendar_find_outlook($names, $from, $to, $unread)),
        $now,
        $minutes,
        flow_calendar_red_days($from, $to),
        $address,
        flow_calendar_buffer()
    );

    $warning = array_filter([
        $unread !== [] ? 'Outlook kunde inte läsas för ' . implode(', ', $unread) . ', kontrollera kalendern.' : '',
        $failed ? 'En kopplad kalender kunde inte läsas, kontrollera den.' : '',
    ]);

    return ['ok' => true, 'warning' => implode(' ', $warning), 'slots' => array_map(static fn (array $s): array => [
        'day' => $s['start']->format('Y-m-d'),
        'start' => $s['start']->format('H:i'),
        'end' => $s['end']->format('H:i'),
        'label' => flow_calendar_when_label($s['start']->format('Y-m-d H:i:s'), $s['end']->format('Y-m-d H:i:s')),
    ], $slots)];
}

/**
 * Tolkar en rad som «möte med Anna tis 14» till dag, tid, namn, adress och text. Rör ingen data.
 * Tider avrundas till halvtimme och längden är minst en timme, som i bokningsformuläret. Ett ensamt klockslag 1–6 räknas som eftermiddag.
 *
 * @return array{title:string,name:string,address:string,postal:string,city:string,starts:string,ends:string,all_day:bool}|null null utan text eller med omöjligt datum
 * @throws InvalidArgumentException flera dagar («12-16 jan», «mån-ons», «mån och tis») eller heldag på helg, som bokningsarket inte kan spara
 */
function flow_calendar_quick_parse(string $text, DateTimeImmutable $now): ?array
{
    $rest = trim((string) preg_replace('/[\s\x01\p{Co}]+/u', ' ', $text));
    if ($rest === '') {
        return null;
    }
    // Plockar ut första träffen ur texten och lämnar $gap: ett mellanslag, eller \x01 där dagen stod så att klockslaget intill hittas.
    $gap = ' ';
    $take = static function (string $re) use (&$rest, &$gap): ?array {
        if (preg_match($re . 'iu', $rest, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $rest = substr($rest, 0, $m[0][1]) . $gap . substr($rest, $m[0][1] + strlen($m[0][0]));

        return array_map(static fn (array $g): string => (string) $g[0], $m);
    };
    $today = $now->setTime(0, 0);
    $W = '(?<![\p{L}\p{N}])';
    $E = '(?![\p{L}\p{N}])';

    $dayList = '(måndag|tisdag|onsdag|torsdag|fredag|lördag|söndag|mån|tis|ons|tors|tor|fre|lör|sön)(?:(?<=dag)en)?' . $E;
    $month = '(jan|feb|mar|apr|maj|jun|jul|aug|sep|okt|nov|dec)(?:uari|ruari|s|il|i|usti|tember|ober|ember)?';
    $unit = '(?:[km]?wh?|kwp|k?va|m?a|ah|k?v|hz|amp(?:ere)?|watt|volt|[kcdm]?m(?:[23²³])?|kvm|kbm|kvadrat(?:meter)?|meter|mil|tum|kr|kronor|tkr|sek|%|procent|°c?|grader'
        . '|st|styck(?:en)?|k?g|kilo|gram|ton|[cdm]?l|liter|fas|år)';
    $verb = '\p{L}+erar|byter|ringer|träffar|hämtar|lämnar|kollar|lagar|målar|åker|besöker|börjar|slutar|startar|mäter|bygger|kopplar|drar|sätter|kommer|jobbar|arbetar|städar|visar|skickar|provar|testar|fixar|river|gräver|borrar|packar|lägger|tar|har|är|semester|kontor|doktor';
    $plural = '\s*(?!(?:eller|efter|under|över|' . $verb . ')' . $E . ')(?:(?-i:\p{Ll})\p{L}*(?:ar|er|or)|st|stycken|pers|hus|rum|kök|tak|element|uttag|bord)' . $E;
    // «fre 1400» och «13/1 0900-1030» utan «kl»: fyra siffror på jämn kvart direkt efter dagen, inte belopp, antal, telefonnummer eller årtal.
    $rest = (string) preg_replace('/' . $W . '((?:' . $dayList . '|i\s?dag|i?\s?övermorgon|i\s?morgon|i\s?morron|imorrn|\d{1,2}(?:\/\d{1,2}|\s+' . $month . ')(?!\s+20))\s+)'
        . '(?=(?:[01]\d|2[0-3])(?:00|15|30|45)(?:\s?(?:-|–|till)\s?\d{1,4})?(?!\s?[\-–]?\s?\d|\p{L}|\s?' . $unit . $E . '|' . $plural . '))/iu', '$1kl ', $rest);
    // «kl 1400», «kl 930» och «kl 0900-1030» skrivs om till 14:00 före telefonnumren, som annars tar «0900-1030».
    $hhmm = '([01]?\d|2[0-3])([0-5]\d)';
    $rest = (string) preg_replace_callback('/' . $W . '(?:kl\.?|klockan)\s*' . $hhmm . '(?:(\s?(?:-|–|till)\s?)' . $hhmm . ')?' . $E . '/iu',
        static fn (array $m): string => 'kl ' . $m[1] . ':' . $m[2] . (isset($m[3]) ? $m[3] . $m[4] . ':' . $m[5] : ''), $rest);

    // Telefonnummer, mått och numrerade saker byts mot ett tecken i \p{Co} medan dag och tid tolkas, och sätts tillbaka i rubriken.
    $kept = [];
    $keep = static function (string $re) use (&$rest, &$kept): void {
        $rest = (string) preg_replace_callback($re . 'iu', static function (array $m) use (&$kept): string {
            $mark = mb_chr(0xE000 + count($kept));
            $kept[$mark] = $m[0];

            return $mark;
        }, $rest);
    };
    // Svenska nummer har 8–10 siffror med nollan. «08-10 111 20 Stockholm» är en tid och ett postnummer.
    // shortcut: «08-123 456 14» läses som ett enda nummer, liksom tal direkt efter utländska nummer; skriv «kl 14».
    $sep = '(?:\s?[\-–\/]\s?|\s)?';
    $keep('/(?<!\d[\-–:.\/])' . $W . '(?!08[\-–]\d{2}\s[1-9]\d{2}\s?\d{2}\s+(?-i:\p{Lu}))'
        . '(?:(?:\+|00)46' . $sep . '(?:\(0\)' . $sep . ')?\d(?:' . $sep . '\d){6,9}|(?:\+|00)[1-9]\d(?:' . $sep . '\d){6,11}'
        . '|08(?:' . $sep . '\d){6,8}|0[1-9]\d(?:' . $sep . '\d){5,7})(?<=\d\d)(?![\p{L}\p{N}]|[:.\-–\/]\d)/');

    $words = ['ett' => '1', 'två' => '2', 'tre' => '3', 'fyra' => '4', 'fem' => '5', 'sex' => '6', 'sju' => '7', 'åtta' => '8', 'nio' => '9', 'tio' => '10', 'elva' => '11', 'tolv' => '12'];

    $address = '';
    $postal = '';
    $city = '';
    // Förled: kända ord («Stora Nygatan»), eller ett ord med versal före ett fristående gatuord («Kungs vägen»). Andra ord hör till rubriken eller namnet.
    // shortcut: «Karl Johans gata 5» ger «Johans gata 5»; slå upp mot ett gaturegister om det blir ett problem.
    $pre = '(?:stora|lilla|norra|södra|östra|västra|gamla|nya|övre|nedre|yttre|inre|sankt|sankta|s:t|s:ta|drottning|kung)\s+';
    $street = '(?:gatan|vägen|gränden|gränd|stigen|torget|allén|backen|gata|väg|torg)';
    // Postnumret plockas ut före klockslagen: «111 20 Stockholm» är inte kl 20. Orten är ett ord, eller två efter ett känt förled.
    // shortcut: okända orter i två ord («Bjärka Säby») ger bara det första; slå upp mot ett ortregister om det blir ett problem.
    $zip = '(?:SE?-)?([1-9]\d{2}\s?\d{2})(?![\p{L}\p{N}]|[:.\-–]\d)';
    $town = '(?:(?:upplands|saltsjö|dals|håbo|västra|östra|norra|södra|stora|lilla|gamla|nya|övre|nedre|sankt|s:t)\s+\p{L}[\p{L}\-]+|åkers\s+styckebruk|\p{L}[\p{L}\-]+)' . $E;
    $notCity = '(?:(?:mån|tis|ons|tors|tor|fre|lör|sön)(?:dag(?:en)?)?|i|på|om|med|hos|för|till|från|och|av|vid|den|nästa|kl|klockan|halv|heldag|hela|(?:i\s?)?(?:dag|morgon|morron|övermorgon)|imorrn'
        . '|lunch|frukost|fm|em|(?:förmiddag|eftermiddag|kväll)(?:en)?|gällande|angående|ang|avseende|möte|service|besiktning|mätning|samtal|montering|installation|tel|telefon)' . $E;
    if ($m = $take('/' . $W . '(?:på\s+)?((?:(?:' . $pre . '){0,2}(?:\p{L}[\p{L}\-]*|(?-i:\p{Lu})[\p{L}\-]*\s+)' . $street . '|(?:' . $pre . '){1,2}' . $street . ')\s+\d+(?:[-–]\d+)?(?:[a-z]|\s(?-i:[A-H]))?)' . $E
        . '(?:\s*,?\s*' . $zip . '(?:\s+(?!' . $notCity . ')(' . $town . '))?|\s*,?\s*((?-i:(?=\p{Lu}))' . $town . ')\s*,?\s*' . $zip . ')?/')) {
        $address = $m[1];
        $postal = ($m[2] ?? '') . ($m[5] ?? '');
        $city = ($m[3] ?? '') . ($m[4] ?? '');
    }
    // Postnumret står inte intill gatan («lgh 1102, 111 20 Stockholm»), eller gatan saknas: då krävs en ort med versal efter.
    if ($postal === '' && ($m = $take('/(?:' . $W . '(?:på|i)\s+)?' . $W . $zip . '\s+(?!' . $notCity . ')((?-i:(?=\p{Lu}))' . $town . ')/')) && ($address !== '' || preg_match('/\s/', $m[1]) === 1)) {
        $postal = $m[1];
        $city = $m[2];
    }
    $postal = (string) preg_replace('/^(\d{3})\s?(\d{2})$/', '$1 $2', $postal);

    // Mått («11 kW», «2,5 mm²», «3 x 16 A», «1 500 kr») och numrerade saker («lgh 12», «vecka 3»). Efter adressen: «Storgatan 12 A» är ett husnummer.
    $num = '(?:\d{1,3}(?:\s\d{3})+|\d+)(?:[.,]\d+)?';
    $keep('/(?<!\bkl\s)(?<!\bkl\.\s)(?<!\bklockan\s)(?<!\d[\-–:.,\/])' . $W . $num . '(?:\s?[\-–]\s?' . $num . ')?(?:(?:\s?[x×]\s?' . $num . ')+(?:[\s\-]?' . $unit . ')?|[\s\-]?' . $unit . ')' . $E . '(?!\.\d)/');
    $keep('/(?<!\d\s)(?<!\ben\s)(?<!\bnästa\s)(?<!\bdenna\s)' . $W . '(?:lgh|lägenhet|rum|nr|nummer|vecka|v|plan|port|hus|etapp|order)\.?\s?\d+' . $E . '(?![:.\-–]\d)/');

    $day = null;
    $weekday = false;
    // Inte direkt efter «med» eller «hos»: där står ett namn (Tor, Sön). Med versal är de dagar bara när raden saknar annan veckodag.
    $dayName = $W . '(?<!\bmed\s)(?<!\bhos\s)(?:på\s+)?(nästa\s+)?';
    $notName = '(?!(?-i:Tor|Sön)' . $E . ')';
    $to = '\s?(?:-|–|till)\s?';
    $and = '\s?(?:&|\+|och|samt|eller)\s?';
    $sep = '(?:' . $to . '|' . $and . ')';
    foreach ([
        '\d{4}-\d{2}-\d{2}' . $sep . '\d{4}-\d{2}-\d{2}',
        '\d{1,2}(?:\/\d{1,2})?' . $sep . '(?:den\s+)?\d{1,2}\/\d{1,2}',
        '\d{1,2}(?:\s+' . $month . ')?' . $sep . '(?:den\s+)?\d{1,2}\s+' . $month,
    ] as $span) {
        if (preg_match('/' . $W . '(?<!\d[:.\-–\/])' . $span . $E . '/iu', $rest) === 1) {
            throw new InvalidArgumentException(FLOW_CAL_QUICK_SPAN);
        }
    }
    // «3 mån» är månader efter «garanti» med flera, över 23, eller när raden har en annan dag. Annars är «möte 10 mån» måndag kl 10.
    $mon = '(?<!\d[\-–:.,\/])(?<!\bkl\s)(?<!\bkl\.\s)(?<!\bklockan\s)' . $W . '%s\s?mån' . $E . '(?!\s*(?:den\s+)?\d{1,2}(?:\/|\s+' . $month . $E . '))';
    $keep('/\b(?:garanti\p{L}*|efter|var|i)\s+\K' . sprintf($mon, '\d{1,3}') . '/');
    $keep('/' . sprintf($mon, '(?:2[4-9]|[3-9]\d|\d{3})') . '/');
    // «Tor» och «Sön» med versal är namn i en uppräkning: «Tor, fre 10».
    if (preg_match('/' . $dayName . $dayList . $to . '(?:på\s+)?' . $dayList . '/iu', $rest) === 1
        || preg_match('/' . $dayName . $notName . $dayList . '(?:' . $and . '|\s?[,\/]\s?)(?:på\s+)?' . $notName . $dayList . '/iu', $rest) === 1) {
        throw new InvalidArgumentException(FLOW_CAL_QUICK_SPAN);
    }
    $anyMon = '/(?<!\bom\s)' . sprintf($mon, '\d{1,2}') . '/';
    $other = (string) preg_replace($anyMon . 'iu', ' ', $rest);
    if (preg_match('/' . $dayName . $notName . $dayList . '|' . $W . '(?:i\s?dag|i\s?morgon|i\s?morron|imorrn|i?\s?övermorgon|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}|\d{1,2}\s+' . $month . ')' . $E . '/iu', $other) === 1) {
        $keep($anyMon);
    }
    $gap = " \x01 ";
    $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'maj' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'dec' => 12];
    $date = static function (int $mon, int $d) use ($today): ?DateTimeImmutable {
        $y = (int) $today->format('Y');
        foreach ([$y, $y + 1, $y + 2, $y + 3, $y + 4] as $year) { // 29 februari kan ligga några år bort
            if (checkdate($mon, $d, $year) && ($dt = $today->setDate($year, $mon, $d)) >= $today) {
                return $dt;
            }
        }

        return null;
    };
    // Veckodag med «nästa vecka» eller «om N veckor» är den dagen i kalendervecka +1 eller +N, oavsett vilken dag raden skrivs.
    $nextWeek = $take('/' . $W . '(?:i\s+)?nästa\s+veckas?' . $E . '/') !== null;
    $weeks = $nextWeek ? 1 : 0;
    $days = null;
    if (!$nextWeek && ($m = $take('/' . $W . 'om\s+(\d{1,2}|en|' . implode('|', array_keys($words)) . ')\s+(dag|dagar|vecka|veckor|mån|månad|månader)' . $E . '/'))) {
        $n = (int) ((['en' => '1'] + $words)[mb_strtolower($m[1])] ?? $m[1]);
        $days = match (mb_strtolower($m[2])[0]) {
            'v' => 7 * $n,
            'm' => (int) $today->diff($today->modify('+' . $n . ' months'))->days,
            default => $n,
        };
        $weeks = $days % 7 === 0 ? intdiv($days, 7) : 0;
    }
    if ($m = $take('/' . $W . '(?:den\s+)?(\d{4})-(\d{2})-(\d{2})' . $E . '/')) {
        $day = checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $today->setDate((int) $m[1], (int) $m[2], (int) $m[3]) : null;
    } elseif ($m = $take('/' . $W . '(?:den\s+)?(\d{1,2})\/(\d{1,2})' . $E . '/')) {
        $day = $date((int) $m[2], (int) $m[1]);
    } elseif ($m = $take('/' . $W . '(?:den\s+)?(\d{1,2})\s+' . $month . $E . '/')) {
        $day = $date($months[mb_strtolower($m[2])], (int) $m[1]);
    } elseif ($m = $take('/' . $W . 'den\s+(\d{1,2})(?:e|:e)?' . $E . '/')) {
        for ($i = 0; $i < 62 && $day === null; $i++) {
            $try = $today->modify('+' . $i . ' days');
            $day = (int) $try->format('j') === (int) $m[1] ? $try : null;
        }
    } elseif ($take('/' . $W . 'i?\s?övermorgon' . $E . '/')) {
        $day = $today->modify('+' . (2 + 7 * $weeks) . ' days');
    } elseif ($take('/' . $W . '(?:i\s?morgon|i\s?morron|imorrn)' . $E . '/')) {
        $day = $today->modify('+' . (1 + 7 * $weeks) . ' days');
    } elseif ($take('/' . $W . 'i\s?dag' . $E . '/')) {
        $day = $today->modify('+' . (7 * $weeks) . ' days');
    } elseif ($days !== null && $weeks === 0) {
        $day = $today->modify('+' . $days . ' days');
    } elseif ($m = $take('/' . $dayName . $notName . $dayList . '/') ?? $take('/' . $dayName . $dayList . '/')) {
        $iso = array_search(mb_substr(mb_strtolower($m[2]), 0, 3), [1 => 'mån', 'tis', 'ons', 'tor', 'fre', 'lör', 'sön'], true);
        $nowIso = (int) $today->format('N');
        if ($m[1] !== '' || $weeks > 0) {
            $day = $today->modify('+' . (7 * max(1, $weeks) - $nowIso + $iso) . ' days');
        } else {
            $weekday = true;
            $day = $today->modify('+' . (($iso - $nowIso + 7) % 7) . ' days');
        }
    } elseif ($nextWeek) {
        $day = $today->modify('next monday');
    } elseif ($days !== null) {
        $day = $today->modify('+' . $days . ' days');
    } else {
        $day = $today;
        $weekday = null; // ingen dag angiven: idag, eller imorgon när tiden har passerat
    }
    // «tisdag 13/1» och «13/1 tisdag»: datumet gäller, veckodagen intill hör inte till namnet eller rubriken.
    $take('/' . $dayName . $notName . $dayList . '(?=\s*,?\s*\x01)/') ?? $take('/\x01\s*,?\s*\K' . $dayName . $notName . $dayList . '/');
    $gap = ' ';
    if ($day === null) {
        return null; // ett datum som inte finns, till exempel 31/2
    }

    $length = 0;
    $in = null; // «om 2 timmar» räknas från nu. Med en annan dag angiven är det längden.
    if ($m = $take('/' . $W . 'om\s+(?:(\d{1,3}|en|' . implode('|', array_keys($words)) . ')\s?(h|tim|timme|timmar|min|minuter)|en\s+halv\s?timme)' . $E . '/')) {
        $length = $m[1] === '' ? 30 : (int) ((['en' => '1'] + $words)[mb_strtolower($m[1])] ?? $m[1]) * (str_starts_with(mb_strtolower($m[2]), 'm') ? 1 : 60);
        if ($weekday === null || $day == $today) {
            $in = $now->setTimestamp((int) ceil(($now->getTimestamp() + $length * 60) / 1800) * 1800);
            $length = 0;
        }
    }
    if ($m = $take('/' . $W . '(\d{1,2})(?:[.,](\d))?\s?(?:h|tim|timme|timmar)' . $E . '/')) {
        $length = (int) round(((int) $m[1] + (int) $m[2] / 10) * 60);
    } elseif ($m = $take('/' . $W . '(\d{1,3})\s?(?:min|minuter)' . $E . '/')) {
        $length = (int) $m[1];
    }
    $clock = static function (string $h, string $min): ?int {
        if ((int) $h > 23 || (int) $min > 59) {
            return null;
        }
        $hour = strlen($h) === 1 && (int) $h >= 1 && (int) $h <= 6 ? (int) $h + 12 : (int) $h;

        return $hour * 60 + (int) $min;
    };
    // «halv 3» och «halv tre» skrivs om till 14:30, så att alla former nedan («kl halv 3», «halv 3-4», «9 till halv 11») läser det.
    $rest = (string) preg_replace_callback('/' . $W . 'halv\s*(\d{1,2}|' . implode('|', array_keys($words)) . ')' . $E . '(?![:.]\d)/iu', static function (array $m) use ($clock, $words): string {
        $min = $clock($words[mb_strtolower($m[1])] ?? $m[1], '');

        return $min === null || $min < 30 ? $m[0] : sprintf('%02d:%02d', intdiv($min - 30, 60), ($min - 30) % 60);
    }, $rest);
    $allDay = $take('/' . $W . '(?:heldag|hela\s+dagen)' . $E . '/') !== null;
    if ($allDay && (int) $day->format('N') > 5) {
        throw new InvalidArgumentException('Heldag går bara att boka måndag till fredag. Skriv ett klockslag, till exempel «lör 9-16».');
    }
    $start = null;
    $end = null;
    // Bara gemener och utan bindestreck: «EM i fotboll» och «em-final» är rubriker.
    $fm = '(?-i:fm)(?!-)';
    $em = '(?-i:em)(?!-)';
    $gap = " \x01 "; // dagsdelen direkt efter klockslaget hittas nedan
    // Bara riktiga klockslag matchar: ett annat tal får stå kvar i rubriken, hela.
    $H = '([01]?\d|2[0-3])';
    $M = '([0-5]\d)';
    $T = $H . '(?:[:.]' . $M . ')?';
    $E = '(?![\p{L}\p{N}]|[:.,]\d)';
    $alone = '(?<!\d[\-–:.,])';
    // Antal är inte klockslag: efter «om», «gällande» med flera, eller före ett ord i plural («3 fönster»).
    // shortcut: plural känns igen på ändelsen eller ordlistan, och verb («tis 10 byter säkring») på $verb; bygg ut listorna när ett vanligt ord saknas.
    $notAfter = '(?<!\bom\s)(?<!\bgällande\s)(?<!\bangående\s)(?<!\bavseende\s)(?<!\bang\s)(?<!\bang\.\s)(?<!\bför\s)(?<!\bmed\s)';
    $range = $T . $to . $T . $E;
    $single = $alone . $H . $E . '(?!' . $to . '\d)'; // inte början på ett intervall som redan räknats som antal
    // «2-3 uttag» är ett antal. Direkt efter dagen, eller när annan tid saknas, är ett intervall från 7 en tid: «9-11 installerar laddbox».
    $few = '(?![1-6]' . $to . '\d{1,2}' . $plural . ')';
    if ($in !== null) {
        $day = $in->setTime(0, 0);
        $start = (int) $in->format('G') * 60 + (int) $in->format('i');
        $weekday = false;
    } elseif (($m = $take('/' . $W . 'kl\.?\s*' . $range . '/')) === null && ($k = $take('/' . $W . 'kl\.?\s*' . $T . $E . '/')) !== null) {
        $start = $clock($k[1], $k[2]);
    } elseif ($m ??= $take('/\x01\s*\K' . $few . $range . '/') // direkt efter dagen
        ?? $take('/' . $W . $notAfter . '(?!\d{1,2}' . $to . '\d{1,2}' . $plural . ')' . $range . '/')) {
        $start = $clock($m[1], $m[2]);
        $end = $clock($m[3], $m[4]);
    } elseif ($m = $take('/' . $W . $alone . $H . '[:.]' . $M . $E . '/')
        ?? $take('/\x01\s*\K(?!\d{1,2}' . $plural . ')' . $single . '/') // direkt efter dagen
        ?? $take('/' . $W . $notAfter . $alone . $H . '(?=\s*\x01)/') // direkt före dagen
        ?? $take('/^.*' . $W . $notAfter . '\K' . $single . '(?!' . $plural . ')/')) { // annars radens sista som inte är ett antal
        $start = $clock($m[1], $m[2] ?? '');
    } elseif ($m = $take('/' . $W . $notAfter . $few . $range . '/')) {
        $start = $clock($m[1], $m[2]);
        $end = $clock($m[3], $m[4]);
    } elseif ($take('/' . $W . '(?:på\s+)?(?:förmiddag(?:en)?|' . $fm . ')' . $E . '/')) {
        $start = 540;
    } elseif ($take('/' . $W . '(?:på\s+)?(?:eftermiddag(?:en)?|' . $em . ')' . $E . '/')) {
        $start = 780;
    } elseif ($take('/' . $W . '(?:på\s+|i\s?)?kväll(?:en)?' . $E . '/')) {
        $start = 1080;
    } elseif ($take('/\x01\s*\K(?:på\s+)?morgon(?:en)?' . $E . '/') ?? $take('/' . $W . 'på\s+morgonen' . $E . '/')) {
        $start = 480;
    } elseif (preg_match('/' . $W . '(frukost|lunch)/iu', $rest, $m) === 1) {
        $start = mb_strtolower($m[1]) === 'lunch' ? 720 : 480;
    }
    // «halv 8 på kvällen», «kl 3 på eftermiddagen», «7 em», «em 7»: dagsdelen intill styr förmiddag eller eftermiddag och hör inte till rubriken.
    if ($start !== null && ($m = $take('/\x01\s*\K(?:på\s+|i\s?)?((?:morgon|förmiddag|eftermiddag|kväll)(?:en)?|' . $fm . '|' . $em . ')' . $E . '/')
        ?? $take('/' . $W . 'i\s?(kväll)' . $E . '/')
        ?? $take('/' . $W . '(?:på\s+)?(' . $fm . '|' . $em . ')(?=\s*\x01)/'))) {
        $late = in_array(mb_strtolower($m[1]), ['eftermiddag', 'eftermiddagen', 'kväll', 'kvällen', 'em'], true);
        $shift = static fn (?int $t): ?int => $t === null ? null : ($late && $t < 720 ? $t + 720 : (!$late && $t >= 780 ? $t - 720 : $t));
        $start = $shift($start);
        $end = $shift($end);
    }
    $start = min(1350, (int) (round(($start ?? 540) / 30) * 30)); // senaste start 22:30 så en timme ryms före midnatt
    $end = $end !== null && $end > $start ? (int) (round($end / 30) * 30) : $start + (int) (ceil(max(60, $length) / 30) * 30);
    $end = min(1410, max($start + 60, $end));
    $at = static fn (DateTimeImmutable $d, int $min): DateTimeImmutable => $d->setTime(intdiv($min, 60), $min % 60);
    if (!$allDay && $weekday !== false && $at($day, $start) < $now && $day == $today) {
        $day = $day->modify($weekday === true ? '+7 days' : '+1 day');
    }

    // Kantrensning med /u: trim() räknar byte och skulle kapa tecken som slutar som «–».
    $title = (string) preg_replace(['/[\s\x01]+/u', '/\s*,(?:\s*,)*/', '/(?:\s+(?:på|kl|vid|den|i|till))+\s*$/iu', '/^[\s,.;:\-–]+|[\s,.;:\-–]+$/u'], [' ', ',', '', ''], $rest);
    $name = '';
    if (preg_match('/(?:^|\s)(?:med|hos)\s+(?!\p{Co}|\d|(?:' . implode('|', array_keys($words)) . ')\s)(.+?)(?=\s+(?:om|för|på|angående|ang|gällande|avseende|i|hos|med)\s|\s+(?:tel|telefon|tfn|mobil|mob)' . $E . '|\s+\p{Co}|\s*[,.;]|$)/iu', $title, $m) === 1) {
        $name = trim($m[1]);
    } elseif ($title !== '' && preg_match('/^\p{Lu}[\p{L}\-]+(?:\s+\p{Lu}[\p{L}\-]+){0,2}$/u', $title) === 1) {
        $name = $title; // «Anna Berg tis 14»
        $title = '';
    }
    $title = strtr($title, $kept);

    return [
        'title' => $title === '' ? '' : mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1),
        'name' => $name,
        'address' => $address,
        'postal' => $postal,
        'city' => $city === '' ? '' : mb_strtoupper(mb_substr($city, 0, 1)) . mb_substr($city, 1),
        'starts' => $allDay ? $day->format('Y-m-d\T00:00') : $at($day, $start)->format('Y-m-d\TH:i'),
        'ends' => $allDay ? $day->modify('+1 day')->format('Y-m-d\T00:00') : $at($day, $end)->format('Y-m-d\TH:i'),
        'all_day' => $allDay,
    ];
}

/** Svaret för ?intent=calendar-quick: ifyllt bokningsutkast (seed) och kontakter att välja på. Sparar inget. @return array<string,mixed> */
function flow_calendar_quick_payload(FlowStore $store, string $text, ?DateTimeImmutable $now = null): array
{
    $p = flow_calendar_quick_parse(mb_substr($text, 0, 200), $now ?? flow_clock_now());
    if ($p === null) {
        return ['ok' => true, 'seed' => null, 'when' => '', 'hits' => []];
    }
    $hits = [];
    foreach ($p['name'] !== '' ? flow_search_reminder_names($store, $p['name'], flow_selected_company()) : [] as $h) {
        $key = trim((string) ($h['contact_id'] ?? '')) ?: mb_strtolower($h['name'] . '|' . $h['email']);
        $hits[$key] ??= [
            'contact_id' => (string) ($h['contact_id'] ?? ''), 'name' => (string) $h['name'], 'email' => (string) $h['email'], 'phone' => (string) $h['phone'],
            'address' => (string) ($h['address'] ?? ''), 'postal' => (string) ($h['postal'] ?? ''), 'city' => (string) ($h['city'] ?? ''),
        ];
    }
    $hits = array_values($hits);
    $exact = array_values(array_filter($hits, static fn (array $h): bool => mb_strtolower($h['name']) === mb_strtolower($p['name'])));
    // Sökningen träffar även delar av ord, e-post och adress: en ensam träff väljs bara när det skrivna är hela ord i namnet.
    $whole = '/(?<![\p{L}\p{N}])' . preg_quote($p['name'], '/') . '(?![\p{L}\p{N}])/iu';
    $pick = count($hits) === 1 && preg_match($whole, $hits[0]['name']) === 1 ? $hits[0] : (count($exact) === 1 ? $exact[0] : null);
    $seed = ['id' => 0, 'notes' => $p['title'], 'starts' => $p['starts'], 'ends' => $p['ends'], 'assignee' => ''] + ($pick ?? ['name' => $p['name']]);
    if ($hits === [] && $p['name'] !== '' && ($who = flow_resolve_person_name($p['name'], flow_selected_company())) !== null) {
        $seed['assignee'] = $who; // en kollega, inte en kund
        $seed['name'] = '';
    }
    if ($p['address'] !== '' || $p['postal'] !== '') {
        $seed = ['address' => $p['address'], 'postal' => $p['postal'], 'city' => $p['city']] + $seed;
    }

    return [
        'ok' => true,
        'seed' => $seed,
        'when' => flow_calendar_when_label(str_replace('T', ' ', $p['starts']) . ':00', str_replace('T', ' ', $p['ends']) . ':00'),
        'hits' => $pick === null ? array_slice($hits, 0, 5) : [],
    ];
}

/** Bokningen, eller ett tillfälle i en serie, med kundens kontakt i contact_id ('' om ingen). Null om den inte finns eller inte får ses. @return array<string,mixed>|null */
function flow_calendar_prep_row(FlowStore $store, int $id, int $seriesId = 0, string $occ = ''): ?array
{
    if ($seriesId > 0) {
        try {
            $series = flow_series_load($store, $seriesId);
            $hit = flow_series_assert_occurrence($store, $series, $occ);
        } catch (InvalidArgumentException) {
            return null;
        }
        $row = flow_series_row($series, $hit['exc'], $occ, $hit['n']);
        // Ändras kunden för en gång sparas bara namn och e-post i undantaget: seriens kontakt gäller då inte.
        if (isset($hit['exc']) && !isset($hit['exc']['contact_id']) && (isset($hit['exc']['email']) || isset($hit['exc']['customer_name']))) {
            $row['contact_id'] = '';
        }
    } else {
        $row = $id > 0 ? flow_get_booking($store, $id) : null;
    }
    if (!is_array($row) || !flow_company_allowed((string) flow_booking_company($row))) {
        return null;
    }
    $row['contact_id'] = trim((string) ($row['contact_id'] ?? ''));
    if ($row['contact_id'] === '') {
        $row['contact_id'] = (string) (flow_booking_contact_by_email((string) ($row['email'] ?? ''))['contact_id'] ?? '');
    }

    return $row;
}

/**
 * Mötesförberedelse: kontakten, senaste mejl, öppna affärer, anteckningar och tidigare bokningar. Samma behörighet och frågor som
 * kontaktkortets tidslinje (flow_kontakt_get, repositoryna). Begränsad roll får inget: den når inte Inkorg och Affärer.
 *
 * $occ är seriegångens datum (data-occ), så en ändrad gång visar sin egen kund.
 *
 * @return array<string,mixed>|null null när bokningen inte finns eller hör till ett bolag användaren saknar
 */
function flow_calendar_prep_payload(FlowStore $store, int $id, int $seriesId = 0, string $occ = ''): ?array
{
    $empty = ['ok' => true, 'contact' => null, 'mejl' => [], 'affarer' => [], 'anteckningar' => [], 'bokningar' => [], 'interna' => []];
    if (flow_restricted_is_limited()) {
        return $empty;
    }
    $row = flow_calendar_prep_row($store, $id, $seriesId, $occ);
    if ($row === null) {
        return null;
    }
    require_once dirname(__DIR__) . '/notes_store.php';
    $empty['interna'] = flow_notes_booking_rows($seriesId > 0 ? ['id' => 0, 'series' => $seriesId, 'occ' => $occ] : ['id' => $id, 'series' => 0, 'occ' => '']);
    $cid = $row['contact_id'];
    $contact = $cid !== '' ? flow_kontakt_get($cid) : null;
    if ($contact === null || !$store instanceof FlowPdoStore) {
        return $empty;
    }
    require_once dirname(__DIR__) . '/contacts/ContactNotes.php';
    require_once dirname(__DIR__) . '/kontakter/tidslinje.php';
    require_once dirname(__DIR__) . '/deals/domain.php';
    flow_kontakt_senast_load();
    $pdo = $store->pdo();
    $before = substr((string) ($row['starts_at'] ?? ''), 0, 19) ?: flow_now();
    $load = static function (string $typ, callable $rows, int $max): array {
        try {
            $list = $rows();
        } catch (Throwable $e) {
            error_log('calendar prep ' . $typ . ' ' . $e::class);

            return [];
        }
        $out = [];
        foreach ($list as $r) {
            $ev = count($out) < $max ? flow_kontakt_tidslinje_rad($typ, $r) : null;
            if ($ev !== null) {
                $out[] = [
                    'title' => $typ === 'anteckning' ? $ev['sub'] : (string) preg_replace('/^(?:Mejl|Affär|Bokning): /u', '', $ev['title']),
                    'sub' => $typ === 'anteckning' ? '' : $ev['sub'],
                    'when' => flow_calendar_sv_date(substr($ev['at'], 0, 10)),
                    'href' => $ev['href'],
                ];
            }
        }

        return $out;
    };
    $view = flow_contacts_sole_view_from_contact($contact);

    return [
        'contact' => [
            'name' => (string) ($view['name'] ?? '') ?: 'Kontakt',
            'sub' => implode(' · ', array_filter([(string) ($view['city'] ?? ''), (string) ($view['phone'] ?? ''), (string) ($view['email'] ?? '')])),
            'href' => flow_kontakt_page_url($cid),
        ],
        'mejl' => $load('mejl', static fn (): array => flow_inbox_threads($pdo)->timelineRowsForContact($cid, null, 3), 3),
        'affarer' => flow_deals_enabled() ? $load('affar', static fn (): array => array_map(
            static fn (array $d): array => $d + ['ev_at' => $d['updated_at'] ?? ''],
            array_filter(flow_deal_contact_card_rows($pdo, $cid, 20)['rows'], static fn (array $d): bool => ($d['status'] ?? '') === 'open')
        ), 3) : [],
        'anteckningar' => $load('anteckning', static fn (): array => flow_kontakt_notes_timeline($pdo, $cid, null, 3), 3),
        'bokningar' => $load('bokning', static fn (): array => array_filter(
            flow_booking_repository($pdo)->timelineRowsForContact($cid, ['at' => $before, 'id' => null, 'incl' => false], 4),
            static fn (array $b): bool => (int) $b['id'] !== $id
        ), 3),
    ] + $empty;
}
