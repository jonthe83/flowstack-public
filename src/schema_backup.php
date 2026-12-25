<?php

declare(strict_types=1);

/**
 * Serverbackup av databasen före en schemaändring (deploy/flow-flowstack/deploy-migrate.php.tpl, åtgärd backup).
 * Strömmad gzip-dump, en eller flera delfiler per tabell, återupptagbar i bitar (varje anrop får en tidsbudget och
 * returnerar nästa markör), så den klarar PHP:s och webbserverns tidsgräns.
 *
 * Säkerhet: katalogen ligger utanför webroot (aldrig i data/ eller privat/), katalog 0700, filer 0600. Dumpen hämtas
 * aldrig till runnern, loggas inte och hamnar aldrig i git. Svaret har bara antal och felkoder, aldrig rader eller SQL.
 * De 5 senaste fullständiga backuperna behålls. En ofullständig backup räknas inte och städas när en ny blir klar.
 *
 * shortcut: ingen enhetlig ögonblicksbild över delarna (tabellerna dumpas i följd), och rader sidas med OFFSET sorterat
 * på primärnyckeln. Räcker som säkerhetskopia före en additiv ändring; byt till nyckelsidning om en tabell blir mycket stor.
 */

const FLOW_SCHEMA_BACKUP_KEEP = 5;
const FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS = 88; // villkoren 13.2: raderas senast 90 dagar efter att de skapats; 88 så att inte ens en natt med sommartid/vintertid kan lämna en kopia äldre än 90 dagar
const FLOW_SCHEMA_BACKUP_PART_ROWS = 5000;
const FLOW_SCHEMA_BACKUP_BATCH_ROWS = 200;
const FLOW_SCHEMA_BACKUP_BATCH_BYTES = 262144; // en INSERT spolas senast här, så stora värden inte samlas
const FLOW_SCHEMA_BACKUP_CHUNK_BYTES = 65536; // strängar över detta escapas och skrivs i bitar

/** Backupkatalogen: «db-backup» bredvid webroot. @return array{path: ?string, reason: string} */
function flow_schema_backup_base(string $docroot): array
{
    $root = realpath($docroot);
    if ($root === false) {
        return ['path' => null, 'reason' => 'webroot_saknas'];
    }
    $parent = dirname($root);
    $base = $parent . '/db-backup';
    if (!is_dir($base)) {
        if (!is_dir($parent) || !is_writable($parent) || !@mkdir($base, 0700)) {
            return ['path' => null, 'reason' => 'kan_inte_skapa_katalog'];
        }
    }
    $real = realpath($base);
    if ($real === false || !is_dir($real) || !is_writable($real)) {
        return ['path' => null, 'reason' => 'katalogen_ej_skrivbar'];
    }
    if ($real === $root || str_starts_with($real . '/', $root . '/')) {
        return ['path' => null, 'reason' => 'inne_i_webroot'];
    }
    foreach (['data', 'privat', 'private'] as $own) {
        if (str_starts_with($real . '/', $root . '/' . $own . '/')) {
            return ['path' => null, 'reason' => 'inne_i_data'];
        }
    }
    @chmod($real, 0700);

    return ['path' => $real, 'reason' => ''];
}

function flow_schema_backup_stamp_ok(string $stamp): bool
{
    return preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{8}$/', $stamp) === 1;
}

/** @return list<string> */
function flow_schema_backup_tables(PDO $pdo, string $driver): array
{
    if ($driver === 'mysql') {
        $rows = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    } else {
        $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_NUM);
    }
    $names = [];
    foreach ($rows as $r) {
        $name = (string) $r[0];
        if (preg_match('/^[A-Za-z0-9_$]+$/', $name) === 1) {
            $names[] = $name;
        }
    }
    sort($names, SORT_STRING);

    return $names;
}

function flow_schema_backup_q(string $driver, string $ident): string
{
    return $driver === 'mysql' ? '`' . str_replace('`', '``', $ident) . '`' : '"' . str_replace('"', '""', $ident) . '"';
}

/** @return list<string> kolumner att sortera på (primärnyckeln i nyckelns ordning, annars alla) */
function flow_schema_backup_order(PDO $pdo, string $driver, string $table): array
{
    $q = flow_schema_backup_q($driver, $table);
    $pk = [];
    $all = [];
    if ($driver === 'mysql') {
        $sql = 'SHOW COLUMNS FROM ' . $q; // katalognamn från databasen, citerade
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $all[] = (string) $c['Field'];
        }
        // Primärnyckelns kolumner i NYCKELNS ordning (Seq_in_index), inte tabellens kolumnordning. SHOW COLUMNS ger
        // kolumnordning: för contact_emails (tenant_id lades till sist) blev det ORDER BY email, contact_id, tenant_id
        // mot nyckeln (tenant_id, email, contact_id) = full filesort av hela tabellen per del (röd fart 12 s, 2026-12-07).
        // Sorterar vi i nyckelns ordning läser MySQL klustrat index i ordning utan sortering.
        $sql = 'SHOW INDEX FROM ' . $q;
        $seq = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $ix) {
            if ((string) ($ix['Key_name'] ?? '') === 'PRIMARY') {
                $seq[(int) ($ix['Seq_in_index'] ?? 0)] = (string) ($ix['Column_name'] ?? '');
            }
        }
        ksort($seq);
        $pk = array_values(array_filter($seq, static fn (string $c): bool => $c !== ''));
    } else {
        $sql = 'PRAGMA table_info(' . $q . ')';
        $cols = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        usort($cols, static fn (array $a, array $b): int => (int) $a['pk'] <=> (int) $b['pk']);
        foreach ($cols as $c) {
            $all[] = (string) $c['name'];
            if ((int) $c['pk'] > 0) {
                $pk[] = (string) $c['name'];
            }
        }
    }

    return $pk !== [] ? $pk : $all;
}

function flow_schema_backup_create_sql(PDO $pdo, string $driver, string $table): string
{
    if ($driver === 'mysql') {
        $st = $pdo->query('SHOW CREATE TABLE ' . flow_schema_backup_q($driver, $table));
        $row = $st->fetch(PDO::FETCH_NUM);
        $st->closeCursor();

        return rtrim((string) ($row[1] ?? ''), ';') . ";\n";
    }
    $st = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
    $st->execute([$table]);

    return rtrim((string) $st->fetchColumn(), ';') . ";\n";
}

/** Kolumnlistan för dumpen utan genererade kolumner (de kan inte skrivas vid återläsning); '*' när det inte finns några. */
function flow_schema_backup_select_list(PDO $pdo, string $driver, string $table): string
{
    $keep = [];
    $skipped = false;
    if ($driver === 'mysql') {
        $st = $pdo->query('SHOW COLUMNS FROM ' . flow_schema_backup_q($driver, $table));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (preg_match('/GENERATED/i', (string) ($c['Extra'] ?? '')) === 1) { // VIRTUAL GENERATED / STORED GENERATED; MariaDB även VIRTUAL
                $skipped = true;
            } else {
                $keep[] = (string) $c['Field'];
            }
        }
    } else {
        $st = $pdo->query('PRAGMA table_xinfo(' . flow_schema_backup_q($driver, $table) . ')');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $hidden = (int) ($c['hidden'] ?? 0);
            if ($hidden === 2 || $hidden === 3) {
                $skipped = true;
            } elseif ($hidden === 0) {
                $keep[] = (string) $c['name'];
            }
        }
    }
    if (!$skipped || $keep === []) {
        return '*';
    }

    return implode(', ', array_map(static fn (string $c): string => flow_schema_backup_q($driver, $c), $keep));
}

/**
 * Skriver ett värde som SQL-litteral direkt till gzip-strömmen. Stora strängar escapas och skrivs i bitar, så att
 * varken en citerad kopia eller en batch av dem hålls i minnet (ett 256 MB-tak föll på quote() av stora värden).
 * Escape per byte (bara ASCII-tecken), så en bitgräns mitt i ett UTF-8-tecken eller en blob förstör inget.
 *
 * @param resource $gz
 * @param mixed $v
 * @return int antal skrivna byte (original), -1 vid skrivfel
 */
function flow_schema_backup_write_value(PDO $pdo, string $driver, $gz, $v): int
{
    if ($v === null || is_int($v)) {
        $s = $v === null ? 'NULL' : (string) $v;

        return gzwrite($gz, $s) === false ? -1 : strlen($s);
    }
    $v = (string) $v;
    $len = strlen($v);
    if ($len <= FLOW_SCHEMA_BACKUP_CHUNK_BYTES) {
        return gzwrite($gz, $pdo->quote($v)) === false ? -1 : $len + 2;
    }
    $map = $driver === 'mysql'
        ? ["\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z', "'" => "\\'", '"' => '\\"', '\\' => '\\\\']
        : ["'" => "''"];
    if (gzwrite($gz, "'") === false) {
        return -1;
    }
    for ($i = 0; $i < $len; $i += FLOW_SCHEMA_BACKUP_CHUNK_BYTES) {
        if (gzwrite($gz, strtr(substr($v, $i, FLOW_SCHEMA_BACKUP_CHUNK_BYTES), $map)) === false) {
            return -1;
        }
    }

    return gzwrite($gz, "'") === false ? -1 : $len + 2;
}

function flow_schema_backup_rm_dir(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $n) {
        if ($n !== '.' && $n !== '..' && is_file($dir . '/' . $n) && !is_link($dir . '/' . $n)) {
            @unlink($dir . '/' . $n);
        }
    }
    @rmdir($dir);
}

/**
 * Tar bort backuper vars stämpel (UTC) är minst $days dygn äldre än $now, även ofullständiga och även bland de 5 senaste.
 * Rör bara kataloger direkt i $base som heter exakt flowbackup-<stämpel> och inte är länkar. Framtida eller
 * oläsbara stämplar rörs aldrig, och inte heller $skipStamp (backupen som just görs). @return int antal borttagna
 */
function flow_schema_backup_purge_old(string $base, ?int $now = null, int $days = FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS, string $skipStamp = ''): int
{
    $now ??= time();
    $removed = 0;
    foreach (scandir($base) ?: [] as $n) {
        if (preg_match('/^flowbackup-([0-9]{8}-[0-9]{6}-[0-9a-f]{8})$/', $n, $m) !== 1 || !is_dir($base . '/' . $n) || is_link($base . '/' . $n)) {
            continue;
        }
        $d = DateTimeImmutable::createFromFormat('Ymd-His', substr($m[1], 0, 15), new DateTimeZone('UTC'));
        $err = DateTimeImmutable::getLastErrors();
        if ($d === false || ($err !== false && ($err['warning_count'] > 0 || $err['error_count'] > 0))) {
            continue;
        }
        if ($m[1] !== $skipStamp && $now - $d->getTimestamp() >= $days * 86400) {
            flow_schema_backup_rm_dir($base . '/' . $n);
            if (!file_exists($base . '/' . $n)) {
                $removed++;
            }
        }
    }

    return $removed;
}

/** Behåller de KEEP senaste fullständiga backuperna. Rör bara kataloger som heter flowbackup-<stämpel>. */
function flow_schema_backup_prune(string $base, string $keepStamp, int $keep = FLOW_SCHEMA_BACKUP_KEEP): int
{
    $removed = flow_schema_backup_purge_old($base, null, FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS, $keepStamp);
    $dirs = [];
    foreach (scandir($base) ?: [] as $n) {
        if (preg_match('/^flowbackup-([0-9]{8}-[0-9]{6}-[0-9a-f]{8})$/', $n, $m) === 1 && is_dir($base . '/' . $n) && !is_link($base . '/' . $n)) {
            $dirs[$m[1]] = $base . '/' . $n;
        }
    }
    krsort($dirs, SORT_STRING);
    $kept = 0;
    foreach ($dirs as $stamp => $path) {
        $complete = is_file($path . '/COMPLETE');
        if ($stamp === $keepStamp || ($complete && $kept < $keep)) {
            $kept++;
            continue;
        }
        flow_schema_backup_rm_dir($path);
        $removed++;
    }

    return $removed;
}

/**
 * Ett anrop: dumpar tills tidsbudgeten är slut. cursor = "tabellindex:radoffset" ('' = från början).
 *
 * @return array{ok: bool, done: bool, next: string, error: string, tables: int, rows: int, files: int, bytes: int}
 */
function flow_schema_backup_step(PDO $pdo, string $driver, string $base, string $stamp, string $cursor, float $budget = 40.0): array
{
    $res = ['ok' => false, 'done' => false, 'next' => $cursor, 'error' => '', 'tables' => 0, 'rows' => 0, 'files' => 0, 'bytes' => 0];
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    if (!flow_schema_backup_stamp_ok($stamp) || preg_match('/^[0-9]+:[0-9]+$/', $cursor === '' ? '0:0' : $cursor) !== 1) {
        $res['error'] = 'ogiltiga_parametrar';

        return $res;
    }
    if (!function_exists('gzopen')) {
        $res['error'] = 'zlib_saknas';

        return $res;
    }
    $dir = $base . '/flowbackup-' . $stamp;
    if (!is_dir($dir) && !@mkdir($dir, 0700)) {
        $res['error'] = 'kan_inte_skapa_katalog';

        return $res;
    }
    @chmod($dir, 0700);
    [$ti, $offset] = array_map('intval', explode(':', $cursor === '' ? '0:0' : $cursor));
    $tables = flow_schema_backup_tables($pdo, $driver);
    $started = microtime(true);
    $res['tables'] = count($tables);
    $GLOBALS['_FLOW_SCHEMA_BACKUP'] = true; // flow_tenant_guard: dumpen läser alla kunders rader
    // MySQL buffrar annars hela delen (5000 rader) i PHP-minnet; strömmad läsning håller minnet nere (12b2). Återställs efteråt.
    $buffered = null;
    if ($driver === 'mysql') {
        try {
            $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        } catch (Throwable) {
            $buffered = null; // drivrutinen tillåter det inte: buffrat läge som förut
        }
    }
    try {
        return flow_schema_backup_dump($pdo, $driver, $dir, $stamp, $base, $tables, $ti, $offset, $budget, $started, $res);
    } finally {
        unset($GLOBALS['_FLOW_SCHEMA_BACKUP']);
        if ($buffered !== null) {
            try {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            } catch (Throwable) {
            }
        }
    }
}

/**
 * @param list<string> $tables
 * @param array{ok: bool, done: bool, next: string, error: string, tables: int, rows: int, files: int, bytes: int} $res
 * @return array{ok: bool, done: bool, next: string, error: string, tables: int, rows: int, files: int, bytes: int}
 */
function flow_schema_backup_dump(PDO $pdo, string $driver, string $dir, string $stamp, string $base, array $tables, int $ti, int $offset, float $budget, float $started, array $res): array
{
    for (; $ti < count($tables); $ti++, $offset = 0) {
        $table = $tables[$ti];
        $q = flow_schema_backup_q($driver, $table);
        $order = implode(', ', array_map(static fn (string $c): string => flow_schema_backup_q($driver, $c), flow_schema_backup_order($pdo, $driver, $table)));
        do {
            if ($res['files'] > 0 && microtime(true) - $started > $budget) { // minst en del per anrop, så att varje anrop gör framsteg
                $res['ok'] = true;
                $res['next'] = $ti . ':' . $offset;

                return $res;
            }
            $part = intdiv($offset, FLOW_SCHEMA_BACKUP_PART_ROWS);
            $name = sprintf('%03d-%s.%04d.sql.gz', $ti, $table, $part);
            $tmp = $dir . '/.' . $name . '.tmp';
            $gz = @gzopen($tmp, 'wb6');
            if ($gz === false) {
                $res['error'] = 'kan_inte_skriva';

                return $res;
            }
            @chmod($tmp, 0600);
            $write = static fn (string $s): bool => gzwrite($gz, $s) !== false;
            $ok = true;
            if ($offset === 0) {
                $ok = $write("-- tabell {$table}\n" . flow_schema_backup_create_sql($pdo, $driver, $table));
            }
            $limit = FLOW_SCHEMA_BACKUP_PART_ROWS;
            $sql = 'SELECT ' . flow_schema_backup_select_list($pdo, $driver, $table) . ' FROM ' . $q . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset; // namn ur katalogen, citerade; heltal
            $n = 0;
            $unbuf = $driver === 'mysql'; // MySQL buffrar annars hela delen i PHP-minnet
            if ($unbuf) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            $st = null;
            try {
                $st = $pdo->query($sql);
                $cols = '';
                $inBatch = 0;
                $batchBytes = 0;
                while ($ok && ($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if ($cols === '') {
                        $cols = implode(', ', array_map(static fn ($c): string => flow_schema_backup_q($driver, (string) $c), array_keys($row)));
                    }
                    $ok = $write($inBatch === 0 ? 'INSERT INTO ' . $q . ' (' . $cols . ") VALUES\n(" : ",\n(");
                    $first = true;
                    foreach ($row as $v) {
                        if (!$first) {
                            $ok = $ok && $write(', ');
                        }
                        $first = false;
                        $w = $ok ? flow_schema_backup_write_value($pdo, $driver, $gz, $v) : -1;
                        if ($w < 0) {
                            $ok = false;
                            break;
                        }
                        $batchBytes += $w + 2;
                    }
                    unset($row, $v); // släpp raden (och sista värdet) innan nästa hämtas, annars blir toppen två stora rader (580)
                    $ok = $ok && $write(')');
                    $n++;
                    $inBatch++;
                    if ($inBatch >= FLOW_SCHEMA_BACKUP_BATCH_ROWS || $batchBytes >= FLOW_SCHEMA_BACKUP_BATCH_BYTES) {
                        $ok = $ok && $write(";\n");
                        $inBatch = 0;
                        $batchBytes = 0;
                    }
                }
                if ($ok && $inBatch > 0) {
                    $ok = $write(";\n");
                }
            } finally {
                if ($st instanceof PDOStatement) {
                    $st->closeCursor();
                }
                if ($unbuf) {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
            }
            $st->closeCursor();
            $closed = gzclose($gz);
            if (!$ok || !$closed) {
                @unlink($tmp);
                $res['error'] = 'skrivning_misslyckades';

                return $res;
            }
            if ($n === 0 && $offset > 0) {
                @unlink($tmp); // tabellen tog slut exakt vid en delgräns
            } elseif (!@rename($tmp, $dir . '/' . $name)) {
                @unlink($tmp);
                $res['error'] = 'skrivning_misslyckades';

                return $res;
            } else {
                $res['files']++;
                $res['bytes'] += (int) @filesize($dir . '/' . $name);
            }
            $res['rows'] += $n;
            $offset += $n;
        } while ($n === FLOW_SCHEMA_BACKUP_PART_ROWS);
    }
    if (@file_put_contents($dir . '/COMPLETE', "ok\n", LOCK_EX) === false) {
        $res['error'] = 'skrivning_misslyckades';

        return $res;
    }
    @chmod($dir . '/COMPLETE', 0600);
    flow_schema_backup_prune($base, $stamp);
    $res['ok'] = true;
    $res['done'] = true;
    $res['next'] = '';

    return $res;
}

/**
 * Dygnsrensning (villkoren 13.2): «senast 90 dagar» ska gälla även utan deploy. Körs från tick (kund 1), högst en gång
 * per Stockholm-dygn. Stämpeln (fil i db-backup, flock) sätts före arbetet så ett fel inte körs om varje tick.
 * db-backup skapas aldrig här: saknas katalogen (eller är en länk) görs inget. $base är bara till för tester.
 * Aldrig undantag utåt. shortcut: stämpel i filsystemet, inte i databasen; räcker eftersom kopiorna är installationsgemensamma.
 * @return array{ran: bool, removed: int}
 */
function flow_schema_backup_daily_purge(?int $now = null, ?string $base = null): array
{
    $res = ['ran' => false, 'removed' => 0];
    try {
        if ($base === null) {
            $root = realpath(dirname(__DIR__)); // webroot = src/..
            if ($root === false) {
                return $res;
            }
            $base = dirname($root) . '/db-backup';
        }
        if (is_link($base) || !is_dir($base) || !is_writable($base)) {
            return $res;
        }
        $day = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d');
        $fh = @fopen($base . '/.purge-day', 'c+');
        if ($fh === false) {
            return $res;
        }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                return $res;
            }
            if (trim((string) stream_get_contents($fh)) === $day) {
                return $res;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $day);
            fflush($fh);
            $res['ran'] = true;
            $res['removed'] = flow_schema_backup_purge_old($base, $now);
            $left = flow_schema_backup_old_left($base, $now);
        } finally {
            fclose($fh);
        }
        if (($left ?? 0) > 0 && function_exists('flow_log_app_error')) {
            // Gul: kopior äldre än 90 dagar ligger kvar efter rensningen (t.ex. rättigheter).
            flow_log_app_error('schema_backup_purge', 'db-backup: ' . $left . ' säkerhetskopior äldre än ' . FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS . ' dagar ligger kvar efter rensningen (fel)', ['skip_request' => true, 'path' => '/tick.php', 'fingerprint' => hash('sha256', 'schema_backup_purge_kvar')]);
        }
        if ($res['removed'] > 0 && function_exists('flow_log_app_error')) {
            flow_log_app_error('schema_backup_purge', 'db-backup: rensade ' . $res['removed'] . ' säkerhetskopior äldre än ' . FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS . ' dagar', ['skip_request' => true, 'path' => '/tick.php', 'level' => 'info', 'fingerprint' => hash('sha256', 'schema_backup_purge')]);
        }
    } catch (Throwable $e) {
        try {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('schema_backup_purge', 'db-backup: rensningen misslyckades (fel)', ['skip_request' => true, 'path' => '/tick.php', 'fingerprint' => hash('sha256', 'schema_backup_purge_fel')]);
            }
        } catch (Throwable) {
        }
    }

    return $res;
}

/** Antal flowbackup-kataloger som är minst 90 dygn gamla och finns kvar (läser bara). */
function flow_schema_backup_old_left(string $base, ?int $now = null, int $days = FLOW_SCHEMA_BACKUP_MAX_AGE_DAYS): int
{
    $now ??= time();
    $n = 0;
    foreach (scandir($base) ?: [] as $name) {
        if (preg_match('/^flowbackup-([0-9]{8}-[0-9]{6}-[0-9a-f]{8})$/', $name, $m) !== 1 || !is_dir($base . '/' . $name) || is_link($base . '/' . $name)) {
            continue;
        }
        $d = DateTimeImmutable::createFromFormat('Ymd-His', substr($m[1], 0, 15), new DateTimeZone('UTC'));
        $err = DateTimeImmutable::getLastErrors();
        if ($d === false || ($err !== false && ($err['warning_count'] > 0 || $err['error_count'] > 0))) {
            continue;
        }
        if ($now - $d->getTimestamp() >= $days * 86400) {
            $n++;
        }
    }

    return $n;
}
