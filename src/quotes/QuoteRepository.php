<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot quote_outbox, quote_outbox_event,
 * quote_outbox_manual_undo och läsningen av quote_queue.
 * SQLite och MySQL. Frågetexten är densamma som tidigare.
 */
final class QuoteRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function ensure(string $driver): void
    {
        if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($this->pdo)) {
            return;
        }
        // En gång per PDO (#1320): nyckel driver + DDL + probe, så en spärrad/avskalad första körning kan köras om.
        $memo = function_exists('flow_pdo_cache') ? flow_pdo_cache('quote_outbox_ensure') : null;
        $memoKey = $driver . (!function_exists('flow_schema_ddl_allowed') || flow_schema_ddl_allowed() ? ':ddl' : ':noddl')
            . (!function_exists('flow_schema_probe_allowed') || flow_schema_probe_allowed() ? ':probe' : ':noprobe');
        if ($memo !== null && ($memo[$this->pdo] ?? null) === $memoKey) {
            return;
        }
        if (function_exists('flow_schema_ddl_allowed') && !flow_schema_ddl_allowed()) {
            // schema_ddl av (drift): ingen CREATE/ALTER/index, bara läs om tabellerna finns (som SideRepository). Migreringen skapar dem.
            if (!str_ends_with($memoKey, ':noprobe')) {
                $missing = [];
                $checked = true;
                try {
                    foreach (['quote_outbox', 'quote_outbox_event', 'quote_outbox_manual_undo'] as $table) {
                        if (!flow_tenant_table_exists($this->pdo, $driver, $table)) {
                            $missing[] = $table;
                        }
                    }
                } catch (Throwable) {
                    $checked = false;
                }
                if (($missing !== [] || !$checked) && function_exists('flow_log_app_error')) {
                    $msg = $checked
                        ? 'Offertkön saknar tabell (' . implode(', ', $missing) . '). schema_ddl är av, kör migreringen.'
                        : 'Kunde inte kontrollera offertköns tabeller. schema_ddl är av.';
                    flow_log_app_error('db', $msg, ['no_webhook' => true, 'skip_request' => true, 'dedupe_seconds' => 86400]);
                }
                if (!$checked) {
                    return; // inget memo: nästa anrop provar igen
                }
            }
            if ($memo !== null) {
                $memo[$this->pdo] = $memoKey;
            }

            return;
        }
        if ($driver === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox (
                idem_key VARCHAR(255) NOT NULL,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                product VARCHAR(32) NOT NULL DEFAULT \'\',
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                attempts INT NOT NULL DEFAULT 0,
                next_attempt_at INT UNSIGNED NOT NULL DEFAULT 0,
                reason VARCHAR(191) NOT NULL DEFAULT \'\',
                queued_at INT UNSIGNED NOT NULL,
                updated_at DATETIME NOT NULL,
                manual_send TINYINT(1) NOT NULL DEFAULT 0,
                operator_send TINYINT(1) NOT NULL DEFAULT 0,
                guard_job INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (idem_key),
                KEY quote_outbox_thread (thread_id),
                KEY quote_outbox_due (status, next_attempt_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox_event (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                product VARCHAR(32) NOT NULL DEFAULT \'\',
                status VARCHAR(16) NOT NULL,
                reason VARCHAR(191) NOT NULL DEFAULT \'\',
                attempts INT NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY quote_outbox_event_thread (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox_manual_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                undo_id VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                idem_key VARCHAR(255) NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                manual_send TINYINT(1) NOT NULL DEFAULT 0,
                undone_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                KEY quote_outbox_manual_undo_undo_id (undo_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox (
                idem_key TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                thread_id TEXT NOT NULL,
                product TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL DEFAULT \'pending\',
                attempts INTEGER NOT NULL DEFAULT 0,
                next_attempt_at INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL DEFAULT \'\',
                queued_at INTEGER NOT NULL,
                updated_at TEXT NOT NULL,
                manual_send INTEGER NOT NULL DEFAULT 0,
                operator_send INTEGER NOT NULL DEFAULT 0,
                guard_job INTEGER NOT NULL DEFAULT 0
            )'
            );
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS quote_outbox_thread ON quote_outbox (thread_id)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS quote_outbox_due ON quote_outbox (status, next_attempt_at)');
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox_event (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                thread_id TEXT NOT NULL,
                product TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL,
                reason TEXT NOT NULL DEFAULT \'\',
                attempts INTEGER NOT NULL DEFAULT 0
            )'
            );
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS quote_outbox_event_thread ON quote_outbox_event (thread_id)');
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS quote_outbox_manual_undo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                undo_id TEXT NOT NULL,
                created_at TEXT NOT NULL,
                idem_key TEXT NOT NULL,
                thread_id TEXT NOT NULL,
                manual_send INTEGER NOT NULL DEFAULT 0,
                undone_at TEXT
            )'
            );
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS quote_outbox_manual_undo_undo_id ON quote_outbox_manual_undo (undo_id)');
        }
        flow_ensure_tenant_indexes($this->pdo, $driver, ['quote_outbox', 'quote_outbox_event', 'quote_outbox_manual_undo']);
        if (function_exists('flow_ensure_table_columns')) {
            flow_ensure_table_columns($this->pdo, 'quote_outbox', [
                'manual_send' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'operator_send' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'guard_job' => $driver === 'mysql' ? 'INT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'deferred' => $driver === 'mysql' ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'deferred_at' => $driver === 'mysql' ? 'INT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'alerted_at' => $driver === 'mysql' ? 'INT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'reminder_id' => $driver === 'mysql' ? 'INT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'quote_sent_at' => $driver === 'mysql' ? 'INT UNSIGNED NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'force_already_out' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'override_reason' => $driver === 'mysql' ? "VARCHAR(500) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
                'sender_mailbox' => $driver === 'mysql' ? "VARCHAR(191) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
                'company' => $driver === 'mysql' ? "VARCHAR(16) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
            ], $driver, true);
        }
        if ($memo !== null) {
            $memo[$this->pdo] = $memoKey;
        }
    }

    public function mysqlGetLock(): int
    {
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, 5)'); // fas 6: låset per kund (tenant 1 behåller namnet)
        $stmt = $stmt->execute([flow_tenant_settings_key('flow_quote_outbox')]) ? $stmt : false;

        return $stmt ? (int) $stmt->fetchColumn() : 0;
    }

    public function mysqlReleaseLock(): void
    {
        $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([flow_tenant_settings_key('flow_quote_outbox')]);
    }

    /** @return list<array<string, mixed>> */
    public function selectOpenMap(): array
    {
        $stmt = flow_tenant_query($this->pdo,
            "SELECT idem_key, thread_id, product, status, attempts, next_attempt_at, queued_at, manual_send, operator_send
             FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending')"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectOpenKeys(): array
    {
        $stmt = flow_tenant_query($this->pdo, "SELECT idem_key FROM quote_outbox WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending')");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectSendingOpen(): array
    {
        $stmt = flow_tenant_query($this->pdo,
            "SELECT idem_key, thread_id, product, attempts, next_attempt_at, updated_at
             FROM quote_outbox WHERE tenant_id = ? AND status = 'sending'"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function selectAlertRow(string $idem): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT thread_id, product, status, attempts, deferred, deferred_at, queued_at, alerted_at, reason
             FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?'
        );
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function claimAlert(string $idem, int $now): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE quote_outbox SET alerted_at = ?
             WHERE tenant_id = ? AND idem_key = ? AND alerted_at = 0 AND status IN ('pending', 'retry', 'sending', 'waiting')"
        );
        $stmt->execute([$now, flow_tenant_param(), $idem]);

        return $stmt->rowCount();
    }

    /** @return list<array<string, mixed>> */
    public function selectStuck(int $limit): array
    {
        $stmt = flow_tenant_query($this->pdo,
            "SELECT thread_id, product, status, attempts, reason, queued_at
             FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('held', 'waiting', 'skipped')
             ORDER BY updated_at DESC
             LIMIT " . $limit
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    public function upsertPending(
        string $idem,
        string $thread,
        string $product,
        string $status,
        int $attempts,
        int $next,
        int $queuedAt,
        string $updatedAt,
        int $manual,
        int $operator = 0
    ): void {
        $insert = 'INSERT INTO quote_outbox (tenant_id, idem_key, thread_id, product, status, attempts, next_attempt_at, reason, queued_at, updated_at, manual_send, operator_send)
           VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, \'\', ?, ?, ?, ?)';
        // Fas 6: idem_key är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        $sql = $this->isMysql()
            ? $insert . '
           ON DUPLICATE KEY UPDATE
             thread_id = IF(status IN (\'sent\', \'skipped\', \'waiting\'), thread_id, VALUES(thread_id)),
             product = IF(status IN (\'sent\', \'skipped\', \'waiting\'), product, VALUES(product)),
             attempts = IF(status IN (\'sent\', \'skipped\', \'waiting\'), attempts, VALUES(attempts)),
             next_attempt_at = IF(status IN (\'sent\', \'skipped\', \'waiting\'), next_attempt_at, VALUES(next_attempt_at)),
             reason = IF(status IN (\'sent\', \'skipped\', \'waiting\', \'held\'), reason, IF(VALUES(status) = \'pending\', \'\', reason)),
             queued_at = IF(status IN (\'sent\', \'skipped\', \'waiting\'), queued_at, VALUES(queued_at)),
             updated_at = IF(status IN (\'sent\', \'skipped\', \'waiting\'), updated_at, VALUES(updated_at)),
             manual_send = IF(status IN (\'sent\', \'skipped\', \'waiting\'), manual_send, VALUES(manual_send)),
             operator_send = IF(status IN (\'sent\', \'skipped\', \'waiting\'), operator_send, VALUES(operator_send)),
             status = IF(status IN (\'sent\', \'skipped\', \'waiting\'), status, VALUES(status))'
            : $insert . '
           ON CONFLICT(idem_key) DO UPDATE SET thread_id = excluded.thread_id, product = excluded.product, status = excluded.status,
             attempts = excluded.attempts, next_attempt_at = excluded.next_attempt_at,
             reason = CASE WHEN excluded.status = \'pending\' THEN \'\' ELSE quote_outbox.reason END, queued_at = excluded.queued_at, updated_at = excluded.updated_at,
             manual_send = excluded.manual_send,
             operator_send = excluded.operator_send
           WHERE quote_outbox.status IN (\'pending\', \'retry\', \'sending\')';
        flow_tenant_upsert($this->pdo, 'quote_outbox', ['idem_key' => $idem], $insert, $sql, [$idem, $thread, $product, $status, $attempts, $next, $queuedAt, $updatedAt, $manual, $operator]);
    }

    /** @param list<string> $keys */
    public function deleteOpenKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $del = $this->pdo->prepare(
            "DELETE FROM quote_outbox WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending') AND idem_key IN ({$marks})"
        );
        $del->execute(array_merge([flow_tenant_param()], $keys));
    }

    /** @return list<array<string, mixed>> */
    public function selectDue(int $limit, int $now): array
    {
        $limit = max(1, $limit);
        $stmt = $this->pdo->prepare(
            "SELECT idem_key, thread_id, product, attempts, queued_at, manual_send
             FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending')
               AND (next_attempt_at = 0 OR next_attempt_at <= ?)
             ORDER BY attempts ASC, manual_send DESC, queued_at ASC
             LIMIT " . $limit
        );
        $stmt->execute([flow_tenant_param(), $now]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function selectStatusReason(string $idem): ?array
    {
        $look = $this->pdo->prepare('SELECT status, reason FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $look->execute([flow_tenant_param(), $idem]);
        $got = $look->fetch(PDO::FETCH_ASSOC);

        return is_array($got) ? $got : null;
    }

    /** Transport och tidsbudget får inte bli ett tak. Kolumnnamnet är internt. */
    private function transportReasonSql(): string
    {
        $reason = 'LOWER(reason)';

        return '(' . $reason . " IN ('aborted','timeout','tidsgrans','tidsbudget','drain','budget','uncertain','dead')"
            . ' OR ' . $reason . " LIKE '%graph 0%'"
            . ' OR ' . $reason . " LIKE '%timeout%'"
            . ' OR ' . $reason . " LIKE '%tidsgrans%'"
            . ' OR ' . $reason . " LIKE '%tidsgräns%'"
            . ' OR ' . $reason . " LIKE '%tidsbudget%'"
            . ' OR ' . $reason . " LIKE '%quote drain%'"
            . ' OR ' . $reason . " LIKE '%quote budget%'"
            . ' OR ' . $reason . " LIKE '%kunde inte läsa skickat%'"
            . ' OR ' . $reason . " LIKE '%utskicket misslyckades%'"
            . ' OR ' . $reason . " LIKE '%osäker leverans%'"
            . ' OR ' . $reason . " LIKE '%osaker leverans%'"
            . ')';
    }

    public function claimSending(string $idem, int $until, string $updatedAt, int $now): int
    {
        $openCap = $this->transportReasonSql();
        $stmt = $this->pdo->prepare(
            "UPDATE quote_outbox
             SET status = 'sending', attempts = attempts + 1, next_attempt_at = ?, updated_at = ?
             WHERE tenant_id = ? AND idem_key = ?
               AND next_attempt_at <= ?
               AND (attempts < 8 OR {$openCap})
               AND status IN ('pending', 'retry', 'queued', 'sending')"
        );
        $stmt->execute([$until, $updatedAt, flow_tenant_param(), $idem, $now]);

        return $stmt->rowCount();
    }

    public function skipMaxAttempts(string $idem, string $updatedAt, int $now): int
    {
        $transport = $this->transportReasonSql();
        $skip = $this->pdo->prepare(
            "UPDATE quote_outbox
         SET status = 'skipped', reason = 'max_attempts', next_attempt_at = 0, updated_at = ?
         WHERE tenant_id = ? AND idem_key = ?
           AND next_attempt_at <= ?
           AND attempts >= 8
           AND NOT {$transport}
           AND status IN ('pending', 'retry', 'sending')"
        );
        $skip->execute([$updatedAt, flow_tenant_param(), $idem, $now]);

        return $skip->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function selectThreadProductAttempts(string $idem): ?array
    {
        $info = $this->pdo->prepare('SELECT thread_id, product, attempts FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $info->execute([flow_tenant_param(), $idem]);
        $got = $info->fetch(PDO::FETCH_ASSOC);

        return is_array($got) ? $got : null;
    }

    public function insertEvent(string $createdAt, string $tid, string $product, string $status, string $reason, int $attempts): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO quote_outbox_event (tenant_id, created_at, thread_id, product, status, reason, attempts) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$createdAt, $tid, $product, $status, $reason, $attempts]);
    }

    /** @return list<array<string, mixed>> */
    public function selectEvents(string $tid): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at, product, status, reason, attempts FROM quote_outbox_event WHERE tenant_id = ? AND thread_id = ? ORDER BY id ASC'
        );
        $stmt->execute([flow_tenant_param(), $tid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Köhändelser för flera trådar i en fråga (flow_status step=leads, återköning av hållna rader), äldst först. Högst 2000 rader.
     *
     * @param list<string> $threadIds
     * @return list<array<string, mixed>>
     */
    public function selectEventsForThreads(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT thread_id, product, status, reason FROM quote_outbox_event WHERE tenant_id = ? AND thread_id IN (' . implode(',', array_fill(0, count($threadIds), '?')) . ') ORDER BY id ASC LIMIT 2000'
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($threadIds)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Levererade outbox-rader (sent/reminder_created/done) för trådarna, för efterhandsrättning av offertloggen.
     *
     * @param list<string> $threadIds
     * @return list<array<string, mixed>>
     */
    public function selectDeliveredForThreads(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT thread_id, product, updated_at FROM quote_outbox WHERE tenant_id = ? AND thread_id IN ('
            . implode(',', array_fill(0, count($threadIds), '?')) . ") AND status IN ('sent', 'reminder_created', 'done')"
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($threadIds)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** Villkoret för en hållen rad som får släppas tillbaka: taket nåddes, inget landningsbevis på raden. */
    private const REQUEUE_WHERE = "status = 'held' AND reason IN ('tidsgrans_cap', 'transport_cap')"
        . " AND IFNULL(quote_sent_at, 0) = 0 AND IFNULL(sender_mailbox, '') = ''";

    /**
     * Hållna rader som kan släppas tillbaka till kön (flow_quote_outbox_requeue_presend), äldst först. Bara rader köade efter $since.
     *
     * @return list<array<string, mixed>>
     */
    public function selectHeldForRequeue(int $since, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT idem_key, thread_id, product, reason FROM quote_outbox WHERE tenant_id = ? AND ' . self::REQUEUE_WHERE . ' AND queued_at >= ? ORDER BY queued_at ASC' . flow_sql_limit_clause($limit)
        );
        $stmt->execute([flow_tenant_param(), $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Hållen rad tillbaka till kön med noll försök. Villkorad: en rad som någon annan hunnit ändra rörs inte.
     * $verify falskt (bevisat före utskicket): pending, automatisk rad får reason klassning, manuell rad tom reason.
     * $verify sant (historiken kan dölja en leverans): retry/uncertain, så kön gör Skickat-kontrollen före ett nytt mejl.
     */
    public function requeueHeld(string $idem, string $updatedAt, bool $verify): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE quote_outbox SET status = ?, attempts = 0, next_attempt_at = 0, alerted_at = 0,'
            . " reason = CASE WHEN ? <> '' THEN 'uncertain' WHEN manual_send = 1 OR operator_send = 1 THEN '' ELSE 'klassning' END, updated_at = ?"
            . ' WHERE tenant_id = ? AND idem_key = ? AND ' . self::REQUEUE_WHERE
        );
        $stmt->execute([$verify ? 'retry' : 'pending', $verify ? 'uncertain' : '', $updatedAt, flow_tenant_param(), $idem]);

        return $stmt->rowCount();
    }

    public function selectAttempts(string $idem): mixed
    {
        $stmt = $this->pdo->prepare('SELECT attempts FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return $stmt->fetchColumn();
    }

    public function selectStatusByIdem(string $idem): mixed
    {
        $stmt = $this->pdo->prepare('SELECT status FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return $stmt->fetchColumn();
    }

    public function selectStatusByThread(string $tid): mixed
    {
        $stmt = $this->pdo->prepare(
            "SELECT status FROM quote_outbox WHERE tenant_id = ? AND thread_id = ? ORDER BY CASE status
                    WHEN 'waiting' THEN 0 WHEN 'sending' THEN 0 WHEN 'pending' THEN 1 WHEN 'retry' THEN 2
                    WHEN 'sent' THEN 3 WHEN 'skipped' THEN 4 ELSE 5 END, queued_at DESC LIMIT 1"
        );
        $stmt->execute([flow_tenant_param(), $tid]);

        return $stmt->fetchColumn();
    }

    public function mark(string $idem, string $status, int $attempts, int $nextAt, string $reason, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE quote_outbox SET status = ?, attempts = ?, next_attempt_at = ?, reason = ?, updated_at = ? WHERE tenant_id = ? AND idem_key = ?'
        );
        $stmt->execute([$status, $attempts, $nextAt, $reason, $updatedAt, flow_tenant_param(), $idem]);
    }

    public function finalize(string $idem, string $status, string $reason, string $updatedAt): void
    {
        $clearForce = in_array($status, ['sent', 'reminder_created', 'done'], true);
        $sql = $clearForce
            ? "UPDATE quote_outbox SET status = ?, reason = ?, next_attempt_at = 0, force_already_out = 0, override_reason = '', updated_at = ? WHERE tenant_id = ? AND idem_key = ?"
            : 'UPDATE quote_outbox SET status = ?, reason = ?, next_attempt_at = 0, updated_at = ? WHERE tenant_id = ? AND idem_key = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$status, $reason, $updatedAt, flow_tenant_param(), $idem]);
    }

    /** @return array<string, mixed>|null */
    /**
     * Rader som låg öppna när offertloggen tog över kön (src/offert_logg.php). Rader som knappen Skicka offert köat
     * (manual_send = 1) flyttas inte: de har en människa bakom sig.
     *
     * @return list<array<string, mixed>>
     */
    public function selectOpenForOffertLogg(int $limit, int $queuedBefore): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT idem_key, thread_id, product FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending', 'queued', 'waiting', 'held') AND queued_at < ? AND manual_send = 0
             ORDER BY queued_at LIMIT " . max(1, $limit)
        );
        $stmt->execute([flow_tenant_param(), $queuedBefore]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function selectDefer(string $idem): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status, attempts, deferred, deferred_at FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateDefer(string $idem, string $status, int $attempts, int $nextAt, string $reason, int $deferred, int $since, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE quote_outbox
             SET status = ?, attempts = ?, next_attempt_at = ?, reason = ?, deferred = ?, deferred_at = ?, updated_at = ?
             WHERE tenant_id = ? AND idem_key = ?'
        );
        $stmt->execute([$status, $attempts, $nextAt, $reason, $deferred, $since, $updatedAt, flow_tenant_param(), $idem]);
    }

    /** @return array<string, mixed>|null */
    public function selectForce(string $idem): ?array
    {
        $stmt = $this->pdo->prepare('SELECT force_already_out, override_reason, status FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateForce(string $idem, int $flag, string $reason): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE quote_outbox SET force_already_out = ?, override_reason = ? WHERE tenant_id = ? AND idem_key = ? AND status IN ('pending', 'retry', 'queued')"
        );
        $stmt->execute([$flag, $reason, flow_tenant_param(), $idem]);
    }

    /** @return list<string> */
    public function selectAlertStuckKeys(int $limit, int $min, int $cut): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT idem_key FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('pending', 'retry', 'waiting')
               AND alerted_at = 0
               AND (deferred >= ? OR attempts >= ? OR queued_at <= ? OR (deferred_at > 0 AND deferred_at <= ?))
             ORDER BY queued_at ASC
             LIMIT " . $limit
        );
        $stmt->execute([flow_tenant_param(), $min, $min, $cut, $cut]);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row) && (string) ($row['idem_key'] ?? '') !== '') {
                $keys[] = (string) $row['idem_key'];
            }
        }

        return $keys;
    }

    public function selectLegacyQueuePayload(): mixed
    {
        $stmt = $this->pdo->query("SELECT payload FROM quote_queue WHERE doc_key = 'quote_queue' LIMIT 1");

        return $stmt ? $stmt->fetchColumn() : false;
    }

    /** @return list<array<string, mixed>> */
    public function selectStatusCounts(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT status, COUNT(*) AS n FROM quote_outbox WHERE tenant_id = ? GROUP BY status');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /**
     * Läge för flow_status: antal per status och äldsta köstämpel (queued_at) per status.
     * Plus antal skickade (status sent, reminder_created, done) med quote_sent_at från $sentSince (unix-sekunder). Bara läsning, ingen ensure.
     *
     * @return array{groups: list<array<string, mixed>>, sent_since: int}
     */
    public function flowSummary(int $sentSince): array
    {
        $stmt = flow_tenant_query($this->pdo,
            'SELECT status, COUNT(*) AS n, MIN(CASE WHEN queued_at > 0 THEN queued_at END) AS oldest FROM quote_outbox WHERE tenant_id = ? GROUP BY status'
        );
        $groups = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        // sent, reminder_created och done är samma avslut (flow_quote_outbox_mail_done). Stämpeln är INT.
        $sent = $this->pdo->prepare("SELECT COUNT(*) FROM quote_outbox WHERE tenant_id = ? AND status IN ('sent', 'reminder_created', 'done') AND quote_sent_at >= ?");
        $sent->execute([flow_tenant_param(), $sentSince]);

        return ['groups' => is_array($groups) ? $groups : [], 'sent_since' => (int) $sent->fetchColumn()];
    }

    /**
     * Läge för flow_status: köade rader (pending, retry, sending, waiting), äldst först, högst 10.
     * Bara status, försök, tider och reason. Inget tråd-id och ingen nyckel. Bara läsning, ingen ensure.
     *
     * @return list<array<string, mixed>>
     */
    public function flowQueued(): array
    {
        $stmt = flow_tenant_query($this->pdo,
            "SELECT status, attempts, next_attempt_at, reason, queued_at FROM quote_outbox WHERE tenant_id = ? AND status IN ('pending', 'retry', 'sending', 'waiting') ORDER BY queued_at ASC LIMIT 10"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    public function selectManualSend(string $idem): mixed
    {
        $stmt = $this->pdo->prepare('SELECT manual_send FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return $stmt->fetchColumn();
    }

    public function selectCompany(string $idem): string
    {
        $stmt = $this->pdo->prepare('SELECT company FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $got = $stmt->fetchColumn();

        return is_string($got) ? $got : '';
    }

    public function selectOperatorSend(string $idem): mixed
    {
        $stmt = $this->pdo->prepare('SELECT operator_send FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return $stmt->fetchColumn();
    }

    public function markOperator(string $idem, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare('UPDATE quote_outbox SET operator_send = 1, updated_at = ? WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([$updatedAt, flow_tenant_param(), $idem]);
    }

    /** @return list<array<string, mixed>> */
    public function selectSkippedByThread(string $tid): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT idem_key, thread_id, product, reason FROM quote_outbox WHERE tenant_id = ? AND thread_id = ? AND status = 'skipped'"
        );
        $stmt->execute([flow_tenant_param(), $tid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function selectIdemRow(string $idem): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status, attempts, next_attempt_at, reason, product, guard_job, quote_sent_at, sender_mailbox FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Alla utbox-rader för listans trådar. Anroparen väljer samma rad som selectThreadRow.
     *
     * @param list<string> $threadIds
     * @return list<array<string, mixed>>
     */
    public function selectRowsForThreads(array $threadIds): array
    {
        $threadIds = array_values(array_unique(array_filter(array_map(static fn ($id): string => trim((string) $id), $threadIds), static fn (string $id): bool => $id !== '')));
        if ($threadIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($threadIds, 80) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT thread_id, status, attempts, next_attempt_at, reason, product, guard_job, queued_at, updated_at FROM quote_outbox WHERE tenant_id = ? AND thread_id IN (' . $marks . ')'
            );
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $out[] = $row;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function selectThreadRow(string $tid): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT status, attempts, next_attempt_at, reason, product, guard_job FROM quote_outbox WHERE tenant_id = ? AND thread_id = ? ORDER BY CASE status
                    WHEN 'waiting' THEN 0 WHEN 'sending' THEN 0 WHEN 'pending' THEN 1 WHEN 'retry' THEN 2
                    WHEN 'sent' THEN 3 WHEN 'skipped' THEN 4 ELSE 5 END, queued_at DESC LIMIT 1"
        );
        $stmt->execute([flow_tenant_param(), $tid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function enqueue(string $idem, string $tid, string $product, int $at, string $updatedAt, int $manual, string $company = ''): void
    {
        $insert = 'INSERT INTO quote_outbox (tenant_id, idem_key, thread_id, product, status, attempts, next_attempt_at, reason, queued_at, updated_at, manual_send, company)
           VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, \'pending\', 0, 0, \'\', ?, ?, ?, ?)';
        // Fas 6: idem_key är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        $sql = $this->isMysql()
            ? $insert . '
           ON DUPLICATE KEY UPDATE
             attempts = IF(status = \'skipped\', 0, attempts),
             next_attempt_at = IF(status = \'skipped\', 0, next_attempt_at),
             reason = IF(status = \'skipped\', \'\', reason),
             queued_at = IF(status = \'skipped\', VALUES(queued_at), queued_at),
             updated_at = IF(status = \'skipped\', VALUES(updated_at), updated_at),
             thread_id = IF(status = \'skipped\', VALUES(thread_id), thread_id),
             product = IF(status = \'skipped\', VALUES(product), product),
             company = IF(status = \'skipped\', VALUES(company), company),
             status = IF(status = \'skipped\', \'pending\', status),
             manual_send = IF(status IN (\'sent\', \'sending\'), manual_send, GREATEST(manual_send, VALUES(manual_send)))'
            : $insert . '
           ON CONFLICT(idem_key) DO UPDATE SET status = \'pending\', attempts = 0, next_attempt_at = 0, reason = \'\',
             queued_at = excluded.queued_at, updated_at = excluded.updated_at, thread_id = excluded.thread_id, product = excluded.product,
             company = excluded.company,
             manual_send = MAX(quote_outbox.manual_send, excluded.manual_send)
           WHERE quote_outbox.status = \'skipped\'';
        flow_tenant_upsert($this->pdo, 'quote_outbox', ['idem_key' => $idem], $insert, $sql, [$idem, $tid, $product, $at, $updatedAt, $manual, $company]);
    }

    public function resetManualLease(string $idem, string $updatedAt, int $now, string $company = ''): void
    {
        $up = $this->pdo->prepare(
            "UPDATE quote_outbox
                 SET status = 'pending', attempts = 0, next_attempt_at = 0, manual_send = 1, reason = '', alerted_at = 0, company = ?, updated_at = ?
                 WHERE tenant_id = ? AND idem_key = ?
                   AND IFNULL(quote_sent_at, 0) = 0
                   AND IFNULL(sender_mailbox, '') = ''
                   AND IFNULL(reason, '') <> 'sent_uncertain'
                   AND (
                     status IN ('pending', 'retry', 'skipped', 'held')
                     OR (status = 'sending' AND next_attempt_at <= ?)
                   )"
        );
        $up->execute([$company, $updatedAt, flow_tenant_param(), $idem, $now]);
    }

    /** @return array<string, mixed>|null */
    public function selectStatusManual(string $idem): ?array
    {
        $chk = $this->pdo->prepare('SELECT status, manual_send FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $chk->execute([flow_tenant_param(), $idem]);
        $got = $chk->fetch(PDO::FETCH_ASSOC);

        return is_array($got) ? $got : null;
    }

    /** @return array<string, mixed>|null */
    public function selectGuardLook(string $idem): ?array
    {
        $look = $this->pdo->prepare('SELECT status, attempts, product, guard_job FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $look->execute([flow_tenant_param(), $idem]);
        $got = $look->fetch(PDO::FETCH_ASSOC);

        return is_array($got) ? $got : null;
    }

    public function updateGuardWaiting(string $idem, string $reason, int $jobId, string $product, string $updatedAt): void
    {
        $upd = $this->pdo->prepare(
            "UPDATE quote_outbox
                     SET status = 'waiting', reason = ?, next_attempt_at = 0,
                         guard_job = CASE WHEN ? > 0 THEN ? ELSE guard_job END,
                         product = CASE WHEN product = '' AND ? <> '' THEN ? ELSE product END,
                         updated_at = ?
                     WHERE tenant_id = ? AND idem_key = ? AND status IN ('pending', 'retry', 'sending', 'waiting')"
        );
        $upd->execute([$reason, $jobId, $jobId, $product, $product, $updatedAt, flow_tenant_param(), $idem]);
    }

    public function insertGuardWaiting(string $idem, string $tid, string $product, string $reason, int $queuedAt, string $updatedAt, int $jobId): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO quote_outbox (tenant_id, idem_key, thread_id, product, status, attempts, next_attempt_at, reason, queued_at, updated_at, manual_send, guard_job)
                 VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, \'waiting\', 0, 0, ?, ?, ?, 0, ?)'
        );
        $ins->execute([$idem, $tid, $product, $reason, $queuedAt, $updatedAt, $jobId]);
    }

    /** @return list<array<string, mixed>> */
    public function selectWaiting(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = flow_tenant_query($this->pdo,
            "SELECT idem_key, thread_id, product, guard_job FROM quote_outbox
             WHERE tenant_id = ? AND status = 'waiting' ORDER BY queued_at ASC LIMIT " . $limit
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectWaitingByGuardJob(int $jobId): array
    {
        $stmt = $this->pdo->prepare("SELECT idem_key, thread_id, product FROM quote_outbox WHERE tenant_id = ? AND guard_job = ? AND status = 'waiting'");
        $stmt->execute([flow_tenant_param(), $jobId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function hasManualEvidence(string $tid, string $product, string $since, string $until): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM quote_outbox_event
             WHERE tenant_id = ? AND thread_id = ? AND product = ? AND reason = 'offer_send_one'
               AND created_at >= ? AND created_at <= ?
             LIMIT 1"
        );
        $stmt->execute([flow_tenant_param(), $tid, $product, $since, $until]);

        return (bool) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function selectManualCandidates(int $since, int $until): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT idem_key, thread_id, product, manual_send, status
             FROM quote_outbox
             WHERE tenant_id = ? AND status IN ('pending', 'retry') AND queued_at >= ? AND queued_at <= ?"
        );
        $stmt->execute([flow_tenant_param(), $since, $until]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function insertManualUndo(string $undoId, string $createdAt, string $idem, string $tid, int $manual): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO quote_outbox_manual_undo (tenant_id, undo_id, created_at, idem_key, thread_id, manual_send) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        );
        $ins->execute([$undoId, $createdAt, $idem, $tid, $manual]);
    }

    public function markManual(string $idem, string $updatedAt): void
    {
        $up = $this->pdo->prepare(
            "UPDATE quote_outbox SET manual_send = 1, updated_at = ? WHERE tenant_id = ? AND idem_key = ? AND status IN ('pending', 'retry')"
        );
        $up->execute([$updatedAt, flow_tenant_param(), $idem]);
    }

    /** @return list<array<string, mixed>> */
    public function selectUndoRows(string $undoId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, idem_key, thread_id, manual_send FROM quote_outbox_manual_undo WHERE tenant_id = ? AND undo_id = ? AND undone_at IS NULL ORDER BY id ASC'
        );
        $stmt->execute([flow_tenant_param(), $undoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function restoreManual(int $manual, string $updatedAt, string $idem): int
    {
        $up = $this->pdo->prepare("UPDATE quote_outbox SET manual_send = ?, updated_at = ? WHERE tenant_id = ? AND idem_key = ? AND status IN ('pending', 'retry')");
        $up->execute([$manual, $updatedAt, flow_tenant_param(), $idem]);

        return $up->rowCount();
    }

    public function markUndoDone(string $updatedAt, int $id): void
    {
        $done = $this->pdo->prepare('UPDATE quote_outbox_manual_undo SET undone_at = ? WHERE tenant_id = ? AND id = ? AND undone_at IS NULL');
        $done->execute([$updatedAt, flow_tenant_param(), $id]);
    }

    public function markDeliverCrash(string $idem, string $nowSql): void
    {
        $mark = $this->pdo->prepare('UPDATE quote_outbox SET status = ?, reason = ?, force_already_out = 0, override_reason = \'\', updated_at = ? WHERE tenant_id = ? AND idem_key = ?');
        $mark->execute(['sent', 'sent', $nowSql, flow_tenant_param(), $idem]);
    }

    public function markDeliverStep(string $status, string $reason, int $reminderId, int $stamp, string $nowSql, string $idem): void
    {
        $write = $this->pdo->prepare(
            'UPDATE quote_outbox SET status = ?, reason = ?, next_attempt_at = 0, reminder_id = ?, quote_sent_at = ?, force_already_out = 0, override_reason = \'\', updated_at = ? WHERE tenant_id = ? AND idem_key = ?'
        );
        $write->execute([$status, $reason, $reminderId, $stamp, $nowSql, flow_tenant_param(), $idem]);
    }

    /** @return list<array<string, mixed>> */
    public function selectFinishOpen(string $cut, int $limit): array
    {
        $limit = max(1, min(20, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT idem_key, thread_id, product FROM quote_outbox WHERE tenant_id = ? AND status IN ('sent', 'reminder_created') AND updated_at <= ? ORDER BY queued_at ASC LIMIT " . $limit
        );
        $stmt->execute([flow_tenant_param(), $cut]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectWatchdogLate(int $cut): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT thread_id, product, status, queued_at FROM quote_outbox
             WHERE tenant_id = ? AND status NOT IN ('done', 'skipped') AND queued_at > 0 AND queued_at <= ?
             ORDER BY queued_at ASC LIMIT 40"
        );
        $stmt->execute([flow_tenant_param(), $cut]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectWatchdogOpen(): array
    {
        $open = flow_tenant_query($this->pdo, "SELECT thread_id, product, status FROM quote_outbox WHERE tenant_id = ? AND status IN ('sent', 'reminder_created') LIMIT 40");
        $rows = $open ? $open->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function selectLatestSent(string $threadId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT product, updated_at FROM quote_outbox WHERE tenant_id = ? AND thread_id = ? AND status = 'sent' ORDER BY updated_at DESC LIMIT 1"
        );
        $stmt->execute([flow_tenant_param(), $threadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function selectOfferMapRows(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT thread_id, product, status, queued_at FROM quote_outbox WHERE tenant_id = ?');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    public function selectSenderMailbox(string $idem): string
    {
        $stmt = $this->pdo->prepare('SELECT sender_mailbox FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return (string) $stmt->fetchColumn();
    }

    public function selectSenderMailboxForThread(string $tid): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT sender_mailbox FROM quote_outbox WHERE tenant_id = ? AND thread_id = ? AND sender_mailbox != '' ORDER BY quote_sent_at DESC LIMIT 1"
        );
        $stmt->execute([flow_tenant_param(), $tid]);

        return (string) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function selectCommitRow(string $idem): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status, reason, quote_sent_at, sender_mailbox FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function writeCommitSent(string $idem, string $status, string $reason, int $sentAt, string $mailbox, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE quote_outbox
             SET status = ?, reason = ?, next_attempt_at = 0, quote_sent_at = ?, sender_mailbox = ?, updated_at = ?
             WHERE tenant_id = ? AND idem_key = ?'
        );
        $stmt->execute([$status, $reason, $sentAt, $mailbox, $updatedAt, flow_tenant_param(), $idem]);
    }

    /** @return array<string, mixed>|null */
    public function selectLandedRow(string $idem): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status, quote_sent_at, sender_mailbox FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Rader för en tråd. Saknas operator_send läses raden utan den kolumnen.
     *
     * @return list<array<string, mixed>>
     */
    public function selectThreadQueueRows(string $tid): array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT idem_key, thread_id, product, status, reason, attempts, next_attempt_at, manual_send, operator_send
                 FROM quote_outbox WHERE tenant_id = ? AND thread_id = ?'
            );
            $stmt->execute([flow_tenant_param(), $tid]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT idem_key, thread_id, product, status, reason, attempts, next_attempt_at, manual_send
                     FROM quote_outbox WHERE tenant_id = ? AND thread_id = ?'
                );
                $stmt->execute([flow_tenant_param(), $tid]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                return [];
            }
        }
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public function idemExists(string $idem): bool
    {
        $stmt = $this->pdo->prepare('SELECT idem_key FROM quote_outbox WHERE tenant_id = ? AND idem_key = ?');
        $stmt->execute([flow_tenant_param(), $idem]);

        return is_array($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function insertKlassningPending(string $idem, string $tid, string $product, int $queuedAt, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO quote_outbox (tenant_id, idem_key, thread_id, product, status, attempts, next_attempt_at, reason, queued_at, updated_at, manual_send, operator_send)
             VALUES (" . flow_tenant_sql_id() . ", ?, ?, ?, 'pending', 0, 0, 'klassning', ?, ?, 0, 0)"
        );
        $stmt->execute([$idem, $tid, $product, $queuedAt, $updatedAt]);
    }

    public function reopenSkippedKlassning(string $idem, string $product, int $queuedAt, string $updatedAt, string $target): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE quote_outbox
             SET idem_key = ?, product = ?, status = 'pending', attempts = 0, next_attempt_at = 0,
                 reason = 'klassning', manual_send = 0, operator_send = 0, queued_at = ?, updated_at = ?
             WHERE tenant_id = ? AND idem_key = ? AND status = 'skipped'"
        );
        $stmt->execute([$idem, $product, $queuedAt, $updatedAt, flow_tenant_param(), $target]);

        return $stmt->rowCount();
    }

    public function deleteKlassning(string $idem, string $tid): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM quote_outbox WHERE tenant_id = ? AND idem_key = ? AND thread_id = ? AND reason = ?');
        $stmt->execute([flow_tenant_param(), $idem, $tid, 'klassning']);
    }

    public function restoreOutboxRow(
        string $idem,
        string $product,
        string $status,
        string $reason,
        int $attempts,
        int $nextAt,
        int $manual,
        int $operator,
        string $updatedAt,
        string $tid,
        string $alsoIdem
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE quote_outbox
             SET idem_key = ?, product = ?, status = ?, reason = ?, attempts = ?, next_attempt_at = ?,
                 manual_send = ?, operator_send = ?, updated_at = ?
             WHERE tenant_id = ? AND thread_id = ? AND idem_key IN (?, ?)'
        );
        $stmt->execute([
            $idem,
            $product,
            $status,
            $reason,
            $attempts,
            $nextAt,
            $manual,
            $operator,
            $updatedAt,
            flow_tenant_param(),
            $tid,
            $idem,
            $alsoIdem,
        ]);
    }

    /**
     * Offertkön för trådar (tråd-id:n från ThreadRepository::threadIdsByContact): antal per tråd. Tenant-filter.
     *
     * @param list<string> $threadIds
     * @return array<string,int> tråd-id => antal
     */
    public function offertkoCountsByThread(array $threadIds): array
    {
        $out = [];
        foreach (array_chunk($threadIds, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT thread_id, COUNT(*) AS n FROM quote_outbox WHERE tenant_id = ? AND thread_id IN (' . $in . ') GROUP BY thread_id';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['thread_id']] = (int) $r['n'];
            }
        }

        return $out;
    }

    /**
     * Offertkön för trådar: hela antalet och högst $cap rader, nyast först. Null om frågan kastar.
     *
     * @param list<string> $threadIds
     * @return array{total:int,rows:list<array<string,mixed>>}|null
     */
    public function offertkoRowsByThreads(array $threadIds, int $cap): ?array
    {
        $total = 0;
        $rows = [];
        try {
            foreach (array_chunk($threadIds, 500) as $chunk) {
                $from = ' FROM quote_outbox WHERE tenant_id = ? AND thread_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
                $args = array_merge([flow_tenant_param()], $chunk);
                $sql = 'SELECT COUNT(*)' . $from;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($args);
                $total += (int) $stmt->fetchColumn();
                $sql = 'SELECT idem_key, thread_id, product, status, updated_at' . $from
                    . ' ORDER BY updated_at DESC, idem_key DESC LIMIT ' . (int) $cap;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($args);
                array_push($rows, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
            }
        } catch (Throwable) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => [(string) $b['updated_at'], (string) $b['idem_key']] <=> [(string) $a['updated_at'], (string) $a['idem_key']]);

        return ['total' => $total, 'rows' => array_slice($rows, 0, $cap)];
    }
    /**
     * Offerter i offertkön som en affär pekar på (deal_links.ref_id = quote_outbox.idem_key). Tenant först och bundna nycklar.
     * Kontaktkontrollen görs av anroparen via trådens kontakt ($threadIds), här returneras thread_id för det. Läsning, fel ger tomt.
     *
     * @param list<string> $idemKeys
     * @return list<array<string,mixed>> idem_key, thread_id, product, status, updated_at
     */
    public function rowsForDealLinks(array $idemKeys): array
    {
        $idemKeys = array_values(array_unique(array_filter(array_map('strval', $idemKeys), static fn (string $v): bool => $v !== '')));
        if ($idemKeys === []) {
            return [];
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT idem_key, thread_id, product, status, updated_at FROM quote_outbox WHERE tenant_id = ? AND idem_key IN ('
                . implode(',', array_fill(0, count($idemKeys), '?')) . ')'
            );
            $stmt->execute(array_merge([flow_tenant_param()], $idemKeys));

            return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

}

function flow_quote_repo(PDO $pdo): QuoteRepository
{
    return QuoteRepository::on($pdo);
}
