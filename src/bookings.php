<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/bookings/repository.php';
require_once __DIR__ . '/bookings/integrations.php';
require_once __DIR__ . '/bookings/accessors.php';
require_once __DIR__ . '/bookings/domain.php';
require_once __DIR__ . '/bookings/http.php';
require_once __DIR__ . '/customers/CustomerApi.php';

function flow_recent_assignees(FlowStore $store, int $limit = 8): array
{
    return $store->recentAssignees(max(1, min(20, $limit)));
}

function flow_booking_cache_forget(?int $id = null): void
{
    // Delad kalenderläsning i samma anrop får inte överleva en skrivning.
    $GLOBALS['_FLOW_CAL_MEMO_GEN'] = (int) ($GLOBALS['_FLOW_CAL_MEMO_GEN'] ?? 0) + 1;
    // Stegen läser om bokningen är avbokad. Skrivning av bokningen tömmer den cachen.
    if (function_exists('flow_ordrar_v3_steps_forget')) {
        flow_ordrar_v3_steps_forget();
    }
    if (!isset($GLOBALS['_FLOW_BOOKING_CACHE']) || !is_array($GLOBALS['_FLOW_BOOKING_CACHE'])) {
        $GLOBALS['_FLOW_BOOKING_CACHE'] = [];
        return;
    }
    if ($id === null || $id <= 0) {
        $GLOBALS['_FLOW_BOOKING_CACHE'] = [];
        return;
    }
    unset($GLOBALS['_FLOW_BOOKING_CACHE'][$id]);
}

function flow_get_booking(FlowStore $store, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    if (isset($GLOBALS['_FLOW_BOOKING_CACHE']) && is_array($GLOBALS['_FLOW_BOOKING_CACHE']) && array_key_exists($id, $GLOBALS['_FLOW_BOOKING_CACHE'])) {
        $hit = $GLOBALS['_FLOW_BOOKING_CACHE'][$id];
        if (!is_array($hit)) {
            return null;
        }
        if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($hit))) {
            return null;
        }
        return $hit;
    }
    $row = $store->getBooking($id);
    if (!isset($GLOBALS['_FLOW_BOOKING_CACHE']) || !is_array($GLOBALS['_FLOW_BOOKING_CACHE'])) {
        $GLOBALS['_FLOW_BOOKING_CACHE'] = [];
    }
    $GLOBALS['_FLOW_BOOKING_CACHE'][$id] = $row;
    if (is_array($row) && function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($row))) {
        return null;
    }
    return $row;
}

/** En fråga för listans bokningar, i stället för en SELECT per rad. */
function flow_bookings_warm(FlowStore $store, array $ids): void
{
    $want = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $want[$id] = $id;
        }
    }
    if ($want === [] || !$store instanceof FlowPdoStore) {
        return;
    }
    if (!isset($GLOBALS['_FLOW_BOOKING_CACHE']) || !is_array($GLOBALS['_FLOW_BOOKING_CACHE'])) {
        $GLOBALS['_FLOW_BOOKING_CACHE'] = [];
    }
    $missing = [];
    foreach ($want as $id) {
        if (!array_key_exists($id, $GLOBALS['_FLOW_BOOKING_CACHE'])) {
            $missing[] = $id;
        }
    }
    if ($missing === []) {
        return;
    }
    $found = [];
    foreach (flow_booking_repository($store->pdo())->warmRows($missing) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $booking = flow_hydrate_booking($row);
        $found[(int) $booking['id']] = $booking;
        $GLOBALS['_FLOW_BOOKING_CACHE'][(int) $booking['id']] = $booking;
    }
    foreach ($missing as $id) {
        if (!isset($found[$id])) {
            $GLOBALS['_FLOW_BOOKING_CACHE'][$id] = null;
        }
    }
}

/**
 * Samma rader som getBooking, i en IN-fråga (eller ett svep när lagret inte är SQL).
 *
 * @param list<int> $ids
 * @return array<int, array<string, mixed>>
 */
function flow_bookings_by_ids(FlowStore $store, array $ids): array
{
    $want = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $want[$id] = $id;
        }
    }
    if ($want === []) {
        return [];
    }
    if ($store instanceof FlowPdoStore) {
        $pdo = $store->pdo();
        $out = [];
        foreach (array_chunk(array_values($want), 400) as $chunk) {
            foreach (flow_booking_repository($pdo)->rawIn($chunk) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $booking = flow_hydrate_booking($row);
                $out[(int) $booking['id']] = $booking;
            }
        }
        return $out;
    }
    $out = [];
    foreach ($store->listAllBookings() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0 && isset($want[$id])) {
            $out[$id] = $row;
        }
    }
    return $out;
}

function flow_bookings_between(FlowStore $store, string $from, string $to): array
{
    return $store->bookingsBetween($from, $to);
}

function flow_booked_bookings(FlowStore $store): array
{
    return $store->bookingsBetween('1970-01-01 00:00:00', '2100-01-01 00:00:00');
}

function flow_calendar_sync_outlook_log(Throwable $e): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : $e->getMessage();
    flow_log_app_error('calendar', 'Outlook-synk: ' . $why);
}

function flow_booking_stamp_test(array $row): void
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_store')) {
        return;
    }
    try {
        $store = flow_store();
        $fresh = $store->getBooking($id);
        if (!is_array($fresh)) {
            return;
        }
        $current = (string) ($fresh['notes'] ?? '');
        if ($current === 'TEST' || str_starts_with($current, "TEST\n")) {
            return;
        }
        $store->saveBooking($id, [
            'notes' => $current === '' ? 'TEST' : "TEST\n" . $current,
            'updated_at' => (string) ($fresh['updated_at'] ?? ''),
        ]);
    } catch (Throwable $e) {
        error_log('booking stamp test ' . $e::class);
    }
}

function flow_calendar_sync_outlook(FlowStore $store, array $row): void
{
    if (function_exists('flow_calendar_test_lead') && flow_calendar_test_lead($row)) {
        flow_booking_stamp_test($row);
        return;
    }
    unset($store);
    if (!empty($GLOBALS['_FLOW_QUIET_BOOKING'])) {
        return; // självtest av ombokning: testbokningen pushas inte till Outlook
    }
    unset($GLOBALS['_FLOW_GP_SYNC_USER_ERROR']);
    // Mejlkonton PR12: en kund på den delade M365-appen (kund > 1) lägger bokningar i kalendern bara via växeln per konto (nedan), aldrig via den gamla
    // vägen. Kund 1 och kund 2 (egen Entra-app) går som förut. Ett fel i kontrollen räknas som delad app: hellre ingen skrivning än den gamla, villkorslösa vägen.
    $sharedApp = false;
    if (function_exists('flow_tenant_config_tenant') && flow_tenant_config_tenant() > 1) {
        try {
            require_once __DIR__ . '/mail_calendar/Write.php';
            $sharedApp = flow_mail_calendar_write_shared_app();
        } catch (Throwable $e) {
            error_log('mejlkonto kalender skriv ' . $e::class);
            $sharedApp = true;
        }
    }
    if (!$sharedApp && function_exists('flow_gp_sync_booking')) {
        flow_gp_sync_booking($row);
    }
    if (function_exists('flow_gp_week_events_cache_forget')) {
        flow_gp_week_events_cache_forget();
    }
    if (!empty($GLOBALS['_FLOW_GP_SYNC_USER_ERROR'])) {
        $GLOBALS['_FLOW_BOOKING_OUTLOOK_NOTE'] = 'Outlook-synken misslyckades.';
    }
    // Mejlkonton PR12: bokning → händelse i kundens kopplade kalender (bara kund > 1, växel per konto, enkelriktat). Fel stoppar aldrig bokningen.
    if (function_exists('flow_tenant_config_tenant') && flow_tenant_config_tenant() > 1) {
        try {
            flow_mail_calendar_write_booking($row);
        } catch (Throwable $e) {
            error_log('mejlkonto kalender skriv ' . $e::class);
        }
    }
}

function flow_booking_view(): string
{
    $view = strtolower(trim((string) ($_GET['view'] ?? '')));
    return in_array($view, ['month', 'day', 'list'], true) ? $view : 'week';
}

/**
 * Dagen som dagvyn visar: ?d=ÅÅÅÅ-MM-DD, annars idag. Lör/sön blir nästa måndag
 * (kalendern visar bara mån–fre).
 */
function flow_calendar_focus_day(): DateTimeImmutable
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $day = flow_clock_now()->setTime(0, 0);
    $raw = trim((string) ($_GET['d'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        if ($parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $raw) {
            $day = $parsed;
        }
    }
    return flow_calendar_weekday_step($day, 0);
}

/**
 * Kalenderns filter. Query vinner; utan who/job visas den inloggades egna bokningar
 * (samma identitet som Ordrar och Påminnelser, #288/#290–#292). Alla går att välja.
 *
 * @return array{who:?string,job:?string,explicit:bool}
 */
function flow_booking_filter_state(): array
{
    $fp = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';
    $key = $fp . "\0" . (string) ($_GET['who'] ?? '') . "\0" . (string) ($_GET['job'] ?? '') . "\0"
        . (string) ($_GET['co'] ?? '') . "\0" . (string) ($_GET['ws'] ?? '') . "\0" . (string) ($_GET['p'] ?? '');
    $memo = $GLOBALS['_FLOW_BOOKING_FILTER'] ?? null;
    if (is_array($memo) && isset($memo[$key]) && is_array($memo[$key])) {
        return $memo[$key];
    }
    $state = flow_filter_from_request();
    if (!$state['explicit'] && $state['who'] === null && $state['job'] === null && function_exists('flow_filter_login_preset')) {
        $preset = flow_filter_login_preset(null, true);
        $state['who'] = $preset['who'];
        $state['job'] = $preset['job'];
    }
    $company = function_exists('flow_selected_company') ? flow_selected_company() : null;
    if (array_key_exists('who', $_GET)) {
        $state['who'] = flow_calendar_normalize_who((string) $_GET['who'], $company);
    } else {
        $state['who'] = flow_calendar_normalize_who($state['who'] === null ? '' : (string) $state['who'], $company);
    }
    if (array_key_exists('job', $_GET)) {
        $state['job'] = flow_calendar_normalize_job((string) $_GET['job']);
    } else {
        $state['job'] = flow_calendar_normalize_job($state['job'] === null ? '' : (string) $state['job']);
    }
    if (!isset($GLOBALS['_FLOW_BOOKING_FILTER']) || !is_array($GLOBALS['_FLOW_BOOKING_FILTER'])) {
        $GLOBALS['_FLOW_BOOKING_FILTER'] = [];
    }
    $GLOBALS['_FLOW_BOOKING_FILTER'][$key] = $state;

    return $state;
}

function flow_booking_who_filter(): ?string
{
    if (function_exists('flow_filter_from_request')) {
        return flow_booking_filter_state()['who'];
    }
    $who = trim((string) ($_GET['who'] ?? ''));
    return flow_resolve_person_name($who, flow_selected_company());
}

function flow_booking_job_filter(): ?string
{
    if (function_exists('flow_filter_from_request')) {
        return flow_booking_filter_state()['job'];
    }
    return flow_normalize_job_type(isset($_GET['job']) ? (string) $_GET['job'] : null);
}

function flow_calendar_include_outlook(?string $jobFilter): bool
{
    return $jobFilter === null;
}

function flow_bookings_url(array $extra = []): string
{
    $cacheKey = json_encode([
        $extra,
        (string) ($_GET['w'] ?? ''),
        (string) ($_GET['who'] ?? ''),
        (string) ($_GET['job'] ?? ''),
        (string) ($_GET['co'] ?? ''),
        (string) ($_GET['view'] ?? ''),
        (string) ($_GET['full'] ?? ''),
        (string) ($_GET['d'] ?? ''),
        (string) ($_GET['range'] ?? ''),
        (string) ($_GET['q'] ?? ''),
        (string) ($_GET['ws'] ?? ''),
        (string) ($_SESSION['flow_company'] ?? ''),
        function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '',
    ], JSON_UNESCAPED_UNICODE);
    if (is_string($cacheKey)) {
        $hit = $GLOBALS['_FLOW_BOOK_URL'][$cacheKey] ?? null;
        if (is_string($hit)) {
            return $hit;
        }
    }
    $q = ['p' => 'bookings'];
    $w = (int) ($_GET['w'] ?? 0);
    if (array_key_exists('w', $extra)) {
        $w = (int) $extra['w'];
        unset($extra['w']);
    }
    if ($w !== 0) {
        $q['w'] = $w;
    }
    $whoPassed = array_key_exists('who', $extra);
    $jobPassed = array_key_exists('job', $extra);
    $whoRaw = $whoPassed ? $extra['who'] : null;
    $jobRaw = $jobPassed ? $extra['job'] : null;
    $company = array_key_exists('co', $extra) ? $extra['co'] : flow_selected_company();
    $view = array_key_exists('view', $extra) ? (string) $extra['view'] : flow_booking_view();
    $view = in_array($view, ['month', 'day', 'list'], true) ? $view : '';
    if ($view === 'day') {
        // Dagvyn styrs av d, inte w.
        unset($q['w']);
        if (!array_key_exists('d', $extra) || (string) $extra['d'] === '') {
            $extra['d'] = flow_calendar_focus_day()->format('Y-m-d');
        }
    } elseif ($view !== 'list') {
        unset($extra['d']);
    }
    if ($view === 'list') {
        // Lista har bara fönstret next; range=upcoming (gamla länkar) blir next.
        $q['range'] = 'next';
        unset($q['w']);
    }
    $full = $view === '' && flow_copy_core() && (string) ($extra['full'] ?? $_GET['full'] ?? '') === '1';
    unset($extra['who'], $extra['job'], $extra['co'], $extra['view'], $extra['range'], $extra['full']);
    if ($whoPassed || $jobPassed) {
        $q['who'] = $whoPassed ? flow_filter_query_value($whoRaw, 'who') : 'all';
        $q['job'] = $jobPassed ? flow_filter_query_value($jobRaw, 'job') : 'all';
    } elseif (function_exists('flow_filter_url_params')) {
        foreach (flow_filter_url_params(flow_booking_who_filter(), flow_booking_job_filter()) as $key => $value) {
            $q[$key] = $value;
        }
    } else {
        $who = flow_booking_who_filter();
        $job = flow_booking_job_filter();
        if (is_string($who) && $who !== '') {
            $q['who'] = $who;
        }
        if (is_string($job) && $job !== '') {
            $q['job'] = $job;
        }
    }
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $q['co'] = $company;
    if ($view !== '') {
        $q['view'] = $view;
    }
    if ($full) {
        $q['full'] = '1';
    }
    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $q[$key] = $value;
    }
    $url = flow_url('index.php?' . http_build_query($q));
    if (is_string($cacheKey)) {
        if (!isset($GLOBALS['_FLOW_BOOK_URL']) || !is_array($GLOBALS['_FLOW_BOOK_URL'])) {
            $GLOBALS['_FLOW_BOOK_URL'] = [];
        }
        $GLOBALS['_FLOW_BOOK_URL'][$cacheKey] = $url;
    }

    return $url;
}

function flow_month_covers_day(string $startsAt, string $endsAt, DateTimeImmutable $day): bool
{
    try {
        $start = (new DateTimeImmutable($startsAt))->setTime(0, 0);
        $end = (new DateTimeImmutable($endsAt))->setTime(0, 0);
    } catch (Exception) {
        return false;
    }
    $d = $day->setTime(0, 0);
    return $d >= $start && $d < $end;
}

/** Alla dygn (Y-m-d) en tidsatt bokning pågår; slutar den exakt 00:00 räknas inte slutdagen. */
function flow_booking_day_keys(string $startsAt, string $endsAt): array
{
    try {
        $start = new DateTimeImmutable($startsAt);
    } catch (Exception) {
        return [];
    }
    try {
        $end = trim($endsAt) === '' ? $start : new DateTimeImmutable($endsAt);
    } catch (Exception) {
        $end = $start;
    }
    if ($end < $start) {
        $end = $start; // omvänt slut: bara startdagen
    }
    $d = $start->setTime(0, 0);
    $keys = [$d->format('Y-m-d')];
    // shortcut: tak 366 dygn mot trasig data, höj om längre bokningar behövs
    for ($i = 0; $i < 366; $i++) {
        $d = $d->modify('+1 day');
        if ($d >= $end) {
            break;
        }
        $keys[] = $d->format('Y-m-d');
    }
    return $keys;
}

function flow_month_clock(string $at): string
{
    try {
        $dt = new DateTimeImmutable($at);
    } catch (Exception) {
        return '';
    }
    return $dt->format('i') === '00' ? $dt->format('H') : $dt->format('H:i');
}

function flow_month_time_label(string $startsAt, string $endsAt): string
{
    $start = flow_month_clock($startsAt);
    $end = flow_month_clock($endsAt);
    if ($start === '' || $end === '') {
        return '';
    }
    return $start . '–' . $end;
}

function flow_month_place_name(array $row): string
{
    if (function_exists('flow_contacts_sole_paint_booking')) {
        $row = flow_contacts_sole_paint_booking($row);
    }
    $address = trim((string) ($row['address'] ?? ''));
    if ($address !== '') {
        $street = str_contains($address, ',') ? trim(explode(',', $address, 2)[0]) : $address;
        $street = trim((string) preg_replace('/\s+\d+\S*$/u', '', $street));
        if ($street !== '') {
            return $street;
        }
    }
    return trim((string) ($row['customer_name'] ?? ''));
}

function flow_month_sol_label(array $row): string
{
    $job = flow_job_types()['sol'] ?? 'Sol';
    $place = flow_month_place_name($row);
    return $place !== '' ? $job . ' ' . $place : $job;
}

function flow_month_booking_label(array $row, bool $allDay): string
{
    if (function_exists('flow_contacts_sole_paint_booking')) {
        $row = flow_contacts_sole_paint_booking($row);
    }
    $name = trim((string) ($row['customer_name'] ?? ''));
    if ($name === '') {
        $name = flow_month_place_name($row);
    }
    if ($name === '') {
        $name = flow_job_types_label($row);
        if ($name === '') {
            $name = 'Bokning';
        }
    }
    if ($allDay) {
        return $name;
    }
    $time = flow_month_time_label((string) $row['starts_at'], (string) $row['ends_at']);
    return $time !== '' ? $time . ' ' . $name : $name;
}

function flow_month_outlook_label(array $event, bool $allDay): string
{
    $name = trim((string) ($event['title'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($event['who'] ?? ''));
    }
    if ($name === '') {
        $name = 'Outlook';
    }
    if ($allDay) {
        return $name;
    }
    $time = flow_month_time_label((string) ($event['starts_at'] ?? ''), (string) ($event['ends_at'] ?? ''));
    return $time !== '' ? $time . ' ' . $name : $name;
}

function flow_month_sol_bars(array $bookings, DateTimeImmutable $weekMonday): array
{
    $out = [];
    foreach ($bookings as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (!flow_booking_has_job($row, 'sol')) {
            continue;
        }
        if (!flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at'])) {
            continue;
        }
        $place = flow_booking_allday_placement((string) $row['starts_at'], (string) $row['ends_at'], $weekMonday);
        if (!$place) {
            continue;
        }
        $out[] = [
            'row' => $row,
            'col' => max(1, (int) $place['col'] - 1),
            'span' => max(1, (int) $place['span']),
        ];
    }
    return $out;
}

function flow_month_day_items(array $bookings, array $outlookEvents, DateTimeImmutable $day): array
{
    $out = [];
    $key = $day->format('Y-m-d');
    foreach ($bookings as $row) {
        if (!is_array($row)) {
            continue;
        }
        $starts = (string) ($row['starts_at'] ?? '');
        $ends = (string) ($row['ends_at'] ?? '');
        $allDay = flow_booking_is_all_day($starts, $ends);
        $sol = flow_booking_has_job($row, 'sol');
        if ($sol && $allDay) {
            continue;
        }
        if ($allDay) {
            if (flow_month_covers_day($starts, $ends, $day)) {
                $out[] = ['kind' => 'booking', 'row' => $row, 'allday' => true];
            }
            continue;
        }
        if (in_array($key, flow_booking_day_keys($starts, $ends), true)) {
            $out[] = ['kind' => 'booking', 'row' => $row, 'allday' => false];
        }
    }
    foreach ($outlookEvents as $event) {
        if (!is_array($event)) {
            continue;
        }
        $starts = (string) ($event['starts_at'] ?? '');
        $ends = (string) ($event['ends_at'] ?? '');
        $allDay = !empty($event['all_day']) || flow_booking_is_all_day($starts, $ends);
        if ($allDay) {
            if (flow_month_covers_day($starts, $ends, $day)) {
                $out[] = ['kind' => 'outlook', 'event' => $event, 'allday' => true];
            }
            continue;
        }
        try {
            $startDay = (new DateTimeImmutable($starts))->format('Y-m-d');
        } catch (Exception) {
            continue;
        }
        if ($startDay === $key) {
            $out[] = ['kind' => 'outlook', 'event' => $event, 'allday' => false];
        }
    }
    return $out;
}

function flow_month_legend_html(): string
{
    $legend = array_filter(flow_job_config(), static fn (array $job): bool => (int) $job['legend'] > 0);
    uasort($legend, static fn (array $a, array $b): int => $a['legend'] <=> $b['legend']);
    $html = '<div class="mv-legend" aria-label="Färg">';
    foreach ($legend as $key => $job) {
        $html .= '<span class="mv-leg is-' . $key . '">' . e((string) $job['label']) . '</span>';
    }

    return $html . '</div>';
}

function flow_text_or_null(mixed $value): ?string
{
    $value = trim((string) $value);
    return $value === '' ? null : $value;
}

function flow_compose_site_notes(string $installWhat, string $installNote, string $reminderNote): string
{
    $what = trim($installWhat);
    $install = trim($installNote);
    $reminder = trim($reminderNote);
    $lines = [];
    if ($what !== '') {
        $lines[] = $what;
    }
    if ($what !== '' && $install !== '') {
        $lines[] = '';
    }
    if ($install !== '') {
        $lines[] = $install;
    }
    if ($reminder !== '') {
        $lines[] = $reminder;
    }
    return implode("\n", $lines);
}

function flow_booking_site_notes_from_sources(array $booking, ?array $purchase, ?array $reminder): string
{
    $what = '';
    $install = '';
    if (is_array($purchase)) {
        $what = function_exists('flow_ordrar_install_what')
            ? flow_ordrar_install_what($purchase)
            : trim((string) ($purchase['install_what'] ?? ''));
        $install = function_exists('flow_ordrar_install_note')
            ? flow_ordrar_install_note($purchase)
            : trim((string) ($purchase['install_note'] ?? ''));
    }
    $reminderNote = '';
    if (is_array($reminder) && function_exists('flow_reminder_notes_text')) {
        $reminderNote = flow_reminder_notes_text($reminder);
    }
    $composed = flow_compose_site_notes($what, $install, $reminderNote);
    if ($composed !== '') {
        return $composed;
    }
    return trim((string) ($booking['notes'] ?? ''));
}

function flow_booking_site_notes(array $booking, ?FlowStore $store = null): string
{
    $purchase = function_exists('flow_purchase_by_booking')
        ? flow_purchase_by_booking((int) ($booking['id'] ?? 0))
        : null;
    $reminder = null;
    if ($store === null && function_exists('flow_store')) {
        try {
            $store = flow_store();
        } catch (Throwable) {
            $store = null;
        }
    }
    if ($store instanceof FlowStore) {
        if (is_array($purchase)) {
            $reminder = flow_get_reminder($store, (int) ($purchase['reminder_id'] ?? 0));
        }
        if (!is_array($reminder)) {
            $reminder = $store->findOpenReminderByBooking((int) ($booking['id'] ?? 0));
        }
    }
    return flow_booking_site_notes_from_sources($booking, $purchase, is_array($reminder) ? $reminder : null);
}

/**
 * #1454: spår per montörskolumn för dagvyn på dator (.cal-split). flow_calendar_pack_lanes räknar spår över hela dagen,
 * så två samtidiga bokningar hos olika montörer fick --lane-n 2 och skulle bli halva sin montörskolumn. Här packas
 * spåren om inom varje montörskolumn (--who-i) och läggs som split_lane/split_lanes på posten. Veckovyn använder lane/lanes
 * som förut.
 *
 * @param list<array<string, mixed>> $list dagens poster (kind booking|outlook, key, place, lane)
 * @return list<array<string, mixed>>
 */
function flow_calendar_split_lanes(array $list): array
{
    $groups = [];
    foreach ($list as $i => $entry) {
        if (($entry['kind'] ?? '') === 'outlook') {
            $event = is_array($entry['event'] ?? null) ? $entry['event'] : [];
            $row = flow_calendar_outlook_booking_row($event);
            $names = $row !== null ? array_map('strval', flow_assignees_from_row($row)) : flow_calendar_busy_names($event);
        } else {
            $row = is_array($entry['row'] ?? null) ? $entry['row'] : [];
            $names = array_map('strval', flow_assignees_from_row($row));
        }
        $who = flow_calendar_who_idx($names);
        $groups[$who][] = [
            'i' => $i,
            'key' => (string) ($entry['key'] ?? ('i' . $i)),
            'start' => (int) ($entry['place']['row'] ?? 0),
            'end' => (int) ($entry['place']['row'] ?? 0) + (int) ($entry['place']['span'] ?? 0),
        ];
    }
    foreach ($groups as $items) {
        $packed = flow_calendar_pack_lanes(array_map(static fn (array $x): array => ['key' => $x['key'], 'start' => $x['start'], 'end' => $x['end']], $items));
        foreach ($items as $x) {
            $p = $packed[$x['key']] ?? null;
            $lane = is_array($list[$x['i']]['lane'] ?? null) ? $list[$x['i']]['lane'] : [];
            $lane['split_lane'] = $p !== null ? (int) $p['lane'] : 0;
            $lane['split_lanes'] = $p !== null ? max(1, (int) $p['lanes']) : 1;
            $list[$x['i']]['lane'] = $lane;
        }
    }

    return $list;
}

/** Bokningens telefon: sparas även när den är utländsk eller ovanlig (rensad). Null bara när det inte finns några siffror. */
function flow_normalize_booking_phone(mixed $value): ?string
{
    return flow_normalize_phone_store($value);
}

/** Gata, postnummer och ort som en adress. Redigera skickar hela adressen i gatufältet; bara den del som skrivs i ett eget fält ersätts. */
function flow_booking_full_address(string $address, string $postal, string $city): string
{
    $address = trim($address);
    $postal = trim($postal);
    $city = trim($city);
    if ($postal === '' && $city === '') {
        return $address;
    }
    if ($city !== '') {
        $address = (string) preg_replace('/\s*,\s*' . preg_quote($city, '/') . '$/iu', '', $address);
    }
    // «Box 12345» är ett boxnummer, inte ett postnummer.
    if (preg_match('/^(.*?)(?<!\bbox)(?:^|[\s,]+)(\d{3}\s?\d{2})(?:[\s,]+(\p{L}[\p{L}\s\-]*))?$/isu', $address, $m) === 1) {
        $address = $m[1];
        $postal = $postal !== '' ? $postal : $m[2];
        $city = $city !== '' ? $city : trim($m[3] ?? '');
    // shortcut: utan postnummer räknas sista ledet som ort om det är ett eller två ord med versal («Gamla Stan» också); slå upp mot ett ortregister om det blir ett problem.
    } elseif (preg_match('/^(.+?)\s*,\s*(\p{Lu}[\p{L}\-]+(?:\s+\p{Lu}[\p{L}\-]+)?)$/su', $address, $m) === 1) {
        $address = $m[1];
        $city = $city !== '' ? $city : $m[2];
    }
    $postal = (string) preg_replace('/^(\d{3})\s?(\d{2})$/', '$1 $2', $postal);

    return implode(', ', array_filter([$address, trim($postal . ' ' . $city)], static fn (string $s): bool => $s !== ''));
}

function flow_booking_details_from_input(array $input): array
{
    if (flow_copy_core()) { // kund: restiden i kalendern behöver postnummer och ort
        $input['address'] = flow_booking_full_address(
            (string) ($input['address'] ?? ''),
            (string) ($input['postal_code'] ?? $input['postal'] ?? ''),
            (string) ($input['city'] ?? $input['ort'] ?? '')
        );
    }

    return [
        'email' => flow_text_or_null($input['email'] ?? null),
        'phone' => flow_normalize_booking_phone($input['phone'] ?? null),
        'address' => flow_text_or_null($input['address'] ?? null),
        'notes' => flow_text_or_null($input['notes'] ?? null),
    ];
}

function flow_calendar_slots(DateTimeImmutable $day): array
{
    $slots = [];
    $start = $day->setTime(7, 0);
    $limit = $day->setTime(17, 0);
    for ($t = $start; $t < $limit; $t = $t->modify('+30 minutes')) {
        $slots[] = [
            'start' => $t,
            'end' => $t->modify('+30 minutes'),
        ];
    }
    return $slots;
}

function flow_calendar_lane_style(array $lane): string
{
    $n = max(1, (int) ($lane['lanes'] ?? 1));
    $i = max(0, (int) ($lane['lane'] ?? 0));
    $style = '--lane-n:' . $n . ';--lane-i:' . $i;
    if (isset($lane['split_lanes'])) {
        // #1454: dagvyns montörskolumner läser dessa; veckovyn läser --lane-n/--lane-i.
        $style .= ';--split-lane-n:' . max(1, (int) $lane['split_lanes']) . ';--split-lane-i:' . max(0, (int) ($lane['split_lane'] ?? 0));
    }

    return $style;
}

/**
 * Montörerna som får en kolumn i Vecka: Person-filtret, annars hela personalen.
 *
 * @return list<string>
 */
function flow_calendar_who_columns(): array
{
    $company = function_exists('flow_selected_company') ? flow_selected_company() : null;
    $staff = array_values(array_map('strval', flow_filter_staff($company)));
    $who = flow_booking_who_filter();
    if ($who === null || $who === '') {
        return $staff;
    }
    $keep = [];
    foreach (explode(',', $who) as $part) {
        $name = flow_resolve_person_name(trim($part), $company);
        if ($name !== null) {
            $keep[mb_strtolower($name, 'UTF-8')] = true;
        }
    }
    $cols = array_values(array_filter($staff, static fn (string $n): bool => isset($keep[mb_strtolower($n, 'UTF-8')])));

    return $cols === [] ? $staff : $cols;
}

/**
 * Montörens kolumn i Vecka (index i flow_calendar_who_columns), eller -1 om ingen av namnen har en kolumn.
 *
 * @param list<string> $names
 */
function flow_calendar_who_idx(array $names): int
{
    foreach ($names as $name) {
        foreach (flow_calendar_who_columns() as $i => $col) {
            if (mb_strtolower($col, 'UTF-8') === mb_strtolower(trim((string) $name), 'UTF-8')) {
                return $i;
            }
        }
    }

    return -1;
}

/**
 * Kolumn i Vecka (CSS läser --who-i/--who-n). Utan känd montör, bokning eller upptagen-händelse,
 * ritas kortet smalt i en egen kolumn efter montörerna (data-who-none; kalender-vyer.js lägger till den kolumnen).
 *
 * @param list<string> $names
 */
function flow_calendar_who_style(array $names): string
{
    $n = count(flow_calendar_who_columns());
    $idx = flow_calendar_who_idx($names);

    return ';--who-n:' . $n . ';--who-i:' . ($idx < 0 ? $n : $idx);
}

/** @param list<string> $names */
function flow_calendar_who_none_attr(array $names): string
{
    return flow_calendar_who_idx($names) < 0 ? ' data-who-none="1"' : '';
}

/** Namn som en Outlook-händelse gäller («Elin, Kim» när posten ligger i flera kalendrar). @return list<string> */
function flow_calendar_busy_names(array $event): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string) ($event['who'] ?? ''))), static fn (string $n): bool => $n !== ''));
}

function flow_calendar_busy_data_attrs(array $event): string
{
    $starts = '';
    $ends = '';
    try {
        if (!empty($event['starts_at'])) {
            $starts = (new DateTimeImmutable((string) $event['starts_at']))->format('Y-m-d\TH:i');
        }
        if (!empty($event['ends_at'])) {
            $ends = (new DateTimeImmutable((string) $event['ends_at']))->format('Y-m-d\TH:i');
        }
    } catch (Exception) {
        $starts = '';
        $ends = '';
    }
    $pairs = [
        'data-who' => (string) ($event['who'] ?? ''),
        'data-title' => (string) ($event['title'] ?? ''),
        'data-starts' => $starts,
        'data-ends' => $ends,
        'data-allday' => !empty($event['all_day']) ? '1' : '0',
    ];
    $html = '';
    foreach ($pairs as $name => $value) {
        $html .= ' ' . $name . '="' . e($value) . '"';
    }
    if (flow_copy_core()) {
        require_once __DIR__ . '/calendar/smart.php';
        $p = flow_calendar_person_color(flow_calendar_busy_names($event));
        $html .= $p !== null ? ' data-p="' . $p . '"' : '';
    }
    return $html;
}

/**
 * ?open= på kalendern: hämta bokningen, ställ vecka eller dag så fönstret
 * innehåller starts_at, och vid behov kontor plus who=all/job=all så raden ritas.
 * ?series_id=&occ= gör samma sak för en seriegång på dess nuvarande tid, men ger null: gången har ingen egen bokningsrad.
 *
 * @return array<string, mixed>|null
 */
function flow_bookings_apply_open(FlowStore $store): ?array
{
    $id = max(0, (int) ($_GET['open'] ?? 0));
    $series = $id > 0 ? 0 : (int) ($_GET['series_id'] ?? 0);
    if ($id <= 0 && $series <= 0) {
        return null;
    }
    if ($series > 0) {
        $occ = is_string($_GET['occ'] ?? null) ? $_GET['occ'] : '';
        try {
            $s = flow_series_load($store, $series);
            $hit = flow_series_assert_occurrence($store, $s, $occ);
        } catch (InvalidArgumentException) {
            return null; // avbokad eller borta: ?monday= i länken gäller
        }
        $row = flow_series_row($s, $hit['exc'], $occ, $hit['n']);
    } else {
        $row = flow_get_booking($store, $id);
    }
    if (!is_array($row) || trim((string) ($row['starts_at'] ?? '')) === '') {
        return null;
    }
    $_GET['co'] = flow_booking_company($row);
    if (!flow_booking_matches_filter($row, flow_booking_who_filter(), flow_booking_job_filter())) {
        $_GET['who'] = 'all';
        $_GET['job'] = 'all';
    }
    try {
        $start = new DateTimeImmutable((string) $row['starts_at']);
    } catch (Exception) {
        return $series > 0 ? null : $row;
    }
    $weekday = (int) $start->format('N');
    if (flow_booking_view() === 'day' && $weekday < 6) {
        $_GET['d'] = $start->format('Y-m-d');
    } else {
        if ($weekday >= 6) {
            unset($_GET['view']);
            $_GET['full'] = '1'; // mån–fre visar inte helgen: öppna «Hela veckan» så bokningen syns
        }
        $_GET['w'] = (string) flow_week_offset_for_monday(flow_monday_of($start));
    }
    return $series > 0 ? null : $row;
}

/** full=1 ("Hela veckan"): bara kärnkunder, bara veckovyn. */
function flow_calendar_full_week(): bool
{
    return flow_copy_core() && flow_booking_view() === 'week' && (string) ($_GET['full'] ?? '') === '1';
}

/**
 * Antal dagkolumner i veckovyn: 5 (mån–fre), 7 bara när användaren valt «Hela veckan» (full=1).
 * En helgbokning tvingar aldrig fram lör/sön. Minns svaret för ramen (flow_calendar_frame).
 */
function flow_calendar_week_cols(): int
{
    return $GLOBALS['_FLOW_CAL_COLS'] = flow_calendar_full_week() ? 7 : 5;
}

function flow_calendar_visible_window(): array
{
    $weekOffset = (int) ($_GET['w'] ?? 0);
    if (!isset($_GET['w']) && isset($_GET['monday'])) {
        try {
            $jump = new DateTimeImmutable((string) $_GET['monday'], new DateTimeZone(date_default_timezone_get()));
            $weekOffset = flow_week_offset_for_monday(flow_monday_of($jump));
        } catch (Exception) {
            $weekOffset = 0;
        }
    }
    $focusDay = null;
    if (flow_booking_view() === 'day') {
        $focusDay = flow_calendar_focus_day();
        $weekOffset = flow_week_offset_for_monday(flow_monday_of($focusDay));
    }
    $monday = flow_week_monday($weekOffset);
    $monthView = flow_booking_view() === 'month';
    $monthDate = $monday->modify('first day of this month')->setTime(0, 0);
    $monthMondays = flow_mondays_in_month((int) $monthDate->format('Y'), (int) $monthDate->format('n'));
    if ($monthMondays === []) {
        $monthMondays = [$monday];
    }
    if ($monthView) {
        $rangeFrom = $monthMondays[0];
        $rangeTo = end($monthMondays)->modify('+5 days');
    } else {
        $rangeFrom = $monday;
        $rangeTo = $monday->modify(flow_calendar_full_week() ? '+7 days' : '+5 days');
    }
    return [
        'weekOffset' => $weekOffset,
        'monday' => $monday,
        'monthView' => $monthView,
        'monthDate' => $monthDate,
        'monthMondays' => $monthMondays,
        'rangeFrom' => $rangeFrom,
        'rangeTo' => $rangeTo,
        'day' => $focusDay,
    ];
}

function flow_calendar_wave_booking_html(array $row, array $place, array $lane, bool $allDay): string
{
    $style = $allDay
        ? 'grid-column: ' . (int) $place['col'] . ' / span ' . (int) $place['span'] . '; grid-row: ' . ((int) ($lane['lane'] ?? 0) + 1)
        : 'grid-row: ' . (int) $place['row'] . ' / span ' . (int) $place['span'] . '; ' . flow_calendar_lane_style($lane);
    $names = array_map('strval', flow_assignees_from_row($row));
    if (!$allDay) {
        $style .= '; --ord: ' . flow_calendar_order_key((string) ($row['starts_at'] ?? '')) . flow_calendar_who_style($names);
    }
    $overlap = !empty($lane['overlap']) ? ' data-overlap="1"' : '';
    $extra = $allDay ? ' wg-allday-item' : '';
    $dubbel = $GLOBALS['_FLOW_CAL_DUBBEL'][(string) (int) ($row['id'] ?? 0)] ?? null; // bara kärnkund, satt av sidan
    if ($dubbel !== null) {
        $extra .= ' is-dubbel';
        $overlap .= $dubbel ? ' id="cal-dubbel-1"' : '';
    }
    return '<button class="wg-item' . $extra . ' ' . e(flow_booking_job_class($row)) . '" type="button" data-js="edit-booking" data-wave="bookings" style="' . e($style) . '"' . $overlap . ($allDay ? '' : flow_calendar_who_none_attr($names)) . flow_booking_data_attrs($row) . '>'
        . flow_booking_summary_html($row)
        . '</button>';
}

function flow_calendar_wave_outlook_html(array $event, array $place, array $lane, bool $allDay): string
{
    $style = $allDay
        ? 'grid-column: ' . (int) $place['col'] . ' / span ' . (int) $place['span'] . '; grid-row: ' . ((int) ($lane['lane'] ?? 0) + 1)
        : 'grid-row: ' . (int) $place['row'] . ' / span ' . (int) $place['span'] . '; ' . flow_calendar_lane_style($lane);
    $overlap = !empty($lane['overlap']) ? ' data-overlap="1"' : '';
    $extra = $allDay ? ' wg-allday-item' : '';
    if (!$allDay) {
        $style .= '; --ord: ' . flow_calendar_order_key((string) ($event['starts_at'] ?? ''));
    }
    $row = flow_calendar_outlook_booking_row($event);
    $none = '';
    if ($row !== null) {
        $names = array_map('strval', flow_assignees_from_row($row));
        if (!$allDay) {
            $style .= flow_calendar_who_style($names);
            $none = flow_calendar_who_none_attr($names);
        }
        return '<button class="wg-item' . $extra . ' ' . e(flow_booking_job_class($row)) . '" type="button" data-js="edit-booking" data-wave="bookings" style="' . e($style) . '"' . $overlap . $none . flow_booking_data_attrs($row) . '>'
            . flow_calendar_outlook_inner_html($event, $allDay)
            . '</button>';
    }
    // Upptagen i någons Outlook: personens kolumn (Elin, Kim … när posten ligger i flera kalendrar).
    $busyNames = flow_calendar_busy_names($event);
    if (!$allDay) {
        $style .= flow_calendar_who_style($busyNames);
        $none = flow_calendar_who_none_attr($busyNames);
    }
    return '<div class="wg-item' . $extra . ' is-outlook is-internal' . (flow_copy_core() ? ' is-readonly' : '') . '" data-js="outlook-busy" data-wave="outlook" style="' . e($style) . '"' . $overlap . $none . flow_calendar_busy_data_attrs($event) . '>'
        . flow_calendar_outlook_inner_html($event, $allDay)
        . (flow_copy_core() ? '<span class="wg-ro">🔒 Skrivskyddad</span>' : '')
        . '</div>';
}

function flow_calendar_wave_month_html(array $item): string
{
    if (($item['kind'] ?? '') === 'outlook') {
        $event = is_array($item['event'] ?? null) ? $item['event'] : [];
        $row = flow_calendar_outlook_booking_row($event);
        if ($row !== null) {
            return '<button class="mv-item ' . e(flow_booking_job_class($row)) . '" type="button" data-js="edit-booking" data-wave="bookings"' . flow_booking_data_attrs($row) . '>'
                . e(flow_month_outlook_label($event, !empty($item['allday'])))
                . '</button>';
        }
        return '<div class="mv-item is-outlook" data-js="outlook-busy" data-wave="outlook"' . flow_calendar_busy_data_attrs($event) . '>'
            . e(flow_month_outlook_label($event, !empty($item['allday'])))
            . '</div>';
    }
    return '<button class="mv-item ' . e(flow_booking_job_class($item['row'])) . '" type="button" data-js="edit-booking" data-wave="bookings"' . flow_booking_data_attrs($item['row']) . '>'
        . flow_booking_rep_icon($item['row'])
        . e(flow_month_booking_label($item['row'], !empty($item['allday'])))
        . '</button>';
}

function flow_calendar_wave_payload(array $bookings, array $outlookEvents, DateTimeImmutable $monday, bool $monthView, ?array $officeBookings = null): array
{
    if ($officeBookings !== null) {
        $prepared = flow_calendar_prepare_visible($bookings, $officeBookings, $outlookEvents);
        $bookings = $prepared['bookings'];
        $outlookEvents = $prepared['outlook'];
    } else {
        $outlookEvents = flow_calendar_merge_outlook(flow_calendar_drop_duplicate_outlook($outlookEvents, $bookings));
    }
    $days = [];
    $cols = $monthView ? 5 : flow_calendar_week_cols();
    for ($i = 0; $i < $cols; $i++) {
        $days[] = $monday->modify('+' . $i . ' days');
    }
    $outside = $monthView
        ? ['early' => [], 'late' => []]
        : flow_calendar_outside_hours($bookings, $outlookEvents, $days);
    $timed = [];
    $allday = [];
    $month = [];
    $sols = [];
    if (!$monthView) {
        foreach ($days as $day) {
            $timed[$day->format('Y-m-d')] = [];
        }
    }

    $allDayRows = [];
    $outlookAllDay = [];
    $byDay = [];
    $outlookByDay = [];
    if (!$monthView) {
    foreach ($bookings as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at'])) {
            $place = flow_booking_allday_placement((string) $row['starts_at'], (string) $row['ends_at'], $monday, $cols);
            if ($place) {
                $allDayRows[] = ['row' => $row, 'place' => $place];
            }
            continue;
        }
        foreach (flow_booking_day_keys((string) $row['starts_at'], (string) $row['ends_at']) as $key) {
            $byDay[$key][] = $row;
        }
    }
    foreach ($outlookEvents as $event) {
        if (!is_array($event)) {
            continue;
        }
        if (!empty($event['all_day'])) {
            $place = flow_booking_allday_placement((string) $event['starts_at'], (string) $event['ends_at'], $monday, $cols);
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
        $allDayPack[] = ['key' => 'b' . $idx, 'start' => (int) $item['place']['col'], 'end' => (int) $item['place']['col'] + (int) $item['place']['span']];
    }
    foreach ($outlookAllDay as $idx => $item) {
        $allDayPack[] = ['key' => 'o' . $idx, 'start' => (int) $item['place']['col'], 'end' => (int) $item['place']['col'] + (int) $item['place']['span']];
    }
    $allDayLanes = flow_calendar_pack_lanes($allDayPack);
    $alldayEntries = [];
    foreach ($outlookAllDay as $idx => $item) {
        $alldayEntries[] = ['kind' => 'outlook', 'key' => 'o' . $idx, 'event' => $item['event'], 'place' => $item['place']];
    }
    foreach ($allDayRows as $idx => $item) {
        $alldayEntries[] = ['kind' => 'booking', 'key' => 'b' . $idx, 'row' => $item['row'], 'place' => $item['place']];
    }
    foreach (flow_calendar_paint_order($alldayEntries) as $entry) {
        $lane = $allDayLanes[$entry['key']] ?? ['lane' => 0, 'overlap' => false];
        if (($entry['kind'] ?? '') === 'outlook') {
            $allday[] = flow_calendar_wave_outlook_html($entry['event'], $entry['place'], $lane, true);
        } else {
            $allday[] = flow_calendar_wave_booking_html($entry['row'], $entry['place'], $lane, true);
        }
    }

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
        $list = flow_calendar_split_lanes($list);
        foreach (flow_calendar_paint_order($list) as $entry) {
            $lane = $lanes[$entry['key']] ?? ['lane' => 0, 'lanes' => 1, 'overlap' => false];
            // #1454: spåren per montörskolumn ligger på posten; slå ihop dem så vågen skriver --split-lane-*.
            foreach (['split_lane', 'split_lanes'] as $sk) {
                if (isset($entry['lane'][$sk])) {
                    $lane[$sk] = $entry['lane'][$sk];
                }
            }
            if (($entry['kind'] ?? '') === 'outlook') {
                $timed[$key][] = flow_calendar_wave_outlook_html($entry['event'], $entry['place'], $lane, false);
            } else {
                $timed[$key][] = flow_calendar_wave_booking_html($entry['row'], $entry['place'], $lane, false);
            }
        }
    }
    }

    if ($monthView) {
        $monthDate = $monday->modify('first day of this month')->setTime(0, 0);
        $monthMondays = flow_mondays_in_month((int) $monthDate->format('Y'), (int) $monthDate->format('n'));
        if ($monthMondays === []) {
            $monthMondays = [$monday];
        }
        foreach ($monthMondays as $weekMonday) {
            $solBars = flow_month_sol_bars($bookings, $weekMonday);
            $solHtml = [];
            foreach ($solBars as $bar) {
                $solHtml[] = '<button class="mv-sol is-sol" type="button" data-js="edit-booking" data-wave="bookings" style="grid-column: ' . (int) $bar['col'] . ' / span ' . (int) $bar['span'] . '"' . flow_booking_data_attrs($bar['row']) . '>'
                    . e(flow_month_sol_label($bar['row']))
                    . '</button>';
            }
            $sols[$weekMonday->format('Y-m-d')] = $solHtml;
            for ($d = 0; $d < 5; $d++) {
                $day = $weekMonday->modify('+' . $d . ' days');
                $items = [];
                foreach (flow_calendar_paint_order(flow_month_day_items($bookings, $outlookEvents, $day)) as $item) {
                    $items[] = flow_calendar_wave_month_html($item);
                }
                $month[$day->format('Y-m-d')] = $items;
            }
        }
    }

    return [
        'timed' => $timed,
        'allday' => $allday,
        'allday_rows' => count($allday) + 1,
        'month' => $month,
        'sols' => $sols,
        'early' => $outside['early'],
        'late' => $outside['late'],
    ];
}

function flow_calendar_wave_release(): void
{
    if (function_exists('flow_release_session')) {
        flow_release_session();

        return;
    }
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function flow_calendar_respond_wave(FlowStore $store, string $intent): never
{
    $win = flow_calendar_visible_window();
    $monday = $win['monday'];
    $monthView = $win['monthView'];
    $who = flow_booking_who_filter();
    $job = flow_booking_job_filter();
    flow_calendar_wave_release();
    flow_calendar_share_reads(true);
    if ($intent === 'calendar-bookings') {
        $waveStarted = microtime(true);
        $loaded = flow_calendar_loaded_bookings($store, $win['rangeFrom'], $win['rangeTo']);
        flow_calendar_remember_rows($loaded['rows']);
        $flowWarmStarted = microtime(true);
        flow_calendar_warm_contacts($loaded['rows']);
        if (function_exists('flow_calendar_perf_add')) {
            flow_calendar_perf_add('contacts', microtime(true) - $flowWarmStarted);
        }
        $flowRenderStarted = microtime(true);
        $payload = flow_calendar_bookings_body($loaded['rows'], $monday, $monthView);
        if (function_exists('flow_calendar_perf_add')) {
            flow_calendar_perf_add('render', microtime(true) - $flowRenderStarted);
        }
        if (function_exists('flow_timing_add')) {
            flow_timing_add('calendar_bookings', microtime(true) - $waveStarted);
        }
        flow_json($payload);
    }
    // Personer som finns i flera av kundens bolag: tiden är upptagen även här, utan uppgifter om bokningen. Före Outlook, som kan släppa databasen.
    $elsewhere = [];
    if ($job === null && flow_copy_core()) {
        require_once __DIR__ . '/calendar/smart.php';
        $elsewhere = flow_calendar_busy_elsewhere_events($store, $who, $win['rangeFrom'], $win['rangeTo']);
    }
    $outlook = [];
    $stale = false;
    $outlookRefresh = null;
    if (flow_calendar_include_outlook($job)) {
        try {
            $read = flow_calendar_outlook_refresh(
                $monthView ? $win['rangeFrom'] : $monday,
                $who,
                $monthView ? $win['rangeTo'] : null
            );
            $outlook = is_array($read['events'] ?? null) ? $read['events'] : [];
            $stale = !empty($read['stale']);
            $outlookRefresh = is_array($read['refresh'] ?? null) ? $read['refresh'] : null;
            if (!empty($outlookRefresh['partial'])) {
                $stale = true;
            }
        } catch (Throwable $e) {
            error_log('calendar outlook wave ' . $e::class);
            $outlook = [];
            $stale = true;
            $outlookRefresh = ['count' => 0, 'skipped' => 'osparad', 'people' => 0, 'company' => '', 'ms' => 0];
        }
    }
    $outlook = array_merge($outlook, $elsewhere);
    // Mejlkonton PR10: upptaget ur kundens kopplade konton (bara kund > 1, bara när en växel är på; laddas lat). Aldrig bokningar.
    if ($job === null && function_exists('flow_tenant_config_tenant') && flow_tenant_config_tenant() > 1) {
        try {
            require_once __DIR__ . '/mail_calendar/Busy.php';
            $outlook = array_merge($outlook, flow_mail_calendar_busy_events($monthView ? $win['rangeFrom'] : $monday, $monthView ? $win['rangeTo'] : $monday->modify('+7 days')));
        } catch (Throwable $e) {
            error_log('calendar busy wave ' . $e::class);
        }
    }
    $loaded = flow_calendar_loaded_bookings($store, $win['rangeFrom'], $win['rangeTo']);
    flow_calendar_remember_rows(array_merge($loaded['rows'], $loaded['office']));
    flow_calendar_warm_contacts(array_merge($loaded['rows'], $loaded['office']));
    $before = flow_calendar_wave_payload($loaded['rows'], [], $monday, $monthView);
    $after = flow_calendar_wave_payload($loaded['rows'], $outlook, $monday, $monthView, $loaded['office']);
    $delta = flow_calendar_wave_delta($before, $after);
    $staleLabel = $stale ? 'uppdateras…' : '';
    if (is_array($outlookRefresh) && !empty($outlookRefresh['partial'])) {
        $stale = true;
        $failedN = (int) ($outlookRefresh['failed'] ?? 0);
        $staleLabel = $failedN === 1 ? 'en kalender är gammal' : 'några kalendrar är gamla';
    }
    $payload = ['ok' => true, 'wave' => 'outlook', 'stale' => $stale, 'stale_label' => $staleLabel, 'key' => flow_calendar_state_key(), 'delta' => $delta];
    if (is_array($outlookRefresh)) {
        $payload['outlook_refresh'] = $outlookRefresh;
    }
    if ((string) ($_GET['cal_delta'] ?? '') === '1') {
        flow_json($payload);
    }
    flow_json($payload + $after);
}

/** @param list<array<string, mixed>> $rows */
function flow_calendar_warm_contacts(array $rows): void
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_contacts_sole_load_ids')) {
        return;
    }
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['contact_id'] ?? ''));
        if ($id !== '') {
            $ids[$id] = $id;
        }
    }
    if ($ids === []) {
        return;
    }
    $cache = (isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']))
        ? $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']
        : [];
    $missing = false;
    foreach ($ids as $id) {
        if (!array_key_exists($id, $cache)) {
            $missing = true;
            break;
        }
    }
    if ($missing) {
        $GLOBALS['_FLOW_CAL_CONTACT_MISS'] = (int) ($GLOBALS['_FLOW_CAL_CONTACT_MISS'] ?? 0) + 1;
    }
    flow_contacts_sole_load_ids(array_values($ids));
}

/** Upprepningstecknet efter tiden. Tomt för en vanlig bokning (ingen series_id). */
function flow_booking_rep_icon(array $row): string
{
    if (empty($row['series_id'])) {
        return '';
    }

    return '<svg class="rep-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Upprepas"><path d="M17 2l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 22l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>';
}

function flow_booking_data_attrs(array $row): string
{
    $row = flow_booking_shown_row($row);
    $starts = (new DateTimeImmutable($row['starts_at']))->format('Y-m-d\TH:i');
    $pairs = [
        'data-id' => (string) (int) $row['id'],
        'data-editable' => '1',
        'data-customer' => (string) $row['customer_name'],
        'data-email' => (string) ($row['email'] ?? ''),
        'data-phone' => flow_normalize_booking_phone($row['phone'] ?? null) ?? '',
        'data-address' => (string) ($row['address'] ?? ''),
        // Sparad kalenderanteckning. Inte omkomponerad från order/påminnelse,
        // annars ser Spara ut att misslyckas när bakgrunden har install_note.
        'data-notes' => trim((string) ($row['notes'] ?? '')),
        'data-assignees' => flow_assignees_join(flow_assignees_from_row($row)),
        'data-job' => (string) ($row['job_type'] ?? ''),
        'data-starts' => $starts,
        'data-ends' => (new DateTimeImmutable($row['ends_at']))->format('Y-m-d\TH:i'),
        'data-allday' => flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at']) ? '1' : '0',
        'data-when' => flow_calendar_when_label((string) $row['starts_at'], (string) $row['ends_at']),
    ];
    if (!empty($row['series_id'])) {
        // Återkommande bokning (kö punkt 8): arket skickar tillbaka series_id + occ_date + scope, aldrig det syntetiska id:t.
        $pairs += [
            'data-series' => (string) (int) $row['series_id'],
            'data-occ' => (string) ($row['series_occ'] ?? ''),
            'data-series-no' => (string) (int) ($row['series_no'] ?? 0),
            'data-series-total' => (string) (int) ($row['series_total'] ?? 0),
            'data-series-text' => (string) ($row['series_text'] ?? ''),
            'data-series-short' => (string) ($row['series_short'] ?? ''),
            'data-series-next' => (string) ($row['series_next'] ?? ''),
            'data-rep-freq' => (string) ($row['rep_freq'] ?? ''),
            'data-rep-days' => (string) ($row['rep_days'] ?? ''),
            'data-rep-end' => (string) ($row['rep_end'] ?? ''),
            'data-rep-count' => (string) ($row['rep_count'] ?? ''),
            'data-rep-until' => (string) ($row['rep_until'] ?? ''),
        ];
    }
    $links = flow_calendar_booking_links($row);
    if ($links['order'] !== '') {
        $pairs['data-order'] = $links['order'];
    }
    if ($links['reminder'] !== '') {
        $pairs['data-reminder'] = $links['reminder'];
    }
    $html = '';
    foreach ($pairs as $name => $value) {
        $html .= ' ' . $name . '="' . e($value) . '"';
    }
    if (flow_copy_core()) {
        require_once __DIR__ . '/calendar/smart.php';
        $html .= flow_calendar_smart_attrs($row);
    }
    return $html;
}

function flow_booking_street(?string $address): string
{
    $address = trim((string) $address);
    if ($address === '') {
        return '';
    }
    if (function_exists('flow_reminder_street')) {
        return flow_reminder_street($address);
    }
    $address = trim((string) preg_replace('/\b\d{3}\s?\d{2}\b/u', ' ', $address));
    $address = trim((string) preg_replace('/\s+/u', ' ', $address), " \t\n\r\0\x0B,");
    if (str_contains($address, ',')) {
        return trim((string) explode(',', $address, 2)[0]);
    }
    return $address;
}

function flow_booking_city(?string $address): string
{
    $address = trim((string) $address);
    if ($address === '') {
        return '';
    }
    if (str_contains($address, ',')) {
        $parts = array_map('trim', explode(',', $address));
        $last = (string) end($parts);
    } else {
        $last = $address;
    }
    $last = trim((string) preg_replace('/^\d{3}\s?\d{2}(?:\s+|$)/u', '', $last));
    if ($last === '') {
        return '';
    }
    if (preg_match('/\b(\p{Lu}[\p{L}-]+(?:\s+\p{Lu}[\p{L}-]+)?)$/u', $last, $m)) {
        return $m[1];
    }
    return $last;
}

function flow_booking_job_class(array $row): string
{
    $jobs = flow_job_types_from_row($row);
    if ($jobs === []) {
        return 'is-none';
    }
    return implode(' ', array_map(static fn(string $job): string => 'is-' . $job, $jobs));
}

function flow_booking_address_lead(?string $address): string
{
    $address = trim((string) $address);
    if ($address === '') {
        return '';
    }
    $street = flow_booking_street($address);
    $city = flow_booking_city($address);
    $post = '';
    if (preg_match('/\b(\d{3})\s?(\d{2})\b/u', $address, $m)) {
        $post = $m[1] . ' ' . $m[2];
    }
    $tail = trim($post . ($city !== '' ? ' ' . $city : ''));
    $streetKey = mb_strtolower($street);
    $cityKey = mb_strtolower($city);
    $tailKey = mb_strtolower($tail);
    // En rad; CSS radbryter bara om rutan är för smal.
    if ($street !== '' && $tail !== '' && $streetKey !== $tailKey && $streetKey !== $cityKey) {
        return $street . ', ' . $tail;
    }
    if ($street !== '') {
        return $street;
    }
    $parts = array_values(array_filter(array_map('trim', explode(',', $address)), static fn(string $part): bool => $part !== ''));
    return $parts !== [] ? implode(', ', $parts) : $address;
}

/**
 * Målar kundfält när kontakten finns. En stängd butik lämnar raden,
 * så en rubrik utan öppen databas inte kastar.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_booking_shown_row(array $row): array
{
    if (!function_exists('flow_contacts_sole_paint_booking')) {
        return $row;
    }
    try {
        return flow_contacts_sole_paint_booking($row);
    } catch (Throwable) {
        return $row;
    }
}

function flow_booking_summary_meta(array $row): string
{
    $row = flow_booking_shown_row($row);
    $job = flow_job_types_label($row);
    $parts = [
        $job,
        trim((string) ($row['customer_name'] ?? '')),
    ];
    $parts = array_values(array_filter($parts, static fn(string $part): bool => $part !== ''));
    return $parts !== [] ? implode(' · ', $parts) : '';
}

function flow_booking_summary_lead(array $row): string
{
    $row = flow_booking_shown_row($row);
    $address = flow_booking_address_lead($row['address'] ?? null);
    if ($address !== '') {
        return $address;
    }
    $meta = flow_booking_summary_meta($row);
    return $meta !== '' ? $meta : 'Bokning';
}

function flow_booking_summary_html(array $row): string
{
    $row = flow_booking_shown_row($row);
    $address = flow_booking_address_lead($row['address'] ?? null);
    $customer = trim((string) ($row['customer_name'] ?? ''));
    $allDay = flow_booking_is_all_day((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''));
    $time = $allDay ? '' : flow_calendar_time_label((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''));
    $html = $time !== '' ? '<span class="wg-time">' . e($time) . flow_booking_rep_icon($row) . '</span>' : '';
    if ($allDay) {
        // Mobillistan visar vilka dagar en heldagsbokning gäller (i rutnätet syns det av bredden).
        $html .= '<span class="wg-time wg-days">' . e(flow_calendar_when_label((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''))) . '</span>';
    }
    if ($address !== '') {
        $html .= '<strong class="wg-lead">' . e($address) . '</strong>';
        if ($customer !== '') {
            $html .= '<span class="wg-meta">' . e($customer) . '</span>';
        }
        return $html;
    }
    if ($customer !== '') {
        return $html . '<strong class="wg-lead">' . e($customer) . '</strong>';
    }
    $job = flow_job_types_label($row);
    return $html . '<strong class="wg-lead">' . e($job !== '' ? $job : 'Bokning') . '</strong>';
}

function flow_booking_title(array $row): string
{
    $row = flow_booking_shown_row($row);
    $job = flow_job_types_label($row);
    $parts = array_filter([$row['customer_name'], $job, flow_assignees_join(flow_assignees_from_row($row))]);
    return implode(' · ', $parts) ?: 'Bokning';
}

function flow_calendar_log_path(): string
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH'])) {
        return (string) $GLOBALS['_FLOW_CALENDAR_LOG_PATH'];
    }
    $dir = dirname(flow_json_path());
    if (str_replace('\\', '/', $dir) === str_replace('\\', '/', flow_data_dir())) {
        return flow_data_file('calendar-log.json');
    }
    return $dir . '/calendar-log.json';
}

function flow_calendar_log_labels(): array
{
    return [
        'booked' => 'Bokad',
        'cancelled' => 'Avbokad',
        'rescheduled' => 'Ombokad',
        'sms' => 'Skickade sms',
        'mail' => 'Skickade mail',
    ];
}

function flow_calendar_log_label(string $type): string
{
    return flow_calendar_log_labels()[$type] ?? '';
}

function flow_calendar_log_empty(): array
{
    return [
        'entries' => [],
        'backfilled' => false,
    ];
}

function flow_calendar_log_normalize(array $data): array
{
    $entries = $data['entries'] ?? $data;
    if (!is_array($entries)) {
        $entries = [];
    }
    $clean = [];
    foreach ($entries as $entry) {
        if (is_array($entry)) {
            $clean[] = $entry;
        }
    }
    return [
        'entries' => $clean,
        'backfilled' => !empty($data['backfilled']),
    ];
}

function flow_calendar_log_file_mode(): bool
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH'])) {
        return true;
    }

    return function_exists('flow_json_sql_rollback') && flow_json_sql_rollback('calendar_log_json');
}

function flow_calendar_log_read(): array
{
    if (!flow_calendar_log_file_mode()) {
        if (function_exists('flow_log_doc_get')) {
            $data = flow_log_doc_get('calendar_log');
            if (is_array($data)) {
                return flow_calendar_log_merge_rows(flow_calendar_log_normalize($data));
            }
        }
        $pdo = function_exists('flow_sql_store_pdo') ? flow_sql_store_pdo() : null;
        if ($pdo instanceof PDO && function_exists('flow_sql_doc_get')) {
            $data = flow_sql_doc_get($pdo, 'calendar_log');
            if (is_array($data)) {
                return flow_calendar_log_merge_rows(flow_calendar_log_normalize($data));
            }
        }
        $hasSql = ($pdo instanceof PDO) || (function_exists('flow_log_pdo_raw') && flow_log_pdo_raw() instanceof PDO);
        if ($hasSql || (function_exists('flow_data_type_forced') && flow_data_type_forced('sql', 'calendar_log'))) {
            return flow_calendar_log_merge_rows(flow_calendar_log_empty());
        }
    }
    $path = flow_calendar_log_path();
    if (!is_file($path) || !is_readable($path)) {
        return flow_calendar_log_merge_rows(flow_calendar_log_empty());
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return flow_calendar_log_merge_rows(flow_calendar_log_empty());
    }
    return flow_calendar_log_merge_rows(flow_calendar_log_normalize($data));
}

/**
 * Dokumentrader först, sedan händelserader. Samma id: händelseraden vinner.
 *
 * @param list<array<string, mixed>> $docEntries
 * @param list<array<string, mixed>> $lineEntries
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_merge_lists(array $docEntries, array $lineEntries): array
{
    $loose = [];
    $byId = [];
    $take = static function (array $entry) use (&$loose, &$byId): void {
        $id = (int) ($entry['id'] ?? 0);
        if ($id <= 0) {
            $loose[] = $entry;
            return;
        }
        $byId[$id] = $entry;
    };
    foreach ($docEntries as $entry) {
        if (is_array($entry)) {
            $take($entry);
        }
    }
    // shortcut: id är max+1 utan lås, så två samtidiga rader kan dela id; byt till radtabellens egna id om loggen ska kunna rensas per rad
    $seen = [];
    $byIdKey = [];
    foreach ($lineEntries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $id = (int) ($entry['id'] ?? 0);
        if ($id <= 0) {
            $loose[] = $entry;
            continue;
        }
        $key = (string) ($entry['type'] ?? '') . "\0" . (string) ($entry['booking_id'] ?? '') . "\0" . (string) ($entry['at'] ?? '');
        // Samma fysiska rad hämtas ofta två gånger ($lines + $extraLines): hoppa över den.
        if (isset($seen[$id . "\0" . $key])) {
            continue;
        }
        $seen[$id . "\0" . $key] = true;
        if (isset($byIdKey[$id]) && $byIdKey[$id] !== $key) {
            $loose[] = $entry;
            continue;
        }
        $byIdKey[$id] = $key;
        $take($entry);
    }
    ksort($byId);
    return array_merge($loose, array_values($byId));
}

/** En loggrad per händelse. Dokumentet är kvar för äldre rader och för en hel omskrivning. */
function flow_calendar_log_merge_rows(array $data): array
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !function_exists('flow_log_lines_decoded')) {
        return $data;
    }
    $extra = flow_log_lines_decoded('calendar_event');
    if (!is_array($extra) || $extra === []) {
        return $data;
    }
    $data['entries'] = flow_calendar_log_merge_lists($data['entries'], $extra);
    return $data;
}

function flow_calendar_log_store_row(array $entry): bool
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !function_exists('flow_log_line_append_raw')) {
        return false;
    }
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line) || $line === '') {
        return false;
    }
    return flow_log_line_append_raw('calendar_event', $line);
}

/** Tar bort utpekade händelserader. En omskrivning av dokumentet rör inte övriga rader. */
function flow_calendar_log_rows_drop_ids(array $ids): void
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !function_exists('flow_log_pdo')) {
        return;
    }
    $want = [];
    foreach ($ids as $id) {
        if ((int) $id > 0) {
            $want[(int) $id] = true;
        }
    }
    if ($want === []) {
        return;
    }
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $drop = [];
        foreach (flow_log_repo($pdo)->calendarEventIdPayloads() as $row) {
            $decoded = json_decode((string) ($row['payload'] ?? ''), true);
            $eventId = is_array($decoded) ? (int) ($decoded['id'] ?? 0) : 0;
            if ($eventId > 0 && !empty($want[$eventId])) {
                $drop[] = (int) $row['id'];
            }
        }
        if ($drop === []) {
            return;
        }
        flow_log_repo($pdo)->deleteLineIds($drop);
    } catch (Throwable) {
        // Filvägen och dokumentet gäller om radtabellen saknas.
    }
}

/** Hel rensning. write anropar den inte: en gammal dokumentbild skulle annars ta bort dagens rader. */
function flow_calendar_log_rows_clear(): void
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !function_exists('flow_log_pdo')) {
        return;
    }
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        flow_log_repo($pdo)->deleteLinesByKind('calendar_event');
    } catch (Throwable) {
        // Filvägen och dokumentet gäller om radtabellen saknas.
    }
}

function flow_calendar_log_write(array $data): void
{
    $payload = [
        'entries' => array_values($data['entries'] ?? []),
        'backfilled' => !empty($data['backfilled']),
    ];
    if (!flow_calendar_log_file_mode()) {
        if (function_exists('flow_log_calendar_save') && flow_log_calendar_save($payload)) {
            return;
        }
        $pdo = function_exists('flow_sql_store_pdo') ? flow_sql_store_pdo() : null;
        if ($pdo instanceof PDO && function_exists('flow_sql_doc_put')) {
            flow_sql_doc_put($pdo, 'calendar_log', $payload);
            return;
        }
        $hasSql = ($pdo instanceof PDO) || (function_exists('flow_log_pdo_raw') && flow_log_pdo_raw() instanceof PDO);
        if ($hasSql) {
            return;
        }
    }
    $path = flow_calendar_log_path();
    flow_data_dir_ready($path);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return;
    }
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        return;
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            return;
        }
        rewind($fp);
        if (ftruncate($fp, 0) === false || fwrite($fp, $json) === false) {
            return;
        }
        fflush($fp);
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function flow_calendar_log_source_label(?string $source): string
{
    return match ($source) {
        'web' => 'Webben',
        'outlook' => 'Outlook',
        default => '',
    };
}

function flow_calendar_log_meta(?array $meta): array
{
    $out = [];
    if (!is_array($meta)) {
        return $out;
    }
    foreach (['grant_email', 'grant_id', 'calendar_id', 'who', 'prev_starts_at', 'prev_ends_at'] as $key) {
        $val = trim((string) ($meta[$key] ?? ''));
        if ($val !== '') {
            $out[$key] = $val;
        }
    }
    return $out;
}

function flow_calendar_log_append(string $type, array $row, ?string $at = null, ?string $source = null, ?array $meta = null): void
{
    try {
        if (flow_calendar_log_label($type) === '') {
            return;
        }
        $when = flow_parse_datetime($at) ?? ($at === null ? flow_now() : null);
        if ($when === null) {
            return;
        }
        $starts = flow_parse_datetime(isset($row['starts_at']) ? (string) $row['starts_at'] : null);
        if ($starts === null) {
            return;
        }
        $data = flow_calendar_log_read();
        $next = 1;
        foreach ($data['entries'] as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if ($id >= $next) {
                $next = $id + 1;
            }
        }
        $entry = [
            'id' => $next,
            'type' => $type,
            'at' => $when,
            'booking_id' => (int) ($row['id'] ?? 0),
            'starts_at' => $starts,
            'title' => flow_booking_title($row),
        ];
        $ends = flow_parse_datetime(isset($row['ends_at']) ? (string) $row['ends_at'] : null);
        if ($ends !== null) {
            $entry['ends_at'] = $ends;
        }
        if ($source === 'web' || $source === 'outlook') {
            $entry['source'] = $source;
        }
        foreach (flow_calendar_log_meta($meta) as $key => $val) {
            $entry[$key] = $val;
        }
        foreach (['prev_starts_at', 'prev_ends_at'] as $key) {
            if (!isset($entry[$key])) {
                continue;
            }
            $parsed = flow_parse_datetime((string) $entry[$key]);
            if ($parsed === null) {
                unset($entry[$key]);
            } else {
                $entry[$key] = $parsed;
            }
        }
        if (flow_calendar_log_store_row($entry)) {
            return;
        }
        $data['entries'][] = $entry;
        flow_calendar_log_write($data);
    } catch (Throwable) {
        // Loggen får inte stoppa bokningen.
    }
}

/**
 * [start, end) för överlapp. Saknas slut behandlas tiden som en punkt.
 *
 * @return array{0:string,1:string}|null
 */
function flow_calendar_log_interval(?string $startRaw, ?string $endRaw): ?array
{
    $start = flow_parse_datetime($startRaw);
    if ($start === null) {
        return null;
    }
    $end = flow_parse_datetime($endRaw);
    if ($end === null || $end <= $start) {
        try {
            $end = (new DateTimeImmutable($start))->modify('+1 second')->format('Y-m-d H:i:s');
        } catch (Exception) {
            return null;
        }
    }
    return [$start, $end];
}

/**
 * @return list<array{0:string,1:string}>
 */
function flow_calendar_log_intervals(array $entry): array
{
    $out = [];
    $main = flow_calendar_log_interval(
        isset($entry['starts_at']) ? (string) $entry['starts_at'] : null,
        isset($entry['ends_at']) ? (string) $entry['ends_at'] : null
    );
    if ($main !== null) {
        $out[] = $main;
    }
    if (trim((string) ($entry['prev_starts_at'] ?? '')) !== '') {
        $prev = flow_calendar_log_interval(
            (string) $entry['prev_starts_at'],
            isset($entry['prev_ends_at']) ? (string) $entry['prev_ends_at'] : null
        );
        if ($prev !== null) {
            $out[] = $prev;
        }
    }
    return $out;
}

function flow_calendar_log_with_booking_end(array $entry, ?array $booking): array
{
    if (trim((string) ($entry['ends_at'] ?? '')) !== '' || !is_array($booking)) {
        return $entry;
    }
    $entryStart = flow_parse_datetime(isset($entry['starts_at']) ? (string) $entry['starts_at'] : null);
    $bookStart = flow_parse_datetime(isset($booking['starts_at']) ? (string) $booking['starts_at'] : null);
    $bookEnd = flow_parse_datetime(isset($booking['ends_at']) ? (string) $booking['ends_at'] : null);
    if ($entryStart === null || $bookStart === null || $bookEnd === null || $entryStart !== $bookStart) {
        return $entry;
    }
    $entry['ends_at'] = $bookEnd;
    return $entry;
}

/**
 * Besökstider som loggen själv känner till per bokning (start => slut).
 * Används när en rad saknar start eller slut.
 *
 * @param list<array<string, mixed>> $entries
 * @return array<int, list<array{0:string,1:?string}>>
 */
function flow_calendar_log_history(array $entries): array
{
    $out = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $id = (int) ($entry['booking_id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        foreach ([['starts_at', 'ends_at'], ['prev_starts_at', 'prev_ends_at']] as [$startKey, $endKey]) {
            $start = flow_parse_datetime(isset($entry[$startKey]) ? (string) $entry[$startKey] : null);
            if ($start === null) {
                continue;
            }
            $end = flow_parse_datetime(isset($entry[$endKey]) ? (string) $entry[$endKey] : null);
            $out[$id][] = [$start, $end];
        }
    }
    return $out;
}

/**
 * Raden ska bära bokningens egna tider. Saknas start tas den från bokningen
 * (nuvarande tid) eller från loggens tidigare rader för samma bokning.
 * Saknas slut fylls det från bokningen eller en loggrad med samma start.
 * Går inget att hitta blir raden utan tider och visas inte i någon vecka.
 *
 * @param array<int, list<array{0:string,1:?string}>> $history
 */
function flow_calendar_log_resolve_dates(array $entry, ?array $booking, array $history): array
{
    $id = (int) ($entry['booking_id'] ?? 0);
    $known = $id > 0 ? ($history[$id] ?? []) : [];
    $start = flow_parse_datetime(isset($entry['starts_at']) ? (string) $entry['starts_at'] : null);
    if ($start === null) {
        unset($entry['starts_at'], $entry['ends_at']);
        $bookStart = is_array($booking)
            ? flow_parse_datetime(isset($booking['starts_at']) ? (string) $booking['starts_at'] : null)
            : null;
        if ($bookStart !== null) {
            $entry['starts_at'] = $bookStart;
            $bookEnd = flow_parse_datetime(isset($booking['ends_at']) ? (string) $booking['ends_at'] : null);
            if ($bookEnd !== null) {
                $entry['ends_at'] = $bookEnd;
            }
        } elseif ($known !== []) {
            [$histStart, $histEnd] = $known[count($known) - 1];
            $entry['starts_at'] = $histStart;
            if ($histEnd !== null) {
                $entry['ends_at'] = $histEnd;
            }
        } else {
            return $entry;
        }
    }
    $entry = flow_calendar_log_with_booking_end($entry, $booking);
    if (trim((string) ($entry['ends_at'] ?? '')) === '') {
        $start = flow_parse_datetime((string) $entry['starts_at']);
        foreach ($known as [$histStart, $histEnd]) {
            if ($histStart === $start && $histEnd !== null && $histEnd > $histStart) {
                $entry['ends_at'] = $histEnd;
                break;
            }
        }
    }
    return $entry;
}

/**
 * En vecka visar bara rader för bokningar som ligger, låg eller flyttades
 * in i eller ut ur just den veckan. Det avgörs av bokningens egna tider
 * (start–slut, och förra tiden vid ombokning), aldrig av när händelsen skrevs.
 *
 * Tidigare följde bokad/avbokad/ombokad med till veckan raden skrevs. Då syntes
 * t.ex. «2026-10-04 Bokad … · Sol» i v41 fast besöket låg i november.
 */
function flow_calendar_log_in_week(array $entry, string $from, string $to): bool
{
    foreach (flow_calendar_log_intervals($entry) as [$start, $end]) {
        if ($start < $to && $end > $from) {
            return true;
        }
    }
    return false;
}

function flow_calendar_log_move_mail_sent(array $done): bool
{
    return !empty($done['move_email'])
        || !empty($done['move_mail'])
        || trim((string) ($done['move_email_at'] ?? '')) !== '';
}

/**
 * @param list<array<string, mixed>> $entries
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_channel_status(array $entries, array $sent): array
{
    foreach ($entries as $i => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $id = (int) ($entry['booking_id'] ?? 0);
        $done = $sent[(string) $id] ?? null;
        if (!is_array($done)) {
            continue;
        }
        $type = (string) ($entry['type'] ?? '');
        if ($type === 'booked') {
            $entries[$i]['confirm_mail'] = !empty($done['email']) ? 'sent' : 'unsent';
        } elseif ($type === 'rescheduled') {
            $entries[$i]['move_mail'] = flow_calendar_log_move_mail_sent($done) ? 'sent' : 'unsent';
        } elseif ($type === 'mail' && trim((string) ($entry['mail_role'] ?? '')) === '') {
            $at = trim((string) ($entry['at'] ?? ''));
            $moveAt = trim((string) ($done['move_email_at'] ?? ''));
            $emailAt = trim((string) ($done['email_at'] ?? ''));
            if ($moveAt !== '' && $at === $moveAt) {
                $entries[$i]['mail_role'] = 'move';
            } elseif ($emailAt !== '' && $at === $emailAt && !empty($done['email'])) {
                $entries[$i]['mail_role'] = 'confirm';
            }
        }
    }
    return $entries;
}

/**
 * @param list<array<string, mixed>> $already
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_sent_lines(FlowStore $store, string $from, string $to, array $already, array $sent, ?string $company = null): array
{
    $haveSms = [];
    $haveMail = [];
    $haveMove = [];
    foreach ($already as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $id = (int) ($entry['booking_id'] ?? 0);
        $type = (string) ($entry['type'] ?? '');
        if ($type === 'sms') {
            $haveSms[$id] = true;
        }
        if ($type === 'mail') {
            if ((string) ($entry['mail_role'] ?? '') === 'move') {
                $haveMove[$id] = true;
            } else {
                $haveMail[$id] = true;
            }
        }
    }
    $ids = [];
    foreach ($sent as $idKey => $done) {
        if (!is_array($done)) {
            continue;
        }
        $id = (int) $idKey;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    $rows = flow_bookings_by_ids($store, array_values($ids));
    $extra = [];
    foreach ($sent as $idKey => $done) {
        if (!is_array($done)) {
            continue;
        }
        $id = (int) $idKey;
        if ($id <= 0) {
            continue;
        }
        $row = $rows[$id] ?? null;
        if (!$row || !flow_calendar_log_company_ok($row, $company)) {
            continue;
        }
        $interval = flow_calendar_log_interval(
            isset($row['starts_at']) ? (string) $row['starts_at'] : null,
            isset($row['ends_at']) ? (string) $row['ends_at'] : null
        );
        if ($interval === null || $interval[0] >= $to || $interval[1] <= $from) {
            continue;
        }
        $ends = flow_parse_datetime(isset($row['ends_at']) ? (string) $row['ends_at'] : null);
        $base = [
            'booking_id' => $id,
            'starts_at' => $interval[0],
            'ends_at' => $ends ?? $interval[1],
            'title' => flow_booking_title($row),
            'id' => 0,
        ];
        if (!empty($done['sms']) && empty($haveSms[$id])) {
            $at = trim((string) ($done['sms_at'] ?? ''));
            $extra[] = $base + [
                'type' => 'sms',
                'at' => $at !== '' ? $at : $interval[0],
            ];
        }
        if (!empty($done['email']) && empty($haveMail[$id])) {
            $at = trim((string) ($done['email_at'] ?? ''));
            $extra[] = $base + [
                'type' => 'mail',
                'at' => $at !== '' ? $at : $interval[0],
                'mail_role' => 'confirm',
            ];
        }
        if (flow_calendar_log_move_mail_sent($done) && empty($haveMove[$id])) {
            $at = trim((string) ($done['move_email_at'] ?? ''));
            $extra[] = $base + [
                'type' => 'mail',
                'at' => $at !== '' ? $at : $interval[0],
                'mail_role' => 'move',
            ];
        }
    }
    return $extra;
}

function flow_calendar_log_backfill_sent(FlowStore $store, ?array $sent = null): void
{
    try {
        if ($sent === null) {
            $sent = function_exists('flow_sms_sent_store') ? flow_sms_sent_store() : [];
        }
        if (!is_array($sent) || $sent === []) {
            return;
        }
        // Rader äldre än loggens rensningsgräns läggs inte tillbaka, annars rensas de varje dygn.
        $cutoff = function_exists('flow_log_retention_days') ? date('Y-m-d H:i:s', time() - flow_log_retention_days() * 86400) : '';
        $stale = static function (string $at) use ($cutoff): bool {
            $when = $cutoff !== '' ? flow_parse_datetime($at) : null;

            return $when !== null && $when < $cutoff;
        };
        $have = [];
        foreach (flow_calendar_log_read()['entries'] as $entry) {
            $type = (string) ($entry['type'] ?? '');
            if ($type !== 'sms' && $type !== 'mail') {
                continue;
            }
            $id = (int) ($entry['booking_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $have[$type . ':' . $id] = true;
            $at = trim((string) ($entry['at'] ?? ''));
            if ($at !== '') {
                $have[$type . ':' . $id . ':' . $at] = true;
            }
        }
        foreach ($sent as $idKey => $done) {
            if (!is_array($done)) {
                continue;
            }
            $id = (int) $idKey;
            if ($id <= 0) {
                continue;
            }
            $row = $store->getBooking($id);
            if (!$row) {
                continue;
            }
            if (!empty($done['sms'])) {
                $at = trim((string) ($done['sms_at'] ?? ''));
                $key = 'sms:' . $id;
                if ($at !== '' && !$stale($at) && empty($have[$key]) && empty($have[$key . ':' . $at])) {
                    flow_calendar_log_append('sms', $row, $at);
                    $have[$key] = true;
                    $have[$key . ':' . $at] = true;
                }
            }
            if (!empty($done['email'])) {
                $at = trim((string) ($done['email_at'] ?? ''));
                $key = 'mail:' . $id;
                if ($at !== '' && !$stale($at) && empty($have[$key]) && empty($have[$key . ':' . $at])) {
                    flow_calendar_log_append('mail', $row, $at);
                    $have[$key] = true;
                    $have[$key . ':' . $at] = true;
                }
            }
        }
    } catch (Throwable) {
        // Redan skickade sms/mail får inte ta ner kalendern.
    }
}

function flow_calendar_log_backfill(FlowStore $store): void
{
    try {
        $data = flow_calendar_log_read();
        if (empty($data['backfilled'])) {
            $have = [];
            foreach ($data['entries'] as $entry) {
                $key = (string) ($entry['type'] ?? '') . ':' . (int) ($entry['booking_id'] ?? 0);
                $have[$key] = true;
            }
            foreach ($store->listAllBookings() as $row) {
                $id = (int) ($row['id'] ?? 0);
                $created = flow_parse_datetime(isset($row['created_at']) ? (string) $row['created_at'] : null);
                if ($created !== null && empty($have['booked:' . $id])) {
                    flow_calendar_log_append('booked', $row, $created);
                    $have['booked:' . $id] = true;
                }
                $updated = flow_parse_datetime(isset($row['updated_at']) ? (string) $row['updated_at'] : null);
                if (
                    ($row['status'] ?? '') === 'cancelled'
                    && $updated !== null
                    && $created !== null
                    && $updated !== $created
                    && empty($have['cancelled:' . $id])
                ) {
                    flow_calendar_log_append('cancelled', $row, $updated);
                    $have['cancelled:' . $id] = true;
                }
            }
            $fresh = flow_calendar_log_read();
            $fresh['backfilled'] = true;
            flow_calendar_log_write($fresh);
        }
        flow_calendar_log_backfill_sent($store);
    } catch (Throwable) {
        // Backfill får inte ta ner kalendern.
    }
}

/**
 * Samma företag som kalendern man tittar på. Rader vars bokning inte finns
 * kvar kan inte knytas till ett företag och filtreras inte bort här.
 */
function flow_calendar_log_company_ok(?array $booking, ?string $company): bool
{
    if ($company === null || $company === '' || !is_array($booking) || !function_exists('flow_booking_company')) {
        return true;
    }
    $want = function_exists('flow_normalize_company') ? (flow_normalize_company($company) ?? $company) : $company;
    return flow_booking_company($booking) === $want;
}

/**
 * Raden kan ligga i veckan: egen tid, förra tiden, eller tid som saknas
 * och fylls från bokningen eller historiken. Färdiga tider utanför veckan tas inte med.
 */
function flow_calendar_log_might_overlap(array $entry, string $from, string $to): bool
{
    $span = static function (?string $startRaw, ?string $endRaw, bool $missingCounts) use ($from, $to): bool {
        $start = trim((string) $startRaw);
        $end = trim((string) $endRaw);
        $real = preg_match('/^\d{4}-\d{2}-\d{2}/', $start) === 1;
        if (!$real) {
            return $missingCounts;
        }
        if ($start >= $to) {
            return false;
        }
        if ($start >= $from) {
            return true;
        }
        if ($end === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', $end) !== 1) {
            return true;
        }
        return $end > $from;
    };
    if ($span(isset($entry['starts_at']) ? (string) $entry['starts_at'] : null, isset($entry['ends_at']) ? (string) $entry['ends_at'] : null, true)) {
        return true;
    }
    return $span(
        isset($entry['prev_starts_at']) ? (string) $entry['prev_starts_at'] : null,
        isset($entry['prev_ends_at']) ? (string) $entry['prev_ends_at'] : null,
        false
    );
}

function flow_calendar_log_sql_touch(string $startExpr, string $endExpr, bool $emptyMatches): string
{
    $real = $startExpr . " LIKE '____-__-__%'";
    $open = '(' . $endExpr . " IS NULL OR " . $endExpr . " = '' OR " . $endExpr . " NOT LIKE '____-__-__%')";
    $overlap = '(' . $real . ' AND ' . $startExpr . ' < ? AND (' . $startExpr . ' >= ? OR ' . $open . ' OR ' . $endExpr . ' > ?))';
    if (!$emptyMatches) {
        return $overlap;
    }
    $missing = '(' . $startExpr . " IS NULL OR " . $startExpr . " = '' OR " . $startExpr . " NOT LIKE '____-__-__%')";
    return '(' . $missing . ' OR ' . $overlap . ')';
}

/** @return list<string> */
function flow_calendar_log_sql_touch_params(string $from, string $to): array
{
    return [$to, $from, $from, $to, $from, $from];
}

function flow_calendar_log_sql_field(PDO $pdo, string $expr, string $path): string
{
    $quoted = $pdo->quote($path);
    if (function_exists('flow_log_is_mysql') && flow_log_is_mysql($pdo)) {
        return 'JSON_UNQUOTE(JSON_EXTRACT(' . $expr . ', ' . $quoted . '))';
    }
    return 'json_extract(' . $expr . ', ' . $quoted . ')';
}

function flow_calendar_log_sql_touch_on(PDO $pdo, string $expr, string $startPath, string $endPath, string $prevStartPath, string $prevEndPath): string
{
    $main = flow_calendar_log_sql_touch(
        flow_calendar_log_sql_field($pdo, $expr, $startPath),
        flow_calendar_log_sql_field($pdo, $expr, $endPath),
        true
    );
    $prev = flow_calendar_log_sql_touch(
        flow_calendar_log_sql_field($pdo, $expr, $prevStartPath),
        flow_calendar_log_sql_field($pdo, $expr, $prevEndPath),
        false
    );
    return '(' . $main . ' OR ' . $prev . ')';
}

/**
 * @param list<mixed> $payloads
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_decode_payloads(array $payloads): array
{
    $out = [];
    foreach ($payloads as $payload) {
        if (is_array($payload)) {
            $out[] = $payload;
            continue;
        }
        $row = json_decode((string) $payload, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

function flow_calendar_log_sql_has_lines(PDO $pdo): bool
{
    if (!function_exists('flow_log_table_exists') || !flow_log_table_exists($pdo, 'log_lines')) {
        return false;
    }
    return flow_log_repo($pdo)->lineKindExists('calendar_event');
}

/** @return array{table:string}|null */
function flow_calendar_log_sql_source(PDO $pdo): ?array
{
    if (!function_exists('flow_log_table_exists')) {
        return null;
    }
    foreach (['log_docs', 'json_docs'] as $table) {
        if (!flow_log_table_exists($pdo, $table)) {
            continue;
        }
        if (flow_log_repo($pdo)->docKeyPresent($table, 'calendar_log')) {
            return ['table' => $table];
        }
    }
    return null;
}

/** @return list<array<string, mixed>> */
function flow_calendar_log_sql_doc_rows(PDO $pdo, string $table, string $where, array $params): array
{
    return flow_calendar_log_decode_payloads(flow_log_repo($pdo)->calendarDocColumn($table, $where, $params));
}

/** @return list<array<string, mixed>> */
function flow_calendar_log_sql_line_rows(PDO $pdo, string $where, array $params): array
{
    return flow_calendar_log_decode_payloads(flow_log_repo($pdo)->calendarEventPayloads($where, $params));
}

/**
 * Veckans rader ur SQL, plus övriga rader för samma bokningar (historiken).
 * null betyder att filen eller hela dokumentet får läsas som förut.
 *
 * @return list<array<string, mixed>>|null
 */
function flow_calendar_log_sql_entries(string $from, string $to): ?array
{
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !function_exists('flow_log_pdo')) {
        return null;
    }
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $source = flow_calendar_log_sql_source($pdo);
        $hasLines = flow_calendar_log_sql_has_lines($pdo);
        if ($source === null && !$hasLines) {
            return null;
        }
        $touchParams = flow_calendar_log_sql_touch_params($from, $to);
        $docs = [];
        if ($source !== null) {
            $table = $source['table'];
            $expr = (function_exists('flow_log_is_mysql') && flow_log_is_mysql($pdo)) ? 'jt.entry' : 'j.value';
            $where = flow_calendar_log_sql_touch_on($pdo, $expr, '$.starts_at', '$.ends_at', '$.prev_starts_at', '$.prev_ends_at');
            $docs = flow_calendar_log_sql_doc_rows($pdo, $table, $where, array_merge(['calendar_log'], $touchParams));
        }
        $lines = [];
        if ($hasLines) {
            $where = flow_calendar_log_sql_touch_on($pdo, 'payload', '$.starts_at', '$.ends_at', '$.prev_starts_at', '$.prev_ends_at');
            $lines = flow_calendar_log_sql_line_rows($pdo, $where, $touchParams);
        }
        $eventIds = [];
        foreach ($docs as $entry) {
            $eventId = (int) ($entry['id'] ?? 0);
            if ($eventId > 0) {
                $eventIds[$eventId] = $eventId;
            }
        }
        if ($hasLines && $eventIds !== []) {
            $cast = (function_exists('flow_log_is_mysql') && flow_log_is_mysql($pdo)) ? 'UNSIGNED' : 'INTEGER';
            $idExpr = 'CAST(' . flow_calendar_log_sql_field($pdo, 'payload', '$.id') . ' AS ' . $cast . ')';
            $extraLines = [];
            foreach (array_chunk(array_values($eventIds), 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $extraLines = array_merge(
                    $extraLines,
                    flow_calendar_log_sql_line_rows($pdo, $idExpr . ' IN (' . $marks . ')', $chunk)
                );
            }
            $lines = array_merge($lines, $extraLines);
        }
        $provisional = flow_calendar_log_merge_lists($docs, $lines);
        $bookingIds = [];
        $loose = [];
        foreach ($provisional as $entry) {
            $bookingId = (int) ($entry['booking_id'] ?? 0);
            if ($bookingId > 0) {
                $bookingIds[$bookingId] = $bookingId;
            } else {
                $loose[] = $entry;
            }
        }
        $docAll = [];
        $lineAll = [];
        if ($bookingIds !== []) {
            $cast = (function_exists('flow_log_is_mysql') && flow_log_is_mysql($pdo)) ? 'UNSIGNED' : 'INTEGER';
            foreach (array_chunk(array_values($bookingIds), 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                if ($source !== null) {
                    $expr = (function_exists('flow_log_is_mysql') && flow_log_is_mysql($pdo)) ? 'jt.entry' : 'j.value';
                    $bid = 'CAST(' . flow_calendar_log_sql_field($pdo, $expr, '$.booking_id') . ' AS ' . $cast . ')';
                    $docAll = array_merge(
                        $docAll,
                        flow_calendar_log_sql_doc_rows($pdo, $source['table'], $bid . ' IN (' . $marks . ')', array_merge(['calendar_log'], $chunk))
                    );
                }
                if ($hasLines) {
                    $bid = 'CAST(' . flow_calendar_log_sql_field($pdo, 'payload', '$.booking_id') . ' AS ' . $cast . ')';
                    $lineAll = array_merge(
                        $lineAll,
                        flow_calendar_log_sql_line_rows($pdo, $bid . ' IN (' . $marks . ')', $chunk)
                    );
                }
            }
        }
        if (isset($GLOBALS['_FLOW_CALENDAR_LOG_SQL_WEEK'])) {
            $GLOBALS['_FLOW_CALENDAR_LOG_SQL_WEEK']++;
        }
        return array_merge($loose, flow_calendar_log_merge_lists($docAll, $lineAll));
    } catch (Throwable) {
        return null;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_entries_for_week(string $from, string $to): array
{
    $sql = flow_calendar_log_sql_entries($from, $to);
    if ($sql !== null) {
        return $sql;
    }
    $entries = flow_calendar_log_read()['entries'];
    return is_array($entries) ? $entries : [];
}

function flow_calendar_log_for_week(DateTimeImmutable $monday, int $limit = 100, ?FlowStore $store = null, ?string $company = null): array
{
    $from = $monday->setTime(0, 0)->format('Y-m-d H:i:s');
    $to = $monday->modify('+7 days')->setTime(0, 0)->format('Y-m-d H:i:s');
    $entries = flow_calendar_log_entries_for_week($from, $to);
    $history = flow_calendar_log_history($entries);
    $bookings = [];
    if ($store instanceof FlowStore) {
        $ids = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !flow_calendar_log_might_overlap($entry, $from, $to)) {
                continue;
            }
            $id = (int) ($entry['booking_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $bookings = flow_bookings_by_ids($store, array_values($ids));
    }
    $matched = [];
    foreach ($entries as $entry) {
        if (!is_array($entry) || !flow_calendar_log_might_overlap($entry, $from, $to)) {
            continue;
        }
        $id = (int) ($entry['booking_id'] ?? 0);
        $booking = ($id > 0 && isset($bookings[$id]) && is_array($bookings[$id])) ? $bookings[$id] : null;
        if (!flow_calendar_log_company_ok($booking, $company)) {
            continue;
        }
        $entry = flow_calendar_log_resolve_dates($entry, $booking, $history);
        if (!flow_calendar_log_in_week($entry, $from, $to)) {
            continue;
        }
        if (trim((string) ($entry['title'] ?? '')) === '' && is_array($booking)) {
            $entry['title'] = flow_booking_title($booking);
        }
        $matched[] = $entry;
    }
    // Bara veckans sms-rader och de matchade ids läses (SQL), inte hela sms_sent-historiken.
    $snapshot = function_exists('flow_sms_sent_store_week') ? flow_sms_sent_store_week($from, $to, array_map(static fn(array $e): int => (int) ($e['booking_id'] ?? 0), $matched)) : [];
    if (!is_array($snapshot)) {
        $snapshot = [];
    }
    if ($store instanceof FlowStore && $snapshot !== []) {
        foreach (flow_calendar_log_sent_lines($store, $from, $to, $matched, $snapshot, $company) as $entry) {
            $matched[] = $entry;
        }
    }
    if ($snapshot !== []) {
        $matched = flow_calendar_log_channel_status($matched, $snapshot);
    }
    $sent = [];
    $other = [];
    foreach ($matched as $entry) {
        $type = (string) ($entry['type'] ?? '');
        if ($type === 'sms' || $type === 'mail') {
            $sent[] = $entry;
        } else {
            $other[] = $entry;
        }
    }
    $sort = static function (array $a, array $b): int {
        $cmp = strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }
        return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
    };
    usort($sent, $sort);
    usort($other, $sort);
    $sent = array_slice($sent, 0, $limit);
    $week = array_merge($sent, array_slice($other, 0, max(0, $limit - count($sent))));
    usort($week, $sort);
    return $week;
}

function flow_calendar_log_line(array $entry): string
{
    $at = (string) ($entry['at'] ?? '');
    $time = strlen($at) >= 16 ? substr($at, 0, 16) : $at;
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $time) === 1) {
        $time = flow_calendar_sv_date(substr($time, 0, 10)) . ' ' . substr($time, 11, 5);
    }
    $type = (string) ($entry['type'] ?? '');
    $label = flow_calendar_log_label($type);
    $role = (string) ($entry['mail_role'] ?? '');
    if ($type === 'mail' && $role === 'confirm') {
        $label = 'Bekräftelsemejl';
    } elseif ($type === 'mail' && $role === 'move') {
        $label = 'Flyttmejl';
    }
    if ($time === '' || $label === '') {
        return '';
    }
    $parts = [$time, $label];
    $title = trim((string) ($entry['title'] ?? ''));
    if ($title !== '') {
        $parts[] = $title;
    }
    $source = flow_calendar_log_source_label(isset($entry['source']) ? (string) $entry['source'] : null);
    if ($source !== '') {
        $parts[] = $source;
        $email = trim((string) ($entry['grant_email'] ?? ''));
        if ($email !== '') {
            $parts[] = $email;
        }
    }
    // Bokad-raden talar om när bokningen skapades (Webben). Om den också
    // säger «Bekräftelsemejl skickat» ser det ut som att mejlet gick då.
    // Själva utskicket loggas som egen Bekräftelsemejl-rad (cron efter ~2 h).
    // Här märks bara när mejlet fortfarande väntar, så personal kan flytta tid.
    $confirm = (string) ($entry['confirm_mail'] ?? '');
    if ($confirm === 'unsent') {
        $parts[] = 'Bekräftelsemejl inte skickat';
    }
    $move = (string) ($entry['move_mail'] ?? '');
    if ($move === 'sent') {
        $parts[] = 'Flyttmejl skickat';
    } elseif ($move === 'unsent') {
        $parts[] = 'Flyttmejl inte skickat';
    }
    return implode('  ', $parts);
}

/**
 * Kundnamnet i en loggrad (titelns första del före « · »).
 */
function flow_calendar_log_entry_name(array $entry): string
{
    $title = trim((string) ($entry['title'] ?? ''));
    $parts = explode(' · ', $title);
    return trim((string) ($parts[0] ?? ''));
}

/**
 * Skräp i veckologgen: QA-, test- och påhittade bokningar.
 * 'test' tas bort när raden pekas ut. 'review' tas bara bort när den pekas ut
 * och är ett eget beslut (t.ex. egna provbokningar). '' är en riktig rad.
 */
function flow_calendar_log_junk_kind(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    $lower = mb_strtolower($name, 'UTF-8');
    foreach ([
        '/^qa(?:$|[\s_\-])/u',
        '/(?<![\p{L}])test/u',
        '/(?<![\p{L}])fejk(?![\p{L}])/u',
        '/(?<![\p{L}])probe(?![\p{L}])/u',
        '/(?<![\p{L}])smoke(?![\p{L}])/u',
        '/(?<![\p{L}])dummy(?![\p{L}])/u',
        '/codytest/u',
    ] as $pattern) {
        if (preg_match($pattern, $lower) === 1) {
            return 'test';
        }
    }
    $nonsense = [
        'sdfg', 'dsfg', 'sdgfds', 'asdgasdg', 'kundnamn', 'förnamn och efternamn',
        '01', '12', 'namn', 'namn2', 'hej', 'ff har', 'kund', 'laddare', 'batteri',
        'service', 'sol', 'fjärde', 'outlook meta', 'webb avbok',
    ];
    if (in_array($lower, $nonsense, true)) {
        return 'test';
    }
    $review = [
        'anna andersson', 'bo berg', 'cissi', 'dag', 'eva', 'fia', 'greta', 'hanna', 'ida',
        'pablo', 'sam l', 'sam exempel', 'demo film',
    ];
    if (in_array($lower, $review, true) || str_contains($lower, 'Demo')) {
        return 'review';
    }
    return '';
}

/**
 * Kandidater för städning med bokningens läge, så att beslutet kan tas på
 * riktiga data. En rad vars bokning finns kvar, inte är avbokad och har samma
 * namn skyddas (den syns ju i kalendern). Sms/mejl som backfill skulle lägga
 * tillbaka från sms-loggen markeras och tas inte bort.
 *
 * @return list<array<string, mixed>>
 */
function flow_calendar_log_cleanup_candidates(array $entries, ?FlowStore $store): array
{
    $sent = function_exists('flow_sms_sent_store') ? flow_sms_sent_store() : [];
    if (!is_array($sent)) {
        $sent = [];
    }
    $orderBookings = [];
    if (function_exists('flow_purchase_all')) {
        try {
            foreach (flow_purchase_all() as $purchase) {
                if (is_array($purchase) && (int) ($purchase['booking_id'] ?? 0) > 0) {
                    $orderBookings[(int) $purchase['booking_id']] = true;
                }
            }
        } catch (Throwable) {
            $orderBookings = [];
        }
    }
    $out = [];
    $bookings = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $entryId = (int) ($entry['id'] ?? 0);
        $name = flow_calendar_log_entry_name($entry);
        $kind = flow_calendar_log_junk_kind($name);
        if ($kind === '' || $entryId <= 0) {
            continue;
        }
        $bookingId = (int) ($entry['booking_id'] ?? 0);
        $booking = null;
        if ($store instanceof FlowStore && $bookingId > 0) {
            if (!array_key_exists($bookingId, $bookings)) {
                $bookings[$bookingId] = $store->getBooking($bookingId);
            }
            $booking = is_array($bookings[$bookingId]) ? $bookings[$bookingId] : null;
        }
        $bookingName = is_array($booking) ? trim((string) ($booking['customer_name'] ?? '')) : '';
        $bookingStatus = is_array($booking) ? (string) ($booking['status'] ?? '') : '';
        $protected = is_array($booking)
            && $bookingStatus !== 'cancelled'
            && mb_strtolower($bookingName, 'UTF-8') === mb_strtolower($name, 'UTF-8');
        $type = (string) ($entry['type'] ?? '');
        $readd = ($type === 'sms' || $type === 'mail')
            && is_array($booking)
            && is_array($sent[(string) $bookingId] ?? null);
        $out[] = [
            'id' => $entryId,
            'kind' => $kind,
            'type' => $type,
            'at' => (string) ($entry['at'] ?? ''),
            'title' => (string) ($entry['title'] ?? ''),
            'booking_id' => $bookingId,
            'starts_at' => (string) ($entry['starts_at'] ?? ''),
            'ends_at' => (string) ($entry['ends_at'] ?? ''),
            'booking' => is_array($booking) ? [
                'name' => $bookingName,
                'status' => $bookingStatus,
                'starts_at' => (string) ($booking['starts_at'] ?? ''),
                'ends_at' => (string) ($booking['ends_at'] ?? ''),
                'has_address' => trim((string) ($booking['address'] ?? '')) !== '',
                'has_order' => !empty($orderBookings[$bookingId]),
            ] : null,
            'protected' => $protected,
            'readd' => $readd,
        ];
    }
    return $out;
}

/**
 * Skriver en kopia av hela loggen utanför webbroten (privat/backups) eller
 * under data/.private/backups. Returnerar sökvägen relativt webbrotens förälder.
 */
function flow_calendar_log_backup(array $data): string
{
    if (function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('calendar_log')) {
        return '';
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('Loggen kunde inte kopieras.');
    }
    $dirs = [];
    if (!empty($GLOBALS['_FLOW_CALENDAR_LOG_BACKUP_DIR'])) {
        $dirs[] = (string) $GLOBALS['_FLOW_CALENDAR_LOG_BACKUP_DIR'];
    } else {
        if (defined('FLOW_ROOT')) {
            $dirs[] = flow_privat_dir_or(FLOW_ROOT) . '/backups';
        }
        $dirs[] = flow_data_dir() . '/backups';
    }
    $stamp = (new DateTimeImmutable('now'))->format('Ymd-His');
    foreach ($dirs as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            continue;
        }
        if (!is_writable($dir)) {
            continue;
        }
        $path = $dir . '/calendar-log-' . $stamp . '-' . bin2hex(random_bytes(3)) . '.json';
        $written = @file_put_contents($path, $json, LOCK_EX);
        if ($written === strlen($json) && is_file($path) && (int) filesize($path) === strlen($json)) {
            @chmod($path, 0600);
            if (defined('FLOW_ROOT')) {
                $base = dirname(FLOW_ROOT) . '/';
                if (str_starts_with($path, $base)) {
                    return substr($path, strlen($base));
                }
            }
            return $path;
        }
        @unlink($path);
    }
    throw new RuntimeException('Ingen kopia kunde sparas. Inget ändrat.');
}

/**
 * Engångsstädning av veckologgen. dry=true ändrar inget och listar bara.
 * Annars tas bara utpekade rader bort som också är kandidater, inte skyddade
 * och inte skulle läggas tillbaka. Kopia sparas först, annars ändras inget.
 *
 * @param list<int> $ids
 * @return array<string, mixed>
 */
function flow_calendar_log_cleanup(?FlowStore $store, array $ids, bool $dry): array
{
    $data = flow_calendar_log_read();
    $candidates = flow_calendar_log_cleanup_candidates($data['entries'], $store);
    if ($dry) {
        return ['dry' => true, 'total' => count($data['entries']), 'candidates' => $candidates];
    }
    $want = [];
    foreach ($ids as $id) {
        if ((int) $id > 0) {
            $want[(int) $id] = true;
        }
    }
    $remove = [];
    $removed = [];
    foreach ($candidates as $row) {
        $id = (int) $row['id'];
        if (empty($want[$id]) || !empty($row['protected']) || !empty($row['readd'])) {
            continue;
        }
        $remove[$id . "\n" . $row['title'] . "\n" . $row['at'] . "\n" . $row['type']] = true;
        $removed[] = ['id' => $id, 'type' => $row['type'], 'at' => $row['at'], 'title' => $row['title'], 'starts_at' => $row['starts_at']];
    }
    if ($remove === []) {
        return ['dry' => false, 'total' => count($data['entries']), 'removed' => [], 'backup' => ''];
    }
    $before = count($data['entries']);
    $backup = flow_calendar_log_backup($data);
    $keep = [];
    foreach ($data['entries'] as $entry) {
        $key = (int) ($entry['id'] ?? 0) . "\n" . (string) ($entry['title'] ?? '') . "\n" . (string) ($entry['at'] ?? '') . "\n" . (string) ($entry['type'] ?? '');
        if (!empty($remove[$key])) {
            continue;
        }
        $keep[] = $entry;
    }
    $data['entries'] = $keep;
    flow_calendar_log_write($data);
    $dropIds = [];
    foreach ($removed as $row) {
        $dropIds[] = (int) ($row['id'] ?? 0);
    }
    flow_calendar_log_rows_drop_ids($dropIds);
    return [
        'dry' => false,
        'total_before' => $before,
        'total_after' => count($keep),
        'removed' => $removed,
        'backup' => $backup,
    ];
}


/**
 * Outlook-händelser som FLOW lagt in för en bokning (booking_outlook_events).
 * Med $fetch hämtas händelsen (bara GET) så att titel och deltagare
 * kan jämföras innan något tas bort.
 *
 * @return list<array<string, mixed>>
 */
function flow_booking_outlook_links(int $bookingId, ?array $row, bool $fetch): array
{
    if ($bookingId <= 0 || !function_exists('flow_outlook_events_for_booking')) {
        return [];
    }
    $out = [];
    foreach (flow_outlook_events_for_booking($bookingId) as $stored) {
        $email = (string) ($stored['email'] ?? '');
        $eventId = (string) ($stored['graph_event_id'] ?? '');
        if ($email === '' || $eventId === '') {
            continue;
        }
        $link = [
            'grant_email' => $email,
            'grant_name' => (string) ($stored['resource'] ?? $email),
            'grant_company' => '',
            'calendar_id' => 'primary',
            'calendar_name' => '',
            'event_id' => $eventId,
            'fetched' => false,
        ];
        if ($fetch) {
            $res = flow_booking_ports()->graphGet('users/' . rawurlencode($email) . '/events/' . rawurlencode($eventId) . '?$select=id,subject,attendees');
            $event = is_array($res['body'] ?? null) ? $res['body'] : [];
            if ((int) ($res['code'] ?? 0) === 200 && isset($event['subject'])) {
                $participants = [];
                foreach ((array) ($event['attendees'] ?? []) as $person) {
                    $mail = strtolower(trim((string) (is_array($person) ? ($person['emailAddress']['address'] ?? '') : '')));
                    if ($mail !== '' && $mail !== strtolower($email)) {
                        $participants[] = $mail;
                    }
                }
                $title = (string) ($event['subject'] ?? '');
                $link['fetched'] = true;
                $link['title'] = $title;
                $link['event_calendar_id'] = '';
                $link['when'] = null;
                $link['other_participants'] = count($participants);
                $link['title_matches'] = is_array($row) && $title !== '' && function_exists('flow_gp_event_title') && $title === flow_gp_event_title($row);
            }
        }
        $out[] = $link;
    }
    return $out;
}

/** Namnet som radering jämför med. Tomt bokningsnamn läses från den länkade kontakten. */
function flow_booking_delete_confirm_name(array $row): string
{
    $name = trim((string) ($row['customer_name'] ?? ''));
    if ($name !== '') {
        return $name;
    }
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    if ($contactId === '' || !function_exists('flow_kontakt_get')) {
        return '';
    }
    $contact = flow_kontakt_get($contactId);
    if (!is_array($contact) || !function_exists('flow_kontakt_row_name')) {
        return '';
    }

    return trim(flow_kontakt_row_name($contact));
}

function flow_booking_delete_silent(FlowStore $store, int $id, string $confirmName, bool $dry): array
{
    $row = $store->getBooking($id);
    if (!$row) {
        throw new InvalidArgumentException('Bokningen finns inte.');
    }
    $log = flow_calendar_log_read();
    $entries = [];
    foreach ($log['entries'] as $entry) {
        if (is_array($entry) && (int) ($entry['booking_id'] ?? 0) === $id) {
            $entries[] = $entry;
        }
    }
    $links = flow_booking_outlook_links($id, $row, !$dry);
    $reminder = $store->findOpenReminderByBooking($id);
    $orders = [];
    if (function_exists('flow_purchase_all')) {
        try {
            foreach (flow_purchase_all() as $purchase) {
                if (is_array($purchase) && (int) ($purchase['booking_id'] ?? 0) === $id) {
                    $orders[] = (int) ($purchase['id'] ?? 0);
                }
            }
        } catch (Throwable) {
            $orders = [];
        }
    }
    if ($dry) {
        return [
            'dry' => true,
            'id' => $id,
            'counts' => [
                'log_entries' => count($entries),
                'reminders' => is_array($reminder) ? 1 : 0,
                'orders' => count($orders),
                'outlook' => count($links),
            ],
        ];
    }
    $summary = [
        'id' => $id,
        'name' => (string) ($row['customer_name'] ?? ''),
        'company' => flow_booking_company($row),
        'assignees' => flow_assignees_from_row($row),
        'starts_at' => (string) ($row['starts_at'] ?? ''),
        'ends_at' => (string) ($row['ends_at'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'has_email' => trim((string) ($row['email'] ?? '')) !== '',
        'has_phone' => trim((string) ($row['phone'] ?? '')) !== '',
        'has_address' => trim((string) ($row['address'] ?? '')) !== '',
        'created_at' => (string) ($row['created_at'] ?? ''),
        'log_entries' => count($entries),
        'reminder_id' => is_array($reminder) ? (int) ($reminder['id'] ?? 0) : 0,
        'orders' => $orders,
    ];
    $expected = flow_booking_delete_confirm_name($row);
    if (mb_strtolower(trim($confirmName), 'UTF-8') === '' || mb_strtolower(trim($confirmName), 'UTF-8') !== mb_strtolower($expected, 'UTF-8')) {
        throw new InvalidArgumentException('Namnet stämmer inte. Inget ändrat.');
    }
    if ($orders !== [] || $summary['reminder_id'] > 0) {
        throw new InvalidArgumentException('Bokningen hör till en order eller påminnelse. Inget ändrat.');
    }
    $backupPath = flow_calendar_log_backup([
        'kind' => 'booking.delete_silent',
        'at' => flow_now(),
        'booking' => $row,
        'calendar_log_entries' => $entries,
        'outlook' => $links,
    ]);
    $backupPath = flow_booking_delete_rename_backup($backupPath, $id);

    // Databassteget först (mjuk radering): misslyckas det rörs Outlook inte.
    $deleted = method_exists($store, 'deleteBooking') ? (bool) $store->deleteBooking($id) : false;
    if (!$deleted) {
        throw new RuntimeException('Bokningen kunde inte tas bort. Kopia: ' . $backupPath);
    }

    $outlook = [];
    foreach ($links as $link) {
        $done = ['grant_name' => $link['grant_name'], 'event_id' => $link['event_id'], 'deleted' => false, 'reason' => flow_booking_delete_outlook_block($link)];
        if ($done['reason'] === '') {
            $email = (string) ($link['grant_email'] ?? '');
            if ($email !== '' && function_exists('flow_gp_delete_event')) {
                flow_gp_delete_event($email, $id);
                $done['deleted'] = function_exists('flow_outlook_event_id') && flow_outlook_event_id($id, $email) === '';
                if (!$done['deleted']) {
                    $done['reason'] = 'Outlook svarade inte ok.';
                }
            }
        }
        $outlook[] = $done;
    }

    $removedLog = 0;
    if ($entries !== []) {
        $fresh = flow_calendar_log_read();
        $keep = [];
        $dropIds = [];
        foreach ($fresh['entries'] as $entry) {
            if (is_array($entry) && (int) ($entry['booking_id'] ?? 0) === $id) {
                $removedLog++;
                $dropIds[] = (int) ($entry['id'] ?? 0);
                continue;
            }
            $keep[] = $entry;
        }
        $fresh['entries'] = $keep;
        flow_calendar_log_write($fresh);
        flow_calendar_log_rows_drop_ids($dropIds);
    }
    if (function_exists('flow_gp_week_events_cache_forget')) {
        flow_gp_week_events_cache_forget();
    }
    return [
        'dry' => false,
        'booking' => $summary,
        'backup' => $backupPath,
        'deleted' => true,
        'log_removed' => $removedLog,
        'outlook' => $outlook,
    ];
}

/** Tom sträng = FLOW:s egen testhändelse som får tas bort; annars varför den lämnas. */
function flow_booking_delete_outlook_block(array $link): string
{
    if (empty($link['fetched'])) {
        return 'Händelsen kunde inte läsas, rörs inte.';
    }
    if (empty($link['title_matches'])) {
        return 'Titeln är inte bokningens, rörs inte.';
    }
    if ((int) ($link['other_participants'] ?? 0) > 0) {
        return 'Har deltagare, rörs inte (skulle avisera).';
    }
    return '';
}

function flow_booking_delete_rename_backup(string $relative, int $id): string
{
    $abs = $relative;
    if (!str_starts_with($relative, '/') && defined('FLOW_ROOT')) {
        $abs = dirname(FLOW_ROOT) . '/' . $relative;
    }
    $target = str_replace('/calendar-log-', '/booking-' . $id . '-', $abs);
    if ($target !== $abs && @rename($abs, $target)) {
        return str_replace('/calendar-log-', '/booking-' . $id . '-', $relative);
    }
    return $relative;
}

/* —— Kalender v2: svenska datum, röda dagar, interna poster, utanför 07–17 —— */

/** «5 okt» (år bara när det inte är innevarande år). */
function flow_calendar_sv_date(string $ymd, bool $withWeekday = false): string
{
    try {
        $dt = new DateTimeImmutable(substr($ymd, 0, 10));
    } catch (Exception) {
        return $ymd;
    }
    $months = [1 => 'jan', 2 => 'feb', 3 => 'mar', 4 => 'apr', 5 => 'maj', 6 => 'jun', 7 => 'jul', 8 => 'aug', 9 => 'sep', 10 => 'okt', 11 => 'nov', 12 => 'dec'];
    $label = $dt->format('j') . ' ' . $months[(int) $dt->format('n')];
    if ($dt->format('Y') !== flow_clock_now()->format('Y')) {
        $label .= ' ' . $dt->format('Y');
    }
    return $withWeekday ? flow_sv_weekday($dt, true) . ' ' . $label : $label;
}

/** «07–11», «07:30–11» */
function flow_calendar_time_label(string $startsAt, string $endsAt): string
{
    $start = flow_month_clock($startsAt);
    $end = flow_month_clock($endsAt);
    if ($start === '') {
        return '';
    }
    return $end !== '' ? $start . '–' . $end : $start;
}

/** «mån 2 nov · 07:00–11:00», heldag «mån 2 nov–fre 6 nov». */
function flow_calendar_when_label(string $startsAt, string $endsAt): string
{
    try {
        $start = new DateTimeImmutable($startsAt);
        $end = new DateTimeImmutable($endsAt);
    } catch (Exception) {
        return '';
    }
    if (flow_booking_is_all_day($startsAt, $endsAt)) {
        $last = $end->modify('-1 day');
        $first = flow_calendar_sv_date($start->format('Y-m-d'), true);
        if ($last->format('Y-m-d') <= $start->format('Y-m-d')) {
            return $first . ' · heldag';
        }
        return $first . '–' . flow_calendar_sv_date($last->format('Y-m-d'), true);
    }
    return flow_calendar_sv_date($start->format('Y-m-d'), true) . ' · ' . $start->format('H:i') . '–' . $end->format('H:i');
}

function flow_calendar_order_key(string $startsAt): int
{
    try {
        $dt = new DateTimeImmutable($startsAt);
    } catch (Exception) {
        return 0;
    }
    return ((int) $dt->format('H')) * 60 + (int) $dt->format('i');
}

/**
 * Påskdagen (gregoriansk, utan ext-calendar). Samma formel som i Ordrar.
 */
function flow_calendar_easter_sunday(int $year): DateTimeImmutable
{
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day = (($h + $l - 7 * $m + 114) % 31) + 1;

    return new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), new DateTimeZone('Europe/Stockholm'));
}

/**
 * Svenska helgdagar plus midsommarafton, julafton och nyårsafton.
 * Samma dagar som Ordrar. Kalendersidan laddar inte ordrar.php.
 *
 * @return array<string, string> Y-m-d => namn
 */
function flow_calendar_red_year_compute(int $year): array
{
    if ($year < 1583 || $year > 2199) {
        return [];
    }
    $y = sprintf('%04d', $year);
    $days = [
        $y . '-01-01' => 'Nyårsdagen',
        $y . '-01-06' => 'Trettondedag jul',
        $y . '-05-01' => 'Första maj',
        $y . '-06-06' => 'Nationaldagen',
        $y . '-12-24' => 'Julafton',
        $y . '-12-25' => 'Juldagen',
        $y . '-12-26' => 'Annandag jul',
        $y . '-12-31' => 'Nyårsafton',
    ];
    $easter = flow_calendar_easter_sunday($year);
    $days[$easter->modify('-2 days')->format('Y-m-d')] = 'Långfredagen';
    $days[$easter->modify('-1 day')->format('Y-m-d')] = 'Påskafton';
    $days[$easter->format('Y-m-d')] = 'Påskdagen';
    $days[$easter->modify('+1 day')->format('Y-m-d')] = 'Annandag påsk';
    $days[$easter->modify('+39 days')->format('Y-m-d')] = 'Kristi himmelsfärdsdag';
    $days[$easter->modify('+49 days')->format('Y-m-d')] = 'Pingstdagen';
    $tz = new DateTimeZone('Europe/Stockholm');
    for ($d = 19; $d <= 25; $d++) {
        $day = new DateTimeImmutable(sprintf('%s-06-%02d 00:00:00', $y, $d), $tz);
        if ((int) $day->format('N') === 5) {
            $days[$day->format('Y-m-d')] = 'Midsommarafton';
            $days[$day->modify('+1 day')->format('Y-m-d')] = 'Midsommardagen';
            break;
        }
    }
    $nov = new DateTimeImmutable($y . '-10-31 00:00:00', $tz);
    for ($i = 0; $i < 7; $i++) {
        $day = $nov->modify('+' . $i . ' days');
        if ((int) $day->format('N') === 6) {
            $days[$day->format('Y-m-d')] = 'Alla helgons dag';
            break;
        }
    }
    ksort($days);

    return $days;
}

function flow_calendar_red_year_key(int $year): string
{
    return 'calendar_red_days_v1_' . $year;
}

/**
 * @param array<string, string> $days
 */
function flow_calendar_red_year_ok(int $year, array $days): bool
{
    $y = sprintf('%04d', $year);
    if (($days[$y . '-01-01'] ?? '') !== 'Nyårsdagen' || count($days) < 15 || count($days) > 20) {
        return false;
    }
    foreach ($days as $day => $name) {
        if (!is_string($day) || !is_string($name) || $name === '' || strlen($name) > 40) {
            return false;
        }
        if (preg_match('/\A' . $y . '-(\d{2})-(\d{2})\z/', $day, $m) !== 1 || !checkdate((int) $m[1], (int) $m[2], $year)) {
            return false;
        }
    }

    return true;
}

/**
 * @return array<string, string>|null
 */
function flow_calendar_red_year_store(): bool
{
    if (!function_exists('flow_store') || !empty($GLOBALS['_FLOW_STORE_OPENING']) || !function_exists('flow_driver')) {
        return false;
    }
    $driver = flow_driver();
    if ($driver === 'sqlite' || $driver === 'mysql') {
        return true;
    }

    return function_exists('flow_store_pdo_override') && flow_store_pdo_override() instanceof PDO;
}

/**
 * @return array<string, string>|null
 */
function flow_calendar_red_year_read(int $year): ?array
{
    if (!flow_calendar_red_year_store()) {
        return null;
    }
    try {
        $raw = flow_store()->setting(flow_calendar_red_year_key($year));
    } catch (Throwable) {
        return null;
    }
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    $days = [];
    foreach ($data as $day => $name) {
        if (!is_string($day) || !is_string($name)) {
            return null;
        }
        $days[$day] = $name;
    }

    return flow_calendar_red_year_ok($year, $days) ? $days : null;
}

/**
 * @param array<string, string> $days
 */
function flow_calendar_red_year_write(int $year, array $days): void
{
    if (!flow_calendar_red_year_store() || !flow_calendar_red_year_ok($year, $days)) {
        return;
    }
    $json = json_encode($days, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        return;
    }
    try {
        flow_store()->setSetting(flow_calendar_red_year_key($year), $json);
    } catch (Throwable) {
        // Visningen använder redan årets lista i minnet.
    }
}

/**
 * Röda dagar för ett år. Räknas en gång och ligger kvar i settings.
 *
 * @return array<string, string> Y-m-d => namn
 */
function flow_calendar_se_holidays(int $year): array
{
    static $cache = [];
    if (isset($cache[$year])) {
        return $cache[$year];
    }
    $stored = flow_calendar_red_year_read($year);
    if ($stored !== null) {
        $cache[$year] = $stored;
        return $stored;
    }
    $days = flow_calendar_red_year_compute($year);
    $cache[$year] = $days;
    // shortcut: cachen litar på nyckeln v1, byt till v2 när helgdagslistan ändras.
    flow_calendar_red_year_write($year, $days);

    return $days;
}

/**
 * Röda dagar (helgdagar, jul- och nyårsafton) mellan två datum.
 * Samma lista som Ordrar använder för första lediga tid (#264).
 *
 * @return array<string, string> Y-m-d => namn
 */
function flow_calendar_red_days(DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $out = [];
    $fromKey = $from->format('Y-m-d');
    $toKey = $to->format('Y-m-d');
    for ($y = (int) $from->format('Y'); $y <= (int) $to->format('Y'); $y++) {
        foreach (flow_calendar_se_holidays($y) as $day => $name) {
            if ($day >= $fromKey && $day <= $toKey) {
                $out[$day] = $name;
            }
        }
    }

    return $out;
}

/**
 * Interna Outlook-poster (kickoff, ADMIN …) som ligger i flera kalendrar samtidigt
 * slås ihop till en rad med alla namn.
 */
function flow_calendar_merge_outlook(array $events): array
{
    $out = [];
    $index = [];
    foreach ($events as $event) {
        if (!is_array($event)) {
            continue;
        }
        $key = flow_calendar_compact_text((string) ($event['title'] ?? '')) . '|'
            . (string) ($event['starts_at'] ?? '') . '|' . (string) ($event['ends_at'] ?? '') . '|' . (!empty($event['all_day']) ? '1' : '0');
        $who = trim((string) ($event['who'] ?? ''));
        if (isset($index[$key])) {
            $i = $index[$key];
            $names = array_values(array_filter(array_map('trim', explode(',', (string) ($out[$i]['who'] ?? '')))));
            if ($who !== '' && !in_array($who, $names, true)) {
                $names[] = $who;
            }
            $out[$i]['who'] = implode(', ', $names);
            continue;
        }
        $index[$key] = count($out);
        $out[] = $event;
    }
    return $out;
}

function flow_calendar_outlook_inner_html(array $event, bool $allDay): string
{
    $title = trim((string) ($event['title'] ?? ''));
    $who = trim((string) ($event['who'] ?? ''));
    $time = $allDay ? '' : flow_calendar_time_label((string) ($event['starts_at'] ?? ''), (string) ($event['ends_at'] ?? ''));
    $html = $time !== '' ? '<span class="wg-time">' . e($time) . '</span>' : '';
    $html .= '<strong class="wg-lead">' . e($title !== '' ? $title : 'Upptagen') . '</strong>';
    if ($who !== '') {
        $html .= '<span class="wg-meta">' . e($who) . '</span>';
    }
    return $html;
}

/**
 * Bokningar och Outlook-poster som helt ligger före 07 eller efter 17 en vardag.
 * Visas som en kort rad ovanför/under dagen («19:00 Privat»), inte i rutnätet.
 *
 * @param list<DateTimeImmutable> $days
 * @return array{early: array<string, list<string>>, late: array<string, list<string>>}
 */
function flow_calendar_outside_hours(array $bookings, array $outlookEvents, array $days): array
{
    $early = [];
    $late = [];
    $items = [];
    foreach ($bookings as $row) {
        if (is_array($row)) {
            $items[] = ['kind' => 'booking', 'starts' => (string) ($row['starts_at'] ?? ''), 'ends' => (string) ($row['ends_at'] ?? ''), 'row' => $row];
        }
    }
    foreach ($outlookEvents as $event) {
        if (is_array($event) && empty($event['all_day'])) {
            $items[] = ['kind' => 'outlook', 'starts' => (string) ($event['starts_at'] ?? ''), 'ends' => (string) ($event['ends_at'] ?? ''), 'event' => $event];
        }
    }
    foreach ($days as $day) {
        $key = $day->format('Y-m-d');
        $gridStart = $day->setTime(7, 0);
        $gridEnd = $day->setTime(17, 0);
        foreach ($items as $item) {
            if (flow_booking_is_all_day($item['starts'], $item['ends'])) {
                continue;
            }
            try {
                $start = new DateTimeImmutable($item['starts']);
                $end = new DateTimeImmutable($item['ends']);
            } catch (Exception) {
                continue;
            }
            if (trim($item['ends']) === '' || $end < $start) {
                if ($start->format('Y-m-d') !== $key) {
                    continue; // tomt/omvänt slut: som förut bara startdagen
                }
            } elseif ($start >= $gridEnd->modify('+7 hours') || $end <= $gridStart->modify('-7 hours')) {
                continue; // pågår inte dygnet
            }
            if ($end > $gridStart && $start < $gridEnd) {
                continue;
            }
            $clock = $start->format('Y-m-d') === $key ? $start->format('H:i') : '00:00';
            if ($item['kind'] === 'booking') {
                $row = $item['row'];
                $label = flow_booking_address_lead($row['address'] ?? null);
                if ($label === '') {
                    $label = trim((string) ($row['customer_name'] ?? '')) ?: 'Bokning';
                }
                $html = '<button type="button" class="wg-out-item ' . e(flow_booking_job_class($row)) . '" data-js="edit-booking" data-wave="bookings"' . flow_booking_data_attrs($row) . '>'
                    . '<span class="wg-out-time">' . e($clock) . '</span>' . flow_booking_rep_icon($row) . ' ' . e($label) . '</button>';
            } else {
                $event = $item['event'];
                $title = trim((string) ($event['title'] ?? '')) ?: 'Upptagen';
                $who = trim((string) ($event['who'] ?? ''));
                $linked = flow_calendar_outlook_booking_row($event);
                if ($linked !== null) {
                    $html = '<button type="button" class="wg-out-item ' . e(flow_booking_job_class($linked)) . '" data-js="edit-booking" data-wave="bookings"' . flow_booking_data_attrs($linked) . '>'
                        . '<span class="wg-out-time">' . e($clock) . '</span> ' . e($title) . '</button>';
                } else {
                    $html = '<span class="wg-out-item is-internal" data-js="outlook-busy" data-wave="outlook" title="' . e($who) . '"' . flow_calendar_busy_data_attrs($event) . '>'
                        . '<span class="wg-out-time">' . e($clock) . '</span> ' . e($title) . '</span>';
                }
            }
            if ($start >= $gridEnd) {
                $late[$key][] = [$clock, $html];
            } else {
                $early[$key][] = [$clock, $html];
            }
        }
    }
    $flat = static function (array $byDay): array {
        $out = [];
        foreach ($byDay as $key => $list) {
            usort($list, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));
            $out[$key] = array_map(static fn(array $pair): string => $pair[1], $list);
        }
        return $out;
    };
    return ['early' => $flat($early), 'late' => $flat($late)];
}

/**
 * Länk från en bokning till ordern (v3) eller påminnelsen.
 *
 * @return array{order:string, reminder:string}
 */
function flow_calendar_booking_links(array $row): array
{
    static $cache = null; // ['tenant' => int, 'map' => array]; ny kund i cron-loopen = ny karta
    $empty = ['order' => '', 'reminder' => ''];
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0) {
        return $empty;
    }
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
    if ($cache === null || $cache['tenant'] !== $tenant || !empty($GLOBALS['_FLOW_CAL_LINKS_RESET'])) {
        $map = [];
        unset($GLOBALS['_FLOW_CAL_LINKS_RESET']);
        if (function_exists('flow_purchase_booking_ids_cache_path')) {
            $cachePath = flow_purchase_booking_ids_cache_path();
            if (is_file($cachePath)) {
                @unlink($cachePath);
            }
        }
        if (function_exists('flow_purchase_booking_ids')) {
            try {
                $map = flow_purchase_booking_ids();
            } catch (Throwable) {
                $map = [];
            }
        }
        $cache = ['tenant' => $tenant, 'map' => $map];
    }
    $byBooking = $cache['map'];
    $company = function_exists('flow_booking_company') ? (flow_booking_company($row) ?? flow_selected_company()) : flow_selected_company();
    $reminderFromOrder = (int) ($byBooking[$id] ?? 0);
    if ($reminderFromOrder > 0 && function_exists('flow_ordrar_url')) {
        return ['order' => flow_ordrar_url(['co' => $company, 'id' => $reminderFromOrder]), 'reminder' => ''];
    }
    $reminderId = (int) ($row['reminder_id'] ?? 0);
    if ($reminderId <= 0 && function_exists('flow_store')) {
        try {
            $reminder = flow_store()->findOpenReminderByBooking($id);
            $reminderId = is_array($reminder) ? (int) ($reminder['id'] ?? 0) : 0;
        } catch (Throwable) {
            $reminderId = 0;
        }
    }
    if ($reminderId > 0 && function_exists('flow_reminders_url')) {
        return ['order' => '', 'reminder' => flow_reminders_url(['co' => $company, 'open' => $reminderId, 'who' => 'all', 'q' => ''])];
    }
    return $empty;
}

require_once __DIR__ . '/calendar/api.php';
