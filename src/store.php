<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/customers/CustomerRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/store_sql_storage.php';
interface FlowStore
{
    public function listReminders(bool $includeCompleted = true): array;

    public function getReminder(int $id): ?array;

    public function insertReminder(array $data): array;

    public function saveReminder(int $id, array $fields): array;

    public function incrementReminderTap(int $id, string $field): array;

    public function deleteReminders(array $ids): int;

    public function findOpenReminderByBooking(int $bookingId): ?array;

    public function findCustomerByName(string $name): ?array;

    public function insertCustomer(string $name, string $createdAt): array;

    public function listCustomers(): array;

    public function recentAssignees(int $limit): array;

    public function getBooking(int $id): ?array;

    public function bookingsBetween(string $from, string $to): array;

    public function bookingsCreatedBetween(string $from, string $to): array;

    /** startsFrom: bara bokningar som startar vid eller efter den tiden (fynd 27: inte sedan 1970). */
    public function bookingsUpdatedBetween(string $from, string $to, ?string $startsFrom = null): array;

    public function listAllBookings(): array;

    public function insertBooking(array $data): array;

    public function saveBooking(int $id, array $fields): array;

    public function setting(string $key, ?string $default = null): ?string;

    public function setSetting(string $key, string $value): void;
}

function flow_pdo_drivers(): array
{
    $drivers = PDO::getAvailableDrivers();
    if (getenv('FLOW_DISABLE_SQLITE') === '1') {
        $drivers = array_values(array_filter($drivers, static fn(string $d): bool => $d !== 'sqlite'));
    }
    return $drivers;
}

/** SQLite avstängd och json-drivern: ingen SQL finns. Läsare ska ge «SQL saknas», inte en tom JSON-lista. */
function flow_sql_disabled_json(): bool
{
    if (getenv('FLOW_DISABLE_SQLITE') !== '1' || !function_exists('flow_driver') || flow_driver() !== 'json') {
        return false;
    }
    // En inkopplad PDO (neutral krok) betyder att SQL finns.
    return !(function_exists('flow_store_pdo_override') && flow_store_pdo_override() instanceof PDO);
}

function flow_pdo_has(string $driver): bool
{
    return in_array($driver, flow_pdo_drivers(), true);
}

function flow_driver(): string
{
    $wanted = strtolower((string) (flow_config()['db']['driver'] ?? (flow_sqlite_harness() ? 'sqlite' : 'mysql')));
    if ($wanted === 'sqlite' && !flow_sqlite_harness()) {
        throw new RuntimeException('db.driver sqlite stöds inte i produktion. Sätt driver mysql i config.php (bara MySQL/MariaDB).');
    }
    $mysql = flow_config()['db']['mysql'] ?? [];
    $mysqlReady = $wanted === 'mysql'
        && flow_pdo_has('mysql')
        && trim((string) ($mysql['name'] ?? '')) !== ''
        && trim((string) ($mysql['user'] ?? '')) !== '';

    if ($mysqlReady) {
        return 'mysql';
    }
    if ($wanted === 'sqlite' && flow_pdo_has('sqlite')) {
        return 'sqlite';
    }
    return 'json';
}

function flow_store(bool $reload = false): FlowStore
{
    static $store;
    if ($reload) {
        if ($store instanceof FlowPdoStore) {
            $store->disconnect();
        }
        $store = null;
        $GLOBALS['_FLOW_ACTIVE_STORE'] = null;
        $GLOBALS['_FLOW_DISCONNECT'] = false;
    } elseif (!empty($GLOBALS['_FLOW_DISCONNECT'])) {
        if ($store instanceof FlowPdoStore) {
            $store->disconnect();
        }
        $GLOBALS['_FLOW_DISCONNECT'] = false;
        if ($store instanceof FlowStore) {
            $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;

            return $store;
        }
        $GLOBALS['_FLOW_ACTIVE_STORE'] = null;

        return new FlowUnavailableStore();
    }
    if ($store instanceof FlowStore) {
        return $store;
    }
    // json-läget frågar data_backend medan lagret öppnas. Den vägen anropar
    // flow_store() igen. Utan den här spärren blir det en oändlig öppning.
    if (!empty($GLOBALS['_FLOW_STORE_OPENING'])) {
        return new FlowUnavailableStore();
    }
    $GLOBALS['_FLOW_STORE_OPENING'] = true;
    try {
        $store = flow_open_store();
    } finally {
        $GLOBALS['_FLOW_STORE_OPENING'] = false;
    }
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;

    return $store;
}

function flow_stores_disconnect(): void
{
    if (function_exists('flow_inkorg_pdo_store')) {
        $GLOBALS['_FLOW_INKORG_PDO_DROP'] = true;
        flow_inkorg_pdo_store();
    }
    $GLOBALS['_FLOW_DISCONNECT'] = true;
    flow_store();
}

final class FlowUnavailableStore implements FlowStore
{
    public function listReminders(bool $includeCompleted = true): array
    {
        unset($includeCompleted);
        return [];
    }

    public function getReminder(int $id): ?array
    {
        unset($id);
        return null;
    }

    public function insertReminder(array $data): array
    {
        unset($data);
        return [];
    }

    public function saveReminder(int $id, array $fields): array
    {
        unset($id, $fields);
        return [];
    }

    public function incrementReminderTap(int $id, string $field): array
    {
        unset($id, $field);
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }

    public function deleteReminders(array $ids): int
    {
        unset($ids);
        return 0;
    }

    public function findOpenReminderByBooking(int $bookingId): ?array
    {
        unset($bookingId);
        return null;
    }

    public function findCustomerByName(string $name): ?array
    {
        unset($name);
        return null;
    }

    public function insertCustomer(string $name, string $createdAt): array
    {
        unset($name, $createdAt);
        return [];
    }

    public function listCustomers(): array
    {
        return [];
    }

    public function recentAssignees(int $limit): array
    {
        unset($limit);
        return [];
    }

    public function getBooking(int $id): ?array
    {
        unset($id);
        return null;
    }

    public function bookingsBetween(string $from, string $to, ?string $company = null): array
    {
        unset($from, $to, $company);
        return [];
    }

    public function bookingsCreatedBetween(string $from, string $to): array
    {
        unset($from, $to);
        return [];
    }

    public function bookingsUpdatedBetween(string $from, string $to, ?string $startsFrom = null): array
    {
        unset($from, $to, $startsFrom);
        return [];
    }

    public function listAllBookings(): array
    {
        return [];
    }

    public function insertBooking(array $data): array
    {
        unset($data);
        return [];
    }

    public function saveBooking(int $id, array $fields): array
    {
        unset($id, $fields);
        return [];
    }

    public function deleteBooking(int $id): bool
    {
        unset($id);
        return false;
    }

    public function setting(string $key, ?string $default = null): ?string
    {
        unset($key);
        return $default;
    }

    public function setSetting(string $key, string $value): void
    {
        unset($key, $value);
    }
}

function flow_store_sql_fail(?Throwable $previous = null): never
{
    static $logged = false;
    if (!$logged && function_exists('flow_log_app_error')) {
        $logged = true;
        flow_log_app_error('store', 'SQL saknas');
    }
    throw new RuntimeException('Databasen är inte öppen.', 0, $previous);
}

function flow_pdo_store_connect(): PDO
{
    $driver = flow_driver();
    if ($driver === 'mysql') {
        return flow_pdo_connect_mysql();
    }
    if ($driver === 'sqlite' && flow_pdo_has('sqlite')) {
        return flow_pdo_connect_sqlite();
    }
    if (function_exists('flow_store_use_sql') && flow_store_use_sql()) {
        try {
            $pdo = flow_store_sql_pdo();
            if ($pdo instanceof PDO) {
                return $pdo;
            }
        } catch (Throwable $e) {
            flow_store_sql_fail($e);
        }
    }
    // Injektionspunkt. Produktion definierar inte flow_store_pdo_override.
    // En PDO härifrån används bara när den vanliga öppningen inte räcker.
    if (function_exists('flow_store_pdo_override')) {
        $pdo = flow_store_pdo_override();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    flow_store_sql_fail();
}

function flow_open_store(): FlowStore
{
    $driver = flow_driver();
    if ($driver === 'mysql') {
        return new FlowPdoStore(flow_pdo_store_connect());
    }
    if ($driver === 'sqlite' && flow_pdo_has('sqlite')) {
        try {
            return new FlowPdoStore(flow_pdo_store_connect());
        } catch (Throwable $e) {
            flow_store_sql_fail($e);
        }
    }
    if (flow_store_sql_required()) {
        try {
            $pdo = flow_store_sql_pdo();
            if ($pdo instanceof PDO) {
                return new FlowPdoStore($pdo);
            }
        } catch (Throwable $e) {
            try {
                return new FlowPdoStore(flow_pdo_store_connect());
            } catch (Throwable) {
                flow_store_sql_fail($e);
            }
        }
    }
    try {
        return new FlowPdoStore(flow_pdo_store_connect());
    } catch (Throwable $e) {
        flow_store_sql_fail($e);
    }
}

/** Live SQL (mysql eller store_storage=sql) får inte falla tillbaka till store.json. */
function flow_store_sql_required(): bool
{
    if (flow_driver() === 'mysql') {
        return true;
    }
    $wanted = strtolower((string) (flow_config()['db']['driver'] ?? ''));
    if ($wanted === 'mysql') {
        return true;
    }
    if (function_exists('flow_data_type_read_list')) {
        // Explicit sql-flagga på huvudlagrets typer: ingen reserv till store.json.
        // Läs listan direkt (inte via cachen): butiken håller på att öppnas och settings-läsningen ger null här.
        $forced = flow_data_type_read_list('sql');
        foreach (['customers', 'bookings', 'reminders', 'reminder_lists'] as $type) {
            if (in_array($type, $forced, true)) {
                return true;
            }
        }
    }
    return function_exists('flow_store_use_sql') && flow_store_use_sql();
}

function flow_sql_limit_clause(?int $limit, int $offset = 0): string
{
    if ($limit === null || $limit <= 0) {
        return '';
    }
    return ' LIMIT ' . $limit . ' OFFSET ' . max(0, $offset);
}

/** @param list<array<string, mixed>> $rows */
function flow_rows_limit(array $rows, ?int $limit, int $offset = 0): array
{
    if ($limit === null || $limit <= 0) {
        return $rows;
    }
    return array_slice(array_values($rows), max(0, $offset), $limit);
}

/**
 * Samma personträff som flow_reminder_matches_who: id, namn och alias,
 * skiftlägesokänsligt, i person, assignee-texten och JSON-listan.
 * Okänd person ger ingen rad. B-024: villkoret får inte vara ett övermått
 * när sidan begränsar med LIMIT.
 *
 * @return array{0:string,1:list<string>}
 */
function flow_reminder_assignee_sql(PDO $pdo, string $person, ?string $company): array
{
    $found = function_exists('flow_person_by_name') ? flow_person_by_name($person, $company) : null;
    if (!is_array($found) && function_exists('flow_reminder_person_record')) {
        $found = flow_reminder_person_record($person, $company);
    }
    if (!is_array($found) && function_exists('flow_reminder_person_record')) {
        $found = flow_reminder_person_record($person, null);
    }
    $aliases = is_array($found) && function_exists('flow_person_aliases') ? flow_person_aliases($found) : [];
    $name = is_array($found) ? trim((string) ($found['name'] ?? '')) : '';
    $id = is_array($found) ? trim((string) ($found['id'] ?? '')) : '';
    foreach ([$name, $id, $person] as $one) {
        $one = trim($one);
        if ($one !== '' && !in_array($one, $aliases, true)) {
            $aliases[] = $one;
        }
    }
    if ($aliases === []) {
        return ['0', []];
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $parts = [];
    $args = [];
    foreach ($aliases as $alias) {
        $parts[] = "LOWER(IFNULL(person, '')) = LOWER(?)";
        $args[] = $alias;
        if ($driver === 'mysql') {
            $parts[] = "INSTR(LOWER(CONCAT(',', REPLACE(IFNULL(assignee, ''), ', ', ','), ',')), CONCAT(',', LOWER(?), ',')) > 0";
            $args[] = $alias;
            $parts[] = "JSON_SEARCH(LOWER(IF(JSON_VALID(assignees), assignees, '[]')), 'one', LOWER(?), NULL, '$') IS NOT NULL";
            $args[] = $alias;
            $parts[] = "INSTR(LOWER(IFNULL(assignees, '')), LOWER(?)) > 0";
            $args[] = '"' . $alias . '"';
        } else {
            $parts[] = "instr(lower(',' || replace(IFNULL(assignee, ''), ', ', ',') || ','), ',' || lower(?) || ',') > 0";
            $args[] = $alias;
            $parts[] = "EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(assignees) THEN assignees ELSE '[]' END) WHERE lower(value) = lower(?))";
            $args[] = $alias;
            $parts[] = "instr(lower(IFNULL(assignees, '')), lower(?)) > 0";
            $args[] = '"' . $alias . '"';
        }
    }

    return ['(' . implode(' OR ', $parts) . ')', $args];
}

function flow_reminder_list_columns(bool $withNote = true, ?PDO $pdo = null): string
{
    $note = $withNote ? 'note, ' : '';
    $copy = $pdo instanceof PDO && function_exists('flow_copy_select')
        ? flow_copy_select($pdo, 'reminders', flow_copy_columns('reminders'))
        : 'customer_name, email, phone, address, ort, postal';

    return 'id, list_id, title, ' . $copy . ', assignee, assignees, company, person, flagged, tags, ' . $note . 'due_at, completed_at, booking_id, contact_id, thread_id, created_at, updated_at, ringt, pratat, mailat, smsat';
}

function flow_hydrate_reminder(array $row): array
{
    $row['company'] = flow_reminder_company($row);
    $names = flow_assignees_from_row($row);
    return [
        'id' => (int) $row['id'],
        'list_id' => (int) $row['list_id'],
        'title' => (string) $row['title'],
        'customer_name' => !empty($row['customer_name']) ? (string) $row['customer_name'] : null,
        'email' => !empty($row['email']) ? (string) $row['email'] : null,
        'phone' => !empty($row['phone']) ? (string) $row['phone'] : null,
        'address' => !empty($row['address']) ? (string) $row['address'] : null,
        'ort' => array_key_exists('ort', $row) ? ($row['ort'] === null ? null : trim((string) $row['ort'])) : null,
        'postal' => isset($row['postal']) && trim((string) $row['postal']) !== '' ? trim((string) $row['postal']) : null,
        'assignees' => $names,
        'assignee' => $names ? flow_assignees_join($names) : null,
        'company' => $row['company'],
        'person' => flow_reminder_person_id($row),
        'flagged' => !empty($row['flagged']),
        'tags' => flow_parse_tags($row['tags'] ?? []),
        'note' => isset($row['note']) && $row['note'] !== null && $row['note'] !== '' ? (string) $row['note'] : null,
        'due_at' => !empty($row['due_at']) ? (string) $row['due_at'] : null,
        'completed_at' => !empty($row['completed_at']) ? (string) $row['completed_at'] : null,
        'booking_id' => $row['booking_id'] !== null && $row['booking_id'] !== '' ? (int) $row['booking_id'] : null,
        'contact_id' => isset($row['contact_id']) && $row['contact_id'] !== null && trim((string) $row['contact_id']) !== '' ? trim((string) $row['contact_id']) : null,
        'thread_id' => isset($row['thread_id']) && trim((string) $row['thread_id']) !== '' ? trim((string) $row['thread_id']) : null,
        'deleted_at' => isset($row['deleted_at']) && trim((string) $row['deleted_at']) !== '' ? trim((string) $row['deleted_at']) : null,
        'created_at' => (string) $row['created_at'],
        'updated_at' => (string) $row['updated_at'],
        'ringt' => max(0, (int) ($row['ringt'] ?? 0)),
        'pratat' => max(0, (int) ($row['pratat'] ?? 0)),
        'mailat' => max(0, (int) ($row['mailat'] ?? 0)),
        'smsat' => max(0, (int) ($row['smsat'] ?? 0)),
    ];
}

function flow_hydrate_booking(array $row): array
{
    $names = flow_assignees_from_row($row);
    $out = [
        'id' => (int) $row['id'],
        'customer_id' => (int) $row['customer_id'],
        'customer_name' => (string) ($row['customer_name'] ?? ''),
        'email' => !empty($row['email']) ? (string) $row['email'] : null,
        'phone' => !empty($row['phone']) ? (string) $row['phone'] : null,
        'address' => !empty($row['address']) ? (string) $row['address'] : null,
        'notes' => !empty($row['notes']) ? (string) $row['notes'] : null,
        'assignees' => $names,
        'assignee' => $names ? flow_assignees_join($names) : '',
        'company' => flow_booking_company($row),
        'job_type' => !empty($row['job_type']) ? (string) $row['job_type'] : null,
        'starts_at' => (string) $row['starts_at'],
        'ends_at' => (string) $row['ends_at'],
        'status' => (string) $row['status'],
        'contact_id' => isset($row['contact_id']) && $row['contact_id'] !== null && trim((string) $row['contact_id']) !== '' ? trim((string) $row['contact_id']) : null,
        'created_at' => (string) $row['created_at'],
        'updated_at' => (string) $row['updated_at'],
    ];
    if (isset($row['heading']) && trim((string) $row['heading']) !== '') {
        $out['heading'] = trim((string) $row['heading']); // Mötesrubrik utan kontakt (#1120).
    }

    return $out;
}

function flow_json_path(): string
{
    $configured = (string) (flow_config()['db']['json_path'] ?? '');
    if ($configured !== '') {
        return $configured;
    }
    return flow_store_json_default_path();
}

function flow_data_dir_ready(string $path): string
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
    }
    if (!is_writable($dir)) {
        throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
    }
    return $dir;
}

/**
 * Nästa påminnelse-id i JSON-läget. Räknaren går bara upp, även när en rad
 * raderats, och hoppar över id som redan finns. Befintliga rader rörs inte.
 *
 * @param array<string, mixed> $store
 */
function flow_json_reminder_alloc_id(array &$store): int
{
    if (!isset($store['next_id']) || !is_array($store['next_id'])) {
        $store['next_id'] = [];
    }
    $claimed = (int) ($store['next_id']['reminders'] ?? 0);
    $highest = 0;
    $rows = $store['reminders'] ?? [];
    if (is_array($rows)) {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $have = (int) ($row['id'] ?? 0);
            if ($have > $highest) {
                $highest = $have;
            }
        }
    }
    $id = max($claimed, $highest + 1, 1);
    $store['next_id']['reminders'] = $id + 1;

    return $id;
}

final class FlowJsonStore implements FlowStore
{
    private ?array $readMem = null;

    private string $readMemKey = '';

    public function __construct(private string $path)
    {
        if (function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('store')) {
            return;
        }
        flow_data_dir_ready($this->path);
        if (!is_file($this->path)) {
            $this->write($this->emptyData());
        }
        if (!is_readable($this->path) || !is_writable($this->path)) {
            throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
        }
    }

    public function listReminders(bool $includeCompleted = true, ?int $limit = null, int $offset = 0): array
    {
        $listId = $this->defaultListId();
        $rows = array_values(array_filter(
            $this->read()['reminders'],
            static function (array $row) use ($includeCompleted, $listId): bool {
                if ((int) $row['list_id'] !== $listId) {
                    return false;
                }
                return $includeCompleted || empty($row['completed_at']);
            }
        ));
        usort($rows, static function (array $a, array $b): int {
            $ac = empty($a['completed_at']) ? 0 : 1;
            $bc = empty($b['completed_at']) ? 0 : 1;
            if ($ac !== $bc) {
                return $ac <=> $bc;
            }
            $ad = $a['due_at'] ? 0 : 1;
            $bd = $b['due_at'] ? 0 : 1;
            if ($ad !== $bd) {
                return $ad <=> $bd;
            }
            if ($a['due_at'] !== $b['due_at']) {
                return strcmp((string) $a['due_at'], (string) $b['due_at']);
            }
            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });
        $rows = flow_rows_limit($rows, $limit, $offset);
        return array_map([$this, 'normalizeReminder'], $rows);
    }

    /** Alla listor och alla statusar. Papperskorg filtreras av anroparen. */
    public function listEveryReminder(?int $limit = null, int $offset = 0): array
    {
        $rows = [];
        foreach ($this->read()['reminders'] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $rows[] = $row;
            }
        }
        $rows = flow_rows_limit($rows, $limit, $offset);
        return array_map([$this, 'normalizeReminder'], $rows);
    }

    public function getReminder(int $id): ?array
    {
        foreach ($this->read()['reminders'] as $row) {
            if ((int) $row['id'] === $id) {
                return $this->normalizeReminder($row);
            }
        }
        return null;
    }

    public function insertReminder(array $data): array
    {
        return $this->mutate(function (array &$store) use ($data): array {
            $id = flow_json_reminder_alloc_id($store);
            $company = flow_normalize_company($data['company'] ?? null) ?? flow_company_fallback();
            $names = flow_parse_assignees($data['assignees'] ?? $data['assignee'] ?? [], $company);
            $person = trim((string) ($data['person'] ?? ''));
            $row = [
                'id' => $id,
                'list_id' => $this->defaultListIdFrom($store),
                'title' => $data['title'],
                'customer_name' => $data['customer_name'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'ort' => array_key_exists('ort', $data) ? ($data['ort'] === null ? null : trim((string) $data['ort'])) : null,
                'postal' => isset($data['postal']) && trim((string) $data['postal']) !== '' ? trim((string) $data['postal']) : null,
                'assignees' => $names,
                'assignee' => $names ? flow_assignees_join($names) : null,
                'company' => $company,
                'person' => $person !== '' ? $person : null,
                'flagged' => !empty($data['flagged']),
                'tags' => flow_parse_tags($data['tags'] ?? []),
                'note' => $data['note'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                'completed_at' => $data['completed_at'] ?? null,
                'booking_id' => $data['booking_id'] ?? null,
                'thread_id' => isset($data['thread_id']) && trim((string) $data['thread_id']) !== '' ? trim((string) $data['thread_id']) : null,
                'created_at' => $data['created_at'],
                'updated_at' => $data['updated_at'],
                'ringt' => max(0, (int) ($data['ringt'] ?? 0)),
                'pratat' => max(0, (int) ($data['pratat'] ?? 0)),
                'mailat' => max(0, (int) ($data['mailat'] ?? 0)),
                'smsat' => max(0, (int) ($data['smsat'] ?? 0)),
            ];
            $store['reminders'][] = $row;
            return $this->normalizeReminder($row);
        });
    }

    public function saveReminder(int $id, array $fields): array
    {
        return $this->mutate(function (array &$store) use ($id, $fields): array {
            foreach ($store['reminders'] as $i => $row) {
                if ((int) $row['id'] !== $id) {
                    continue;
                }
                $store['reminders'][$i] = array_merge($row, $fields);
                return $this->normalizeReminder($store['reminders'][$i]);
            }
            throw new InvalidArgumentException('Påminnelsen finns inte.');
        });
    }

    public function incrementReminderTap(int $id, string $field): array
    {
        if (!in_array($field, ['ringt', 'pratat', 'mailat', 'smsat'], true)) {
            throw new InvalidArgumentException('Okänd knapp.');
        }
        return $this->mutate(function (array &$store) use ($id, $field): array {
            foreach ($store['reminders'] as $i => $row) {
                if ((int) $row['id'] !== $id) {
                    continue;
                }
                $row[$field] = max(0, (int) ($row[$field] ?? 0)) + 1;
                $row['updated_at'] = flow_now();
                $store['reminders'][$i] = $row;
                return $this->normalizeReminder($row);
            }
            throw new InvalidArgumentException('Påminnelsen finns inte.');
        });
    }

    public function deleteReminders(array $ids): int
    {
        $want = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $want[$id] = true;
            }
        }
        if ($want === []) {
            return 0;
        }
        return $this->mutate(function (array &$store) use ($want): int {
            $kept = [];
            $deleted = 0;
            foreach ($store['reminders'] as $row) {
                if (isset($want[(int) $row['id']])) {
                    $deleted++;
                    continue;
                }
                $kept[] = $row;
            }
            $store['reminders'] = $kept;
            return $deleted;
        });
    }

    public function findOpenReminderByBooking(int $bookingId): ?array
    {
        foreach ($this->read()['reminders'] as $row) {
            if ((int) ($row['booking_id'] ?? 0) === $bookingId && empty($row['completed_at'])) {
                return $this->normalizeReminder($row);
            }
        }
        return null;
    }

    public function findCustomerByName(string $name): ?array
    {
        foreach ($this->read()['customers'] as $row) {
            if ($row['name'] === $name) {
                return $this->normalizeCustomer($row);
            }
        }
        return null;
    }

    public function insertCustomer(string $name, string $createdAt): array
    {
        return $this->mutate(function (array &$store) use ($name, $createdAt): array {
            foreach ($store['customers'] as $row) {
                if ($row['name'] === $name) {
                    return $this->normalizeCustomer($row);
                }
            }
            $id = $store['next_id']['customers']++;
            $row = ['id' => $id, 'name' => $name, 'created_at' => $createdAt];
            $store['customers'][] = $row;
            return $this->normalizeCustomer($row);
        });
    }

    public function listCustomers(?int $limit = null, int $offset = 0): array
    {
        $rows = [];
        foreach ($this->read()['customers'] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        $rows = flow_rows_limit($rows, $limit, $offset);
        return array_map([$this, 'normalizeCustomer'], $rows);
    }

    public function recentAssignees(int $limit): array
    {
        $latest = [];
        $data = $this->read();
        foreach (['bookings', 'reminders'] as $table) {
            foreach ($data[$table] as $row) {
                $name = trim((string) ($row['assignee'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $at = (string) ($row['updated_at'] ?? '');
                if (!isset($latest[$name]) || $at > $latest[$name]) {
                    $latest[$name] = $at;
                }
            }
        }
        arsort($latest);
        return array_slice(array_keys($latest), 0, $limit);
    }

    public function getBooking(int $id): ?array
    {
        if (isset($GLOBALS['_FLOW_GET_BOOKING_CALLS'])) {
            $GLOBALS['_FLOW_GET_BOOKING_CALLS']++;
        }
        foreach ($this->read()['bookings'] as $row) {
            if ((int) $row['id'] === $id && ($row['status'] ?? '') !== 'deleted') {
                return $this->normalizeBooking($row);
            }
        }
        return null;
    }

    public function bookingsBetween(string $from, string $to, ?string $company = null): array
    {
        unset($company);
        if (isset($GLOBALS['_FLOW_BOOKINGS_BETWEEN_CALLS'])) {
            $GLOBALS['_FLOW_BOOKINGS_BETWEEN_CALLS']++;
        }
        $rows = [];
        foreach ($this->read()['bookings'] as $row) {
            if ($row['status'] !== 'booked') {
                continue;
            }
            $starts = (string) ($row['starts_at'] ?? '');
            $ends = (string) ($row['ends_at'] ?? '');
            if ($ends === '' || $ends < $starts) {
                $ends = $starts;
            }
            if ($starts < $to && $ends > $from) {
                $rows[] = $this->normalizeBooking($row);
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcmp((string) $a['starts_at'], (string) $b['starts_at']));
        return $rows;
    }

    public function bookingsCreatedBetween(string $from, string $to): array
    {
        $rows = [];
        foreach ($this->read()['bookings'] as $row) {
            if ($row['status'] !== 'booked') {
                continue;
            }
            if ($row['created_at'] >= $from && $row['created_at'] < $to) {
                $rows[] = $this->normalizeBooking($row);
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));
        return $rows;
    }

    public function bookingsUpdatedBetween(string $from, string $to, ?string $startsFrom = null): array
    {
        $rows = [];
        foreach ($this->read()['bookings'] as $row) {
            if ($row['status'] !== 'booked') {
                continue;
            }
            $updated = (string) ($row['updated_at'] ?? '');
            if ($startsFrom !== null && (string) ($row['starts_at'] ?? '') < $startsFrom) {
                continue;
            }
            if ($updated !== '' && $updated >= $from && $updated < $to) {
                $rows[] = $this->normalizeBooking($row);
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcmp((string) $a['updated_at'], (string) $b['updated_at']));
        return $rows;
    }

    public function listAllBookings(?int $limit = null, int $offset = 0): array
    {
        $rows = [];
        foreach ($this->read()['bookings'] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0 && ($row['status'] ?? '') !== 'deleted') {
                $rows[] = $this->normalizeBooking($row);
            }
        }
        usort($rows, static fn(array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
        return flow_rows_limit($rows, $limit, $offset);
    }

    public function insertBooking(array $data): array
    {
        return $this->mutate(function (array &$store) use ($data): array {
            $id = $store['next_id']['bookings']++;
            $row = [
                'id' => $id,
                'customer_id' => $data['customer_id'],
                'customer_name' => $data['customer_name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'notes' => $data['notes'] ?? null,
                'assignees' => flow_parse_assignees($data['assignees'] ?? $data['assignee'] ?? []),
                'assignee' => flow_assignees_join(flow_parse_assignees($data['assignees'] ?? $data['assignee'] ?? [])),
                'company' => flow_normalize_company($data['company'] ?? null) ?? flow_company_fallback(),
                'job_type' => $data['job_type'] ?? null,
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
                'status' => $data['status'] ?? 'booked',
                'contact_id' => isset($data['contact_id']) && trim((string) $data['contact_id']) !== '' ? trim((string) $data['contact_id']) : null,
                'created_at' => $data['created_at'],
                'updated_at' => $data['updated_at'],
            ];
            $store['bookings'][] = $row;
            return $this->normalizeBooking($row);
        });
    }

    public function saveBooking(int $id, array $fields): array
    {
        if (function_exists('flow_booking_cache_forget')) {
            flow_booking_cache_forget($id);
        }
        return $this->mutate(function (array &$store) use ($id, $fields): array {
            foreach ($store['bookings'] as $i => $row) {
                if ((int) $row['id'] !== $id) {
                    continue;
                }
                $store['bookings'][$i] = array_merge($row, $fields);
                return $this->normalizeBooking($store['bookings'][$i]);
            }
            throw new InvalidArgumentException('Bokningen finns inte.');
        });
    }

    /** Mjukraderar en enda bokningsrad (status 'deleted', raden finns kvar). Inga sidoeffekter (mejl, sms, Outlook, logg). */
    public function deleteBooking(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        if (function_exists('flow_ordrar_v3_steps_forget')) {
            flow_ordrar_v3_steps_forget();
        }
        return $this->mutate(function (array &$store) use ($id): bool {
            foreach ($store['bookings'] as $i => $row) {
                if ((int) $row['id'] === $id && ($row['status'] ?? '') !== 'deleted') {
                    $store['bookings'][$i]['status'] = 'deleted';
                    return true;
                }
            }
            return false;
        });
    }

    public function setting(string $key, ?string $default = null): ?string
    {
        $settings = $this->read()['settings'];
        if (!array_key_exists($key, $settings)) {
            return $default;
        }
        return (string) $settings[$key];
    }

    public function setSetting(string $key, string $value): void
    {
        $this->mutate(function (array &$store) use ($key, $value): true {
            $store['settings'][$key] = $value;
            return true;
        });
    }

    private function defaultListId(): int
    {
        return $this->defaultListIdFrom($this->read());
    }

    private function defaultListIdFrom(array $store): int
    {
        foreach ($store['reminder_lists'] as $row) {
            return (int) $row['id'];
        }
        return 1;
    }

    private function emptyData(): array
    {
        return [
            'next_id' => [
                'reminder_lists' => 2,
                'customers' => 1,
                'bookings' => 1,
                'reminders' => 1,
            ],
            'reminder_lists' => [
                ['id' => 1, 'name' => 'Påminnelser', 'created_at' => flow_now()],
            ],
            'customers' => [],
            'bookings' => [],
            'reminders' => [],
            'settings' => [],
        ];
    }

    private function normalizeReminder(array $row): array
    {
        return flow_hydrate_reminder($row);
    }

    private function normalizeBooking(array $row): array
    {
        return flow_hydrate_booking($row);
    }

    private function normalizeCustomer(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    private function readKey(): string
    {
        $req = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '0');
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return $req . '|missing';
        }

        return $req . '|' . (int) filemtime($this->path) . '|' . (int) filesize($this->path);
    }

    private function read(): array
    {
        if (!is_file($this->path) && function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('store')) {
            return $this->emptyData();
        }
        $key = $this->readKey();
        if ($this->readMem !== null && $this->readMemKey === $key) {
            return $this->readMem;
        }
        $fp = $this->open();
        flock($fp, LOCK_SH);
        $raw = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $data = is_array($data) ? array_replace_recursive($this->emptyData(), $data) : $this->emptyData();
        $this->readMem = $data;
        $this->readMemKey = $key;

        return $data;
    }

    private function mutate(callable $fn): mixed
    {
        if (function_exists('flow_data_write_guard')) {
            // Flaggan cachas i flow_data_maintenance(), så skrivningen
            // inte läser om underhållsläget från databasen.
            flow_data_write_guard();
        }
        // Skrivtransaktionen. Avstängd JSON-store kastar i stället för att
        // köra ändringen och slänga den.
        $this->refuseClosedJsonStore();
        $this->readMem = null;
        $this->readMemKey = '';
        $fp = $this->open();
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
        }
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $store = is_array($data) ? array_replace_recursive($this->emptyData(), $data) : $this->emptyData();
        try {
            $result = $fn($store);
            $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if ($json === false) {
                throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
            }
            rewind($fp);
            if (ftruncate($fp, 0) === false || fwrite($fp, $json) === false) {
                throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
            }
            fflush($fp);
            return $result;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function write(array $data): void
    {
        $this->readMem = null;
        $this->readMemKey = '';
        $this->refuseClosedJsonStore();
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false || @file_put_contents($this->path, $json, LOCK_EX) === false) {
            throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
        }
    }

    /**
     * Flaggan av och store i SQL-läge: ingen tyst no-op.
     * App-errors får bara fil och rad för anropet, ingen data.
     */
    private function refuseClosedJsonStore(): void
    {
        if (!function_exists('flow_legacy_json_skip') || !flow_legacy_json_skip('store')) {
            return;
        }
        if (empty($GLOBALS['_FLOW_JSON_STORE_REFUSING'])) {
            $GLOBALS['_FLOW_JSON_STORE_REFUSING'] = true;
            try {
                $this->logClosedJsonStore();
            } catch (Throwable) {
            } finally {
                unset($GLOBALS['_FLOW_JSON_STORE_REFUSING']);
            }
        }
        throw new RuntimeException('JSON-store är avstängd, använd SQL');
    }

    private function logClosedJsonStore(): void
    {
        if (!function_exists('flow_log_app_error')) {
            return;
        }
        $file = 'store.php';
        $line = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $fn = (string) ($frame['function'] ?? '');
            if ($fn === 'logClosedJsonStore' || $fn === 'refuseClosedJsonStore' || $fn === 'mutate' || $fn === 'write') {
                continue;
            }
            $raw = (string) ($frame['file'] ?? '');
            if ($raw === '') {
                continue;
            }
            $file = basename($raw);
            $line = (int) ($frame['line'] ?? 0);
            break;
        }
        flow_log_app_error('json-store', $file . ':' . $line, [
            'skip_request' => true,
            'no_webhook' => true,
        ]);
    }

    /** @return resource */
    private function open()
    {
        $fp = @fopen($this->path, 'c+');
        if ($fp === false) {
            throw new RuntimeException('Kunde inte spara i data/. På webbhotellet: chmod 775 data (eller 777 om 775 inte räcker).');
        }
        return $fp;
    }
}

final class FlowPdoStore implements FlowStore
{
    private bool $reopen = false;

    private ?int $defaultListId = null;
    private ?int $defaultListTenant = null;

    public function __construct(private ?PDO $pdo = null)
    {
    }

    public function disconnect(): void
    {
        if ($this->pdo instanceof PDO && function_exists('flow_pdo_rollback_quiet')) {
            flow_pdo_rollback_quiet($this->pdo);
        }
        $this->pdo = null;
    }

    public function hasPdo(): bool
    {
        return $this->pdo instanceof PDO;
    }

    public function holdsPdo(PDO $pdo): bool
    {
        return $this->pdo === $pdo;
    }

    public function adoptPdo(PDO $pdo): void
    {
        $this->pdo = $pdo;
        $this->reopen = false;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        if ($this->reopen) {
            throw new RuntimeException('Databasen är inte öppen.');
        }
        $this->reopen = true;
        try {
            $this->pdo = flow_pdo_store_connect();
        } finally {
            $this->reopen = false;
        }

        return $this->pdo;
    }

    public function listReminders(bool $includeCompleted = true, ?int $limit = null, int $offset = 0, bool $withNote = true): array
    {
        $sql = 'SELECT ' . flow_reminder_list_columns($withNote, $this->pdo()) . flow_reminder_sql('raba200d140');
        if (!$includeCompleted) {
            $sql .= ' AND completed_at IS NULL';
        }
        $sql .= ' ORDER BY CASE WHEN completed_at IS NULL THEN 0 ELSE 1 END,
            CASE WHEN due_at IS NULL THEN 1 ELSE 0 END,
            due_at ASC,
            created_at DESC';
        $sql .= flow_sql_limit_clause($limit, $offset);
        $stmt = ReminderRepository::prepareLiteral($this->pdo(), $sql);
        $stmt->execute([flow_tenant_param(), $this->defaultListId()]);
        return array_map('flow_hydrate_reminder', $stmt->fetchAll());
    }

    /**
     * Listan filtrerar bolag och person i SQL. Personvillkoret följer
     * flow_reminder_matches_who. PHP-filtret efteråt är facit, och LIMIT
     * appliceras först då.
     *
     * @return list<array<string, mixed>>
     */
    public function listRemindersFiltered(bool $includeCompleted, ?string $company, ?string $person, ?int $limit = null, int $offset = 0, bool $withNote = true): array
    {
        $sql = 'SELECT ' . flow_reminder_list_columns($withNote, $this->pdo()) . flow_reminder_sql('raba200d140');
        $args = [flow_tenant_param(), $this->defaultListId()];
        if (!$includeCompleted) {
            $sql .= ' AND completed_at IS NULL';
        }
        if ($company !== null && $company !== '') {
            if ($company === 'hq') {
                $sql .= " AND (company = ? OR company IS NULL OR company = '')";
            } else {
                $sql .= ' AND company = ?';
            }
            $args[] = $company;
        }
        if ($person !== null && $person !== '') {
            [$whoSql, $whoArgs] = flow_reminder_assignee_sql($this->pdo(), $person, $company);
            $sql .= ' AND ' . $whoSql;
            array_push($args, ...$whoArgs);
        }
        $sql .= ' ORDER BY CASE WHEN completed_at IS NULL THEN 0 ELSE 1 END,
            CASE WHEN due_at IS NULL THEN 1 ELSE 0 END,
            due_at ASC,
            created_at DESC';
        // Personfiltret i PHP är facit. LIMIT före det filtret kan tappa en rad
        // som SQL släppte in men flow_reminder_matches_who släpper ut (B-024).
        $sliceLimit = $limit;
        $sliceOffset = $offset;
        if ($person !== null && $person !== '') {
            $sliceLimit = $limit;
            $sliceOffset = $offset;
            $limit = null;
            $offset = 0;
        }
        $sql .= flow_sql_limit_clause($limit, $offset);
        $stmt = ReminderRepository::prepareLiteral($this->pdo(), $sql);
        $stmt->execute($args);
        $rows = array_map('flow_hydrate_reminder', $stmt->fetchAll());
        if ($person !== null && $person !== '' && function_exists('flow_reminder_matches_who')) {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => flow_reminder_matches_who($row, $person)
            ));
            if ($sliceLimit !== null && $sliceLimit > 0) {
                $rows = array_slice($rows, max(0, $sliceOffset), $sliceLimit);
            }
        }
        return $rows;
    }

    /**
     * Full list columns for the ids on the visible page.
     * The company list can omit note; this puts it back on those rows only.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function reminderRowsByIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }
        $out = [];
        foreach (array_chunk(array_values($clean), 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = ReminderRepository::prepareLiteral($this->pdo(), 'SELECT ' . flow_reminder_list_columns(true, $this->pdo()) . flow_reminder_sql('r1f82b73a54') . $marks . ')');
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            $fetched = $stmt->fetchAll();
            foreach (is_array($fetched) ? $fetched : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $hydrated = flow_hydrate_reminder($row);
                $out[(int) $hydrated['id']] = $hydrated;
            }
        }

        return $out;
    }

    /** Alla listor och alla statusar. Papperskorg filtreras av anroparen. */
    public function listEveryReminder(?int $limit = null, int $offset = 0): array
    {
        $sql = flow_reminder_sql('r00622f3987');
        $sql .= flow_sql_limit_clause($limit, $offset);
        $stmt = ReminderRepository::prepareLiteral($this->pdo(), $sql);
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll();
        return array_map('flow_hydrate_reminder', is_array($rows) ? $rows : []);
    }

    public function getReminder(int $id): ?array
    {
        $stmt = ReminderRepository::prepare($this->pdo(), 'r6f23e8802e');
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch();
        return $row ? flow_hydrate_reminder($row) : null;
    }

    public function insertReminder(array $data): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        if (!function_exists('flow_contacts_copies_apply_reminder') && is_file(__DIR__ . '/contacts_copies.php')) {
            require_once __DIR__ . '/contacts_copies.php';
        }
        $fillSource = $data;
        if (function_exists('flow_contacts_copies_apply_reminder')) {
            $data = flow_contacts_copies_apply_reminder($data);
        }
        $contactId = isset($data['contact_id']) && trim((string) $data['contact_id']) !== '' ? trim((string) $data['contact_id']) : null;
        $company = flow_normalize_company($data['company'] ?? null) ?? flow_company_fallback();
        $names = flow_parse_assignees($data['assignees'] ?? $data['assignee'] ?? [], $company);
        $tags = flow_parse_tags($data['tags'] ?? []);
        $person = trim((string) ($data['person'] ?? ''));
        $columns = ['list_id', 'title', 'customer_name', 'email', 'phone', 'address', 'ort', 'postal', 'assignee', 'assignees', 'company', 'person', 'flagged', 'tags', 'note', 'due_at', 'completed_at', 'booking_id'];
        $values = [
            $this->defaultListId(),
            $data['title'],
            $data['customer_name'] ?? null,
            $data['email'] ?? null,
            $data['phone'] ?? null,
            $data['address'] ?? null,
            array_key_exists('ort', $data) && $data['ort'] !== null && trim((string) $data['ort']) !== '' ? trim((string) $data['ort']) : null,
            isset($data['postal']) && trim((string) $data['postal']) !== '' ? trim((string) $data['postal']) : null,
            $names ? flow_assignees_join($names) : null,
            flow_assignees_json($names),
            $company,
            $person !== '' ? $person : null,
            !empty($data['flagged']) ? 1 : 0,
            $tags ? json_encode($tags, JSON_UNESCAPED_UNICODE) : null,
            $data['note'] ?? null,
            $data['due_at'] ?? null,
            $data['completed_at'] ?? null,
            $data['booking_id'] ?? null,
        ];
        if (flow_sql_has_column($this->pdo(), 'reminders', 'contact_id')) {
            $columns[] = 'contact_id';
            $values[] = $contactId;
        }
        $columns[] = 'thread_id';
        $columns[] = 'created_at';
        $columns[] = 'updated_at';
        $values[] = isset($data['thread_id']) && trim((string) $data['thread_id']) !== '' ? trim((string) $data['thread_id']) : null;
        $values[] = trim((string) ($data['created_at'] ?? '')) !== '' ? $data['created_at'] : flow_now();
        $values[] = trim((string) ($data['updated_at'] ?? '')) !== '' ? $data['updated_at'] : flow_now();
        [$columns, $values] = flow_copy_filter_write($this->pdo(), 'reminders', $columns, $values);
        $id = flow_reminder_insert_id($this->pdo(), $columns, $values);
        // Id läses inuti flow_sql_insert_id, före räknecachen. I MySQL nollar nästa
        // sats (t.ex. SELECT DATABASE() i räknecachens scope) lastInsertId.
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget($this->pdo());
        }
        $row = $id > 0 ? $this->getReminder($id) : null;
        if (!is_array($row)) {
            throw new RuntimeException('Påminnelsen sparades men kunde inte läsas tillbaka (id ' . $id . ').');
        }
        if (function_exists('flow_contacts_fill_after_save')) {
            flow_contacts_fill_after_save($this->pdo(), $fillSource, $row, 'reminder_save');
        }

        return $row;
    }

    public function saveReminder(int $id, array $fields): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $pdo = $this->pdo();
        $own = !flow_pdo_in_tx($pdo);
        if ($own) {
            flow_pdo_begin_immediate($pdo); // BEGIN IMMEDIATE: skrivlås innan raden läses om
        }
        try {
        $row = $this->getReminder($id);
        if (!$row) {
            throw new InvalidArgumentException('Påminnelsen finns inte.');
        }
        $merged = array_merge($row, $fields);
        if (!function_exists('flow_contacts_copies_apply_reminder') && is_file(__DIR__ . '/contacts_copies.php')) {
            require_once __DIR__ . '/contacts_copies.php';
        }
        $fillSource = $merged;
        if (function_exists('flow_contacts_copies_apply_reminder')) {
            $merged = flow_contacts_copies_apply_reminder($merged);
        }
        $names = flow_assignees_from_row($merged);
        $tags = flow_parse_tags($merged['tags'] ?? []);
        $person = trim((string) ($merged['person'] ?? ''));
        $updateCols = ['title', 'customer_name', 'email', 'phone', 'address', 'ort', 'postal', 'assignee', 'assignees', 'company', 'person', 'flagged', 'tags', 'note', 'thread_id', 'due_at', 'completed_at', 'created_at', 'updated_at', 'ringt', 'pratat', 'mailat', 'smsat'];
        $updateVals = [
            $merged['title'],
            $merged['customer_name'] ?? null,
            $merged['email'] ?? null,
            $merged['phone'] ?? null,
            $merged['address'] ?? null,
            $merged['ort'] ?? null,
            isset($merged['postal']) && trim((string) $merged['postal']) !== '' ? trim((string) $merged['postal']) : null,
            $names ? flow_assignees_join($names) : null,
            flow_assignees_json($names),
            flow_reminder_company($merged),
            $person !== '' ? $person : null,
            !empty($merged['flagged']) ? 1 : 0,
            $tags ? json_encode($tags, JSON_UNESCAPED_UNICODE) : null,
            $merged['note'],
            isset($merged['thread_id']) && trim((string) $merged['thread_id']) !== '' ? trim((string) $merged['thread_id']) : null,
            $merged['due_at'],
            $merged['completed_at'],
            trim((string) ($merged['created_at'] ?? '')) !== '' ? (string) $merged['created_at'] : flow_now(),
            $merged['updated_at'] ?? flow_now(),
            max(0, (int) ($merged['ringt'] ?? 0)),
            max(0, (int) ($merged['pratat'] ?? 0)),
            max(0, (int) ($merged['mailat'] ?? 0)),
            max(0, (int) ($merged['smsat'] ?? 0)),
        ];
        // JSON-lagret slog ihop hela raden, så contact_id följde med saveReminder.
        // SQL skrev inte kolumnen och länken försvann vid varje uppdatering.
        if (flow_sql_has_column($this->pdo(), 'reminders', 'contact_id')) {
            $contact = $merged['contact_id'] ?? null;
            $updateCols[] = 'contact_id';
            $updateVals[] = $contact !== null && trim((string) $contact) !== '' ? trim((string) $contact) : null;
        }
        [$updateCols, $updateVals] = flow_copy_filter_write($this->pdo(), 'reminders', $updateCols, $updateVals);
        $updateVals[] = flow_tenant_param();
        $updateVals[] = $id;
        ReminderRepository::updateById(
            $this->pdo(),
            implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $updateCols))
        )->execute($updateVals);
        $fresh = $this->getReminder($id);
        if ($own) {
            flow_pdo_end($pdo, true);
        }
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget($pdo);
        }
        // Byte av kontakt: den gamla kopian hör till den gamla kontakten och fyller inte den nya.
        $fillBefore = trim((string) ($row['contact_id'] ?? ''));
        if (function_exists('flow_contacts_fill_after_save') && is_array($fresh) && ($fillBefore === '' || $fillBefore === trim((string) ($fresh['contact_id'] ?? '')))) {
            flow_contacts_fill_after_save($pdo, $fillSource, $fresh, 'reminder_save');
        }
        return $fresh;
        } catch (Throwable $e) {
            if ($own) {
                try {
                    flow_pdo_end($pdo, false);
                } catch (Throwable) {
                }
            }
            throw $e;
        }
    }

    public function incrementReminderTap(int $id, string $field): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $sqlId = match ($field) {
            'ringt' => 'r69fb949fc2',
            'pratat' => 'r8ef358b0bb',
            'mailat' => 'rebd84c1513',
            'smsat' => 'r76c9059c7f',
            default => throw new InvalidArgumentException('Okänd knapp.'),
        };
        $stmt = ReminderRepository::prepare($this->pdo(), $sqlId);
        $stmt->execute([flow_now(), flow_tenant_param(), $id]);
        $row = $this->getReminder($id);
        if (!$row) {
            throw new InvalidArgumentException('Påminnelsen finns inte.');
        }
        return $row;
    }

    public function deleteReminders(array $ids): int
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $ids = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => (int) $id, $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return 0;
        }
        if (!function_exists('flow_reminders_sql_delete')) {
            require_once __DIR__ . '/restore_entities.php';
        }
        $GLOBALS['_FLOW_REMINDER_DELETE_LOCK'] = 1;
        try {
            return flow_reminders_sql_delete($this->pdo(), $ids);
        } finally {
            unset($GLOBALS['_FLOW_REMINDER_DELETE_LOCK']);
        }
    }

    public function findOpenReminderByBooking(int $bookingId): ?array
    {
        $stmt = ReminderRepository::prepare($this->pdo(), 'rd82e4242c6');
        $stmt->execute([flow_tenant_param(), $bookingId]);
        $row = $stmt->fetch();
        return $row ? flow_hydrate_reminder($row) : null;
    }

    /** Kunden med customers.contact_id (contacts.customers_contact_key). Exakt en träff, annars null. */
    public function findCustomerByContact(string $contactId): ?array
    {
        return flow_customer_repository($this->pdo())->findByContact($contactId);
    }

    public function findCustomerByName(string $name): ?array
    {
        return flow_customer_repository($this->pdo())->findByName($name);
    }

    public function insertCustomer(string $name, string $createdAt): array
    {
        return flow_customer_repository($this->pdo())->insert($name, $createdAt);
    }

    public function listCustomers(?int $limit = null, int $offset = 0): array
    {
        return flow_customer_repository($this->pdo())->list($limit, $offset);
    }

    public function recentAssignees(int $limit): array
    {
        return flow_booking_repository($this->pdo())->recentAssignees($limit);
    }

    public function getBooking(int $id): ?array
    {
        if (isset($GLOBALS['_FLOW_GET_BOOKING_CALLS'])) {
            $GLOBALS['_FLOW_GET_BOOKING_CALLS']++;
        }
        $row = flow_booking_repository($this->pdo())->raw($id);
        return $row ? flow_hydrate_booking($row) : null;
    }

    public function bookingsBetween(string $from, string $to, ?string $company = null): array
    {
        if (isset($GLOBALS['_FLOW_BOOKINGS_BETWEEN_CALLS'])) {
            $GLOBALS['_FLOW_BOOKINGS_BETWEEN_CALLS']++;
        }
        $pdo = $this->pdo();
        $mode = function_exists('flow_booking_query_mode') ? flow_booking_query_mode($pdo) : ['ends_sort' => false, 'company' => false];
        $company = $company !== null && function_exists('flow_normalize_company') ? flow_normalize_company($company) : null;
        $rows = flow_booking_repository($pdo)->between($from, $to, $company, !empty($mode['ends_sort']), !empty($mode['company']));
        return array_map('flow_hydrate_booking', $rows);
    }

    public function bookingsCreatedBetween(string $from, string $to): array
    {
        return array_map('flow_hydrate_booking', flow_booking_repository($this->pdo())->createdBetween($from, $to));
    }

    public function bookingsUpdatedBetween(string $from, string $to, ?string $startsFrom = null): array
    {
        return array_map('flow_hydrate_booking', flow_booking_repository($this->pdo())->updatedBetween($from, $to, $startsFrom));
    }

    public function listAllBookings(?int $limit = null, int $offset = 0): array
    {
        return array_map('flow_hydrate_booking', flow_booking_repository($this->pdo())->listAll($limit, $offset));
    }

    public function insertBooking(array $data): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $names = flow_require_installers($data['assignees'] ?? $data['assignee'] ?? []);
        $contactId = isset($data['contact_id']) && trim((string) $data['contact_id']) !== '' ? trim((string) $data['contact_id']) : null;
        if (!function_exists('flow_contacts_copies_apply_booking') && is_file(__DIR__ . '/contacts_copies.php')) {
            require_once __DIR__ . '/contacts_copies.php';
        }
        $fillSource = $data;
        $fillSource['contact_id'] = $contactId;
        $heading = $data['heading'] ?? null;
        if (function_exists('flow_contacts_copies_apply_booking')) {
            $data['contact_id'] = $contactId;
            $data = flow_contacts_copies_apply_booking($data);
        }
        $pdo = $this->pdo();
        $endsSort = function_exists('flow_booking_ends_sort_value')
            ? flow_booking_ends_sort_value(isset($data['ends_at']) ? (string) $data['ends_at'] : null, isset($data['starts_at']) ? (string) $data['starts_at'] : null)
            : (string) ($data['ends_at'] ?? '');
        $withEndsSort = function_exists('flow_booking_ends_sort_column') && flow_booking_ends_sort_column($pdo);
        $bookingCols = ['customer_id', 'customer_name', 'email', 'phone', 'address', 'notes', 'assignee', 'assignees', 'company', 'job_type', 'starts_at', 'ends_at'];
        $bookingParams = [
            $data['customer_id'],
            $data['customer_name'],
            $data['email'] ?? null,
            $data['phone'] ?? null,
            $data['address'] ?? null,
            $data['notes'] ?? null,
            flow_assignees_join($names),
            flow_assignees_json($names),
            flow_normalize_company($data['company'] ?? null) ?? flow_company_fallback(),
            $data['job_type'] ?? null,
            $data['starts_at'],
            $data['ends_at'],
        ];
        if ($withEndsSort) {
            $bookingCols[] = 'ends_sort';
            $bookingParams[] = $endsSort;
        }
        $bookingCols[] = 'status';
        $bookingCols[] = 'contact_id';
        $bookingCols[] = 'created_at';
        $bookingCols[] = 'updated_at';
        array_push($bookingParams, $data['status'] ?? 'booked', $contactId, $data['created_at'], $data['updated_at']);
        if ($heading !== null && FlowBookingRepository::headingPresent($pdo)) {
            $bookingCols[] = 'heading';
            $bookingParams[] = $heading;
        }
        [$bookingCols, $bookingParams] = flow_copy_filter_write($pdo, 'bookings', $bookingCols, $bookingParams);
        $id = flow_booking_repository($pdo)->insertAuto($bookingCols, $bookingParams);
        $row = $this->getBooking($id);
        if (!is_array($row)) {
            throw new RuntimeException('Bokningen gick inte att spara (inget id).');
        }
        if (function_exists('flow_contacts_fill_after_save')) {
            flow_contacts_fill_after_save($pdo, $fillSource, $row, 'booking_save');
        }

        return $row;
    }

    /** Mjukraderar en enda bokningsrad (status 'deleted', raden finns kvar). Inga sidoeffekter (mejl, sms, Outlook, logg). */
    public function deleteBooking(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        if (function_exists('flow_ordrar_v3_steps_forget')) {
            flow_ordrar_v3_steps_forget();
        }
        return flow_booking_repository($this->pdo())->softDelete($id, function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')) === 1;
    }

    public function saveBooking(int $id, array $fields): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        if (function_exists('flow_booking_cache_forget')) {
            flow_booking_cache_forget($id);
        }
        $pdo = $this->pdo();
        $withEndsSort = function_exists('flow_booking_ends_sort_column') && flow_booking_ends_sort_column($pdo);
        // Bara fälten anropet skickar. Raden låses och updated_at jämförs, så en
        // samtidig skrivning inte skriver tillbaka en gammal kopia av övriga kolumner.
        $saved = flow_pdo_transaction($pdo, function (PDO $tx) use ($id, $fields, $withEndsSort): array {
            return $this->saveBookingLocked($tx, $id, $fields, $withEndsSort);
        });
        if (function_exists('flow_contacts_fill_after_save')) {
            flow_contacts_fill_after_save($pdo, $fields, $saved, 'booking_save');
        }

        return $saved;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function saveBookingLocked(PDO $pdo, int $id, array $fields, bool $withEndsSort): array
    {
        $driver = 'sqlite';
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            $driver = 'sqlite';
        }
        if ($driver !== 'mysql') {
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $raw = $this->bookingLockRead($pdo, $id, $driver);
            if (!$raw) {
                throw new InvalidArgumentException('Bokningen finns inte.');
            }
            $sets = $this->bookingPatchColumns($raw, $fields, $withEndsSort);
            foreach (flow_copy_columns('bookings') as $copyCol) {
                if (array_key_exists($copyCol, $sets) && !flow_copy_column_present($pdo, 'bookings', $copyCol)) {
                    unset($sets[$copyCol]);
                }
            }
            if (array_key_exists('heading', $fields) && FlowBookingRepository::headingPresent($pdo)) {
                $sets['heading'] = $fields['heading'];
            }
            if ($sets === []) {
                return flow_hydrate_booking($raw);
            }
            $expected = $raw['updated_at'] ?? null;
            if ($attempt === 0) {
                $race = $GLOBALS['_FLOW_BOOKING_SAVE_RACE'] ?? null;
                if (is_callable($race)) {
                    $race($pdo, $id);
                }
            }
            $this->bookingPatchWrite($pdo, $id, $sets, $expected);
            $fresh = $this->bookingRead($pdo, $id);
            if (is_array($fresh) && $this->bookingPatchLanded($fresh, $sets)) {
                return flow_hydrate_booking($fresh);
            }
        }
        throw new RuntimeException('Bokningen ändrades av någon annan. Försök igen.');
    }

    /** @return array<string, mixed>|null */
    private function bookingRead(PDO $pdo, int $id): ?array
    {
        return flow_booking_repository($pdo)->raw($id);
    }

    /** @return array<string, mixed>|null */
    private function bookingLockRead(PDO $pdo, int $id, string $driver): ?array
    {
        return flow_booking_repository($pdo)->lockRead($id, $driver);
    }

    /**
     * Kolumner anropet faktiskt skickade. Assignee-par och ends_sort följer med
     * när de fälten ingår, på samma sätt som en helradsskrivning normaliserade dem.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function bookingPatchColumns(array $raw, array $fields, bool $withEndsSort): array
    {
        $sets = [];
        foreach (['customer_id', 'customer_name', 'email', 'phone', 'address', 'notes', 'job_type', 'starts_at', 'ends_at', 'status'] as $col) {
            if (array_key_exists($col, $fields)) {
                $sets[$col] = $fields[$col];
            }
        }
        if (array_key_exists('company', $fields)) {
            $sets['company'] = flow_normalize_company($fields['company']) ?? flow_company_fallback();
        }
        if (array_key_exists('updated_at', $fields)) {
            $sets['updated_at'] = $fields['updated_at'] ?? flow_now();
        }
        if (array_key_exists('contact_id', $fields)) {
            $contact = $fields['contact_id'];
            $sets['contact_id'] = $contact !== null && trim((string) $contact) !== '' ? trim((string) $contact) : null;
        }
        if (!function_exists('flow_contacts_copies_hold') && is_file(__DIR__ . '/contacts_copies.php')) {
            require_once __DIR__ . '/contacts_copies.php';
        }
        $linked = trim((string) ($sets['contact_id'] ?? $raw['contact_id'] ?? ''));
        if ($linked !== '' && function_exists('flow_contacts_copies_hold') && flow_contacts_copies_hold()) {
            foreach (['customer_name', 'email', 'phone', 'address'] as $col) {
                if (array_key_exists($col, $sets)) {
                    $sets[$col] = $col === 'customer_name' ? '' : null;
                }
            }
        }
        if (array_key_exists('assignee', $fields) || array_key_exists('assignees', $fields)) {
            $names = flow_assignees_from_row(array_merge($raw, $fields));
            $sets['assignee'] = flow_assignees_join($names);
            $sets['assignees'] = flow_assignees_json($names);
        }
        if ($withEndsSort && (array_key_exists('starts_at', $fields) || array_key_exists('ends_at', $fields)) && function_exists('flow_booking_ends_sort_value')) {
            $starts = array_key_exists('starts_at', $fields) ? $fields['starts_at'] : ($raw['starts_at'] ?? null);
            $ends = array_key_exists('ends_at', $fields) ? $fields['ends_at'] : ($raw['ends_at'] ?? null);
            $sets['ends_sort'] = flow_booking_ends_sort_value(
                $ends === null ? null : (string) $ends,
                $starts === null ? null : (string) $starts
            );
        }

        return $sets;
    }

    /**
     * @param array<string, mixed> $sets
     */
    private function bookingPatchWrite(PDO $pdo, int $id, array $sets, mixed $expected): void
    {
        flow_booking_repository($pdo)->patch($id, $sets, $expected);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $sets
     */
    private function bookingPatchLanded(array $raw, array $sets): bool
    {
        foreach ($sets as $col => $value) {
            $actual = array_key_exists($col, $raw) ? $raw[$col] : null;
            if ($value === null) {
                if ($actual !== null) {
                    return false;
                }
                continue;
            }
            if ($actual === null || (string) $actual !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    public function setting(string $key, ?string $default = null): ?string
    {
        $col = flow_driver() === 'mysql' ? '`key`' : 'key';
        $stmt = $this->pdo()->prepare('SELECT value FROM settings WHERE ' . $col . ' = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetchColumn();
        if ($row === false) {
            return $default;
        }
        return (string) $row;
    }

    public function setSetting(string $key, string $value): void
    {
        if (flow_driver() === 'mysql') {
            $sql = 'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)';
        } else {
            $sql = 'INSERT INTO settings ("key", value) VALUES (?, ?) ON CONFLICT("key") DO UPDATE SET value = excluded.value';
        }
        $pdo = $this->pdo();
        $pdo->prepare($sql)->execute([$key, $value]);
        if (function_exists('flow_settings_cache_store')) {
            flow_settings_cache_store($pdo, flow_driver(), $key, $value);
        }
    }

    private function defaultListId(): int
    {
        // Listan är per kund (fas 4): minnet gäller bara den kund som läste den.
        if ($this->defaultListId !== null && $this->defaultListId > 0 && $this->defaultListTenant === flow_tenant_param()) {
            return $this->defaultListId;
        }
        $this->defaultListTenant = flow_tenant_param();
        $id = ReminderRepository::query($this->pdo(), 'r757afa825b')->fetchColumn();
        if ($id) {
            $this->defaultListId = (int) $id;
            return $this->defaultListId;
        }
        $this->defaultListId = flow_reminder_list_insert_id($this->pdo(), 'Påminnelser', flow_now());
        if ($this->defaultListId <= 0) {
            throw new RuntimeException('Påminnelselistan gick inte att spara (inget id).');
        }

        return $this->defaultListId;
    }
}
