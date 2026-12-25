<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/customers/CustomerRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * store.json → SQL när driver=json och store_storage=sql (efter cutover).
 * Med driver mysql/sqlite är FlowPdoStore redan standard — flaggan ändrar inget.
 */

const FLOW_STORE_STORAGE_KEY = 'store_storage';

function flow_store_json_default_path(): string
{
    return flow_data_dir() . '/store.json';
}

function flow_store_sql_pdo(): ?PDO
{
    if (!function_exists('flow_driver')) {
        return null;
    }
    $driver = flow_driver();
    if ($driver !== 'sqlite' && $driver !== 'mysql') {
        return null;
    }
    try {
        if ($driver === 'mysql') {
            return flow_pdo_connect_mysql();
        }
        return flow_pdo_connect_sqlite();
    } catch (Throwable) {
        return null;
    }
}

function flow_store_storage_mode(): string
{
    $legacy = 'json';
    $pdo = flow_store_sql_pdo();
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $legacy = flow_settings_value($pdo, $driver, FLOW_STORE_STORAGE_KEY) === 'sql' ? 'sql' : 'json';
    }
    return function_exists('flow_data_storage') ? flow_data_storage('bookings', $legacy) : $legacy;
}

function flow_store_use_sql(): bool
{
    if (flow_driver() !== 'json' || flow_store_storage_mode() !== 'sql') {
        return false;
    }
    return flow_store_sql_pdo() instanceof PDO;
}

function flow_store_set_storage(string $mode): bool
{
    $pdo = flow_store_sql_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    return flow_settings_put($pdo, $driver, FLOW_STORE_STORAGE_KEY, $mode === 'sql' ? 'sql' : 'json');
}

/** @return array<string, mixed> */
function flow_store_json_snapshot(): array
{
    $path = function_exists('flow_json_path') ? flow_json_path() : '';
    if ($path === '' || !is_file($path)) {
        return [
            'customers' => [],
            'bookings' => [],
            'reminders' => [],
        ];
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        return ['customers' => [], 'bookings' => [], 'reminders' => []];
    }
    return [
        'customers' => is_array($data['customers'] ?? null) ? $data['customers'] : [],
        'bookings' => is_array($data['bookings'] ?? null) ? $data['bookings'] : [],
        'reminders' => is_array($data['reminders'] ?? null) ? $data['reminders'] : [],
    ];
}

/** @return array{customers:int,bookings:int,reminders:int} */
function flow_store_sql_counts(PDO $pdo): array
{
    return [
        'customers' => flow_customer_repository($pdo)->countAll(),
        'bookings' => flow_booking_repository($pdo)->count(),
        'reminders' => (int) ReminderRepository::query($pdo, 'r5518a10300')->fetchColumn(),
    ];
}

/** @param array<string, mixed> $snapshot */
function flow_store_json_counts(array $snapshot): array
{
    return [
        'customers' => count(is_array($snapshot['customers'] ?? null) ? $snapshot['customers'] : []),
        'bookings' => count(is_array($snapshot['bookings'] ?? null) ? $snapshot['bookings'] : []),
        'reminders' => count(is_array($snapshot['reminders'] ?? null) ? $snapshot['reminders'] : []),
    ];
}

/** @param array<string, mixed> $snapshot */
function flow_store_snapshot_checksum(array $snapshot): string
{
    $canon = [
        'customers' => flow_store_sort_rows($snapshot['customers'] ?? [], 'id'),
        'bookings' => flow_store_sort_rows($snapshot['bookings'] ?? [], 'id'),
        'reminders' => flow_store_sort_rows($snapshot['reminders'] ?? [], 'id'),
    ];
    $json = json_encode($canon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($json) ? hash('sha256', $json) : '';
}

function flow_store_sql_contact(array $row): ?string
{
    $id = trim((string) ($row['contact_id'] ?? ''));
    return $id !== '' ? $id : null;
}

function flow_store_sql_fill_contact(PDO $pdo, string $table, int $id, ?string $contactId): void
{
    if ($id <= 0 || $contactId === null || ($table !== 'bookings' && $table !== 'reminders')) {
        return;
    }
    if ($table === 'bookings') {
        flow_booking_repository($pdo)->setContactIfEmpty($id, $contactId);

        return;
    }
    ReminderRepository::prepare($pdo, 'rcfcaef531e')->execute([$contactId, flow_tenant_param(), $id]);
}

/** @param list<mixed> $rows */
function flow_store_sort_rows(array $rows, string $idKey): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row[$idKey] ?? 0);
        if ($id > 0) {
            $out[$id] = $row;
        }
    }
    ksort($out);
    return array_values($out);
}

/** @return array<string, mixed> */
function flow_store_sql_snapshot(PDO $pdo): array
{
    $customers = flow_customer_repository($pdo)->snapshotRows();
    $bookings = [];
    foreach (flow_booking_repository($pdo)->allOrdered() as $row) {
        if (is_array($row) && function_exists('flow_hydrate_booking')) {
            $bookings[] = flow_hydrate_booking($row);
        }
    }
    $reminders = [];
    foreach (ReminderRepository::query($pdo, 'r41e5400c23')->fetchAll() as $row) {
        if (is_array($row) && function_exists('flow_hydrate_reminder')) {
            $reminders[] = flow_hydrate_reminder($row);
        }
    }
    return [
        'customers' => $customers,
        'bookings' => $bookings,
        'reminders' => $reminders,
    ];
}

/** @return array<string, mixed> */
function flow_store_json_snapshot_for_verify(): array
{
    $raw = flow_store_json_snapshot();
    $bookings = [];
    foreach ($raw['bookings'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $bookings[] = function_exists('flow_hydrate_booking') ? flow_hydrate_booking($row) : $row;
    }
    $reminders = [];
    foreach ($raw['reminders'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $reminders[] = function_exists('flow_hydrate_reminder') ? flow_hydrate_reminder($row) : $row;
    }
    return [
        'customers' => flow_store_sort_rows($raw['customers'], 'id'),
        'bookings' => $bookings,
        'reminders' => $reminders,
    ];
}

function flow_store_sql_import_json(PDO $pdo, bool $includeReminders = true): void
{
    if (function_exists('flow_mysql_import_store_json')) {
        flow_mysql_import_store_json($pdo);
    }
    if (!$includeReminders) {
        return;
    }
    $snapshot = flow_store_json_snapshot();
    $have = [];
    foreach (ReminderRepository::query($pdo, 'r7ec375825b') as $row) {
        $have[(int) $row['id']] = true;
    }
    $listId = (int) ReminderRepository::query($pdo, 'r757afa825b')->fetchColumn();
    if ($listId <= 0) {
        $listId = flow_reminder_list_insert_id($pdo, 'Påminnelser', flow_now());
        if ($listId <= 0) {
            throw new RuntimeException('Påminnelselistan gick inte att spara (inget id).');
        }
    }
    foreach ($snapshot['reminders'] as $reminder) {
        if (!is_array($reminder)) {
            continue;
        }
        $id = (int) ($reminder['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $contactId = flow_store_sql_contact($reminder);
        if (!empty($have[$id])) {
            flow_store_sql_fill_contact($pdo, 'reminders', $id, $contactId);
            continue;
        }
        $company = function_exists('flow_normalize_company')
            ? (flow_normalize_company($reminder['company'] ?? null) ?? flow_company_fallback())
            : '';
        $names = function_exists('flow_parse_assignees')
            ? flow_parse_assignees($reminder['assignees'] ?? $reminder['assignee'] ?? [], $company)
            : [];
        $tags = function_exists('flow_parse_tags') ? flow_parse_tags($reminder['tags'] ?? []) : [];
        $person = trim((string) ($reminder['person'] ?? ''));
        $importCols = ['id', 'list_id', 'title', 'customer_name', 'email', 'phone', 'address', 'ort', 'postal', 'assignee', 'assignees', 'company', 'person', 'flagged', 'tags', 'note', 'due_at', 'completed_at', 'booking_id', 'contact_id', 'thread_id', 'created_at', 'updated_at', 'ringt', 'pratat', 'mailat', 'smsat'];
        $importVals = [
            $id,
            (int) ($reminder['list_id'] ?? $listId),
            (string) ($reminder['title'] ?? ''),
            $reminder['customer_name'] ?? null,
            $reminder['email'] ?? null,
            $reminder['phone'] ?? null,
            $reminder['address'] ?? null,
            array_key_exists('ort', $reminder) && $reminder['ort'] !== null && trim((string) $reminder['ort']) !== '' ? trim((string) $reminder['ort']) : null,
            isset($reminder['postal']) && trim((string) $reminder['postal']) !== '' ? trim((string) $reminder['postal']) : null,
            $names && function_exists('flow_assignees_join') ? flow_assignees_join($names) : ($reminder['assignee'] ?? null),
            function_exists('flow_assignees_json') ? flow_assignees_json($names) : json_encode($names),
            $company,
            $person !== '' ? $person : null,
            !empty($reminder['flagged']) ? 1 : 0,
            $tags ? json_encode($tags, JSON_UNESCAPED_UNICODE) : null,
            $reminder['note'] ?? null,
            $reminder['due_at'] ?? null,
            $reminder['completed_at'] ?? null,
            $reminder['booking_id'] ?? null,
            $contactId,
            isset($reminder['thread_id']) && trim((string) $reminder['thread_id']) !== '' ? trim((string) $reminder['thread_id']) : null,
            (string) ($reminder['created_at'] ?? flow_now()),
            (string) ($reminder['updated_at'] ?? flow_now()),
            max(0, (int) ($reminder['ringt'] ?? 0)),
            max(0, (int) ($reminder['pratat'] ?? 0)),
            max(0, (int) ($reminder['mailat'] ?? 0)),
            max(0, (int) ($reminder['smsat'] ?? 0)),
        ];
        [$importCols, $importVals] = flow_copy_filter_write($pdo, 'reminders', $importCols, $importVals);
        ReminderRepository::insertColumns($pdo, $importCols)->execute($importVals);
        $have[$id] = true;
    }
}
