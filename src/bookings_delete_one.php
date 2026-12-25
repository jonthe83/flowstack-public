<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * bookings.delete_one. dry är standard.
 *
 * Mjukraderar en bokning (status 'deleted', raden finns kvar men döljs överallt) bara när dry=0 och confirm är exakt delete.
 * Skickas confirm_name måste det stämma med bokningens namn (skiftläge och mellanslag ignoreras).
 * Vägrar om bokningen har en påminnelse (även avslutad), en order
 * (purchases.payload booking_id, eller purchases.reminder_id mot en
 * påminnelse på bokningen), en faktura på den ordern, eller en
 * Outlook-händelse (flow_booking_delete_outlook_block). Ett databasfel
 * i de uppslagen ger 409 och links unknown. Inget tas bort.
 * Koll, ångerrad och radering sker i en transaktion. Ångerraden har
 * hela bokningen och kalenderloggens rader (fil eller SQL, samma
 * läs- och skrivväg som kalendern redan har). Sedan
 * flow_booking_delete_silent. Svaret har inga kunduppgifter.
 *
 * bookings.delete_one_undo ställer tillbaka samma rad (status från ångerraden), tider och loggrader.
 * dry är standard. Skrivning kräver dry=0 och confirm exakt restore.
 * 409 conflict om en annan bokad bokning med samma person överlappar.
 */

final class FlowBookingsDeleteOneHalt extends RuntimeException
{
    /** @param array<string, mixed> $body */
    public function __construct(public array $body)
    {
        parent::__construct('halt');
    }
}

/**
 * @param array<string, mixed> $input
 */
function flow_bookings_delete_one_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    if ((string) ($input['action'] ?? '') === 'bookings.delete_one_undo') {
        return flow_bookings_delete_one_undo($store, $input);
    }

    return flow_bookings_delete_one($store, $input);
}

/** Torr om dry saknas. Bara false, 0, "0" eller "false" skriver. */
function flow_bookings_delete_one_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/**
 * @param array<string, mixed> $input
 */
function flow_bookings_delete_one_id(array $input): int
{
    $raw = $input['id'] ?? null;
    if (is_int($raw) && $raw > 0) {
        return $raw;
    }
    if (is_string($raw) && preg_match('/^[1-9][0-9]*$/', $raw) === 1) {
        return (int) $raw;
    }

    return 0;
}

/**
 * @return array<string, mixed>
 */
function flow_bookings_delete_one_fail(string $error, int $status, bool $dry, int $id): array
{
    $out = [
        'ok' => false,
        'error' => $error,
        'status' => $status,
        'dry' => $dry,
        'deleted' => false,
        'written' => false,
    ];
    if ($id > 0) {
        $out['id'] = $id;
    }

    return $out;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_bookings_delete_one(FlowStore $store, array $input): array
{
    $dry = flow_bookings_delete_one_dry($input);
    $id = flow_bookings_delete_one_id($input);
    if ($id <= 0) {
        return flow_bookings_delete_one_fail('Ett boknings-id.', 400, $dry, 0);
    }
    $pdo = flow_bookings_delete_one_pdo($store);
    if (!$pdo instanceof PDO) {
        return flow_bookings_delete_one_fail('Ingen SQL-databas.', 400, $dry, $id);
    }
    $raw = flow_bookings_delete_one_raw($pdo, $id);
    if ($raw === null) {
        return flow_bookings_delete_one_fail('Bokningen finns inte.', 404, $dry, $id);
    }
    if ($dry) {
        $linked = flow_bookings_delete_one_link_result($pdo, $id, true);
        if ($linked !== null) {
            return $linked;
        }

        return [
            'ok' => true,
            'dry' => true,
            'id' => $id,
            'deleted' => false,
            'written' => false,
            'status' => 200,
        ];
    }
    if (($input['confirm'] ?? null) !== 'delete') {
        return flow_bookings_delete_one_fail('Kräver confirm:delete.', 400, false, $id);
    }
    $name = function_exists('flow_booking_delete_confirm_name')
        ? flow_booking_delete_confirm_name($raw)
        : trim((string) ($raw['customer_name'] ?? ''));
    if ($name === '') {
        return flow_bookings_delete_one_fail('Namnet stämmer inte. Inget ändrat.', 400, false, $id);
    }
    // Valfritt: skickas confirm_name måste det stämma med bokningens namn. Utan det som förr.
    if (array_key_exists('confirm_name', $input)) {
        $given = is_string($input['confirm_name']) ? trim($input['confirm_name']) : '';
        if ($given === '' || mb_strtolower($given, 'UTF-8') !== mb_strtolower($name, 'UTF-8')) {
            return flow_bookings_delete_one_fail('Namnet stämmer inte. Inget ändrat.', 400, false, $id);
        }
    }
    if (!function_exists('flow_booking_delete_silent') || !function_exists('flow_pdo_transaction')) {
        return flow_bookings_delete_one_fail('Bokningen kunde inte tas bort.', 400, false, $id);
    }
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (function_exists('flow_ensure_booking_delete_undo')) {
            flow_ensure_booking_delete_undo($pdo, $driver);
        }
    } catch (Throwable) {
        return flow_bookings_delete_one_fail('Bokningen kunde inte tas bort.', 400, false, $id);
    }
    try {
        $undoId = flow_pdo_transaction($pdo, static function (PDO $tx) use ($store, $id, $name): string {
            flow_booking_repository($tx)->touchUpdatedAt($id);
            $locked = flow_bookings_delete_one_raw($tx, $id);
            if ($locked === null) {
                throw new FlowBookingsDeleteOneHalt(flow_bookings_delete_one_fail('Bokningen finns inte.', 404, false, $id));
            }
            $linked = flow_bookings_delete_one_link_result($tx, $id, false);
            if ($linked !== null) {
                throw new FlowBookingsDeleteOneHalt($linked);
            }
            $entries = flow_bookings_delete_one_calendar_entries($id);
            $undoId = flow_bookings_delete_one_write_undo($tx, $id, $locked, $entries);
            flow_booking_delete_silent($store, $id, $name, false);
            if (flow_bookings_delete_one_raw($tx, $id) !== null) {
                throw new RuntimeException('Bokningen kunde inte tas bort.');
            }

            return $undoId;
        });
    } catch (FlowBookingsDeleteOneHalt $e) {
        return $e->body;
    } catch (Throwable $e) {
        return flow_bookings_delete_one_fail(flow_bookings_delete_one_safe_error($e), 400, false, $id);
    }

    return [
        'ok' => true,
        'dry' => false,
        'id' => $id,
        'deleted' => true,
        'undo_id' => $undoId,
        'written' => true,
        'status' => 200,
    ];
}

function flow_bookings_delete_one_safe_error(Throwable $e): string
{
    $allow = [
        'Bokningen finns inte.',
        'Namnet stämmer inte. Inget ändrat.',
        'Bokningen hör till en order eller påminnelse. Inget ändrat.',
        'Ingen kopia kunde sparas. Inget ändrat.',
        'Loggen kunde inte kopieras.',
    ];
    $message = $e->getMessage();

    return in_array($message, $allow, true) ? $message : 'Bokningen kunde inte tas bort.';
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_bookings_delete_one_undo(FlowStore $store, array $input): array
{
    $dry = flow_bookings_delete_one_dry($input);
    $undoId = trim((string) ($input['undo_id'] ?? ''));
    if (preg_match('/^[a-f0-9]{16}$/', $undoId) !== 1) {
        return [
            'ok' => false,
            'error' => 'Ogiltigt undo_id.',
            'status' => 400,
            'dry' => $dry,
            'written' => false,
            'restored' => false,
        ];
    }
    $pdo = flow_bookings_delete_one_pdo($store);
    if (!$pdo instanceof PDO) {
        return flow_bookings_delete_one_undo_fail('Ingen SQL-databas.', 400, $dry, $undoId);
    }
    $logged = flow_bookings_delete_one_read_undo($pdo, $undoId);
    if ($logged === null) {
        return flow_bookings_delete_one_undo_fail('Okänt undo_id.', 404, $dry, $undoId);
    }
    $undone = $logged['undone_at'] ?? null;
    if ($undone !== null && trim((string) $undone) !== '') {
        return flow_bookings_delete_one_undo_fail('Redan återställd.', 409, $dry, $undoId);
    }
    $snap = json_decode((string) ($logged['booking_json'] ?? ''), true);
    if (!is_array($snap)) {
        return flow_bookings_delete_one_undo_fail('Bokningen kunde inte återställas.', 400, $dry, $undoId);
    }
    $bookingId = (int) ($snap['id'] ?? 0);
    $starts = $snap['starts_at'] ?? null;
    $ends = $snap['ends_at'] ?? null;
    if (
        $bookingId <= 0
        || (int) ($logged['booking_id'] ?? 0) !== $bookingId
        || !is_scalar($starts)
        || !is_scalar($ends)
        || (string) $starts === ''
        || (string) $ends === ''
    ) {
        return flow_bookings_delete_one_undo_fail('Bokningen kunde inte återställas.', 400, $dry, $undoId);
    }
    $starts = (string) $starts;
    $ends = (string) $ends;
    $entries = flow_bookings_delete_one_calendar_saved($logged);
    if (flow_bookings_delete_one_overlaps($store, $snap, $starts, $ends, $bookingId)) {
        return flow_bookings_delete_one_undo_fail('conflict', 409, $dry, $undoId);
    }
    if ($dry) {
        return [
            'ok' => true,
            'dry' => true,
            'undo_id' => $undoId,
            'booking_id' => $bookingId,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'restored' => false,
            'written' => false,
            'status' => 200,
        ];
    }
    if (($input['confirm'] ?? null) !== 'restore') {
        return flow_bookings_delete_one_undo_fail('Kräver confirm:restore.', 400, false, $undoId);
    }
    if (flow_bookings_delete_one_raw($pdo, $bookingId) !== null) {
        return flow_bookings_delete_one_undo_fail('Bokningen finns redan.', 409, false, $undoId);
    }
    try {
        flow_bookings_delete_one_restore($pdo, $store, $undoId, $snap, $bookingId, $starts, $ends, $entries);
    } catch (FlowBookingsDeleteOneHalt $e) {
        return $e->body;
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() === 'Bokningen finns redan.') {
            return flow_bookings_delete_one_undo_fail('Bokningen finns redan.', 409, false, $undoId);
        }

        return flow_bookings_delete_one_undo_fail('Bokningen kunde inte återställas.', 400, false, $undoId);
    } catch (Throwable) {
        if (flow_bookings_delete_one_raw($pdo, $bookingId) !== null) {
            return flow_bookings_delete_one_undo_fail('Bokningen finns redan.', 409, false, $undoId);
        }

        return flow_bookings_delete_one_undo_fail('Bokningen kunde inte återställas.', 400, false, $undoId);
    }
    if (function_exists('flow_booking_cache_forget')) {
        flow_booking_cache_forget($bookingId);
    }

    return [
        'ok' => true,
        'dry' => false,
        'undo_id' => $undoId,
        'booking_id' => $bookingId,
        'starts_at' => $starts,
        'ends_at' => $ends,
        'restored' => true,
        'written' => true,
        'status' => 200,
    ];
}

/**
 * @return array<string, mixed>
 */
function flow_bookings_delete_one_undo_fail(string $error, int $status, bool $dry, string $undoId): array
{
    return [
        'ok' => false,
        'error' => $error,
        'status' => $status,
        'dry' => $dry,
        'undo_id' => $undoId,
        'written' => false,
        'restored' => false,
    ];
}

function flow_bookings_delete_one_pdo(FlowStore $store): ?PDO
{
    if (!method_exists($store, 'pdo')) {
        return null;
    }
    try {
        $pdo = $store->pdo();
    } catch (Throwable) {
        return null;
    }

    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Rå rad, inte den hydrerade. null i customer_id ska förbli null.
 *
 * @return array<string, mixed>|null
 */
function flow_bookings_delete_one_raw(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    try {
        $row = flow_booking_repository($pdo)->raw($id);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/**
 * @param array<string, mixed> $raw
 */
/**
 * @param array<string, mixed> $raw
 * @param list<array<string, mixed>> $entries
 */
function flow_bookings_delete_one_write_undo(PDO $pdo, int $id, array $raw, array $entries): string
{
    if (!function_exists('flow_pdo_tx_busy') || !flow_pdo_tx_busy($pdo)) {
        if (!function_exists('flow_ensure_booking_delete_undo')) {
            throw new RuntimeException('Bokningen kunde inte tas bort.');
        }
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        flow_ensure_booking_delete_undo($pdo, $driver);
    }
    $json = json_encode($raw, JSON_UNESCAPED_UNICODE);
    $logJson = json_encode(array_values($entries), JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || $json === '' || $json === 'null' || !is_string($logJson)) {
        throw new RuntimeException('Bokningen kunde inte tas bort.');
    }
    $undoId = bin2hex(random_bytes(8));
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    flow_booking_repository($pdo)->insertDeleteUndo($undoId, $now, $id, $json, $logJson);

    return $undoId;
}

/**
 * @return array<string, mixed>|null
 */
function flow_bookings_delete_one_read_undo(PDO $pdo, string $undoId): ?array
{
    if (preg_match('/^[a-f0-9]{16}$/', $undoId) !== 1) {
        return null;
    }
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (function_exists('flow_ensure_booking_delete_undo')) {
            flow_ensure_booking_delete_undo($pdo, $driver);
        }
        $row = flow_booking_repository($pdo)->readDeleteUndo($undoId);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/**
 * 409-svar när något är kopplat eller ett uppslag föll. null när det är fritt.
 *
 * @return array<string, mixed>|null
 */
function flow_bookings_delete_one_link_result(PDO $pdo, int $id, bool $dry): ?array
{
    $links = flow_bookings_delete_one_links($pdo, $id);
    if ($links === []) {
        return null;
    }
    $error = 'Bokningen hör till en order, påminnelse eller faktura. Inget ändrat.';
    if ($links === ['unknown']) {
        $error = 'Kopplingarna kunde inte läsas. Inget ändrat.';
    } elseif ($links === ['outlook']) {
        $error = 'Bokningen har en Outlook-händelse. Inget ändrat.';
    }

    return [
        'ok' => false,
        'error' => $error,
        'status' => 409,
        'dry' => $dry,
        'id' => $id,
        'deleted' => false,
        'written' => false,
        'links' => $links,
    ];
}

/**
 * Ett databasfel i något uppslag blir unknown. Delträffar släpps då.
 *
 * @return list<string>
 */
function flow_bookings_delete_one_links(PDO $pdo, int $id): array
{
    try {
        $links = [];
        if (flow_bookings_delete_one_has_reminder($pdo, $id)) {
            $links[] = 'reminder';
        }
        $orders = flow_bookings_delete_one_purchase_rows($pdo, $id);
        if ($orders !== []) {
            $links[] = 'order';
        }
        foreach ($orders as $order) {
            if (flow_bookings_delete_one_has_invoice($order)) {
                $links[] = 'invoice';
                break;
            }
        }
        if (flow_bookings_delete_one_has_outlook($pdo, $id)) {
            $links[] = 'outlook';
        }

        return $links;
    } catch (Throwable) {
        return ['unknown'];
    }
}

function flow_bookings_delete_one_has_reminder(PDO $pdo, int $id): bool
{
    $stmt = ReminderRepository::prepare($pdo, 'r585c90169a');
    $stmt->execute([flow_tenant_param(), $id]);

    return $stmt->fetchColumn() !== false;
}

/**
 * @param array<string, mixed> $row
 */
function flow_bookings_delete_one_has_invoice(array $row): bool
{
    if (!empty($GLOBALS['_FLOW_BDO_INVOICE_THROW'])) {
        throw new RuntimeException('invoice');
    }
    if (function_exists('flow_ordrar_has_invoice')) {
        return flow_ordrar_has_invoice($row);
    }
    $steps = is_array($row['steps'] ?? null) ? $row['steps'] : [];
    if (trim((string) ($steps['faktura_skapad'] ?? '')) !== '') {
        return true;
    }
    foreach (['fortnox_invoice', 'invoice_number', 'invoice', 'fortnox_invoice_number'] as $key) {
        if (trim((string) ($row[$key] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

/**
 * Order = payload/list_json booking_id, eller ett köp vars reminder_id
 * pekar på en påminnelse för bokningen. Faktura läses på samma köp.
 *
 * @return list<array<string, mixed>>
 */
function flow_bookings_delete_one_purchase_rows(PDO $pdo, int $bookingId): array
{
    $found = [];
    $push = static function (array $row) use (&$found): void {
        $decoded = flow_bookings_delete_one_purchase_decode($row);
        $key = (int) ($decoded['reminder_id'] ?? 0);
        $found[$key > 0 ? 'r' . $key : 'x' . count($found)] = $decoded;
    };
    $reminderIds = [];
    $stmt = ReminderRepository::prepare($pdo, 'rf60dd0c97c');
    $stmt->execute([flow_tenant_param(), $bookingId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rid = (int) ($row['id'] ?? 0);
        if ($rid > 0) {
            $reminderIds[$rid] = true;
        }
    }
    $hasList = function_exists('flow_sql_has_column') && flow_sql_has_column($pdo, 'purchases', 'list_json');
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    foreach (flow_order_repository()->rowsByBooking($pdo, $bookingId, $driver === 'mysql', $hasList) as $row) {
        if (is_array($row)) {
            $push($row);
        }
    }
    if ($reminderIds !== []) {
        foreach (flow_order_repository()->rowsByReminderIds($pdo, array_keys($reminderIds), $hasList) as $row) {
            if (is_array($row)) {
                $push($row);
            }
        }
    }

    return array_values($found);
}

/** Sparad Outlook-rad. Blocket är samma som tyst radering, utan Graph-anrop. */
function flow_bookings_delete_one_has_outlook(PDO $pdo, int $id): bool
{
    $stmt = flow_tenant_query($pdo, 'SELECT resource, email, graph_event_id FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ?', [$id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $stored) {
        if (!is_array($stored)) {
            continue;
        }
        $email = trim((string) ($stored['email'] ?? ''));
        $eventId = trim((string) ($stored['graph_event_id'] ?? ''));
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
        if (!function_exists('flow_booking_delete_outlook_block') || flow_booking_delete_outlook_block($link) !== '') {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_bookings_delete_one_purchase_decode(array $row): array
{
    $payload = [];
    if (is_string($row['payload'] ?? null) && $row['payload'] !== '') {
        $decoded = json_decode($row['payload'], true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }
    if (is_string($row['list_json'] ?? null) && $row['list_json'] !== '') {
        $list = json_decode($row['list_json'], true);
        if (is_array($list)) {
            if (!array_key_exists('booking_id', $payload) && array_key_exists('booking_id', $list)) {
                $payload['booking_id'] = $list['booking_id'];
            }
            foreach (['fortnox_invoice', 'invoice_number', 'invoice', 'fortnox_invoice_number', 'steps', 'fortnox_order'] as $key) {
                if (!array_key_exists($key, $payload) && array_key_exists($key, $list)) {
                    $payload[$key] = $list[$key];
                }
            }
        }
    }
    $payload['reminder_id'] = (int) ($row['reminder_id'] ?? ($payload['reminder_id'] ?? 0));

    return $payload;
}

/**
 * @param array<string, mixed> $snap
 * @param list<array<string, mixed>> $entries
 */
function flow_bookings_delete_one_restore(PDO $pdo, FlowStore $store, string $undoId, array $snap, int $bookingId, string $starts, string $ends, array $entries): void
{
    $wanted = [];
    foreach (flow_bookings_delete_one_columns($pdo) as $col) {
        if (!array_key_exists($col, $snap)) {
            continue;
        }
        $value = $snap[$col];
        if (is_array($value) || is_object($value)) {
            continue;
        }
        $wanted[$col] = $value;
    }
    // flow_sql_insert_id tar inte emot id. Samma id och de lagrade tiderna skrivs direkt.
    $wanted['id'] = $bookingId;
    $wanted['starts_at'] = $starts;
    $wanted['ends_at'] = $ends;
    $names = array_keys($wanted);
    $params = array_values($wanted);
    foreach ($names as $name) {
        if (!function_exists('flow_sql_ident_ok') || !flow_sql_ident_ok($name)) {
            throw new RuntimeException('Bokningen kunde inte återställas.');
        }
    }
    if (!function_exists('flow_pdo_transaction')) {
        throw new RuntimeException('Bokningen kunde inte återställas.');
    }
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    flow_pdo_transaction($pdo, static function (PDO $tx) use ($store, $snap, $names, $params, $bookingId, $starts, $ends, $undoId, $now, $entries): void {
        $repo = flow_booking_repository($tx);
        $kept = $repo->rawAny($bookingId);
        if ($kept !== null && ($kept['status'] ?? '') !== 'deleted') {
            throw new InvalidArgumentException('Bokningen finns redan.');
        }
        if (flow_bookings_delete_one_overlaps($store, $snap, $starts, $ends, $bookingId)) {
            throw new FlowBookingsDeleteOneHalt(flow_bookings_delete_one_undo_fail('conflict', 409, false, $undoId));
        }
        if ($kept !== null) {
            // Mjukraderad rad: samma rad ställs tillbaka. INSERT bara för äldre hårda raderingar.
            $at = isset($snap['updated_at']) && is_scalar($snap['updated_at']) && (string) $snap['updated_at'] !== '' ? (string) $snap['updated_at'] : null;
            if ($repo->undelete($bookingId, is_scalar($snap['status'] ?? null) ? (string) $snap['status'] : '', $at) !== 1) {
                throw new RuntimeException('Bokningen kunde inte återställas.');
            }
        } else {
            $repo->insertNamed($names, $params);
        }
        $back = $repo->idTimes($bookingId);
        if (
            !is_array($back)
            || (int) ($back['id'] ?? 0) !== $bookingId
            || (string) ($back['starts_at'] ?? '') !== $starts
            || (string) ($back['ends_at'] ?? '') !== $ends
        ) {
            throw new RuntimeException('Bokningen kunde inte återställas.');
        }
        flow_bookings_delete_one_bump_seq($tx, $bookingId);
        flow_bookings_delete_one_calendar_restore($entries);
        if (flow_booking_repository($tx)->markDeleteUndo($undoId, $now) !== 1) {
            throw new RuntimeException('Bokningen kunde inte återställas.');
        }
    });
}

/**
 * @return list<string>
 */
function flow_bookings_delete_one_columns(PDO $pdo): array
{
    try {
        return flow_booking_repository($pdo)->columnNames();
    } catch (Throwable) {
        return [];
    }
}

function flow_bookings_delete_one_bump_seq(PDO $pdo, int $id): void
{
    flow_booking_repository($pdo)->bumpIdSeq($id);
}

/**
 * Samma överlapp som bokningen redan varnar för. Bara bokade rader räknas.
 *
 * @param array<string, mixed> $snap
 */
function flow_bookings_delete_one_overlaps(FlowStore $store, array $snap, string $starts, string $ends, int $bookingId): bool
{
    if (!function_exists('flow_booking_assignee_overlap') || !function_exists('flow_assignees_from_row')) {
        return false;
    }
    $names = flow_assignees_from_row($snap);
    if ($names === [] || $starts === '' || $ends === '') {
        return false;
    }

    return flow_booking_assignee_overlap($store, $names, $starts, $ends, $bookingId) !== [];
}

/**
 * @return list<array<string, mixed>>
 */
function flow_bookings_delete_one_calendar_entries(int $bookingId): array
{
    if ($bookingId <= 0 || !function_exists('flow_calendar_log_read')) {
        return [];
    }
    $data = flow_calendar_log_read();
    $out = [];
    foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $entry) {
        if (is_array($entry) && (int) ($entry['booking_id'] ?? 0) === $bookingId) {
            $out[] = $entry;
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $logged
 * @return list<array<string, mixed>>
 */
function flow_bookings_delete_one_calendar_saved(array $logged): array
{
    $decoded = json_decode((string) ($logged['calendar_log_json'] ?? ''), true);
    if (!is_array($decoded)) {
        return [];
    }
    $out = [];
    foreach ($decoded as $entry) {
        if (is_array($entry)) {
            $out[] = $entry;
        }
    }

    return $out;
}

/**
 * Skriver tillbaka via kalenderns egen väg: dokumentet (fil, log_docs eller
 * json_docs) och, när SQL-raderna används, log_lines.
 *
 * @param list<array<string, mixed>> $entries
 */
function flow_bookings_delete_one_calendar_restore(array $entries): void
{
    $entries = array_values(array_filter($entries, 'is_array'));
    if ($entries === []) {
        return;
    }
    if (!function_exists('flow_calendar_log_read') || !function_exists('flow_calendar_log_write')) {
        throw new RuntimeException('Bokningen kunde inte återställas.');
    }
    $data = flow_calendar_log_read();
    if (!is_array($data['entries'] ?? null)) {
        $data['entries'] = [];
    }
    $seen = [];
    foreach ($data['entries'] as $entry) {
        if (is_array($entry) && (int) ($entry['id'] ?? 0) > 0) {
            $seen[(int) $entry['id']] = true;
        }
    }
    foreach ($entries as $entry) {
        $eid = (int) ($entry['id'] ?? 0);
        if ($eid > 0 && isset($seen[$eid])) {
            continue;
        }
        $data['entries'][] = $entry;
        if ($eid > 0) {
            $seen[$eid] = true;
        }
    }
    flow_calendar_log_write($data);
    if (function_exists('flow_calendar_log_store_row')) {
        foreach ($entries as $entry) {
            flow_calendar_log_store_row($entry);
        }
    }
    $back = flow_calendar_log_read();
    $have = is_array($back['entries'] ?? null) ? $back['entries'] : [];
    foreach ($entries as $entry) {
        if (!flow_bookings_delete_one_calendar_has($have, $entry)) {
            throw new RuntimeException('Bokningen kunde inte återställas.');
        }
    }
}

/**
 * @param list<array<string, mixed>> $entries
 * @param array<string, mixed> $want
 */
function flow_bookings_delete_one_calendar_has(array $entries, array $want): bool
{
    $id = (int) ($want['id'] ?? 0);
    $bookingId = (int) ($want['booking_id'] ?? 0);
    foreach ($entries as $entry) {
        if (!is_array($entry) || (int) ($entry['booking_id'] ?? 0) !== $bookingId) {
            continue;
        }
        if ($id > 0 && (int) ($entry['id'] ?? 0) === $id) {
            return true;
        }
        if (
            $id <= 0
            && (string) ($entry['type'] ?? '') === (string) ($want['type'] ?? '')
            && (string) ($entry['at'] ?? '') === (string) ($want['at'] ?? '')
        ) {
            return true;
        }
    }

    return false;
}
