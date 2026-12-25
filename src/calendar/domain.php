<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/search/flow_search_quick.php';
require_once __DIR__ . '/CalendarRepository.php';
require_once __DIR__ . '/integrations.php';

/**
 * Kalenderns regler: tid från Graph, free/busy, dry, resurser och
 * tillbakaläsning. SQL ligger i CalendarRepository. Graph-anrop går
 * via den utbytbara klienten. Ingen kund blir deltagare och inget
 * kundmejl skickas härifrån.
 */

const FLOW_OUTLOOK_BACKFILL_FROM = '2026-10-18 00:00:00';

function flow_outlook_resource_for_email(array $row, string $email): string
{
    $email = function_exists('flow_normalize_person_email') ? (flow_normalize_person_email($email) ?? '') : strtolower(trim($email));
    $company = function_exists('flow_booking_company') ? flow_booking_company($row) : null;
    foreach (flow_assignees_from_row($row) as $name) {
        $who = flow_gp_person_email((string) $name, $company);
        if ($who !== '' && strcasecmp($who, $email) === 0) {
            return (string) $name;
        }
    }
    foreach (flow_gp_staff_emails() as $addr => $info) {
        if (strcasecmp((string) $addr, $email) === 0) {
            return (string) ($info['name'] ?? $email);
        }
    }

    return $email;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array{booking_id:int,resource:string,email:string,graph_event_id:string,show_as:string}>
 */
function flow_outlook_event_rows(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'booking_id' => (int) ($row['booking_id'] ?? 0),
            'resource' => (string) ($row['resource'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'graph_event_id' => (string) ($row['graph_event_id'] ?? ''),
            'show_as' => (string) ($row['show_as'] ?? 'busy'),
        ];
    }

    return $out;
}

function flow_outlook_resource_blocks(int $bookingId, string $who): bool
{
    $pdo = flow_outlook_pdo();
    if (!$pdo || $bookingId <= 0 || trim($who) === '') {
        return true;
    }
    $want = strtolower(trim($who));
    $seen = false;
    foreach (CalendarRepository::on($pdo)->resourceRows($bookingId) as $row) {
        $resource = strtolower(trim((string) ($row['resource'] ?? '')));
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        if ($resource !== $want && $email !== $want) {
            continue;
        }
        $show = strtolower(trim((string) ($row['show_as'] ?? 'busy')));
        if (in_array($show, ['free', 'workingelsewhere'], true)) {
            return false;
        }
    }
    unset($seen);

    return true;
}

function flow_outlook_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];

    return !($dry === 0 || $dry === '0' || $dry === false);
}

/** @return list<string> */
function flow_outlook_resource_names(mixed $raw, ?string $company): array
{
    if (is_string($raw)) {
        $raw = array_map('trim', explode(',', $raw));
    }
    if (!is_array($raw)) {
        $raw = [];
    }

    return flow_require_installers(flow_parse_assignees($raw, $company));
}

/**
 * @return array{ok:bool,dry:bool,booking_id:int,resources:list<string>,changed:bool}
 */
function flow_outlook_set_resources(FlowStore $store, int $bookingId, mixed $resources, bool $dry): array
{
    if (flow_outlook_pdo() === null) {
        throw new RuntimeException('SQL saknas.');
    }
    $row = $store->getBooking($bookingId);
    if (!$row) {
        throw new InvalidArgumentException('Bokningen finns inte.');
    }
    if (($row['status'] ?? '') === 'cancelled') {
        throw new InvalidArgumentException('Bokningen är avbokad.');
    }
    $company = flow_booking_company($row);
    $names = flow_outlook_resource_names($resources, $company);
    $before = flow_assignees_from_row($row);
    $changed = $before !== $names;
    flow_outlook_audit($bookingId, $names, $dry, $changed);
    if ($dry || !$changed) {
        return ['ok' => true, 'dry' => $dry, 'booking_id' => $bookingId, 'resources' => $names, 'changed' => $changed];
    }
    $saved = $store->saveBooking($bookingId, [
        'assignees' => $names,
        'assignee' => flow_assignees_join($names),
        'updated_at' => (string) ($row['updated_at'] ?? flow_now()),
    ]);
    if (flow_calendar_graph()->canSyncBooking()) {
        $shown = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($saved) : $saved;
        flow_calendar_graph()->syncBooking($shown);
    }
    if (function_exists('flow_gp_week_events_cache_forget')) {
        flow_gp_week_events_cache_forget();
    }

    return ['ok' => true, 'dry' => false, 'booking_id' => $bookingId, 'resources' => flow_assignees_from_row($saved), 'changed' => true];
}

/**
 * Bokningar från 2026-10-18 som saknar Outlook-händelse för en resurs.
 *
 * @return array{ok:bool,dry:bool,items:list<array{id:int,date:string,resource:string}>,written?:int}
 */
function flow_outlook_backfill(FlowStore $store, bool $dry): array
{
    if (flow_outlook_pdo() === null) {
        throw new RuntimeException('SQL saknas.');
    }
    $rows = $store->bookingsBetween(FLOW_OUTLOOK_BACKFILL_FROM, '2100-01-01 00:00:00');
    $items = [];
    $written = 0;
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['status'] ?? '') === 'cancelled') {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $date = substr((string) ($row['starts_at'] ?? ''), 0, 10);
        if ($id <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        $company = flow_booking_company($row);
        $have = [];
        foreach (flow_outlook_events_for_booking($id) as $link) {
            if ((string) ($link['graph_event_id'] ?? '') !== '') {
                $have[strtolower((string) $link['email'])] = true;
            }
        }
        foreach (flow_assignees_from_row($row) as $name) {
            $email = flow_gp_person_email((string) $name, $company);
            if ($email === '' || isset($have[strtolower($email)])) {
                continue;
            }
            $items[] = ['id' => $id, 'date' => $date, 'resource' => (string) $name];
            $shown = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
            if (!$dry && flow_calendar_graph()->upsertEvent($email, $shown)) {
                $written++;
            }
        }
    }
    $out = ['ok' => true, 'dry' => $dry, 'items' => $items];
    if (!$dry) {
        $out['written'] = $written;
    }

    return $out;
}

function flow_outlook_graph_zone_is_utc(string $zone): bool
{
    $zone = strtolower(trim($zone));

    return $zone === 'utc' || $zone === 'gmt' || str_contains($zone, 'utc');
}

function flow_outlook_graph_has_offset(string $raw): bool
{
    return (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', trim($raw));
}

/** Graph-tid till DateTime. UTC utan Z tolkas som UTC, inte som serverns zon. */
function flow_outlook_parse_graph_datetime(string $raw, string $zone): ?DateTimeImmutable
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $raw = preg_replace('/\.\d+/', '', $raw) ?? $raw;
    try {
        if (flow_outlook_graph_has_offset($raw)) {
            return new DateTimeImmutable($raw);
        }
        if (flow_outlook_graph_zone_is_utc($zone)) {
            return new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        }
        if ($zone !== '') {
            try {
                return new DateTimeImmutable($raw, new DateTimeZone($zone));
            } catch (Throwable) {
            }
        }

        return new DateTimeImmutable($raw);
    } catch (Throwable) {
        return null;
    }
}

/** @return array{starts_at:string,ends_at:string}|null */
function flow_outlook_event_times(array $event): ?array
{
    $tzName = function_exists('flow_gp_tz') ? flow_gp_tz() : 'Europe/Stockholm';
    $tz = new DateTimeZone($tzName);
    $allDay = !empty($event['isAllDay']);
    $startRaw = (string) ($event['start']['dateTime'] ?? '');
    $endRaw = (string) ($event['end']['dateTime'] ?? '');
    $zone = (string) ($event['start']['timeZone'] ?? '');
    $start = flow_outlook_parse_graph_datetime($startRaw, $zone);
    $end = flow_outlook_parse_graph_datetime($endRaw, (string) ($event['end']['timeZone'] ?? $zone));
    if ($start === null || $end === null) {
        return null;
    }
    $start = $start->setTimezone($tz);
    $end = $end->setTimezone($tz);
    if ($allDay) {
        $start = $start->setTime(0, 0, 0);
        $end = $end->setTime(0, 0, 0);
        if ($end <= $start) {
            $end = $start->modify('+1 day');
        }
    }

    return [
        'starts_at' => $start->format('Y-m-d H:i:s'),
        'ends_at' => $end->format('Y-m-d H:i:s'),
    ];
}

/** @return list<array<string, mixed>>|null */
function flow_outlook_delta_events(string $email): ?array
{
    $saved = flow_outlook_delta_link($email);
    if ($saved !== '') {
        $path = $saved;
    } else {
        $from = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-30 days');
        $to = $from->modify('+400 days');
        $path = 'users/' . rawurlencode($email) . '/calendarView/delta?startDateTime='
            . rawurlencode($from->format('Y-m-d\TH:i:s\Z'))
            . '&endDateTime=' . rawurlencode($to->format('Y-m-d\TH:i:s\Z'));
    }
    $events = [];
    for ($page = 0; $page < 5; $page++) {
        $res = flow_calendar_graph()->request('GET', $path, null, ['Prefer: outlook.timezone="Europe/Stockholm"']);
        $code = (int) ($res['code'] ?? 0);
        if ($code !== 200) {
            if ($saved !== '' && in_array($code, [400, 410], true)) {
                flow_outlook_delta_save($email, '');
            }

            return null;
        }
        $body = is_array($res['body'] ?? null) ? $res['body'] : [];
        foreach ((array) ($body['value'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = $event;
            }
        }
        $delta = trim((string) ($body['@odata.deltaLink'] ?? ''));
        $next = trim((string) ($body['@odata.nextLink'] ?? ''));
        if ($delta !== '') {
            flow_outlook_delta_save($email, $delta);

            return $events;
        }
        if ($next === '') {
            return $events;
        }
        $path = $next;
        $saved = '';
    }

    return $events;
}

function flow_outlook_fetch_event(string $email, string $eventId): ?array
{
    $res = flow_calendar_graph()->request(
        'GET',
        'users/' . rawurlencode($email) . '/events/' . rawurlencode($eventId) . '?$select=id,start,end,isCancelled,showAs,isAllDay,attendees',
        null,
        ['Prefer: outlook.timezone="Europe/Stockholm"']
    );
    $code = (int) ($res['code'] ?? 0);
    if ($code === 404) {
        return ['id' => $eventId, '@removed' => ['reason' => 'deleted'], '_flow_outlook_fetched' => true];
    }
    if ($code !== 200 || !is_array($res['body'] ?? null)) {
        return null;
    }
    $body = $res['body'];
    $body['_flow_outlook_fetched'] = true;

    return $body;
}

function flow_outlook_removed_reason(array $event): string
{
    $removed = $event['@removed'] ?? null;
    if (!is_array($removed)) {
        return '';
    }

    return strtolower(trim((string) ($removed['reason'] ?? '')));
}

/**
 * Avboka bara när händelsen är borta: isCancelled, eller @removed deleted
 * bekräftat med GET 404. reason=changed betyder att den lämnade deltafönstret.
 */
function flow_outlook_event_should_drop(string $email, array $event): bool
{
    if (!empty($event['isCancelled'])) {
        return true;
    }
    $reason = flow_outlook_removed_reason($event);
    if ($reason === '') {
        return false;
    }
    if ($reason === 'changed') {
        return false;
    }
    if ($reason !== 'deleted') {
        return false;
    }
    if (!empty($event['_flow_outlook_fetched'])) {
        return true;
    }
    $id = trim((string) ($event['id'] ?? ''));
    if ($id === '' || $email === '') {
        return false;
    }
    $fresh = flow_outlook_fetch_event($email, $id);
    if ($fresh === null) {
        return false;
    }
    if (!empty($fresh['isCancelled'])) {
        return true;
    }

    return flow_outlook_removed_reason($fresh) === 'deleted' && !empty($fresh['_flow_outlook_fetched']);
}

function flow_outlook_drop_resource(FlowStore $store, array $row, string $resource, string $email): void
{
    $id = (int) ($row['id'] ?? 0);
    flow_outlook_event_delete($id, $email);
    $names = [];
    foreach (flow_assignees_from_row($row) as $name) {
        if (strcasecmp((string) $name, $resource) !== 0) {
            $names[] = (string) $name;
        }
    }
    $updated = (string) ($row['updated_at'] ?? flow_now());
    if ($names === []) {
        $saved = $store->saveBooking($id, [
            'status' => 'cancelled',
            'updated_at' => $updated,
        ]);
        if (function_exists('flow_ordrar_clear_bokad_tid_from_booking')) {
            try {
                flow_ordrar_clear_bokad_tid_from_booking($saved);
            } catch (Throwable) {
            }
        }

        return;
    }
    $store->saveBooking($id, [
        'assignees' => $names,
        'assignee' => flow_assignees_join($names),
        'updated_at' => $updated,
    ]);
}

function flow_outlook_apply_link(FlowStore $store, array $link, ?array $event): string
{
    if ($event === null) {
        return '';
    }
    $bookingId = (int) ($link['booking_id'] ?? 0);
    $row = $store->getBooking($bookingId);
    if (!$row || ($row['status'] ?? '') === 'cancelled') {
        return '';
    }
    $email = (string) ($link['email'] ?? '');
    $resource = (string) ($link['resource'] ?? '');
    if (flow_outlook_event_should_drop($email, $event)) {
        flow_outlook_drop_resource($store, $row, $resource, $email);

        return 'removed';
    }
    if (flow_outlook_removed_reason($event) !== '') {
        return '';
    }
    $show = strtolower(trim((string) ($event['showAs'] ?? 'busy')));
    if ($show === '') {
        $show = 'busy';
    }
    if ($show !== strtolower((string) ($link['show_as'] ?? 'busy'))) {
        flow_outlook_show_save($bookingId, $email, $show);
    }
    $times = flow_outlook_event_times($event);
    if ($times === null) {
        return $show === 'free' ? 'free' : '';
    }
    if ((string) $row['starts_at'] === $times['starts_at'] && (string) $row['ends_at'] === $times['ends_at']) {
        return $show === 'free' || $show === 'workingelsewhere' ? 'free' : '';
    }
    $saved = $store->saveBooking($bookingId, [
        'starts_at' => $times['starts_at'],
        'ends_at' => $times['ends_at'],
        'updated_at' => (string) ($row['updated_at'] ?? flow_now()),
    ]);
    if (function_exists('flow_calendar_log_append')) {
        flow_calendar_log_append('rescheduled', $saved, null, 'outlook', [
            'prev_starts_at' => (string) $row['starts_at'],
            'prev_ends_at' => (string) ($row['ends_at'] ?? ''),
            'who' => $resource,
        ]);
    }
    if (function_exists('flow_booking_mark_move_mail')) {
        flow_booking_mark_move_mail($bookingId, $times['starts_at'], $saved);
    }
    if (function_exists('flow_ordrar_sync_bokad_tid_from_booking')) {
        flow_ordrar_sync_bokad_tid_from_booking($saved);
    }
    if (empty($GLOBALS['_FLOW_OUTLOOK_PULL']) && flow_calendar_graph()->canSyncBooking()) {
        $GLOBALS['_FLOW_OUTLOOK_PULL'] = true;
        try {
            $shown = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($saved) : $saved;
            flow_calendar_graph()->syncBooking($shown, $email);
        } finally {
            unset($GLOBALS['_FLOW_OUTLOOK_PULL']);
        }
    }

    return 'updated';
}

/**
 * Delta per resursbrevlåda. Saknas delta läses varje sparad händelse med GET.
 * Uppdaterar tid och free/busy. Skickar inget mejl härifrån; en flyttad
 * tid märks med samma flyttkö som en manuell sparning.
 *
 * @return array{ok:bool,pulled:int,updated:int,freed:int,removed:int}
 */
function flow_outlook_pull(FlowStore $store): array
{
    $empty = ['ok' => true, 'pulled' => 0, 'updated' => 0, 'freed' => 0, 'removed' => 0];
    if (!empty($GLOBALS['_FLOW_OUTLOOK_PULL'])) {
        return $empty;
    }
    $mocked = isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!$mocked && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return $empty;
    }
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        return $empty;
    }
    $links = flow_outlook_event_rows(CalendarRepository::on($pdo)->allEventsStatement()?->fetchAll() ?: []);
    $pdo = null;
    $byEmail = [];
    foreach ($links as $link) {
        if ($link['email'] === '' || $link['graph_event_id'] === '') {
            continue;
        }
        $byEmail[$link['email']][] = $link;
    }
    $updated = 0;
    $freed = 0;
    $removed = 0;
    $pulled = 0;
    foreach ($byEmail as $email => $rows) {
        $delta = flow_outlook_delta_events($email);
        $byId = [];
        if (is_array($delta)) {
            foreach ($delta as $event) {
                $eid = trim((string) ($event['id'] ?? ''));
                if ($eid !== '') {
                    $byId[$eid] = $event;
                }
            }
        }
        foreach ($rows as $link) {
            $event = $byId[$link['graph_event_id']] ?? null;
            if ($event === null) {
                $event = flow_outlook_fetch_event($email, $link['graph_event_id']);
            }
            if ($event === null) {
                continue;
            }
            $pulled++;
            $kind = flow_outlook_apply_link($store, $link, $event);
            if ($kind === 'updated') {
                $updated++;
            } elseif ($kind === 'free') {
                $freed++;
            } elseif ($kind === 'removed') {
                $removed++;
            }
        }
    }

    return ['ok' => true, 'pulled' => $pulled, 'updated' => $updated, 'freed' => $freed, 'removed' => $removed];
}

/**
 * dry saknas = torr. confirm=1 ensamt skriver. dry=0 utan confirm = 422. dry=1 skriver aldrig.
 *
 * @return 'dry'|'wet'|'need_confirm'
 */
function flow_outlook_details_mode(array $input): string
{
    $confirm = ($input['confirm'] ?? null) === 1
        || ($input['confirm'] ?? null) === '1'
        || ($input['confirm'] ?? null) === true;
    $hasDry = array_key_exists('dry', $input);
    $dry = flow_outlook_is_dry($input);
    if ($hasDry && !$dry && !$confirm) {
        return 'need_confirm';
    }
    if ($confirm && (!$hasDry || !$dry)) {
        return 'wet';
    }

    return 'dry';
}

/**
 * Befintliga framtida händelser får besöksadress, telefon, e-post, installationsanteckning
 * och hela påminnelsetexten. Bara location och body. Ingen tid, inga deltagare, sendUpdates=none.
 *
 * @return array<string, mixed>
 */
function flow_outlook_backfill_details(FlowStore $store, array $input): array
{
    if (flow_outlook_pdo() === null) {
        throw new RuntimeException('SQL saknas.');
    }
    $mode = flow_outlook_details_mode($input);
    if ($mode === 'need_confirm') {
        return [
            'ok' => false,
            'error' => 'Bekräfta med confirm=1.',
            'action' => 'calendar.backfill_details',
            'dry' => true,
            'written' => 0,
            'status' => 422,
        ];
    }
    $dry = $mode !== 'wet';
    $tz = new DateTimeZone(function_exists('flow_gp_tz') ? flow_gp_tz() : 'Europe/Stockholm');
    $now = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
    $rows = $store->bookingsBetween($now, '2100-01-01 00:00:00');
    $items = [];
    $written = 0;
    $failed = 0;
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['status'] ?? '') === 'cancelled') {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $targets = [];
        foreach (flow_outlook_events_for_booking($id) as $link) {
            $eventId = trim((string) ($link['graph_event_id'] ?? ''));
            $email = trim((string) ($link['email'] ?? ''));
            if ($eventId === '' || $email === '') {
                continue;
            }
            $targets[] = ['email' => $email, 'event_id' => $eventId];
        }
        if ($targets === []) {
            continue;
        }
        $date = substr((string) ($row['starts_at'] ?? ''), 0, 10);
        $items[] = ['id' => $id, 'date' => $date, 'events' => count($targets)];
        if ($dry || !flow_calendar_graph()->canPatchEventDetails()) {
            continue;
        }
        $shown = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
        foreach ($targets as $target) {
            if (flow_calendar_graph()->patchEventDetails($target['email'], $target['event_id'], $shown)) {
                $written++;
            } else {
                $failed++;
            }
        }
    }
    $out = [
        'ok' => true,
        'action' => 'calendar.backfill_details',
        'dry' => $dry,
        'items' => $items,
    ];
    if (!$dry) {
        $out['written'] = $written;
        $out['failed'] = $failed;
    }

    return $out;
}

const FLOW_CAL_LIST_PAGE = 20;

/** Listvyns fönster: alltid next (från nu, 20 i taget). Gamla today/week/month och upcoming (vyn Kommande togs bort) är alias för next. */
function flow_calendar_list_range(): string
{
    return 'next';
}

/** Perioden Lista öppnar: samma fönster som vyn man lämnar, annars listans egen. */
function flow_calendar_list_entry_range(bool $listView, bool $dayView, bool $monthView, string $listRange): string
{
    return 'next';
}

/** @return array{next:string} */
function flow_calendar_list_period_hrefs(int $weekOffset, DateTimeImmutable $day): array
{
    return [
        'next' => flow_bookings_url(['view' => 'list', 'range' => 'next']),
    ];
}

/** Dagen listans Idag-fönster visar: ?d= eller idag. */
function flow_calendar_list_focus_day(DateTimeImmutable $today): DateTimeImmutable
{
    $raw = trim((string) ($_GET['d'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
        return $today;
    }
    $tz = $today->getTimezone();
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
    if ($parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $raw) {
        return $parsed;
    }

    return $today;
}

/** Listans rubrik: «Från idag», eller «Från tisdag 17 november» när minikalendern valt en senare dag. */
function flow_calendar_list_next_label(DateTimeImmutable $today): string
{
    $day = flow_calendar_list_focus_day($today);
    if ($day <= $today) {
        return 'Från idag';
    }
    $label = 'Från ' . flow_sv_weekday($day) . ' ' . $day->format('j') . ' ' . flow_sv_month($day);
    if ($day->format('Y') !== $today->format('Y')) {
        $label .= ' ' . $day->format('Y');
    }

    return $label;
}

/** Tom sträng eller all = alla. Annars namn i personlistans ordning, eller null när alla är valda. */
function flow_calendar_normalize_who(string $raw, ?string $company): ?string
{
    if (function_exists('flow_filter_is_all_token') && flow_filter_is_all_token($raw)) {
        return null;
    }
    $staff = function_exists('flow_filter_staff') ? flow_filter_staff($company) : [];
    $names = [];
    foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $part) {
        $name = flow_resolve_person_name(trim((string) $part), $company);
        if ($name !== null && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    if ($staff !== []) {
        $names = array_values(array_filter($staff, static fn(string $name): bool => in_array($name, $names, true)));
    }
    if ($names === [] || ($staff !== [] && count($names) >= count($staff))) {
        return null;
    }

    return implode(',', $names);
}

/** Tom sträng eller all = alla produkter. En delmängd blir kommaseparerade nycklar. */
function flow_calendar_normalize_job(string $raw): ?string
{
    if (function_exists('flow_filter_is_all_token') && flow_filter_is_all_token($raw)) {
        return null;
    }
    $order = array_keys(function_exists('flow_filter_products') ? flow_filter_products() : flow_job_types());
    $keys = [];
    foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $part) {
        $key = flow_normalize_job_key(trim((string) $part));
        if ($key !== null && !in_array($key, $keys, true)) {
            $keys[] = $key;
        }
    }
    $keys = array_values(array_filter($order, static fn(string $key): bool => in_array($key, $keys, true)));
    if ($keys === [] || count($keys) >= count($order)) {
        return null;
    }

    return implode(',', $keys);
}

/**
 * Kryssruta: lägg till eller ta bort ett värde. null betyder alla.
 * value "all" på person växlar mellan alla och den inloggade (eller första namnet).
 */
function flow_calendar_toggle_token(?string $current, string $value, array $all, bool $people): ?string
{
    $selected = ($current === null || $current === '') ? $all : array_values(array_filter(array_map('trim', explode(',', $current))));
    if ($value === 'all') {
        if (count($selected) >= count($all) && $all !== []) {
            $keep = '';
            if ($people && function_exists('flow_filter_login_preset')) {
                $preset = flow_filter_login_preset(null, true);
                $keep = (string) ($preset['who'] ?? '');
            }
            if ($keep === '' || !in_array($keep, $all, true)) {
                $keep = (string) ($all[0] ?? '');
            }

            return $keep !== '' ? $keep : null;
        }

        return null;
    }
    $has = false;
    foreach ($selected as $item) {
        if (strcasecmp((string) $item, $value) === 0) {
            $has = true;
            break;
        }
    }
    if ($has) {
        $selected = array_values(array_filter(
            $selected,
            static fn(string $item): bool => strcasecmp($item, $value) !== 0
        ));
    } else {
        $selected[] = $value;
    }
    $ordered = [];
    foreach ($all as $item) {
        foreach ($selected as $sel) {
            if (strcasecmp((string) $item, (string) $sel) === 0) {
                $ordered[] = (string) $item;
                break;
            }
        }
    }
    if ($ordered === [] || count($ordered) >= count($all)) {
        return null;
    }

    return implode(',', $ordered);
}

function flow_calendar_check_href(string $kind, string $value): string
{
    $who = flow_booking_who_filter();
    $job = flow_booking_job_filter();
    $company = function_exists('flow_selected_company') ? flow_selected_company() : null;
    if ($kind === 'who') {
        $who = flow_calendar_toggle_token($who, $value, flow_filter_staff($company), true);
    } else {
        // Produkt-Alla snäver aldrig in: den pekar alltid på alla produkter.
        $job = $value === 'all' ? null : flow_calendar_toggle_token($job, $value, array_keys(flow_filter_products()), false);
    }

    return flow_bookings_url([
        'who' => ($who === null || $who === '') ? 'all' : $who,
        'job' => ($job === null || $job === '') ? 'all' : $job,
    ]);
}

function flow_calendar_check_link(string $kind, string $value, string $label, bool $on, string $dotClass): string
{
    $jobAttr = $kind === 'job' ? ' data-job="' . e($value) . '"' : '';
    $html = '<a class="cal-check' . ($on ? ' is-on' : '') . '" role="checkbox" aria-checked="'
        . ($on ? 'true' : 'false') . '" data-js="cal-nav"' . $jobAttr . ' href="' . e(flow_calendar_check_href($kind, $value)) . '">'
        . '<span class="cal-box" aria-hidden="true"></span>';
    if ($kind === 'who' && $value !== 'all') {
        $color = '';
        if (flow_copy_core()) {
            require_once __DIR__ . '/smart.php';
            $color = ' data-p="' . (int) flow_calendar_person_color([$value]) . '"';
        }
        $html .= '<span class="cal-av"' . $color . ' aria-hidden="true">' . e(mb_strtoupper(mb_substr($label, 0, 1))) . '</span>';
    }
    $html .= '<span class="cal-check-label">' . e($label) . '</span>';
    if ($dotClass !== '') {
        $html .= '<span class="cal-dot ' . e($dotClass) . '" aria-hidden="true"></span>';
    }

    return $html . '</a>';
}

function flow_calendar_people_checks_html(): string
{
    $company = function_exists('flow_selected_company') ? flow_selected_company() : null;
    $staff = flow_filter_staff($company);
    $who = flow_booking_who_filter();
    $all = $who === null || $who === '';
    $checked = [];
    if (!$all) {
        foreach (explode(',', (string) $who) as $part) {
            $name = flow_resolve_person_name(trim($part), $company);
            if ($name !== null) {
                $checked[$name] = true;
            }
        }
        if ($checked === []) {
            $all = true;
        }
    }
    $html = flow_calendar_check_link('who', 'all', 'Alla', $all, '');
    foreach ($staff as $name) {
        $html .= flow_calendar_check_link('who', $name, $name, $all || isset($checked[$name]), '');
    }

    return $html;
}

function flow_calendar_job_checks_html(): string
{
    require_once dirname(__DIR__) . '/ikk_ui.php';
    if (flow_copy_core() && !flow_ikk_bransch_on()) {
        return '';
    }
    $job = flow_booking_job_filter();
    $all = $job === null || $job === '';
    $checked = [];
    if (!$all) {
        foreach (explode(',', (string) $job) as $part) {
            $key = flow_normalize_job_key(trim($part));
            if ($key !== null) {
                $checked[$key] = true;
            }
        }
        if ($checked === []) {
            $all = true;
        }
    }
    $dots = [
        'batteri' => 'is-batteri',
        'sol' => 'is-sol',
        'laddbox' => 'is-laddbox',
        'service' => 'is-service',
    ];
    $html = flow_calendar_check_link('job', 'all', 'Alla', $all, '');
    foreach (flow_filter_products() as $key => $label) {
        $html .= flow_calendar_check_link('job', (string) $key, (string) $label, $all || isset($checked[$key]), $dots[$key] ?? '');
    }

    return $html;
}

/** Tomma listan (b5): kund utan bokningar, filter och sökning får en förklaring och knapp; annars gamla raden (Flow oförändrad). */
function flow_calendar_list_empty_html(): string
{
    if (!flow_copy_core() || flow_calendar_filter_count() !== 0 || trim((string) ($_GET['q'] ?? '')) !== '') {
        return '<p class="cal-list-empty">Inga bokningar.</p>';
    }

    return '<div class="cal-list-empty empty-first"><p><strong>Inga bokningar än.</strong></p><p>Boka din första tid, så syns den här.</p>'
        . '<button type="button" class="chip chip-primary cal-head-book cal-empty-book" onclick="document.querySelector(\'.cal-head-book\').click()">+ Boka ny tid</button></div>';
}

function flow_calendar_filter_count(): int
{
    $n = 0;
    $who = flow_booking_who_filter();
    $job = flow_booking_job_filter();
    if ($who !== null && $who !== '') {
        $n += count(array_filter(explode(',', $who), static fn(string $part): bool => trim($part) !== ''));
    }
    if ($job !== null && $job !== '') {
        $n += count(array_filter(explode(',', $job), static fn(string $part): bool => trim($part) !== ''));
    }

    return $n;
}

/** Mobil veckovy: 0 = mån–ons, 1 = tis–tor, 2 = ons–fre. ?pd= vinner. */
function flow_calendar_phone_from(DateTimeImmutable $monday, DateTimeImmutable $today): int
{
    $raw = trim((string) ($_GET['pd'] ?? ''));
    if ($raw === '0' || $raw === '1' || $raw === '2') {
        return (int) $raw;
    }
    $todayKey = $today->format('Y-m-d');
    for ($i = 0; $i < 5; $i++) {
        if ($monday->modify('+' . $i . ' days')->format('Y-m-d') === $todayKey) {
            if ($i <= 2) {
                return 0;
            }
            if ($i === 3) {
                return 1;
            }

            return 2;
        }
    }

    return 0;
}

/** @return array{0:int,1:int} */
function flow_calendar_phone_step(int $weekOffset, int $from, int $dir): array
{
    $from = max(0, min(2, $from));
    if ($dir > 0) {
        if ($from < 2) {
            return [$weekOffset, 2];
        }

        return [$weekOffset + 1, 0];
    }
    if ($from > 0) {
        return [$weekOffset, 0];
    }

    return [$weekOffset - 1, 2];
}

function flow_calendar_phone_label(DateTimeImmutable $monday, int $from): string
{
    $from = max(0, min(2, $from));
    $start = $monday->modify('+' . $from . ' days');
    $end = $monday->modify('+' . ($from + 2) . ' days');
    if ((int) $start->format('n') === (int) $end->format('n')) {
        return $start->format('j') . '–' . $end->format('j') . ' ' . flow_sv_month_short($end);
    }

    return $start->format('j') . ' ' . flow_sv_month_short($start) . '–' . $end->format('j') . ' ' . flow_sv_month_short($end);
}

function flow_calendar_mini_day_href(DateTimeImmutable $day): string
{
    $view = flow_booking_view();
    $monday = flow_monday_of($day);
    $w = flow_week_offset_for_monday($monday);
    $n = (int) $day->format('N');
    $pd = $n <= 3 ? 0 : ($n === 4 ? 1 : 2);
    if ($view === 'day') {
        return flow_bookings_url(['view' => 'day', 'd' => flow_calendar_weekday_step($day, 0)->format('Y-m-d')]);
    }
    if ($view === 'month') {
        return flow_bookings_url(['view' => 'month', 'w' => $w]);
    }
    if ($view === 'list') {
        return flow_bookings_url(['view' => 'list', 'range' => 'next', 'w' => $w, 'd' => $day->format('Y-m-d')]);
    }

    return flow_bookings_url(['view' => '', 'w' => $w, 'pd' => (string) $pd]);
}

/** @param array<string, true> $rangeKeys */
function flow_calendar_mini_html(DateTimeImmutable $monthDate, array $rangeKeys, string $onKey): string
{
    $first = $monthDate->modify('first day of this month')->setTime(0, 0);
    $gridStart = flow_monday_of($first);
    $prevMonth = $first->modify('-1 month');
    $nextMonth = $first->modify('+1 month');
    $prevW = flow_week_offset_for_monday(flow_month_anchor_monday((int) $prevMonth->format('Y'), (int) $prevMonth->format('n')));
    $nextW = flow_week_offset_for_monday(flow_month_anchor_monday((int) $nextMonth->format('Y'), (int) $nextMonth->format('n')));
    $html = '<div class="cal-mini"><div class="cal-mini-head">'
        . '<a class="cal-mini-arr" data-js="cal-nav" href="' . e(flow_bookings_url(['w' => $prevW])) . '" aria-label="Föregående månad">‹</a>'
        . '<span>' . e(flow_sv_month($first) . ' ' . $first->format('Y')) . '</span>'
        . '<a class="cal-mini-arr" data-js="cal-nav" href="' . e(flow_bookings_url(['w' => $nextW])) . '" aria-label="Nästa månad">›</a>'
        . '</div><div class="cal-mini-grid" aria-label="Minimånad">';
    foreach (['M', 'T', 'O', 'T', 'F', 'L', 'S'] as $dow) {
        $html .= '<span class="cal-mini-dow">' . $dow . '</span>';
    }
    $cursor = $gridStart;
    for ($i = 0; $i < 42; $i++) {
        $key = $cursor->format('Y-m-d');
        $cls = 'cal-mini-day';
        if ((int) $cursor->format('n') !== (int) $first->format('n')) {
            $cls .= ' is-mut';
        }
        if (isset($rangeKeys[$key])) {
            $cls .= ' is-rng';
        }
        if ($key === $onKey) {
            $cls .= ' is-on';
        }
        $html .= '<a class="' . $cls . '" data-js="cal-nav" href="' . e(flow_calendar_mini_day_href($cursor)) . '">' . e($cursor->format('j')) . '</a>';
        $cursor = $cursor->modify('+1 day');
        if ($i >= 27 && (int) $cursor->format('n') !== (int) $first->format('n') && (int) $cursor->format('N') === 1) {
            break;
        }
    }

    return $html . '</div></div>';
}

/** @return array{href:string,aria:string} */
function flow_calendar_phone_nav(DateTimeImmutable $monday, DateTimeImmutable $today, int $weekOffset, int $dir): array
{
    $from = flow_calendar_phone_from($monday, $today);
    [$w, $pd] = flow_calendar_phone_step($weekOffset, $from, $dir);

    return [
        'href' => flow_bookings_url(['view' => '', 'w' => $w, 'pd' => (string) $pd]),
        'aria' => $dir < 0 ? 'Föregående dagar' : 'Nästa dagar',
    ];
}

function flow_calendar_mini_for_window(
    DateTimeImmutable $monday,
    DateTimeImmutable $monthDate,
    bool $monthView,
    ?DateTimeImmutable $focusDay,
    DateTimeImmutable $today
): string {
    $range = [];
    $on = $today->format('Y-m-d');
    $show = $monday;
    if ($monthView) {
        $start = $monthDate->modify('first day of this month')->setTime(0, 0);
        $end = $monthDate->modify('last day of this month')->setTime(0, 0);
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            if ((int) $day->format('N') < 6) {
                $range[$day->format('Y-m-d')] = true;
            }
        }
        $show = $monthDate;
        if (!isset($range[$on])) {
            $on = $start->format('Y-m-d');
        }
    } elseif ($focusDay instanceof DateTimeImmutable) {
        $on = $focusDay->format('Y-m-d');
        $range[$on] = true;
        $show = $focusDay;
    } else {
        for ($i = 0; $i < 5; $i++) {
            $range[$monday->modify('+' . $i . ' days')->format('Y-m-d')] = true;
        }
        if (!isset($range[$on])) {
            $on = $monday->format('Y-m-d');
        }
        $show = $monday;
    }

    return flow_calendar_mini_html($show, $range, $on);
}

/** @param list<array<string,mixed>> $rows */
function flow_calendar_remember_rows(array $rows): void
{
    if (!isset($GLOBALS['_FLOW_BOOKING_CACHE']) || !is_array($GLOBALS['_FLOW_BOOKING_CACHE'])) {
        $GLOBALS['_FLOW_BOOKING_CACHE'] = [];
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0 && !array_key_exists($id, $GLOBALS['_FLOW_BOOKING_CACHE'])) {
            $GLOBALS['_FLOW_BOOKING_CACHE'][$id] = $row;
        }
    }
}

function flow_calendar_script_json(array $payload): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($payload, $flags);

    return is_string($json) ? $json : '{}';
}

function flow_calendar_state_key(): string
{
    $win = flow_calendar_visible_window();
    $day = ($win['day'] ?? null) instanceof DateTimeImmutable ? $win['day']->format('Y-m-d') : '';
    $user = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';

    return hash('sha256', implode("\n", array_merge([
        $user,
        flow_selected_company(),
        flow_booking_view(),
        flow_booking_view() === 'list' ? flow_calendar_list_range() : '',
        $win['monday']->format('Y-m-d'),
        $day,
        (string) (flow_booking_who_filter() ?? ''),
        (string) (flow_booking_job_filter() ?? ''),
    ], flow_calendar_full_week() ? ['full'] : [])));
}

/** @return list<string> */
function flow_calendar_adjacent_bookings_urls(): array
{
    $win = flow_calendar_visible_window();
    $view = flow_booking_view();
    if ($view === 'day') {
        $day = ($win['day'] ?? null) instanceof DateTimeImmutable ? $win['day'] : flow_calendar_focus_day();

        return [
            flow_bookings_url(['view' => 'day', 'd' => flow_calendar_weekday_step($day, -1)->format('Y-m-d'), 'intent' => 'calendar-bookings']),
            flow_bookings_url(['view' => 'day', 'd' => flow_calendar_weekday_step($day, 1)->format('Y-m-d'), 'intent' => 'calendar-bookings']),
        ];
    }
    if ($view === 'month') {
        $monthDate = $win['monthDate'] instanceof DateTimeImmutable ? $win['monthDate'] : $win['monday'];
        $prevMonth = $monthDate->modify('-1 month');
        $nextMonth = $monthDate->modify('+1 month');

        return [
            flow_bookings_url(['view' => 'month', 'w' => flow_week_offset_for_monday(flow_month_anchor_monday((int) $prevMonth->format('Y'), (int) $prevMonth->format('n'))), 'intent' => 'calendar-bookings']),
            flow_bookings_url(['view' => 'month', 'w' => flow_week_offset_for_monday(flow_month_anchor_monday((int) $nextMonth->format('Y'), (int) $nextMonth->format('n'))), 'intent' => 'calendar-bookings']),
        ];
    }
    $w = (int) $win['weekOffset'];

    return [
        flow_bookings_url(['view' => '', 'w' => $w - 1, 'intent' => 'calendar-bookings']),
        flow_bookings_url(['view' => '', 'w' => $w + 1, 'intent' => 'calendar-bookings']),
    ];
}

function flow_calendar_boot_from_request(): array
{
    $win = flow_calendar_visible_window();
    $monday = $win['monday'];
    $view = flow_booking_view();
    $viewName = $view === 'month' ? 'month' : ($view === 'day' ? 'day' : ($view === 'list' ? 'list' : 'week'));
    $day = ($win['day'] ?? null) instanceof DateTimeImmutable ? $win['day']->format('Y-m-d') : '';
    $who = (string) (flow_booking_who_filter() ?? '');
    $job = (string) (flow_booking_job_filter() ?? '');
    $company = flow_selected_company();
    $today = flow_clock_now()->format('Y-m-d');
    $user = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';
    $asset = '0';
    if (function_exists('flow_asset_version_token')) {
        // app.js och dess delfiler (KOM-124): ändras någon ändras nyckeln.
        $asset = flow_asset_version_token(FLOW_ROOT . '/assets/js/app.js');
        foreach (flow_js_parts('assets/js/app.js') as $appPart) {
            $asset .= '.' . flow_asset_version_token(FLOW_ROOT . '/' . $appPart);
        }
    }
    $range = $viewName === 'list' ? flow_calendar_list_range() : '';
    $q = trim((string) ($_GET['q'] ?? ''));

    return [
        'monday' => $monday->format('Y-m-d'),
        'view' => $viewName,
        'day' => $day,
        'who' => $who,
        'job' => $job,
        'company' => $company,
        'today' => $today,
        'range' => $range,
        'q' => $q,
        'bookings' => flow_bookings_url(['intent' => 'calendar-bookings']),
        'outlook' => flow_bookings_url(['intent' => 'calendar-outlook', 'cal_delta' => '1']),
        'log' => flow_bookings_url(['intent' => 'calendar-log']),
        'search' => flow_bookings_url(['intent' => 'calendar-search']),
        'list' => flow_bookings_url(['intent' => 'calendar-list']),
        'adjacent' => flow_calendar_adjacent_bookings_urls(),
        'cacheKey' => implode('.', [$user !== '' ? $user : 'anon', $company, $monday->format('Y-m-d'), $viewName, $range, $day, $who, $job, $asset] + (flow_calendar_full_week() ? [9 => 'full'] : [])),
        'stateKey' => flow_calendar_state_key(),
    ];
}

/** Sidtitel i kalenderns partial. Flow (kund 1) behåller «FLOW» som förut; andra kunder får märkets titel. */
function flow_calendar_partial_title(): string
{
    $title = 'Kalender · FLOW';
    $flowTenant = function_exists('flow_tenant_id') && flow_tenant_id() === 1;
    if (!function_exists('flow_brand_title') || $flowTenant) {
        return $title;
    }

    return flow_brand_title($title);
}

function flow_calendar_frame(): array
{
    $win = flow_calendar_visible_window();
    $monday = $win['monday'];
    $monthView = (bool) $win['monthView'];
    $dayView = flow_booking_view() === 'day';
    $listView = flow_booking_view() === 'list';
    $listRange = $listView ? flow_calendar_list_range() : '';
    $focusDay = ($win['day'] ?? null) instanceof DateTimeImmutable ? $win['day'] : null;
    $who = flow_booking_who_filter();
    $job = flow_booking_job_filter();
    $company = flow_selected_company();
    $tz = new DateTimeZone(date_default_timezone_get());
    $calNow = $GLOBALS['_FLOW_CAL_NOW'] ?? null;
    $today = $calNow instanceof DateTimeImmutable
        ? $calNow->setTimezone($tz)->setTime(0, 0)
        : flow_clock_now()->setTime(0, 0);
    $weekOffset = (int) $win['weekOffset'];
    $monthDate = $win['monthDate'] instanceof DateTimeImmutable ? $win['monthDate'] : $monday->modify('first day of this month')->setTime(0, 0);
    $monthMondays = is_array($win['monthMondays'] ?? null) && $win['monthMondays'] !== [] ? $win['monthMondays'] : [$monday];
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
    $prevHref = $monthView
        ? flow_bookings_url(['w' => flow_week_offset_for_monday(flow_month_anchor_monday((int) $prevMonth->format('Y'), (int) $prevMonth->format('n')))])
        : flow_bookings_url(['w' => $weekOffset - 1]);
    $nextHref = $monthView
        ? flow_bookings_url(['w' => flow_week_offset_for_monday(flow_month_anchor_monday((int) $nextMonth->format('Y'), (int) $nextMonth->format('n')))])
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
        $prevHref = flow_bookings_url(['view' => 'list', 'range' => 'next']);
        $nextHref = $prevHref;
        $prevAria = 'Från idag';
        $nextAria = $prevAria;
    }
    $monthHref = flow_bookings_url(['view' => 'month', 'w' => $monthView ? 0 : $weekOffset]);
    $weekHref = flow_bookings_url(['view' => '', 'w' => ($monthView || $dayView || $listView) ? $weekOffset : 0]);
    $todayHref = flow_bookings_url(['view' => 'day', 'd' => flow_calendar_weekday_step($today, 0)->format('Y-m-d')]);
    $listHref = flow_calendar_list_period_hrefs($weekOffset, $today)['next'];
    $chipParams = static fn(int $off): array => $dayView ? ['w' => $off, 'view' => ''] : ($listView ? ['w' => $off, 'view' => 'list', 'range' => $listRange] : ['w' => $off]);
    $viewName = $monthView ? 'month' : ($dayView ? 'day' : ($listView ? 'list' : 'week'));
    $rangeFrom = $monthView ? $monthMondays[0] : $monday;
    $frameCols = $monthView || $focusDay instanceof DateTimeImmutable ? 5 : (int) ($GLOBALS['_FLOW_CAL_COLS'] ?? 5);
    $rangeTo = $monthView ? end($monthMondays)->modify('+4 days') : $monday->modify('+' . ($frameCols - 1) . ' days');
    $redDays = flow_calendar_red_days($rangeFrom, $rangeTo);
    $days = [];
    $visible = [];
    if ($focusDay instanceof DateTimeImmutable) {
        $visible[] = $focusDay;
    } else {
        for ($i = 0; $i < $frameCols; $i++) {
            $visible[] = $monday->modify('+' . $i . ' days');
        }
    }
    foreach ($visible as $day) {
        $key = $day->format('Y-m-d');
        $days[] = [
            'date' => $key,
            'head' => flow_sv_weekday($day, true) . ' ' . $day->format('j'),
            'red' => (string) ($redDays[$key] ?? ''),
            'today' => $key === $today->format('Y-m-d'),
            'label' => flow_calendar_sv_date($key, true),
        ];
    }
    $chips = [];
    for ($off = -1; $off <= 8; $off++) {
        $chipMon = flow_week_monday($off);
        $chipFri = $chipMon->modify('+4 days');
        $chipRange = ((int) $chipMon->format('n') === (int) $chipFri->format('n'))
            ? $chipMon->format('j') . '–' . flow_calendar_sv_date($chipFri->format('Y-m-d'))
            : flow_calendar_sv_date($chipMon->format('Y-m-d')) . '–' . flow_calendar_sv_date($chipFri->format('Y-m-d'));
        $chips[] = [
            'nr' => 'v' . $chipMon->format('W'),
            'range' => $chipRange,
            'href' => flow_bookings_url($chipParams($off)),
            'on' => $chipMon->format('Y-m-d') === $monday->format('Y-m-d'),
        ];
    }
    $month = null;
    if ($monthView) {
        $weeks = [];
        $head = [];
        $headMon = $monthMondays[0];
        for ($h = 0; $h < 5; $h++) {
            $head[] = flow_sv_weekday($headMon->modify('+' . $h . ' days'), true);
        }
        foreach ($monthMondays as $weekMonday) {
            $weekDays = [];
            for ($d = 0; $d < 5; $d++) {
                $day = $weekMonday->modify('+' . $d . ' days');
                $key = $day->format('Y-m-d');
                $next = $day->modify('+1 day');
                $weekDays[] = [
                    'date' => $key,
                    'n' => $day->format('j'),
                    'out' => (int) $day->format('n') !== (int) $monthDate->format('n') || (int) $day->format('Y') !== (int) $monthDate->format('Y'),
                    'today' => $key === $today->format('Y-m-d'),
                    'red' => (string) ($redDays[$key] ?? ''),
                    'starts' => $key . 'T00:00',
                    'ends' => $next->format('Y-m-d') . 'T00:00',
                ];
            }
            $weeks[] = [
                'monday' => $weekMonday->format('Y-m-d'),
                'label' => flow_week_row_label($weekMonday),
                'days' => $weekDays,
            ];
        }
        $month = [
            'head' => $head,
            'weeks' => $weeks,
            'legend' => flow_month_legend_html(),
        ];
    }
    return [
        'view' => $viewName,
        'label' => $navLabel,
        'title' => flow_calendar_partial_title(),
        'prev' => ['href' => $prevHref, 'aria' => $prevAria],
        'next' => ['href' => $nextHref, 'aria' => $nextAria],
        'views' => [
            'month' => ['href' => $monthHref, 'on' => $monthView],
            'week' => ['href' => $weekHref, 'on' => $viewName === 'week'],
            'day' => ['href' => $todayHref, 'on' => $dayView],
            'list' => ['href' => $listHref, 'on' => $listView],
        ],
        'todayHref' => match ($viewName) {
            'month' => flow_bookings_url(['view' => 'month', 'w' => 0]),
            'day' => $todayHref,
            'list' => flow_bookings_url(['view' => 'list', 'range' => 'next']),
            default => flow_bookings_url(['view' => '', 'w' => 0]),
        },
        'phoneFrom' => flow_calendar_phone_from($monday, $today),
        'phoneLabel' => flow_calendar_phone_label($monday, flow_calendar_phone_from($monday, $today)),
        'phonePrev' => flow_calendar_phone_nav($monday, $today, $weekOffset, -1),
        'phoneNext' => flow_calendar_phone_nav($monday, $today, $weekOffset, 1),
        'mini' => flow_calendar_mini_for_window($monday, $monthDate, $monthView, $focusDay, $today),
        'filterCount' => flow_calendar_filter_count(),
        'ranges' => [
            'next' => ['href' => $listHref, 'on' => $listRange === 'next'],
        ],
        'pick' => [
            'base' => flow_week_monday(0)->format('Y-m-d'),
            'who' => (string) $who,
            'job' => (string) $job,
            'view' => $monthView ? 'month' : ($dayView ? 'day' : ($listView ? 'list' : '')),
            'range' => $listRange,
        ],
        'chips' => $chips,
        'nowHref' => flow_bookings_url($chipParams(0)),
        'staff' => flow_calendar_people_checks_html(),
        'jobs' => flow_calendar_job_checks_html(),
        'formAction' => flow_bookings_url(),
        'days' => $days,
        'month' => $month,
        'boot' => flow_calendar_boot_from_request(),
    ];
}

/** @param list<array<string,mixed>> $rows */
function flow_calendar_bookings_body(array $rows, DateTimeImmutable $monday, bool $monthView): array
{
    $payload = flow_calendar_wave_payload($rows, [], $monday, $monthView); // sätter kolumnantalet som ramen läser

    return [
        'ok' => true,
        'wave' => 'bookings',
        'key' => flow_calendar_state_key(),
        'frame' => flow_calendar_frame(),
    ] + $payload;
}

/**
 * @param array<string,mixed> $before
 * @param array<string,mixed> $after
 * @return array<string,mixed>
 */
function flow_calendar_wave_delta(array $before, array $after): array
{
    $delta = [];
    foreach (['timed', 'month', 'sols', 'early', 'late'] as $bucket) {
        $left = is_array($before[$bucket] ?? null) ? $before[$bucket] : [];
        $right = is_array($after[$bucket] ?? null) ? $after[$bucket] : [];
        $changed = [];
        foreach (array_unique(array_merge(array_keys($left), array_keys($right))) as $key) {
            $a = is_array($left[$key] ?? null) ? array_values($left[$key]) : [];
            $b = is_array($right[$key] ?? null) ? array_values($right[$key]) : [];
            if ($a !== $b) {
                $changed[(string) $key] = $b;
            }
        }
        if ($changed !== []) {
            $delta[$bucket] = $changed;
        }
    }
    $leftAll = is_array($before['allday'] ?? null) ? array_values($before['allday']) : [];
    $rightAll = is_array($after['allday'] ?? null) ? array_values($after['allday']) : [];
    if ($leftAll !== $rightAll) {
        $delta['allday'] = $rightAll;
    }
    if (($before['allday_rows'] ?? null) !== ($after['allday_rows'] ?? null)) {
        $delta['allday_rows'] = $after['allday_rows'] ?? 1;
    }

    return $delta;
}

/** @param array<string,mixed> $before */
function flow_calendar_payload_merge_delta(array $before, array $delta): array
{
    $out = $before;
    foreach (['timed', 'month', 'sols', 'early', 'late'] as $bucket) {
        if (!isset($delta[$bucket]) || !is_array($delta[$bucket])) {
            continue;
        }
        if (!isset($out[$bucket]) || !is_array($out[$bucket])) {
            $out[$bucket] = [];
        }
        foreach ($delta[$bucket] as $key => $html) {
            $out[$bucket][$key] = $html;
        }
    }
    if (array_key_exists('allday', $delta)) {
        $out['allday'] = $delta['allday'];
    }
    if (array_key_exists('allday_rows', $delta)) {
        $out['allday_rows'] = $delta['allday_rows'];
    }

    return $out;
}

/**
 * Skälet till att Outlook-vågen hoppas över: '' när tenanten är ansluten, annars 'av' (ingen Graph-nyckel) eller 'flagga'.
 */
function flow_calendar_outlook_skip(): string
{
    if (!function_exists('flow_gp_week_refresh_skip')) {
        require_once __DIR__ . '/../graph_person.php';
    }

    return flow_gp_week_refresh_skip();
}

/**
 * Outlook för den vecka vågen visar. Färsk cache lämnas. En gammal eller tom
 * cache hämtas för samma nyckel. En brevlåda har sex sekunder. Flera delar
 * på tre sekunder var, så den första inte tar hela tiden. Önskelistan väljer
 * inte veckan. Misslyckas hämtningen ligger den gamla raden kvar och vågen
 * säger att den är gammal. $want falskt: fönstret skrivs inte i önskelistan.
 *
 * @return array{events: list<array<string, mixed>>, stale: bool, at: int, refresh?: array<string, mixed>}
 */
function flow_calendar_outlook_refresh(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until = null, bool $want = true): array
{
    $empty = ['events' => [], 'stale' => true, 'at' => 0];
    if (!function_exists('flow_gp_week_events_cache_read')) {
        return $empty;
    }
    $company = function_exists('flow_selected_company') ? flow_selected_company() : 'hq';
    $read = flow_gp_week_events_cache_read($monday, $whoFilter, $until, $want);
    // Utan koppling finns inget att hämta. Det är inte «gammalt», så vågen får inte säga det (#651).
    $skip = flow_calendar_outlook_skip();
    if ($skip === 'av' || $skip === 'flagga') {
        $read['stale'] = false;
        $read['partial'] = false;
        $read['failed'] = 0;
        $read['refresh'] = ['count' => 0, 'skipped' => $skip, 'partial' => false, 'failed' => 0, 'people' => 0, 'company' => $company, 'ms' => 0];

        return $read;
    }
    if (!empty($read['partial']) && empty($read['age_stale'])) {
        $read['stale'] = true;
        $read['refresh'] = [
            'count' => 0,
            'skipped' => 'delvis',
            'partial' => true,
            'failed' => (int) ($read['failed'] ?? 0),
            'people' => function_exists('flow_gp_week_targets') ? count(flow_gp_week_targets($company, $whoFilter)) : 0,
            'company' => $company,
            'ms' => 0,
        ];

        return $read;
    }
    if (empty($read['stale']) || !function_exists('flow_gp_week_refresh_window')) {
        $read['partial'] = false;
        $read['failed'] = 0;
        $read['refresh'] = ['count' => 0, 'skipped' => 'färsk', 'partial' => false, 'failed' => 0, 'people' => 0, 'company' => $company, 'ms' => 0];

        return $read;
    }
    $seconds = function_exists('flow_gp_week_refresh_seconds') ? flow_gp_week_refresh_seconds($company, $whoFilter) : 6;
    $started = microtime(true);
    $fetched = flow_gp_week_refresh_window($monday, $whoFilter, $until, microtime(true) + $seconds, $company);
    $again = flow_gp_week_events_cache_read($monday, $whoFilter, $until, $want);
    if (!is_array($again)) {
        $again = $empty;
    }
    $partial = !empty($again['partial']) || !empty($fetched['partial']);
    if ($partial) {
        $again['stale'] = true;
        $again['partial'] = true;
    }
    $again['refresh'] = [
        'count' => (int) ($fetched['count'] ?? 0),
        'skipped' => $partial ? 'delvis' : (string) ($fetched['skipped'] ?? ''),
        'partial' => $partial,
        'failed' => $partial ? (int) ($again['failed'] ?? $fetched['failed'] ?? 0) : (int) ($fetched['failed'] ?? 0),
        'people' => (int) ($fetched['people'] ?? 0),
        'company' => $company,
        'ms' => (int) round((microtime(true) - $started) * 1000),
    ];

    return $again;
}

function flow_calendar_search_limit(): int
{
    return 30;
}

/**
 * @param array<string, mixed> $row
 */
function flow_calendar_search_haystack(array $row): string
{
    $row = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
    $bits = [];
    foreach (['customer_name', 'address', 'email', 'phone', 'notes', 'job_type', 'assignee'] as $key) {
        $bit = trim((string) ($row[$key] ?? ''));
        if ($bit !== '') {
            $bits[] = $bit;
        }
    }
    $job = trim((string) ($row['job_type'] ?? ''));
    if ($job !== '' && isset(flow_job_types()[$job])) {
        $bits[] = (string) flow_job_types()[$job];
        if ($job === 'sol') {
            $bits[] = 'solceller';
        }
        if ($job === 'laddbox') {
            $bits[] = 'laddbox';
        }
    }
    $orderId = (int) ($row['order_id'] ?? 0);
    if ($orderId > 0) {
        $bits[] = (string) $orderId;
    }
    foreach (function_exists('flow_assignees_from_row') ? flow_assignees_from_row($row) : [] as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $bits[] = $name;
        }
    }
    $text = function_exists('flow_norm_fold') ? flow_norm_fold(implode(' ', $bits)) : strtolower(implode(' ', $bits));
    $digits = preg_replace('/\D+/', '', (string) ($row['phone'] ?? '')) ?? '';
    if ($digits !== '') {
        $text .= ' ' . $digits;
        if (str_starts_with($digits, '46') && strlen($digits) > 2) {
            $text .= ' 0' . substr($digits, 2);
        }
    }

    return $text;
}

function flow_calendar_search_needle(string $query): array
{
    $query = trim($query);
    $fold = $query === '' ? '' : (function_exists('flow_norm_fold') ? flow_norm_fold($query) : strtolower($query));
    $digits = preg_replace('/\D+/', '', $query) ?? '';

    return ['fold' => $fold, 'digits' => $digits];
}

/**
 * @param array<string, mixed> $row
 */
function flow_calendar_search_row_match(array $row, string $fold, string $digits): bool
{
    $hay = flow_calendar_search_haystack($row);
    if ($fold !== '' && str_contains($hay, $fold)) {
        return true;
    }

    return $digits !== '' && strlen($digits) >= 3 && str_contains($hay, $digits);
}

function flow_calendar_search_cut(?DateTimeImmutable $now = null): string
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $day = $now instanceof DateTimeImmutable ? $now->setTimezone($tz) : flow_clock_now();

    return $day->setTime(0, 0)->format('Y-m-d H:i:s');
}

/**
 * Kommande från dagens datum stigande (närmast först), sedan passerade senast först.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function flow_calendar_search_sort(array $rows, string $cut): array
{
    usort($rows, static function (array $a, array $b) use ($cut): int {
        $sa = (string) ($a['starts_at'] ?? '');
        $sb = (string) ($b['starts_at'] ?? '');
        $ga = $sa >= $cut ? 0 : 1;
        $gb = $sb >= $cut ? 0 : 1;
        if ($ga !== $gb) {
            return $ga <=> $gb;
        }
        $cmp = $ga === 0 ? strcmp($sa, $sb) : strcmp($sb, $sa);
        if ($cmp !== 0) {
            return $cmp;
        }

        return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
    });

    return $rows;
}

/**
 * Omfång: auto (egna kommande, vid färre än 3 träffar även övriga med etikett), mina (egna kommande),
 * alla (kommande allas), allt (även passerade, etikett «Passerad»). Rader med _search_label bär etiketten.
 *
 * @return list<array<string, mixed>>
 */
function flow_calendar_search_bookings(FlowStore $store, string $query, int $limit = 30, ?DateTimeImmutable $now = null, string $scope = 'auto'): array
{
    $query = trim($query);
    $limit = max(1, min(50, $limit));
    if (function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') < 2 : strlen($query) < 2) {
        return [];
    }
    $needle = flow_calendar_search_needle($query);
    $who = flow_booking_who_filter();
    $job = flow_booking_job_filter();
    $company = flow_selected_company();
    $cut = flow_calendar_search_cut($now);
    $fetch = max($limit * 8, 80);
    // Ingen fallback som läser alla bokningar i PHP: 0 SQL-träffar betyder 0 träffar. Passerade ligger redan i SQL, sorterade efter kommande.
    // shortcut: icke-PDO-butiker (bara tester) får inga träffar här, uppgradera med en begränsad metod när den behövs.
    $rows = [];
    if ($store instanceof FlowPdoStore) {
        $rows = flow_calendar_search_bookings_sql($store, $needle, $company, $fetch, $cut);
    }
    $rows = flow_filter_bookings($rows, null, $job);
    $rows = flow_calendar_search_sort($rows, $cut);
    $mine = [];
    foreach (flow_filter_bookings($rows, $who, null) as $row) {
        $mine[(int) ($row['id'] ?? 0)] = true;
    }
    $future = static fn(array $row): bool => (string) ($row['starts_at'] ?? '') >= $cut;
    $out = [];
    $shown = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if (in_array($scope, ['mina', 'auto'], true)) {
            if (isset($mine[$id]) && $future($row)) {
                $out[] = $row;
                $shown[$id] = true;
            }
        } elseif ($future($row) || $scope === 'allt') {
            $row['_search_label'] = $future($row) ? null : 'Passerad';
            $out[] = $row;
            $shown[$id] = true;
        }
    }
    if ($scope === 'auto' && count($out) < FLOW_SEARCH_WIDEN_BELOW) {
        // Steg 2: samma rader, bredare. Egna passerade och andras kommande/passerade.
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (isset($shown[$id])) {
                continue;
            }
            $row['_search_label'] = $future($row) ? 'Annan användare' : 'Passerad';
            $out[] = $row;
        }
    }
    if (count($out) > $limit) {
        $out = array_slice($out, 0, $limit);
    }

    return array_values($out);
}

function flow_calendar_search_href(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    try {
        $start = new DateTimeImmutable((string) ($row['starts_at'] ?? ''));
    } catch (Exception) {
        return flow_bookings_url(['open' => (string) $id]);
    }
    $weekday = (int) $start->format('N');
    if ($weekday >= 6) {
        return flow_bookings_url([
            'view' => '',
            'w' => flow_week_offset_for_monday(flow_monday_of($start)),
            'open' => (string) $id,
        ]);
    }

    return flow_bookings_url([
        'view' => '',
        'w' => flow_week_offset_for_monday(flow_monday_of($start)),
        'open' => (string) $id,
    ]);
}

function flow_calendar_clock_span(string $startsAt, string $endsAt): string
{
    try {
        $start = new DateTimeImmutable($startsAt);
        $end = new DateTimeImmutable($endsAt);
    } catch (Exception) {
        return '';
    }

    return $start->format('H:i') . ' – ' . $end->format('H:i');
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_calendar_search_hit(array $row): array
{
    $row = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
    $allDay = flow_booking_is_all_day((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''));
    $start = null;
    try {
        $start = new DateTimeImmutable((string) $row['starts_at']);
    } catch (Exception) {
        $start = null;
    }
    $title = trim((string) ($row['customer_name'] ?? ''));
    if ($title === '') {
        $title = flow_job_types_label($row);
    }
    if ($title === '') {
        $title = 'Bokning';
    }
    $job = flow_job_types_label($row);
    $address = flow_booking_address_lead($row['address'] ?? null);

    return [
        'id' => (int) ($row['id'] ?? 0),
        'title' => $title,
        'job' => $job,
        'address' => $address,
        'all_day' => $allDay,
        'time' => $allDay ? 'Heldagshändelse' : flow_calendar_clock_span((string) $row['starts_at'], (string) $row['ends_at']),
        'date' => $start instanceof DateTimeImmutable ? $start->format('Y-m-d') : '',
        'date_label' => $start instanceof DateTimeImmutable ? flow_calendar_sv_date($start->format('Y-m-d'), true) : '',
        'starts_at' => (string) ($row['starts_at'] ?? ''),
        'class' => flow_booking_job_class($row),
        'href' => flow_calendar_search_href($row),
        'label' => $row['_search_label'] ?? null,
    ];
}

/**
 * @return array{from:DateTimeImmutable,to:DateTimeImmutable,limit:int,range:string}
 */
function flow_calendar_list_window(): array
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $today = flow_clock_now()->setTime(0, 0);
    $offset = max(0, min(5000, (int) ($_GET['offset'] ?? 0)));
    // Lista: från nu, eller från dagen i minikalendern. Fönstret växer bara tills sidan är full.
    $day = flow_calendar_list_focus_day($today);
    $now = ($GLOBALS['_FLOW_CAL_NOW'] ?? null) instanceof DateTimeImmutable ? $GLOBALS['_FLOW_CAL_NOW'] : flow_clock_now();
    $from = $day > $today ? $day : $now;

    return [
        'from' => $from,
        'to' => $from->modify('+30 days'),
        'limit' => FLOW_CAL_LIST_PAGE,
        'range' => flow_calendar_list_range(),
        'offset' => $offset,
        'chunk' => (string) ($_GET['chunk'] ?? '') === '1',
    ];
}

/**
 * Kommande rader från $from, stigande. Läser 30, 120 och sist 400 dagar,
 * och slutar så fort $need rader finns efter filtret.
 *
 * @return list<array<string, mixed>>
 */
function flow_calendar_list_next_rows(FlowStore $store, DateTimeImmutable $from, int $need): array
{
    $rows = [];
    foreach ([30, 120, 400] as $days) {
        $loaded = flow_calendar_loaded_bookings($store, $from, $from->modify('+' . $days . ' days'));
        $rows = [];
        foreach ($loaded['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $end = (string) ($row['ends_at'] ?? '');
            if ($end !== '' && strtotime($end) !== false && strtotime($end) <= $from->getTimestamp()) {
                continue;
            }
            $rows[] = $row;
        }
        if (count($rows) >= $need) {
            break;
        }
    }
    usort($rows, static fn(array $a, array $b): int => strcmp((string) ($a['starts_at'] ?? ''), (string) ($b['starts_at'] ?? '')));

    return $rows;
}

/** «Ladda fler» längst ner i Lista. */
function flow_calendar_list_more_html(int $nextOffset): string
{
    return '<p class="cal-list-more"><button type="button" class="chip" data-js="cal-list-more" data-offset="' . $nextOffset . '">Ladda fler</button></p>';
}

/** Listans datumrubrik: «måndag 02 november» (veckodag gemener, dag nollpaddad). */
function flow_calendar_list_heading(DateTimeInterface $dt): string
{
    return flow_sv_weekday($dt) . ' ' . $dt->format('d') . ' ' . flow_sv_month($dt);
}

/** Datumrutans förkortning. Torsdag är TORS, fyra tecken. */
function flow_calendar_list_wd(DateTimeInterface $dt): string
{
    $days = [1 => 'MÅN', 2 => 'TIS', 3 => 'ONS', 4 => 'TORS', 5 => 'FRE', 6 => 'LÖR', 7 => 'SÖN'];

    return $days[(int) $dt->format('N')] ?? '';
}

/**
 * Tidkolumnen: klockslag samma dag, Heldagshändelse för ett dygn 00:00–00:00,
 * annars startdatum - slutdatum när bokningen spänner över mer än ett dygn.
 */
function flow_calendar_list_when(string $startsAt, string $endsAt): string
{
    try {
        $start = new DateTimeImmutable($startsAt);
        $end = new DateTimeImmutable($endsAt);
    } catch (Exception) {
        return '';
    }
    if ($end <= $start) {
        return $start->format('H:i') . ' - ' . $end->format('H:i');
    }
    $startDay = $start->format('Y-m-d');
    $endDay = $end->format('Y-m-d');
    if (flow_booking_is_all_day($startsAt, $endsAt)) {
        $days = (int) $start->setTime(0, 0)->diff($end->setTime(0, 0))->days;
        if ($days <= 1) {
            return 'Heldagshändelse';
        }

        return $startDay . ' - ' . $endDay;
    }
    if ($startDay !== $endDay) {
        return $startDay . ' - ' . $endDay;
    }

    return $start->format('H:i') . ' - ' . $end->format('H:i');
}

/**
 * En rad per bokning, under startdatumet. Flerdagsbokningar upprepas inte.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function flow_calendar_list_groups(array $rows): array
{
    $byDay = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        try {
            $start = new DateTimeImmutable((string) ($row['starts_at'] ?? ''));
        } catch (Exception) {
            continue;
        }
        $key = $start->format('Y-m-d');
        if (!isset($byDay[$key])) {
            $byDay[$key] = [];
        }
        $byDay[$key][] = $row;
    }
    ksort($byDay);
    $groups = [];
    foreach ($byDay as $key => $items) {
        usort($items, static function (array $a, array $b): int {
            $allA = flow_booking_is_all_day((string) ($a['starts_at'] ?? ''), (string) ($a['ends_at'] ?? '')) ? 0 : 1;
            $allB = flow_booking_is_all_day((string) ($b['starts_at'] ?? ''), (string) ($b['ends_at'] ?? '')) ? 0 : 1;
            if ($allA !== $allB) {
                return $allA <=> $allB;
            }

            return strcmp((string) ($a['starts_at'] ?? ''), (string) ($b['starts_at'] ?? ''));
        });
        $dt = new DateTimeImmutable($key);
        $rowsHtml = [];
        foreach ($items as $row) {
            $rowsHtml[] = flow_calendar_list_row_html($row, $dt);
        }
        $groups[] = [
            'date' => $key,
            'heading' => flow_calendar_list_heading($dt),
            'html' => implode('', $rowsHtml),
            'count' => count($items),
        ];
    }

    return $groups;
}

/**
 * @param array<string, mixed> $row
 */
function flow_calendar_list_row_html(array $row, DateTimeImmutable $day): string
{
    $row = function_exists('flow_contacts_sole_paint_booking') ? flow_contacts_sole_paint_booking($row) : $row;
    $allDay = flow_booking_is_all_day((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''));
    $title = trim((string) ($row['customer_name'] ?? ''));
    if ($title === '') {
        $title = flow_job_types_label($row);
    }
    if ($title === '') {
        $title = 'Bokning';
    }
    $time = flow_calendar_list_when((string) ($row['starts_at'] ?? ''), (string) ($row['ends_at'] ?? ''));
    if ($time === '' && $allDay) {
        $time = 'Heldagshändelse';
    }
    $address = flow_booking_address_lead($row['address'] ?? null);
    $class = trim('cal-list-row ' . flow_booking_job_class($row));

    return '<button class="' . e($class) . '" type="button" data-js="edit-booking" data-wave="bookings"' . flow_booking_data_attrs($row) . '>'
        . '<span class="cal-list-datebox" aria-hidden="true"><span class="cal-list-wd">' . e(flow_calendar_list_wd($day)) . '</span><span class="cal-list-dn">' . e($day->format('j')) . '</span></span>'
        . '<span class="cal-list-bar" aria-hidden="true"></span>'
        . '<span class="cal-list-title">' . e($title) . '</span>'
        . '<span class="cal-list-time">' . e($time) . flow_booking_rep_icon($row) . '</span>'
        . ($address !== '' ? '<span class="cal-list-addr">' . e($address) . '</span>' : '')
        . '</button>';
}

/**
 * @return array<string, mixed>
 */
function flow_calendar_list_payload(FlowStore $store): array
{
    $win = flow_calendar_list_window();
    $offset = (int) ($win['offset'] ?? 0);
    $limit = (int) $win['limit'];
    // Sida ett: de 20 första. «Ladda fler» (chunk=1): bara nästa 20 från offset.
    $chunk = !empty($win['chunk']) && $offset > 0;
    $start = $chunk ? $offset : 0;
    $end = $chunk ? $offset + $limit : max($limit, $offset);
    $all = flow_calendar_list_next_rows($store, $win['from'], $end + 1);
    $hasMore = count($all) > $end;
    $rows = array_slice($all, $start, $end - $start);
    flow_calendar_remember_rows($rows);
    flow_calendar_warm_contacts($rows);
    $offset = $end;
    $groups = flow_calendar_list_groups($rows);
    $html = '';
    foreach ($groups as $group) {
        $html .= '<article class="cal-list-day" data-date="' . e((string) $group['date']) . '">'
            . '<h3 class="cal-list-heading">' . e((string) $group['heading']) . '</h3>'
            . (string) $group['html']
            . '</article>';
    }
    if ($html === '' && !$chunk) {
        $html = flow_calendar_list_empty_html();
    }
    if ($hasMore) {
        $html .= flow_calendar_list_more_html($offset);
    }

    return [
        'ok' => true,
        'wave' => 'list',
        'key' => flow_calendar_state_key(),
        'frame' => $chunk ? null : flow_calendar_frame(),
        'html' => $html,
        'count' => count($rows),
        'has_more' => $hasMore,
        'next_offset' => $hasMore ? $offset : 0,
        'chunk' => $chunk,
        'range' => $win['range'],
        'groups' => array_map(static fn(array $g): array => [
            'date' => $g['date'],
            'heading' => $g['heading'],
            'count' => $g['count'],
        ], $groups),
    ];
}
