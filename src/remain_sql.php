<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/datarest/DataRestRepository.php';

/**
 * JSON → SQL för de lager som kan bytas utan att ett tomt SQL-läge
 * betyder «börja om». Filen lämnas kvar. Den raderas inte och döps inte om.
 *
 * Läget är sql tills typen står i data-json-types (rollback).
 * Saknas SQL-raden läses filen. Importen skriver bara om SQL saknar dokumentet.
 * dry saknas betyder dry=1.
 *
 * Inte med här, eftersom ett tomt eller äldre SQL-läge kan skicka om eller
 * importera om: sms_sent, fellogg_open_asks. (graph_daily, graph_poll, sent_check och classify_pending är bara SQL:
 * filen läses högst en gång när raden saknas och skrivs aldrig, se flow_remain_doc_seed.)
 */

/** @return list<string> */
function flow_remain_sql_ids(): array
{
    return [
        'app_errors',
        'sent_scan',
        'graph_state',
    ];
}

/** Kunden som körs nu (1 när tenantläget är av). */
function flow_remain_tenant(): int
{
    return function_exists('flow_tenant_config_tenant') ? max(1, flow_tenant_config_tenant()) : 1;
}

/**
 * Nyckeln i json_docs. PK doc_key är global (KOM-34), så kund > 1 får ett eget suffix och kolliderar aldrig med kund 1
 * (som behåller sitt id oförändrat). Högst 64 tecken.
 */
function flow_remain_tenant_doc_key(string $id): string
{
    $t = flow_remain_tenant();

    return $t <= 1 ? $id : substr($id, 0, 64 - strlen(':t' . $t)) . ':t' . $t;
}

function flow_remain_load(): void
{
    static $busy = false;
    if ($busy) {
        return;
    }
    $busy = true;
    foreach (['flags.php', 'datastore.php', 'data_cutover_all.php', 'log_store.php'] as $file) {
        $path = __DIR__ . '/' . $file;
        if (is_file($path)) {
            require_once $path;
        }
    }
    $busy = false;
}

function flow_remain_sql_mode(string $id): string
{
    flow_remain_load();
    if (!in_array($id, flow_remain_sql_ids(), true)) {
        return 'json';
    }
    if (function_exists('flow_data_type_forced') && flow_data_type_forced('json', $id)) {
        return 'json';
    }

    return 'sql';
}

function flow_remain_wants_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];

    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_remain_pdo(): ?PDO
{
    if (function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }

    return null;
}

function flow_remain_json_ext(): string
{
    return '.js' . 'on';
}

function flow_remain_json_path(string $id): string
{
    $ext = flow_remain_json_ext();
    $data = function_exists('flow_data_dir') ? flow_data_dir() : '';
    $inkorg = function_exists('flow_inkorg_dir') ? flow_inkorg_dir() : '';

    return match ($id) {
        'sent_scan' => $data . '/graph-sent-scan' . $ext,
        'sent_check' => $data . '/graph-sent-check' . $ext,
        'classify_pending' => $inkorg . '/classify-pending' . $ext,
        'graph_state' => $inkorg . '/graph-state' . $ext,
        'app_errors' => function_exists('flow_app_errors_path') ? flow_app_errors_path() : '',
        // Bara engångsimport vid saknad SQL-rad. Filerna skrivs aldrig.
        'foranmalan_queue' => function_exists('flow_foranmalan_pdf_webhook_legacy_path') ? flow_foranmalan_pdf_webhook_legacy_path() : '',
        'lm_fastighet_cache' => function_exists('flow_rot_lm_cache_path') ? flow_rot_lm_cache_path() : '',
        default => '',
    };
}

/** @return array<string, mixed>|null */
function flow_remain_json_read(string $id): ?array
{
    // Diskfilerna är kund 1:s. Andra kunder har bara SQL.
    if (flow_remain_tenant() > 1) {
        return null;
    }
    $path = flow_remain_json_path($id);
    if ($path === '' || !is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
}

/**
 * Skriver samma sökväg. Ingen rename och ingen unlink.
 *
 * @param array<string, mixed> $doc
 */
function flow_remain_json_write(string $id, array $doc): bool
{
    if (flow_remain_tenant() > 1) {
        return false;
    }
    $path = flow_remain_json_path($id);
    if ($path === '') {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }

    return file_put_contents($path, $json, LOCK_EX) !== false;
}

function flow_remain_doc_blank(array $doc): bool
{
    if ($doc === []) {
        return true;
    }
    foreach ($doc as $value) {
        if ($value === [] || $value === '' || $value === null || $value === 0 || $value === '0') {
            continue;
        }
        if (is_array($value) && $value === []) {
            continue;
        }

        return false;
    }

    return true;
}

function flow_remain_doc_module(string $id): ?array
{
    if (!in_array($id, ['sent_scan', 'sent_check', 'graph_state', 'graph_daily', 'graph_poll', 'classify_pending', 'foranmalan_queue', 'lm_fastighet_cache', 'netowner_cache'], true)) {
        return null;
    }
    if (!function_exists('flow_migrate_find')) {
        return null;
    }
    $module = flow_migrate_find($id);
    if (!is_array($module) || !empty($module['missing']) || (string) ($module['table'] ?? '') === '') {
        return null;
    }

    return $module;
}

function flow_remain_doc_ensure(PDO $pdo, string $id): void
{
    $module = flow_remain_doc_module($id);
    if ($module === null || !function_exists('flow_migrate_ensure')) {
        return;
    }
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_migrate_ensure($pdo, $module);
}

/** Minne per request, nyckel tenant + id. Rensas av varje skrivväg och av flow_remain_doc_memo_reset(). */
function flow_remain_doc_memo_reset(?string $id = null): void
{
    if ($id === null) {
        unset($GLOBALS['_FLOW_REMAIN_DOC_MEMO']);

        return;
    }
    unset($GLOBALS['_FLOW_REMAIN_DOC_MEMO'][flow_remain_tenant() . '|' . $id]);
}

/**
 * Läser hela dokumentet. Utan $fresh återanvänds avkodningen inom requesten (en kopia, arrayer är värden).
 * Läs-ändra-skriv ska ha $fresh = true. Null (saknas/fel) cachas inte.
 *
 * @return array<string, mixed>|null
 */
function flow_remain_doc_get(string $id, bool $fresh = false): ?array
{
    $mk = flow_remain_tenant() . '|' . $id;
    if (!$fresh && isset($GLOBALS['_FLOW_REMAIN_DOC_MEMO'][$mk]) && flow_remain_pdo() instanceof PDO) {
        return $GLOBALS['_FLOW_REMAIN_DOC_MEMO'][$mk];
    }
    $doc = flow_remain_doc_read($id);
    if ($doc === null) {
        unset($GLOBALS['_FLOW_REMAIN_DOC_MEMO'][$mk]);
    } else {
        $GLOBALS['_FLOW_REMAIN_DOC_MEMO'][$mk] = $doc;
    }

    return $doc;
}

/** @return array<string, mixed>|null */
function flow_remain_doc_read(string $id): ?array
{
    $module = flow_remain_doc_module($id);
    $pdo = flow_remain_pdo();
    if ($module === null || !$pdo instanceof PDO) {
        return null;
    }
    $table = (string) $module['table'];
    $pk = (string) ($module['primary_key'] ?? 'doc_key');
    try {
        $raw = flow_datarest_repo($pdo)->payloadColumn(
            flow_migrate_ident($pdo, $table),
            flow_migrate_ident($pdo, $pk),
            flow_remain_tenant_doc_key($id)
        );
    } catch (Throwable) {
        return null;
    }
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $doc = json_decode($raw, true);

    return is_array($doc) ? $doc : null;
}

/** @param array<string, mixed> $doc */
function flow_remain_doc_put(string $id, array $doc): bool
{
    $module = flow_remain_doc_module($id);
    $pdo = flow_remain_pdo();
    if ($module === null || !$pdo instanceof PDO) {
        return false;
    }
    $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    flow_remain_doc_memo_reset($id);
    try {
        flow_remain_doc_ensure($pdo, $id);
        $table = flow_migrate_ident($pdo, (string) $module['table']);
        $pk = flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? 'doc_key'));
        $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        flow_datarest_repo($pdo)->remainUpsert(
            $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql',
            $table,
            $pk,
            flow_remain_tenant_doc_key($id),
            $json,
            $at
        );

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Engångsimport för dokument som bara bor i SQL. Finns raden returneras den.
 * Saknas raden och en gammal fil har innehåll, kopieras filen in (utan att skriva över en rad
 * som en annan process hann skapa) och läses sedan tillbaka. Filen skrivs aldrig.
 * Null betyder att SQL saknas eller att det inte finns något att läsa.
 *
 * @return array<string, mixed>|null
 */
function flow_remain_doc_seed(string $id): ?array
{
    $doc = flow_remain_doc_get($id);
    if ($doc !== null) {
        return $doc;
    }
    $old = flow_remain_json_read($id);
    $module = flow_remain_doc_module($id);
    $pdo = flow_remain_pdo();
    $json = is_array($old) && $old !== [] ? json_encode($old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
    if (!is_string($json) || $module === null || !$pdo instanceof PDO) {
        return null;
    }
    flow_remain_doc_memo_reset($id);
    try {
        flow_remain_doc_ensure($pdo, $id);
        flow_datarest_repo($pdo)->remainInsertIfMissing(
            $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql',
            flow_migrate_ident($pdo, (string) $module['table']),
            flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? 'doc_key')),
            flow_remain_tenant_doc_key($id),
            $json,
            function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')
        );
    } catch (Throwable) {
        return null;
    }

    return flow_remain_doc_get($id, true);
}

/**
 * Läs, ändra och skriv dokumentet i en transaktion med radlås, så två samtidiga
 * ändringar inte skriver över varandra. $fn får dokumentet (tomt om det saknas) och
 * returnerar det nya dokumentet, eller null för oförändrat. False om SQL saknas eller skrivningen faller.
 *
 * @param callable(array<string, mixed>): ?array<string, mixed> $fn
 */
function flow_remain_doc_update(string $id, callable $fn): bool
{
    $module = flow_remain_doc_module($id);
    $pdo = flow_remain_pdo();
    if ($module === null || !$pdo instanceof PDO) {
        return false;
    }
    flow_remain_doc_memo_reset($id);
    try {
        flow_remain_doc_ensure($pdo, $id);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $table = flow_migrate_ident($pdo, (string) $module['table']);
        $pk = flow_migrate_ident($pdo, (string) ($module['primary_key'] ?? 'doc_key'));
        $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        // Raden finns innan transaktionen (gammal fil eller tom), så radlåset har något att ta.
        if (flow_remain_doc_get($id, true) === null && flow_remain_doc_seed($id) === null) {
            flow_datarest_repo($pdo)->remainInsertIfMissing($mysql, $table, $pk, flow_remain_tenant_doc_key($id), '{}', $at);
        }
        flow_pdo_transaction($pdo, static function (PDO $pdo) use ($fn, $id, $mysql, $table, $pk, $at): void {
            $repo = flow_datarest_repo($pdo);
            $key = flow_remain_tenant_doc_key($id);
            $raw = $repo->remainPayloadLocked($mysql, $table, $pk, $key);
            $doc = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $new = $fn(is_array($doc) ? $doc : []);
            if ($new === null) {
                return;
            }
            $json = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                throw new RuntimeException('Dokumentet kan inte sparas.');
            }
            $repo->remainUpsert($mysql, $table, $pk, $key, $json, $at);
        });
        flow_remain_doc_memo_reset($id);

        return true;
    } catch (Throwable) {
        flow_remain_doc_memo_reset($id);

        return false;
    }
}

/** @return array{json:int,sql:int,inserted:int,skipped:int,replaced:int} */
function flow_remain_count_blank(): array
{
    return ['json' => 0, 'sql' => 0, 'inserted' => 0, 'skipped' => 0, 'replaced' => 0];
}

/** @return array{json:int,sql:int,inserted:int,skipped:int,replaced:int} */
function flow_remain_import_doc(string $id, bool $dry, bool $replace): array
{
    $out = flow_remain_count_blank();
    $json = flow_remain_json_read($id);
    $jsonOk = is_array($json) && !flow_remain_doc_blank($json);
    $out['json'] = $jsonOk ? 1 : 0;
    $sql = flow_remain_doc_get($id);
    $sqlOk = is_array($sql) && !flow_remain_doc_blank($sql);
    $out['sql'] = $sqlOk ? 1 : 0;
    if (!$jsonOk) {
        if ($sqlOk) {
            $out['skipped'] = 1;
        }

        return $out;
    }
    if ($sqlOk && !$replace) {
        $out['skipped'] = 1;

        return $out;
    }
    if ($dry) {
        $out['inserted'] = $sqlOk ? 0 : 1;
        $out['replaced'] = $sqlOk ? 1 : 0;

        return $out;
    }
    if (!flow_remain_doc_put($id, $json)) {
        return $out;
    }
    $out['inserted'] = $sqlOk ? 0 : 1;
    $out['replaced'] = $sqlOk ? 1 : 0;
    $out['sql'] = 1;

    return $out;
}

/** @return array{json:int,sql:int,inserted:int,skipped:int,replaced:int} */
function flow_remain_import_errors(bool $dry): array
{
    $out = flow_remain_count_blank();
    $path = flow_remain_json_path('app_errors');
    $lines = ($path !== '' && function_exists('flow_log_text_lines')) ? flow_log_text_lines($path) : [];
    $out['json'] = count($lines);
    $pdo = function_exists('flow_log_pdo_raw') ? flow_log_pdo_raw() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_log_import_lines_kind')) {
        return $out;
    }
    if (function_exists('flow_log_ensure')) {
        flow_log_ensure($pdo);
    }
    $ready = function_exists('flow_log_table_exists') && flow_log_table_exists($pdo, 'log_lines');
    if (!$ready) {
        return $out;
    }
    $part = flow_log_import_lines_kind($pdo, 'app_error', $path, $dry);
    $out['inserted'] = $dry ? (int) ($part['would'] ?? 0) : (int) ($part['imported'] ?? 0);
    $out['skipped'] = (int) ($part['skipped_dupe'] ?? 0) + (int) ($part['skipped_invalid'] ?? 0) + (int) ($part['skipped_stale'] ?? 0);
    if (function_exists('flow_log_line_count')) {
        $out['sql'] = flow_log_line_count($pdo, 'app_error');
    }

    return $out;
}

/**
 * Kopierar JSON till SQL. Skriver inte över ett ifyllt SQL-dokument
 * om replace inte är satt. Rör inte filen.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_remain_import(array $input): array
{
    $dry = flow_remain_wants_dry($input);
    $replace = !empty($input['replace']) && ($input['replace'] === 1 || $input['replace'] === '1' || $input['replace'] === true);
    $asked = $input['stores'] ?? null;
    $ids = flow_remain_sql_ids();
    if (is_array($asked) && $asked !== []) {
        $ids = array_values(array_intersect($ids, array_map('strval', $asked)));
    } elseif (is_string($asked) && $asked !== '' && $asked !== 'all') {
        $ids = array_values(array_intersect(flow_remain_sql_ids(), array_map('trim', explode(',', $asked))));
    }
    $stores = [];
    foreach ($ids as $id) {
        $stores[$id] = match ($id) {
            'app_errors' => flow_remain_import_errors($dry),
            default => flow_remain_import_doc($id, $dry, $replace),
        };
    }

    return [
        'ok' => true,
        'action' => 'remain.import',
        'dry' => $dry ? 1 : 0,
        'replace' => $replace ? 1 : 0,
        'stores' => $stores,
    ];
}

function flow_remain_export_doc(string $id): bool
{
    $doc = match ($id) {
        default => flow_remain_doc_get($id),
    };
    if (!is_array($doc) || flow_remain_doc_blank($doc)) {
        return true;
    }

    return flow_remain_json_write($id, $doc);
}

function flow_remain_export_errors(): bool
{
    $path = flow_remain_json_path('app_errors');
    if ($path === '' || !function_exists('flow_log_lines_decoded') || !function_exists('flow_log_line_hash')) {
        return false;
    }
    $rows = flow_log_lines_decoded('app_error');
    if ($rows === null) {
        return true;
    }
    $have = [];
    if (is_file($path)) {
        foreach (preg_split("/\n/", (string) file_get_contents($path)) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $have[flow_log_line_hash($line)] = true;
            }
        }
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $extra = '';
    foreach ($rows as $row) {
        $line = json_encode($row, $flags);
        if (!is_string($line) || $line === '') {
            continue;
        }
        $hash = flow_log_line_hash($line);
        if (isset($have[$hash])) {
            continue;
        }
        $have[$hash] = true;
        $extra .= $line . "\n";
    }
    if ($extra === '') {
        return true;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    return file_put_contents($path, $extra, FILE_APPEND | LOCK_EX) !== false;
}

/**
 * json: kopiera SQL till filen om SQL har innehåll, sätt rollback.
 * sql: lämnar json-läget och tar in filen (replace) så markören inte ligger kvar i SQL.
 * Filen raderas inte.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_remain_set_storage(array $input): array
{
    $id = trim((string) ($input['type'] ?? $input['store'] ?? ''));
    $mode = trim((string) ($input['mode'] ?? ''));
    if (!in_array($id, flow_remain_sql_ids(), true) || ($mode !== 'sql' && $mode !== 'json')) {
        return ['ok' => false, 'error' => 'type och mode saknas.', 'dry' => 1, 'written' => false];
    }
    $dry = flow_remain_wants_dry($input);
    $before = flow_remain_sql_mode($id);
    if ($dry) {
        return [
            'ok' => true,
            'action' => 'remain.storage',
            'dry' => 1,
            'written' => false,
            'type' => $id,
            'mode' => $mode,
            'current' => $before,
        ];
    }
    if ($mode === 'json') {
        $exported = $id === 'app_errors' ? flow_remain_export_errors() : flow_remain_export_doc($id);
        if (!$exported) {
            return ['ok' => false, 'error' => 'SQL gick inte att skriva till filen.', 'dry' => 0, 'written' => false, 'type' => $id, 'current' => $before];
        }
    } elseif ($before === 'json') {
        $copied = match ($id) {
            'app_errors' => flow_remain_import_errors(false),
            default => flow_remain_import_doc($id, false, true),
        };
        if ($id !== 'app_errors' && (int) ($copied['json'] ?? 0) === 1 && (int) ($copied['sql'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => 'Filen gick inte att läsa in i SQL.', 'dry' => 0, 'written' => false, 'type' => $id, 'current' => $before];
        }
    }
    if (!function_exists('flow_data_type_mark') || !flow_data_type_mark($id, $mode)) {
        return ['ok' => false, 'error' => 'Flaggan gick inte att sätta.', 'dry' => 0, 'written' => false, 'type' => $id, 'current' => flow_remain_sql_mode($id)];
    }

    return [
        'ok' => true,
        'action' => 'remain.storage',
        'dry' => 0,
        'written' => true,
        'type' => $id,
        'mode' => $mode,
        'current' => flow_remain_sql_mode($id),
    ];
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_remain_import_dispatch(array $input): array
{
    require_once __DIR__ . '/datarest/DataRestApi.php';

    return flow_datarest_api_remain_import($input);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_remain_storage_dispatch(array $input): array
{
    require_once __DIR__ . '/datarest/DataRestApi.php';

    return flow_datarest_api_remain_storage($input);
}
