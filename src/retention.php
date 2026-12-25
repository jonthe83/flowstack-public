<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Rensning i den dagliga ticken (Chefen 2026-11-26, utökning av ägarbeslutet 22/11). Anropas från
 * flow_tick_retention() i src/tick.php. Bara loggar, köinnehåll, ångra-tabeller och utgångna engångsnycklar.
 * Kunddata (contacts, contact_emails, customers, bookings, reminders, inkorg_*, inbox_sent, esign_meta,
 * esign_signers, esign_fields, esign_events, esign_templates, fullmakt_docs, purchases, sms_sent) nämns inte här.
 * Varje rensning tar 500 rader per varv, högst 40 varv, och frågar $timeUp före varje varv.
 */

/** Dygn innan job töms i send_queue och mail_queue, oavsett slutstatus. */
const FLOW_RETENTION_QUEUE_JOB_DAYS = 14;
/** Dygn som färdiga rader i ångra-, journal- och engångstabellerna sparas. */
const FLOW_RETENTION_TTL_DAYS = 60;
/** Antal ögonblicksbilder i contacts_write_snapshot som behålls. */
const FLOW_RETENTION_SNAPSHOT_KEEP = 3;
/** Engångsflaggan för OPTIMIZE TABLE i settings: saknas = inte än, ett tal = nästa tabell, klar = gjort. */
const FLOW_RETENTION_OPTIMIZE_KEY = 'retention_optimize_v1';

/**
 * Tabeller med 60 dygns TTL. key är kolumnen som urvalet hämtar, where är villkoret för en färdig rad
 * (aldrig en pågående) och cut är formatet på gränsen: local = Y-m-d H:i:s i appens tidszon,
 * utc = Y-m-d\TH:i:s i UTC (esign skriver UTC), run = bfr_YYYYMMDDHHMMSS (backfillens körnings-id bär tiden).
 * Textkolumner jämförs som text: en rad utan tid (tom sträng) väljs aldrig.
 *
 * Saknas här med flit: order_restore_log och order_state_restore_log har ingen tidskolumn och kan inte åldersbestämmas.
 * reminder_restore_log har ingen unik radnyckel: urvalet är (batch_id, id), så en stor batch aldrig tar mer än 500 rader per varv.
 * inkorg_assignee_undo är också en _undo-tabell men börjar på inkorg_, som är undantaget som kunddata: den rörs inte.
 *
 * @return array<string, array{key:string, where:string, cut:string}>
 */
function flow_retention_ttl_specs(): array
{
    return [
        'kontakter_backfill_journal' => ['key' => 'id', 'where' => "run_id >= 'bfr_' AND run_id < ?", 'cut' => 'run'],
        'booking_delete_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'contact_conflict_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'contacts_merge_undo' => ['key' => 'id', 'where' => "status <> 'pending' AND created_at < ?", 'cut' => 'local'],
        'contacts_sole_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'fastighet_undo' => ['key' => 'batch_id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'inbox_link_contacts_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'order_delete_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'purchased_reclassify_undo' => ['key' => 'id', 'where' => "created_at <> '' AND created_at < ?", 'cut' => 'local'],
        'quote_outbox_manual_undo' => ['key' => 'id', 'where' => 'created_at < ?', 'cut' => 'local'],
        'sent_hold_undo' => ['key' => 'undo_id', 'where' => "at <> '' AND at < ?", 'cut' => 'local'],
        'reminder_restore_log' => ['key' => ['batch_id', 'id'], 'where' => "completed_at IS NOT NULL AND completed_at <> '' AND completed_at < ?", 'cut' => 'local'],
        'data_jobs' => ['key' => 'job_id', 'where' => "status IN ('done', 'error', 'cancelled') AND updated_at < ?", 'cut' => 'local'],
        'esign_once' => ['key' => 'token', 'where' => 'created_at < ?', 'cut' => 'local'],
        'esign_nonce' => ['key' => 'nonce', 'where' => "expires_at <> '' AND expires_at < ?", 'cut' => 'utc'],
        'esign_otp' => ['key' => 'signer_id', 'where' => "expires_at <> '' AND expires_at < ?", 'cut' => 'utc'],
    ];
}

function flow_retention_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

/**
 * Tar bort färdiga rader äldre än $days dygn i en tabell ur flow_retention_ttl_specs(). Saknas tabellen görs inget.
 * Returnerar antal borttagna rader.
 */
function flow_retention_ttl_prune(PDO $pdo, string $table, int $days = FLOW_RETENTION_TTL_DAYS, ?int $now = null, ?callable $timeUp = null): int
{
    $spec = flow_retention_ttl_specs()[$table] ?? null;
    if (!is_array($spec) || !flow_tenant_table_exists($pdo, flow_retention_driver($pdo), $table)) {
        return 0;
    }
    $at = ($now ?? time()) - max(1, $days) * 86400;
    $cut = match ($spec['cut']) {
        'utc' => gmdate('Y-m-d\TH:i:s', $at),
        'run' => 'bfr_' . date('YmdHis', $at),
        default => date('Y-m-d H:i:s', $at),
    };
    $keys = is_array($spec['key']) ? $spec['key'] : [$spec['key']];
    foreach ($keys as $col) {
        if (!is_string($col) || preg_match('/\A[a-z_][a-z0-9_]*\z/', $col) !== 1) {
            return 0;
        }
    }
    $where = $spec['where'];
    $keyList = implode(', ', $keys);
    $tuple = count($keys) === 1 ? $keys[0] : '(' . $keyList . ')';
    $selSql = 'SELECT ' . $keyList . ' FROM ' . $table . ' WHERE tenant_id = ? AND ' . $where . ' ORDER BY ' . $keyList . ' LIMIT 500';
    $sel = $pdo->prepare($selSql);
    $removed = 0;
    for ($round = 0; $round < 40; $round++) {
        if ($timeUp !== null && $timeUp()) {
            break;
        }
        $sel->execute([flow_tenant_param(), $cut]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $sel->closeCursor();
        $pairs = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $vals = [];
            foreach ($keys as $col) {
                $vals[] = $row[$col] ?? null;
            }
            $mark = implode("\0", array_map('strval', $vals));
            if (isset($seen[$mark])) {
                continue;
            }
            $seen[$mark] = true;
            $pairs[] = $vals;
        }
        if ($pairs === []) {
            break;
        }
        // Villkoret upprepas i DELETE, så en rad som ändrats sedan urvalet (till exempel blivit pågående) står kvar.
        $slot = count($keys) === 1 ? '?' : '(' . implode(',', array_fill(0, count($keys), '?')) . ')';
        $delSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND ' . $where . ' AND ' . $tuple . ' IN (' . implode(',', array_fill(0, count($pairs), $slot)) . ')';
        $bind = [flow_tenant_param(), $cut];
        foreach ($pairs as $vals) {
            foreach ($vals as $v) {
                $bind[] = $v;
            }
        }
        $del = $pdo->prepare($delSql);
        $del->execute($bind);
        $n = $del->rowCount();
        $removed += $n;
        if ($n === 0) {
            break;
        }
    }

    return $removed;
}

/**
 * Krymper job på send_queue-rader med status failed eller cancelled äldre än $days dygn till samma stub som
 * flow_send_guard_purge_sent_jobs() skriver för sent: base64(serialize(['thread_id' => ...])). Spärren
 * (src/send_guard*) ändras inte. Ingen kod läser job på en failed- eller cancelled-rad för att skicka
 * (flow_send_guard_claim och replay tar bara waiting); offertspärren och trådloggen läser bara tråd-id,
 * som stubben behåller. Raden och metadata (kanal, mall, hashar, tider, status, fel) blir kvar.
 * Samma mönster som flow_send_guard_purge_sent_jobs: 500 rader per varv, högst 40 varv, en transaktion per varv
 * (docs/sql-regler.md §5), $timeUp före varje varv och före varje rad utom den första (då är klockan nyss frågad).
 * Tar tiden slut committas det som hann, resten tas nästa körning. Returnerar antal ändrade rader.
 */
function flow_retention_send_queue_closed_jobs(PDO $pdo, int $days = FLOW_RETENTION_QUEUE_JOB_DAYS, ?int $now = null, ?callable $timeUp = null): int
{
    if (!function_exists('flow_inkorg_thread_send_log_job_thread') || !function_exists('flow_send_guard_sql_stamp')) {
        return 0;
    }
    $cut = flow_send_guard_sql_stamp(($now ?? flow_send_guard_now()) - max(1, $days) * 86400);
    $tenant = flow_tenant_param();
    $stubPrefix = 'YToxOntzOjk6InRocmVhZF9pZCI7';
    $sel = $pdo->prepare("SELECT id FROM send_queue WHERE tenant_id = ? AND status IN ('failed', 'cancelled') AND created_at < ? AND job NOT LIKE ? AND id > ? ORDER BY id LIMIT 500");
    $get = $pdo->prepare("SELECT job FROM send_queue WHERE tenant_id = ? AND id = ? AND status IN ('failed', 'cancelled')");
    $upd = $pdo->prepare("UPDATE send_queue SET job = ? WHERE tenant_id = ? AND id = ? AND status IN ('failed', 'cancelled')");
    $changed = 0;
    $last = 0;
    $stop = false;
    for ($round = 0; $round < 40 && !$stop; $round++) {
        if ($timeUp !== null && $timeUp()) {
            break;
        }
        $sel->execute([$tenant, $cut, $stubPrefix . '%', $last]);
        $ids = $sel->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($ids === []) {
            break;
        }
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $roundChanged = 0;
            foreach ($ids as $n => $id) {
                // Före första raden är klockan nyss frågad (varvets början).
                if ($n > 0 && $timeUp !== null && $timeUp()) {
                    $stop = true;
                    break;
                }
                $last = (int) $id;
                $get->execute([$tenant, $last]);
                $old = $get->fetchColumn();
                $get->closeCursor();
                if (!is_string($old)) {
                    continue;
                }
                $stub = base64_encode(serialize(['thread_id' => flow_inkorg_thread_send_log_job_thread($old)]));
                if ($old === $stub) {
                    continue;
                }
                unset($old);
                $upd->execute([$stub, $tenant, $last]);
                $roundChanged += $upd->rowCount();
            }
            if ($own) {
                $pdo->commit();
            }
            $changed += $roundChanged;
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    return $changed;
}

/**
 * app_error_webhook: seen-rader (spärren «en gång per felgrupp och timme») äldre än $days dygn tas bort.
 * resolved-rader följer sin egen gräns (flow_log_app_error_resolved_prune, 90 dygn). Skrivs genom
 * flow_cutover_webhook_mutate, samma lås som felloggen. Utan SQL-läget görs inget. Returnerar antal borttagna.
 */
function flow_retention_app_error_webhook(int $days = FLOW_RETENTION_TTL_DAYS, ?int $now = null): int
{
    if (!function_exists('flow_cutover_webhook_mutate') || !function_exists('flow_cutover_sql') || !flow_cutover_sql('app_errors_webhook')) {
        return 0;
    }
    $cut = ($now ?? time()) - max(1, $days) * 86400;
    $removed = 0;
    $ok = flow_cutover_webhook_mutate(static function (array $seen, array $resolved) use ($cut, $now, &$removed): ?array {
        $keepSeen = array_filter($seen, static fn ($at): bool => (int) $at >= $cut);
        $keepResolved = function_exists('flow_log_app_error_resolved_prune') ? flow_log_app_error_resolved_prune($resolved, $now) : $resolved;
        $removed = (count($seen) - count($keepSeen)) + (count($resolved) - count($keepResolved));
        if ($removed === 0) {
            return null;
        }

        return ['seen' => $keepSeen, 'resolved' => $keepResolved];
    });

    return $ok ? $removed : 0;
}

/**
 * Tabellerna som rensas, per anslutning, för engångs-OPTIMIZE. Ordningen är fast så att flaggans index pekar rätt.
 *
 * @return list<array{0:string,1:string}> [anslutning, tabell], anslutning = guard, mail, log eller data
 */
function flow_retention_optimize_tables(): array
{
    $out = [['guard', 'send_queue'], ['mail', 'mail_queue'], ['log', 'log_lines'], ['data', 'contacts_write_snapshot'], ['data', 'contacts_write_snapshot_meta']];
    foreach (array_keys(flow_retention_ttl_specs()) as $table) {
        $out[] = ['data', $table];
    }
    $out[] = ['data', flow_kt_name('app_error_webhook')];

    return $out;
}

function flow_retention_pdo_for(string $which): ?PDO
{
    $pdo = match ($which) {
        'guard' => function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null,
        'mail' => function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null,
        'log' => function_exists('flow_log_pdo') ? flow_log_pdo() : null,
        default => function_exists('flow_data_pdo') ? flow_data_pdo() : null,
    };

    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Markerar att första rensningen gått klart, så att OPTIMIZE kan börja. Bara första gången (flaggan saknas).
 * I SQLite sätts flaggan direkt till klar: där görs ingen OPTIMIZE (VACUUM låser hela filen).
 */
function flow_retention_optimize_arm(PDO $pdo, string $driver): void
{
    $state = (string) (flow_settings_value($pdo, $driver, FLOW_RETENTION_OPTIMIZE_KEY) ?? '');
    if ($state !== '') {
        return;
    }
    flow_settings_put($pdo, $driver, FLOW_RETENTION_OPTIMIZE_KEY, $driver === 'mysql' ? '0' : 'klar');
}

/**
 * Engångs-OPTIMIZE TABLE efter första rensningen, en tabell per anrop (ett tick), så att ingen enskild tick
 * blir lång. Flaggan stegas fram innan OPTIMIZE körs: avbryts anropet körs samma tabell inte om. Bara MySQL;
 * en anslutning som inte är MySQL, eller en tabell som saknas, hoppas över. Returnerar tabellen som optimerades,
 * annars tom sträng.
 */
function flow_retention_optimize_step(PDO $pdo): string
{
    if (!function_exists('flow_settings_value') || !function_exists('flow_settings_put')) {
        return '';
    }
    $driver = flow_retention_driver($pdo);
    try {
        $state = (string) (flow_settings_value($pdo, $driver, FLOW_RETENTION_OPTIMIZE_KEY) ?? '');
    } catch (Throwable) {
        return '';
    }
    if ($state === '' || $state === 'klar' || preg_match('/\A\d{1,3}\z/', $state) !== 1) {
        // Engångsflödet är inte i gång (ej armat eller klart): veckokörningen får ta tick:en.
        return flow_retention_optimize_weekly_step($pdo, $driver);
    }
    $tables = flow_retention_optimize_tables();
    $index = (int) $state;
    $next = $index + 1 >= count($tables) ? 'klar' : (string) ($index + 1);
    if (!flow_settings_put($pdo, $driver, FLOW_RETENTION_OPTIMIZE_KEY, $next)) {
        return '';
    }
    if (!isset($tables[$index])) {
        return '';
    }
    [$which, $table] = $tables[$index];
    try {
        $target = flow_retention_pdo_for($which);
        if (!$target instanceof PDO || flow_retention_driver($target) !== 'mysql' || !flow_tenant_table_exists($target, 'mysql', $table)) {
            return '';
        }
        // Tabellnamnet kommer ur den fasta listan ovan, aldrig ur indata.
        $sql = 'OPTIMIZE TABLE ' . $table;
        $stmt = $target->query($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->fetchAll();
            $stmt->closeCursor();
        }
        error_log('flow rensning optimize ' . $table);

        return $table;
    } catch (Throwable $e) {
        error_log('tick optimize ' . $table . ' ' . $e::class);

        return '';
    }
}

/** Tabeller som OPTIMIZE:as en gång i veckan: [anslutning, tabell]. Fast lista, aldrig indata. */
function flow_retention_optimize_weekly_tables(): array
{
    return [['guard', 'send_queue'], ['mail', 'mail_queue']];
}

/**
 * Återkommande OPTIMIZE TABLE en gång i veckan för send_queue och mail_queue, högst en tabell per anrop.
 * Senaste körning ligger i inställningen retention_optimize_weekly_<tabell> (unix-tid). Saknas den skrivs bara
 * dagens stämpel (ingen OPTIMIZE), så första körningen sker tidigast sju dygn efter driftsättning. Stämpeln
 * skrivs före OPTIMIZE: avbryts anropet körs samma tabell inte om förrän nästa vecka. Bara MySQL.
 * $now och $targetFor finns för tester. Returnerar tabellen som optimerades, annars tom sträng.
 */
function flow_retention_optimize_weekly_step(PDO $pdo, string $driver, ?int $now = null, ?callable $targetFor = null): string
{
    $now ??= time();
    $targetFor ??= 'flow_retention_pdo_for';
    $due = null;
    $stamped = false;
    foreach (flow_retention_optimize_weekly_tables() as [$which, $table]) {
        $key = 'retention_optimize_weekly_' . $table;
        try {
            $raw = (string) (flow_settings_value($pdo, $driver, $key) ?? '');
        } catch (Throwable) {
            return '';
        }
        if (preg_match('/\A\d{9,12}\z/', $raw) !== 1) {
            $stamped = flow_settings_put($pdo, $driver, $key, (string) $now) || $stamped;
            continue;
        }
        if ($due === null && $now - (int) $raw >= 7 * 86400) {
            $due = [$which, $table, $key];
        }
    }
    if ($stamped || $due === null) {
        return '';
    }
    [$which, $table, $key] = $due;
    if (!flow_settings_put($pdo, $driver, $key, (string) $now)) {
        return '';
    }
    try {
        $target = $targetFor($which);
        if (!$target instanceof PDO || flow_retention_driver($target) !== 'mysql' || !flow_tenant_table_exists($target, 'mysql', $table)) {
            return '';
        }
        // Tabellnamnet kommer ur den fasta listan ovan, aldrig ur indata.
        $sql = 'OPTIMIZE TABLE ' . $table;
        $stmt = $target->query($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->fetchAll();
            $stmt->closeCursor();
        }
        error_log('flow rensning optimize vecka ' . $table);

        return $table;
    } catch (Throwable $e) {
        error_log('tick optimize vecka ' . $table . ' ' . $e::class);

        return '';
    }
}
