<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/notes/NotesRepository.php';
require_once __DIR__ . '/notes/NotesDomain.php';
require_once __DIR__ . '/notes/NotesTeam.php';
require_once __DIR__ . '/notes/NotesApi.php';

/**
 * Anteckningar i SQL. Tabellerna skapas här, inte i src/db.php.
 * SQL körs i NotesRepository. notes.json läses som reserv tills importen
 * är gjord och skrivs inte längre.
 */

function flow_notes_store_ready(): bool
{
    return flow_notes_store_pdo() instanceof PDO;
}

function flow_notes_store_pdo(): ?PDO
{
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
            if ($store instanceof FlowPdoStore) {
                return $store->pdo();
            }
        } catch (Throwable) {
        }
    }
    return flow_notes_store_sqlite_fallback();
}

/** Endast testharnessen/CI, aldrig produktion: flow_pdo_connect_sqlite kastar utanför testkörning. */
function flow_notes_store_sqlite_fallback(): ?PDO
{
    $cached = $GLOBALS['_FLOW_SIDE_SQLITE'] ?? null;
    if ($cached instanceof PDO) {
        return $cached;
    }
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return null;
    }
    $path = (string) (function_exists('flow_config') ? (flow_config()['db']['sqlite_path'] ?? '') : '');
    if ($path === '' || (function_exists('flow_store_path_is_public_data') && flow_store_path_is_public_data($path))) {
        return null;
    }
    try {
        if (function_exists('flow_data_dir_ready')) {
            flow_data_dir_ready($path);
        }
        $pdo = function_exists('flow_pdo_connect_sqlite') ? flow_pdo_connect_sqlite() : null;
        if (!$pdo instanceof PDO) {
            return null;
        }
        $GLOBALS['_FLOW_SIDE_SQLITE'] = $pdo;
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

function flow_notes_store_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

function flow_notes_store_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('notes_store_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $done[$pdo] = true;
    // Tabellerna skapas av tick och CLI. En sidvisning ska inte ta metadata-lås.
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi !== 'cli' && $sapi !== 'phpdbg' && ($method === 'GET' || $method === 'HEAD') && empty($GLOBALS['_FLOW_TICK']) && empty($GLOBALS['_FLOW_SCHEMA_DDL'])) {
        return;
    }
    if (flow_notes_store_driver($pdo) === 'mysql') {
        flow_notes_repo($pdo)->applySchema(array_merge([
            'CREATE TABLE IF NOT EXISTS notes (
                id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS notes_state (
                id TINYINT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                next_id INT UNSIGNED NOT NULL,
                imported TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ], NotesRepository::schemaSql('mysql')));
        if (function_exists('flow_ensure_tenant_indexes')) {
            flow_ensure_tenant_indexes($pdo, 'mysql', ['notes', 'notes_state']);
        }
        return;
    }
    flow_notes_repo($pdo)->applySchema(array_merge([
        'CREATE TABLE IF NOT EXISTS notes (
            id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL
        )',
        'CREATE TABLE IF NOT EXISTS notes_state (
            id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            next_id INTEGER NOT NULL,
            imported INTEGER NOT NULL DEFAULT 0
        )',
    ], NotesRepository::schemaSql('sqlite')));
    // Fas 4: tabellen kan skapas efter migreringen, så tenant-indexet läggs här också.
    if (function_exists('flow_ensure_tenant_indexes')) {
        flow_ensure_tenant_indexes($pdo, 'sqlite', ['notes', 'notes_state']);
    }
}

/** @return array{next_id:int,notes:list<array<string,mixed>>} */
function flow_notes_store_empty(): array
{
    return ['next_id' => 1, 'notes' => []];
}

/** @return array{next_id:int,notes:list<array<string,mixed>>}|null */
function flow_notes_json_read(): ?array
{
    // notes.json är Flows fil (kund 1). Andra kunder får aldrig Flows anteckningar via JSON-reserven eller importen.
    if (flow_tenant_param() !== 1) {
        return null;
    }
    $paths = [];
    if (function_exists('flow_notes_path')) {
        $paths[] = flow_notes_path();
    }
    if (function_exists('flow_public_data_dir')) {
        $paths[] = flow_public_data_dir() . '/notes.json';
    }
    foreach ($paths as $path) {
        if (!is_file($path)) {
            continue;
        }
        $raw = @file_get_contents($path);
        $data = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($data) || !isset($data['notes']) || !is_array($data['notes'])) {
            continue;
        }
        $notes = [];
        foreach ($data['notes'] as $row) {
            if (is_array($row)) {
                $notes[] = $row;
            }
        }
        $next = (int) ($data['next_id'] ?? 1);
        return ['next_id' => $next > 0 ? $next : 1, 'notes' => $notes];
    }
    return null;
}

function flow_notes_store_is_imported(PDO $pdo): bool
{
    return flow_notes_repo($pdo)->isImported();
}

/** @return array{next_id:int,imported:int} */
function flow_notes_store_state(PDO $pdo): array
{
    return flow_notes_repo($pdo)->state();
}

/** @return array<int, true> */
function flow_notes_store_id_set(PDO $pdo): array
{
    return flow_notes_repo($pdo)->idSet();
}

/** @return array{next_id:int,notes:list<array<string,mixed>>} */
function flow_notes_store_read_sql(PDO $pdo): array
{
    $notes = [];
    $maxId = 0;
    foreach (flow_notes_repo($pdo)->orderedPayloads() as $dbRow) {
        $row = json_decode((string) ($dbRow['payload'] ?? ''), true);
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($dbRow['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $row['id'] = $id;
        $notes[] = $row;
        if ($id > $maxId) {
            $maxId = $id;
        }
    }
    $state = flow_notes_store_state($pdo);
    $next = $state['next_id'];
    if ($maxId >= $next) {
        $next = $maxId + 1;
    }
    return ['next_id' => $next, 'notes' => $notes];
}

function flow_notes_store_payload(array $row): ?string
{
    $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? null : $json;
}

function flow_notes_store_insert_ignore(PDO $pdo, int $id, string $payload): void
{
    flow_notes_repo($pdo)->insertIgnore($id, $payload);
}

function flow_notes_store_upsert(PDO $pdo, int $id, string $payload): void
{
    flow_notes_repo($pdo)->upsert($id, $payload);
}

function flow_notes_store_put_state(PDO $pdo, int $nextId, int $imported): void
{
    if ($nextId < 1) {
        $nextId = 1;
    }
    $imported = $imported === 1 ? 1 : 0;
    flow_notes_repo($pdo)->putState($nextId, $imported);
}

function flow_notes_store_delete_id(PDO $pdo, int $id): void
{
    flow_notes_repo($pdo)->deleteId($id);
}

/**
 * Kopierar JSON-rader som saknas i SQL. Befintliga id rörs inte.
 *
 * @return array{inserted:int,skipped:int,json_rows:int,next_id:int}
 */
function flow_notes_store_copy_json(PDO $pdo): array
{
    $json = flow_notes_json_read() ?? flow_notes_store_empty();
    $have = flow_notes_store_id_set($pdo);
    $inserted = 0;
    $skipped = 0;
    $maxId = 0;
    foreach ($json['notes'] as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            $skipped++;
            continue;
        }
        if ($id > $maxId) {
            $maxId = $id;
        }
        if (isset($have[$id])) {
            $skipped++;
            continue;
        }
        $row['id'] = $id;
        $payload = flow_notes_store_payload($row);
        if ($payload === null) {
            $skipped++;
            continue;
        }
        flow_notes_store_insert_ignore($pdo, $id, $payload);
        $have[$id] = true;
        $inserted++;
    }
    $state = flow_notes_store_state($pdo);
    $next = max($state['next_id'], (int) $json['next_id'], 1);
    if ($maxId >= $next) {
        $next = $maxId + 1;
    }
    return ['inserted' => $inserted, 'skipped' => $skipped, 'json_rows' => count($json['notes']), 'next_id' => $next];
}

/** @param array<string, mixed> $row */
function flow_notes_store_canonical(array $row): string
{
    $sort = static function (array &$value) use (&$sort): void {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $sort($item);
            }
        }
        unset($item);
        ksort($value);
    };
    $sort($row);
    $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return is_string($json) ? $json : '';
}

function flow_notes_store_refuse_mass_delete(int $total, int $drop): bool
{
    if ($drop <= 0) {
        return false;
    }
    $overCount = $drop > 20;
    $overShare = $total > 0 && ($drop / $total) > 0.05;
    if (!$overCount && !$overShare) {
        return false;
    }
    error_log('Anteckningar: radering vägras (' . $drop . ' av ' . $total . ').');

    return true;
}

/**
 * Skriver bara nya och ändrade rader. Raderar bara id som saknas mot
 * föregående ögonblicksbild. Tom lista raderar inget.
 *
 * @param array{next_id:int,notes:list<array<string,mixed>>} $data
 * @param ?array{next_id:int,notes:list<array<string,mixed>>} $known Läsningen före ändringen (samma rader som storedPayloads ger).
 */
function flow_notes_store_replace(PDO $pdo, array $data, ?array $known = null): void
{
    $before = [];
    if ($known !== null) {
        foreach ($known['notes'] as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $before[(int) $row['id']] = $row;
            }
        }
    } else {
        foreach (flow_notes_repo($pdo)->storedPayloads() as $dbRow) {
            $id = (int) ($dbRow['id'] ?? 0);
            $row = json_decode((string) ($dbRow['payload'] ?? ''), true);
            if ($id <= 0 || !is_array($row)) {
                continue;
            }
            $row['id'] = $id;
            $before[$id] = $row;
        }
    }
    $after = [];
    $maxId = 0;
    foreach ($data['notes'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $row['id'] = $id;
        $after[$id] = $row;
        if ($id > $maxId) {
            $maxId = $id;
        }
    }
    foreach ($after as $id => $row) {
        if (isset($before[$id]) && flow_notes_store_canonical($before[$id]) === flow_notes_store_canonical($row)) {
            continue;
        }
        $payload = flow_notes_store_payload($row);
        if ($payload === null) {
            throw new RuntimeException('Kunde inte spara anteckningen.');
        }
        flow_notes_store_upsert($pdo, $id, $payload);
    }
    if ($after === []) {
        if ($before !== []) {
            error_log('Anteckningar: tom lista, inget raderas (' . count($before) . ' rader).');
        }
    } else {
        $drop = [];
        foreach ($before as $id => $_row) {
            if (!isset($after[$id])) {
                $drop[] = $id;
            }
        }
        if (!flow_notes_store_refuse_mass_delete(count($before), count($drop))) {
            foreach ($drop as $id) {
                flow_notes_store_delete_id($pdo, $id);
            }
        }
    }
    $next = (int) ($data['next_id'] ?? 1);
    if ($maxId >= $next) {
        $next = $maxId + 1;
    }
    flow_notes_store_put_state($pdo, $next, 1);
}

/** @return array{next_id:int,notes:list<array<string,mixed>>} */
function flow_notes_store_load(): array
{
    $empty = flow_notes_store_empty();
    // Explicit sql-flagga (cutover har importerat): notes.json läses inte som reserv.
    $sqlOnly = function_exists('flow_data_type_forced') && flow_data_type_forced('sql', 'notes');
    $pdo = flow_notes_store_pdo();
    if (!$pdo instanceof PDO) {
        if ($sqlOnly) {
            error_log('Anteckningar: SQL saknas, ingen JSON-reserv.');

            return $empty;
        }
        return flow_notes_json_read() ?? $empty;
    }
    try {
        flow_notes_store_ensure($pdo);
        $sql = flow_notes_store_read_sql($pdo);
    } catch (Throwable) {
        error_log('Anteckningar: SQL-läsning misslyckades.');

        return $empty;
    }
    if ($sqlOnly || flow_notes_store_is_imported($pdo) || $sql['notes'] !== []) {
        return $sql;
    }
    $json = flow_notes_json_read();

    return $json ?? $empty;
}

/**
 * @template T
 * @param callable(array{next_id:int,notes:list<array<string,mixed>>}, PDO):T $fn
 * @return T
 */
function flow_notes_store_mutate(callable $fn): mixed
{
    $pdo = flow_notes_store_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Kunde inte spara anteckningen.');
    }
    if (!flow_pdo_tx_busy($pdo)) {
        flow_notes_store_ensure($pdo);
    }
    return flow_pdo_transaction($pdo, static function (PDO $pdo) use ($fn): mixed {
        if (flow_copy_core()) {
            flow_notes_repo($pdo)->lockState();
        }
        if (!flow_notes_store_is_imported($pdo)) {
            $copied = flow_notes_store_copy_json($pdo);
            $state = flow_notes_store_state($pdo);
            $next = max($copied['next_id'], $state['next_id']);
            flow_notes_store_put_state($pdo, $next, 0);
        }
        $data = flow_notes_store_read_sql($pdo);
        // Före-tillståndet är den läsning vi redan gjort (fn tar &$data, kopian är billig tills den ändras).
        $before = $data;
        $result = $fn($data, $pdo);
        flow_notes_store_replace($pdo, $data, $before);

        return $result;
    });
}

function flow_notes_store_delete_one(PDO $pdo, int $id): void
{
    flow_pdo_transaction($pdo, static function (PDO $pdo) use ($id): void {
        if (!flow_notes_store_is_imported($pdo)) {
            $copied = flow_notes_store_copy_json($pdo);
            $state = flow_notes_store_state($pdo);
            flow_notes_store_put_state($pdo, max($copied['next_id'], $state['next_id']), 1);
        }
        if (!flow_notes_repo($pdo)->hasId($id)) {
            throw new InvalidArgumentException('Anteckningen saknas.');
        }
        flow_notes_store_delete_id($pdo, $id);
    });
}
