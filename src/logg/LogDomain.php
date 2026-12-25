<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/LogRepository.php';
require_once dirname(__DIR__) . '/calendar/GraphLogRepository.php';

/**
 * Loggar och cache som tidigare låg i JSON.
 * Tabellerna skapas i repositoryt. src/db.php ändras inte.
 * Saknas SQL läses JSON som reserv. Skrivning till JSON sker bara när SQL saknas.
 * Hook logs.import är idempotent. dry saknas betyder dry=1 och skriver inget.
 * who_diag äldre än sparfönstret räknas inte: importen beskär dem annars direkt,
 * och nästa dry=1 ser samma filrader som nya. logs.dedupe tar bort extra rader
 * med samma kind och line_hash. dry saknas betyder dry=1 där också.
 * Inget utskick.
 */

function flow_log_wants_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];
    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_log_pdo_raw(): ?PDO
{
    $injected = $GLOBALS['_FLOW_LOG_PDO'] ?? null;
    if ($injected instanceof PDO) {
        return $injected;
    }
    if (!function_exists('flow_driver') || flow_driver() !== 'mysql') {
        return null;
    }
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    return $store->pdo();
}

function flow_log_pdo(): ?PDO
{
    $pdo = flow_log_pdo_raw();
    if (!$pdo instanceof PDO) {
        return null;
    }
    // CREATE som kastar får inte svälja själva noteringen. Tabellerna finns redan.
    try {
        flow_log_ensure($pdo);
    } catch (Throwable) {
    }

    return $pdo;
}

/** @return list<string> */
function flow_log_kinds(): array
{
    return [
        'calendar_log',
        'graph_events',
        'graph_week',
        'who_picks',
        'who_diag',
        'reminder_follow',
        'reminder_hook',
        'webshop_orders',
        'app_error',
        'fellogg_open_asks',
    ];
}

function flow_log_now(): string
{
    return function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
}

function flow_log_doc_get(string $key): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_docs')) {
            return null;
        }
        return flow_log_doc_get_pdo($pdo, $key);
    } catch (Throwable) {
        return null;
    }
}

function flow_log_flag(PDO $pdo, string $kind): bool
{
    return flow_log_doc_get_pdo($pdo, 'flag:' . $kind) !== null;
}

function flow_log_flag_set(PDO $pdo, string $kind): void
{
    flow_log_doc_put_pdo($pdo, 'flag:' . $kind, ['ok' => true]);
}

function flow_log_json_file(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** @return list<string> */
function flow_log_text_lines(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $out = [];
    foreach ($lines as $line) {
        $line = trim((string) $line);
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return $out;
}

function flow_log_line_hash(string $line): string
{
    return hash('sha256', $line);
}

function flow_log_who_diag_cutoff(): string
{
    $keep = defined('FLOW_WHO_DIAG_KEEP') ? (int) FLOW_WHO_DIAG_KEEP : 3 * 24 * 60 * 60;
    return date('Y-m-d H:i:s', time() - $keep);
}

/**
 * Samma rad två gånger i filen, eller en rad som redan ligger i SQL, är en dubblett.
 * Ogiltig JSON skrivs inte. who_diag med at äldre än sparfönstret skrivs inte:
 * beskärningen tar bort den direkt och nästa dry=1 skulle räkna den igen.
 *
 * @param list<string> $lines
 * @return array{lines:list<string>,skipped_dupe:int,skipped_invalid:int,skipped_stale:int}
 */
function flow_log_classify_lines(PDO $pdo, string $kind, array $lines): array
{
    $keep = [];
    $skippedDupe = 0;
    $skippedInvalid = 0;
    $skippedStale = 0;
    $seen = [];
    $cutoff = '';
    if ($kind === 'who_diag') {
        $cutoff = flow_log_who_diag_cutoff();
    } elseif (in_array($kind, flow_log_retention_kinds(), true)) {
        // Annars läser nästa append in rensade rader igen ur den gamla JSONL-filen.
        $cutoff = date('Y-m-d H:i:s', time() - flow_log_retention_days() * 86400);
    }
    // Ett svep för filens hashar, inte en fråga per rad (#577).
    $hashes = [];
    foreach ($lines as $line) {
        if (is_string($line) && trim($line) !== '') {
            $hashes[] = flow_log_line_hash(trim($line));
        }
    }
    $existing = $hashes === [] ? [] : flow_log_line_hash_set($pdo, $kind, $hashes);
    foreach ($lines as $line) {
        if (!is_string($line)) {
            $skippedInvalid++;
            continue;
        }
        $line = trim($line);
        if ($line === '') {
            $skippedInvalid++;
            continue;
        }
        $hash = flow_log_line_hash($line);
        if (isset($seen[$hash]) || isset($existing[flow_log_line_key($hash)])) {
            $skippedDupe++;
            $seen[$hash] = true;
            continue;
        }
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            $skippedInvalid++;
            continue;
        }
        if ($cutoff !== '') {
            $at = trim((string) ($decoded['at'] ?? ''));
            if ($at !== '' && $at < $cutoff) {
                $skippedStale++;
                continue;
            }
        }
        $seen[$hash] = true;
        $keep[] = $line;
    }
    return [
        'lines' => $keep,
        'skipped_dupe' => $skippedDupe,
        'skipped_invalid' => $skippedInvalid,
        'skipped_stale' => $skippedStale,
    ];
}

/** @return array{would:int,imported:int,skipped_dupe:int,skipped_invalid:int,skipped_stale:int} */
function flow_log_import_blank(): array
{
    return [
        'would' => 0,
        'imported' => 0,
        'skipped_dupe' => 0,
        'skipped_invalid' => 0,
        'skipped_stale' => 0,
    ];
}

/** @return list<array<string, mixed>>|null */
function flow_log_lines_decoded(string $kind): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_lines')) {
            return null;
        }
        $count = flow_log_line_count($pdo, $kind);
        if ($count === 0 && !flow_log_flag($pdo, $kind)) {
            return null;
        }
        $out = flow_log_lines_payloads($pdo, $kind);

        return $out;
    } catch (Throwable) {
        return null;
    }
}

/**
 * app_error nyast först för läs-API:t (src/fellogg_api.php). Bara läsning: delad PDO utan flow_log_ensure, ingen fil.
 * Utan SQL-lager kastar den (API:t svarar 500).
 *
 * @return list<array<string, mixed>>
 */
function flow_log_app_error_newest(int $limit, string $since = '', string $fingerprint = '', string $surface = ''): array
{
    $pdo = flow_log_pdo_raw();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('fellogg: inget SQL-lager');
    }
    $out = [];
    foreach (flow_log_repo($pdo)->appErrorNewest($limit, $since, $fingerprint, $surface) as $payload) {
        $row = json_decode($payload, true);
        if (!is_array($row)) {
            continue;
        }
        if ($fingerprint !== '' && !str_starts_with(strtolower((string) ($row['fingerprint'] ?? '')), $fingerprint)) {
            continue;
        }
        if ($surface !== '' && (string) ($row['surface'] ?? '') !== $surface) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * app_error efter markören, äldst först, avkodade med radens id (src/fellogg_github.php). Bara läsning, ingen ensure.
 *
 * @return list<array{id:int, row:array<string, mixed>}>
 */
function flow_log_app_error_after(int $afterId, string $since = '', int $limit = 200): array
{
    $pdo = flow_log_pdo_raw();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $out = [];
    foreach (flow_log_repo($pdo)->appErrorAfter($afterId, $since, $limit) as $r) {
        $row = json_decode($r['payload'], true);
        $out[] = ['id' => $r['id'], 'row' => is_array($row) ? $row : []];
    }

    return $out;
}

function flow_log_kind_raw(string $kind): ?string
{
    if ($kind === 'app_error' && function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'json') {
        return null;
    }
    $rows = flow_log_lines_decoded($kind);
    if ($rows === null) {
        return null;
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $lines = [];
    $seen = [];
    foreach ($rows as $row) {
        $line = json_encode($row, $flags);
        if (!is_string($line)) {
            continue;
        }
        $id = trim((string) ($row['fingerprint'] ?? '')) . '|' . trim((string) ($row['time'] ?? '')) . '|' . trim((string) ($row['message'] ?? ''));
        $seen[$id] = true;
        $lines[] = $line;
    }
    // Den delade filen är plattformens (kund 1). Kund ≠ 1 får bara sina egna rader.
    $mergeFile = $kind === 'app_error' && flow_log_import_from_shared_files();
    if ($mergeFile && function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'sql') {
        $flagPdo = function_exists('flow_log_pdo') ? flow_log_pdo() : null;
        if ($flagPdo instanceof PDO && flow_log_flag($flagPdo, 'app_error')) {
            $mergeFile = false;
        }
    }
    if ($mergeFile && function_exists('flow_app_errors_path')) {
        $path = flow_app_errors_path();
        $file = is_file($path) ? (string) @file_get_contents($path) : '';
        foreach (preg_split("/\n/", $file) ?: [] as $extra) {
            $extra = trim((string) $extra);
            if ($extra === '') {
                continue;
            }
            $row = json_decode($extra, true);
            if (!is_array($row) || (int) ($row['tenant_id'] ?? 1) > 1) {
                continue; // rader utan tenant_id är kund 1:s
            }
            $id = trim((string) ($row['fingerprint'] ?? '')) . '|' . trim((string) ($row['time'] ?? '')) . '|' . trim((string) ($row['message'] ?? ''));
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $lines[] = $extra;
        }
    }
    if ($lines === []) {
        return '';
    }

    return implode("\n", $lines) . "\n";
}

/**
 * Varför SQL-append föll. En rad per typ och anrop i PHP:s fellogg (ingen fil under data/).
 * Utan orsak syntes bara att JSONL-reserven växte (who_diag, app_errors).
 */
function flow_log_append_failed(string $kind, string $step, ?Throwable $e = null): void
{
    $reason = $step . ($e instanceof Throwable ? ': ' . get_class($e) . ' ' . mb_substr($e->getMessage(), 0, 200) : '');
    $GLOBALS['_FLOW_LOG_APPEND_FAIL'][$kind] = $reason;
    static $said = [];
    if (isset($said[$kind])) {
        return;
    }
    $said[$kind] = true;
    error_log('flow log_lines append ' . $kind . ' föll: ' . $reason);
}

function flow_log_line_append_raw(string $kind, string $line): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            flow_log_append_failed($kind, 'ingen_pdo');
            return false;
        }
        try {
            flow_log_import_kind($kind, $pdo, false, true);
        } catch (Throwable $e) {
            // Importen av gamla filrader får inte stoppa den nya raden.
            flow_log_append_failed($kind, 'import', $e);
        }
        $line = trim($line);
        if ($line === '') {
            return true;
        }
        $decoded = json_decode($line, true);
        $at = is_array($decoded) ? trim((string) ($decoded['at'] ?? $decoded['time'] ?? '')) : '';
        flow_log_line_insert($pdo, $kind, flow_log_line_hash($line), $at, $line);
        if ($kind === 'who_diag') {
            flow_log_who_diag_prune($pdo);
        }
        if ($kind === 'app_error') {
            flow_log_app_error_trim($pdo);
        }
        return true;
    } catch (Throwable $e) {
        flow_log_append_failed($kind, 'insert', $e);
        return false;
    }
}

function flow_log_calendar_source(PDO $pdo): ?array
{
    if (function_exists('flow_sql_doc_get') && flow_log_table_exists($pdo, 'json_docs')) {
        try {
            $doc = flow_sql_doc_get($pdo, 'calendar_log');
            if (is_array($doc)) {
                return $doc;
            }
        } catch (Throwable) {
        }
    }
    if (!function_exists('flow_calendar_log_path')) {
        return null;
    }
    return flow_log_json_file(flow_calendar_log_path());
}

function flow_log_calendar_save(array $payload): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        flow_log_doc_put_pdo($pdo, 'calendar_log', $payload);
        flow_log_flag_set($pdo, 'calendar_log');
        return true;
    } catch (Throwable) {
        return false;
    }
}

/** @return array<string, array{person:string,at:int}>|null */
function flow_log_who_picks(): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_who_picks')) {
            return null;
        }
        $repo = WhoPickRepository::on($pdo);
        $count = $repo->countRows();
        if ($count === 0 && !flow_log_flag($pdo, 'who_picks')) {
            return null;
        }
        $out = [];
        foreach ($repo->rows() as $row) {
            $key = (string) ($row['pick_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = ['person' => (string) ($row['person'] ?? ''), 'at' => (int) ($row['picked_at'] ?? 0)];
        }
        return $out;
    } catch (Throwable) {
        return null;
    }
}

function flow_log_who_pick_put(string $key, string $personId): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || $key === '' || $personId === '') {
            return false;
        }
        flow_log_import_kind('who_picks', $pdo, false, true);
        WhoPickRepository::on($pdo)->upsert($key, $personId, time());
        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_log_who_diag_append(array $row): bool
{
    $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line)) {
        return false;
    }
    return flow_log_line_append_raw('who_diag', $line);
}

/** @return list<array<string, mixed>>|null */
function flow_log_who_diag_tail(int $limit): ?array
{
    $rows = flow_log_lines_decoded('who_diag');
    if ($rows === null) {
        return null;
    }
    if ($limit > 0 && count($rows) > $limit) {
        $rows = array_slice($rows, -$limit);
    }
    return $rows;
}

/** @return list<array<string, mixed>>|null */
function flow_log_reminder_read(string $kind, int $id, int $sinceTs): ?array
{
    $rows = flow_log_lines_decoded($kind);
    if ($rows === null || $id < 1) {
        return $rows === null ? null : [];
    }
    $out = [];
    foreach ($rows as $row) {
        if ((int) ($row['id'] ?? 0) !== $id) {
            continue;
        }
        $at = strtotime((string) ($row['at'] ?? '')) ?: 0;
        if ($sinceTs > 0 && $at < $sinceTs) {
            continue;
        }
        $out[] = $row;
    }
    usort($out, static function (array $a, array $b): int {
        return strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? ''));
    });
    return $out;
}

/** @return array<string, array<string, mixed>>|null */
function flow_log_webshop_read(): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }

        return flow_webshop_repo($pdo)->readIndex();
    } catch (Throwable) {
        return null;
    }
}

/** @param array<string, array<string, mixed>> $index */
function flow_log_webshop_replace(array $index): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        flow_webshop_repo($pdo)->replaceIndex($index);

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * En lista är en hel hämtning. failed > 0 är samma händelser plus att veckan
 * inte är hel: läsaren får inte ta den för färsk.
 *
 * @param list<array<string, mixed>> $events
 * @return array{events: list<array<string, mixed>>, partial: bool, failed: int}
 */
function flow_log_graph_week_decode(mixed $data): array
{
    $empty = ['events' => [], 'partial' => false, 'failed' => 0];
    if (!is_array($data)) {
        return $empty;
    }
    if (array_is_list($data)) {
        return [
            'events' => array_values(array_filter($data, 'is_array')),
            'partial' => false,
            'failed' => 0,
        ];
    }
    $events = $data['events'] ?? null;
    if (!is_array($events)) {
        return $empty;
    }
    $failed = max(0, (int) ($data['failed'] ?? 0));

    return [
        'events' => array_values(array_filter($events, 'is_array')),
        'partial' => $failed > 0,
        'failed' => $failed,
    ];
}

/** @return array{at: int, events: list<array<string, mixed>>, partial: bool, failed: int}|null */
function flow_log_graph_week_peek(string $key): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || $key === '' || !flow_log_table_exists($pdo, 'log_graph_week')) {
            return null;
        }
        $row = GraphLogRepository::on($pdo)->weekRow($key);
        if (!is_array($row)) {
            return null;
        }
        $decoded = flow_log_graph_week_decode(json_decode((string) ($row['payload'] ?? ''), true));

        return [
            'at' => (int) ($row['cached_at'] ?? 0),
            'events' => $decoded['events'],
            'partial' => $decoded['partial'],
            'failed' => $decoded['failed'],
        ];
    } catch (Throwable) {
        return null;
    }
}

/** Dokumentnyckeln i log_docs (global PK): kund > 1 får eget suffix, kund 1 oförändrad. */
function flow_log_graph_week_want_id(): string
{
    $t = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;

    return $t > 1 ? 'graph_week_want:t' . $t : 'graph_week_want';
}

function flow_log_graph_week_note(string $key, string $company): void
{
    if ($key === '') {
        return;
    }
    $company = function_exists('flow_normalize_company')
        ? (flow_normalize_company($company) ?? flow_company_fallback())
        : $company;
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_docs')) {
            return;
        }
        $doc = flow_log_doc_get_pdo($pdo, flow_log_graph_week_want_id());
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        $next = [];
        $seen = false;
        foreach ($items as $item) {
            if (!is_array($item) || (string) ($item['key'] ?? '') === '') {
                continue;
            }
            if ((string) $item['key'] === $key) {
                $item['company'] = $company;
                $item['at'] = time();
                $seen = true;
            }
            $next[] = $item;
        }
        if (!$seen) {
            $next[] = ['key' => $key, 'company' => $company, 'at' => time()];
        }
        if (count($next) > 12) {
            $next = array_slice($next, -12);
        }
        flow_log_doc_put_pdo($pdo, flow_log_graph_week_want_id(), ['items' => $next]);
    } catch (Throwable) {
    }
}

/** @return list<array{key: string, company: string}> */
function flow_log_graph_week_due(int $limit): array
{
    $limit = max(1, min(4, $limit));
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_docs')) {
            return [];
        }
        $doc = flow_log_doc_get_pdo($pdo, flow_log_graph_week_want_id());
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        $now = time();
        // Cache-åldern för alla önskade nycklar i en tenant-scopad IN-fråga i stället för en peek per post.
        $wantKeys = [];
        foreach ($items as $item) {
            if (is_array($item) && (string) ($item['key'] ?? '') !== '' && (int) ($item['at'] ?? 0) >= $now - 86400) {
                $wantKeys[(string) $item['key']] = true;
            }
        }
        $ages = [];
        if ($wantKeys !== []) {
            try {
                if (flow_log_table_exists($pdo, 'log_graph_week')) {
                    $ages = GraphLogRepository::on($pdo)->cachedAts(array_map('strval', array_keys($wantKeys)));
                }
            } catch (Throwable) {
                $ages = []; // som peek: fel i cachen betyder «ingen cache», veckan hämtas
            }
        }
        $cands = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['key'] ?? '');
            $asked = (int) ($item['at'] ?? 0);
            if ($key === '' || $asked < $now - 86400) {
                continue;
            }
            $cachedAt = (int) ($ages[$key] ?? 0);
            if ($cachedAt > 0 && ($now - $cachedAt) < 90) {
                continue;
            }
            $company = (string) ($item['company'] ?? flow_company_fallback());
            $cands[] = [
                'key' => $key,
                'company' => $company !== '' ? $company : flow_company_fallback(),
                'at' => $asked,
                'i' => count($cands),
            ];
        }
        // Senast efterfrågad först. Färska rader är redan borta och tar ingen plats,
        // så äldre veckor kommer fram samma körning när de nyare redan är inom 90 s.
        usort($cands, static function (array $a, array $b): int {
            $byAt = $b['at'] <=> $a['at'];
            if ($byAt !== 0) {
                return $byAt;
            }

            return $a['i'] <=> $b['i'];
        });
        $out = [];
        foreach (array_slice($cands, 0, $limit) as $cand) {
            $out[] = ['key' => $cand['key'], 'company' => $cand['company']];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Läsning av önskade veckor och cache-ålder. Samma 90 s och samma dygnsgräns
 * som flow_log_graph_week_due. Skapar inga tabeller och skriver ingen rad.
 * Nyckeln och händelserna följer inte med: bara datum, om ett personfilter finns,
 * bolag och ålder i sekunder.
 *
 * @return array{sql: string, want: list<array<string, mixed>>, due: int}
 */
function flow_log_graph_week_observe(): array
{
    $empty = ['sql' => 'av', 'want' => [], 'due' => 0];
    if (!function_exists('flow_log_pdo_raw')) {
        return $empty;
    }
    $pdo = flow_log_pdo_raw();
    if (!$pdo instanceof PDO) {
        return $empty;
    }
    try {
        if (!flow_log_table_exists($pdo, 'log_docs')) {
            return ['sql' => 'saknas', 'want' => [], 'due' => 0];
        }
        $doc = flow_log_doc_get_pdo($pdo, flow_log_graph_week_want_id());
    } catch (Throwable) {
        return ['sql' => 'saknas', 'want' => [], 'due' => 0];
    }
    $items = is_array($doc) && is_array($doc['items'] ?? null) ? $doc['items'] : [];
    $parsed = [];
    foreach ($items as $item) {
        if (!is_array($item) || count($parsed) >= 12) {
            continue;
        }
        $key = (string) ($item['key'] ?? '');
        if ($key === '') {
            continue;
        }
        $parsed[] = [
            'key' => $key,
            'company' => (string) ($item['company'] ?? ''),
            'at' => (int) ($item['at'] ?? 0),
        ];
    }
    $ages = [];
    if ($parsed !== []) {
        try {
            if (flow_log_table_exists($pdo, 'log_graph_week')) {
                $ages = GraphLogRepository::on($pdo)->cachedAts(array_column($parsed, 'key'));
            }
        } catch (Throwable) {
            $ages = [];
        }
    }
    $now = time();
    $want = [];
    $due = 0;
    foreach ($parsed as $item) {
        $parts = explode('|', $item['key'], 4);
        $monday = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($parts[0] ?? ''));
        $mondayDay = $monday instanceof DateTimeImmutable ? $monday->format('Y-m-d') : '';
        $untilRaw = (string) ($parts[2] ?? '');
        $until = $untilRaw === '' ? '' : DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $untilRaw);
        $untilDay = $until instanceof DateTimeImmutable ? $until->format('Y-m-d') : '';
        $company = strtolower($item['company']);
        if (preg_match('/^[a-z0-9_-]{1,16}$/', $company) !== 1) {
            $company = 'okand';
        }
        $cachedAt = $ages[$item['key']] ?? null;
        $cacheAge = is_int($cachedAt) && $cachedAt > 0 ? max(0, $now - $cachedAt) : null;
        $asked = $item['at'];
        $isDue = $asked >= $now - 86400 && !($cacheAge !== null && $cacheAge < 90);
        if ($isDue) {
            $due++;
        }
        $want[] = [
            'monday' => $mondayDay,
            'who' => trim((string) ($parts[1] ?? '')) === '' ? 0 : 1,
            'until' => $untilDay,
            'company' => $company,
            'want_age' => $asked > 0 ? max(0, $now - $asked) : -1,
            'cache_age' => $cacheAge,
            'due' => $isDue ? 1 : 0,
        ];
    }

    return ['sql' => 'ok', 'want' => $want, 'due' => $due];
}

/** @param list<array<string, mixed>> $events */
function flow_log_graph_week_put(string $key, array $events, int $failed = 0): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || $key === '') {
            return false;
        }
        $failed = max(0, $failed);
        $payload = $failed > 0
            ? ['events' => array_values($events), 'partial' => true, 'failed' => $failed]
            : array_values($events);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        $at = time();
        GraphLogRepository::on($pdo)->upsertWeek($key, $at, $json);
        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_log_graph_week_forget(): void
{
    try {
        $pdo = flow_log_pdo();
        if ($pdo instanceof PDO && flow_log_table_exists($pdo, 'log_graph_week')) {
            GraphLogRepository::on($pdo)->deleteWeeks();
        }
    } catch (Throwable) {
    }
}

function flow_log_app_error_append(string $line): bool
{
    return flow_log_line_append_raw('app_error', $line);
}

/** @return list<array<string, mixed>>|null */
function flow_log_open_asks_read(): ?array
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_docs')) {
            return null;
        }
        if (flow_log_doc_get_pdo($pdo, 'fellogg_open_asks') === null && !flow_log_flag($pdo, 'fellogg_open_asks')) {
            return null;
        }
        $doc = flow_log_doc_get_pdo($pdo, 'fellogg_open_asks');
        return is_array($doc) ? $doc : [];
    } catch (Throwable) {
        return null;
    }
}

/** @param list<array<string, mixed>> $asks */
function flow_log_open_asks_write(array $asks): bool
{
    try {
        $pdo = flow_log_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        flow_log_doc_put_pdo($pdo, 'fellogg_open_asks', array_values($asks));
        flow_log_flag_set($pdo, 'fellogg_open_asks');
        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Filerna under data/ är kund 1:s (plattformens). Bara kund 1 läser in dem i SQL eller slår ihop dem med SQL.
 * Okänd kund räknas inte som kund 1. Varje väg som läser en delad fil frågar här, så en ny väg inte glöms.
 */
function flow_log_import_from_shared_files(): bool
{
    try {
        return flow_tenant_param() === 1;
    } catch (Throwable) {
        return false;
    }
}

/**
 * @return array{would:int,imported:int}
 */
function flow_log_import_kind(string $kind, ?PDO $pdo, bool $dry, bool $ready): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!$pdo instanceof PDO) {
        return ['would' => flow_log_import_file_count($kind), 'imported' => 0];
    }
    if (!$ready || !flow_log_table_exists($pdo, 'log_docs')) {
        return ['would' => flow_log_import_file_count($kind), 'imported' => 0];
    }
    return match ($kind) {
        'calendar_log' => flow_log_import_calendar($pdo, $dry),
        'graph_events' => flow_log_import_graph_events($pdo, $dry),
        'graph_week' => flow_log_import_graph_week($pdo, $dry),
        'who_picks' => flow_log_import_who_picks($pdo, $dry),
        'who_diag' => flow_log_import_lines_kind($pdo, 'who_diag', function_exists('flow_who_diag_path') ? flow_who_diag_path() : '', $dry),
        'reminder_follow' => flow_log_import_lines_kind($pdo, 'reminder_follow', function_exists('flow_follow_reminder_audit_path') ? flow_follow_reminder_audit_path() : '', $dry),
        'reminder_hook' => flow_log_import_lines_kind($pdo, 'reminder_hook', function_exists('flow_inbox_reminder_hook_audit_path') ? flow_inbox_reminder_hook_audit_path() : '', $dry),
        'webshop_orders' => flow_log_import_webshop($pdo, $dry),
        'app_error' => flow_log_import_lines_kind($pdo, 'app_error', function_exists('flow_app_errors_path') ? flow_app_errors_path() : '', $dry),
        'fellogg_open_asks' => flow_log_import_open_asks($pdo, $dry),
        default => ['would' => 0, 'imported' => 0],
    };
}

function flow_log_graph_event_file_count(): int
{
    if (!function_exists('flow_gp_events_path')) {
        return 0;
    }
    $map = flow_log_json_file(flow_gp_events_path());
    if ($map === null) {
        return 0;
    }
    $n = 0;
    foreach ($map as $rows) {
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $bookingId => $eventId) {
            if ((int) $bookingId > 0 && trim((string) $eventId) !== '') {
                $n++;
            }
        }
    }
    return $n;
}

function flow_log_import_file_count(string $kind): int
{
    return match ($kind) {
        'calendar_log' => function_exists('flow_calendar_log_path') && is_file(flow_calendar_log_path()) ? 1 : 0,
        'graph_events' => flow_log_graph_event_file_count(),
        'graph_week' => function_exists('flow_gp_week_events_cache_path') && is_array($data = flow_log_json_file(flow_gp_week_events_cache_path())) ? count($data) : 0,
        'who_picks' => function_exists('flow_who_picks_path') && is_array($data = flow_log_json_file(flow_who_picks_path())) ? count($data) : 0,
        'who_diag' => function_exists('flow_who_diag_path') ? count(flow_log_text_lines(flow_who_diag_path())) : 0,
        'reminder_follow' => function_exists('flow_follow_reminder_audit_path') ? count(flow_log_text_lines(flow_follow_reminder_audit_path())) : 0,
        'reminder_hook' => function_exists('flow_inbox_reminder_hook_audit_path') ? count(flow_log_text_lines(flow_inbox_reminder_hook_audit_path())) : 0,
        'webshop_orders' => function_exists('flow_webshop_index_path') && is_array($data = flow_log_json_file(flow_webshop_index_path())) ? count($data) : 0,
        'app_error' => function_exists('flow_app_errors_path') ? count(flow_log_text_lines(flow_app_errors_path())) : 0,
        'fellogg_open_asks' => function_exists('flow_fellogg_open_asks_path') && is_file(flow_fellogg_open_asks_path()) ? 1 : 0,
        default => 0,
    };
}

/** @return array{would:int,imported:int} */
function flow_log_import_calendar(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (flow_log_doc_get_pdo($pdo, 'calendar_log') !== null) {
        return ['would' => 0, 'imported' => 0];
    }
    $source = flow_log_calendar_source($pdo);
    if ($source === null) {
        return ['would' => 0, 'imported' => 0];
    }
    if ($dry) {
        return ['would' => 1, 'imported' => 0];
    }
    flow_log_doc_put_pdo($pdo, 'calendar_log', $source);
    flow_log_flag_set($pdo, 'calendar_log');
    return ['would' => 1, 'imported' => 1];
}

/** @return array{would:int,imported:int} */
function flow_log_import_graph_events(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!function_exists('flow_gp_events_path')) {
        return ['would' => 0, 'imported' => 0];
    }
    $map = flow_log_json_file(flow_gp_events_path());
    if ($map === null) {
        return ['would' => 0, 'imported' => 0];
    }
    $missing = [];
    $repo = GraphLogRepository::on($pdo);
    foreach ($map as $email => $rows) {
        if (!is_string($email) || !is_array($rows)) {
            continue;
        }
        foreach ($rows as $bookingId => $eventId) {
            $bookingId = (int) $bookingId;
            $eventId = trim((string) $eventId);
            if ($bookingId <= 0 || $eventId === '') {
                continue;
            }
            if ($repo->eventMissing($email, $bookingId)) {
                $missing[] = [$email, $bookingId, $eventId];
            }
        }
    }
    if ($dry) {
        return ['would' => count($missing), 'imported' => 0];
    }
    foreach ($missing as [$email, $bookingId, $eventId]) {
        $repo->insertEvent($email, $bookingId, $eventId);
    }
    flow_log_flag_set($pdo, 'graph_events');
    return ['would' => count($missing), 'imported' => count($missing)];
}

function flow_log_import_graph_events_file(bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    $pdo = $dry ? flow_log_pdo_raw() : flow_log_pdo();
    if (!$pdo instanceof PDO) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!$dry) {
        flow_log_ensure($pdo);
    }
    if (!flow_log_table_exists($pdo, 'log_graph_events')) {
        return ['would' => flow_log_import_file_count('graph_events'), 'imported' => 0];
    }
    return flow_log_import_graph_events($pdo, $dry);
}

/** @return array{would:int,imported:int} */
function flow_log_import_graph_week(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!function_exists('flow_gp_week_events_cache_path')) {
        return ['would' => 0, 'imported' => 0];
    }
    $map = flow_log_json_file(flow_gp_week_events_cache_path());
    if ($map === null) {
        return ['would' => 0, 'imported' => 0];
    }
    $missing = 0;
    $repo = GraphLogRepository::on($pdo);
    foreach ($map as $key => $row) {
        if (!is_string($key) || !is_array($row)) {
            continue;
        }
        if (!$repo->weekExists($key)) {
            $missing++;
        }
    }
    if ($dry) {
        return ['would' => $missing, 'imported' => 0];
    }
    $imported = 0;
    foreach ($map as $key => $row) {
        if (!is_string($key) || !is_array($row) || !is_array($row['events'] ?? null)) {
            continue;
        }
        if ($repo->weekExists($key)) {
            continue;
        }
        $events = $row['events'];
        $json = json_encode($events, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            continue;
        }
        $repo->insertWeek($key, (int) ($row['at'] ?? 0), $json);
        $imported++;
    }
    flow_log_flag_set($pdo, 'graph_week');
    return ['would' => $missing, 'imported' => $imported];
}

/** @return array{would:int,imported:int} */
function flow_log_import_who_picks(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!function_exists('flow_who_picks_path')) {
        return ['would' => 0, 'imported' => 0];
    }
    $map = flow_log_json_file(flow_who_picks_path());
    if ($map === null && flow_log_flag($pdo, 'who_picks')) {
        return ['would' => 0, 'imported' => 0];
    }
    $missing = WhoPickRepository::on($pdo)->missingFromMap($map ?? []);
    if ($dry) {
        return ['would' => count($missing), 'imported' => 0];
    }
    WhoPickRepository::on($pdo)->insertMissing($missing);
    flow_log_flag_set($pdo, 'who_picks');
    return ['would' => count($missing), 'imported' => count($missing)];
}

/** SQL är sanningen för app_error efter tömning (flaggan app_error_purged) och SQL-läget är på. Samma villkor som flow_log_kind_raw. */
function flow_log_app_error_file_done(PDO $pdo): bool
{
    return function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'sql' && flow_log_flag($pdo, 'app_error_purged');
}

/** @return array{would:int,imported:int,skipped_dupe:int,skipped_invalid:int,skipped_stale:int} */
function flow_log_import_lines_kind(PDO $pdo, string $kind, string $path, bool $dry): array
{
    if ($path === '' || !flow_log_import_from_shared_files()) {
        return flow_log_import_blank();
    }
    $lines = flow_log_text_lines($path);
    if ($kind === 'app_error') {
        // En annan kunds rad i den delade filen hör inte till kund 1.
        $lines = array_values(array_filter($lines, static function ($line): bool {
            $row = is_string($line) ? json_decode($line, true) : null;

            return !is_array($row) || (int) ($row['tenant_id'] ?? 1) <= 1;
        }));
    }
    if ($lines === [] && flow_log_flag($pdo, $kind)) {
        return flow_log_import_blank();
    }
    // Bara skrivning: torrkörningen ska fortfarande räkna dubbletter som förut (tests/log_store_test, fellogg_import_dubblettkoll_test).
    if (!$dry && $kind === 'app_error' && flow_log_app_error_file_done($pdo)) {
        return flow_log_import_blank(); // tömd eller importerad: filraderna får inte komma tillbaka vid nästa append
    }
    $class = flow_log_classify_lines($pdo, $kind, $lines);
    $result = [
        'would' => count($class['lines']),
        'imported' => 0,
        'skipped_dupe' => $class['skipped_dupe'],
        'skipped_invalid' => $class['skipped_invalid'],
        'skipped_stale' => $class['skipped_stale'],
    ];
    if ($dry) {
        return $result;
    }
    foreach ($class['lines'] as $line) {
        $hash = flow_log_line_hash($line);
        if (flow_log_line_exists($pdo, $kind, $hash)) {
            $result['skipped_dupe']++;
            $result['would']--;
            continue;
        }
        $decoded = json_decode($line, true);
        $at = is_array($decoded) ? trim((string) ($decoded['at'] ?? $decoded['time'] ?? '')) : '';
        flow_log_line_insert($pdo, $kind, $hash, $at, $line);
        $result['imported']++;
    }
    flow_log_flag_set($pdo, $kind);
    if ($kind === 'who_diag') {
        flow_log_who_diag_prune($pdo);
    }
    return $result;
}

/** @return array{would:int,imported:int} */
function flow_log_import_webshop(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!function_exists('flow_webshop_index_path')) {
        return ['would' => 0, 'imported' => 0];
    }
    $map = flow_log_json_file(flow_webshop_index_path());
    if ($map === null && flow_log_flag($pdo, 'webshop_orders')) {
        return ['would' => 0, 'imported' => 0];
    }
    $missing = flow_webshop_repo($pdo)->missingOrders(is_array($map) ? $map : []);
    if ($dry) {
        return ['would' => count($missing), 'imported' => 0];
    }
    flow_webshop_repo($pdo)->insertOrders($missing, flow_log_now());
    flow_log_flag_set($pdo, 'webshop_orders');
    return ['would' => count($missing), 'imported' => count($missing)];
}

/** @return array{would:int,imported:int} */
function flow_log_import_open_asks(PDO $pdo, bool $dry): array
{
    if (!flow_log_import_from_shared_files()) {
        return ['would' => 0, 'imported' => 0];
    }
    if (flow_log_doc_get_pdo($pdo, 'fellogg_open_asks') !== null) {
        return ['would' => 0, 'imported' => 0];
    }
    if (!function_exists('flow_fellogg_open_asks_path')) {
        return ['would' => 0, 'imported' => 0];
    }
    $data = flow_log_json_file(flow_fellogg_open_asks_path());
    if ($data === null) {
        return ['would' => 0, 'imported' => 0];
    }
    if (isset($data['asks']) && is_array($data['asks'])) {
        $data = $data['asks'];
    }
    if ($dry) {
        return ['would' => 1, 'imported' => 0];
    }
    flow_log_doc_put_pdo($pdo, 'fellogg_open_asks', array_values($data));
    flow_log_flag_set($pdo, 'fellogg_open_asks');
    return ['would' => 1, 'imported' => 1];
}

/**
 * Hook logs.import. dry=1 är standard och skriver inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_log_import(array $input): array
{
    $dry = flow_log_wants_dry($input);
    $pdo = flow_log_pdo_raw();
    $ready = false;
    if ($pdo instanceof PDO && !$dry) {
        flow_log_ensure($pdo);
        $ready = true;
    } elseif ($pdo instanceof PDO) {
        $ready = flow_log_table_exists($pdo, 'log_docs');
    }
    $kinds = [];
    foreach (flow_log_kinds() as $kind) {
        try {
            $kinds[$kind] = array_merge(flow_log_import_blank(), flow_log_import_kind($kind, $pdo, $dry, $ready));
        } catch (Throwable) {
            $kinds[$kind] = array_merge(flow_log_import_blank(), ['error' => 'lästes inte']);
        }
    }
    return [
        'ok' => true,
        'action' => 'logs.import',
        'dry' => $dry ? 1 : 0,
        'sql' => $pdo instanceof PDO,
        'kinds' => $kinds,
    ];
}

/**
 * Hook logs.dedupe. Tar bort extra log_lines med samma kind och line_hash.
 * dry=1 är standard och skriver inget. En andra körning tar bort noll.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_log_dedupe(array $input): array
{
    $dry = flow_log_wants_dry($input);
    $out = [
        'ok' => true,
        'action' => 'logs.dedupe',
        'dry' => $dry ? 1 : 0,
        'sql' => false,
        'duplicate_rows' => 0,
        'removed' => 0,
        'kinds' => [],
    ];
    $pdo = flow_log_pdo_raw();
    if (!$pdo instanceof PDO) {
        return $out;
    }
    $out['sql'] = true;
    if (!$dry) {
        flow_log_ensure($pdo);
    }
    if (!flow_log_table_exists($pdo, 'log_lines')) {
        return $out;
    }
    $names = LogRepository::on($pdo)->distinctKinds();
    if (!is_array($names)) {
        return $out;
    }
    $kinds = [];
    $duplicateRows = 0;
    $removed = 0;
    foreach ($names as $kind) {
        $kind = (string) $kind;
        if ($kind === '') {
            continue;
        }
        $part = flow_log_dedupe_kind($pdo, $kind, $dry);
        $duplicateRows += $part['duplicate_rows'];
        $removed += $part['removed'];
        if ($part['duplicate_rows'] > 0 || $part['removed'] > 0) {
            $kinds[$kind] = $part;
        }
    }
    $out['duplicate_rows'] = $duplicateRows;
    $out['removed'] = $removed;
    $out['kinds'] = $kinds;
    return $out;
}

