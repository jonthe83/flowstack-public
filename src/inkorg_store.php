<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/inkorg_trace.php';
require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';

/**
 * Inkorg meddelanden, anteckningar och trådar i SQL.
 * Flaggan inkorg_storage är av (json) tills inbox.sql_cutover.
 * Anteckningar är rader med internal_note eller hs_thread_type=note.
 */

const FLOW_INKORG_STORAGE_KEY = 'inkorg_storage';
const FLOW_INKORG_MIGRATE_DEFAULT_BATCH = 500;

/** Kötal via genererade kolumner (status, assignee, deleted, list_open, hs_import, json_email). På som standard när kolumnerna finns; env FLOW_INKORG_JSON_COLS eller config inkorg_json_cols = false stänger av. Sök styrs inte här. */
function flow_inkorg_json_cols_flag(): bool
{
    return flow_inkorg_env_config_flag('_FLOW_INKORG_JSON_COLS', 'FLOW_INKORG_JSON_COLS', 'inkorg_json_cols', true);
}

/** Historik-sök via search_text. Av som standard, även när kökolumnerna är på. Env FLOW_INKORG_SEARCH_COLS eller config inkorg_search_cols. */
function flow_inkorg_search_cols_flag(): bool
{
    return flow_inkorg_env_config_flag('_FLOW_INKORG_SEARCH_COLS', 'FLOW_INKORG_SEARCH_COLS', 'inkorg_search_cols');
}

/**
 * Samma läsning för båda flaggorna: global, sedan env, sedan config. Tom env hoppas över. Av om inget är satt.
 */
function flow_inkorg_env_config_flag(string $globalKey, string $envKey, string $configKey, bool $default = false): bool
{
    if (array_key_exists($globalKey, $GLOBALS)) {
        return !empty($GLOBALS[$globalKey]);
    }
    $env = getenv($envKey);
    if ($env === false || $env === '') {
        $env = (string) ($_ENV[$envKey] ?? '');
    }
    $env = strtolower(trim((string) $env));
    if ($env === '1' || $env === 'true' || $env === 'on') {
        return true;
    }
    if ($env === '0' || $env === 'false' || $env === 'off') {
        return false;
    }
    if (function_exists('flow_config')) {
        $cfg = flow_config();
        if (array_key_exists($configKey, $cfg)) {
            return !empty($cfg[$configKey]);
        }
    }

    return $default;
}

function flow_inkorg_storage_mode(): string
{
    $legacy = 'json';
    $pdo = flow_inkorg_store_pdo();
    $settings = '';
    $fileFlag = '';
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $settings = (string) flow_settings_value($pdo, $driver, FLOW_INKORG_STORAGE_KEY);
        $legacy = $settings === 'sql' ? 'sql' : 'json';
    }
    if (function_exists('flow_cutover_storage_file')) {
        $file = flow_cutover_storage_file(FLOW_INKORG_STORAGE_KEY);
        if ($file === 'sql' || $file === 'json') {
            $legacy = $file;
            $fileFlag = $file;
        }
    }
    $mode = function_exists('flow_data_storage') ? flow_data_storage('inbox', $legacy) : $legacy;
    // inkorg_storage=sql är inkorgens eget SQL-läge. En json-typlista får inte dölja den.
    // DATA_BACKEND=json är fortfarande återställningen till JSON.
    if ($legacy === 'sql' && $mode !== 'sql') {
        $rollback = function_exists('flow_data_backend_explicit')
            && flow_data_backend_explicit()
            && function_exists('flow_data_backend')
            && flow_data_backend() === 'json';
        if (!$rollback) {
            $mode = 'sql';
        }
    }
    if (!empty($GLOBALS['_FLOW_INKORG_TRACE']) || flow_inkorg_trace_candidate()) {
        $pdoState = $pdo instanceof PDO ? 'ok' : (string) ($GLOBALS['_FLOW_INKORG_TRACE_PDO_STATE'] ?? 'null');
        flow_inkorg_trace_mode($pdoState, $settings, $fileFlag, (string) $mode);
    }

    return $mode;
}

function flow_inkorg_store_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
        if (!$store instanceof FlowPdoStore) {
            $GLOBALS['_FLOW_INKORG_TRACE_PDO_STATE'] = 'not_pdo';
            if (flow_inkorg_trace_candidate()) {
                flow_inkorg_trace_event('store_pdo.not_pdo', null, ['store' => is_object($store) ? get_class($store) : gettype($store)]);
            }

            return null;
        }
        unset($GLOBALS['_FLOW_INKORG_TRACE_PDO_STATE']);

        return $store->pdo();
    } catch (Throwable $e) {
        $GLOBALS['_FLOW_INKORG_TRACE_PDO_STATE'] = 'throw';
        flow_inkorg_trace_event('store_pdo.catch', $e);

        return null;
    }
}

function flow_inkorg_use_sql(): bool
{
    return flow_inkorg_storage_mode() === 'sql';
}

function flow_inkorg_writes_sql_only(): bool
{
    return flow_inkorg_use_sql();
}

/** Kolumnen list_status: raderad, annars lagrad status. Tom status är öppen. */
function flow_inkorg_list_row_status(array $row): string
{
    if (!empty($row['deleted'])) {
        return 'deleted';
    }
    $status = trim((string) ($row['status'] ?? ''));

    return mb_substr($status === '' ? 'open' : $status, 0, 32);
}

function flow_inkorg_row_is_note(array $row): bool
{
    if (!empty($row['internal_note'])) {
        return true;
    }
    return (string) ($row['hs_thread_type'] ?? '') === 'note';
}

function flow_inkorg_sql_datetime(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}

/** @param array<string, mixed> $row */
function flow_inkorg_message_index_fields(array $row): array
{
    // Skräppost matchas aldrig på avsändaradressen (kundhistorik, «kunden har svarat»): adressen kan vara förfalskad.
    $from = empty($row['junk']) ? mb_strtolower(trim((string) ($row['from'] ?? '')), 'UTF-8') : '';
    return [
        'thread_id' => mb_substr(trim((string) ($row['thread_id'] ?? ($row['id'] ?? ''))), 0, 191),
        'received_at' => flow_inkorg_sql_datetime((string) ($row['received_at'] ?? '')),
        'from_addr' => mb_substr($from, 0, 191),
        'is_note' => flow_inkorg_row_is_note($row) ? 1 : 0,
    ];
}

/** @param array<string, mixed> $row */
function flow_inkorg_thread_index_fields(array $row): array
{
    $status = trim((string) ($row['status'] ?? 'open'));
    if ($status === '') {
        $status = 'open';
    }
    return [
        'status' => mb_substr($status, 0, 32),
        'updated_at' => flow_inkorg_sql_datetime((string) ($row['updated_at'] ?? ($row['created_at'] ?? ''))),
    ];
}

/**
 * @return array{ok:bool,error?:string,messages:list<array<string,mixed>>,threads:array<string,array<string,mixed>>}
 */
function flow_inkorg_json_snapshot(): array
{
    return [
        'ok' => false,
        'error' => 'retired: SQL is sole source',
        'messages' => [],
        'threads' => [],
    ];
}

require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
require_once __DIR__ . '/Inbox/Repository/MessageRepository.php';
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

require_once __DIR__ . '/Inbox/Repository/InboxRepository.php';


function flow_inkorg_pdo_store(): ?FlowPdoInkorgStore
{
    static $store = null;
    if (!empty($GLOBALS['_FLOW_INKORG_PDO_DROP'])) {
        if ($store instanceof FlowPdoInkorgStore) {
            $store->disconnect();
        }
        $live = $GLOBALS['_FLOW_INKORG_SQL_LIVE'] ?? null;
        if ($live instanceof FlowPdoInkorgStore && $live !== $store) {
            $live->disconnect();
        }
        $store = null;
        unset($GLOBALS['_FLOW_INKORG_STORE'], $GLOBALS['_FLOW_INKORG_SIDE_WARM'], $GLOBALS['_FLOW_INKORG_SQL_LIVE']);
        $GLOBALS['_FLOW_INKORG_PDO_DROP'] = false;
        flow_inkorg_trace_event('pdo_store.drop');

        return null;
    }
    if (!flow_inkorg_use_sql()) {
        $store = null;
        return null;
    }
    if ($store instanceof FlowPdoInkorgStore) {
        $GLOBALS['_FLOW_INKORG_STORE'] = $store;
        if (function_exists('flow_inkorg_json_side_warm')) {
            flow_inkorg_json_side_warm();
        }

        return $store;
    }
    $pdo = flow_inkorg_store_pdo();
    if (!$pdo instanceof PDO) {
        flow_inkorg_trace_event('pdo_store.null_pdo', null, ['pdo' => (string) ($GLOBALS['_FLOW_INKORG_TRACE_PDO_STATE'] ?? 'null')]);

        return null;
    }
    $store = new FlowPdoInkorgStore($pdo);
    $GLOBALS['_FLOW_INKORG_STORE'] = $store;
    if (function_exists('flow_inkorg_json_side_warm')) {
        flow_inkorg_json_side_warm();
    }

    return $store;
}

/**
 * Jämför kötal och vyfilter med och utan kökolumner.
 *
 * @param list<string> $companies
 * @param list<array{0:string,1:array<string,mixed>}> $pending
 * @return array<string, mixed>
 */
function flow_inkorg_json_cols_compare(FlowPdoInkorgStore $store, array $companies, string $me, array $pending = []): array
{
    $ready = function_exists('flow_inkorg_list_json_cols_ready') && flow_inkorg_list_json_cols_ready($store->pdo());
    $out = [
        'ok' => true,
        'cols_ready' => $ready ? 1 : 0,
        'flag' => flow_inkorg_json_cols_flag() ? 1 : 0,
        'companies' => [],
        'diffs' => [],
    ];
    if ($pending === []) {
        $pending = [
            ['working', ['status' => ['open']]],
            ['deleted', ['deleted' => true]],
        ];
    }
    foreach ($companies as $company) {
        $company = (string) $company;
        if ($company === '') {
            continue;
        }
        $filters = [];
        foreach ($pending as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $filter = is_array($pair[1]) ? $pair[1] : [];
            if (!isset($filter['company'])) {
                $filter['company'] = $company;
            }
            $filters[] = [(string) $pair[0], $filter];
        }
        $store->setJsonColsOverride(false);
        $jsonQueue = $store->queueCounts($company, $me);
        $jsonViews = $store->countViewFilters($filters);
        $store->setJsonColsOverride(true);
        $colQueue = $store->queueCounts($company, $me);
        $colViews = $store->countViewFilters($filters);
        $store->setJsonColsOverride(null);
        $sameQueue = $jsonQueue === $colQueue;
        $sameViews = $jsonViews === $colViews;
        $row = [
            'company' => $company,
            'queue_json' => $jsonQueue,
            'queue_cols' => $colQueue,
            'views_json' => $jsonViews,
            'views_cols' => $colViews,
            'same' => $sameQueue && $sameViews,
        ];
        $out['companies'][] = $row;
        if (!$row['same']) {
            $out['ok'] = false;
            $out['diffs'][] = $row;
        }
    }

    return $out;
}

/**
 * Kökolumnernas läge. Skapar kolumnerna när anropet får DDL (tick, CLI).
 * Skriver inte om config-flaggan inkorg_json_cols.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_json_cols_report(PDO $pdo, string $driver): array
{
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_ensure_inkorg_tables')) {
        flow_ensure_inkorg_tables($pdo, $driver);
    }
    $ensured = function_exists('flow_inkorg_ensure_list_json_cols') && flow_inkorg_ensure_list_json_cols($pdo, $driver);
    $ready = function_exists('flow_inkorg_list_json_cols_ready') && flow_inkorg_list_json_cols_ready($pdo, $driver, true);
    $settings = function_exists('flow_settings_value') ? (string) (flow_settings_value($pdo, $driver, FLOW_INKORG_JSON_COLS_FLAG) ?? '') : '';
    $config = function_exists('flow_inkorg_json_cols_flag') && flow_inkorg_json_cols_flag();
    $out = [
        'ensured' => $ensured ? 1 : 0,
        'cols_ready' => $ready ? 1 : 0,
        'settings' => $settings,
        'config_flag' => $config ? 1 : 0,
        'driver' => $driver,
        'parity' => $driver === 'mysql' ? 'pending' : 'skip',
        'ok' => true,
        'diffs' => [],
    ];
    if ($driver !== 'mysql' || !$ready) {
        if ($driver === 'mysql' && !$ready) {
            $out['parity'] = 'not-ready';
            $out['ok'] = false;
        }

        return $out;
    }
    $store = $GLOBALS['_FLOW_INKORG_STORE'] ?? null;
    if (!$store instanceof FlowPdoInkorgStore || !$store->holdsPdo($pdo)) {
        $store = new FlowPdoInkorgStore($pdo);
    }
    $me = function_exists('flow_inkorg_scope_me_id') ? (string) flow_inkorg_scope_me_id() : '';
    $cmp = flow_inkorg_json_cols_compare($store, flow_company_scan_ids(), $me);
    $out['parity'] = !empty($cmp['ok']) ? 'match' : 'mismatch';
    $out['ok'] = !empty($cmp['ok']);
    $out['diffs'] = is_array($cmp['diffs'] ?? null) ? $cmp['diffs'] : [];
    $out['companies'] = is_array($cmp['companies'] ?? null) ? $cmp['companies'] : [];

    return $out;
}

/** Tömmer kö-cachen så nästa räkning läser raderna igen. */
function flow_inkorg_queue_counts_forget(PDO $pdo): void
{
    $live = $GLOBALS['_FLOW_INKORG_STORE'] ?? null;
    if ($live instanceof FlowPdoInkorgStore && method_exists($live, 'invalidateQueueCounts')) {
        $live->invalidateQueueCounts();

        return;
    }
    $next = 1;
    try {
        $raw = InboxRestRepository::countCachePayload($pdo, flow_tenant_settings_key('__qgen'));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $next = (int) ($data['n'] ?? 0) + 1;
        }
        $json = json_encode(['n' => $next], JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        InboxRestRepository::countCacheUpsert($pdo, $mysql, flow_tenant_settings_key('__qgen'), time(), $json);
        InboxRestRepository::countCacheDeleteLike($pdo, 'qcounts:%');
    } catch (Throwable) {
    }
    if (function_exists('apcu_store')) {
        apcu_store('flow_qc_gen', $next, 86400 * 30);
    }
}

function flow_inkorg_json_error_3141(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $native = (int) ($e->errorInfo[1] ?? 0);
    if ($native === 3141 || $native === 3140) {
        return true;
    }
    $code = (string) $e->getCode();
    if ($code === '3141' || $code === '22032') {
        return true;
    }
    $msg = $e->getMessage();

    return str_contains($msg, 'Invalid JSON') || str_contains($msg, 'malformed JSON');
}

function flow_inkorg_rev_pdo(): ?PDO
{
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $pdo) {
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    $live = $GLOBALS['_FLOW_INKORG_STORE'] ?? null;
    if ($live instanceof FlowPdoInkorgStore) {
        try {
            return $live->pdo();
        } catch (Throwable) {
            return null;
        }
    }

    return null;
}

/** @return array{__listrev: string, __hsrev: string} */
function flow_inkorg_rev_pair(PDO $pdo): array
{
    if (!flow_pdo_tx_busy($pdo)) {
        $id = spl_object_id($pdo);
        $memo = $GLOBALS['_FLOW_IX_REV_PAIR'][$id] ?? null;
        if (is_array($memo) && isset($memo['__listrev'], $memo['__hsrev'])) {
            return ['__listrev' => (string) $memo['__listrev'], '__hsrev' => (string) $memo['__hsrev']];
        }
    }
    try {
        $pair = InboxRestRepository::countCacheRevs($pdo);
    } catch (Throwable) {
        $pair = ['__listrev' => '0', '__hsrev' => '0'];
    }
    if (!flow_pdo_tx_busy($pdo)) {
        $GLOBALS['_FLOW_IX_REV_PAIR'][spl_object_id($pdo)] = $pair;
    }

    return $pair;
}

/**
 * Inkorgens minne som är nycklat på spl_object_id($pdo) (kö för listrättning, rev-höjning, rev-minnen). PHP återanvänder id:n,
 * så en ersatt/släppt anslutning eller ett tenantbyte får aldrig ärva dem. Utan $pdo töms allt. Släppt kö spåras (catch-upen tar den).
 */
function flow_inkorg_queue_drop(?PDO $pdo = null): void
{
    $maps = ['_FLOW_IX_LIST_PENDING', '_FLOW_IX_REV_PENDING', '_FLOW_IX_REV_PAIR', '_FLOW_IX_MSG_REV', '_FLOW_IX_THR_REV'];
    $dropped = false;
    if ($pdo === null) {
        $dropped = !empty($GLOBALS['_FLOW_IX_LIST_PENDING']);
        unset($GLOBALS['_FLOW_IX_LIST_FLUSHING']);
        foreach ($maps as $m) {
            unset($GLOBALS[$m]);
        }
    } else {
        $id = spl_object_id($pdo);
        $dropped = !empty($GLOBALS['_FLOW_IX_LIST_PENDING'][$id]);
        foreach ($maps as $m) {
            unset($GLOBALS[$m][$id]);
        }
    }
    if ($dropped) {
        flow_inkorg_trace_event('list_queue.dropped');
    }
}

/** Skrivningar i transaktionen höjs efter commit, inte medan raderna är låsta. */
function flow_inkorg_rev_after_close(PDO $pdo, bool $committed): void
{
    $id = spl_object_id($pdo);
    $pending = $GLOBALS['_FLOW_IX_REV_PENDING'][$id] ?? null;
    unset($GLOBALS['_FLOW_IX_REV_PENDING'][$id], $GLOBALS['_FLOW_IX_REV_SQL_BUMP']);
    if (!$committed) {
        unset($GLOBALS['_FLOW_IX_LIST_PENDING'][$id]);
    }
    if ($committed && is_array($pending) && $pending !== []) {
        if (flow_pdo_tx_busy($pdo)) {
            $GLOBALS['_FLOW_IX_REV_PENDING'][$id] = $pending;

            return;
        }
        foreach (array_keys($pending) as $which) {
            if (is_string($which)) {
                flow_inkorg_rev_bump($which);
            }
        }
    }
    flow_inkorg_list_after_commit($pdo);
}

/**
 * Listrader och stämpel som skrivningar i transaktionen inte fick rätta medan den var öppen (touchListThread köar tråd-id,
 * withListStampSync köar stämpelsättningen). Körs efter yttersta commit; en rollback tömmer kön. Fel stoppar aldrig commit.
 */
function flow_inkorg_list_after_commit(PDO $pdo): void
{
    $id = spl_object_id($pdo);
    $queued = $GLOBALS['_FLOW_IX_LIST_PENDING'][$id] ?? null;
    if (!is_array($queued) || flow_pdo_tx_busy($pdo) || !empty($GLOBALS['_FLOW_IX_LIST_FLUSHING'])) {
        return;
    }
    unset($GLOBALS['_FLOW_IX_LIST_PENDING'][$id]);
    // Körs ofta inne i flow_pdo_send_commit: COMMIT är redan skickat, så ett gone-fel här får inte tolkas som «commit okänd»
    // (flow_pdo_gone_retry). Flaggan sparas, töms under flushen och återställs efteråt. Ett gone-fel i flushen följer den vanliga
    // gone-vägen (flow_pdo_replace och kökasting), inte någon särskild skyddad väg.
    $committing = $GLOBALS['_FLOW_PDO_COMMITTING'] ?? null;
    unset($GLOBALS['_FLOW_PDO_COMMITTING']);
    $GLOBALS['_FLOW_IX_LIST_FLUSHING'] = true;
    try {
        $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
        if (!$store instanceof FlowPdoInkorgStore || $store->pdo() !== $pdo) {
            // En commit på en annan PDO än inkorgens butik: kön släpps, tickens catch-up tar rättningarna.
            flow_inkorg_trace_event('list_flush.other_pdo');

            return;
        }
        $store->flushPendingListTouches($queued);
    } catch (Throwable $e) {
        // catch-upen i tickens warm-steg tar det som blev kvar
        flow_inkorg_trace_event('list_flush.catch', $e);
    } finally {
        unset($GLOBALS['_FLOW_IX_LIST_FLUSHING']);
        if ($committing !== null) {
            $GLOBALS['_FLOW_PDO_COMMITTING'] = $committing;
        }
    }
}

function flow_inkorg_rev_bump(string $which): void
{
    if (!empty($GLOBALS['_FLOW_IX_REV_IN_BUMP'])) {
        return;
    }
    if ($which !== '__listrev' && $which !== '__hsrev') {
        return;
    }
    $pdo = flow_inkorg_rev_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    $id = spl_object_id($pdo);
    if (flow_pdo_tx_busy($pdo)) {
        $GLOBALS['_FLOW_IX_REV_PENDING'][$id][$which] = true;

        return;
    }
    $GLOBALS['_FLOW_IX_REV_IN_BUMP'] = true;
    try {
        $done = false;
        $last = null;
        for ($try = 0; $try < 2 && !$done; $try++) {
            try {
                if (!empty($GLOBALS['_FLOW_IX_REV_BUMP_FAIL'])) {
                    throw new RuntimeException('bump');
                }
                InboxRestRepository::countCacheBump($pdo, $which);
                $pair = InboxRestRepository::countCacheRevs($pdo);
                if (empty($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'])) {
                    try {
                        InboxRestRepository::countCacheDropOldResults($pdo, $pair['__listrev'], $pair['__hsrev']);
                    } catch (Throwable) {
                    }
                }
                unset($GLOBALS['_FLOW_IX_REV_PAIR'][$id], $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL']);
                if (function_exists('apcu_delete')) {
                    apcu_delete(flow_inkorg_result_off_key());
                }
                if ($which === '__listrev') {
                    $GLOBALS['_FLOW_IX_LIST_GEN'] = (int) ($GLOBALS['_FLOW_IX_LIST_GEN'] ?? 0) + 1;
                }
                if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_IX_WARM_DEFER'])) {
                    $GLOBALS['_FLOW_IX_REV_DIRTY'] = true;
                }
                $done = true;
            } catch (Throwable $e) {
                $last = $e;
            }
        }
        if (!$done) {
            error_log('inkorg rev: höjningen misslyckades' . ($last instanceof Throwable ? ' ' . $last::class : ''));
            $off = 60;
            $until = time() + $off;
            $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] = $until;
            if (function_exists('apcu_store')) {
                apcu_store(flow_inkorg_result_off_key(), $until, $off);
            }
            flow_inkorg_result_apcu_drop();
            unset($GLOBALS['_FLOW_IX_RESULT_MEM']);
            try {
                InboxRestRepository::countCacheDeleteKey($pdo, flow_tenant_settings_key('__ixr'));
                InboxRestRepository::countCacheDeleteLike($pdo, 'ixr:%');
            } catch (Throwable) {
            }
            $GLOBALS['_FLOW_IX_RESULT_SQL_ON'] = false;
        }
    } finally {
        unset($GLOBALS['_FLOW_IX_REV_IN_BUMP']);
    }
}

function flow_inkorg_listrev_touch(): void
{
    if (!empty($GLOBALS['_FLOW_IX_LISTREV_SKIP'])) {
        return;
    }
    if (!empty($GLOBALS['_FLOW_IX_REV_SQL_BUMP']['__listrev'])) {
        unset($GLOBALS['_FLOW_IX_REV_SQL_BUMP']['__listrev']);

        return;
    }
    flow_inkorg_rev_bump('__listrev');
}

function flow_inkorg_hsrev_touch(): void
{
    if (!empty($GLOBALS['_FLOW_IX_HSREV_SKIP'])) {
        return;
    }
    if (!empty($GLOBALS['_FLOW_IX_REV_SQL_BUMP']['__hsrev'])) {
        unset($GLOBALS['_FLOW_IX_REV_SQL_BUMP']['__hsrev']);

        return;
    }
    flow_inkorg_rev_bump('__hsrev');
}

function flow_inkorg_rev_note_sql(string $sql): void
{
    if (!empty($GLOBALS['_FLOW_IX_REV_IN_BUMP'])) {
        return;
    }
    $which = '';
    if (preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) === 1) {
        if (str_contains($sql, 'inkorg_messages')) {
            unset($GLOBALS['_FLOW_IX_MSG_REV']);
        }
        if (str_contains($sql, 'inkorg_threads')) {
            unset($GLOBALS['_FLOW_IX_THR_REV']);
        }
        if (str_contains($sql, 'inkorg_list')) {
            if (!empty($GLOBALS['_FLOW_IX_LISTREV_SKIP'])) {
                return;
            }
            $which = '__listrev';
        } elseif (str_contains($sql, 'flow_hs_import_index')) {
            if (!empty($GLOBALS['_FLOW_IX_HSREV_SKIP'])) {
                return;
            }
            $which = '__hsrev';
        }
    }
    if ($which === '') {
        return;
    }
    $GLOBALS['_FLOW_IX_REV_SQL_BUMP'][$which] = true;
    flow_inkorg_rev_bump($which);
}

/** @param array{__listrev: string, __hsrev: string} $pair */
function flow_inkorg_result_key(string $sql, array $args, array $pair): string
{
    $packed = json_encode([$sql, $args], JSON_UNESCAPED_UNICODE);
    $md = md5(is_string($packed) ? $packed : $sql);
    $tenant = function_exists('flow_tenant_param') ? (string) flow_tenant_param() : '0';

    return 'ixr:' . $tenant . ':' . $md . ':' . $pair['__listrev'] . ':' . $pair['__hsrev'];
}

/**
 * Skrivning utanför appen syns senast efter den här tiden (330 s).
 * Appens PDO bumpar rev vid INSERT, UPDATE, DELETE och REPLACE mot inkorg_list (listrev) och flow_hs_import_index (hsrev), så de syns direkt.
 * Utan den bumpen kan talen ligga kvar i upp till 330 s: direkt SQL i konsol eller import, satser som inte börjar med de fyra orden (TRUNCATE, DROP, ALTER, WITH UPDATE, inledande kommentar), en egen anslutning utanför appens wrapper (hs-arkivets fil, testverktygen parity och synthetic_load), samt skrivningar mot inkorg_threads eller inkorg_messages.
 */
function flow_inkorg_result_ttl(): int
{
    return 330;
}

function flow_inkorg_result_off_key(): string
{
    $tenant = function_exists('flow_tenant_param') ? (string) flow_tenant_param() : '0';

    return 'flow_ixr_off_' . $tenant;
}

/** APCu-talen lever TTL ut. Efter en misslyckad bump får de inte överleva 60 s-spärren. Av-nyckeln lämnas. */
function flow_inkorg_result_apcu_drop(): void
{
    if (!class_exists('APCUIterator')) {
        return;
    }
    $keys = [];
    try {
        foreach (new APCUIterator('/^flow_ixr_/', APC_ITER_KEY) as $item) {
            $key = is_array($item) ? (string) ($item['key'] ?? '') : '';
            if ($key !== '' && !str_starts_with($key, 'flow_ixr_off_')) {
                $keys[] = $key;
            }
        }
    } catch (Throwable) {
    }
    if (!function_exists('apcu_delete')) {
        return;
    }
    foreach ($keys as $key) {
        apcu_delete($key);
    }
}

function flow_inkorg_result_blocked(): bool
{
    if ((int) ($GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] ?? 0) > time()) {
        return true;
    }
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch(flow_inkorg_result_off_key(), $ok);
        if ($ok && (int) $hit > time()) {
            $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] = (int) $hit;

            return true;
        }
    }

    return false;
}

function flow_inkorg_result_read(PDO $pdo, string $key): mixed
{
    if (flow_inkorg_result_blocked() || !empty($GLOBALS['_FLOW_IX_WARM_REFRESH'])) {
        return null;
    }
    $fast = flow_inkorg_result_read_fast($key);
    if ($fast !== null) {
        return $fast['v'];
    }
    $now = time();
    $apcuKey = 'flow_ixr_' . $key;
    if (empty($GLOBALS['_FLOW_IX_RESULT_SQL_ON'])) {
        return null;
    }
    try {
        $row = InboxRestRepository::countCacheRow($pdo, mb_substr($key, 0, 191));
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    if ($now - (int) ($row['stored_at'] ?? 0) > flow_inkorg_result_ttl()) {
        return null;
    }
    $data = json_decode((string) ($row['payload'] ?? ''), true);
    if (!is_array($data) || empty($data['ok']) || !array_key_exists('v', $data)) {
        return null;
    }
    $GLOBALS['_FLOW_IX_RESULT_MEM'][$key] = ['ok' => 1, 'v' => $data['v'], 'at' => (int) ($row['stored_at'] ?? $now)];
    if (function_exists('apcu_store')) {
        apcu_store($apcuKey, ['ok' => 1, 'v' => $data['v'], 'at' => (int) ($row['stored_at'] ?? $now)], flow_inkorg_result_ttl());
    }

    return $data['v'];
}

/**
 * Ett svep för flera nycklar. Minnes- och APCu-träffar hoppar över SQL.
 *
 * @param list<string> $keys
 * @return array<string, mixed>
 */
function flow_inkorg_result_read_many(PDO $pdo, array $keys): array
{
    if (flow_inkorg_result_blocked() || !empty($GLOBALS['_FLOW_IX_WARM_REFRESH'])) {
        return [];
    }
    $out = [];
    $need = [];
    foreach ($keys as $key) {
        $hit = flow_inkorg_result_read_fast($key);
        if ($hit !== null) {
            $out[$key] = $hit['v'];
            continue;
        }
        $need[] = mb_substr($key, 0, 191);
    }
    if ($need === [] || empty($GLOBALS['_FLOW_IX_RESULT_SQL_ON'])) {
        return $out;
    }
    try {
        $now = time();
        foreach (InboxRestRepository::countCacheRows($pdo, $need) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($now - (int) ($row['stored_at'] ?? 0) > flow_inkorg_result_ttl()) {
                continue;
            }
            $data = json_decode((string) ($row['payload'] ?? ''), true);
            if (!is_array($data) || empty($data['ok']) || !array_key_exists('v', $data)) {
                continue;
            }
            $key = (string) ($row['cache_key'] ?? '');
            $GLOBALS['_FLOW_IX_RESULT_MEM'][$key] = ['ok' => 1, 'v' => $data['v'], 'at' => (int) ($row['stored_at'] ?? $now)];
            $out[$key] = $data['v'];
        }
    } catch (Throwable) {
    }

    return $out;
}

/** @return array{v:mixed}|null */
function flow_inkorg_result_read_fast(string $key): ?array
{
    if (flow_inkorg_result_blocked() || !empty($GLOBALS['_FLOW_IX_WARM_REFRESH'])) {
        return null;
    }
    $now = time();
    $mem = $GLOBALS['_FLOW_IX_RESULT_MEM'][$key] ?? null;
    if (is_array($mem) && !empty($mem['ok']) && $now - (int) ($mem['at'] ?? 0) <= flow_inkorg_result_ttl() && array_key_exists('v', $mem)) {
        return $mem;
    }
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch('flow_ixr_' . $key, $ok);
        if ($ok && is_array($hit) && !empty($hit['ok']) && $now - (int) ($hit['at'] ?? 0) <= flow_inkorg_result_ttl() && array_key_exists('v', $hit)) {
            return $hit;
        }
    }

    return null;
}

function flow_inkorg_result_write(PDO $pdo, string $key, mixed $value): void
{
    if (flow_inkorg_result_blocked() || flow_pdo_tx_busy($pdo)) {
        return;
    }
    $key = mb_substr($key, 0, 191);
    $payload = json_encode(['ok' => 1, 'v' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
        return;
    }
    $now = time();
    $GLOBALS['_FLOW_IX_RESULT_MEM'][$key] = ['ok' => 1, 'v' => $value, 'at' => $now];
    if (function_exists('apcu_store')) {
        apcu_store('flow_ixr_' . $key, ['ok' => 1, 'v' => $value, 'at' => $now], flow_inkorg_result_ttl());
    }
    if (!isset($GLOBALS['_FLOW_IX_RESULT_QUEUE']) || !is_array($GLOBALS['_FLOW_IX_RESULT_QUEUE'])) {
        $GLOBALS['_FLOW_IX_RESULT_QUEUE'] = [];
    }
    $GLOBALS['_FLOW_IX_RESULT_QUEUE'][$key] = ['payload' => $payload, 'at' => $now];
    $GLOBALS['_FLOW_IX_RESULT_PDO'] = $pdo;
    if (empty($GLOBALS['_FLOW_IX_RESULT_FLUSH_ARMED'])) {
        $GLOBALS['_FLOW_IX_RESULT_FLUSH_ARMED'] = true;
        register_shutdown_function('flow_inkorg_result_flush');
    }
}

function flow_inkorg_result_flush(): void
{
    $queue = $GLOBALS['_FLOW_IX_RESULT_QUEUE'] ?? null;
    $pdo = $GLOBALS['_FLOW_IX_RESULT_PDO'] ?? null;
    $GLOBALS['_FLOW_IX_RESULT_QUEUE'] = [];
    if (!is_array($queue) || $queue === [] || !$pdo instanceof PDO) {
        return;
    }
    if (flow_pdo_tx_busy($pdo) || flow_inkorg_result_blocked()) {
        return;
    }
    // EN transaktion runt flushen (som före KOM-176), men varje post i en SAVEPOINT: en krockande post
    // (cache_key som ägs av annan tenant, SQLSTATE 23000/1062) rullas bara tillbaka själv och räknas som hoppad.
    // Låsfel (1213/1205) och borttappad databas avbryter resten, så ett låst läge väntar inte per post.
    // Tenant-skyddet är orört: countCacheUpsert skriver aldrig över en annan kunds rad.
    $saved = 0;
    try {
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $upsert = static function (PDO $tx, string $key, int $at, string $payload) use ($mysql): void {
            $tx->exec('SAVEPOINT ixr_post');
            try {
                InboxRestRepository::countCacheUpsert($tx, $mysql, $key, $at, $payload);
            } catch (Throwable $e) {
                $tx->exec('ROLLBACK TO SAVEPOINT ixr_post');
                $tx->exec('RELEASE SAVEPOINT ixr_post');
                throw $e;
            }
            $tx->exec('RELEASE SAVEPOINT ixr_post');
        };
        $ixrWritten = false;
        flow_pdo_transaction($pdo, static function (PDO $tx) use ($queue, $upsert, &$saved, &$ixrWritten): void {
            $saved = 0;
            $ixrWritten = false;
            foreach ($queue as $key => $row) {
                if (!is_string($key) || !is_array($row)) {
                    continue;
                }
                try {
                    $upsert($tx, $key, (int) ($row['at'] ?? time()), (string) ($row['payload'] ?? ''));
                    ++$saved;
                } catch (PDOException $e) {
                    if (flow_pdo_is_lock_conflict($e) || flow_pdo_mysql_gone($e)) {
                        throw $e;
                    }
                } catch (Throwable $e) {
                }
            }
            if ($saved > 0 || !empty($GLOBALS['_FLOW_IX_RESULT_SQL_ON'])) {
                try {
                    $upsert($tx, flow_tenant_settings_key('__ixr'), time(), '1');
                    $ixrWritten = true;
                } catch (PDOException $e) {
                    if (flow_pdo_is_lock_conflict($e) || flow_pdo_mysql_gone($e)) {
                        throw $e;
                    }
                } catch (Throwable $e) {
                }
            }
        });
        if ($ixrWritten) {
            $GLOBALS['_FLOW_IX_RESULT_SQL_ON'] = true;
        }
    } catch (Throwable $e) {
    }
}

/**
 * @param callable(): mixed $compute
 */
function flow_inkorg_result_cached(PDO $pdo, string $sql, array $args, bool $open, callable $compute): mixed
{
    if (!$open || flow_pdo_tx_busy($pdo)) {
        return $compute();
    }
    $pair = flow_inkorg_rev_pair($pdo);
    $key = flow_inkorg_result_key($sql, $args, $pair);
    $hit = flow_inkorg_result_read($pdo, $key);
    if ($hit !== null) {
        return $hit;
    }
    $value = $compute();
    flow_inkorg_result_write($pdo, $key, $value);

    return $value;
}
