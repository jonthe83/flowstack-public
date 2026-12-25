<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/ordrar_parts.php';

/**
 * ordrar.restore_from_snapshot, ordrar.restore_undo, ordrar.missing_report, ordrar.delete_audit.
 * Återställer en saknad orderrad från contacts_sole-ögonblicksbilden.
 * Skriver inte över en rad som finns och rör inte ordrar_deleted.
 * Skickar inget: inget mail, inget sms, ingen fortnox och ingen kalenderinbjudan.
 */

function af_ordrar_restore_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/**
 * @return array{ids?:list<int>,error?:string}
 */
function af_ordrar_restore_parse_ids(mixed $raw): array
{
    if (is_string($raw)) {
        $split = preg_split('/\s*,\s*/', trim($raw));
        $raw = is_array($split) ? $split : [];
    }
    if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
        return ['error' => 'ids ska vara en lista.'];
    }
    if (count($raw) > 200) {
        return ['error' => 'Högst 200 id.'];
    }
    $ids = [];
    foreach ($raw as $value) {
        if (is_int($value)) {
            $id = $value;
        } elseif (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1) {
            $id = (int) $value;
        } else {
            return ['error' => 'Ogiltigt id.'];
        }
        if ($id <= 0 || isset($ids[$id])) {
            return ['error' => 'Ogiltigt id.'];
        }
        $ids[$id] = $id;
    }

    return ['ids' => array_values($ids)];
}

/** @return list<array{id:int,at:string,data:array<string,mixed>}> */
function af_ordrar_restore_snapshots(): array
{
    if (!function_exists('flow_contacts_sole_undo_all')) {
        return [];
    }
    $out = [];
    foreach (flow_contacts_sole_undo_all() as $row) {
        if (!is_array($row) || (string) ($row['kind'] ?? '') !== 'snapshot' || (int) ($row['undone'] ?? 0) === 1) {
            continue;
        }
        $data = json_decode((string) ($row['before_json'] ?? ''), true);
        if (!is_array($data)) {
            continue;
        }
        $out[] = [
            'id' => (int) ($row['id'] ?? 0),
            'at' => trim((string) ($row['created_at'] ?? '')),
            'data' => $data,
        ];
    }

    return $out;
}

/** @param array<string, mixed> $data */
function af_ordrar_restore_snapshot_has(array $data, int $id): bool
{
    foreach (is_array($data['ids']['orders'] ?? null) ? $data['ids']['orders'] : [] as $raw) {
        if ((int) $raw === $id) {
            return true;
        }
    }
    $links = is_array($data['links']['orders'] ?? null) ? $data['links']['orders'] : [];
    if (isset($links[(string) $id]) || isset($links[$id])) {
        return true;
    }
    foreach (['orders_rows', 'rows'] as $key) {
        $bag = $data[$key] ?? null;
        if (is_array($bag) && (isset($bag[(string) $id]) || isset($bag[$id]))) {
            return true;
        }
    }

    return false;
}

/**
 * Senaste ögonblicksbilden som fortfarande innehåller id:t.
 *
 * @param list<array{id:int,at:string,data:array<string,mixed>}> $snaps
 * @return array{id:int,at:string,data:array<string,mixed>}|null
 */
function af_ordrar_restore_snapshot_for(array $snaps, int $id): ?array
{
    $best = null;
    foreach ($snaps as $snap) {
        if (!af_ordrar_restore_snapshot_has($snap['data'], $id)) {
            continue;
        }
        if ($best === null || $snap['id'] >= $best['id']) {
            $best = $snap;
        }
    }

    return $best;
}

/** @param array<string, mixed> $data @return array<string, mixed>|null */
function af_ordrar_restore_detail(array $data, int $id): ?array
{
    foreach (['orders_rows', 'rows'] as $key) {
        $bag = $data[$key] ?? null;
        if (!is_array($bag)) {
            continue;
        }
        $row = $bag[(string) $id] ?? $bag[$id] ?? null;
        if (is_array($row)) {
            return $row;
        }
    }

    return null;
}

function af_ordrar_restore_date(string $value): string
{
    $value = trim($value);
    if (preg_match('/\A(\d{4}-\d{2}-\d{2})/', $value, $m) === 1) {
        return $m[1];
    }

    return '';
}

/**
 * @param array<string, mixed> $snap
 * @param array<string, mixed>|null $reminder
 * @return array<string, mixed>
 */
function af_ordrar_restore_build(int $id, array $snap, ?array $reminder): array
{
    $detail = af_ordrar_restore_detail($snap, $id);
    $links = is_array($snap['links']['orders'] ?? null) ? $snap['links']['orders'] : [];
    $contact = is_array($detail) ? trim((string) ($detail['contact_id'] ?? '')) : '';
    if ($contact === '') {
        $contact = trim((string) ($links[(string) $id] ?? $links[$id] ?? ''));
    }
    $kind = is_array($detail) ? trim((string) ($detail['product'] ?? $detail['kind'] ?? '')) : '';
    $vunnenProducts = af_ordrar_sibling('vunnen_products');
    if ($kind === '' && is_array($reminder) && $vunnenProducts !== null) {
        $kind = (string) ($vunnenProducts($reminder)[0] ?? '');
    }
    if ($kind === '' && is_array($reminder)) {
        $kind = trim((string) ($reminder['job_type'] ?? $reminder['kind'] ?? ''));
    }
    if (function_exists('af_purchase_normalize_kind')) {
        $kind = af_purchase_normalize_kind($kind) ?? $kind;
    }
    $created = is_array($detail) ? trim((string) ($detail['created_at'] ?? '')) : '';
    if ($created === '' && is_array($reminder)) {
        $created = trim((string) ($reminder['created_at'] ?? ''));
    }
    $updated = is_array($detail) ? trim((string) ($detail['updated_at'] ?? '')) : '';
    if ($updated === '' && is_array($reminder)) {
        $updated = trim((string) ($reminder['updated_at'] ?? $reminder['completed_at'] ?? ''));
    }
    if ($updated === '') {
        $updated = $created;
    }
    $step = 1;
    if (is_array($detail) && isset($detail['step'])) {
        $step = (int) $detail['step'] >= 2 ? 2 : 1;
    }
    $status = is_array($detail) ? trim((string) ($detail['status'] ?? '')) : '';
    if ($status === '' && is_array($reminder)) {
        $status = trim((string) ($reminder['completed_at'] ?? '')) !== '' ? 'done' : 'open';
    }
    $company = '';
    if (is_array($detail)) {
        $company = trim((string) ($detail['company'] ?? ''));
    }
    if ($company === '' && is_array($reminder)) {
        $company = trim((string) ($reminder['company'] ?? ''));
    }
    if (function_exists('flow_normalize_company')) {
        $company = flow_normalize_company($company) ?? $company;
    }
    $address = '';
    if (is_array($reminder)) {
        $address = trim((string) ($reminder['address'] ?? ''));
    }
    if ($address === '' && is_array($detail)) {
        $address = trim((string) ($detail['address'] ?? ''));
    }
    if (function_exists('flow_contacts_sole_snapshot_address_text')) {
        $address = flow_contacts_sole_snapshot_address_text($address);
    }

    return [
        'reminder_id' => $id,
        'contact_id' => $contact,
        'kind' => $kind,
        'company' => $company,
        'address' => $address,
        'step' => $step,
        'status' => $status,
        'done' => $status === 'done',
        'created_at' => $created,
        'updated_at' => $updated,
        'reminder_created_at' => $created,
    ];
}

/** @return array{result:string,booking_ids:list<int>} */
function af_ordrar_restore_booking_match(PDO $pdo, array $row): array
{
    $contact = trim((string) ($row['contact_id'] ?? ''));
    $date = af_ordrar_restore_date((string) ($row['created_at'] ?? ''));
    if ($contact === '' || $date === '') {
        return ['result' => 'none', 'booking_ids' => []];
    }
    $hasOrderColumn = false;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $hasOrderColumn = flow_booking_repository($pdo)->hasColumn('order_id', $driver);
    } catch (Throwable) {
        $hasOrderColumn = false;
    }
    try {
        $rows = flow_booking_repository($pdo)->forContactSchedule($contact, $hasOrderColumn);
    } catch (Throwable) {
        return ['result' => 'none', 'booking_ids' => []];
    }
    $taken = [];
    if (function_exists('af_purchase_all')) {
        foreach (af_purchase_all() as $order) {
            if (!is_array($order)) {
                continue;
            }
            $bookingId = (int) ($order['booking_id'] ?? 0);
            if ($bookingId > 0) {
                $taken[$bookingId] = true;
            }
        }
    }
    $hits = [];
    foreach (is_array($rows) ? $rows : [] as $booking) {
        if (!is_array($booking)) {
            continue;
        }
        $bookingId = (int) ($booking['id'] ?? 0);
        if ($bookingId <= 0 || isset($taken[$bookingId])) {
            continue;
        }
        if ($hasOrderColumn && (int) ($booking['order_id'] ?? 0) > 0) {
            continue;
        }
        if (af_ordrar_restore_date((string) ($booking['starts_at'] ?? '')) !== $date) {
            continue;
        }
        $hits[$bookingId] = $bookingId;
    }
    $ids = array_values($hits);
    sort($ids);
    if ($ids === []) {
        return ['result' => 'none', 'booking_ids' => []];
    }
    if (count($ids) > 1) {
        return ['result' => 'ambiguous', 'booking_ids' => $ids];
    }

    return ['result' => 'linked', 'booking_ids' => $ids];
}

function af_ordrar_restore_ensure_log(PDO $pdo): void
{
    af_order_repository()->ensureOrderRestoreLog($pdo);
}


function af_restore_log_entity_columns(PDO $pdo): void
{
    af_order_repository()->ensureRestoreLogColumns($pdo);
}


/** @param array<string, mixed> $row */
function af_ordrar_restore_same(array $live, array $row): bool
{
    return (int) ($live['reminder_id'] ?? 0) === (int) ($row['reminder_id'] ?? 0)
        && trim((string) ($live['contact_id'] ?? '')) === trim((string) ($row['contact_id'] ?? ''))
        && trim((string) ($live['kind'] ?? '')) === trim((string) ($row['kind'] ?? ''))
        && trim((string) ($live['created_at'] ?? '')) === trim((string) ($row['created_at'] ?? ''))
        && (int) ($live['step'] ?? 0) === (int) ($row['step'] ?? 0)
        && trim((string) ($live['status'] ?? '')) === trim((string) ($row['status'] ?? ''));
}

function af_ordrar_restore_link_booking(PDO $pdo, int $bookingId, int $orderId): void
{
    if ($bookingId <= 0 || $orderId <= 0) {
        return;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (!flow_booking_repository($pdo)->hasColumn('order_id', $driver)) {
        return;
    }
    flow_booking_repository($pdo)->setOrderIfEmpty($bookingId, $orderId);
}

/**
 * @param array<string, mixed> $value
 * @return array<string, mixed>
 */
function af_ordrar_restore_public(array $value): array
{
    $drop = [
        'name', 'email', 'phone', 'personnummer', 'pnr', 'customer_name', 'customer',
        'note', 'notes', 'body', 'message', 'seller', 'huvudsokande',
    ];
    $walk = static function (mixed $item) use (&$walk, $drop): mixed {
        if (!is_array($item)) {
            return $item;
        }
        $out = [];
        foreach ($item as $key => $child) {
            $name = (string) $key;
            if (in_array($name, $drop, true)) {
                continue;
            }
            if ($name === 'actor' && is_string($child) && str_contains($child, '@')) {
                continue;
            }
            $out[$key] = $walk($child);
        }

        return $out;
    };
    $clean = $walk($value);

    return is_array($clean) ? $clean : [];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_restore_from_snapshot(FlowStore $store, array $input = []): array
{
    $kind = flow_restore_kind($input);
    if ($kind === 'reminder' || $kind === 'thread') {
        return flow_restore_entity($store, $input, $kind);
    }
    $dry = af_ordrar_restore_dry($input);
    $parsed = af_ordrar_restore_parse_ids($input['ids'] ?? null);
    if (isset($parsed['error'])) {
        return ['ok' => false, 'error' => $parsed['error'], 'status' => 422, 'sent' => 0, 'dry' => $dry ? 1 : 0];
    }
    if (!$dry && (string) ($input['confirm'] ?? '') !== 'restore') {
        return ['ok' => false, 'error' => 'confirm:restore krävs.', 'status' => 400, 'sent' => 0, 'dry' => 0];
    }
    $company = '';
    if (array_key_exists('co', $input) && function_exists('flow_normalize_company')) {
        $company = flow_normalize_company($input['co']) ?? '';
        if (trim((string) $input['co']) !== '' && $company === '') {
            return ['ok' => false, 'error' => 'Ogiltigt bolag.', 'status' => 422, 'sent' => 0, 'dry' => $dry ? 1 : 0];
        }
    }
    $snaps = af_ordrar_restore_snapshots();
    $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
    $ordersPdo = function_exists('af_purchase_sql_live') ? af_purchase_sql_live() : null;
    if (!$ordersPdo instanceof PDO) {
        $ordersPdo = $pdo;
    }
    $would = [];
    $skipped = [];
    $bookings = [];
    $plans = [];
    foreach ($parsed['ids'] ?? [] as $id) {
        $id = (int) $id;
        $snap = af_ordrar_restore_snapshot_for($snaps, $id);
        if ($snap === null) {
            $skipped[] = ['id' => $id, 'reason' => 'not_in_snapshot'];
            continue;
        }
        if (function_exists('af_purchase_get') && is_array(af_purchase_get($id))) {
            $skipped[] = ['id' => $id, 'reason' => 'exists'];
            continue;
        }
        $deletedBlocks = af_ordrar_sibling('deleted_blocks');
        if ($deletedBlocks !== null && $deletedBlocks($id)) {
            $skipped[] = ['id' => $id, 'reason' => 'deleted'];
            continue;
        }
        $reminder = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : null;
        $row = af_ordrar_restore_build($id, $snap['data'], is_array($reminder) ? $reminder : null);
        if ($company !== '' && (string) ($row['company'] ?? '') !== $company) {
            $skipped[] = ['id' => $id, 'reason' => 'company'];
            continue;
        }
        $match = $ordersPdo instanceof PDO
            ? af_ordrar_restore_booking_match($ordersPdo, $row)
            : ['result' => 'none', 'booking_ids' => []];
        if ($match['result'] === 'linked') {
            $row['booking_id'] = (int) $match['booking_ids'][0];
        }
        $plans[] = ['row' => $row, 'match' => $match];
        $would[] = [
            'id' => $id,
            'address' => (string) ($row['address'] ?? ''),
            'product' => (string) ($row['kind'] ?? ''),
            'step' => (int) ($row['step'] ?? 1),
            'status' => (string) ($row['status'] ?? ''),
            'dates' => [
                'created_at' => (string) ($row['created_at'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ],
        ];
        $bookings[] = [
            'id' => $id,
            'result' => (string) $match['result'],
            'booking_ids' => $match['booking_ids'],
        ];
    }
    $base = [
        'ok' => true,
        'action' => 'ordrar.restore_from_snapshot',
        'dry' => $dry ? 1 : 0,
        'read_only' => $dry,
        'sent' => 0,
        'mail' => 0,
        'sms' => 0,
        'fortnox' => 0,
        'calendar' => 0,
        'would_restore' => $would,
        'skipped' => $skipped,
        'booking' => $bookings,
        'undo_id' => null,
        'status' => 200,
    ];
    if ($dry || $plans === []) {
        return af_ordrar_restore_public($base);
    }
    if (!$ordersPdo instanceof PDO || !function_exists('flow_sql_purchases_put') || !function_exists('flow_pdo_transaction')) {
        return ['ok' => false, 'error' => 'SQL saknas.', 'status' => 400, 'sent' => 0, 'dry' => 0];
    }
    $undoId = bin2hex(random_bytes(16));
    try {
        af_ordrar_restore_ensure_log($ordersPdo);
        flow_pdo_transaction($ordersPdo, static function (PDO $pdo) use ($plans, $undoId): void {
            $seal = flow_restore_seal_read($pdo);
            af_ordrar_restore_ensure_log($pdo);
            foreach ($plans as $plan) {
                $row = $plan['row'];
                $id = (int) ($row['reminder_id'] ?? 0);
                if (function_exists('af_purchase_get') && is_array(af_purchase_get($id))) {
                    throw new RuntimeException('exists');
                }
                $deletedBlocks = af_ordrar_sibling('deleted_blocks');
                if ($deletedBlocks !== null && $deletedBlocks($id)) {
                    throw new RuntimeException('deleted');
                }
                flow_sql_purchases_put($pdo, $row);
                $bookingId = (int) ($row['booking_id'] ?? 0);
                if ($bookingId > 0) {
                    af_ordrar_restore_link_booking($pdo, $bookingId, $id);
                }
                af_order_repository()->insertRestoreLog(
                    $pdo,
                    $undoId,
                    $id,
                    mb_substr((string) ($row['contact_id'] ?? ''), 0, 64),
                    mb_substr((string) ($row['kind'] ?? ''), 0, 64),
                    (string) ($row['created_at'] ?? ''),
                    (int) ($row['step'] ?? 1),
                    mb_substr((string) ($row['status'] ?? ''), 0, 16),
                    $bookingId,
                    'order',
                    ''
                );
            }
            if (flow_restore_seal_read($pdo) !== $seal) {
                throw new RuntimeException('frozen');
            }
        });
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Återställningen gick inte att spara.', 'status' => 500, 'sent' => 0, 'dry' => 0];
    }
    if (function_exists('af_purchase_cache_forget')) {
        af_purchase_cache_forget();
    }
    $base['dry'] = 0;
    $base['read_only'] = false;
    $base['undo_id'] = $undoId;

    return af_ordrar_restore_public($base);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_restore_from_snapshot_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'sent' => 0];
    }
    $result = af_ordrar_restore_from_snapshot($store, $input);
    $result['status'] = (int) ($result['status'] ?? 200);

    return $result;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_restore_undo(FlowStore $store, array $input = []): array
{
    $undoId = trim((string) ($input['undo_id'] ?? ''));
    if (preg_match('/\A[a-f0-9]{32}\z/', $undoId) !== 1) {
        return ['ok' => false, 'error' => 'undo_id krävs.', 'status' => 422, 'sent' => 0];
    }
    $dry = af_ordrar_restore_dry($input);
    $pdo = function_exists('af_purchase_sql_live') ? af_purchase_sql_live() : null;
    if (!$pdo instanceof PDO && $store instanceof FlowPdoStore) {
        $pdo = $store->pdo();
    }
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas.', 'status' => 400, 'sent' => 0];
    }
    af_ordrar_restore_ensure_log($pdo);
    $rows = af_order_repository()->restoreLogOpen($pdo, $undoId);
    $logs = [];
    foreach ($rows as $row) {
        if (is_array($row)) {
            $logs[] = $row;
        }
    }
    $would = [];
    $wouldExtra = [];
    $kept = [];
    $gone = [];
    foreach ($logs as $log) {
        $entity = (string) ($log['entity'] ?? 'order');
        if ($entity === 'reminder' || $entity === 'thread') {
            [$bucket, $token] = flow_restore_undo_classify($store, $log);
            if ($bucket === 'would') {
                $wouldExtra[] = $token;
            } elseif ($bucket === 'kept') {
                $kept[] = $token;
            } else {
                $gone[] = $token;
            }
            continue;
        }
        $id = (int) ($log['reminder_id'] ?? 0);
        $live = function_exists('af_purchase_get') ? af_purchase_get($id) : null;
        $expect = [
            'reminder_id' => $id,
            'contact_id' => (string) ($log['contact_id'] ?? ''),
            'kind' => (string) ($log['kind'] ?? ''),
            'created_at' => (string) ($log['order_created_at'] ?? ''),
            'step' => (int) ($log['step'] ?? 1),
            'status' => (string) ($log['status'] ?? ''),
        ];
        if (!is_array($live)) {
            $gone[] = $id;
            continue;
        }
        if (!af_ordrar_restore_same($live, $expect)) {
            $kept[] = $id;
            continue;
        }
        $would[] = $id;
    }
    $deleted = [];
    if (!$dry && ($would !== [] || $wouldExtra !== [])) {
        // Tabellen skapas före transaktionen; utan den kan kopian inte sparas och inget raderas.
        $undoPdo = $would !== [] ? af_ordrar_delete_undo_pdo($store) : $pdo;
        if (!$undoPdo instanceof PDO) {
            return ['ok' => false, 'error' => 'Ångringen gick inte att spara.', 'status' => 500, 'sent' => 0];
        }
        try {
            flow_pdo_transaction($pdo, static function (PDO $pdo) use ($would, $wouldExtra, $undoId, $store, &$deleted): void {
                $seal = flow_restore_seal_read($pdo);
                foreach ($wouldExtra as $token) {
                    if (flow_restore_undo_apply($store, $pdo, $undoId, (string) $token)) {
                        $deleted[] = $token;
                    }
                }
                foreach ($would as $id) {
                    $live = function_exists('af_purchase_get') ? af_purchase_get($id) : null;
                    $log = af_order_repository()->restoreLogFresh($pdo, $undoId, $id);
                    if (!is_array($live) || !is_array($log)) {
                        continue;
                    }
                    $expect = [
                        'reminder_id' => $id,
                        'contact_id' => (string) ($log['contact_id'] ?? ''),
                        'kind' => (string) ($log['kind'] ?? ''),
                        'created_at' => (string) ($log['order_created_at'] ?? ''),
                        'step' => (int) ($log['step'] ?? 1),
                        'status' => (string) ($log['status'] ?? ''),
                    ];
                    if (!af_ordrar_restore_same($live, $expect)) {
                        continue;
                    }
                    // Ordern kan ha fått nya uppgifter efter återställningen: spara en kopia för vanlig Ångra.
                    $payload = json_encode(['row' => $live, 'vunnen' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($payload === false) {
                        throw new RuntimeException('Kunde inte spara kopian.');
                    }
                    $actor = af_ordrar_sibling('ordrar_deleted_actor') !== null ? af_ordrar_sibling_call('ordrar_deleted_actor') : '';
                    af_order_repository()->insertDeleteUndo($pdo, function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'), $id, mb_substr($actor, 0, 191), $payload);
                    $GLOBALS['_FLOW_ORDRAR_DELETE_LOCK'] = 1;
                    try {
                        $deleteAudit = af_ordrar_sibling('delete_audit');
                        if ($deleteAudit !== null) {
                            $deleteAudit($id);
                        }
                        af_purchase_delete($id);
                    } finally {
                        unset($GLOBALS['_FLOW_ORDRAR_DELETE_LOCK']);
                    }
                    $bookingId = (int) ($log['booking_id'] ?? 0);
                    if ($bookingId > 0) {
                        try {
                            flow_booking_repository($pdo)->clearOrder($bookingId, $id);
                        } catch (Throwable) {
                        }
                    }
                    af_order_repository()->markRestoreDone($pdo, $undoId, $id);
                    $deleted[] = $id;
                }
                if (flow_restore_seal_read($pdo) !== $seal) {
                    throw new RuntimeException('frozen');
                }
            });
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'Ångringen gick inte att spara.', 'status' => 500, 'sent' => 0];
        }
        if (function_exists('af_purchase_cache_forget')) {
            af_purchase_cache_forget();
        }
    }

    return af_ordrar_restore_public([
        'ok' => true,
        'action' => 'ordrar.restore_undo',
        'dry' => $dry ? 1 : 0,
        'read_only' => $dry,
        'sent' => 0,
        'mail' => 0,
        'sms' => 0,
        'fortnox' => 0,
        'calendar' => 0,
        'undo_id' => $undoId,
        'would_delete' => array_merge($would, $wouldExtra),
        'deleted' => $deleted,
        'kept' => $kept,
        'gone' => $gone,
        'status' => 200,
    ]);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_restore_undo_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'sent' => 0];
    }
    $result = af_ordrar_restore_undo($store, $input);
    $result['status'] = (int) ($result['status'] ?? 200);

    return $result;
}

/** @return array<int, true> */
function af_ordrar_restore_backup_ids(string $since): array
{
    $cut = $since !== '' ? strtotime($since) : false;
    $dirs = function_exists('flow_reminders_backup_dirs') ? flow_reminders_backup_dirs() : [];
    $ids = [];
    foreach ($dirs as $dir) {
        foreach (['purchases.json', 'purchases.bak-*', 'purchases-*.json', 'purchases*.json'] as $pattern) {
            foreach (glob(rtrim($dir, '/') . '/' . $pattern) ?: [] as $file) {
                if (!is_file($file)) {
                    continue;
                }
                if ($cut !== false && (int) filemtime($file) < $cut) {
                    continue;
                }
                $decoded = json_decode((string) file_get_contents($file), true);
                if (!is_array($decoded)) {
                    continue;
                }
                $list = $decoded['purchases'] ?? $decoded['orders'] ?? $decoded;
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $key => $row) {
                    $id = is_array($row) ? (int) ($row['reminder_id'] ?? $row['id'] ?? 0) : 0;
                    if ($id <= 0) {
                        $id = (int) $key;
                    }
                    if ($id > 0) {
                        $ids[$id] = true;
                    }
                }
            }
        }
    }

    return $ids;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_missing_report(FlowStore $store, array $input = []): array
{
    $since = trim((string) ($input['since'] ?? ''));
    $coFilter = flow_restore_company($input['co'] ?? '');
    $live = function_exists('af_purchase_live_ids') ? af_purchase_live_ids() : [];
    $meta = [];
    $noteOrder = static function (int $id, string $reason, string $company = '') use (&$meta): void {
        if ($id <= 0 || $reason === '') {
            return;
        }
        if (!isset($meta[$id])) {
            $meta[$id] = ['reasons' => [], 'company' => ''];
        }
        $meta[$id]['reasons'][$reason] = true;
        if ($meta[$id]['company'] === '' && $company !== '') {
            $meta[$id]['company'] = $company;
        }
    };
    foreach (af_ordrar_restore_snapshots() as $snap) {
        if ($since !== '' && $snap['at'] !== '' && $snap['at'] < $since) {
            continue;
        }
        $data = $snap['data'];
        foreach (is_array($data['ids']['orders'] ?? null) ? $data['ids']['orders'] : [] as $raw) {
            $noteOrder((int) $raw, 'snapshot');
        }
        foreach (['orders_rows', 'rows'] as $key) {
            $bag = $data[$key] ?? null;
            if (!is_array($bag)) {
                continue;
            }
            foreach ($bag as $rawKey => $row) {
                $company = is_array($row) ? flow_restore_company($row['company'] ?? '') : '';
                $noteOrder((int) $rawKey, 'snapshot', $company);
            }
        }
    }
    foreach (af_ordrar_restore_backup_ids($since) as $id => $_own) {
        $noteOrder((int) $id, 'backup');
    }
    foreach (flow_restore_fellogg_hits() as $hit) {
        if (($hit['kind'] ?? '') === 'order') {
            $noteOrder((int) ($hit['id'] ?? 0), 'fellogg', (string) ($hit['company'] ?? ''));
        }
    }
    $deletedDoc = af_ordrar_sibling('deleted_doc');
    $deleted = $deletedDoc !== null ? $deletedDoc() : ['ids' => []];
    $tomb = is_array($deleted['ids'] ?? null) ? $deleted['ids'] : [];
    $missing = [];
    foreach ($meta as $id => $hit) {
        $id = (int) $id;
        if ($id <= 0 || isset($live[$id])) {
            continue;
        }
        $company = (string) ($hit['company'] ?? '');
        if ($company === '') {
            $company = flow_restore_company_from_reminder($store, $id);
        }
        if ($coFilter !== '' && $company !== '' && $company !== $coFilter) {
            continue;
        }
        $entry = $tomb[(string) $id] ?? null;
        $state = null;
        if (is_array($entry)) {
            $state = [
                'at' => trim((string) ($entry['at'] ?? '')),
                'booking_id' => (int) ($entry['booking_id'] ?? 0),
            ];
        }
        $missing[] = [
            'id' => $id,
            'company' => $company,
            'reason' => flow_restore_reason_text(is_array($hit['reasons'] ?? null) ? $hit['reasons'] : []),
            'ordrar_deleted' => $state,
        ];
    }
    usort($missing, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
    $companies = flow_restore_company_report($store, $since, $coFilter);

    return af_ordrar_restore_public([
        'ok' => true,
        'action' => 'ordrar.missing_report',
        'read_only' => true,
        'dry' => 1,
        'sent' => 0,
        'since' => $since,
        'missing' => $missing,
        'count' => count($missing),
        'companies' => $companies,
        'status' => 200,
    ]);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_missing_report_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'sent' => 0];
    }
    $result = af_ordrar_missing_report($store, $input);
    $result['status'] = 200;

    return $result;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_delete_audit_hook(FlowStore $store, array $input = []): array
{
    unset($store);
    $since = trim((string) ($input['since'] ?? ''));
    $rows = [];
    $deleteAuditList = af_ordrar_sibling('delete_audit_list');
    foreach ($deleteAuditList !== null ? $deleteAuditList() : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $at = trim((string) ($row['created_at'] ?? ''));
        if ($since !== '' && $at !== '' && $at < $since) {
            continue;
        }
        $item = [
            'id' => (int) ($row['reminder_id'] ?? 0),
            'created_at' => $at,
        ];
        $actor = trim((string) ($row['actor'] ?? ''));
        if ($actor !== '' && !str_contains($actor, '@')) {
            $item['actor'] = $actor;
        }
        $rows[] = $item;
    }

    return af_ordrar_restore_public([
        'ok' => true,
        'action' => 'ordrar.delete_audit',
        'read_only' => true,
        'dry' => 1,
        'sent' => 0,
        'since' => $since,
        'rows' => $rows,
        'count' => count($rows),
        'status' => 200,
    ]);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_delete_audit_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'sent' => 0];
    }

    return af_ordrar_delete_audit_hook($store, $input);
}

require_once __DIR__ . '/../restore_entities.php';
