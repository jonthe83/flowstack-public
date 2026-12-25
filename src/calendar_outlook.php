<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/calendar/CalendarRepository.php';
require_once __DIR__ . '/calendar/integrations.php';
require_once __DIR__ . '/calendar/domain.php';
require_once __DIR__ . '/calendar/api.php';

/**
 * Outlook-koppling per bokning och resurs.
 * Förrådet kör SQL. Domänen avgör tid, free/busy och resurser.
 * Klienten mot Graph är utbytbar. Kunden blir aldrig deltagare
 * och inget kundmejl skickas härifrån.
 */

function flow_outlook_pdo(): ?PDO
{
    $injected = $GLOBALS['_FLOW_OUTLOOK_PDO'] ?? null;
    if ($injected instanceof PDO) {
        flow_outlook_ensure($injected);

        return $injected;
    }
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    $pdo = $store->pdo();
    flow_outlook_ensure($pdo);

    return $pdo;
}

function flow_outlook_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('outlook_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    $done[$pdo] = true;
    // Tre CREATE per vy höll kalendern. Tick och CLI skapar tabellerna.
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi !== 'cli' && $sapi !== 'phpdbg' && ($method === 'GET' || $method === 'HEAD') && empty($GLOBALS['_FLOW_TICK']) && empty($GLOBALS['_FLOW_SCHEMA_DDL'])) {
        return;
    }
    CalendarRepository::on($pdo)->ensureTables();
    flow_outlook_import_json($pdo);
}

function flow_outlook_import_json(PDO $pdo): void
{
    if (function_exists('flow_log_import_graph_events_file')) {
        try {
            flow_log_import_graph_events_file(false);
        } catch (Throwable $e) {
            error_log('outlook import ' . $e::class);
        }
    }
    // graph-person-events.json är kund 1:s delade fil.
    if (!function_exists('flow_gp_events_path') || (function_exists('flow_tenant_config_tenant') && flow_tenant_config_tenant() !== 1)) {
        return;
    }
    $path = flow_gp_events_path();
    if (!is_file($path)) {
        return;
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return;
    }
    $map = json_decode($raw, true);
    if (!is_array($map)) {
        return;
    }
    $staff = function_exists('flow_gp_staff_emails') ? flow_gp_staff_emails() : [];
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $repo = CalendarRepository::on($pdo);
    foreach ($map as $email => $rows) {
        if (!is_string($email) || !is_array($rows)) {
            continue;
        }
        $norm = function_exists('flow_normalize_person_email') ? (flow_normalize_person_email($email) ?? '') : strtolower($email);
        if ($norm === '' || !isset($staff[$norm])) {
            continue;
        }
        $resource = (string) ($staff[$norm]['name'] ?? '');
        if ($resource === '') {
            continue;
        }
        foreach ($rows as $bookingId => $eventId) {
            $bookingId = (int) $bookingId;
            $eventId = trim((string) $eventId);
            if ($bookingId <= 0 || $eventId === '') {
                continue;
            }
            if ($repo->hasBookingResource($bookingId, $resource)) {
                continue;
            }
            $repo->insertImported($bookingId, $resource, $norm, $eventId, 'busy', $now);
        }
    }
    @unlink($path);
}

/**
 * Bokningar som redan har just detta Graph-id. Kopior på en annan postlåda
 * har ett annat id och träffar inte här.
 *
 * @return list<int>
 */
function flow_outlook_booking_ids_for_graph(string $eventId): array
{
    $eventId = trim($eventId);
    if ($eventId === '') {
        return [];
    }
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        return [];
    }
    $ids = [];
    foreach (CalendarRepository::on($pdo)->bookingIdRowsForGraph($eventId) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['booking_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

function flow_outlook_event_id(int $bookingId, string $email): string
{
    $pdo = flow_outlook_pdo();
    if (!$pdo || $bookingId <= 0) {
        return '';
    }
    $id = CalendarRepository::on($pdo)->graphEventId($bookingId, $email);

    return is_string($id) ? $id : '';
}

function flow_outlook_event_save(int $bookingId, string $resource, string $email, string $eventId, string $showAs): void
{
    if ($bookingId > 0 && function_exists('flow_store') && function_exists('flow_calendar_test_lead')) {
        try {
            $row = flow_store()->getBooking($bookingId);
            if (is_array($row) && flow_calendar_test_lead($row)) {
                if (function_exists('flow_booking_stamp_test')) {
                    flow_booking_stamp_test($row);
                }

                return;
            }
        } catch (Throwable) {
        }
    }
    $pdo = flow_outlook_pdo();
    if (!$pdo || $bookingId <= 0 || $resource === '' || $email === '' || $eventId === '') {
        return;
    }
    $showAs = strtolower(trim($showAs)) !== '' ? strtolower(trim($showAs)) : 'busy';
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    CalendarRepository::on($pdo)->upsertEvent($bookingId, $resource, $email, $eventId, $showAs, $now);
}

function flow_outlook_event_delete(int $bookingId, string $email): void
{
    $pdo = flow_outlook_pdo();
    if (!$pdo || $bookingId <= 0 || $email === '') {
        return;
    }
    CalendarRepository::on($pdo)->deleteByBookingEmail($bookingId, $email);
}

/** @return list<array{booking_id:int,resource:string,email:string,graph_event_id:string,show_as:string}> */
function flow_outlook_events_for_booking(int $bookingId): array
{
    $pdo = flow_outlook_pdo();
    if (!$pdo || $bookingId <= 0) {
        return [];
    }

    return flow_outlook_event_rows(CalendarRepository::on($pdo)->eventsForBooking($bookingId));
}

/** @return array<string, true> */
function flow_outlook_known_event_ids(): array
{
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        return [];
    }
    $out = [];
    foreach (CalendarRepository::on($pdo)->graphEventIdStatement() ?: [] as $row) {
        $id = trim((string) ($row['graph_event_id'] ?? ''));
        if ($id !== '') {
            $out[$id] = true;
        }
    }

    return $out;
}

function flow_outlook_audit(int $bookingId, array $names, bool $dry, bool $changed): void
{
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        throw new RuntimeException('SQL saknas.');
    }
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    CalendarRepository::on($pdo)->insertAudit($now, $bookingId, implode(', ', $names), $dry ? 1 : 0, $changed ? 1 : 0);
}

function flow_outlook_delta_link(string $email): string
{
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        return '';
    }
    $link = CalendarRepository::on($pdo)->deltaLink($email);

    return is_string($link) ? $link : '';
}

function flow_outlook_delta_save(string $email, string $link): void
{
    $pdo = flow_outlook_pdo();
    if (!$pdo || $email === '') {
        return;
    }
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    CalendarRepository::on($pdo)->saveDelta($email, $link, $now);
}

function flow_outlook_show_save(int $bookingId, string $email, string $showAs): void
{
    $pdo = flow_outlook_pdo();
    if (!$pdo) {
        return;
    }
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $show = strtolower(trim($showAs)) !== '' ? strtolower(trim($showAs)) : 'busy';
    CalendarRepository::on($pdo)->updateShow($show, $now, $bookingId, $email);
}
