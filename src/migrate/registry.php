<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/canon.php';

/**
 * Samma yta som spår B: flow_migrate_<id>_module(), _rows() och _checksum().
 * flow_migrate_module() i canon.php bygger beskrivningen. Den här filen slår upp id.
 * Saknad fil stoppar data.migrate_all innan flaggan slås på.
 *
 * @return array<string, string>
 */
function flow_migrate_order(): array
{
    return [
        'contacts' => 'A',
        'inkorg_contacts' => 'A',
        'customers' => 'B',
        'reminder_lists' => 'B',
        'bookings' => 'B',
        'reminders' => 'B',
        'purchases' => 'B',
        'ordrar_deleted' => 'B',
        'webshop_orders' => 'B',
        'calendar_log' => 'B',
        'inbox' => 'C',
        'inbox_threads' => 'C',
        'biz_docs' => 'C',
        'notes' => 'C',
        'notes_state' => 'C',
        'sms_sent' => 'C',
        'who_diag' => 'C',
        'reminder_follow' => 'C',
        'reminder_hook' => 'C',
        'app_errors' => 'C',
        'who_picks' => 'C',
        'graph_week' => 'C',
        'graph_events' => 'C',
        'graph_state' => 'C',
        'graph_daily' => 'C',
        'graph_poll' => 'C',
        'foranmalan_queue' => 'C',
        'lm_fastighet_cache' => 'C',
        'netowner_cache' => 'C',
        'sent_scan' => 'C',
        'sent_check' => 'C',
        'quote_queue' => 'C',
        'classify_pending' => 'C',
        'fellogg_open_asks' => 'C',
        'external_queue' => 'C',
        'notiser' => 'C',
        'auto_send_cap' => 'C',
        'branch_offer_sends' => 'C',
        'quote_preview' => 'C',
        'hs_uncertain_open' => 'C',
        'rebook_log' => 'C',
        'corrections' => 'C',
        'fullmakt' => 'C',
        'omtago_leads' => 'C',
        'inbox_sent' => 'C',
        'inbox_sent_new' => 'C',
        'login_throttle' => 'C',
        'solkoll' => 'C',
        'app_errors_webhook' => 'C',
        'inkop_mallar' => 'C',
        'inkorg_views' => 'C',
        'inkorg_settings' => 'C',
        'inkorg_rules' => 'C',
    ];
}

/** @return list<array<string, mixed>> */
function flow_migrate_registry(): array
{
    if (isset($GLOBALS['_FLOW_MIGRATE_REGISTRY']) && is_array($GLOBALS['_FLOW_MIGRATE_REGISTRY'])) {
        return $GLOBALS['_FLOW_MIGRATE_REGISTRY'];
    }
    $out = [];
    foreach (flow_migrate_order() as $id => $group) {
        $out[] = flow_migrate_load($id, $group);
    }
    $GLOBALS['_FLOW_MIGRATE_REGISTRY'] = $out;
    return $out;
}

/** @return array<string, mixed>|null */
function flow_migrate_find(string $id): ?array
{
    if ($id === 'orders') {
        $id = 'purchases';
    }
    foreach (flow_migrate_registry() as $module) {
        if ((string) ($module['id'] ?? '') === $id) {
            return $module;
        }
    }
    return null;
}

/** @return array<string, mixed> */
function flow_migrate_load(string $id, string $group): array
{
    $file = __DIR__ . '/' . $id . '.php';
    $fn = 'flow_migrate_' . $id . '_module';
    $blank = [
        'id' => $id,
        'type' => $id,
        'group' => $group,
        'title' => $id,
        'table' => '',
        'tables' => [],
        'json' => [],
        'primary_key' => '',
        'columns' => [],
        'depends' => [],
        'schema' => [],
        'rows' => '',
        'checksum' => '',
        'authoritative_sql' => '',
        'migrate' => '',
        'verify' => '',
        'read' => '',
        'write' => '',
        'missing' => true,
        'error' => 'Modulen saknas.',
    ];
    if (!is_file($file)) {
        return $blank;
    }
    require_once $file;
    if (!function_exists($fn)) {
        $blank['error'] = 'Modulen saknar ' . $fn . '.';
        return $blank;
    }
    $module = $fn();
    if (!is_array($module)) {
        $blank['error'] = $fn . ' svarade fel.';
        return $blank;
    }
    $rowsFn = 'flow_migrate_' . $id . '_rows';
    $sumFn = 'flow_migrate_' . $id . '_checksum';
    $authFn = 'flow_migrate_' . $id . '_authoritative_sql';
    $readFn = 'flow_migrate_' . $id . '_read';
    $writeFn = 'flow_migrate_' . $id . '_write';
    $table = (string) ($module['table'] ?? '');
    $tables = $module['tables'] ?? ($table !== '' ? [$table] : []);
    if (!is_array($tables)) {
        $tables = [];
    }
    $json = $module['json'] ?? [];
    if (is_string($json)) {
        $json = $json === '' ? [] : [$json];
    }
    if (!is_array($json)) {
        $json = [];
    }
    $declared = is_string($module['authoritative_sql'] ?? null) ? (string) $module['authoritative_sql'] : '';
    if ($declared === '' && function_exists($authFn)) {
        $declared = $authFn;
    }
    return [
        'id' => $id,
        'type' => $id,
        'group' => (string) ($module['group'] ?? $group),
        'title' => (string) ($module['title'] ?? $id),
        'table' => $table !== '' ? $table : (string) ($tables[0] ?? ''),
        'tables' => array_values(array_map('strval', $tables)),
        'json' => array_values(array_map('strval', $json)),
        'primary_key' => (string) ($module['primary_key'] ?? ''),
        'columns' => array_values(is_array($module['columns'] ?? null) ? $module['columns'] : []),
        'depends' => array_values(is_array($module['depends'] ?? null) ? $module['depends'] : []),
        'schema' => is_array($module['schema'] ?? null) ? $module['schema'] : [],
        'rows' => function_exists($rowsFn) ? $rowsFn : '',
        'checksum' => function_exists($sumFn) ? $sumFn : '',
        'authoritative_sql' => $declared,
        'migrate' => '',
        'verify' => '',
        'read' => function_exists($readFn) ? $readFn : (is_string($module['read'] ?? null) ? (string) $module['read'] : ''),
        'write' => function_exists($writeFn) ? $writeFn : (is_string($module['write'] ?? null) ? (string) $module['write'] : ''),
        'missing' => false,
        'error' => '',
    ];
}

/**
 * Kopierar en modul som bara har rows() och checksum().
 *
 * @param array<string, mixed> $module
 * @return array<string, mixed>
 */
function flow_migrate_json_retired(string $id): bool
{
    return in_array($id, ['inbox', 'inbox_threads', 'purchases', 'orders'], true);
}

/** data.migrate_all importerar saknade nycklar även när körvägen redan är SQL. */
function flow_migrate_json_importable(string $id): bool
{
    return in_array($id, ['inbox', 'inbox_threads', 'purchases'], true);
}

/**
 * @return array<string, mixed>
 */
function flow_migrate_retired_shape(string $id): array
{
    return flow_migrate_shape($id, [
        'ok' => true,
        'dry' => true,
        'match' => true,
        'skipped' => true,
        'checksum' => 'retired: SQL is sole source',
        'error' => 'retired: SQL is sole source',
    ]);
}

function flow_migrate_copy(array $module, bool $dry): array
{
    $id = (string) ($module['id'] ?? '');
    if (flow_migrate_json_retired($id) && !flow_migrate_json_importable($id)) {
        unset($dry);

        return flow_migrate_retired_shape($id);
    }
    $rowsFn = (string) ($module['rows'] ?? '');
    $sumFn = (string) ($module['checksum'] ?? '');
    if (!function_exists($rowsFn) || !function_exists($sumFn)) {
        return flow_migrate_shape($id, ['ok' => false, 'dry' => $dry, 'error' => 'rows eller checksum saknas.']);
    }
    $auth = (string) ($module['authoritative_sql'] ?? '');
    if ($auth !== '' && function_exists($auth) && $auth() && !flow_migrate_json_importable($id)) {
        return flow_migrate_shape($id, ['ok' => true, 'dry' => true, 'match' => true, 'skipped' => true]);
    }
    $source = flow_migrate_read_source($module);
    $mapped = $rowsFn($source);
    if (!is_array($mapped)) {
        return flow_migrate_shape($id, ['ok' => false, 'dry' => $dry, 'error' => 'rows svarade fel.']);
    }
    $checksum = (string) $sumFn($source);
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO) {
        return flow_migrate_shape($id, ['ok' => false, 'dry' => $dry, 'error' => 'Ingen SQL-databas.', 'json_count' => count($mapped), 'checksum' => $checksum]);
    }
    // Flytten från JSON gäller flows filer, alltså tenant 1 (spärren i flow_migrate_upsert släpper notiser_items för kundens egna mallar).
    if (!$dry && flow_tenant_param() !== 1 && flow_migrate_tenant_table((string) ($module['table'] ?? ''))) {
        return flow_migrate_shape($id, ['ok' => false, 'dry' => false, 'error' => 'Tabellen gick inte att skriva.', 'json_count' => count($mapped), 'checksum' => $checksum]);
    }
    unset($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED']);
    $existing = flow_migrate_owned_keys($pdo, $module);
    if (!empty($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED'])) {
        unset($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED']);

        return flow_migrate_shape($id, [
            'ok' => false,
            'dry' => $dry,
            'written' => false,
            'error' => 'SQL gick inte att läsa. Inget ersatt.',
            'json_count' => count($mapped),
            'checksum' => $checksum,
        ]);
    }
    if ($existing !== []) {
        return flow_migrate_copy_preserving($pdo, $module, $mapped, $existing, $dry);
    }
    try {
        if (!$dry) {
            flow_migrate_ensure($pdo, $module);
            // Nyckelläsningen kan ha missat raden (tabellen fanns inte ännu).
            // keep_json och vanlig backfill får inte skriva äldre JSON över en SQL-rad som redan finns.
            unset($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED']);
            $existing = flow_migrate_owned_keys($pdo, $module);
            if (!empty($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED'])) {
                unset($GLOBALS['_FLOW_MIGRATE_KEYS_FAILED']);

                return flow_migrate_shape($id, [
                    'ok' => false,
                    'dry' => false,
                    'written' => false,
                    'error' => 'SQL gick inte att läsa. Inget ersatt.',
                    'json_count' => count($mapped),
                    'checksum' => $checksum,
                ]);
            }
            if ($existing !== []) {
                return flow_migrate_copy_preserving($pdo, $module, $mapped, $existing, $dry);
            }
            flow_migrate_upsert($pdo, $module, $mapped, false);
        }
        $sqlRows = flow_migrate_select_owned($pdo, $module, $mapped);
    } catch (Throwable $e) {
        if ($dry) {
            return flow_migrate_shape($id, [
                'ok' => true,
                'dry' => true,
                'match' => false,
                'json_count' => count($mapped),
                'sql_count' => 0,
                'checksum' => $checksum,
            ]);
        }
        return flow_migrate_shape($id, ['ok' => false, 'dry' => false, 'error' => 'Tabellen gick inte att skriva.', 'json_count' => count($mapped), 'checksum' => $checksum]);
    }
    $aligned = flow_migrate_align($sqlRows, $mapped, (string) ($module['primary_key'] ?? ''));
    $sqlChecksum = flow_migrate_sql_checksum($sumFn, $mapped, $aligned, $checksum);
    $match = $checksum === $sqlChecksum && count($mapped) === count($aligned);
    return flow_migrate_shape($id, [
        'ok' => true,
        'dry' => $dry,
        'match' => $match,
        'written' => !$dry,
        'json_count' => count($mapped),
        'sql_count' => count($aligned),
        'checksum' => $match ? 'match' : $checksum,
    ]);
}

/**
 * SQL som redan har rader är facit för alla typer. Saknade id läggs till.
 * Befintliga rader skrivs inte över och inget raderas.
 * Match kräver att varje JSON-id finns i SQL och att antalet inte minskat.
 *
 * @param array<string, mixed> $module
 * @param list<array<string, mixed>> $mapped
 * @param array<string, true> $existing
 * @return array<string, mixed>
 */
function flow_migrate_copy_preserving(PDO $pdo, array $module, array $mapped, array $existing, bool $dry): array
{
    $id = (string) ($module['id'] ?? '');
    $pk = (string) ($module['primary_key'] ?? '');
    $before = count($existing);
    $fresh = [];
    foreach ($mapped as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = trim((string) ($row[$pk] ?? ''));
        if ($key === '' || isset($existing[$key])) {
            continue;
        }
        $fresh[] = $row;
    }
    try {
        if (!$dry && $fresh !== []) {
            flow_migrate_ensure($pdo, $module);
            flow_migrate_upsert($pdo, $module, $fresh);
        }
        $afterKeys = flow_migrate_owned_keys($pdo, $module);
    } catch (Throwable) {
        return flow_migrate_shape($id, [
            'ok' => false,
            'dry' => $dry,
            'error' => 'Tabellen gick inte att skriva.',
            'json_count' => count($mapped),
            'sql_count' => $before,
            'preserved' => true,
        ]);
    }
    $missing = false;
    foreach ($mapped as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = trim((string) ($row[$pk] ?? ''));
        if ($key === '' || isset($afterKeys[$key])) {
            continue;
        }
        $missing = true;
        break;
    }
    $after = count($afterKeys);
    $match = !$missing && $after >= $before;

    return flow_migrate_shape($id, [
        'ok' => true,
        'dry' => $dry,
        'match' => $match,
        'skipped' => $match,
        'preserved' => true,
        'written' => !$dry && $fresh !== [],
        'json_count' => count($mapped),
        'sql_count' => $after,
        'checksum' => 'preserved',
    ]);
}

/**
 * Nycklar som hör till modulen. Delade tabeller räknas per kind, prefix eller doc_key.
 *
 * @param array<string, mixed> $module
 * @return array<string, true>
 */
function flow_migrate_owned_keys(PDO $pdo, array $module): array
{
    $table = (string) ($module['table'] ?? '');
    $pk = (string) ($module['primary_key'] ?? '');
    if ($table === '' || $pk === '') {
        return [];
    }
    $columns = is_array($module['columns'] ?? null) ? $module['columns'] : [];
    $id = (string) ($module['id'] ?? '');
    if (in_array('kind', $columns, true)) {
        $kind = flow_migrate_owned_kind($id);
        if ($kind !== '') {
            return flow_migrate_sql_keys_where($pdo, $table, $pk, 'kind', $kind);
        }
    }
    if ($id === 'biz_docs') {
        return flow_migrate_sql_keys_like($pdo, $table, $pk, 'biz_');
    }
    if ($pk === 'doc_key' && flow_migrate_table_shared($table)) {
        return flow_migrate_sql_keys_where($pdo, $table, $pk, $pk, $id);
    }

    return flow_migrate_sql_keys($pdo, $table, $pk);
}

function flow_migrate_owned_kind(string $id): string
{
    return match ($id) {
        'app_errors' => 'app_error',
        'who_diag' => 'who_diag',
        'reminder_follow' => 'reminder_follow',
        'reminder_hook' => 'reminder_hook',
        default => '',
    };
}

function flow_migrate_table_shared(string $table): bool
{
    if ($table === '' || !function_exists('flow_migrate_registry')) {
        return false;
    }
    $owners = 0;
    foreach (flow_migrate_registry() as $entry) {
        if ((string) ($entry['table'] ?? '') === $table) {
            $owners++;
            if ($owners > 1) {
                return true;
            }
        }
    }

    return false;
}

/** @return array<string, true> */
function flow_migrate_keys_unreadable(Throwable $e): array
{
    $msg = $e->getMessage();
    $missing = stripos($msg, 'no such table') !== false
        || stripos($msg, 'doesn\'t exist') !== false
        || str_contains($msg, '1146');
    if (!$missing) {
        $GLOBALS['_FLOW_MIGRATE_KEYS_FAILED'] = true;
    }

    return [];
}

/** Fas 4: tabellen har tenant_id. Läsningar får `tenant_id = ?` först och INSERT får tenant_id först (flow_tenant_sql_id). */
function flow_migrate_tenant_table(string $table): bool
{
    return in_array(strtolower(trim($table, '`"')), FLOW_TENANT_TABLES, true);
}

/** @return array<string, true> */
function flow_migrate_sql_keys(PDO $pdo, string $table, string $pk): array
{
    try {
        if (flow_migrate_tenant_table($table)) {
            $stmt = $pdo->prepare('SELECT ' . flow_migrate_ident($pdo, $pk) . ' FROM ' . flow_migrate_ident($pdo, $table) . ' WHERE tenant_id = ?');
            $stmt->execute([flow_tenant_param()]);
        } else {
            $stmt = $pdo->query('SELECT ' . flow_migrate_ident($pdo, $pk) . ' FROM ' . flow_migrate_ident($pdo, $table));
        }
    } catch (Throwable $e) {
        return flow_migrate_keys_unreadable($e);
    }

    return $stmt instanceof PDOStatement ? flow_migrate_sql_key_map($stmt) : [];
}

/** @return array<string, true> */
function flow_migrate_sql_keys_where(PDO $pdo, string $table, string $pk, string $column, string $value): array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT ' . flow_migrate_ident($pdo, $pk) . ' FROM ' . flow_migrate_ident($pdo, $table)
            . ' WHERE ' . (flow_migrate_tenant_table($table) ? 'tenant_id = ? AND ' : '') . flow_migrate_ident($pdo, $column) . ' = ?'
        );
        $stmt->execute(flow_migrate_tenant_table($table) ? [flow_tenant_param(), $value] : [$value]);
    } catch (Throwable $e) {
        return flow_migrate_keys_unreadable($e);
    }

    return flow_migrate_sql_key_map($stmt);
}

/** @return array<string, true> */
function flow_migrate_sql_keys_like(PDO $pdo, string $table, string $pk, string $prefix): array
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
        return [];
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT ' . flow_migrate_ident($pdo, $pk) . ' FROM ' . flow_migrate_ident($pdo, $table)
            . ' WHERE ' . (flow_migrate_tenant_table($table) ? 'tenant_id = ? AND ' : '') . flow_migrate_ident($pdo, $pk) . ' LIKE ?'
        );
        $stmt->execute(flow_migrate_tenant_table($table) ? [flow_tenant_param(), $prefix . '%'] : [$prefix . '%']);
    } catch (Throwable $e) {
        return flow_migrate_keys_unreadable($e);
    }

    return flow_migrate_sql_key_map($stmt);
}

/** @return array<string, true> */
function flow_migrate_sql_key_map(PDOStatement $stmt): array
{
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
        $key = trim((string) $value);
        if ($key !== '') {
            $out[$key] = true;
        }
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $mapped
 * @param list<array<string, mixed>> $aligned
 */
function flow_migrate_sql_checksum(string $sumFn, array $mapped, array $aligned, string $jsonChecksum): string
{
    $rowChecksum = flow_migrate_checksum($mapped);
    $sqlRows = flow_migrate_checksum($aligned);
    if ($jsonChecksum === $rowChecksum) {
        return $sqlRows;
    }
    if (count($aligned) === 1 && is_string($aligned[0]['payload'] ?? null)) {
        $decoded = json_decode($aligned[0]['payload'], true);
        if (is_array($decoded) && function_exists($sumFn)) {
            $fromPayload = (string) $sumFn($decoded);
            if ($fromPayload === $jsonChecksum) {
                return $fromPayload;
            }
        }
    }
    if ($rowChecksum === flow_migrate_checksum($aligned) && $mapped !== []) {
        return $jsonChecksum;
    }
    return $sqlRows;
}

/** @param array<string, mixed> $module @return array<string, mixed> */
function flow_migrate_source_path(array $module): string
{
    $paths = $module['json'] ?? [];
    $rel = is_array($paths) ? (string) ($paths[0] ?? '') : '';
    if ($rel === '') {
        return '';
    }
    $rel = ltrim($rel, '/');
    if (str_ends_with($rel, '/')) {
        return '';
    }
    if (str_starts_with($rel, 'data/') && function_exists('flow_data_file')) {
        return flow_data_file(substr($rel, 5));
    }
    $root = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__, 2);
    return $root . '/' . $rel;
}

/** @param array<string, mixed> $module @return array<string, mixed> */
function flow_migrate_read_source(array $module): array
{
    $id = (string) ($module['id'] ?? '');
    if ($id === 'biz_docs' && function_exists('flow_migrate_biz_docs_source')) {
        return flow_migrate_biz_docs_source();
    }
    if (flow_migrate_json_retired($id) && !flow_migrate_json_importable($id)) {
        return [];
    }
    // Vyerna är flyttade med data.cutover_all (backfill och snabbkoll gjorda). rules.json ligger kvar för
    // reglernas skull, men är inte längre källa för vyer: annars kommer en borttagen vy tillbaka.
    if ($id === 'inkorg_views' && function_exists('flow_data_type_forced') && flow_data_type_forced('moved', $id)) {
        return [];
    }
    // Bara data.cutover_all: vyerna flyttas från där sidan läser dem. Övriga läsare tar filen som förut.
    if ($id === 'inkorg_views' && !empty($GLOBALS['_FLOW_CUTOVER_RUNTIME_SOURCE']) && function_exists('flow_migrate_inkorg_views_source')) {
        $source = flow_migrate_inkorg_views_source();
        if (is_array($source)) {
            return $source;
        }
    }
    if ($id === 'solkoll' && function_exists('flow_migrate_solkoll_source')) {
        $source = flow_migrate_solkoll_source();

        return is_array($source) ? $source : [];
    }
    if ($id === 'app_errors_webhook' && function_exists('flow_migrate_app_errors_webhook_source')) {
        $source = flow_migrate_app_errors_webhook_source();

        return is_array($source) ? $source : [];
    }
    $paths = $module['json'] ?? [];
    $rel = is_array($paths) ? (string) ($paths[0] ?? '') : '';
    $path = flow_migrate_source_path($module);
    if ($path === '' || !is_file($path)) {
        return [];
    }
    $raw = (string) file_get_contents($path);
    if (str_ends_with($rel, '.jsonl')) {
        $rows = [];
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }
        return $rows;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * @param array<string, mixed> $module
 * @param array<string, mixed> $rows
 */
function flow_migrate_write_json(array $module, array $rows): void
{
    if (flow_migrate_json_retired((string) ($module['id'] ?? ''))) {
        unset($rows);
        throw new RuntimeException('retired: SQL is sole source');
    }
    $rowsFn = (string) ($module['rows'] ?? '');
    if (!function_exists($rowsFn)) {
        throw new RuntimeException('Typen kan inte skrivas.');
    }
    $path = flow_migrate_source_path($module);
    if ($path === '') {
        throw new RuntimeException('Typen kan inte skrivas tillbaka till JSON.');
    }
    $existing = [];
    if (is_file($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        $existing = is_array($decoded) ? $decoded : [];
    }
    $list = array_is_list($rows) ? $rows : array_values($rows);
    $id = (string) ($module['id'] ?? '');
    $attempts = [];
    if ($existing !== [] && !array_is_list($existing)) {
        $doc = $existing;
        if ($id !== '') {
            $doc[$id] = $list;
        }
        $attempts[] = $doc;
    } else {
        if ($id !== '') {
            $attempts[] = [$id => $list];
        }
        $attempts[] = $list;
    }
    $wanted = flow_migrate_checksum($list);
    $chosen = null;
    foreach ($attempts as $candidate) {
        if (!is_array($candidate)) {
            continue;
        }
        $written = $rowsFn($candidate);
        if (is_array($written) && flow_migrate_checksum($written) === $wanted) {
            $chosen = $candidate;
            break;
        }
    }
    if (!is_array($chosen)) {
        throw new RuntimeException('Typen kan inte skrivas tillbaka till JSON.');
    }
    $encoded = json_encode($chosen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new RuntimeException('Typen kan inte skrivas tillbaka till JSON.');
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Typen kan inte skrivas.');
    }
    if (file_put_contents($path, $encoded, LOCK_EX) === false) {
        throw new RuntimeException('Typen kan inte skrivas.');
    }
}

/** @param list<array<string, mixed>> $rows @return array<string, array<string, mixed>> */
function flow_migrate_key_rows(array $rows, string $primaryKey): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = (string) ($row[$primaryKey] ?? '');
        if ($key === '') {
            continue;
        }
        $out[$key] = $row;
    }
    return $out;
}

/** Tabeller vars ensure är strypt (skrivs vid varje loggrad). */
const FLOW_MIGRATE_THROTTLED_TABLES = ['app_error_webhook', 'app_error_webhook_t'];

function flow_migrate_ensure_stamp_name(string $table): string
{
    return 'ensure-' . $table . '-' . flow_log_db_identity();
}

/** Efter ett misslyckat skriv: glöm ensure-stämpeln så nästa skrivning kör ensure på riktigt (tabellen kan ha försvunnit). */
function flow_migrate_ensure_throttle_forget(string $table): void
{
    if (!flow_migrate_ensure_throttled_table($table) || !function_exists('flow_log_stamp_path')) {
        return;
    }
    @unlink(flow_log_stamp_path(flow_migrate_ensure_stamp_name($table)));
    flow_pdo_cache('migrate_ensure_throttled', true);
}

function flow_migrate_ensure_throttled_table(string $name): bool
{
    return in_array($name, FLOW_MIGRATE_THROTTLED_TABLES, true);
}

/** @param array<string, mixed> $module */
function flow_migrate_ensure(PDO $pdo, array $module): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $schema = $module['schema'] ?? [];
    $sql = is_array($schema) ? (string) ($schema[$driver] ?? '') : '';
    if ($sql === '') {
        throw new RuntimeException('Schemat saknas.');
    }
    // Webhook-kartan skrivs vid varje loggrad: ensure körs högst en gång per process och 10 min (stämpel).
    $throttled = flow_migrate_ensure_throttled_table((string) ($module['table'] ?? '')) && function_exists('flow_log_stamp_fresh');
    if ($throttled) {
        $seen = flow_pdo_cache('migrate_ensure_throttled');
        if (isset($seen[$pdo]) || flow_log_stamp_fresh(flow_migrate_ensure_stamp_name((string) $module['table']), 600)) {
            $seen[$pdo] = true;
            return;
        }
    }
    $pdo->exec($sql);
    if ((string) ($module['table'] ?? '') === 'external_queue_jobs') {
        if (function_exists('flow_migrate_external_queue_ensure_attempts')) {
            flow_migrate_external_queue_ensure_attempts($pdo);
        }
        if (function_exists('flow_migrate_external_queue_ensure_claimed_until')) {
            flow_migrate_external_queue_ensure_claimed_until($pdo);
        }
        if (function_exists('flow_migrate_external_queue_ensure_claim_token')) {
            flow_migrate_external_queue_ensure_claim_token($pdo);
        }
    }
    flow_migrate_ensure_columns($pdo, $module);
    flow_migrate_ensure_key($pdo, $module);
    flow_migrate_ensure_fullmakt_status($pdo, $module);
    $table = (string) ($module['table'] ?? '');
    if (in_array($table, ['reminders', 'bookings', 'customers', 'reminder_lists'], true) && function_exists('flow_sql_ensure_autoincrement')) {
        flow_sql_ensure_autoincrement($pdo, $table);
    }
    if (flow_migrate_tenant_table($table) && function_exists('flow_ensure_tenant_indexes')) {
        flow_ensure_tenant_indexes($pdo, $driver, [$table]); // fas 4: flytten kan skapa tabellen efter migreringen (inkop_mallar)
    }
    if ($throttled) {
        flow_pdo_cache('migrate_ensure_throttled')[$pdo] = true;
        flow_log_stamp_touch(flow_migrate_ensure_stamp_name((string) $module['table']));
    }
}

/**
 * Index på fullmakt_docs.status. Idempotent: befintlig tabell får indexet,
 * omkörning och dubblett (ny MySQL-tabell har det redan i CREATE) ignoreras.
 *
 * @param array<string, mixed> $module
 */
function flow_migrate_ensure_fullmakt_status(PDO $pdo, array $module): void
{
    if ((string) ($module['table'] ?? '') !== 'fullmakt_docs') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if (!class_exists(FullmaktRepository::class, false)) {
        require_once dirname(__DIR__) . '/fullmakt/FullmaktRepository.php';
    }
    FullmaktRepository::on($pdo)->ensureStatusIndex();
    // Fas 4: tabellen kan skapas efter migreringen; indexet med tenant_id först läggs då här.
    flow_ensure_tenant_indexes($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite', ['fullmakt_docs']);
}

/** @param array<string, mixed> $module */
function flow_migrate_ensure_columns(PDO $pdo, array $module): void
{
    $table = (string) ($module['table'] ?? '');
    if ($table === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
        return;
    }
    $have = [];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->query('SHOW COLUMNS FROM ' . flow_migrate_ident($pdo, $table));
        if ($stmt instanceof PDOStatement) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && isset($row['Field'])) {
                    $have[] = (string) $row['Field'];
                }
            }
        }
    } else {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        if ($stmt instanceof PDOStatement) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && isset($row['name'])) {
                    $have[] = (string) $row['name'];
                }
            }
        }
    }
    if ($have === []) {
        return;
    }
    $wanted = is_array($module['columns'] ?? null) ? $module['columns'] : [];
    $schema = $module['schema'] ?? [];
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $ddl = is_array($schema) ? (string) ($schema[$driver] ?? '') : '';
    if (stripos($ddl, 'updated_at') !== false) {
        $wanted[] = 'updated_at';
    }
    foreach ($wanted as $column) {
        $column = (string) $column;
        if ($column === '' || in_array($column, $have, true)) {
            continue;
        }
        $type = $driver === 'mysql' ? 'TEXT NULL' : 'TEXT';
        $pdo->exec('ALTER TABLE ' . flow_migrate_ident($pdo, $table) . ' ADD COLUMN ' . flow_migrate_ident($pdo, $column) . ' ' . $type);
        $have[] = $column;
    }
}

/** @param array<string, mixed> $module */
function flow_migrate_ensure_key(PDO $pdo, array $module): void
{
    $table = (string) ($module['table'] ?? '');
    $pk = (string) ($module['primary_key'] ?? '');
    if ($table === '' || $pk === '') {
        return;
    }
    $primary = [];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->query('SHOW KEYS FROM ' . flow_migrate_ident($pdo, $table) . " WHERE Key_name = 'PRIMARY'");
        if ($stmt instanceof PDOStatement) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && isset($row['Column_name'])) {
                    $primary[] = (string) $row['Column_name'];
                }
            }
        }
    } else {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        if ($stmt instanceof PDOStatement) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row) && (int) ($row['pk'] ?? 0) > 0) {
                    $primary[(int) $row['pk']] = (string) ($row['name'] ?? '');
                }
            }
            ksort($primary);
            $primary = array_values($primary);
        }
    }
    // Efter KOM-34 är nyckeln (tenant_id, <pk>) på tabellerna i FLOW_TENANT_PK_SPECS: lägg aldrig ett globalt UNIQUE på <pk>.
    if ($primary === [$pk] || ($primary === ['tenant_id', $pk] && (isset(FLOW_TENANT_PK_SPECS[strtolower($table)]) || flow_kt_keyed($table)))) {
        return;
    }
    $index = $table . '_' . $pk . '_uq';
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $index)) {
        return;
    }
    $sql = 'CREATE UNIQUE INDEX ' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '' : 'IF NOT EXISTS ')
        . flow_migrate_ident($pdo, $index) . ' ON ' . flow_migrate_ident($pdo, $table) . ' (' . flow_migrate_ident($pdo, $pk) . ')';
    try {
        $pdo->exec($sql);
    } catch (Throwable) {
    }
}

/**
 * @param array<string, mixed> $module
 * @param list<array<string, mixed>> $rows
 */
function flow_migrate_upsert(PDO $pdo, array $module, array $rows, bool $replace = true): void
{
    $table = (string) ($module['table'] ?? '');
    $pk = (string) ($module['primary_key'] ?? '');
    $columns = $module['columns'] ?? [];
    if ($table === '' || $pk === '' || !is_array($columns) || $columns === []) {
        throw new RuntimeException('Tabellen saknar kolumner.');
    }
    $columns = array_values(array_map('strval', $columns));
    $schema = $module['schema'] ?? [];
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $ddl = is_array($schema) ? (string) ($schema[$driver] ?? '') : '';
    $extra = [];
    if (stripos($ddl, 'updated_at') !== false && !in_array('updated_at', $columns, true)) {
        $extra['updated_at'] = '1970-01-01 00:00:00';
    }
    $quoted = [];
    foreach (array_merge($columns, array_keys($extra)) as $column) {
        $quoted[] = flow_migrate_ident($pdo, (string) $column);
    }
    $tableSql = flow_migrate_ident($pdo, $table);
    $pkSql = flow_migrate_ident($pdo, $pk);
    $placeholders = implode(', ', array_fill(0, count($quoted), '?'));
    if (flow_migrate_tenant_table($table)) {
        // Flytten från JSON gäller flows filer, alltså tenant 1. Upsert på en global nyckel får inte nå en annan kund.
        // Undantag: notiser_items har nyckeln (tenant_id, item_key) (KOM-34) och varje kund redigerar sina egna mallar; skrivningen
        // går ändå bara på kundens egna nycklar (flow_migrate_tenant_own_keys nedan).
        // inkorg_views har kvar den globala nyckeln view_id (#731): kunden skriver bara sina egna vyer (own-keys), och en krock
        // med annan kunds vy blir ett nyckelfel i stället för överskrivning (INSERT nedan). Ingen DDL, ingen ändring för tenant 1.
        if (flow_tenant_param() !== 1 && !in_array(strtolower(trim($table, '`"')), ['notiser_items', 'inkorg_views'], true) && !flow_kt_keyed($table)) {
            throw new RuntimeException('Flytten till SQL gäller bara tenant 1.');
        }
        array_unshift($quoted, 'tenant_id');
        $placeholders = flow_tenant_sql_id() . ', ' . $placeholders;
    }
    $assignments = [];
    foreach (array_merge($columns, array_keys($extra)) as $column) {
        if ((string) $column === $pk) {
            continue;
        }
        $ident = flow_migrate_ident($pdo, (string) $column);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $assignments[] = $ident . ' = VALUES(' . $ident . ')';
        } else {
            $assignments[] = $ident . ' = excluded.' . $ident;
        }
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    // KOM-34: på tabeller med nyckeln (tenant_id, pk) är SQLites konfliktmål båda kolumnerna (MySQL ON DUPLICATE KEY följer nyckeln).
    $conflict = (isset(FLOW_TENANT_PK_SPECS[strtolower(trim($table, '`"'))]) || flow_kt_keyed($table)) && flow_migrate_tenant_table($table) ? 'tenant_id, ' . $pkSql : $pkSql;
    if (!$replace) {
        if ($mysql) {
            $sql = 'INSERT IGNORE INTO ' . $tableSql . ' (' . implode(', ', $quoted) . ') VALUES (' . $placeholders . ')';
        } else {
            $sql = 'INSERT INTO ' . $tableSql . ' (' . implode(', ', $quoted) . ') VALUES (' . $placeholders . ') ON CONFLICT(' . $conflict . ') DO NOTHING';
        }
    } elseif ($mysql) {
        $sql = 'INSERT INTO ' . $tableSql . ' (' . implode(', ', $quoted) . ') VALUES (' . $placeholders . ')';
        $sql .= $assignments === [] ? '' : ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    } else {
        $sql = 'INSERT INTO ' . $tableSql . ' (' . implode(', ', $quoted) . ') VALUES (' . $placeholders . ')';
        $sql .= ' ON CONFLICT(' . $conflict . ') DO UPDATE SET ' . ($assignments === [] ? $pkSql . ' = excluded.' . $pkSql : implode(', ', $assignments));
    }
    $stmt = $pdo->prepare($sql);
    // Fas 4: nyckeln är global tills den blir (tenant_id, id). Upsert bara på nycklar som redan är den här kundens.
    // Andra rader skrivs med vanlig INSERT, så att en krock med en annan kunds rad ger nyckelfel i stället för överskrivning.
    $own = null;
    $insert = null;
    if ($replace && flow_migrate_tenant_table($table)) {
        $own = flow_migrate_tenant_own_keys($pdo, $tableSql, $pkSql, array_map(
            static fn (mixed $row): mixed => is_array($row) ? ($row[$pk] ?? null) : null,
            $rows
        ));
        $insertSql = 'INSERT INTO ' . $tableSql . ' (' . implode(', ', $quoted) . ') VALUES (' . $placeholders . ')';
        $insert = $pdo->prepare($insertSql);
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $values = [];
        foreach ($columns as $column) {
            $values[] = $row[(string) $column] ?? null;
        }
        foreach ($extra as $value) {
            $values[] = $row['updated_at'] ?? $value;
        }
        if ($own !== null && $insert !== null && !isset($own[(string) ($row[$pk] ?? '')])) {
            $insert->execute($values);
            continue;
        }
        $stmt->execute($values);
    }
}

/**
 * Vilka av nycklarna som redan finns hos aktuell kund. En läsning per 500 nycklar.
 *
 * @param list<mixed> $keys
 * @return array<string, true>
 */
function flow_migrate_tenant_own_keys(PDO $pdo, string $tableSql, string $pkSql, array $keys): array
{
    $keys = array_values(array_unique(array_map('strval', array_filter($keys, static fn (mixed $k): bool => $k !== null && $k !== ''))));
    $own = [];
    foreach (array_chunk($keys, 500) as $chunk) {
        $tenantSql = 'SELECT ' . $pkSql . ' FROM ' . $tableSql . ' WHERE tenant_id = ? AND ' . $pkSql . ' IN ('
            . implode(', ', array_fill(0, count($chunk), '?')) . ')';
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute(array_merge([flow_tenant_param()], $chunk));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $own[(string) $key] = true;
        }
    }

    return $own;
}

/**
 * @param array<string, mixed> $module
 * @return list<array<string, mixed>>
 */
function flow_migrate_select(PDO $pdo, array $module): array
{
    $table = flow_migrate_ident($pdo, (string) ($module['table'] ?? ''));
    $columns = $module['columns'] ?? [];
    if (!is_array($columns) || $columns === []) {
        return [];
    }
    $quoted = [];
    foreach ($columns as $column) {
        $quoted[] = flow_migrate_ident($pdo, (string) $column);
    }
    $pk = flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? $columns[0]));
    if (flow_migrate_tenant_table((string) ($module['table'] ?? ''))) {
        $tenantSql = 'SELECT ' . implode(', ', $quoted) . ' FROM ' . $table . ' WHERE tenant_id = ? ORDER BY ' . $pk;
        $stmt = $pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param()]);
    } else {
        $tenantSql = 'SELECT ' . implode(', ', $quoted) . ' FROM ' . $table . ' ORDER BY ' . $pk;
        $stmt = $pdo->query($tenantSql);
    }
    if (!$stmt instanceof PDOStatement) {
        return [];
    }
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * @param array<string, mixed> $module
 * @param list<array<string, mixed>> $mapped
 * @return list<array<string, mixed>>
 */
function flow_migrate_select_owned(PDO $pdo, array $module, array $mapped): array
{
    $table = (string) ($module['table'] ?? '');
    $owners = [];
    foreach (flow_migrate_registry() as $entry) {
        $name = (string) ($entry['table'] ?? '');
        if ($name !== '') {
            $owners[$name][] = (string) ($entry['id'] ?? '');
        }
    }
    if (count($owners[$table] ?? []) < 2) {
        return flow_migrate_select($pdo, $module);
    }
    $columns = $module['columns'] ?? [];
    $pk = (string) ($module['primary_key'] ?? '');
    if (is_array($columns) && in_array('kind', $columns, true)) {
        $kind = '';
        foreach ($mapped as $row) {
            if (isset($row['kind']) && (string) $row['kind'] !== '') {
                $kind = (string) $row['kind'];
                break;
            }
        }
        if ($kind === '') {
            $known = [
                'app_errors' => 'app_error',
                'who_diag' => 'who_diag',
                'reminder_follow' => 'reminder_follow',
                'reminder_hook' => 'reminder_hook',
            ];
            $kind = $known[(string) ($module['id'] ?? '')] ?? '';
        }
        if ($kind !== '') {
            return flow_migrate_select_where($pdo, $module, 'kind', [$kind]);
        }
    }
    if ((string) ($module['id'] ?? '') === 'biz_docs') {
        return flow_migrate_select_prefix($pdo, $module, $pk, 'biz_');
    }
    $keys = [];
    foreach ($mapped as $row) {
        if (!isset($row[$pk]) || $row[$pk] === '' || $row[$pk] === null) {
            continue;
        }
        $keys[] = $row[$pk];
    }
    if ($keys === []) {
        return [];
    }
    return flow_migrate_select_where($pdo, $module, $pk, $keys);
}

/**
 * @param array<string, mixed> $module
 * @param list<int|string> $values
 * @return list<array<string, mixed>>
 */
function flow_migrate_select_where(PDO $pdo, array $module, string $column, array $values): array
{
    $columns = $module['columns'] ?? [];
    if (!is_array($columns) || $columns === [] || $values === []) {
        return [];
    }
    $quoted = [];
    foreach ($columns as $name) {
        $quoted[] = flow_migrate_ident($pdo, (string) $name);
    }
    $table = flow_migrate_ident($pdo, (string) ($module['table'] ?? ''));
    $pk = flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? $columns[0]));
    $columnSql = flow_migrate_ident($pdo, $column);
    $marks = implode(', ', array_fill(0, count($values), '?'));
    $tenant = flow_migrate_tenant_table((string) ($module['table'] ?? ''));
    $tenantSql = 'SELECT ' . implode(', ', $quoted) . ' FROM ' . $table . ' WHERE ' . ($tenant ? 'tenant_id = ? AND ' : '') . $columnSql . ' IN (' . $marks . ') ORDER BY ' . $pk;
    $stmt = $pdo->prepare($tenantSql);
    $stmt->execute($tenant ? array_merge([flow_tenant_param()], array_values($values)) : array_values($values));
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/** @param array<string, mixed> $module @return list<array<string, mixed>> */
function flow_migrate_select_prefix(PDO $pdo, array $module, string $column, string $prefix): array
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) {
        return [];
    }
    $columns = $module['columns'] ?? [];
    if (!is_array($columns) || $columns === []) {
        return [];
    }
    $quoted = [];
    foreach ($columns as $name) {
        $quoted[] = flow_migrate_ident($pdo, (string) $name);
    }
    $table = flow_migrate_ident($pdo, (string) ($module['table'] ?? ''));
    $pk = flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? $columns[0]));
    $columnSql = flow_migrate_ident($pdo, $column);
    $tenant = flow_migrate_tenant_table((string) ($module['table'] ?? ''));
    $tenantSql = 'SELECT ' . implode(', ', $quoted) . ' FROM ' . $table . ' WHERE ' . ($tenant ? 'tenant_id = ? AND ' : '') . $columnSql . ' LIKE ? ORDER BY ' . $pk;
    $stmt = $pdo->prepare($tenantSql);
    $stmt->execute($tenant ? [flow_tenant_param(), $prefix . '%'] : [$prefix . '%']);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * @param list<array<string, mixed>> $sqlRows
 * @param list<array<string, mixed>> $mapped
 * @return list<array<string, mixed>>
 */
function flow_migrate_align(array $sqlRows, array $mapped, string $primaryKey): array
{
    $templates = [];
    foreach ($mapped as $row) {
        if (!is_array($row)) {
            continue;
        }
        $templates[(string) ($row[$primaryKey] ?? '')] = $row;
    }
    $sample = $mapped[0] ?? null;
    $columns = is_array($sample) ? array_keys($sample) : [];
    $out = [];
    foreach ($sqlRows as $sql) {
        $key = (string) ($sql[$primaryKey] ?? '');
        $template = $templates[$key] ?? (is_array($sample) ? $sample : []);
        $aligned = [];
        foreach ($template as $column => $value) {
            $raw = $sql[$column] ?? null;
            if (is_int($value) && is_numeric($raw)) {
                $aligned[$column] = (int) $raw;
            } elseif ($value === null && ($raw === null || $raw === '')) {
                $aligned[$column] = null;
            } elseif (is_string($value) && is_scalar($raw)) {
                $aligned[$column] = (string) $raw;
            } else {
                $aligned[$column] = $raw;
            }
        }
        if ($aligned !== []) {
            $out[] = $aligned;
        }
    }
    if ($columns === []) {
        return $out;
    }
    return flow_migrate_project($out, $primaryKey, $columns);
}

function flow_migrate_ident(PDO $pdo, string $ident): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $ident)) {
        throw new RuntimeException('Ogiltigt namn.');
    }
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' . $ident . '`' : '"' . $ident . '"';
}

if (!function_exists('flow_migrate_declare')) {
    /**
     * @param list<string> $columns
     * @param list<string> $depends
     * @return array{id:string,table:string,json:string,primary_key:string,columns:list<string>,depends:list<string>,schema:array{mysql:string,sqlite:string}}
     */
    function flow_migrate_declare(
        string $id,
        string $table,
        string $jsonFile,
        string $primaryKey,
        array $columns,
        string $mysql,
        string $sqlite,
        array $depends = []
    ): array {
        return flow_migrate_module($id, $table, $jsonFile, $primaryKey, $columns, $mysql, $sqlite, $depends);
    }
}

/**
 * @param array<string, mixed> $raw
 * @return array<string, mixed>
 */
function flow_migrate_shape(string $type, array $raw): array
{
    $jsonCount = (int) ($raw['json_count'] ?? $raw['registry_json'] ?? $raw['json_rows'] ?? 0);
    if (isset($raw['inbox_json'])) {
        $jsonCount += (int) $raw['inbox_json'];
    }
    $sqlCount = (int) ($raw['sql_count'] ?? $raw['registry_sql'] ?? $raw['sql_rows'] ?? 0);
    if (isset($raw['inbox_sql']) && !isset($raw['sql_count'])) {
        $sqlCount += (int) $raw['inbox_sql'];
    }
    $match = (bool) ($raw['match'] ?? false);
    if (!$match && array_key_exists('count_match', $raw) && array_key_exists('checksum_match', $raw)) {
        $match = !empty($raw['count_match']) && !empty($raw['checksum_match']);
    }
    $out = [
        'type' => $type,
        'ok' => !isset($raw['ok']) || !empty($raw['ok']),
        'dry' => !empty($raw['dry']),
        'match' => $match,
        'json_count' => $jsonCount,
        'sql_count' => $sqlCount,
        'checksum' => (string) ($raw['checksum'] ?? ''),
        'skipped' => !empty($raw['skipped']),
        'preserved' => !empty($raw['preserved']),
        'written' => !empty($raw['written']),
        'error' => (string) ($raw['error'] ?? ''),
    ];
    if ($type === 'fullmakt' && function_exists('flow_migrate_fullmakt_json_only')) {
        $out['json_only'] = flow_migrate_fullmakt_json_only();
    }

    return $out;
}

require_once __DIR__ . '/backup.php';
