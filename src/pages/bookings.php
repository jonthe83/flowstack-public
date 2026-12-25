<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/ikk_ui.php';
/** @var DateTimeImmutable $monday */
/** @var int $weekOffset */
/** @var array $bookings */
/** @var array $selectedInstallers */
/** @var string|null $flash */
/** @var string|null $error */
/** @var array|null $fromReminder */

if (!function_exists('flow_icon')) {
    function flow_icon(string $name): string
    {
        $paths = [
            'clock' => '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
            'person' => '<circle cx="12" cy="8" r="3.2"/><path d="M5.5 19c.8-3.4 3.3-5 6.5-5s5.7 1.6 6.5 5"/>',
            'mail' => '<rect x="4" y="6.5" width="16" height="11" rx="1.5"/><path d="M5 8l7 5 7-5"/>',
            'phone' => '<path d="M8 4.5h2.2l1 3.2-1.6 1a11 11 0 005.7 5.7l1-1.6 3.2 1V18a1.4 1.4 0 01-1.5 1.5C9.6 19.2 4.8 14.4 4.5 6A1.4 1.4 0 016 4.5z"/>',
            'pin' => '<path d="M12 21s6-5.2 6-10a6 6 0 10-12 0c0 4.8 6 10 6 10z"/><circle cx="12" cy="11" r="2"/>',
            'note' => '<path d="M7 6h10M7 11h10M7 16h6"/>',
            'people' => '<circle cx="9" cy="8" r="2.4"/><circle cx="16" cy="8.5" r="2"/><path d="M4.5 18c.6-2.6 2.4-4 4.5-4s3.9 1.4 4.5 4M14 14.2c1.8 0 3.3 1 3.9 3.3"/>',
            'repeat' => '<path d="M17 2l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
            'tag' => '<path d="M12 4.5h6.5V11L12.2 17.3a2 2 0 01-2.8 0l-2.7-2.7a2 2 0 010-2.8z"/><circle cx="16" cy="8.2" r="1"/>',
        ];
        $d = $paths[$name] ?? $paths['note'];

        return '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
    }
}

$flowCalendarSeed = null;
if (!empty($flowCalendarInline) && isset($store) && $store instanceof FlowStore) {
    flow_calendar_share_reads(true);
    if (flow_booking_view() === 'list') {
        $flowCalendarSeed = flow_calendar_list_payload($store);
        $bookings = [];
    } else {
        $flowInlineWin = flow_calendar_visible_window();
        $flowInlineLoaded = flow_calendar_loaded_bookings($store, $flowInlineWin['rangeFrom'], $flowInlineWin['rangeTo']);
        flow_calendar_remember_rows($flowInlineLoaded['rows']);
        flow_calendar_warm_contacts($flowInlineLoaded['rows']);
        $bookings = $flowInlineLoaded['rows'];
        $flowCalendarSeed = flow_calendar_bookings_body(
            $flowInlineLoaded['rows'],
            $flowInlineWin['monday'],
            (bool) $flowInlineWin['monthView']
        );
    }
}

$tz = new DateTimeZone(date_default_timezone_get());
// Samma klocka som listans fönster. Utan den är «idag» väggtiden.
$calNow = $GLOBALS['_FLOW_CAL_NOW'] ?? null;
$today = $calNow instanceof DateTimeImmutable
    ? $calNow->setTimezone($tz)->setTime(0, 0)
    : flow_clock_now()->setTime(0, 0);
$whoFilter = flow_booking_who_filter();
$jobFilter = flow_booking_job_filter();
$company = flow_selected_company();
$monthView = flow_booking_view() === 'month';
$dayView = flow_booking_view() === 'day';
$listView = flow_booking_view() === 'list';
$listRange = $listView ? flow_calendar_list_range() : '';
$focusDay = $dayView ? flow_calendar_focus_day() : null;
// Dagvyn: bara heldagar som tacker fokusdagen, i dagens enda kolumn.
// Samma regel som klientens mjuka navigering (paintPayload).
$flowDayAllday = static function (?array $place) use ($focusDay, $monday): ?array {
    if (!$place || !($focusDay instanceof DateTimeImmutable)) {
        return $place;
    }
    $dayCol = 2 + (int) round(($focusDay->setTime(12, 0)->getTimestamp() - $monday->setTime(12, 0)->getTimestamp()) / 86400);
    $start = (int) ($place['col'] ?? 0);
    $span = (int) ($place['span'] ?? 1);
    if ($start < 1 || $dayCol < $start || $dayCol >= $start + $span) {
        return null;
    }
    return ['col' => 2, 'span' => 1];
};
$fromReminder = is_array($fromReminder ?? null) ? $fromReminder : null;
$monthDate = $monday->modify('first day of this month')->setTime(0, 0);
$monthMondays = flow_mondays_in_month((int) $monthDate->format('Y'), (int) $monthDate->format('n'));
if ($monthMondays === []) {
    $monthMondays = [$monday];
}
$monthFrom = $monthMondays[0];
$monthTo = end($monthMondays)->modify('+5 days');
$outlookEvents = is_array($outlookEvents ?? null) ? array_values($outlookEvents) : [];
$passedBookings = is_array($bookings ?? null) ? $bookings : [];
$companyRows = flow_filter_bookings_for_company($passedBookings, $company);
$officeRows = is_array($officeBookings ?? null) ? $officeBookings : $companyRows;
$bookings = flow_filter_bookings($companyRows, $whoFilter, $jobFilter);
$cols = $monthView || $dayView ? 5 : flow_calendar_week_cols();
if ($outlookEvents !== [] && flow_calendar_include_outlook($jobFilter)) {
    $prepared = flow_calendar_prepare_visible($bookings, $officeRows, $outlookEvents);
    $bookings = $prepared['bookings'];
    $outlookEvents = $prepared['outlook'];
} else {
    $outlookEvents = [];
}
$byDay = [];
$allDayRows = [];
$outlookAllDay = [];
$outlookByDay = [];
foreach ($bookings as $row) {
    if (flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at'])) {
        $place = $flowDayAllday(flow_booking_allday_placement((string) $row['starts_at'], (string) $row['ends_at'], $monday, $cols));
        if ($place) {
            $allDayRows[] = ['row' => $row, 'place' => $place];
        }
        continue;
    }
    foreach (flow_booking_day_keys((string) $row['starts_at'], (string) $row['ends_at']) as $key) {
        $byDay[$key][] = $row;
    }
}

$days = [];
if ($focusDay instanceof DateTimeImmutable) {
    $days[] = $focusDay;
} else {
    for ($i = 0; $i < $cols; $i++) {
        $days[] = $monday->modify('+' . $i . ' days');
    }
}
foreach ($outlookEvents as $event) {
    if (!empty($event['all_day'])) {
        $place = $flowDayAllday(flow_booking_allday_placement((string) $event['starts_at'], (string) $event['ends_at'], $monday, $cols));
        if ($place) {
            $outlookAllDay[] = ['event' => $event, 'place' => $place];
        }
        continue;
    }
    foreach ($days as $day) {
        $place = flow_booking_grid_placement((string) $event['starts_at'], (string) $event['ends_at'], $day);
        if ($place) {
            $outlookByDay[$day->format('Y-m-d')][] = ['event' => $event, 'place' => $place];
        }
    }
}
$allDayPack = [];
foreach ($allDayRows as $idx => $item) {
    $allDayPack[] = [
        'key' => 'b' . $idx,
        'start' => (int) $item['place']['col'],
        'end' => (int) $item['place']['col'] + (int) $item['place']['span'],
    ];
}
foreach ($outlookAllDay as $idx => $item) {
    $allDayPack[] = [
        'key' => 'o' . $idx,
        'start' => (int) $item['place']['col'],
        'end' => (int) $item['place']['col'] + (int) $item['place']['span'],
    ];
}
$allDayLanes = flow_calendar_pack_lanes($allDayPack);
$allDayPacked = 0;
foreach ($allDayLanes as $lane) {
    $allDayPacked = max($allDayPacked, (int) $lane['lane'] + 1);
}
// Alltid en tom rad under bokade heldagar (0 bokningar → 1 rad).
$allDayRowsCount = $allDayPacked + 1;

$timedByDay = [];
foreach ($days as $day) {
    $key = $day->format('Y-m-d');
    $list = [];
    $pack = [];
    foreach ($byDay[$key] ?? [] as $idx => $row) {
        $place = flow_booking_grid_placement((string) $row['starts_at'], (string) $row['ends_at'], $day);
        if (!$place) {
            continue;
        }
        $id = 'b' . $idx;
        $list[] = ['kind' => 'booking', 'key' => $id, 'row' => $row, 'place' => $place];
        $pack[] = ['key' => $id, 'start' => (int) $place['row'], 'end' => (int) $place['row'] + (int) $place['span']];
    }
    foreach ($outlookByDay[$key] ?? [] as $idx => $item) {
        $id = 'o' . $idx;
        $list[] = ['kind' => 'outlook', 'key' => $id, 'event' => $item['event'], 'place' => $item['place']];
        $pack[] = ['key' => $id, 'start' => (int) $item['place']['row'], 'end' => (int) $item['place']['row'] + (int) $item['place']['span']];
    }
    $lanes = flow_calendar_pack_lanes($pack);
    foreach ($list as $i => $entry) {
        $list[$i]['lane'] = $lanes[$entry['key']] ?? ['lane' => 0, 'lanes' => 1, 'overlap' => false];
    }
    $timedByDay[$key] = flow_calendar_split_lanes($list);
}

// Före 07 / efter 17 ligger i JSON-vågen. Utan samma rader i HTML:en
// saknas en bokning som slutar 00:00 efter omladdning och syns efter klick.
$flowOutside = ['early' => [], 'late' => []];
if (!$monthView && !$listView) {
    $flowOutside = flow_calendar_outside_hours($bookings, $outlookEvents, $days);
}
$flowEarly = is_array($flowOutside['early'] ?? null) ? $flowOutside['early'] : [];
$flowLate = is_array($flowOutside['late'] ?? null) ? $flowOutside['late'] : [];

$clockSlots = flow_calendar_slots($monday);
$friday = $monday->modify('+4 days');
$weekLabel = flow_week_range_label($monday);
$navLabel = $monthView ? flow_month_label($monthDate) : $weekLabel;
if ($focusDay instanceof DateTimeImmutable) {
    $navLabel = flow_calendar_sv_date($focusDay->format('Y-m-d'), true);
}
if ($listView) {
    $navLabel = flow_calendar_list_next_label($today);
}
$prevMonth = $monthDate->modify('-1 month');
$nextMonth = $monthDate->modify('+1 month');
$prevMonthMonday = flow_month_anchor_monday((int) $prevMonth->format('Y'), (int) $prevMonth->format('n'));
$nextMonthMonday = flow_month_anchor_monday((int) $nextMonth->format('Y'), (int) $nextMonth->format('n'));
$prevHref = $monthView
    ? flow_bookings_url(['w' => flow_week_offset_for_monday($prevMonthMonday)])
    : flow_bookings_url(['w' => $weekOffset - 1]);
$nextHref = $monthView
    ? flow_bookings_url(['w' => flow_week_offset_for_monday($nextMonthMonday)])
    : flow_bookings_url(['w' => $weekOffset + 1]);
$prevAria = $monthView ? 'Föregående månad' : 'Föregående vecka';
$nextAria = $monthView ? 'Nästa månad' : 'Nästa vecka';
if ($focusDay instanceof DateTimeImmutable) {
    $prevHref = flow_bookings_url(['d' => flow_calendar_weekday_step($focusDay, -1)->format('Y-m-d')]);
    $nextHref = flow_bookings_url(['d' => flow_calendar_weekday_step($focusDay, 1)->format('Y-m-d')]);
    $prevAria = 'Föregående dag';
    $nextAria = 'Nästa dag';
}
if ($listView) {
    // Lista räknar från idag. Pilarna stannar på samma lista.
    $prevHref = flow_bookings_url(['view' => 'list', 'range' => 'next']);
    $nextHref = $prevHref;
    $prevAria = 'Från idag';
    $nextAria = $prevAria;
}
// En vyväljare: Månad, Vecka, Dag och Lista. Idag hoppar till nu.
$monthHref = flow_bookings_url(['view' => 'month', 'w' => $monthView ? 0 : $weekOffset]);
$weekHref = flow_bookings_url(['view' => '', 'w' => ($monthView || $dayView || $listView) ? $weekOffset : 0]);
$dayHref = flow_bookings_url(['view' => 'day', 'd' => flow_calendar_weekday_step($today, 0)->format('Y-m-d')]);
$redDays = flow_calendar_red_days($monthView ? $monthFrom : $monday, $monthView ? $monthTo : $monday->modify('+' . ($cols - 1) . ' days'));
$viewName = $monthView ? 'month' : ($dayView ? 'day' : ($listView ? 'list' : 'week'));
$listHref = flow_calendar_list_period_hrefs($weekOffset, $today)['next'];
$jumpToday = match ($viewName) {
    'month' => flow_bookings_url(['view' => 'month', 'w' => 0]),
    'day' => $dayHref,
    'list' => flow_bookings_url(['view' => 'list', 'range' => 'next']),
    default => flow_bookings_url(['view' => '', 'w' => 0]),
};
$phoneFrom = flow_calendar_phone_from($monday, $today);
$phoneLabel = flow_calendar_phone_label($monday, $phoneFrom);
$phonePrev = flow_calendar_phone_nav($monday, $today, $weekOffset, -1);
$phoneNext = flow_calendar_phone_nav($monday, $today, $weekOffset, 1);
$miniHtml = flow_calendar_mini_for_window($monday, $monthDate, $monthView, $focusDay, $today);
$filterCount = flow_calendar_filter_count();
$clearHref = flow_bookings_url(['who' => 'all', 'job' => 'all']);
$todayKey = $today->format('Y-m-d');
$searchValue = trim((string) ($_GET['q'] ?? ''));

// Veckologgen hämtas när den öppnas. Den håller inte sidans load.
$weekLog = [];

if (isset($store) && $store instanceof FlowStore) {
    $titleIds = [];
    foreach ($weekLog as $entry) {
        if (!is_array($entry) || trim((string) ($entry['title'] ?? '')) !== '') {
            continue;
        }
        $titleId = (int) ($entry['booking_id'] ?? 0);
        if ($titleId > 0) {
            $titleIds[$titleId] = $titleId;
        }
    }
    if ($titleIds !== []) {
        $titled = flow_bookings_by_ids($store, array_values($titleIds));
        foreach ($weekLog as $i => $entry) {
            if (!is_array($entry) || trim((string) ($entry['title'] ?? '')) !== '') {
                continue;
            }
            $logged = $titled[(int) ($entry['booking_id'] ?? 0)] ?? null;
            if (is_array($logged)) {
                $weekLog[$i]['title'] = flow_booking_title($logged);
            }
        }
    }
}

ob_start();
echo flow_error_html($error ?? null);
?>
<div class="cal-page is-<?= e($viewName) ?><?= $listView ? ' is-list' : '' ?>" data-js="cal-page"<?= flow_copy_attr() ?>>
<div class="cal-layout">
<aside class="cal-side" id="cal-side" data-js="cal-side" aria-label="Filter">
    <div class="cal-sheet-handle" aria-hidden="true"></div>
    <div class="cal-sheet-head">
        <h2>Filter</h2>
        <button type="button" class="cal-sheet-x" data-js="cal-filter-close" aria-label="Stäng">×</button>
    </div>
    <div data-js="cal-mini"><?= $miniHtml ?></div>
    <section class="cal-sec">
        <h3>Person</h3>
        <div class="cal-filter-people"><?= flow_calendar_people_checks_html() ?></div>
    </section>
<?php if (!flow_copy_core() || flow_ikk_bransch_on()): ?>
    <section class="cal-sec">
        <h3>Produkt</h3>
        <div class="cal-filter-products"><?= flow_calendar_job_checks_html() ?></div>
    </section>
<?php endif; ?>
    <section class="cal-sec cal-sec-search">
        <h3>Sök</h3>
        <div class="cal-search is-open" data-js="cal-search">
            <div class="cal-search-panel">
                <input class="cal-search-input" type="search" data-js="cal-search-q" placeholder="Sök bokning" autocomplete="off" spellcheck="false" enterkeyhint="search" aria-label="Sök bokning" value="<?= e($searchValue) ?>" data-flow-quick-for="kalender" data-flow-quick-url="<?= e(flow_url('index.php?p=sok')) ?>">
                <div class="flow-scope-chips" data-js="cal-search-scope" aria-label="Omfång för sökningen"></div>
                <?php
                // Snabblistan: bokningarna i det redan laddade fönstret ($bookings), senaste 30 dagarna. Länken söker på bokningens namn.
                require_once __DIR__ . '/../search/flow_search_quick.php';
                $quickRows = [];
                foreach ((array) ($bookings ?? []) as $qb) {
                    if (!is_array($qb)) {
                        continue;
                    }
                    $qt = flow_booking_title($qb);
                    $quickRows[] = ['id' => (string) ($qb['id'] ?? ''), 't' => $qt, 'r2' => '', 'phone' => '', 'href' => flow_bookings_url(['q' => $qt]), 'at' => (string) ($qb['starts_at'] ?? '')];
                }
                echo flow_search_quick_embed('kalender', 'Kalender', $quickRows, time());
                ?>
                <div class="cal-search-hits" data-js="cal-search-hits" hidden></div>
            </div>
        </div>
    </section>
<?php if (flow_copy_core()):
    require_once dirname(__DIR__) . '/calendar/smart.php';
    $bufferNow = flow_calendar_buffer(); ?>
    <section class="cal-sec cal-sec-buffer">
        <h3>Restid och buffert</h3>
        <label class="cal-buffer">
            <span>Extra tid mellan adresser</span>
            <select data-js="cal-buffer"<?= flow_restricted_is_limited() ? ' disabled' : '' ?>>
<?php foreach (FLOW_CAL_BUFFERS as $bufferMin): ?>
                <option value="<?= $bufferMin ?>"<?= $bufferMin === $bufferNow ? ' selected' : '' ?>><?= $bufferMin === 0 ? 'Ingen' : $bufferMin . ' min' ?></option>
<?php endforeach; ?>
            </select>
        </label>
        <p class="cal-buffer-note" data-js="cal-buffer-note" role="status">Restiden är en uppskattning ur postnummer. Gäller hela företaget.</p>
    </section>
<?php require_once dirname(__DIR__) . '/mail_calendar/Own.php';
    echo flow_mail_calendar_own_html(); ?>
<?php endif; ?>
    <section class="cal-sec cal-drag-help">
        <h3>Flytta bokning <span class="cal-drag-new">Nytt</span></h3>
        <p>Dra en bokning till en annan tid eller dag. Släpp för att flytta.</p>
        <p class="cal-drag-keys"><kbd>Esc</kbd> avbryter</p>
    </section>
    <div class="cal-side-foot">
        <a class="cal-rensa" data-js="cal-nav" href="<?= e($clearHref) ?>">Rensa</a>
        <button type="button" class="chip<?= flow_copy_core() ? '' : ' chip-primary' ?> cal-visa" data-js="cal-filter-close"><?= e(flow_copy('Visa', 'Visa bokningar')) ?></button>
    </div>
</aside>
<div class="cal-main">
<?php $GLOBALS['_FLOW_CAL_DUBBEL'] = []; ?>
<?php if (flow_copy_core()): ?><h1 class="cal-h1">Kalender</h1>
<p class="cal-sync"><?= flow_ikk_calendar_m365_on() ? 'Bokningar i Flowstack skickas till din Microsoft 365-kalender. Externa kalendrar visas skrivskyddade.' : 'Bokningarna finns i Flowstacks kalender.' ?></p>
<?php $dubbelN = 0;
if (!$monthView && !$listView) {
    $dubbelPairs = flow_calendar_double_bookings($bookings);
    $dubbelN = count($dubbelPairs);
    foreach ($dubbelPairs as $dp) {
        foreach ($dp as $dpId) {
            $GLOBALS['_FLOW_CAL_DUBBEL'][$dpId] = $GLOBALS['_FLOW_CAL_DUBBEL'][$dpId] ?? ($dpId === $dubbelPairs[0][0]);
        }
    }
} ?>
<?php if ($dubbelN > 0): ?><div class="cal-double" role="status">⚠ <?= (int) $dubbelN ?> dubbelbokning<?= $dubbelN > 1 ? 'ar' : '' ?> <a class="chip" href="#cal-dubbel-1">Visa</a></div><?php endif; ?>
<?php endif; ?>
<div class="week-nav">
    <div class="week-nav-row">
    <div class="week-nav-shift">
    <a class="icon-btn week-nav-prev" href="<?= e($prevHref) ?>" aria-label="<?= e($prevAria) ?>" data-js="cal-nav">‹</a>
    <a class="icon-btn week-nav-prev cal-phone-prev" href="<?= e($phonePrev['href']) ?>" aria-label="<?= e($phonePrev['aria']) ?>" data-js="cal-nav">‹</a>
    <span class="week-label"><?= e($navLabel) ?></span>
    <span class="cal-phone-label" data-js="cal-phone-label"><?= e($phoneLabel) ?></span>
    <a class="icon-btn week-nav-next" href="<?= e($nextHref) ?>" aria-label="<?= e($nextAria) ?>" data-js="cal-nav">›</a>
    <a class="icon-btn week-nav-next cal-phone-next" href="<?= e($phoneNext['href']) ?>" aria-label="<?= e($phoneNext['aria']) ?>" data-js="cal-nav">›</a>
    </div>
    <a class="chip week-today" href="<?= e($jumpToday) ?>" data-js="cal-nav">Idag</a>
    <div class="week-pick-box" data-base="<?= e(flow_week_monday(0)->format('Y-m-d')) ?>" data-who="<?= e((string) $whoFilter) ?>" data-job="<?= e((string) $jobFilter) ?>" data-view="<?= e($monthView ? 'month' : ($dayView ? 'day' : '')) ?>">
        <input class="week-date" type="date" aria-label="Gå till datum" autocomplete="off">
    </div>
    <button type="button" class="cal-filter-btn" data-js="cal-filter-open" aria-expanded="false" aria-controls="cal-side">Filter · <span data-js="cal-filter-count"><?= (int) $filterCount ?></span></button>
    <button type="button" class="chip chip-primary cal-head-book" data-js="new-booking">+ Boka ny tid</button>
<?php if (flow_copy_core()):
    $fullOn = flow_calendar_full_week();
    $fullHref = flow_bookings_url(['view' => '', 'w' => ($monthView || $dayView || $listView) ? $weekOffset : 0, 'full' => '1']);
    $visaOpts = [
        ['week', 'Vecka mån–fre', flow_bookings_url(['view' => '', 'w' => ($monthView || $dayView || $listView) ? $weekOffset : 0, 'full' => '']), $viewName === 'week' && !$fullOn],
        ['week', 'Hela veckan', $fullHref, $viewName === 'week' && $fullOn],
        ['month', 'Månad', $monthHref, $monthView],
        ['day', 'Dag', $dayHref, $dayView],
        ['list', 'Lista', $listHref, $listView],
    ];
    $visaNow = 'Vecka';
    foreach ($visaOpts as $vo) {
        if ($vo[3]) {
            $visaNow = $vo[1] === 'Vecka mån–fre' ? 'Vecka' : $vo[1];
        }
    }
    ?>
    <nav class="cal-filter week-view-toggle cal-views cal-visa-nav" aria-label="Vy">
        <details class="cal-visa-pick">
            <summary class="chip">Visa: <?= e($visaNow) ?> ▾</summary>
            <div class="cal-visa-menu">
<?php foreach ($visaOpts as [$vKey, $vLabel, $vHref, $vOn]): ?>
                <a class="chip<?= $vOn ? ' is-on' : '' ?>" href="<?= e($vHref) ?>" data-js="cal-nav" data-view="<?= e($vKey) ?>"<?= $vOn ? ' aria-current="page"' : '' ?>><span class="cal-view-lab"><?= e($vLabel) ?></span></a>
<?php endforeach; ?>
            </div>
        </details>
    </nav>
<?php else: ?>
    <nav class="cal-filter week-view-toggle cal-views" aria-label="Vy">
<?php foreach ([
    ['week', 'Vecka', $weekHref, $viewName === 'week', '<rect x="4" y="5" width="16" height="14"/><path d="M9.3 5v14M14.7 5v14"/>'],
    ['month', 'Månad', $monthHref, $monthView, '<rect x="4" y="5.5" width="16" height="14"/><path d="M4 10h16M8.5 3.5v4M15.5 3.5v4"/>'],
    ['day', 'Dag', $dayHref, $dayView, '<rect x="4" y="5.5" width="16" height="14"/><path d="M4 10h16M8.5 3.5v4M15.5 3.5v4"/><rect x="9.5" y="12.5" width="5" height="4" fill="currentColor" stroke="none"/>'],
    ['list', 'Lista', $listHref, $listView, '<path d="M9 7h10M9 12h10M9 17h10M5 7h.01M5 12h.01M5 17h.01"/>'],
] as [$vKey, $vLabel, $vHref, $vOn, $vIco]): ?>
        <a class="chip<?= $vOn ? ' is-on' : '' ?>" href="<?= e($vHref) ?>" data-js="cal-nav" data-view="<?= e($vKey) ?>"<?= $vOn ? ' aria-current="page"' : '' ?>><svg class="cal-view-ico" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $vIco ?></svg><span class="cal-view-lab"><?= e($vLabel) ?></span></a>
<?php endforeach; ?>
    </nav>
<?php endif; ?>
<?php if (flow_copy_core()): ?>
    <button type="button" class="chip cal-pp-btn" data-js="cal-pp" aria-pressed="false">Per person</button>
<?php endif; ?>
    <p class="cal-stale" data-js="cal-stale" hidden>uppdateras…</p>
    </div>
    <?= flow_flash_html($flash ?? null) ?>
</div>
<div class="cal-scrim" data-js="cal-filter-close" hidden></div>
<?php if (flow_copy_core()): ?>
<form class="cal-quick" data-js="cal-quick" autocomplete="off">
    <label class="cal-quick-row">
        <span class="cal-quick-plus" aria-hidden="true">+</span>
        <input class="cal-quick-in" type="text" data-js="cal-quick-in" maxlength="200" enterkeyhint="go" spellcheck="false" placeholder="Boka snabbt: möte med Anna tis 14" aria-label="Boka snabbt" aria-describedby="cal-quick-out">
        <button type="submit" class="cal-quick-go">Öppna</button>
    </label>
    <div class="cal-quick-out" id="cal-quick-out" data-js="cal-quick-out" aria-live="polite" hidden></div>
</form>
<?php endif; ?>

<?php if ($listView): ?>
<section class="cal-list" data-js="cal-list">
    <?= is_array($flowCalendarSeed) ? (string) ($flowCalendarSeed['html'] ?? '') : flow_calendar_list_empty_html() ?>
</section>
<?php elseif ($monthView): ?>
<section class="month-cal">
    <div class="mv-head" aria-hidden="true">
        <?php
        $headMon = $monthMondays[0];
        for ($h = 0; $h < 5; $h++):
            $headDay = $headMon->modify('+' . $h . ' days');
            ?>
            <span><?= e(flow_sv_weekday($headDay, true)) ?></span>
        <?php endfor; ?>
    </div>
    <?php foreach ($monthMondays as $weekMonday): ?>
        <?php
        $weekDays = [];
        for ($d = 0; $d < 5; $d++) {
            $weekDays[] = $weekMonday->modify('+' . $d . ' days');
        }
        $solBars = flow_month_sol_bars($bookings, $weekMonday);
        ?>
        <article class="mv-week" data-week="<?= e($weekMonday->format('Y-m-d')) ?>">
            <h3 class="mv-week-label"><?= e(flow_week_row_label($weekMonday)) ?></h3>
            <?php if ($solBars !== []): ?>
                <div class="mv-sols">
                    <?php foreach ($solBars as $bar): ?>
                        <div class="mv-sol-lane">
                            <button class="mv-sol is-sol" type="button" data-js="edit-booking" style="grid-column: <?= (int) $bar['col'] ?> / span <?= (int) $bar['span'] ?>"<?= flow_booking_data_attrs($bar['row']) ?>>
                                <?= e(flow_month_sol_label($bar['row'])) ?>
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="mv-days">
                <?php foreach ($weekDays as $day): ?>
                    <?php
                    $outside = (int) $day->format('n') !== (int) $monthDate->format('n')
                        || (int) $day->format('Y') !== (int) $monthDate->format('Y');
                    $next = $day->modify('+1 day');
                    $dayItems = flow_month_day_items($bookings, $outlookEvents, $day);
                    $dayClass = 'mv-day';
                    if ($outside) {
                        $dayClass .= ' is-out';
                    }
                    if ($day->format('Y-m-d') === $today->format('Y-m-d')) {
                        $dayClass .= ' is-today';
                    }
                    $red = $redDays[$day->format('Y-m-d')] ?? '';
                    if ($red !== '') {
                        $dayClass .= ' is-red';
                    }
                    ?>
                    <div class="<?= e($dayClass) ?>" data-js="month-day"
                            data-day="<?= e($day->format('Y-m-d')) ?>"
                            data-starts="<?= e($day->format('Y-m-d')) ?>T00:00"
                            data-ends="<?= e($next->format('Y-m-d')) ?>T00:00">
                        <span class="mv-date"><?= e($day->format('j')) ?><?php if ($red !== ''): ?> <span class="mv-red"><?= e($red) ?></span><?php endif; ?></span>
                        <?php foreach (flow_calendar_paint_order($dayItems) as $item): ?>
                            <?= flow_calendar_wave_month_html($item) ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?= flow_month_legend_html() ?>
</section>
<?php else: ?>
<?php
// Dag (dator): en kolumn per montör för dagen. Rubrikerna ritas om av kalender-vyer.js efter varje ramväxling.
// Vecka har fem dagkolumner utan personkolumner och därför ingen .cal-split-head.
$splitCols = flow_calendar_who_columns();
?>
<?php if ($dayView): ?>
<div class="cal-split-head" data-js="cal-split-head">
    <div class="cal-people" data-js="cal-people" style="--who-n: <?= max(1, count($splitCols)) ?>">
        <?php foreach ($splitCols as $splitName): ?>
            <span class="cal-person"><span class="cal-person-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($splitName, 0, 1, 'UTF-8'), 'UTF-8')) ?></span><b><?= e($splitName) ?></b></span>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<section class="week-grid<?= $dayView ? ' is-day' : '' ?>" data-phone-from="<?= (int) $phoneFrom ?>"<?= $cols !== 5 ? ' style="--cal-cols: ' . (int) $cols . '"' : '' ?>>
    <div class="wg-head">
        <span></span>
        <?php foreach ($days as $day): ?>
            <?php $dk = $day->format('Y-m-d'); $red = $redDays[$dk] ?? ''; ?>
            <div class="wg-day<?= $dk === $todayKey ? ' is-today' : '' ?><?= $red !== '' ? ' is-red' : '' ?>"<?= $red !== '' ? ' title="' . e($red) . '"' : '' ?>>
                <?= e(flow_sv_weekday($day, true)) ?> <?= e($day->format('j')) ?><?php if ($red !== ''): ?> <span class="wg-red"><?= e($red) ?></span><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="wg-out is-early" data-js="cal-out" data-when="early"<?= $flowEarly === [] ? ' hidden' : '' ?>>
        <span class="wg-out-label">Före 07</span>
        <?php foreach ($days as $day): ?>
            <div class="wg-out-cell" data-day="<?= e($day->format('Y-m-d')) ?>"><?php foreach ($flowEarly[$day->format('Y-m-d')] ?? [] as $flowOutHtml) { echo $flowOutHtml; } ?></div>
        <?php endforeach; ?>
    </div>
    <div <?= $allDayRowsCount > 1 ? 'class="wg-allday is-stack"' : 'class="wg-allday"' ?> style="--allday-rows: <?= (int) $allDayRowsCount ?>">
        <span class="wg-allday-label">Heldag</span>
        <?php foreach ($days as $i => $day): ?>
            <?php $next = $day->modify('+1 day'); ?>
            <div class="wg-allday-cell<?= $day->format('Y-m-d') === $today->format('Y-m-d') ? ' is-today' : '' ?>" data-js="allday"
                    data-day="<?= e($day->format('Y-m-d')) ?>"
                    data-starts="<?= e($day->format('Y-m-d')) ?>T00:00"
                    data-ends="<?= e($next->format('Y-m-d')) ?>T00:00"
                    style="grid-column: <?= $i + 2 ?>"></div>
        <?php endforeach; ?>
        <?php
        $alldayEntries = [];
        foreach ($allDayRows as $idx => $item) {
            $alldayEntries[] = ['kind' => 'booking', 'key' => 'b' . $idx, 'row' => $item['row'], 'place' => $item['place']];
        }
        foreach ($outlookAllDay as $idx => $item) {
            $alldayEntries[] = ['kind' => 'outlook', 'key' => 'o' . $idx, 'event' => $item['event'], 'place' => $item['place']];
        }
        foreach (flow_calendar_paint_order($alldayEntries) as $entry) {
            $lane = $allDayLanes[$entry['key']] ?? ['lane' => 0, 'overlap' => false];
            if (($entry['kind'] ?? '') === 'outlook') {
                echo flow_calendar_wave_outlook_html($entry['event'], $entry['place'], $lane, true);
            } else {
                echo flow_calendar_wave_booking_html($entry['row'], $entry['place'], $lane, true);
            }
        }
        ?>
    </div>
    <div class="wg-body">
        <div class="wg-hours">
            <?php foreach ($clockSlots as $slot): ?>
                <span class="wg-hour<?= (int) $slot['start']->format('i') !== 0 ? ' is-half' : '' ?>"><?= (int) $slot['start']->format('i') === 0 ? e($slot['start']->format('H')) : '' ?></span>
            <?php endforeach; ?>
        </div>
        <?php foreach ($days as $day): ?>
            <?php $dk = $day->format('Y-m-d'); $red = $redDays[$dk] ?? ''; ?>
            <div class="wg-day-col<?= $dk === $todayKey ? ' is-today' : '' ?><?= $red !== '' ? ' is-red' : '' ?>" data-day="<?= e($dk) ?>" data-label="<?= e(flow_calendar_sv_date($dk, true) . ($red !== '' ? ' · ' . $red : '') . ($dk === $todayKey ? ' · idag' : '')) ?>">
                <?php foreach (flow_calendar_slots($day) as $i => $slot): ?>
                    <div class="wg-cell<?= (int) $slot['start']->format('i') !== 0 ? ' is-half' : '' ?>" data-js="slot"
                            data-starts="<?= e($slot['start']->format('Y-m-d\TH:i')) ?>"
                            data-ends="<?= e($slot['end']->format('Y-m-d\TH:i')) ?>"
                            style="grid-row: <?= $i + 1 ?>"></div>
                <?php endforeach; ?>
                <?php foreach (flow_calendar_paint_order($timedByDay[$day->format('Y-m-d')] ?? []) as $item): ?>
                    <?php $place = $item['place']; $lane = $item['lane']; ?>
                    <?php if (($item['kind'] ?? '') === 'outlook'): ?>
                        <?= flow_calendar_wave_outlook_html($item['event'], $place, $lane, false) ?>
                    <?php else: ?>
                        <?= flow_calendar_wave_booking_html($item['row'], $place, $lane, false) ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="wg-out is-late" data-js="cal-out" data-when="late"<?= $flowLate === [] ? ' hidden' : '' ?>>
        <span class="wg-out-label">Efter 17</span>
        <?php foreach ($days as $day): ?>
            <div class="wg-out-cell" data-day="<?= e($day->format('Y-m-d')) ?>"><?php foreach ($flowLate[$day->format('Y-m-d')] ?? [] as $flowOutHtml) { echo $flowOutHtml; } ?></div>
        <?php endforeach; ?>
    </div>
    <div class="wg-peek" hidden aria-hidden="true"></div>
</section>
<details class="cal-week-log">
<summary><?= e(flow_copy('Veckologg', 'Ändringar den här veckan')) ?></summary>
<div data-cal-log-body></div>
</details>
<?php endif; ?>
<?php if (!$listView): ?>
<section class="cal-list" data-js="cal-list" hidden></section>
<?php endif; ?>

</div>
</div>
<button type="button" class="cal-fab" data-js="new-booking" aria-label="Boka ny tid">+</button>
<script type="application/json" id="flow-cal-boot"><?= flow_calendar_script_json(flow_calendar_boot_from_request()) ?></script>
<?php if (is_array($flowCalendarSeed)): ?>
<script type="application/json" id="flow-cal-seed"><?= flow_calendar_script_json($flowCalendarSeed) ?></script>
<?php endif; ?>
</div>
<?php if (is_array($fromReminder)): ?>
<script type="application/json" id="from-reminder-seed"><?= json_encode($fromReminder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php endif; ?>

<dialog class="outlook" id="booking-sheet" tabindex="-1">
    <i class="outlook-pointer" id="outlook-pointer" aria-hidden="true"></i>
    <header class="outlook-head" tabindex="0"></header>
    <?php
    // Kundens ledtidsspärr för installationsdag (batteri, kunder/flow/install_lead.php). Andra kunder får ingen.
    flow_ext_require('install_lead.php');
    $leadMin = function_exists('flow_install_lead_calendar_min') ? flow_install_lead_calendar_min() : '';
    ?>
    <form method="post" action="<?= e(flow_bookings_url()) ?>" id="booking-form"<?= $leadMin !== '' ? ' data-install-lead-min="' . e($leadMin) . '" data-install-lead-text="' . e(flow_install_lead_message(new DateTimeImmutable($leadMin . ' 00:00:00', new DateTimeZone('Europe/Stockholm')))) . '"' : '' ?>>
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="booking.create" id="booking-action">
        <input type="hidden" name="kontakt_form" value="1">
        <input type="hidden" name="id" value="" id="booking-id">
        <input type="hidden" name="series_id" value="" id="booking-series-id">
        <input type="hidden" name="occ_date" value="" id="booking-occ-date">
        <input type="hidden" name="scope" value="" id="booking-scope">
        <input type="hidden" name="starts_at" id="booking-starts">
        <input type="hidden" name="ends_at" id="booking-ends">
        <input type="hidden" name="company" id="booking-company" value="<?= e($company) ?>">
        <label class="field field-when">
            <?= flow_icon('clock') ?>
            <span class="lbl">När</span>
            <span class="when-edit">
                <span class="when-day">
                    <svg class="when-day-ico" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3.5v3M16 3.5v3M4 9.5h16"/></svg>
                    <span class="when-day-sv" id="booking-start-day-sv" aria-hidden="true"></span>
                    <input type="date" id="booking-start-day" required aria-label="Dag">
                    <svg class="when-day-chevron" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7 10l5 5 5-5"/></svg>
                </span>
                <span class="when-times" id="booking-when-times">
                    <select id="booking-start-time" class="when-clock" required aria-label="Starttid">
                        <option value=""></option>
                        <?php foreach (flow_booking_half_hour_labels() as $clock): ?>
                            <option value="<?= e($clock) ?>"><?= e($clock) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="when-dash">–</span>
                    <select id="booking-end-time" class="when-clock" required aria-label="Sluttid">
                        <option value=""></option>
                        <?php foreach (flow_booking_half_hour_labels() as $clock): ?>
                            <option value="<?= e($clock) ?>"><?= e($clock) ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>
                <span class="when-days" id="booking-when-days" hidden>
                    <select id="booking-day-count" aria-label="Antal dagar">
                        <?php for ($n = 1; $n <= 10; $n++): ?>
                            <option value="<?= $n ?>"<?= $n === 1 ? ' selected' : '' ?>><?= $n ?></option>
                        <?php endfor; ?>
                    </select>
                    <span class="when-days-lbl">dagar</span>
                </span>
            </span>
            <p class="when-error" id="booking-when-error" hidden></p>
        </label>
<?php if (flow_copy_core()): ?>
        <div class="field field-find" data-js="find">
            <?= flow_icon('people') ?>
            <span class="lbl">Hitta tid</span>
            <div class="find-pick">
                <button type="button" class="rep-btn" data-js="find-toggle" aria-expanded="false" aria-controls="booking-find-panel">Hitta en ledig tid</button>
                <div class="find-panel" id="booking-find-panel" data-js="find-panel" hidden>
                    <div class="find-people" role="group" aria-label="Personer">
<?php foreach (flow_filter_staff($company) as $findName): ?>
                        <label class="find-person"><input type="checkbox" data-find-who value="<?= e($findName) ?>"><span><?= e($findName) ?></span></label>
<?php endforeach; ?>
                    </div>
                    <div class="find-row">
                        <label class="find-len">Längd
                            <select data-js="find-len">
<?php foreach (FLOW_CAL_FIND_LENGTHS as $findMin): ?>
                                <option value="<?= $findMin ?>"><?= e(flow_calendar_minutes_text($findMin)) ?></option>
<?php endforeach; ?>
                            </select>
                        </label>
                        <button type="button" class="find-go" data-js="find-go">Visa lediga tider</button>
                    </div>
                    <div class="find-out" data-js="find-out" aria-live="polite"></div>
                </div>
            </div>
        </div>
<?php endif; ?>
        <div class="field field-rep" id="booking-rep" data-js="rep" hidden>
            <?= flow_icon('repeat') ?>
            <span class="lbl">Upprepa</span>
            <div class="rep-pick">
                <div class="rep-head" data-js="rep-head">
                    <span class="rep-val" data-js="rep-val">Aldrig</span>
                    <button type="button" class="rep-btn" data-js="rep-toggle" aria-expanded="false" aria-controls="booking-rep-panel">Ändra</button>
                </div>
                <div class="rep-info" data-js="rep-info" hidden>
                    <span class="rep-info-text" data-js="rep-info-text"></span>
                    <p class="rep-series"><span data-js="rep-series-no"></span> · <button type="button" class="rep-btn" data-js="rep-toggle" aria-expanded="false" aria-controls="booking-rep-panel">Ändra upprepning</button></p>
                </div>
                <div class="rep-panel" id="booking-rep-panel" data-js="rep-panel" hidden>
                    <p class="rep-h">Upprepa</p>
                    <label class="rep-opt"><input type="radio" name="rep_freq" value="none" checked> <span>Aldrig</span></label>
                    <label class="rep-opt"><input type="radio" name="rep_freq" value="day"> <span>Varje dag</span></label>
                    <label class="rep-opt"><input type="radio" name="rep_freq" value="week"> <span>Varje vecka</span> <span class="rep-sub" data-js="rep-days-sub"></span></label>
                    <div class="rep-days" data-js="rep-days" role="group" aria-label="Veckodagar">
                        <?php foreach ([1 => 'Mån', 2 => 'Tis', 3 => 'Ons', 4 => 'Tors', 5 => 'Fre', 6 => 'Lör', 7 => 'Sön'] as $isoDay => $dayLabel): ?>
                            <label class="rep-day"><input type="checkbox" name="rep_days[]" value="<?= $isoDay ?>"><span><?= e($dayLabel) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <label class="rep-opt"><input type="radio" name="rep_freq" value="biweek"> <span>Varannan vecka</span></label>
                    <label class="rep-opt"><input type="radio" name="rep_freq" value="month"> <span>Varje månad</span> <span class="rep-sub">samma datum</span></label>
                    <p class="rep-h">Slutar</p>
                    <label class="rep-opt"><input type="radio" name="rep_end" value="count"> <span>Efter</span> <input type="number" class="rep-num" name="rep_count" min="2" max="366" value="10" inputmode="numeric" aria-label="Antal gånger"> <span>gånger</span></label>
                    <label class="rep-opt"><input type="radio" name="rep_end" value="until"> <span>På datum</span> <input type="date" class="rep-num" name="rep_until" aria-label="Slutdatum"></label>
                    <label class="rep-opt"><input type="radio" name="rep_end" value="never" checked> <span>Aldrig</span></label>
                    <p class="rep-sum" data-js="rep-sum" aria-live="polite"></p>
                </div>
            </div>
        </div>
        <label class="field field-name">
            <?= flow_icon('person') ?>
            <span class="lbl">Namn</span>
            <span class="booking-name-wrap">
                <input type="text" name="customer" id="booking-customer" autocomplete="name" autocorrect="off" spellcheck="false" placeholder="Namn" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="booking-name-suggest">
                <?= function_exists('flow_kontakt_plus_button') ? flow_kontakt_plus_button() : '' ?>
                <input type="hidden" name="contact_id" id="booking-contact" value="">
                <ul class="booking-name-suggest" id="booking-name-suggest" hidden role="listbox" aria-label="Påminnelser"></ul>
            </span>
        </label>
        <label class="field">
            <?= flow_icon('mail') ?>
            <span class="lbl">E-post</span>
            <input type="email" name="email" id="booking-email" autocomplete="email" inputmode="email" placeholder="E-post">
            <a class="contact-mail sheet-contact-link" id="booking-email-link" data-js="mail" hidden></a>
        </label>
        <label class="field">
            <?= flow_icon('phone') ?>
            <span class="lbl">Telefon</span>
            <input type="tel" name="phone" id="booking-phone" autocomplete="tel" inputmode="tel" placeholder="Telefon">
            <a class="contact-digits sheet-contact-link" id="booking-phone-link" data-js="tel" hidden></a>
        </label>
        <label class="field">
            <?= flow_icon('pin') ?>
            <span class="lbl">Adress</span>
            <input type="text" name="address" id="booking-address" autocomplete="street-address" placeholder="Adress">
        </label>
        <label class="field">
            <?= flow_icon('pin') ?>
            <span class="lbl">Postnummer</span>
            <input type="text" name="postal_code" id="booking-postal" inputmode="numeric" autocomplete="postal-code" maxlength="6" placeholder="Postnummer">
        </label>
        <label class="field">
            <?= flow_icon('pin') ?>
            <span class="lbl">Ort</span>
            <input type="text" name="city" id="booking-city" autocomplete="address-level2" maxlength="80" placeholder="Ort">
        </label>
        <label class="field field-notes">
            <?= flow_icon('note') ?>
            <span class="lbl">Att göra på plats</span>
            <textarea name="notes" id="booking-notes" class="notes" rows="1" data-js="grow-note" placeholder="Att göra på plats"></textarea>
        </label>
        <details class="who-job" data-js="who-job"<?= flow_copy_attr() ?>>
            <summary class="who-job-summary">
                <?= flow_icon('people') ?>
                <span data-js="who-job-label"><?= e(flow_copy('Vem · Typ', 'Vem åker och vad gäller det?')) ?></span>
            </summary>
            <div class="who-job-pick">
                <div class="who-job-col">
                    <?= flow_installer_chips($selectedInstallers, flow_assignees_join($selectedInstallers)) ?>
                </div>
                <div class="who-job-col">
                    <div class="chips chips-job">
                        <?php foreach (flow_job_types() as $key => $label): ?>
                            <?php $pairWho = flow_job_person($key, $company); ?>
                            <label class="chip-opt">
                                <input type="checkbox" name="job_types[]" value="<?= e($key) ?>"<?= $pairWho ? ' data-who="' . e($pairWho) . '"' : '' ?>>
                                <span><?= e($label) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </details>
<?php if (flow_copy_core()): ?>
        <section class="cal-prep" data-js="cal-prep-sheet" aria-label="Inför mötet" hidden></section>
        <button type="submit" class="cal-note-btn" form="cal-note-form" formtarget="_blank" formnovalidate data-js="cal-note" hidden>Skriv mötesanteckning</button>
<?php endif; ?>
        <div class="outlook-foot">
            <details class="sheet-more" id="booking-more" hidden>
                <summary class="sheet-more-btn" aria-label="Fler val">…</summary>
                <div class="sheet-more-menu">
                    <button type="button" data-js="sheet-read"><?= e(flow_copy('Visa', 'Öppna bokning')) ?></button>
                    <button class="btn-danger" type="button" id="booking-delete">Avboka</button>
                </div>
            </details>
            <button class="btn-ignore" type="button" data-js="close-sheet">Avbryt</button>
            <button class="btn-save" type="submit" id="booking-save">Spara</button>
        </div>
    </form>
    <div class="sheet-discard" data-js="sheet-discard" hidden>
        <div class="sheet-discard-card" role="alertdialog" aria-labelledby="sheet-discard-title" aria-describedby="sheet-discard-text">
            <p class="sheet-discard-title" id="sheet-discard-title">Kasta ändringarna?</p>
            <p class="sheet-discard-text" id="sheet-discard-text">Bokningen är inte sparad.</p>
            <div class="sheet-discard-actions">
                <button type="submit" class="btn-save" form="booking-form" data-js="sheet-discard-save">Spara</button>
                <button type="button" class="btn-save" data-js="sheet-discard-keep">Fortsätt redigera</button>
                <button type="button" class="btn-ignore" data-js="sheet-discard-drop">Kasta</button>
            </div>
        </div>
    </div>
    <div class="sheet-discard" data-js="contact-popup" hidden>
        <div class="sheet-discard-card" role="alertdialog" aria-describedby="booking-contact-popup-text">
            <p class="sheet-discard-text" id="booking-contact-popup-text"><?= e(flow_booking_contact_popup_text()) ?></p>
            <div class="sheet-discard-actions">
                <button type="button" class="btn-save" data-js="contact-popup-close">Fortsätt redigera</button>
            </div>
        </div>
    </div>
</dialog>
<dialog class="rep-ask" id="booking-rep-ask" aria-labelledby="booking-rep-ask-title">
    <div class="rep-ask-card">
        <h4 id="booking-rep-ask-title" data-js="rep-ask-title">Ändra återkommande bokning</h4>
        <p class="rep-ask-sub" data-js="rep-ask-sub"></p>
        <label class="rep-choice"><input type="radio" name="rep_ask_scope" value="this" checked><span><b>Bara den här gången</b><span class="rep-cx" data-js="rep-cx-this"></span></span></label>
        <label class="rep-choice"><input type="radio" name="rep_ask_scope" value="following"><span><b>Den här och kommande gånger</b><span class="rep-cx" data-js="rep-cx-following"></span></span></label>
        <label class="rep-choice"><input type="radio" name="rep_ask_scope" value="all"><span><b>Hela serien</b><span class="rep-cx" data-js="rep-cx-all"></span></span></label>
        <p class="rep-ask-note" data-js="rep-ask-note" hidden></p>
        <div class="rep-ask-foot">
            <button type="button" class="btn-ignore" data-js="rep-ask-cancel">Avbryt</button>
            <button type="button" class="btn-save" data-js="rep-ask-ok">Spara</button>
        </div>
    </div>
</dialog>
<?= function_exists('flow_kontakt_create_dialog') ? flow_kontakt_create_dialog('booking') : '' ?>

<?php if (is_array($openBooking ?? null) && (int) ($openBooking['id'] ?? 0) > 0): ?>
<button type="button" hidden data-js="edit-booking" data-open-seed="1"<?= flow_booking_data_attrs($openBooking) ?>></button>
<?php endif; ?>
<dialog class="cal-read" id="booking-read" aria-labelledby="booking-read-title">
    <div class="cal-read-card">
        <div class="cal-read-top">
            <p class="cal-read-when" data-js="read-when"></p>
            <p class="cal-read-rep" data-js="read-rep" hidden></p>
            <button type="button" class="cal-read-edit" data-js="read-edit"><span class="cal-read-edit-mark" aria-hidden="true">✎</span> Ändra</button>
            <details class="sheet-more cal-read-more">
                <summary class="sheet-more-btn" aria-label="Fler val">…</summary>
                <div class="sheet-more-menu">
                    <button class="btn-danger" type="button" data-js="read-cancel">Avboka</button>
                </div>
            </details>
            <button type="button" class="cal-read-close" data-js="read-close" aria-label="Stäng">×</button>
        </div>
        <h2 class="cal-read-title" id="booking-read-title" data-js="read-address"></h2>
        <p class="cal-read-customer" data-js="read-customer"></p>
        <p class="cal-read-line" data-js="read-phone-row"><?= flow_icon('phone') ?><a data-js="read-phone"></a></p>
        <p class="cal-read-line" data-js="read-email-row"><?= flow_icon('mail') ?><a data-js="read-email"></a></p>
        <p class="cal-read-line" data-js="read-who-row"><?= flow_icon('people') ?><span data-js="read-who"></span></p>
        <p class="cal-read-notes" data-js="read-notes"></p>
        <div class="cal-read-big">
            <a class="cal-read-btn" data-js="read-call">Ring</a>
            <a class="cal-read-btn" data-js="read-nav" target="_blank" rel="noopener">Navigera</a>
        </div>
<?php if (flow_copy_core()): ?>
        <section class="cal-prep" data-js="cal-prep" aria-label="Inför mötet" hidden></section>
        <button type="submit" class="cal-note-btn" form="cal-note-form" data-js="cal-note" hidden>Skriv mötesanteckning</button>
<?php endif; ?>
        <div class="cal-read-foot">
            <a class="cal-read-link" data-js="read-open"></a>
        </div>
    </div>
</dialog>
<?php if (flow_copy_core() && flow_app_module_on('notes') && !flow_restricted_is_limited()): // knapparna i arket och läsrutan skickar det här formuläret ?>
<form method="post" action="<?= e(flow_url('index.php?p=notes')) ?>" id="cal-note-form" hidden>
    <?= flow_csrf_field() ?>
    <input type="hidden" name="action" value="notes.create">
    <input type="hidden" name="booking_id">
    <input type="hidden" name="series_id">
    <input type="hidden" name="occ">
</form>
<?php endif; ?>
<div class="cal-toast" data-js="cal-toast" hidden>
    <span data-js="cal-toast-text"></span>
</div>

<noscript>
    <form class="detail" method="post" action="<?= e(flow_url('index.php?p=bookings&w=' . $weekOffset)) ?>">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="booking.create">
        <input type="hidden" name="kontakt_form" value="1">
        <h2>Ny bokning</h2>
        <label class="field"><span>När</span><input type="datetime-local" name="starts_at" required></label>
        <label class="field"><span>Slut</span><input type="datetime-local" name="ends_at"></label>
        <label class="field"><span>Namn</span><input type="text" name="customer"></label>
        <label class="field"><span>E-post</span><input type="email" name="email"></label>
        <label class="field"><span>Telefon</span><input type="tel" name="phone"></label>
        <label class="field"><span>Adress</span><input type="text" name="address"></label>
        <label class="field"><span>Att göra på plats</span><textarea name="notes" class="notes" rows="2"></textarea></label>
        <div class="field"><span>Vem åker</span><?= flow_installer_chips($selectedInstallers) ?></div>
        <button class="btn" type="submit">Boka</button>
    </form>
</noscript>
<script src="<?= e(flow_asset_url('assets/js/kalender-vyer.js')) ?>" defer></script>
<script src="<?= e(flow_asset_url('assets/js/kal-upptaget.js')) ?>" defer></script>
<?php if (flow_copy_core()): ?>
<script src="<?= e(flow_asset_url('assets/js/kalender-smart.js')) ?>" defer></script>
<?php endif; ?>
<?php if ($leadMin !== ''): ?>
<script src="<?= e(flow_asset_url('assets/js/install-lead.js')) ?>" defer></script>
<?php endif; ?>
<?php
return ob_get_clean();
