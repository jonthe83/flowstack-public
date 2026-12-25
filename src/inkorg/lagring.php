<?php

declare(strict_types=1);

/**
 * Lagring: JSON-sidofiler, SQL-lås, meddelanden och trådar (läsa, hämta, uppdatera).
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_dir(): string
{
    $dir = flow_data_dir() . '/inkorg';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function flow_inkorg_json_side_file(string $file): bool
{
    return $file === 'settings.json' || $file === 'rules.json';
}

function flow_inkorg_json_side_stamp(string $file): string
{
    $path = flow_inkorg_dir() . '/' . $file;
    clearstatcache(true, $path);
    if (!is_file($path)) {
        return '0';
    }

    $hash = hash_file('crc32b', $path);

    return (string) filemtime($path) . ':' . (string) filesize($path) . ':' . (is_string($hash) ? $hash : '');
}

/** @return array<string, mixed>|null */
function flow_inkorg_json_side_disk(string $file): ?array
{
    $path = flow_inkorg_dir() . '/' . $file;
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    if (trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
}

function flow_inkorg_json_side_reset(): void
{
    unset(
        $GLOBALS['_FLOW_INKORG_SIDE_SQL'],
        $GLOBALS['_FLOW_INKORG_JSON_MEM'],
        $GLOBALS['_FLOW_INKORG_SIDE_PEEK'],
        $GLOBALS['_FLOW_INKORG_SIDE_IMPORTED'],
        $GLOBALS['_FLOW_INKORG_JSON_IMPORTED_STAMP'],
        $GLOBALS['_FLOW_INKORG_SIDE_WARM']
    );
    $GLOBALS['_FLOW_LEAD_SELLER_GEN'] = (int) ($GLOBALS['_FLOW_LEAD_SELLER_GEN'] ?? 0) + 1;
    unset($GLOBALS['_FLOW_INKORG_SETTINGS_MEM'], $GLOBALS['_FLOW_INKORG_SETTINGS_STAMP'], $GLOBALS['_FLOW_INKORG_PTAGS']);
}

/**
 * Importerar settings.json och rules.json en gång när SQL-lagret öppnas,
 * så listuppdateringar inte startar egna transaktioner för import/seed.
 */
function flow_inkorg_json_side_warm(): void
{
    if (!empty($GLOBALS['_FLOW_INKORG_SIDE_WARM']) || !empty($GLOBALS['_FLOW_INKORG_SIDE_WARMING'])) {
        return;
    }
    if (!function_exists('flow_inkorg_side_sql') || !flow_inkorg_side_sql()) {
        return;
    }
    $pdo = function_exists('flow_inkorg_side_pdo') ? flow_inkorg_side_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $GLOBALS['_FLOW_INKORG_SIDE_WARMING'] = true;
    try {
        flow_inkorg_json_file('settings.json');
        flow_inkorg_json_file('rules.json');
        if (function_exists('flow_inkorg_rules')) {
            flow_inkorg_rules();
        }
        $GLOBALS['_FLOW_INKORG_SIDE_WARM'] = true;
    } catch (Throwable $e) {
        flow_inkorg_trace_event('json_side_warm.catch', $e);
    } finally {
        unset($GLOBALS['_FLOW_INKORG_SIDE_WARMING']);
    }
}

/**
 * settings.json och rules.json: sidodokumentet när inkorg_storage är sql,
 * annars filen. null = saknas eller går inte att läsa.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_json_file(string $file): ?array
{
    if (flow_inkorg_json_side_file($file)) {
        $stamp = flow_inkorg_json_side_stamp($file);
        $mem = $GLOBALS['_FLOW_INKORG_JSON_MEM'][$file] ?? null;
        if (is_array($mem) && ($mem['stamp'] ?? '') === $stamp && array_key_exists('doc', $mem)) {
            $cached = $mem['doc'];

            return is_array($cached) ? $cached : null;
        }
        $doc = null;
        if (function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql()) {
            try {
                $doc = flow_inkorg_side_peek($file);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('json_file.side_peek_catch', $e, ['file' => $file]);
                $doc = null;
            }
            $seen = (string) ($GLOBALS['_FLOW_INKORG_JSON_IMPORTED_STAMP'][$file] ?? '');
            if ($seen !== '' && $seen !== $stamp) {
                $disk = flow_inkorg_json_side_disk($file);
                if ($disk !== null && function_exists('flow_inkorg_side_update') && function_exists('flow_inkorg_side_merge')) {
                    try {
                        $doc = flow_inkorg_side_update($file, static function (array $cur) use ($disk, $file): array {
                            $merged = flow_inkorg_side_merge($file, $cur, $disk);

                            return [$merged, $merged];
                        });
                    } catch (Throwable $e) {
                        flow_inkorg_trace_event('json_file.side_update_catch', $e, ['file' => $file]);
                        $doc = $disk;
                    }
                } elseif ($disk !== null) {
                    $doc = $disk;
                }
            }
            $GLOBALS['_FLOW_INKORG_JSON_IMPORTED_STAMP'][$file] = $stamp;
        } else {
            $doc = flow_inkorg_json_side_disk($file);
        }
        $GLOBALS['_FLOW_INKORG_JSON_MEM'][$file] = ['stamp' => $stamp, 'doc' => $doc];

        return is_array($doc) ? $doc : null;
    }
    return flow_inkorg_json_side_disk($file);
}

/**
 * Samma inställningsdokument för flow_auto_settings, inbox.quote_enabled
 * och flow_inkorg_side_locked. SQL-raden när sidolagret är sql, annars filen.
 * null = filen finns men går inte att läsa.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_settings_doc(): ?array
{
    if (function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql() && function_exists('flow_inkorg_side_peek')) {
        try {
            $doc = flow_inkorg_side_peek('settings.json');
        } catch (Throwable) {
            return null;
        }

        return is_array($doc) ? $doc : [];
    }
    $path = flow_inkorg_dir() . '/settings.json';
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
}

function flow_inkorg_settings_cache_stamp(): string
{
    $gen = (int) ($GLOBALS['_FLOW_LEAD_SELLER_GEN'] ?? 0);
    $file = flow_inkorg_json_side_stamp('settings.json');
    $sql = function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql() ? '1' : '0';

    return $file . ':' . $gen . ':' . $sql;
}

function flow_inkorg_json_bump_settings(): void
{
    $GLOBALS['_FLOW_LEAD_SELLER_GEN'] = (int) ($GLOBALS['_FLOW_LEAD_SELLER_GEN'] ?? 0) + 1;
    unset($GLOBALS['_FLOW_INKORG_SETTINGS_MEM'], $GLOBALS['_FLOW_INKORG_SETTINGS_STAMP'], $GLOBALS['_FLOW_INKORG_PTAGS']);
    if (isset($GLOBALS['_FLOW_INKORG_JSON_MEM']) && is_array($GLOBALS['_FLOW_INKORG_JSON_MEM'])) {
        unset($GLOBALS['_FLOW_INKORG_JSON_MEM']['settings.json']);
    }
}

function flow_inkorg_sql_slot(string $file): string
{
    if ($file === 'messages' || (defined('FLOW_INKORG_MESSAGES_FILE') && $file === FLOW_INKORG_MESSAGES_FILE)) {
        return 'messages';
    }
    if ($file === 'threads' || (defined('FLOW_INKORG_THREADS_FILE') && $file === FLOW_INKORG_THREADS_FILE)) {
        return 'threads';
    }

    return '';
}

function flow_inkorg_sql_fail(string $surface = 'inkorg'): never
{
    static $logged = [];
    if (!isset($logged[$surface]) && function_exists('flow_log_app_error')) {
        $logged[$surface] = true;
        flow_log_app_error($surface, 'SQL saknas');
    }
    throw new RuntimeException('SQL saknas');
}

/**
 * JSON-läge utan inkorgs-PDO ger en tom inkorg. Avstängd SQLite (FLOW_DISABLE_SQLITE=1)
 * med json-drivern betyder att SQL saknas: då är det ett fel, aldrig en tom lista.
 */
function flow_inkorg_sql_absent_ok(): bool
{
    if (function_exists('flow_sql_disabled_json') && flow_sql_disabled_json()) {
        return false;
    }

    return !function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql();
}

function flow_inkorg_sql_store_live(): ?FlowPdoInkorgStore
{
    if (!empty($GLOBALS['_FLOW_INKORG_PDO_DROP'])) {
        unset($GLOBALS['_FLOW_INKORG_SQL_LIVE']);
    }
    $store = flow_inkorg_pdo_store();
    if ($store instanceof FlowPdoInkorgStore) {
        return $store;
    }
    // Bara riktigt JSON-läge. Explicit inkorg_storage=sql öppnar butiken som förut.
    if (!flow_inkorg_use_sql()) {
        return null;
    }
    $cached = $GLOBALS['_FLOW_INKORG_SQL_LIVE'] ?? null;
    if ($cached instanceof FlowPdoInkorgStore) {
        return $cached;
    }
    $pdo = flow_inkorg_store_pdo();
    if (!$pdo instanceof PDO) {
        flow_inkorg_trace_event('sql_store_live.null_pdo');

        return null;
    }
    try {
        $made = new FlowPdoInkorgStore($pdo);
    } catch (Throwable $e) {
        flow_inkorg_trace_event('sql_store_live.catch', $e);

        return null;
    }
    $GLOBALS['_FLOW_INKORG_SQL_LIVE'] = $made;
    $GLOBALS['_FLOW_INKORG_STORE'] = $made;

    return $made;
}

function flow_inkorg_locked(string $file, callable $fn): mixed
{
    if (flow_inkorg_json_side_file($file) && function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql() && function_exists('flow_inkorg_side_locked')) {
        $out = flow_inkorg_side_locked($file, $fn);
        if ($file === 'settings.json') {
            flow_inkorg_json_bump_settings();
        }

        return $out;
    }
    $slot = flow_inkorg_sql_slot($file);
    if ($slot !== '') {
        $store = flow_inkorg_sql_store_live();
        if (!$store instanceof FlowPdoInkorgStore) {
            if (!flow_inkorg_sql_absent_ok()) {
                flow_inkorg_sql_fail();
            }
            $file = $slot === 'messages'
                ? (defined('FLOW_INKORG_MESSAGES_FILE') ? FLOW_INKORG_MESSAGES_FILE : 'messages.json')
                : (defined('FLOW_INKORG_THREADS_FILE') ? FLOW_INKORG_THREADS_FILE : 'threads.json');
            $slot = '';
        }
    }
    if ($slot !== '') {
        if ($slot === 'messages') {
            $out = $store->lockedMessages(static function (?array $d) use ($fn): array {
                [$out, $new] = $fn($d);

                return [$out, $new];
            });
            unset($GLOBALS['_FLOW_INKORG_MSGS'], $GLOBALS['_FLOW_INKORG_MSGS_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);

            return $out;
        }
        $out = $store->lockedThreads(static function (?array $d) use ($fn): array {
            [$out, $new] = $fn($d);

            return [$out, $new];
        });
        unset($GLOBALS['_FLOW_INKORG_META'], $GLOBALS['_FLOW_INKORG_META_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);

        return $out;
    }
    $path = flow_inkorg_dir() . '/' . $file;
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        throw new RuntimeException('Inkorgen kan inte sparas.');
    }
    try {
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $data = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        // Skydd: en fil som inte går att läsa skrivs aldrig över (annars blir den tom).
        if (is_string($raw) && trim($raw) !== '' && !is_array($data)) {
            @copy($path, $path . '.unreadable-' . date('Ymd-His'));
            throw new RuntimeException('Inkorgsfilen ' . $file . ' kunde inte läsas. Inget ändrat.');
        }
        [$out, $new] = $fn(is_array($data) ? $data : null);
        if ($new !== null && $file === 'contacts.json' && function_exists('flow_inkorg_contacts_archived') && flow_inkorg_contacts_archived()) {
            throw new RuntimeException('Inkorgens kontakter är arkiverade.');
        }
        if ($new !== null && ($file === 'threads.json' || (function_exists('flow_inkorg_sql_slot') && flow_inkorg_sql_slot($file) === 'threads'))) {
            $beforeThreads = is_array($data['threads'] ?? null) ? $data['threads'] : [];
            $afterThreads = is_array($new['threads'] ?? null) ? $new['threads'] : [];
            if ((int) ($GLOBALS['_FLOW_THREAD_DELETE_LOCK'] ?? 0) !== 1) {
                foreach ($beforeThreads as $tid => $_row) {
                    if (!array_key_exists($tid, $afterThreads)) {
                        throw new RuntimeException('Ärendet kan bara raderas via Radera.');
                    }
                }
            }
        }
        if ($new !== null) {
            $json = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json) || $json === '') {
                throw new RuntimeException('Inkorgsfilen ' . $file . ' kunde inte sparas. Inget ändrat.');
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $json);
            fflush($fh);
            if (flow_inkorg_sql_slot($file) === 'messages') {
                unset($GLOBALS['_FLOW_INKORG_MSGS'], $GLOBALS['_FLOW_INKORG_MSGS_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);
            }
            if (flow_inkorg_sql_slot($file) === 'threads') {
                unset($GLOBALS['_FLOW_INKORG_META'], $GLOBALS['_FLOW_INKORG_META_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);
            }
            if ($file === 'settings.json') {
                flow_inkorg_json_bump_settings();
            }
            // Samma sekund och samma filstorlek ger samma stämpel. Minnesläget får inte
            // lämna tillbaka dokumentet från före skrivningen.
            if (flow_inkorg_json_side_file($file) && isset($GLOBALS['_FLOW_INKORG_JSON_MEM']) && is_array($GLOBALS['_FLOW_INKORG_JSON_MEM'])) {
                unset($GLOBALS['_FLOW_INKORG_JSON_MEM'][$file]);
            }
        }
        return $out;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function flow_inkorg_json_fp(string $file): string
{
    return 'json|' . flow_inkorg_json_side_stamp($file);
}

function flow_inkorg_messages_fp(): string
{
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (flow_inkorg_sql_absent_ok()) {
            $file = defined('FLOW_INKORG_MESSAGES_FILE') ? FLOW_INKORG_MESSAGES_FILE : 'messages.json';

            return flow_inkorg_json_fp($file);
        }
        flow_inkorg_sql_fail();
    }

    return 'sql|' . $store->messagesRevision();
}

function flow_inkorg_threads_fp(): string
{
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (flow_inkorg_sql_absent_ok()) {
            $file = defined('FLOW_INKORG_THREADS_FILE') ? FLOW_INKORG_THREADS_FILE : 'threads.json';

            return flow_inkorg_json_fp($file);
        }
        flow_inkorg_sql_fail();
    }

    return 'sql|' . $store->threadsRevision();
}

function flow_inkorg_json_doc(string $file): array
{
    $path = flow_inkorg_dir() . '/' . $file;
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : [];
}

/** @return list<array<string, mixed>> */
function flow_inkorg_json_messages(): array
{
    if (function_exists('flow_inkorg_json_reserve_closed') && flow_inkorg_json_reserve_closed()) {
        return [];
    }
    $file = defined('FLOW_INKORG_MESSAGES_FILE') ? FLOW_INKORG_MESSAGES_FILE : 'messages.json';
    $rows = flow_inkorg_json_doc($file)['messages'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['received_at'] ?? ''), (string) ($a['received_at'] ?? '')));

    return $out;
}

/** @return array<string, array<string, mixed>> */
function flow_inkorg_json_threads(): array
{
    if (function_exists('flow_inkorg_json_reserve_closed') && flow_inkorg_json_reserve_closed()) {
        return [];
    }
    $file = defined('FLOW_INKORG_THREADS_FILE') ? FLOW_INKORG_THREADS_FILE : 'threads.json';
    $rows = flow_inkorg_json_doc($file)['threads'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $id => $row) {
        if (is_array($row)) {
            $out[(string) $id] = $row;
        }
    }

    return $out;
}

function flow_inkorg_messages(): array
{
    $fp = flow_inkorg_messages_fp();
    if (isset($GLOBALS['_FLOW_INKORG_MSGS']) && is_array($GLOBALS['_FLOW_INKORG_MSGS']) && ($GLOBALS['_FLOW_INKORG_MSGS_FP'] ?? '') === $fp) {
        return $GLOBALS['_FLOW_INKORG_MSGS'];
    }
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (flow_inkorg_sql_absent_ok()) {
            $rows = flow_inkorg_json_messages();
            $GLOBALS['_FLOW_INKORG_MSGS'] = $rows;
            $GLOBALS['_FLOW_INKORG_MSGS_FP'] = $fp;

            return $rows;
        }
        flow_inkorg_sql_fail();
    }
    $rows = $store->listMessages();
    usort($rows, fn($a, $b) => strcmp((string) ($b['received_at'] ?? ''), (string) ($a['received_at'] ?? '')));
    $GLOBALS['_FLOW_INKORG_MSGS'] = $rows;
    $GLOBALS['_FLOW_INKORG_MSGS_FP'] = $fp;

    return $rows;
}

function flow_inkorg_get(string $id): ?array
{
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    $store = flow_inkorg_sql_store_live();
    if ($store instanceof FlowPdoInkorgStore) {
        $hit = $store->messagesByIds([$id]);
        if (isset($hit[$id]) && is_array($hit[$id])) {
            return $hit[$id];
        }
    } elseif (!flow_inkorg_sql_absent_ok()) {
        flow_inkorg_sql_fail();
    } else {
        foreach (flow_inkorg_json_messages() as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
    }
    if (function_exists('flow_hs_import_message_get')) {
        return flow_hs_import_message_get($id);
    }
    return null;
}

function flow_inkorg_update(string $id, callable $mutate): ?array
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    // Finns meddelandet i inkorgen är det inte arkivets (en riktad id-läsning). Annars skulle varje uppdatering först
    // skanna hela Help Scout-arkivet med payload LIKE, som offertkön gjorde vid varje rad.
    $inLive = $store instanceof FlowPdoInkorgStore && isset($store->messagesByIds([$id])[$id]);
    if (!$inLive && function_exists('flow_hs_import_message_owns') && flow_hs_import_message_owns($id)) {
        return flow_hs_import_message_update($id, $mutate);
    }
    if ($store instanceof FlowPdoInkorgStore) {
        $saved = $store->updateMessage($id, $mutate);
        unset($GLOBALS['_FLOW_INKORG_MSGS'], $GLOBALS['_FLOW_INKORG_MSGS_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);

        return $saved;
    }
    return flow_inkorg_locked('messages', function (?array $d) use ($id, $mutate) {
        $d = $d ?? ['messages' => []];
        foreach ($d['messages'] as $i => $m) {
            if (($m['id'] ?? '') === $id) {
                $d['messages'][$i] = $mutate($m);
                return [$d['messages'][$i], $d];
            }
        }
        return [null, null];
    });
}

// ---------- regler ----------
