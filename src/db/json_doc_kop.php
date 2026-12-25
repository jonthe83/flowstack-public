<?php

declare(strict_types=1);

/**
 * JSON-dokument i SQL, köp (purchases) och import av JSON-rester.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_ensure_json_doc_tables(PDO $pdo, string $driver): void
{
    flow_order_repository()->createPurchasesDocumentTable($pdo, $driver);
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS json_docs (
                doc_key VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (doc_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, $driver, ['json_docs']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS json_docs (
            doc_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )'
    );
    flow_ensure_tenant_indexes($pdo, $driver, ['json_docs']);
}

function flow_sql_store_pdo(): ?PDO
{
    if (flow_driver() !== 'mysql') {
        return null;
    }
    try {
        $store = flow_store();
        return $store instanceof FlowPdoStore ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

function flow_sql_doc_get(PDO $pdo, string $key): ?array
{
    $docs = flow_pdo_cache('sql_doc');
    $mine = $docs[$pdo] ?? [];
    $ck = flow_tenant_param() . "\0" . $key; // fas 4: minnet per kund
    if (array_key_exists($ck, $mine)) {
        $hit = $mine[$ck];

        return is_array($hit) ? $hit : null;
    }
    $raw = flow_json_doc_raw($pdo, $key);
    $data = null;
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        $data = is_array($decoded) ? $decoded : null;
    }
    $mine[$ck] = $data;
    $docs[$pdo] = $mine;

    return $data;
}

/** Läser en rad för aktuell kund (false om den saknas). $tbl kommer från flow_kt_name, aldrig från indata. */
function flow_json_doc_select(PDO $pdo, string $tbl, string $key): mixed
{
    $sql = 'SELECT payload FROM ' . $tbl . ' WHERE tenant_id = ? AND doc_key = ?';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([flow_tenant_param(), $key]);

    return $stmt->fetchColumn();
}

/** Finns gamla json_docs? Cachas per anslutning i kt_has (tömmer med flow_kt_reset), så högst en katalogfråga. */
function flow_json_doc_old_exists(PDO $pdo): bool
{
    $has = flow_pdo_cache('kt_has');
    if (!isset($has[$pdo]['json_docs_old'])) {
        $row = $has[$pdo] ?? [];
        $row['json_docs_old'] = flow_table_exists($pdo, 'json_docs');
        $has[$pdo] = $row;
    }

    return $has[$pdo]['json_docs_old'];
}

/**
 * Kundisolation: kundens dokument ligger i json_docs_t (nyckel tenant_id + doc_key). Läsreserv under backfill-fönstret: saknas
 * raden i _t läses gamla json_docs med SAMMA tenant_id, aldrig en annan kunds rad. Returnerar false när raden saknas helt.
 */
function flow_json_doc_raw(PDO $pdo, string $key): mixed
{
    $tbl = flow_kt_name('json_docs', $pdo);
    $raw = flow_json_doc_select($pdo, $tbl, $key);
    if ($raw === false && $tbl === 'json_docs_t' && flow_json_doc_old_exists($pdo)) {
        $raw = flow_json_doc_select($pdo, 'json_docs', $key);
    }

    return $raw;
}

/** Finns kundens rad? Hämtar ingen payload. $tbl kommer från flow_kt_name, aldrig från indata. */
function flow_json_doc_present(PDO $pdo, string $tbl, string $key): bool
{
    $sql = 'SELECT 1 FROM ' . $tbl . ' WHERE tenant_id = ? AND doc_key = ? LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([flow_tenant_param(), $key]);

    return $stmt->fetchColumn() !== false;
}

/** Vilken tabell håller kundens rad för $key (för JSON_TABLE-frågor): _t om raden finns där, annars gamla om den finns där. */
function flow_json_doc_table_for_key(PDO $pdo, string $key): string
{
    $tbl = flow_kt_name('json_docs', $pdo);
    if ($tbl === 'json_docs_t' && !flow_json_doc_present($pdo, $tbl, $key) && flow_json_doc_old_exists($pdo)
        && flow_json_doc_present($pdo, 'json_docs', $key)) {
        return 'json_docs';
    }

    return $tbl;
}

function flow_json_doc_upsert(PDO $pdo, string $tbl, string $key, string $json, string $at): void
{
    $insert = 'INSERT INTO ' . $tbl . ' (tenant_id, doc_key, payload, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
    if (flow_driver() === 'mysql') {
        $sql = $insert . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)';
    } else {
        $target = $tbl === 'json_docs' ? 'doc_key' : 'tenant_id, doc_key';
        $sql = $insert . ' ON CONFLICT(' . $target . ') DO UPDATE SET payload = excluded.payload, updated_at = excluded.updated_at';
    }
    // I gamla json_docs är doc_key global: en annan kunds rad ger nyckelfel, aldrig överskrivning.
    flow_tenant_upsert($pdo, $tbl, ['doc_key' => $key], $insert, $sql, [$key, $json, $at]);
}

/** Skriver till json_docs_t och speglar best-effort till gamla json_docs (återgång till äldre kod). Nyckelkrock i gamla nekas tyst. */
function flow_json_doc_write(PDO $pdo, string $key, string $json, string $at): void
{
    $tbl = flow_kt_name('json_docs', $pdo);
    flow_json_doc_upsert($pdo, $tbl, $key, $json, $at);
    if ($tbl !== 'json_docs_t' || !flow_json_doc_old_exists($pdo)) {
        return;
    }
    try {
        flow_json_doc_upsert($pdo, 'json_docs', $key, $json, $at);
    } catch (PDOException) {
        // annan kunds nyckel i gamla tabellen: _t har raden
    }
}

/** Raderar kundens rad (bara egen tenant_id) i både json_docs_t och gamla json_docs. */
function flow_json_doc_delete(PDO $pdo, string $key): void
{
    $tbl = flow_kt_name('json_docs', $pdo);
    foreach (array_unique([$tbl, 'json_docs']) as $t) {
        if ($t !== $tbl && !flow_json_doc_old_exists($pdo)) {
            continue;
        }
        $sql = 'DELETE FROM ' . $t . ' WHERE tenant_id = ? AND doc_key = ?';
        $pdo->prepare($sql)->execute([flow_tenant_param(), $key]);
    }
    $docs = flow_pdo_cache('sql_doc');
    $mine = $docs[$pdo] ?? [];
    unset($mine[flow_tenant_param() . "\0" . $key]);
    $docs[$pdo] = $mine;
}

function flow_sql_doc_put(PDO $pdo, string $key, array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return;
    }
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    flow_json_doc_write($pdo, $key, $json, $at);
    $docs = flow_pdo_cache('sql_doc');
    $mine = $docs[$pdo] ?? [];
    $mine[flow_tenant_param() . "\0" . $key] = $data;
    $docs[$pdo] = $mine;
}

function flow_sql_purchases_decode(mixed $reminderId, mixed $payload): ?array
{
    $data = json_decode((string) $payload, true);
    if (!is_array($data)) {
        return null;
    }
    $id = (int) ($reminderId ?? $data['reminder_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $data['reminder_id'] = $id;
    return $data;
}

function flow_sql_purchases_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function flow_sql_purchases_load(PDO $pdo): array
{
    return flow_order_repository()->loadAll($pdo);
}


/**
 * Kolumnerna listan filtrerar på. company/klart skrivs vid varje sparning
 * så Ordrar inte behöver läsa hela payload-tabellen.
 *
 * @param array<string, mixed> $row
 * @return array{company:string,kind:?string,seller:?string,klart:int,created_at:?string}
 */
function flow_sql_purchases_index_values(array $row): array
{
    $company = '';
    if (function_exists('flow_normalize_company')) {
        $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
    } elseif (is_string($row['company'] ?? null) && trim((string) $row['company']) !== '') {
        $company = strtolower(trim((string) $row['company']));
    }
    $cut = static function (string $s): string {
        return function_exists('mb_substr') ? mb_substr($s, 0, 64) : substr($s, 0, 64);
    };
    $kind = trim((string) ($row['kind'] ?? ''));
    $seller = trim((string) ($row['seller'] ?? $row['person'] ?? ''));
    $klart = 0;
    if (function_exists('flow_ordrar_allt_klart')) {
        $klart = flow_ordrar_allt_klart($row) ? 1 : 0;
    } elseif (!empty($row['allt_klart']) || trim((string) ($row['closed_at'] ?? '')) !== '') {
        $klart = 1;
    }
    $created = trim((string) ($row['created_at'] ?? ''));

    return [
        'company' => $cut($company),
        'kind' => $kind === '' ? null : $cut($kind),
        'seller' => $seller === '' ? null : $cut($seller),
        'klart' => $klart,
        'created_at' => $created === '' ? null : $created,
    ];
}

/**
 * purchases utan list_json (och ibland utan company). Sidan läser payload
 * och filtrerar i PHP. Tick lägger till kolumnen. Ingen ALTER här.
 *
 * @return list<array<string, mixed>>
 */
function flow_sql_purchases_list_from_payload(PDO $pdo, string $company, bool $klart, ?int $limit, int $offset, ?string $kind): array
{
    return flow_order_repository()->listFromPayload($pdo, $company, $klart, $limit, $offset, $kind);
}


/**
 * Bolag och Allt klart i SQL. Sidan läser bara flaggorna. Tick fyller
 * company och list_json. Innan indexflaggan är ok ligger predikatet kvar med
 * «OR company IS NULL», så en ofylld rad inte försvinner.
 *
 * Tavlan läser list_json så fort någon rad i urvalet har den, även innan
 * purchases_list_json_v1 är ok. Tom list_json faller tillbaka till payload
 * för just den raden, i en följdfråga. Finns ingen list_json alls läses
 * payload som tidigare, i ett svep. Öppnad order läser alltid payload.
 *
 * $limit och $offset skär sidan i SQL. Anroparen får bara använda dem när
 * ordningen är created_at (Allt klart utan person-, produkt-, chip- eller
 * sökfilter). Öppna ordrar sorteras på installationsdag i PHP och begränsas
 * inte här.
 *
 * @return list<array<string, mixed>>
 */
function flow_sql_purchases_list(PDO $pdo, string $company, bool $klart, ?int $limit = null, int $offset = 0, ?string $kind = null): array
{
    return flow_order_repository()->listRows($pdo, $company, $klart, $limit, $offset, $kind);
}


function flow_sql_purchases_get(PDO $pdo, int $reminderId): ?array
{
    return flow_order_repository()->get($pdo, $reminderId);
}


/** Samma predikat som listan. Används för Allt klart-sidans antal. */
function flow_sql_purchases_list_count(PDO $pdo, string $company, bool $klart): int
{
    return flow_order_repository()->listCount($pdo, $company, $klart);
}


/**
 * Tick-markör i urvalet. Då kan LIMIT tappa en riktig rad, så sidan läser
 * hela list_json-urvalet i stället.
 */
function flow_sql_purchases_has_list_skip(PDO $pdo, string $company, bool $klart): bool
{
    return flow_order_repository()->hasListSkip($pdo, $company, $klart);
}


function flow_sql_purchases_contact_column(array $row): string
{
    $id = trim((string) ($row['contact_id'] ?? ''));

    return mb_substr($id, 0, 64);
}

/**
 * Lägger bara inkommande fält ovanpå den låsta raden.
 * Fält som anropet inte skickar med lämnas kvar.
 *
 * @param array<string, mixed> $current
 * @param array<string, mixed> $incoming
 * @return array<string, mixed>
 */
function flow_sql_purchases_merge_fields(array $current, array $incoming): array
{
    $merged = $current;
    foreach ($incoming as $key => $value) {
        if ($key === 'reminder_id') {
            continue;
        }
        if ($key === 'snapshots' && is_array($value)) {
            $prior = is_array($current['snapshots'] ?? null) ? $current['snapshots'] : [];
            $bag = function_exists('flow_snapshots_overlay_types')
                ? flow_snapshots_overlay_types($prior, $value)
                : $value;
            if ($bag === []) {
                unset($merged['snapshots']);
            } else {
                $merged['snapshots'] = $bag;
            }
            continue;
        }
        if (!array_key_exists($key, $current) || $current[$key] !== $value) {
            $merged[$key] = $value;
        }
    }
    $merged['reminder_id'] = (int) ($incoming['reminder_id'] ?? $current['reminder_id'] ?? 0);

    return $merged;
}

/** @return array<string, mixed>|null */
function flow_sql_purchases_lock_row(PDO $pdo, int $id): ?array
{
    return flow_order_repository()->lockRow($pdo, $id);
}


/**
 * Tavlan. Tunga fält stannar i payload. Samma urval som flow_ordrar_board_record
 * när den finns, så #921 kan läsa list_json utan att sparningen saknar kolumnen.
 *
 * @param array<string, mixed> $row
 */
function flow_sql_purchases_list_json(array $row): string
{
    if (function_exists('flow_ordrar_board_record')) {
        $source = flow_ordrar_board_record($row);
    } else {
        $drop = [
            'install_note' => true,
            'install_note_rev' => true,
            'note' => true,
            'notes' => true,
            'lookup' => true,
            'lookup_raw' => true,
            'raw' => true,
            'html' => true,
            'body' => true,
            'message' => true,
            'pdf' => true,
            'base64' => true,
        ];
        $source = [];
        foreach ($row as $key => $value) {
            $name = (string) $key;
            if (isset($drop[$name]) || str_ends_with($name, '_raw') || str_ends_with($name, '_html') || str_ends_with($name, '_pdf') || str_ends_with($name, '_body')) {
                continue;
            }
            $source[$key] = $value;
        }
        $source['reminder_id'] = (int) ($row['reminder_id'] ?? 0);
    }
    $json = json_encode($source, JSON_UNESCAPED_UNICODE);

    return is_string($json) ? $json : '{}';
}

/** @param array<string, mixed> $row */
function flow_sql_purchases_store_row(PDO $pdo, array $row, bool $exists): void
{
    flow_order_repository()->storeRow($pdo, $row, $exists);
}


/**
 * Skriver en order i en transaktion. Raden låses med SELECT … FOR UPDATE
 * (SQLite tar skrivlåset först). Bara fält som skiljer sig läggs på den
 * låsta raden, så ett annat fält från Fortnox, webbshop eller UI blir kvar.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_sql_purchases_put(PDO $pdo, array $row): array
{
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0) {
        return $row;
    }
    if (!function_exists('flow_purchases_store_ensure')) {
        require_once dirname(__DIR__) . '/purchase_store.php';
    }
    // Tenant utan Flows Inköp-modul: kärnans kopia (af_*) kör ingen schemaändring, tabellen ägs av migreringen.
    if (function_exists('flow_purchases_store_ensure') && (!function_exists('flow_pdo_tx_busy') || !flow_pdo_tx_busy($pdo))) {
        flow_purchases_store_ensure($pdo);
    }
    if (!flow_sql_purchases_is_mysql($pdo)) {
        flow_order_repository()->sqliteBusyTimeout($pdo);
    }
    if (!function_exists('flow_idnr_normalize_row')) {
        require_once dirname(__DIR__) . '/idnr.php';
    }
    $row = flow_idnr_normalize_row($row);
    $row['reminder_id'] = $id;

    $saved = flow_pdo_transaction($pdo, static function (PDO $pdo) use ($row, $id): array {
        $current = flow_sql_purchases_lock_row($pdo, $id);
        $merged = flow_sql_purchases_merge_fields(is_array($current) ? $current : [], $row);
        $merged['reminder_id'] = $id;
        $merged = flow_idnr_normalize_row($merged);
        if (function_exists('flow_contacts_sole_order_strip_customer')) {
            $merged = flow_contacts_sole_order_strip_customer($merged);
        }
        flow_sql_purchases_store_row($pdo, $merged, is_array($current));

        return $merged;
    });
    flow_ordrar_board_cache_drop();

    return $saved;
}

/** Tavlan cachar formade rader. Ett sparande gör cachen ogiltig. */
function flow_ordrar_board_cache_drop(): void
{
    $GLOBALS['_FLOW_ORDRAR_VISIBLE'] = [];
    unset($GLOBALS['_FLOW_ORDRAR_STAMP'], $GLOBALS['_FLOW_ORDRAR_NAME_STASH']);
    foreach (glob(sys_get_temp_dir() . '/flow-ordrar-vis-*.ser') ?: [] as $file) {
        if (is_string($file) && is_file($file)) {
            @unlink($file);
        }
    }
}

/**
 * Läser en rad med radlås, ändrar den och skriver tillbaka samma reminder_id.
 * Saknad rad skapas inte. Mutator som returnerar null lämnar raden orörd.
 *
 * @param callable(array<string, mixed>): ?array $mutator
 * @return array<string, mixed>|null
 */
function flow_sql_purchases_patch(PDO $pdo, int $reminderId, callable $mutator): ?array
{
    return flow_order_repository()->patch($pdo, $reminderId, $mutator);
}


function flow_sql_purchases_delete(PDO $pdo, int $reminderId): void
{
    flow_order_repository()->deleteRow($pdo, $reminderId);
}


function flow_mysql_import_json_leftovers(PDO $pdo, bool $explicit = false): void
{
    if (!$explicit) {
        return;
    }
    if (flow_driver() !== 'mysql') {
        return;
    }
    try {
        $done = $pdo->query("SELECT value FROM settings WHERE `key` = 'json_import_done'")->fetchColumn();
        if ($done === '1') {
            return;
        }
    } catch (Throwable) {
        return;
    }
    try {
        flow_mysql_import_store_json($pdo);
        flow_mysql_import_purchases_json($pdo);
        flow_mysql_import_calendar_log_json($pdo);
        if (flow_driver() === 'mysql') {
            $sql = 'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)';
        } else {
            $sql = 'INSERT INTO settings ("key", value) VALUES (?, ?) ON CONFLICT("key") DO UPDATE SET value = excluded.value';
        }
        $pdo->prepare($sql)->execute(['json_import_done', '1']);
        if (function_exists('flow_settings_cache_store')) {
            flow_settings_cache_store($pdo, 'mysql', 'json_import_done', '1');
        }
    } catch (Throwable) {
        // Import får inte ta ner sajten.
    }
}

function flow_mysql_import_store_json(PDO $pdo): void
{
    $path = function_exists('flow_json_path') ? flow_json_path() : '';
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        return;
    }
    $haveCustomers = [];
    // Läser via förrådet (customers_t med reserv mot gamla customers). Insert nedan går bara till gamla customers (engångsimport,
    // kund 1, explicit id): CustomerRepository::allocateId lägger nya id över MAX i båda tabellerna, så id:t krockar aldrig, och
    // läsreserven hittar raden i customers.
    foreach ((new CustomerRepository($pdo))->snapshotRows() as $row) {
        $haveCustomers[(int) $row['id']] = true;
        $haveCustomers['name:' . (string) $row['name']] = (int) $row['id'];
    }
    // Fas 4: store.json är flows fil (tenant 1). En annan kund får inte flows kunder.
    foreach (flow_tenant_param() === 1 ? $data['customers'] ?? [] : [] as $customer) {
        if (!is_array($customer)) {
            continue;
        }
        $id = (int) ($customer['id'] ?? 0);
        $name = trim((string) ($customer['name'] ?? ''));
        $created = trim((string) ($customer['created_at'] ?? ''));
        if ($id <= 0 || $name === '') {
            continue;
        }
        if (!empty($haveCustomers[$id]) || isset($haveCustomers['name:' . $name])) {
            continue;
        }
        $pdo->prepare('INSERT INTO customers (tenant_id, id, name, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)')
            ->execute([$id, $name, $created !== '' ? $created : date('Y-m-d H:i:s')]);
        $haveCustomers[$id] = true;
        $haveCustomers['name:' . $name] = $id;
    }
    $haveBookings = [];
    foreach (flow_booking_repository($pdo)->allIds() as $bookingId) {
        $haveBookings[$bookingId] = true;
    }
    $maxId = 0;
    foreach ($data['bookings'] ?? [] as $booking) {
        if (!is_array($booking)) {
            continue;
        }
        $id = (int) ($booking['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $contactId = trim((string) ($booking['contact_id'] ?? ''));
        $contactId = $contactId !== '' ? $contactId : null;
        if (!empty($haveBookings[$id])) {
            if ($contactId !== null) {
                flow_booking_repository($pdo)->setContactIfEmpty($id, $contactId);
            }
            continue;
        }
        $names = function_exists('flow_parse_assignees')
            ? flow_parse_assignees($booking['assignees'] ?? $booking['assignee'] ?? [])
            : [];
        $assignee = $names !== []
            ? (function_exists('flow_assignees_join') ? flow_assignees_join($names) : implode(', ', $names))
            : trim((string) ($booking['assignee'] ?? ''));
        $assignees = function_exists('flow_assignees_json') ? flow_assignees_json($names) : json_encode($names);
        $importValues = [
            $id,
            (int) ($booking['customer_id'] ?? 0) ?: 1,
            (string) ($booking['customer_name'] ?? ''),
            $booking['email'] ?? null,
            $booking['phone'] ?? null,
            $booking['address'] ?? null,
            $booking['notes'] ?? null,
            $assignee,
            $assignees,
            function_exists('flow_normalize_company')
                ? (flow_normalize_company($booking['company'] ?? null) ?? flow_company_fallback())
                : '',
            $booking['job_type'] ?? null,
            (string) ($booking['starts_at'] ?? ''),
            (string) ($booking['ends_at'] ?? ''),
            (string) ($booking['status'] ?? 'booked'),
            $contactId,
            (string) ($booking['created_at'] ?? date('Y-m-d H:i:s')),
            (string) ($booking['updated_at'] ?? date('Y-m-d H:i:s')),
        ];
        $importCols = 'id, customer_id, customer_name, email, phone, address, notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at';
        $importMarks = '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?';
        if (flow_booking_ends_sort_column($pdo)) {
            $importCols .= ', ends_sort';
            $importMarks .= ', ?';
            $importValues[] = flow_booking_ends_sort_value((string) ($booking['ends_at'] ?? ''), (string) ($booking['starts_at'] ?? ''));
        }
        [$importList, $importValues] = flow_copy_filter_write($pdo, 'bookings', array_map('trim', explode(',', $importCols)), $importValues);
        flow_booking_repository($pdo)->insertNamed($importList, $importValues);
        $haveBookings[$id] = true;
        if ($id > $maxId) {
            $maxId = $id;
        }
    }
    if ($maxId > 0 && flow_driver() === 'mysql') {
        flow_booking_repository($pdo)->bumpAutoIncrement($maxId + 1);
    }
}

function flow_mysql_import_purchases_json(PDO $pdo): void
{
    unset($pdo);
}

function flow_mysql_import_calendar_log_json(PDO $pdo): void
{
    if (flow_sql_doc_get($pdo, 'calendar_log') !== null) {
        return;
    }
    $path = function_exists('flow_calendar_log_path') ? flow_calendar_log_path() : '';
    if ($path === '' || !empty($GLOBALS['_FLOW_CALENDAR_LOG_PATH']) || !is_file($path)) {
        return;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        return;
    }
    flow_sql_doc_put($pdo, 'calendar_log', $data);
}
