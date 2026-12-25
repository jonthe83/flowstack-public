<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/domain.php';

/**
 * HTTP-gränsen för kalenderkroken. Session, CSRF och svaret (JSON)
 * stannar i hook.php. graph-hook.php är sidan för Graph-notiser och
 * behåller ordningen last_hook, kö, 503, kvittens.
 */

function flow_outlook_hook_authorized(): bool
{
    return function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized();
}

function flow_outlook_hook(FlowStore $store, array $input): array
{
    $action = (string) ($input['action'] ?? '');
    if ($action === 'calendar.outlook_backfill') {
        return flow_outlook_backfill($store, flow_outlook_is_dry($input));
    }
    if ($action === 'calendar.backfill_details') {
        return flow_outlook_backfill_details($store, $input);
    }
    if ($action === 'calendar.booking_set_resources') {
        $id = (int) ($input['booking_id'] ?? 0);
        if ($id <= 0) {
            throw new InvalidArgumentException('booking_id saknas.');
        }
        if (!array_key_exists('resources', $input)) {
            throw new InvalidArgumentException('resources saknas.');
        }

        return flow_outlook_set_resources($store, $id, $input['resources'], flow_outlook_is_dry($input));
    }

    return ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
}

/** JSON för kalenderns sökfält. Sidan anropar den här, inte förrådet. */
function flow_calendar_respond_search(FlowStore $store): never
{
    flow_calendar_wave_release();
    $q = trim((string) ($_GET['q'] ?? ''));
    $scope = flow_search_scope(isset($_GET['scope']) ? (string) $_GET['scope'] : null);
    $rows = flow_calendar_search_bookings($store, $q, flow_calendar_search_limit(), null, $scope);
    if (function_exists('flow_calendar_warm_contacts')) {
        flow_calendar_warm_contacts($rows);
    }
    $hits = [];
    foreach ($rows as $row) {
        $hits[] = flow_calendar_search_hit($row);
    }
    flow_json([
        'ok' => true,
        'q' => $q,
        'scope' => $scope,
        'hits' => $hits,
        'limit' => flow_calendar_search_limit(),
    ]);
}

/** JSON för listvyn och «ladda fler». */
function flow_calendar_respond_list(FlowStore $store): never
{
    flow_calendar_wave_release();
    flow_calendar_share_reads(true);
    flow_json(flow_calendar_list_payload($store));
}

/**
 * Upptaget per dag för en månad (månadsväljaren i bokningsarket). Skrivskyddad.
 * Bara valt bolag, utan filter på person eller jobb. Bokningen `exclude` räknas inte med.
 *
 * @return array{ok:true,month:string,days:array<string,array<string,mixed>>}
 */
function flow_calendar_occupancy(FlowStore $store, string $month, int $exclude = 0): array
{
    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) !== 1 || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
        throw new InvalidArgumentException('Ogiltig månad.');
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $first = new DateTimeImmutable($month . '-01 00:00:00', $tz);
    $next = $first->modify('first day of next month');
    $rows = flow_calendar_office_bookings($store, $first, $next);
    $days = [];
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['status'] ?? '') === 'cancelled' || (int) ($row['id'] ?? 0) === $exclude) {
            continue;
        }
        try {
            $start = new DateTimeImmutable((string) $row['starts_at']);
            $end = new DateTimeImmutable((string) $row['ends_at']);
        } catch (Exception) {
            continue;
        }
        if ($end <= $start) {
            $end = $start->modify('+1 hour');
        }
        $hit = flow_calendar_search_hit($row);
        $allDay = !empty($hit['all_day']);
        $day = max($start->setTime(0, 0), $first);
        for ($i = 0; $i < 31 && $day < $end; $i++, $day = $day->modify('+1 day')) {
            $dayEnd = $day->modify('+1 day');
            if ($dayEnd <= $first || $day >= $next) {
                continue;
            }
            $s = $start > $day ? $start : $day;
            $e = $end < $dayEnd ? $end : $dayEnd;
            $sMin = (int) $s->format('G') * 60 + (int) $s->format('i');
            $eMin = $e == $dayEnd ? 1440 : (int) $e->format('G') * 60 + (int) $e->format('i');
            $key = $day->format('Y-m-d');
            $days[$key] ??= ['state' => 'busy', 'slots' => ['09' => false, '14' => false], 'items' => []];
            if (!$allDay) {
                if ($sMin < 600 && $eMin > 540) {
                    $days[$key]['slots']['09'] = true;
                }
                if ($sMin < 900 && $eMin > 840) {
                    $days[$key]['slots']['14'] = true;
                }
            }
            $days[$key]['items'][] = [
                'id' => (int) $hit['id'],
                'time' => (string) $hit['time'],
                'title' => (string) $hit['title'],
                'all_day' => $allDay,
                'start' => sprintf('%02d:%02d', intdiv($sMin, 60), $sMin % 60),
                'end' => $eMin >= 1440 ? '24:00' : sprintf('%02d:%02d', intdiv($eMin, 60), $eMin % 60),
            ];
        }
    }
    foreach ($days as $key => $info) {
        if ($info['slots']['09'] && $info['slots']['14']) {
            $days[$key]['state'] = 'full';
        }
    }
    ksort($days);

    return ['ok' => true, 'month' => $month, 'days' => $days];
}

function flow_calendar_respond_occupancy(FlowStore $store): never
{
    flow_calendar_wave_release();
    try {
        $payload = flow_calendar_occupancy($store, (string) ($_GET['month'] ?? ''), (int) ($_GET['exclude'] ?? 0));
    } catch (InvalidArgumentException) {
        flow_json(['ok' => false, 'error' => 'Ogiltig månad.'], 400);
    }
    flow_json($payload);
}

/**
 * Kalenderns smarta läsningar (src/calendar/smart.php): calendar-find, calendar-quick och calendar-prep. Bara kund (tenant ≥ 2). Sparar inget.
 */
function flow_calendar_respond_smart(FlowStore $store, string $intent): never
{
    if (!flow_copy_core()) {
        flow_json(['ok' => false, 'error' => 'Finns inte.'], 404);
    }
    require_once __DIR__ . '/smart.php';
    flow_calendar_wave_release();
    try {
        $payload = match ($intent) {
            'calendar-find' => flow_calendar_find_payload($store, $_GET),
            'calendar-quick' => flow_calendar_quick_payload($store, is_string($_GET['q'] ?? null) ? $_GET['q'] : ''),
            'calendar-prep' => flow_calendar_prep_payload($store, (int) ($_GET['id'] ?? 0), (int) ($_GET['series_id'] ?? 0), is_string($_GET['occ'] ?? null) ? $_GET['occ'] : ''),
        };
    } catch (InvalidArgumentException $e) {
        flow_json(['ok' => false, 'error' => flow_public_error_text($e)], 400);
    }
    if ($payload === null) {
        flow_json(['ok' => false, 'error' => 'Bokningen finns inte.'], 404);
    }
    flow_json($payload);
}
