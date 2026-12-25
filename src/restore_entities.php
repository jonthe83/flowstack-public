<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/datarest/DataRestRepository.php';

/**
 * Saknade påminnelser och inkorgsärenden, och återställning av dem.
 * Samma torrt/confirm/undo som ordrar. Skriver inte över, skickar inget
 * och rör inte frysta ögonblicksbilder.
 */

function flow_restore_kind(array $input): string
{
    $kind = strtolower(trim((string) ($input['type'] ?? $input['kind'] ?? 'order')));

    return match ($kind) {
        'reminder', 'reminders', 'paminnelse' => 'reminder',
        'thread', 'threads', 'arende', 'inkorg' => 'thread',
        default => 'order',
    };
}

function flow_restore_company_from_reminder(FlowStore $store, int $id): string
{
    if ($id <= 0 || !function_exists('flow_get_reminder')) {
        return '';
    }
    $row = flow_get_reminder($store, $id);

    return is_array($row) ? flow_restore_company($row['company'] ?? '') : '';
}

function flow_restore_company(mixed $raw): string
{
    $value = is_string($raw) || is_numeric($raw) ? (string) $raw : '';
    if ($value === '' || !function_exists('flow_normalize_company')) {
        return '';
    }
    $company = flow_normalize_company($value);

    return $company === 'hq' || $company === 'branch' ? $company : '';
}

/** @param array<string, mixed> $reasons */
/** @param array{reasons?:array<string, true>} $hit */
function flow_restore_backup_only(array $hit): bool
{
    $reasons = is_array($hit['reasons'] ?? null) ? $hit['reasons'] : [];

    return $reasons !== [] && array_keys($reasons) === ['backup'];
}

/**
 * Fält som får synas för en påminnelse som bara finns i en backupfil.
 *
 * @param array<string, mixed> $row
 * @return array{status:string,contact_id:string,order_id:?int}
 */
function flow_restore_backup_public(array $row): array
{
    $status = trim((string) ($row['status'] ?? ''));
    if ($status === '' && trim((string) ($row['completed_at'] ?? '')) !== '') {
        $status = 'done';
    }
    if ($status === '' || str_contains($status, '@') || strlen($status) > 16 || preg_match('/\A[A-Za-z0-9_-]+\z/', $status) !== 1) {
        $status = '';
    }
    $contact = trim((string) ($row['contact_id'] ?? ''));
    if ($contact === '' || str_contains($contact, '@') || strlen($contact) > 64 || preg_match('/\A[A-Za-z0-9_.:-]+\z/', $contact) !== 1) {
        $contact = '';
    }
    $order = null;
    $rawOrder = $row['order_id'] ?? null;
    if (is_int($rawOrder) && $rawOrder > 0) {
        $order = $rawOrder;
    } elseif (is_string($rawOrder) && preg_match('/\A[1-9]\d*\z/', $rawOrder) === 1) {
        $order = (int) $rawOrder;
    }

    return [
        'status' => $status,
        'contact_id' => $contact,
        'order_id' => $order,
    ];
}

/** @param array<string, mixed> $reasons */
function flow_restore_reason_text(array $reasons): string
{
    $parts = [];
    foreach (['snapshot', 'backup', 'fellogg'] as $name) {
        if (!empty($reasons[$name])) {
            $parts[] = $name;
        }
    }

    return implode('+', $parts);
}

function flow_restore_thread_key(mixed $raw): string
{
    $id = trim((string) $raw);
    if ($id === '' || strlen($id) > 191 || str_contains($id, '@') || preg_match('/\A[A-Za-z0-9._:-]+\z/', $id) !== 1) {
        return '';
    }

    return $id;
}

/** @return array<string, string> */
function flow_restore_seal_read(PDO $pdo): array
{
    try {
        if (!function_exists('flow_contacts_maint_repo')) {
            require_once __DIR__ . '/contacts_maint/MaintRepository.php';
        }
        $rows = flow_contacts_maint_repo($pdo)->snapshotSealRows();
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[(string) ($row['id'] ?? '')] = (string) ($row['before_json'] ?? '') . '|' . (string) ($row['undone'] ?? '');
    }

    return $out;
}

function flow_reminder_delete_guard(): void
{
    if ((int) ($GLOBALS['_FLOW_REMINDER_DELETE_LOCK'] ?? 0) !== 1) {
        throw new RuntimeException('Påminnelsen kan bara raderas via Radera.');
    }
}

function flow_thread_delete_guard(): void
{
    if ((int) ($GLOBALS['_FLOW_THREAD_DELETE_LOCK'] ?? 0) !== 1) {
        throw new RuntimeException('Ärendet kan bara raderas via Radera.');
    }
}

function flow_record_delete_audit_ensure(PDO $pdo): void
{
    flow_datarest_repo($pdo)->ensureDeleteAudit((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
}

function flow_record_delete_audit(PDO $pdo, string $entity, string $id): void
{
    $id = trim($id);
    if ($id === '' || ($entity !== 'reminder' && $entity !== 'thread')) {
        return;
    }
    flow_record_delete_audit_ensure($pdo);
    $actor = function_exists('flow_auth_user_email') ? trim((string) flow_auth_user_email()) : '';
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    flow_datarest_repo($pdo)->insertDeleteAudit($at, $entity, mb_substr($id, 0, 191), mb_substr($actor, 0, 191));
}

/** @param list<int> $ids */
function flow_reminders_sql_delete(PDO $pdo, array $ids): int
{
    flow_reminder_delete_guard();
    $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids), static fn (int $id): bool => $id > 0)));
    if ($ids === []) {
        return 0;
    }
    foreach ($ids as $id) {
        flow_record_delete_audit($pdo, 'reminder', (string) $id);
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $stmt = flow_datarest_repo($pdo)->run(flow_reminder_sql('rfc3c2bc61a') . $marks . ')', array_merge([flow_tenant_param()], $ids));
    if (function_exists('flow_reminders_count_cache_forget')) {
        flow_reminders_count_cache_forget($pdo);
    }

    return $stmt->rowCount();
}

/**
 * Mjuk radering för systemets egna städningar och ångra: raden ligger kvar dold (deleted_at, deleted_by = 'system').
 * Samma spärr och samma id-logg som flow_reminders_sql_delete.
 *
 * @param list<int> $ids
 */
function flow_reminders_sql_trash(PDO $pdo, array $ids, string $by = 'system'): int
{
    flow_reminder_delete_guard();
    $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids), static fn (int $id): bool => $id > 0)));
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $n = 0;
    foreach ($ids as $id) {
        if (ReminderRepository::trashStamp($pdo, $id)['deleted_at'] !== null) {
            continue;
        }
        flow_record_delete_audit($pdo, 'reminder', (string) $id);
        $n += ReminderRepository::markTrashed($pdo, $id, $at, $by);
    }
    if ($n > 0 && function_exists('flow_reminders_count_cache_forget')) {
        flow_reminders_count_cache_forget($pdo);
    }

    return $n;
}

function flow_thread_sql_delete(PDO $pdo, string $id): void
{
    flow_thread_delete_guard();
    $id = flow_restore_thread_key($id);
    if ($id === '') {
        return;
    }
    flow_record_delete_audit($pdo, 'thread', $id);
    if (!function_exists('flow_inbox_threads')) {
        require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
    }
    flow_inbox_threads($pdo)->deleteById($id);
}

/** @return list<string> */
function flow_restore_private_backup_dirs(): array
{
    $dirs = [];
    if (function_exists('flow_data_dir')) {
        $dirs[] = rtrim(flow_data_dir(), '/') . '/.private/backups';
    }
    if (defined('FLOW_ROOT')) {
        $dirs[] = rtrim((string) FLOW_ROOT, '/') . '/data/.private/backups';
    }
    $out = [];
    foreach ($dirs as $dir) {
        if ($dir !== '' && is_dir($dir)) {
            $out[$dir] = true;
        }
    }

    return array_keys($out);
}

/**
 * @param array<string, array<string, array{reasons:array<string, true>, company:string, row:array<string, mixed>, file?:string, backup_mtime?:int, backup_row?:array<string, mixed>}>> $bag
 */
function flow_restore_bag_add(array &$bag, string $kind, string $id, string $reason, string $company, array $row = [], string $file = '', int $mtime = 0): void
{
    if ($id === '' || $id === '0' || $reason === '') {
        return;
    }
    if (!isset($bag[$kind][$id])) {
        $bag[$kind][$id] = ['reasons' => [], 'company' => '', 'row' => []];
    }
    $bag[$kind][$id]['reasons'][$reason] = true;
    if ($bag[$kind][$id]['company'] === '' && $company !== '') {
        $bag[$kind][$id]['company'] = $company;
    }
    if ($bag[$kind][$id]['row'] === [] && $row !== []) {
        $bag[$kind][$id]['row'] = $row;
    }
    if ($reason !== 'backup' || $file === '') {
        return;
    }
    $name = basename(str_replace('\\', '/', $file));
    if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '@')) {
        return;
    }
    $prev = (int) ($bag[$kind][$id]['backup_mtime'] ?? -1);
    if ($mtime < $prev) {
        return;
    }
    $bag[$kind][$id]['file'] = $name;
    $bag[$kind][$id]['backup_mtime'] = $mtime;
    if ($row !== []) {
        $bag[$kind][$id]['backup_row'] = $row;
    }
}

/** @param array<string, mixed> $row @param array<string, array<string, array{reasons:array<string, true>, company:string, row:array<string, mixed>}>> $bag */
function flow_restore_note_reminder(array $row, array &$bag, string $reason, string $file = '', int $mtime = 0): void
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0) {
        return;
    }
    flow_restore_bag_add($bag, 'reminder', (string) $id, $reason, flow_restore_company($row['company'] ?? ''), $row, $file, $mtime);
}

/** @param array<string, mixed> $doc @param array<string, array<string, array{reasons:array<string, true>, company:string, row:array<string, mixed>}>> $bag */
function flow_restore_note_doc(array $doc, array &$bag, string $reason, string $file = '', int $mtime = 0): void
{
    if (isset($doc['reminder']) && is_array($doc['reminder'])) {
        flow_restore_note_reminder($doc['reminder'], $bag, $reason, $file, $mtime);
    }
    foreach (['reminders'] as $key) {
        if (!isset($doc[$key]) || !is_array($doc[$key])) {
            continue;
        }
        foreach ($doc[$key] as $row) {
            if (is_array($row)) {
                flow_restore_note_reminder($row, $bag, $reason, $file, $mtime);
            }
        }
    }
    foreach (['orders', 'purchases'] as $key) {
        if (!isset($doc[$key]) || !is_array($doc[$key])) {
            continue;
        }
        foreach ($doc[$key] as $index => $row) {
            $id = is_array($row) ? (int) ($row['reminder_id'] ?? $row['id'] ?? 0) : 0;
            if ($id <= 0) {
                $id = (int) $index;
            }
            $company = is_array($row) ? flow_restore_company($row['company'] ?? '') : '';
            flow_restore_bag_add($bag, 'order', (string) $id, $reason, $company, is_array($row) ? $row : [], $file, $mtime);
        }
    }
    if (isset($doc['threads']) && is_array($doc['threads'])) {
        foreach ($doc['threads'] as $index => $row) {
            $id = flow_restore_thread_key(is_array($row) ? ($row['id'] ?? $index) : $index);
            if ($id === '') {
                continue;
            }
            $company = is_array($row) ? flow_restore_company($row['company'] ?? '') : '';
            flow_restore_bag_add($bag, 'thread', $id, $reason, $company, is_array($row) ? $row : [], $file, $mtime);
        }
    }
    $ids = is_array($doc['ids'] ?? null) ? $doc['ids'] : [];
    foreach (['reminders' => 'reminder', 'orders' => 'order', 'threads' => 'thread'] as $key => $kind) {
        foreach (is_array($ids[$key] ?? null) ? $ids[$key] : [] as $raw) {
            $id = $kind === 'thread' ? flow_restore_thread_key($raw) : (string) (int) $raw;
            if ($id === '' || $id === '0') {
                continue;
            }
            flow_restore_bag_add($bag, $kind, $id, $reason, '', [], $file, $mtime);
        }
    }
    foreach (['reminders_rows' => 'reminder', 'orders_rows' => 'order', 'threads_rows' => 'thread', 'rows' => 'order'] as $key => $kind) {
        $rows = $doc[$key] ?? null;
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $index => $row) {
            $id = $kind === 'thread' ? flow_restore_thread_key(is_array($row) ? ($row['id'] ?? $index) : $index) : (string) (int) $index;
            if ($id === '' || $id === '0') {
                continue;
            }
            $company = is_array($row) ? flow_restore_company($row['company'] ?? '') : '';
            flow_restore_bag_add($bag, $kind, $id, $reason, $company, is_array($row) ? $row : [], $file, $mtime);
        }
    }
}

/**
 * @return array<string, array<string, array{reasons:array<string, true>, company:string, row:array<string, mixed>}>>
 */
function flow_restore_collect(string $since): array
{
    $bag = ['order' => [], 'reminder' => [], 'thread' => []];
    if (function_exists('flow_ordrar_restore_snapshots')) {
        foreach (flow_ordrar_restore_snapshots() as $snap) {
            if ($since !== '' && (string) ($snap['at'] ?? '') !== '' && (string) $snap['at'] < $since) {
                continue;
            }
            $data = is_array($snap['data'] ?? null) ? $snap['data'] : [];
            flow_restore_note_doc($data, $bag, 'snapshot');
        }
    }
    $cut = $since !== '' ? strtotime($since) : false;
    foreach (flow_restore_private_backup_dirs() as $dir) {
        foreach (glob(rtrim($dir, '/') . '/*.json') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            if ($cut !== false && (int) filemtime($file) < $cut) {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                flow_restore_note_doc($decoded, $bag, 'backup', basename($file), (int) filemtime($file));
            }
        }
    }
    foreach (flow_restore_fellogg_hits() as $hit) {
        $kind = (string) ($hit['kind'] ?? '');
        if (!isset($bag[$kind])) {
            continue;
        }
        flow_restore_bag_add($bag, $kind, (string) ($hit['id'] ?? ''), 'fellogg', (string) ($hit['company'] ?? ''));
    }

    return $bag;
}

/** @return list<array{kind:string,id:string,company:string}> */
function flow_restore_fellogg_hits(): array
{
    $floor = date('Y-m-d H:i:s', time() - 7 * 86400);
    $paths = [];
    if (function_exists('flow_app_errors_path')) {
        $paths[] = flow_app_errors_path();
    }
    if (function_exists('flow_data_dir')) {
        $paths[] = rtrim(flow_data_dir(), '/') . '/.private/app-errors.jsonl';
        $paths[] = rtrim(flow_data_dir(), '/') . '/app-errors.jsonl';
    }
    $out = [];
    foreach (array_unique($paths) as $path) {
        if (!is_file($path)) {
            continue;
        }
        $lines = preg_split("/\n/", (string) file_get_contents($path)) ?: [];
        foreach ($lines as $line) {
            $row = json_decode(trim((string) $line), true);
            if (!is_array($row)) {
                continue;
            }
            $at = trim((string) ($row['time'] ?? ''));
            if ($at === '' && isset($row['last_seen']) && is_numeric($row['last_seen'])) {
                $at = date('Y-m-d H:i:s', (int) $row['last_seen']);
            }
            if ($at === '' || $at < $floor) {
                continue;
            }
            $company = flow_restore_company($row['company'] ?? '');
            $action = (string) ($row['action'] ?? '');
            $entity = strtolower(trim((string) ($row['entity'] ?? $row['type'] ?? '')));
            if (isset($row['reminder_id']) && (int) $row['reminder_id'] > 0 && !str_starts_with($action, 'ordrar.')) {
                $out[] = ['kind' => 'reminder', 'id' => (string) (int) $row['reminder_id'], 'company' => $company];
            }
            if ((isset($row['order_id']) && (int) $row['order_id'] > 0) || (str_starts_with($action, 'ordrar.') && (int) ($row['id'] ?? 0) > 0)) {
                $id = (int) ($row['order_id'] ?? $row['id'] ?? 0);
                if ($id > 0) {
                    $out[] = ['kind' => 'order', 'id' => (string) $id, 'company' => $company];
                }
            }
            $thread = flow_restore_thread_key($row['thread_id'] ?? $row['thread'] ?? '');
            if ($thread === '' && ($entity === 'thread' || str_starts_with($action, 'inbox.') || str_starts_with($action, 'inkorg.'))) {
                $thread = flow_restore_thread_key($row['id'] ?? '');
            }
            if ($thread !== '') {
                $out[] = ['kind' => 'thread', 'id' => $thread, 'company' => $company];
            }
            if ($entity === 'reminder' && (int) ($row['id'] ?? 0) > 0) {
                $out[] = ['kind' => 'reminder', 'id' => (string) (int) $row['id'], 'company' => $company];
            }
        }
    }

    return $out;
}

/** @return array<int, true> */
function flow_restore_live_reminders(FlowStore $store): array
{
    $out = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
            $out[(int) $row['id']] = true;
        }
    }

    return $out;
}

/** @return array<string, true> */
function flow_restore_live_threads(PDO $pdo): array
{
    $out = [];
    if (function_exists('flow_inkorg_threads_meta')) {
        try {
            foreach (flow_inkorg_threads_meta() as $id => $_row) {
                $key = flow_restore_thread_key($id);
                if ($key !== '') {
                    $out[$key] = true;
                }
            }
        } catch (Throwable) {
        }
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        foreach (flow_inbox_threads($pdo)->allThreadIds() as $threadId) {
            $key = flow_restore_thread_key($threadId);
            if ($key !== '') {
                $out[$key] = true;
            }
        }
    } catch (Throwable) {
    }

    return $out;
}

/**
 * @return array<string, array{orders:list<array<string, mixed>>,reminders:list<array<string, mixed>>,threads:list<array<string, mixed>>}>
 */
function flow_restore_company_report(FlowStore $store, string $since, string $coFilter): array
{
    $out = [
        'hq' => ['orders' => [], 'reminders' => [], 'threads' => []],
        'branch' => ['orders' => [], 'reminders' => [], 'threads' => []],
    ];
    $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
    $liveOrders = function_exists('flow_purchase_live_ids') ? flow_purchase_live_ids() : [];
    $liveReminders = flow_restore_live_reminders($store);
    $liveThreads = $pdo instanceof PDO ? flow_restore_live_threads($pdo) : [];
    $bag = flow_restore_collect($since);
    $push = static function (string $company, string $slot, array $item) use (&$out, $coFilter): void {
        if ($company !== 'hq' && $company !== 'branch') {
            return;
        }
        if ($coFilter !== '' && $company !== $coFilter) {
            return;
        }
        $out[$company][$slot][] = $item;
    };
    foreach ($bag['order'] as $id => $hit) {
        $id = (int) $id;
        if ($id <= 0 || isset($liveOrders[$id])) {
            continue;
        }
        $company = (string) $hit['company'];
        if ($company === '') {
            $company = flow_restore_company_from_reminder($store, $id);
        }
        $push($company, 'orders', [
            'id' => $id,
            'reason' => flow_restore_reason_text($hit['reasons']),
        ]);
    }
    foreach ($bag['reminder'] as $id => $hit) {
        $id = (int) $id;
        if ($id <= 0 || isset($liveReminders[$id])) {
            continue;
        }
        $item = [
            'id' => $id,
            'reason' => flow_restore_reason_text($hit['reasons']),
        ];
        if (flow_restore_backup_only($hit)) {
            $source = flow_restore_backup_public(is_array($hit['backup_row'] ?? null) ? $hit['backup_row'] : (is_array($hit['row'] ?? null) ? $hit['row'] : []));
            $item['file'] = (string) ($hit['file'] ?? '');
            $item['status'] = $source['status'];
            $item['contact_id'] = $source['contact_id'];
            $item['order_id'] = $source['order_id'];
        }
        $push((string) $hit['company'], 'reminders', $item);
    }
    foreach ($bag['thread'] as $id => $hit) {
        $id = (string) $id;
        if ($id === '' || isset($liveThreads[$id])) {
            continue;
        }
        $push((string) $hit['company'], 'threads', [
            'id' => $id,
            'reason' => flow_restore_reason_text($hit['reasons']),
        ]);
    }
    foreach ($out as $company => $slots) {
        foreach (['orders', 'reminders'] as $slot) {
            usort($out[$company][$slot], static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
        }
        usort($out[$company]['threads'], static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
    }

    return $out;
}

/** @return array{ids?:list<string>,error?:string} */
function flow_restore_parse_thread_ids(mixed $raw): array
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
        $id = flow_restore_thread_key($value);
        if ($id === '' || isset($ids[$id])) {
            return ['error' => 'Ogiltigt id.'];
        }
        $ids[$id] = $id;
    }

    return ['ids' => array_values($ids)];
}

function flow_restore_entity_pdo(FlowStore $store): ?PDO
{
    $pdo = function_exists('flow_purchase_sql_live') ? flow_purchase_sql_live() : null;
    if (!$pdo instanceof PDO && $store instanceof FlowPdoStore) {
        $pdo = $store->pdo();
    }

    return $pdo instanceof PDO ? $pdo : null;
}

/** @param array<string, mixed> $log @return array{0:string,1:int|string} */
function flow_restore_undo_classify(FlowStore $store, array $log): array
{
    $entity = (string) ($log['entity'] ?? '');
    if ($entity === 'reminder') {
        $id = (int) ($log['reminder_id'] ?? 0);
        $live = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : null;
        if (!is_array($live)) {
            return ['gone', $id];
        }
        $same = trim((string) ($live['contact_id'] ?? '')) === trim((string) ($log['contact_id'] ?? ''))
            && trim((string) ($live['created_at'] ?? '')) === trim((string) ($log['order_created_at'] ?? ''));

        return [$same ? 'would' : 'kept', $id];
    }
    $key = (string) ($log['entity_key'] ?? '');
    $live = flow_restore_thread_get(flow_restore_entity_pdo($store), $key);
    if (!is_array($live)) {
        return ['gone', $key];
    }
    $same = trim((string) ($live['status'] ?? '')) === trim((string) ($log['status'] ?? ''))
        && trim((string) ($live['contact_id'] ?? '')) === trim((string) ($log['contact_id'] ?? ''))
        && trim((string) ($live['created_at'] ?? '')) === trim((string) ($log['order_created_at'] ?? ''));

    return [$same ? 'would' : 'kept', $key];
}

function flow_restore_undo_apply(FlowStore $store, PDO $pdo, string $undoId, string $token): bool
{
    $rows = flow_order_repository()->restoreLogByUndo($pdo, $undoId);
    foreach ($rows as $log) {
        if (!is_array($log)) {
            continue;
        }
        $entity = (string) ($log['entity'] ?? '');
        $id = $entity === 'thread' ? (string) ($log['entity_key'] ?? '') : (string) (int) ($log['reminder_id'] ?? 0);
        if ($id !== $token) {
            continue;
        }
        [$bucket] = flow_restore_undo_classify($store, $log);
        if ($bucket !== 'would') {
            return false;
        }
        if ($entity === 'reminder') {
            $GLOBALS['_FLOW_REMINDER_DELETE_LOCK'] = 1;
            try {
                flow_reminders_sql_trash($pdo, [(int) $id]);
            } finally {
                unset($GLOBALS['_FLOW_REMINDER_DELETE_LOCK']);
            }
            flow_order_repository()->markRestoreEntity($pdo, $undoId, (int) $id, 'reminder');

            return true;
        }
        $GLOBALS['_FLOW_THREAD_DELETE_LOCK'] = 1;
        try {
            flow_thread_sql_delete($pdo, $id);
        } finally {
            unset($GLOBALS['_FLOW_THREAD_DELETE_LOCK']);
        }
        flow_order_repository()->markRestoreEntityKey($pdo, $undoId, (string) $id, 'thread');

        return true;
    }

    return false;
}

/** @return array<string, mixed>|null */
function flow_restore_thread_get(?PDO $pdo, string $id): ?array
{
    $id = flow_restore_thread_key($id);
    if ($id === '' || !$pdo instanceof PDO) {
        return null;
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        $row = flow_inbox_threads($pdo)->threadStatusRow($id);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $decoded = json_decode((string) ($row['row_json'] ?? ''), true);
    $out = is_array($decoded) ? $decoded : [];
    $out['status'] = (string) ($out['status'] ?? $row['status'] ?? '');

    return $out;
}

function flow_restore_threads_table(PDO $pdo): void
{
    flow_datarest_repo($pdo)->ensureInkorgThreads((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_restore_entity(FlowStore $store, array $input, string $kind): array
{
    $dry = function_exists('flow_ordrar_restore_dry') ? flow_ordrar_restore_dry($input) : true;
    $parsed = $kind === 'thread'
        ? flow_restore_parse_thread_ids($input['ids'] ?? null)
        : (function_exists('flow_ordrar_restore_parse_ids') ? flow_ordrar_restore_parse_ids($input['ids'] ?? null) : ['error' => 'ids saknas.']);
    if (isset($parsed['error'])) {
        return ['ok' => false, 'error' => $parsed['error'], 'status' => 422, 'sent' => 0, 'dry' => $dry ? 1 : 0];
    }
    if (!$dry && (string) ($input['confirm'] ?? '') !== 'restore') {
        return ['ok' => false, 'error' => 'confirm:restore krävs.', 'status' => 400, 'sent' => 0, 'dry' => 0];
    }
    $company = array_key_exists('co', $input) ? flow_restore_company($input['co']) : '';
    $since = '';
    $bag = flow_restore_collect($since);
    $slice = $bag[$kind] ?? [];
    $pdo = flow_restore_entity_pdo($store);
    $liveReminders = flow_restore_live_reminders($store);
    $liveThreads = $pdo instanceof PDO ? flow_restore_live_threads($pdo) : [];
    $would = [];
    $skipped = [];
    $plans = [];
    foreach ($parsed['ids'] ?? [] as $rawId) {
        $id = $kind === 'thread' ? (string) $rawId : (string) (int) $rawId;
        $hit = $slice[$id] ?? null;
        $backupRow = is_array($hit) && is_array($hit['backup_row'] ?? null) ? $hit['backup_row'] : [];
        $fromBackup = $kind === 'reminder' && is_array($hit) && $backupRow !== [] && !empty($hit['reasons']['backup']);
        if (!is_array($hit) || (empty($hit['reasons']['snapshot']) && !$fromBackup)) {
            $skipped[] = ['id' => $kind === 'thread' ? $id : (int) $id, 'reason' => 'not_in_snapshot'];
            continue;
        }
        if (empty($hit['reasons']['snapshot'])) {
            $hit['row'] = $backupRow;
            if ((string) ($hit['company'] ?? '') === '') {
                $hit['company'] = flow_restore_company($backupRow['company'] ?? '');
            }
        }
        $rowCompany = (string) ($hit['company'] ?? '');
        if ($company !== '' && $rowCompany !== '' && $rowCompany !== $company) {
            $skipped[] = ['id' => $kind === 'thread' ? $id : (int) $id, 'reason' => 'company'];
            continue;
        }
        $exists = $kind === 'thread' ? isset($liveThreads[$id]) : isset($liveReminders[(int) $id]);
        if ($exists) {
            $skipped[] = ['id' => $kind === 'thread' ? $id : (int) $id, 'reason' => 'exists'];
            continue;
        }
        $built = $kind === 'thread'
            ? flow_restore_thread_plan($id, $hit)
            : flow_restore_reminder_plan($pdo, (int) $id, $hit);
        if ($built === null) {
            $skipped[] = ['id' => $kind === 'thread' ? $id : (int) $id, 'reason' => 'not_in_snapshot'];
            continue;
        }
        $plans[] = $built;
        $would[] = [
            'id' => $kind === 'thread' ? $id : (int) $id,
            'address' => (string) ($built['address'] ?? ''),
            'status' => (string) ($built['status'] ?? ''),
            'dates' => [
                'created_at' => (string) ($built['created_at'] ?? ''),
                'updated_at' => (string) ($built['updated_at'] ?? ''),
            ],
        ];
    }
    $base = [
        'ok' => true,
        'action' => 'ordrar.restore_from_snapshot',
        'type' => $kind,
        'dry' => $dry ? 1 : 0,
        'read_only' => $dry,
        'sent' => 0,
        'mail' => 0,
        'sms' => 0,
        'fortnox' => 0,
        'calendar' => 0,
        'would_restore' => $would,
        'skipped' => $skipped,
        'undo_id' => null,
        'status' => 200,
    ];
    if ($dry || $plans === []) {
        return function_exists('flow_ordrar_restore_public') ? flow_ordrar_restore_public($base) : $base;
    }
    if (!$pdo instanceof PDO || !function_exists('flow_pdo_transaction')) {
        return ['ok' => false, 'error' => 'SQL saknas.', 'status' => 400, 'sent' => 0, 'dry' => 0];
    }
    $undoId = bin2hex(random_bytes(16));
    try {
        if (function_exists('flow_ordrar_restore_ensure_log')) {
            flow_ordrar_restore_ensure_log($pdo);
        }
        if ($kind === 'thread') {
            flow_restore_threads_table($pdo);
        }
        if ($kind === 'reminder') {
            if (!function_exists('flow_reminders_restore_ensure')) {
                require_once __DIR__ . '/reminders_restore.php';
            }
            flow_reminders_restore_ensure($pdo);
        }
        flow_pdo_transaction($pdo, static function (PDO $pdo) use ($plans, $undoId, $kind): void {
            $seal = flow_restore_seal_read($pdo);
            foreach ($plans as $plan) {
                if ($kind === 'reminder') {
                    flow_restore_reminder_insert($pdo, $plan);
                } else {
                    flow_restore_thread_insert($pdo, $plan);
                }
                flow_order_repository()->insertRestoreLogShort(
                    $pdo,
                    $undoId,
                    (int) ($plan['reminder_id'] ?? $plan['id'] ?? 0),
                    mb_substr((string) ($plan['contact_id'] ?? ''), 0, 64),
                    '',
                    (string) ($plan['created_at'] ?? ''),
                    0,
                    mb_substr((string) ($plan['status'] ?? ''), 0, 16),
                    $kind,
                    $kind === 'thread' ? (string) ($plan['id'] ?? '') : ''
                );
            }
            if (flow_restore_seal_read($pdo) !== $seal) {
                throw new RuntimeException('frozen');
            }
        });
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Återställningen gick inte att spara.', 'status' => 500, 'sent' => 0, 'dry' => 0];
    }
    $base['dry'] = 0;
    $base['read_only'] = false;
    $base['undo_id'] = $undoId;

    return function_exists('flow_ordrar_restore_public') ? flow_ordrar_restore_public($base) : $base;
}

/**
 * @param array{reasons:array<string, true>, company:string, row:array<string, mixed>} $hit
 * @return array<string, mixed>|null
 */
function flow_restore_reminder_plan(?PDO $pdo, int $id, array $hit): ?array
{
    if (!$pdo instanceof PDO || $id <= 0) {
        return null;
    }
    $row = is_array($hit['row'] ?? null) ? $hit['row'] : [];
    $row['id'] = $id;
    if (!function_exists('flow_reminders_restore_from_backup_row')) {
        require_once __DIR__ . '/reminders_restore.php';
    }
    $fields = flow_reminders_restore_from_backup_row($pdo, $row, '');
    $fields['id'] = $id;
    $contact = trim((string) ($row['contact_id'] ?? ''));
    if ($contact !== '') {
        $fields['contact_id'] = $contact;
    }
    $company = flow_restore_company($row['company'] ?? ($hit['company'] ?? ''));
    if ($company !== '') {
        $fields['company'] = $company;
    }
    foreach (['customer_name', 'email', 'phone', 'note', 'personnummer', 'pnr'] as $drop) {
        if (array_key_exists($drop, $fields)) {
            $fields[$drop] = null;
        }
    }
    $address = function_exists('flow_contacts_sole_snapshot_address_text')
        ? flow_contacts_sole_snapshot_address_text((string) ($row['address'] ?? $row['title'] ?? ''))
        : trim((string) ($row['address'] ?? ''));
    if ($address !== '') {
        $fields['address'] = $address;
        $fields['title'] = $address;
    }
    $status = (string) ($row['status'] ?? '');
    if ($status === 'done' && empty($fields['completed_at'])) {
        $fields['completed_at'] = (string) ($fields['updated_at'] ?? $fields['created_at'] ?? '');
    }
    $fields['status'] = $fields['completed_at'] ? 'done' : ($status !== '' ? $status : 'open');

    return $fields;
}

/** @param array<string, mixed> $fields */
function flow_restore_reminder_insert(PDO $pdo, array $fields): void
{
    $id = (int) ($fields['id'] ?? 0);
    $stmt = ReminderRepository::prepare($pdo, 'rf53fdb288e');
    $stmt->execute([flow_tenant_param(), $id]);
    if ((int) $stmt->fetchColumn() === $id) {
        throw new RuntimeException('exists');
    }
    if (!function_exists('flow_reminders_restore_insert')) {
        require_once __DIR__ . '/reminders_restore.php';
    }
    flow_reminders_restore_ensure($pdo);
    $address = (string) ($fields['address'] ?? '');
    unset($fields['status']);
    flow_reminders_restore_insert($pdo, $fields);
    $fields['address'] = $address;
}

/**
 * @param array{reasons:array<string, true>, company:string, row:array<string, mixed>} $hit
 * @return array<string, mixed>
 */
function flow_restore_thread_plan(string $id, array $hit): array
{
    $row = is_array($hit['row'] ?? null) ? $hit['row'] : [];
    $created = trim((string) ($row['created_at'] ?? ''));
    if ($created === '') {
        $created = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    }
    $updated = trim((string) ($row['updated_at'] ?? ''));
    if ($updated === '') {
        $updated = $created;
    }
    $keep = [
        'status' => trim((string) ($row['status'] ?? 'open')) ?: 'open',
        'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        'company' => flow_restore_company($row['company'] ?? ($hit['company'] ?? '')),
        'created_at' => $created,
        'updated_at' => $updated,
    ];
    if (isset($row['tags']) && is_array($row['tags'])) {
        $tags = [];
        foreach ($row['tags'] as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '' && !str_contains($tag, '@') && strlen($tag) <= 40) {
                $tags[] = $tag;
            }
        }
        $keep['tags'] = $tags;
    }

    return [
        'id' => $id,
        'status' => $keep['status'],
        'contact_id' => $keep['contact_id'],
        'company' => $keep['company'],
        'created_at' => $created,
        'updated_at' => $updated,
        'address' => '',
        'row' => $keep,
    ];
}

/** @param array<string, mixed> $plan */
function flow_restore_thread_insert(PDO $pdo, array $plan): void
{
    $id = flow_restore_thread_key($plan['id'] ?? '');
    if ($id === '') {
        throw new RuntimeException('Ogiltigt id.');
    }
    if (!function_exists('flow_inbox_threads')) {
        require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
    }
    $threads = flow_inbox_threads($pdo);
    if ($threads->threadExists($id)) {
        throw new RuntimeException('exists');
    }
    $row = is_array($plan['row'] ?? null) ? $plan['row'] : [];
    $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Återställningen gick inte att spara.');
    }
    $threads->insertThread($id, (string) ($plan['status'] ?? 'open'), (string) ($plan['updated_at'] ?? ''), $json);
}
