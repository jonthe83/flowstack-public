<?php

declare(strict_types=1);

/**
 * Indexsatser, schemaflaggor och DDL-spärren.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * MySQL saknar CREATE INDEX IF NOT EXISTS (fel 1064). SQLite har satsen.
 * $on är «tabell (kolumner)», redan kontrollerat av anroparen.
 */
function flow_create_index_sql(string $driver, string $name, string $on): string
{
    if ($driver === 'mysql') {
        return 'CREATE INDEX ' . $name . ' ON ' . $on;
    }

    return 'CREATE INDEX IF NOT EXISTS ' . $name . ' ON ' . $on;
}

/**
 * SHOW TABLES, SHOW COLUMNS och information_schema hör hemma i tick och CLI.
 * En GET-sida läser inte schemat.
 */
function flow_schema_probe_allowed(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_DATA_MIGRATE']) || !empty($GLOBALS['_FLOW_MIGRATE_RUNS'])) {
        return true;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return true;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    return $method !== 'GET' && $method !== 'HEAD';
}

/** Bara ok är klart. fail: är ett misslyckat försök, inte ett stopp. */
function flow_schema_flag_ok(?string $flag): bool
{
    return $flag === 'ok';
}

/**
 * Ett vanligt kontorsklick ska inte CREATE INDEX. Tick, migrate och CLI får det.
 * Migrate sätter _FLOW_MIGRATE_RUNS innan den kallar ensure, så första schemat
 * fortfarande skapas. _FLOW_SCHEMA_DDL är en engångskörning.
 */
function flow_schema_request_skips_ddl(): bool
{
    if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_MIGRATE_RUNS'])) {
        return false;
    }
    if (function_exists('flow_page_block_cli') && flow_page_block_cli()) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_PAGE_REQUEST'])) {
        return true;
    }
    // Filter, vy och kort är GET med intent. De ska inte skapa schema.
    if (function_exists('flow_request_is_read_fragment') && flow_request_is_read_fragment()) {
        return true;
    }

    return false;
}

/**
 * Webbens läsande visning: GET/HEAD i FPM, inte tick, migrate eller schemakörning.
 * Sådana anrop får inte köra påfyllnad eller annat som skriver. CLI (tester) räknas inte hit.
 */
function flow_request_is_web_view(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_DATA_MIGRATE'])) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    return $method === 'GET' || $method === 'HEAD';
}

/** GET-fragment (filter, vy, kort, kalendervåg). Ingen DDL och inget tick-larm. */
function flow_request_is_read_fragment(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() !== '') {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));

    return in_array($intent, ['sync', 'more', 'page', 'search', 'list', 'get', 'card', 'side', 'threads', 'rows', 'calendar-log', 'reminder-names', 'calendar-bookings', 'calendar-outlook', 'calendar-match-debug'], true);
}

/**
 * schema_ddl saknas eller är true: schemat får ändras, som i demon och en vanlig installation.
 * false: den delade databasen (parallellkörning mot flow) får ingen DDL alls.
 */
function flow_schema_ddl_allowed(): bool
{
    // Migreringskörarens egen överstyrning (src/schema_runner.php), bara satt i dess process. Appens förfrågningar sätter den aldrig.
    if (!empty($GLOBALS['_FLOW_SCHEMA_RUNNER'])) {
        return true;
    }
    if (!function_exists('flow_config')) {
        return true;
    }
    $cfg = flow_config();
    if (!is_array($cfg) || !array_key_exists('schema_ddl', $cfg)) {
        return true;
    }
    $value = $cfg['schema_ddl'];
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int) $value !== 0;
    }
    $text = strtolower(trim((string) $value));

    return !in_array($text, ['0', 'false', 'off', 'no'], true);
}

/** @return list<string> */
function flow_sql_statements(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $quote = '';
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($quote !== '') {
            $buf .= $c;
            if ($c === '\\' && $quote !== '`' && ($i + 1) < $len) {
                $buf .= $sql[++$i];
                continue;
            }
            if ($c === $quote) {
                if (($i + 1) < $len && $sql[$i + 1] === $quote) {
                    $buf .= $sql[++$i];
                    continue;
                }
                $quote = '';
            }
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $quote = $c;
            $buf .= $c;
            continue;
        }
        if ($c === '-' && ($i + 1) < $len && $sql[$i + 1] === '-') {
            $i++;
            while (($i + 1) < $len && $sql[$i + 1] !== "\n") {
                $i++;
            }
            continue;
        }
        if ($c === '#') {
            while (($i + 1) < $len && $sql[$i + 1] !== "\n") {
                $i++;
            }
            continue;
        }
        if ($c === '/' && ($i + 1) < $len && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $len : $end + 1;
            continue;
        }
        if ($c === ';') {
            if (trim($buf) !== '') {
                $out[] = $buf;
            }
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    if (trim($buf) !== '') {
        $out[] = $buf;
    }

    return $out;
}

function flow_sql_leading_word(string $sql): string
{
    $trim = ltrim($sql);
    if (preg_match('/\A[A-Za-z]+/', $trim, $m) !== 1) {
        return '';
    }

    return strtolower($m[0]);
}

/** CREATE, ALTER, DROP, MODIFY (via ALTER), RENAME, index, ombyggnad. */
function flow_sql_is_ddl(string $sql): bool
{
    foreach (flow_sql_statements($sql) as $statement) {
        if (in_array(flow_sql_leading_word($statement), ['create', 'alter', 'drop', 'rename', 'truncate', 'reindex', 'optimize', 'vacuum'], true)) {
            return true;
        }
    }

    return false;
}

/**
 * Verb och objektnamn för första DDL-satsen, till felloggen: «CREATE INDEX inkorg_messages_thread ON inkorg_messages».
 * Bara ord och namn som matchar [A-Za-z0-9_]{1,64}. Aldrig värden eller hela SQL:en. '' när inget säkert namn hittas.
 */
function flow_schema_ddl_describe(string $sql): string
{
    foreach (flow_sql_statements($sql) as $statement) {
        $statement = trim(preg_replace('/[`"]([A-Za-z0-9_]{1,64})[`"]/', '$1', $statement) ?? '');
        $name = '([A-Za-z0-9_]{1,64})(?![A-Za-z0-9_`"])';
        $skip = '(?:IF\s+(?:NOT\s+)?EXISTS\s+)?';
        if (preg_match('/\A(CREATE)\s+(?:UNIQUE\s+)?(TABLE|INDEX)\s+' . $skip . $name . '(?:\s+ON\s+' . $name . ')?/i', $statement, $m) === 1) {
            return strtoupper($m[1] . ' ' . $m[2]) . ' ' . $m[3] . (isset($m[4]) && $m[4] !== '' ? ' ON ' . $m[4] : '');
        }
        if (preg_match('/\A(ALTER|DROP|TRUNCATE|RENAME)\s+(TABLE|INDEX)\s+' . $skip . $name . '(?:\s+(ADD|MODIFY|CHANGE|DROP|RENAME|ALTER|AUTO_INCREMENT)\b)?/i', $statement, $m) === 1) {
            return strtoupper($m[1] . ' ' . $m[2]) . ' ' . $m[3] . (isset($m[4]) && $m[4] !== '' ? ' ' . strtoupper($m[4]) : '');
        }
        $word = flow_sql_leading_word($statement);
        if ($word !== '') {
            return strtoupper($word);
        }
    }

    return '';
}

/** Sant första gången per dygn för verb+objekt. Cachas per process och i en liten filcache (ingen settings-skrivning). */
function flow_schema_ddl_note_due(string $what, bool $info): bool
{
    $key = ($info ? 'i|' : 'w|') . strtolower(trim($what));
    $day = date('Ymd');
    $seen = &$GLOBALS['_FLOW_SCHEMA_DDL_NOTED'];
    if (!is_array($seen) || ($seen['_day'] ?? '') !== $day) {
        $seen = ['_day' => $day];
    }
    if (isset($seen[$key])) {
        return false;
    }
    $seen[$key] = 1;
    if (!empty($GLOBALS['_FLOW_SCHEMA_DDL_NOTE_NOFILE'])) {
        return true;
    }
    $dir = function_exists('flow_db_slot_dir') ? flow_db_slot_dir() : sys_get_temp_dir();
    $file = rtrim((string) $dir, '/') . '/ddl-note-' . $day . '-' . substr(hash('sha256', $key), 0, 16);
    if (is_file($file)) {
        return false;
    }
    @file_put_contents($file, '1');

    return true;
}

/**
 * En varning per anrop (och en info per anrop för objekt som finns). Ingen SQL och ingen kundtext.
 * $what: flow_schema_ddl_describe() av satsen. $info: objektet finns, så det är avstängt med flit, inte ett fel.
 */
function flow_schema_ddl_note(string $why, string $what = '', bool $info = false): void
{
    if ($what !== '') {
        // Testkrok: alla försök under anropet, inte bara det första.
        $GLOBALS['_FLOW_SCHEMA_DDL_HELD'][] = $what;
    }
    $flag = $info ? '_FLOW_SCHEMA_DDL_INFOED' : '_FLOW_SCHEMA_DDL_WARNED';
    if (!empty($GLOBALS[$flag])) {
        return;
    }
    $GLOBALS[$flag] = 1;
    // Högst en rad per dygn och objekt (verb+namn), även när objektet saknas. Fingerprint utan SQL och kunddata.
    if ($what !== '' && !flow_schema_ddl_note_due($what, $info)) {
        return;
    }
    $message = 'schema_ddl är av. ' . $why . ($what !== '' ? ': ' . $what . '.' : '');
    if (function_exists('flow_log_app_error')) {
        $context = ['no_webhook' => true, 'skip_request' => true];
        if ($info) {
            // Grön rad, högst en per dygn och fingerprint. Ingen php-logg.
            $context += ['level' => 'info', 'dedupe_seconds' => 86400];
        }
        flow_log_app_error('db', $message, $context);
    }
    if (!$info) {
        error_log($message);
    }
}

/**
 * Första DDL-satsen: ['verb' => 'CREATE'|'OPTIMIZE'|..., 'kind' => 'table'|'index', 'name' => ..., 'table' => ...].
 * Utan säkert namn finns bara 'verb'. [] när satsen inte är DDL. Samma namnregler som flow_schema_ddl_describe.
 *
 * @return array{verb?: string, kind?: string, name?: string, table?: string}
 */
function flow_schema_ddl_target(string $sql): array
{
    $name = '([A-Za-z0-9_]{1,64})(?![A-Za-z0-9_`"])';
    $skip = '(?:IF\s+(?:NOT\s+)?EXISTS\s+)?';
    foreach (flow_sql_statements($sql) as $statement) {
        $statement = trim(preg_replace('/[`"]([A-Za-z0-9_]{1,64})[`"]/', '$1', $statement) ?? '');
        $word = flow_sql_leading_word($statement);
        if (!in_array($word, ['create', 'alter', 'drop', 'rename', 'truncate', 'reindex', 'optimize', 'vacuum'], true)) {
            continue;
        }
        $verb = strtoupper($word);
        if (preg_match('/\A(?:CREATE(?:\s+UNIQUE)?|DROP)\s+INDEX\s+' . $skip . $name . '\s+ON\s+' . $name . '/i', $statement, $m) === 1) {
            return ['verb' => $verb, 'kind' => 'index', 'name' => $m[1], 'table' => $m[2]];
        }
        if (preg_match('/\A(?:CREATE|ALTER|DROP|TRUNCATE|RENAME|OPTIMIZE)\s+TABLE\s+' . $skip . $name . '/i', $statement, $m) === 1) {
            return ['verb' => $verb, 'kind' => 'table', 'name' => $m[1], 'table' => $m[1]];
        }

        return ['verb' => $verb];
    }

    return [];
}

/** Finns objektet redan i databasen? Läsning av kataloger, ingen DDL. Cachas per request. */
function flow_schema_ddl_index_exists(PDO $pdo, string $driver, string $index): bool
{
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = ?');
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?");
    }
    $stmt->execute([$index]);

    return (int) $stmt->fetchColumn() > 0;
}

/**
 * true: objektet finns. false: saknas, eller kan inte kollas (fel, röd). null: inget säkert namn.
 * Anropar bara läsfrågor. Ingen anslutning = kan inte kollas.
 */
function flow_schema_ddl_present(string $sql, ?PDO $pdo): ?bool
{
    $target = flow_schema_ddl_target($sql);
    if (!isset($target['name'])) {
        return null;
    }
    if (!$pdo instanceof PDO) {
        return false;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $key = $driver . '|' . $target['kind'] . '|' . $target['name'];
    if (!isset($GLOBALS['_FLOW_SCHEMA_DDL_EXISTS'][$key])) {
        try {
            $GLOBALS['_FLOW_SCHEMA_DDL_EXISTS'][$key] = $target['kind'] === 'index'
                ? flow_schema_ddl_index_exists($pdo, $driver, $target['name'])
                : flow_tenant_table_exists($pdo, $driver, $target['name']);
        } catch (Throwable) {
            return false;
        }
    }

    return (bool) $GLOBALS['_FLOW_SCHEMA_DDL_EXISTS'][$key];
}

/** Sant när satsen inte får skickas. Anroparen hoppar över den. $pdo: anslutningen, för att se om objektet redan finns. */
function flow_schema_ddl_hold(string $sql, ?PDO $pdo = null): bool
{
    if (flow_schema_ddl_allowed() || !flow_sql_is_ddl($sql)) {
        return false;
    }
    $what = flow_schema_ddl_describe($sql);
    // Info bara för satsen som är redundant när objektet finns (CREATE TABLE, CREATE INDEX) och för OPTIMIZE
    // (underhåll som är avstängt med flit). Övriga verb (ALTER, DROP, TRUNCATE, RENAME) är alltid fel, även om tabellen finns.
    $target = flow_schema_ddl_target($sql);
    $verb = $target['verb'] ?? '';
    $present = flow_schema_ddl_present($sql, $pdo);
    $info = match ($verb) {
        'CREATE' => $present === true,
        'OPTIMIZE' => $present !== false,
        default => false,
    };
    flow_schema_ddl_note('En schemaändring hoppades över', $what, $info);

    return true;
}

function flow_schema_ddl_missing(Throwable $e, string $sql = ''): bool
{
    if (flow_schema_ddl_allowed()) {
        return false;
    }
    // Skrivningar mot saknad tabell/kolumn ska kasta (som med schema_ddl på): kunddata får aldrig sväljas tyst.
    if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)*(?:INSERT|UPDATE|DELETE|REPLACE)\b/is', $sql)) {
        return false;
    }
    $state = '';
    $code = 0;
    if ($e instanceof PDOException) {
        $state = (string) ($e->errorInfo[0] ?? '');
        $code = (int) ($e->errorInfo[1] ?? 0);
    }
    $msg = strtolower($e->getMessage());
    $missing = $state === '42S02' || $state === '42S22' || $code === 1146 || $code === 1054
        || str_contains($msg, 'no such table') || str_contains($msg, 'no such column') || str_contains($msg, 'unknown column');
    if (!$missing) {
        return false;
    }
    $name = flow_schema_ddl_missing_name($e);
    // Namnet går i texten, inte i $what: $what är försökta schemaändringar (testkroken HELD).
    $table = str_starts_with($name, 'kolumn ') ? flow_schema_ddl_missing_table($e, $sql) : '';
    $file = flow_schema_ddl_caller_file();
    flow_schema_ddl_note('En tabell eller kolumn saknas' . ($name !== '' ? ': ' . $name : '')
        . ($table !== '' ? ' i tabell ' . $table : '') . '.' . ($file !== '' ? ' Fil: ' . $file . '.' : ''));

    return true;
}

/**
 * Säkert tabell- eller kolumnnamn ur MySQL 1146/1054 eller SQLite «no such table/column». '' när inget säkert namn finns.
 * Bara [A-Za-z0-9_]. Databasnamn före punkt tas bort, resten av texten används aldrig.
 */
function flow_schema_ddl_missing_name(Throwable $e): string
{
    $msg = $e->getMessage();
    $id = '`?([A-Za-z0-9_]{1,64})`?';
    if (preg_match("/Table '(?:[A-Za-z0-9_\-]{1,64}\\.)?([A-Za-z0-9_]{1,64})' doesn't exist/i", $msg, $m) === 1) {
        return 'tabell ' . $m[1];
    }
    if (preg_match("/Unknown column '(?:[A-Za-z0-9_]{1,64}\\.)?([A-Za-z0-9_]{1,64})' in/i", $msg, $m) === 1) {
        return 'kolumn ' . $m[1];
    }
    if (preg_match('/no such table:\s*(?:[A-Za-z0-9_]{1,64}\.)?' . $id . '(?![A-Za-z0-9_])/i', $msg, $m) === 1) {
        return 'tabell ' . $m[1];
    }
    if (preg_match('/no such column:\s*(?:[A-Za-z0-9_]{1,64}\.)?' . $id . '(?![A-Za-z0-9_])/i', $msg, $m) === 1) {
        return 'kolumn ' . $m[1];
    }

    return '';
}

/**
 * Tabellen som den saknade kolumnen söktes i, ur satsens FROM/JOIN. '' när den inte är entydig (flera tabeller utan prefix,
 * underfråga, WITH). Strängar och kommentarer tas bort först, så bara namn ur [A-Za-z0-9_] kan följa med, aldrig värden.
 */
function flow_schema_ddl_missing_table(Throwable $e, string $sql): string
{
    $statement = flow_sql_statements($sql)[0] ?? '';
    $statement = preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"/s', "''", $statement) ?? '';
    $statement = str_replace('`', '', $statement);
    if (preg_match('/\A\s*WITH\b/i', $statement) === 1) {
        return '';
    }
    // Aliaset läses med lookahead, så att «FROM a JOIN b» inte slukar JOIN.
    $table = '/\b(?:FROM|JOIN)\s+(?:[A-Za-z0-9_]{1,64}\.)?([A-Za-z0-9_]{1,64})(?![A-Za-z0-9_.(])(?=(?:\s+(?:AS\s+)?([A-Za-z0-9_]{1,64}))?)/i';
    preg_match_all($table, $statement, $m, PREG_SET_ORDER);
    $names = array_values(array_unique(array_column($m, 1)));
    if (preg_match("/(?:Unknown column '|no such column:\s*)`?([A-Za-z0-9_]{1,64})`?\.`?[A-Za-z0-9_]/i", $e->getMessage(), $q) === 1) {
        $hits = [];
        foreach ($m as $ref) {
            if (strcasecmp($ref[1], $q[1]) === 0 || strcasecmp($ref[2] ?? '', $q[1]) === 0) {
                $hits[$ref[1]] = true;
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : '';
    }
    // Underfråga, tabellfunktion eller kommalista: kolumnen kan höra till något annat än den enda namngivna tabellen.
    if (preg_match('/\b(?:FROM|JOIN)\s*(?:\(|[A-Za-z0-9_.]+\s*\(|[A-Za-z0-9_.]+(?:\s+(?:AS\s+)?[A-Za-z0-9_]+)?\s*,)/i', $statement) === 1) {
        return '';
    }

    return count($names) === 1 ? $names[0] : '';
}

/**
 * Koden som ställde frågan: första filen utanför databaslagret, relativt appens rot. Utanför roten bara filnamnet.
 * Utan radnummer, så att felgruppen (fingerprint) inte byts vid varje driftsättning; raden finns i loggradens stack.
 */
function flow_schema_ddl_caller_file(): string
{
    $root = str_replace('\\', '/', dirname(__DIR__, 2)) . '/';
    $skip = ['src/db.php', 'src/db/schema_ddl.php', 'src/db/trace.php', 'src/db/pdo_ateranslutning.php', 'src/db/tenant_fragor.php', 'src/db/tenant_guard.php'];
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30) as $frame) {
        $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
        if ($file === '') {
            continue;
        }
        $file = str_starts_with($file, $root) ? substr($file, strlen($root)) : basename($file);
        if (in_array($file, $skip, true)) {
            continue;
        }

        return preg_match('/\A[A-Za-z0-9_\/-]{1,120}\.php\z/', $file) === 1 ? $file : '';
    }

    return '';
}

function flow_schema_ddl_empty_stmt(?PDO $pdo): ?PDOStatement
{
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $stmt = $pdo->query('SELECT 0 WHERE 0');
    } catch (Throwable) {
        return null;
    }

    return $stmt instanceof PDOStatement ? $stmt : null;
}

/**
 * Underhåll som tar bort kolumner. null när schemat får ändras.
 *
 * @return array<string, mixed>|null
 */
function flow_schema_ddl_refuse_hook(string $action): ?array
{
    if (flow_schema_ddl_allowed()) {
        return null;
    }
    flow_schema_ddl_note('En schemaändring hoppades över', trim('hook ' . (preg_match('/\A[A-Za-z0-9_.]{1,64}\z/', $action) === 1 ? $action : '')));

    return [
        'ok' => false,
        'action' => $action,
        'written' => false,
        'sent' => 0,
        'error' => 'schema_ddl är av. Tabellstrukturen ändras inte.',
        'status' => 409,
    ];
}

/**
 * Sant när flaggan redan är satt eller det här anropet är ett kontorsklick.
 * Anroparen skapar då inget och kör ingen SHOW INDEX.
 */
function flow_schema_ddl_blocked(PDO $pdo, string $driver, string $flag): bool
{
    if (flow_schema_flag_ok(flow_settings_value($pdo, $driver, $flag))) {
        return true;
    }

    return flow_schema_request_skips_ddl();
}

/** Test kan blockera ett namn via $_FLOW_LIST_INDEX_FAIL. */
function flow_list_index_create(PDO $pdo, string $sql): void
{
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    $blocked = $GLOBALS['_FLOW_LIST_INDEX_FAIL'] ?? null;
    if (is_array($blocked)) {
        foreach ($blocked as $name) {
            if (is_string($name) && $name !== '' && preg_match('/\b' . preg_quote($name, '/') . '\b/', $sql) === 1) {
                throw new RuntimeException('CREATE INDEX blocked: ' . $name);
            }
        }
    }
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        // Demo: index finns redan (MySQL 1061 / 1060). Ingen fara, gå vidare.
        if ((int) ($e->errorInfo[1] ?? 0) === 1061) {
            return;
        }
        throw $e;
    }
}
