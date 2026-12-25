<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * SQL för inkorgens sidotabeller.
 * Trådar, meddelanden och listan ligger i ThreadRepository och MessageRepository.
 * Sidodokumenten ligger i SideRepository. Den här klassen är resten:
 * inlärningskö, omsändning, ombokning, stängningsförsök, felklassning,
 * överstyrning, klassningslogg, räknarcache, vyer och Graph-kön.
 * SQLite och MySQL. Skapar inte riktiga utskick.
 */
final class InboxRestRepository
{
    public static function createNoEmail(PDO $pdo, bool $mysql): void
    {
        if ($mysql) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inbox_no_email_sms (
                thread_id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_no_email_sms']);

            return;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_no_email_sms (
            thread_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL
        )'
        );
        flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_no_email_sms']);
    }

    public static function noEmailSeen(PDO $pdo, string $tid): bool
    {
        $stmt = self::statement($pdo, 'SELECT 1 FROM inbox_no_email_sms WHERE tenant_id = ? AND thread_id = ?');
        $stmt->execute([flow_tenant_param(), $tid]);

        return (bool) $stmt->fetchColumn();
    }

    public static function noEmailReserve(PDO $pdo, string $tid, string $at): void
    {
        self::statement($pdo, 'INSERT INTO inbox_no_email_sms (tenant_id, thread_id, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?)')->execute([$tid, $at]);
    }

    public static function noEmailRelease(PDO $pdo, string $tid): void
    {
        self::statement($pdo, 'DELETE FROM inbox_no_email_sms WHERE tenant_id = ? AND thread_id = ?')->execute([flow_tenant_param(), $tid]);
    }

    public static function createRebookPending(PDO $pdo, bool $mysql): void
    {
        if ($mysql) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inbox_rebook_pending (
                msg_id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(191) NOT NULL DEFAULT \'\',
                action VARCHAR(32) NOT NULL DEFAULT \'\',
                why VARCHAR(240) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (msg_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_rebook_pending']);

            return;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_rebook_pending (
            msg_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            action TEXT NOT NULL DEFAULT \'\',
            why TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
        );
        flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_rebook_pending']);
    }

    /** @return list<array<string, mixed>> */
    public static function rebookRows(PDO $pdo): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT msg_id, thread_id, action, why, created_at FROM inbox_rebook_pending WHERE tenant_id = ? ORDER BY created_at ASC');
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Inkorgens ombokningskö gick inte att läsa.');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param array<string, array<string, mixed>> $rows Speglar _t-raderna till gamla inkorg_views (best-effort, anroparen fångar fel). */
    public static function viewsMirrorOld(PDO $pdo, array $rows): void
    {
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $insert = 'INSERT INTO inkorg_views (tenant_id, view_id, name, position, payload, filter, priority) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)';
        $upsert = $mysql
            ? $insert . ' ON DUPLICATE KEY UPDATE name = VALUES(name), position = VALUES(position), payload = VALUES(payload), filter = VALUES(filter), priority = VALUES(priority)'
            : $insert . ' ON CONFLICT(view_id) DO UPDATE SET name = excluded.name, position = excluded.position, payload = excluded.payload, filter = excluded.filter, priority = excluded.priority';
        foreach ($rows as $key => $row) {
            try {
                flow_tenant_upsert($pdo, 'inkorg_views', ['view_id' => (string) $key], $insert, $upsert, [
                    (string) $key, (string) ($row['name'] ?? ''), (int) ($row['position'] ?? 0), (string) ($row['payload'] ?? ''), (string) ($row['filter'] ?? ''), (int) ($row['priority'] ?? 0),
                ]);
            } catch (PDOException) {
                // annan kunds nyckel i gamla tabellen: nekas tyst, _t har raden
            }
        }
        $old = flow_tenant_query($pdo, 'SELECT view_id FROM inkorg_views WHERE tenant_id = ?')->fetchAll(PDO::FETCH_COLUMN);
        $del = $pdo->prepare('DELETE FROM inkorg_views WHERE tenant_id = ? AND view_id = ?');
        foreach ($old as $id) {
            if (!isset($rows[(string) $id])) {
                $del->execute([flow_tenant_param(), (string) $id]);
            }
        }
    }

    /** @param list<mixed> $values */
    public static function rebookUpsert(PDO $pdo, bool $mysql, array $values): void
    {
        $insert = 'INSERT INTO inbox_rebook_pending (tenant_id, msg_id, thread_id, action, why, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE thread_id = VALUES(thread_id), action = VALUES(action), why = VALUES(why)';
        } else {
            $sql = $insert . ' ON CONFLICT(msg_id) DO UPDATE SET thread_id = excluded.thread_id, action = excluded.action, why = excluded.why';
        }
        $values = array_values($values);
        // Fas 4: msg_id är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($pdo, 'inbox_rebook_pending', ['msg_id' => (string) ($values[0] ?? '')], $insert, $sql, $values);
    }

    public static function rebookTrim(PDO $pdo, int $keep): void
    {
        $ids = flow_tenant_query($pdo, 'SELECT msg_id FROM inbox_rebook_pending WHERE tenant_id = ? ORDER BY created_at ASC')->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) <= $keep) {
            return;
        }
        $drop = self::statement($pdo, 'DELETE FROM inbox_rebook_pending WHERE tenant_id = ? AND msg_id = ?');
        foreach (array_slice($ids, 0, count($ids) - $keep) as $old) {
            $drop->execute([flow_tenant_param(), (string) $old]);
        }
    }

    public static function rebookDelete(PDO $pdo, string $msgId): void
    {
        self::statement($pdo, 'DELETE FROM inbox_rebook_pending WHERE tenant_id = ? AND msg_id = ?')->execute([flow_tenant_param(), $msgId]);
    }

    public static function createResend(PDO $pdo): void
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inkorg_resend_jobs (
                id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                message_id VARCHAR(191) NOT NULL,
                status VARCHAR(16) NOT NULL,
                created_at VARCHAR(40) NOT NULL,
                started_at VARCHAR(40) NOT NULL,
                finished_at VARCHAR(40) NOT NULL,
                sent TINYINT NOT NULL DEFAULT 0,
                action VARCHAR(32) NOT NULL,
                sender VARCHAR(191) NOT NULL,
                template VARCHAR(64) NOT NULL,
                recipient VARCHAR(8) NOT NULL,
                profile MEDIUMTEXT NOT NULL,
                chain MEDIUMTEXT NOT NULL,
                error TEXT NULL,
                dry TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY inkorg_resend_jobs_status (status),
                KEY inkorg_resend_jobs_thread (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inkorg_assignee_undo (
                batch VARCHAR(32) NOT NULL,
                tenant_id INT NOT NULL,
                thread_id VARCHAR(191) NOT NULL,
                thread_assignee VARCHAR(64) NOT NULL,
                reminder_id INT NOT NULL,
                reminder_assignee VARCHAR(191) NOT NULL,
                reminder_person VARCHAR(64) NOT NULL,
                created_at VARCHAR(40) NOT NULL,
                PRIMARY KEY (batch)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } else {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS inkorg_resend_jobs (
                id TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                thread_id TEXT NOT NULL,
                message_id TEXT NOT NULL,
                status TEXT NOT NULL,
                created_at TEXT NOT NULL,
                started_at TEXT NOT NULL,
                finished_at TEXT NOT NULL,
                sent INTEGER NOT NULL DEFAULT 0,
                action TEXT NOT NULL,
                sender TEXT NOT NULL,
                template TEXT NOT NULL,
                recipient TEXT NOT NULL,
                profile TEXT NOT NULL,
                chain TEXT NOT NULL,
                error TEXT NOT NULL DEFAULT '',
                dry INTEGER NOT NULL DEFAULT 0
            )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS inkorg_resend_jobs_status ON inkorg_resend_jobs (status)');
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inkorg_assignee_undo (
                batch TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                thread_id TEXT NOT NULL,
                thread_assignee TEXT NOT NULL,
                reminder_id INTEGER NOT NULL,
                reminder_assignee TEXT NOT NULL,
                reminder_person TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
            );
        }
        if (function_exists('flow_ensure_table_columns')) {
            $driver = $mysql ? 'mysql' : 'sqlite';
            flow_ensure_table_columns($pdo, 'inkorg_resend_jobs', [
                'error' => $mysql ? 'TEXT NULL' : 'TEXT NOT NULL DEFAULT \'\'',
                'dry' => $mysql ? 'TINYINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
            ], $driver);
        }
        flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inkorg_resend_jobs', 'inkorg_assignee_undo']);
    }

    public static function resendInflight(PDO $pdo, string $tid): string
    {
        $stmt = self::statement($pdo, "SELECT id FROM inkorg_resend_jobs WHERE tenant_id = ? AND thread_id = ? AND status IN ('queued', 'running') ORDER BY created_at ASC LIMIT 1");
        $stmt->execute([flow_tenant_param(), $tid]);
        $id = $stmt->fetchColumn();

        return is_string($id) ? $id : '';
    }

    /** @param list<mixed> $values */
    public static function resendInsert(PDO $pdo, array $values): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inkorg_resend_jobs
            (tenant_id, id, thread_id, message_id, status, created_at, started_at, finished_at, sent, action, sender, template, recipient, profile, chain, error, dry)
         VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute($values);
    }

    public static function resendNextQueued(PDO $pdo): string
    {
        return (string) flow_tenant_query($pdo, "SELECT id FROM inkorg_resend_jobs WHERE tenant_id = ? AND status = 'queued' ORDER BY created_at ASC LIMIT 1")->fetchColumn();
    }

    /**
     * `running` som inte blivit klar före $cut (ISO-tid som started_at) blir `failed`, aldrig `queued`:
     * mejlet kan ha lämnat servern, och ett nytt försök vore ett dubbelt utskick. Antal rader.
     */
    public static function resendFailStale(PDO $pdo, string $cut, string $finishedAt, string $error): int
    {
        $upd = self::statement($pdo, "UPDATE inkorg_resend_jobs SET status = 'failed', finished_at = ?, error = ? WHERE tenant_id = ? AND status = 'running' AND COALESCE(NULLIF(started_at, ''), created_at) < ?");
        $upd->execute([$finishedAt, $error, flow_tenant_param(), $cut]);

        return $upd->rowCount();
    }

    public static function resendClaim(PDO $pdo, string $startedAt, string $jobId): int
    {
        $claim = self::statement($pdo, "UPDATE inkorg_resend_jobs SET status = 'running', started_at = ? WHERE tenant_id = ? AND id = ? AND status = 'queued'");
        $claim->execute([$startedAt, flow_tenant_param(), $jobId]);

        return $claim->rowCount();
    }

    /** @param list<mixed> $values */
    public static function resendFinish(PDO $pdo, array $values): void
    {
        self::statement(
            $pdo,
            'UPDATE inkorg_resend_jobs SET status = ?, action = ?, sent = ?, finished_at = ?, profile = ?, error = ? WHERE id = ? AND tenant_id = ?'
        )->execute(array_merge(array_values($values), [flow_tenant_param()]));
    }

    /** @return array<string, mixed>|null */
    public static function resendById(PDO $pdo, string $jobId): ?array
    {
        $stmt = self::statement($pdo, 'SELECT * FROM inkorg_resend_jobs WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public static function resendLatestByThread(PDO $pdo, string $tid): ?array
    {
        $stmt = self::statement($pdo, 'SELECT * FROM inkorg_resend_jobs WHERE tenant_id = ? AND thread_id = ? ORDER BY created_at DESC LIMIT 1');
        $stmt->execute([flow_tenant_param(), $tid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public static function assigneeUndo(PDO $pdo, string $batch): ?array
    {
        $stmt = self::statement($pdo, 'SELECT * FROM inkorg_assignee_undo WHERE tenant_id = ? AND batch = ?');
        $stmt->execute([flow_tenant_param(), $batch]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<mixed> $values */
    public static function assigneeUndoInsert(PDO $pdo, array $values): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inkorg_assignee_undo
            (tenant_id, batch, thread_id, thread_assignee, reminder_id, reminder_assignee, reminder_person, created_at)
         VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?)'
        )->execute($values);
    }

    /** @return array<int, mixed> */
    public static function assigneeBatches(PDO $pdo): array
    {
        $ids = flow_tenant_query($pdo, 'SELECT batch FROM inkorg_assignee_undo WHERE tenant_id = ? ORDER BY created_at DESC')->fetchAll(PDO::FETCH_COLUMN);

        return is_array($ids) ? $ids : [];
    }

    /** @param list<mixed> $drop */
    public static function assigneeForget(PDO $pdo, array $drop): void
    {
        if ($drop === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($drop), '?'));
        self::statement($pdo, 'DELETE FROM inkorg_assignee_undo WHERE tenant_id = ? AND batch IN (' . $marks . ')')->execute(array_merge([flow_tenant_param()], array_values($drop)));
    }

    public static function createLearnQueue(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inkorg_learn_queue (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                qid VARCHAR(64) NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (id),
                KEY inkorg_learn_queue_qid (qid)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            flow_ensure_tenant_indexes($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite', ['inkorg_learn_queue']);

            return;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inkorg_learn_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                qid TEXT NOT NULL,
                payload TEXT NOT NULL
            )'
        );
        flow_ensure_tenant_indexes($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite', ['inkorg_learn_queue']);
    }

    public static function learnInsert(PDO $pdo, string $id, string $line): void
    {
        self::statement($pdo, 'INSERT INTO inkorg_learn_queue (tenant_id, qid, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?)')->execute([$id, $line]);
    }

    public static function learnDeleteQid(PDO $pdo, string $id): void
    {
        self::statement($pdo, 'DELETE FROM inkorg_learn_queue WHERE tenant_id = ? AND qid = ?')->execute([flow_tenant_param(), $id]);
    }

    /** @return list<array<string, mixed>> */
    public static function learnRows(PDO $pdo, int $limit): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT id, payload FROM inkorg_learn_queue WHERE tenant_id = ? ORDER BY id ASC LIMIT ' . $limit);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /** @param list<int> $ids */
    public static function learnDeleteIds(PDO $pdo, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $ids = array_map('intval', $ids);
        flow_tenant_query($pdo, 'DELETE FROM inkorg_learn_queue WHERE tenant_id = ? AND id IN (' . implode(',', $ids) . ')');
    }

    public static function learnCount(PDO $pdo): int
    {
        return (int) flow_tenant_query($pdo, 'SELECT COUNT(*) FROM inkorg_learn_queue WHERE tenant_id = ?')->fetchColumn();
    }

    public static function tableVisible(PDO $pdo, string $table): bool
    {
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
                $stmt->execute([$table]);

                return (bool) $stmt->fetchColumn();
            }
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$table]);

            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function sentThreadKinds(PDO $pdo): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT thread_id, kind FROM inbox_sent WHERE tenant_id = ?');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public static function manualSentExists(PDO $pdo, string $tid, string $kind, string $outcome): bool
    {
        $stmt = self::statement($pdo, 'SELECT id FROM inbox_sent WHERE tenant_id = ? AND thread_id = ? AND kind = ? AND outcome = ? LIMIT 1');
        $stmt->execute([flow_tenant_param(), $tid, $kind, $outcome]);

        return $stmt->fetchColumn() !== false;
    }

    public static function insertManualSent(PDO $pdo, string $at, string $tid, string $actor, string $kind): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inbox_sent (tenant_id, created_at, thread_id, via, actor, kind, outcome) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)'
        )->execute([$at, $tid, 'manual', $actor, $kind, 'sent']);
    }

    /** @return list<array<string, mixed>> */
    public static function sentRowsForThread(PDO $pdo, string $tid): array
    {
        $stmt = self::statement($pdo, 'SELECT created_at, kind, outcome FROM inbox_sent WHERE tenant_id = ? AND thread_id = ? ORDER BY id ASC');
        $stmt->execute([flow_tenant_param(), $tid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public static function insertServiceSkip(PDO $pdo, string $at, string $threadId, string $label, string $reason, string $path): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inbox_service_skip (tenant_id, created_at, thread_id, label, reason, path) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        )->execute([$at, $threadId, $label, $reason, $path]);
    }

    public static function createCloseRetry(PDO $pdo, bool $mysql): void
    {
        if ($mysql) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS inbox_close_retry (
                thread_id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                why VARCHAR(240) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_close_retry']);

            return;
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS inbox_close_retry (
            thread_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            why TEXT NOT NULL DEFAULT \'\',
            created_at TEXT NOT NULL
        )'
        );
        flow_ensure_tenant_indexes($pdo, $mysql ? 'mysql' : 'sqlite', ['inbox_close_retry']);
    }

    /** @return list<array<string, mixed>> */
    public static function closeRetryRows(PDO $pdo): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT thread_id, why, created_at FROM inbox_close_retry WHERE tenant_id = ? ORDER BY created_at ASC');
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Inkorgens stängningskö gick inte att läsa.');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $values */
    public static function closeRetryUpsert(PDO $pdo, bool $mysql, array $values): void
    {
        $insert = 'INSERT INTO inbox_close_retry (tenant_id, thread_id, why, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE why = VALUES(why)';
        } else {
            $sql = $insert . ' ON CONFLICT(thread_id) DO UPDATE SET why = excluded.why';
        }
        $values = array_values($values);
        // Fas 4: thread_id är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($pdo, 'inbox_close_retry', ['thread_id' => (string) ($values[0] ?? '')], $insert, $sql, $values);
    }

    public static function closeRetryTrim(PDO $pdo, int $keep): void
    {
        $ids = flow_tenant_query($pdo, 'SELECT thread_id FROM inbox_close_retry WHERE tenant_id = ? ORDER BY created_at ASC')->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) <= $keep) {
            return;
        }
        $drop = self::statement($pdo, 'DELETE FROM inbox_close_retry WHERE tenant_id = ? AND thread_id = ?');
        foreach (array_slice($ids, 0, count($ids) - $keep) as $old) {
            $drop->execute([flow_tenant_param(), (string) $old]);
        }
    }

    public static function closeRetryDelete(PDO $pdo, string $tid): void
    {
        self::statement($pdo, 'DELETE FROM inbox_close_retry WHERE tenant_id = ? AND thread_id = ?')->execute([flow_tenant_param(), $tid]);
    }

    /** @param list<mixed> $values */
    public static function insertMisclass(PDO $pdo, array $values): void
    {
        self::statement($pdo, 'INSERT INTO inbox_misclass (tenant_id, created_at, thread_id, label, path) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)')->execute($values);
    }

    /** @return list<array<string, mixed>> */
    public static function misclassRows(PDO $pdo, int $limit): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT created_at, thread_id, label, path FROM inbox_misclass WHERE tenant_id = ? ORDER BY id DESC LIMIT ' . $limit);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $values */
    public static function insertReclassifyAudit(PDO $pdo, array $values): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inbox_reclassify_audit (tenant_id, created_at, thread_id, message_id, old_type, new_type, offer, dry) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?)'
        )->execute($values);
    }

    /** @return list<array<string, mixed>> */
    public static function threadOverrideRows(PDO $pdo, bool $mysql): array
    {
        $by = $mysql ? '`by`' : '"by"';
        $stmt = flow_tenant_query($pdo, 'SELECT thread_id, offer, primary_product, assignee, type, reason, manual, updated_at, ' . $by . ' AS actor FROM inbox_thread_override WHERE tenant_id = ?');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Trådar med handsatt val (manual = 1) bland de givna. Bara läsning; saknas tabellen är svaret tomt.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public static function threadOverrideManualIds(PDO $pdo, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 400) as $chunk) {
            $stmt = $pdo->prepare('SELECT thread_id FROM inbox_thread_override WHERE tenant_id = ? AND manual = 1 AND thread_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute(array_merge([flow_tenant_param()], array_map(static fn ($id): string => mb_substr((string) $id, 0, 64), $chunk)));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $tid) {
                $out[] = (string) $tid;
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function threadOverrideOne(PDO $pdo, bool $mysql, string $tid): ?array
    {
        $by = $mysql ? '`by`' : '"by"';
        $stmt = self::statement(
            $pdo,
            'SELECT thread_id, offer, primary_product, assignee, type, reason, manual, updated_at, ' . $by . ' AS actor FROM inbox_thread_override WHERE tenant_id = ? AND thread_id = ?'
        );
        $stmt->execute([flow_tenant_param(), $tid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<mixed> $values */
    public static function threadOverrideSave(PDO $pdo, bool $mysql, array $values): void
    {
        $by = $mysql ? '`by`' : '"by"';
        $insert = 'INSERT INTO inbox_thread_override (tenant_id, thread_id, offer, primary_product, assignee, type, reason, manual, updated_at, ' . $by . ') VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, 1, ?, ?)';
        $sql = $insert;
        if ($mysql) {
            $sql .= ' ON DUPLICATE KEY UPDATE offer = VALUES(offer), primary_product = VALUES(primary_product), assignee = VALUES(assignee), type = VALUES(type), reason = VALUES(reason), manual = 1, updated_at = VALUES(updated_at), `by` = VALUES(`by`)';
        } else {
            $sql .= ' ON CONFLICT(thread_id) DO UPDATE SET offer = excluded.offer, primary_product = excluded.primary_product, assignee = excluded.assignee, type = excluded.type, reason = excluded.reason, manual = 1, updated_at = excluded.updated_at, "by" = excluded."by"';
        }
        $values = array_values($values);
        // Fas 4: thread_id är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($pdo, 'inbox_thread_override', ['thread_id' => (string) ($values[0] ?? '')], $insert, $sql, $values);
    }

    /** @param list<mixed> $values */
    public static function klassningInsert(PDO $pdo, array $values): void
    {
        self::statement(
            $pdo,
            'INSERT INTO inbox_klassning_log (tenant_id, created_at, batch, thread_id, message_id, old_status, new_status, old_type, new_type, old_intent, new_intent, old_offer, new_offer, old_hook, new_hook, old_view, new_view, reminder_id, dry, undone) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
        )->execute($values);
    }

    public static function klassningSetReminder(PDO $pdo, int $reminderId, string $batch, string $tid): void
    {
        self::statement(
            $pdo,
            'UPDATE inbox_klassning_log SET reminder_id = ? WHERE tenant_id = ? AND batch = ? AND thread_id = ? AND dry = 0 AND undone = 0'
        )->execute([$reminderId, flow_tenant_param(), $batch, $tid]);
    }

    public static function klassningLatestBatch(PDO $pdo): mixed
    {
        return flow_tenant_query($pdo, 'SELECT batch FROM inbox_klassning_log WHERE tenant_id = ? AND dry = 0 AND undone = 0 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public static function klassningOpenRows(PDO $pdo, string $batch): array
    {
        $stmt = self::statement($pdo, 'SELECT * FROM inbox_klassning_log WHERE tenant_id = ? AND batch = ? AND dry = 0 AND undone = 0 ORDER BY id ASC');
        $stmt->execute([flow_tenant_param(), $batch]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public static function klassningMarkUndone(PDO $pdo, string $batch): void
    {
        self::statement($pdo, 'UPDATE inbox_klassning_log SET undone = 1 WHERE tenant_id = ? AND batch = ? AND dry = 0 AND undone = 0')->execute([flow_tenant_param(), $batch]);
    }

    public static function countCachePayload(PDO $pdo, string $key): mixed
    {
        $stmt = self::statement($pdo, 'SELECT payload FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key = ?');
        $stmt->execute([flow_tenant_param(), $key]);

        return $stmt->fetchColumn();
    }

    public static function revCacheKey(string $which): string
    {
        return $which . ':' . (string) flow_tenant_param();
    }

    public static function countCacheForgetRuntime(PDO $pdo): void
    {
        self::countCacheDeleteExcept($pdo, [
            flow_tenant_settings_key('__stamp'),
            flow_tenant_settings_key('__sources'),
            self::revCacheKey('__listrev'),
            self::revCacheKey('__hsrev'),
        ]);
    }

    public static function countCacheClear(PDO $pdo): void
    {
        self::countCacheDeleteExcept($pdo, [
            self::revCacheKey('__listrev'),
            self::revCacheKey('__hsrev'),
        ]);
    }

    /**
     * Tar bort allt utom $keep. SELECT låser inte. En DELETE per nyckel: en IN-lista
     * blir tabellscan på en liten cache och låser då även rev-raden.
     *
     * @param list<string> $keep
     */
    public static function countCacheDeleteExcept(PDO $pdo, array $keep): void
    {
        $keepSet = [];
        foreach ($keep as $key) {
            if (is_string($key) && $key !== '') {
                $keepSet[$key] = true;
            }
        }
        if ($keepSet === []) {
            return;
        }
        $tenant = flow_tenant_param();
        $select = self::statement($pdo, 'SELECT cache_key FROM inkorg_count_cache WHERE tenant_id = ? LIMIT 500');
        $delete = self::statement($pdo, 'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key = ?');
        for ($pass = 0; $pass < 40; $pass++) {
            $select->execute([$tenant]);
            $keys = [];
            foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $key) {
                if (is_string($key) && $key !== '' && !isset($keepSet[$key])) {
                    $keys[] = $key;
                }
            }
            if ($keys === []) {
                return;
            }
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $delete->execute([$tenant, $key]);
            }
        }
    }

    public static function countCacheDeleteKey(PDO $pdo, string $key): void
    {
        self::statement($pdo, 'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key = ?')
            ->execute([flow_tenant_param(), $key]);
    }

    /** @return array<string, mixed>|null */
    public static function countCacheRow(PDO $pdo, string $key): ?array
    {
        $stmt = self::statement($pdo, 'SELECT stored_at, payload FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key = ?');
        $stmt->execute([flow_tenant_param(), $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) && ($reserve = self::countCacheReserveKey($key)) !== null) {
            $stmt->execute([flow_tenant_param(), $reserve]); // KOM-176: egen post under reservnyckel
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        return is_array($row) ? $row : null;
    }

    /**
     * KOM-176: reservnyckel för en resultatpost (bara ixr:) när huvudnyckeln ägs av en annan tenant.
     * Suffixet :o<tenant> bevaras vid kapning till 191 tecken.
     */
    public static function countCacheReserveKey(string $key): ?string
    {
        if (!str_starts_with($key, 'ixr:')) {
            return null;
        }
        $suffix = ':o' . flow_tenant_param();

        return substr($key, 0, 191 - strlen($suffix)) . $suffix;
    }

    /** LIKE-par för ixr-rader med rev-suffix: huvudnyckel och reservnyckel (:o<tenant>). */
    private static function ixrSuffixWhere(string $suffix): array
    {
        $esc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $suffix);

        return [
            '(cache_key LIKE ? ESCAPE ? OR cache_key LIKE ? ESCAPE ?)',
            ['ixr:%' . $esc, '\\', 'ixr:%' . $esc . ':o' . flow_tenant_param(), '\\'],
        ];
    }

    public static function importCachePayload(PDO $pdo, string $key): mixed
    {
        $stmt = self::statement($pdo, 'SELECT payload FROM inkorg_import_cache WHERE tenant_id = ? AND cache_key = ?');
        $stmt->execute([flow_tenant_param(), flow_tenant_scoped_key($key)]); // PK cache_key är global: kund > 1 får suffix

        return $stmt->fetchColumn();
    }

    public static function importCacheUpsert(PDO $pdo, bool $mysql, string $key, string $json): void
    {
        $key = flow_tenant_scoped_key($key);
        $insert = 'INSERT INTO inkorg_import_cache (tenant_id, cache_key, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload)';
        } else {
            $sql = $insert . ' ON CONFLICT(cache_key) DO UPDATE SET payload = excluded.payload';
        }
        // Fas 4: cache_key är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($pdo, 'inkorg_import_cache', ['cache_key' => $key], $insert, $sql, [$key, $json]);
    }

    public static function countCacheDeleteLike(PDO $pdo, string $like): void
    {
        self::statement($pdo, 'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key LIKE ?')->execute([flow_tenant_param(), $like]);
    }

    public static function countCacheUpsert(PDO $pdo, bool $mysql, string $key, int $storedAt, string $payload): void
    {
        $insert = 'INSERT INTO inkorg_count_cache (tenant_id, cache_key, stored_at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE stored_at = VALUES(stored_at), payload = VALUES(payload)';
        } else {
            $sql = $insert . ' ON CONFLICT(cache_key) DO UPDATE SET stored_at = excluded.stored_at, payload = excluded.payload';
        }
        // Fas 4: cache_key är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        try {
            flow_tenant_upsert($pdo, 'inkorg_count_cache', ['cache_key' => $key], $insert, $sql, [$key, $storedAt, $payload]);
        } catch (PDOException $e) {
            $reserve = self::countCacheReserveKey($key);
            if ($reserve === null || !flow_pdo_is_duplicate($e)) {
                throw $e;
            }
            // KOM-176: huvudnyckeln ägs av en annan tenant (rörs aldrig). Spara under egen reservnyckel.
            flow_tenant_upsert($pdo, 'inkorg_count_cache', ['cache_key' => $reserve], $insert, $sql, [$reserve, $storedAt, $payload]);
        }
    }

    /**
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    public static function countCacheRows(PDO $pdo, array $keys): array
    {
        $keys = array_values(array_filter($keys, static fn (mixed $key): bool => is_string($key) && $key !== ''));
        if ($keys === []) {
            return [];
        }
        $keys = array_slice($keys, 0, 500);
        $lookup = $keys;
        $back = [];
        foreach ($keys as $key) {
            $reserve = self::countCacheReserveKey($key);
            if ($reserve !== null) {
                $lookup[] = $reserve;
                $back[$reserve] = $key;
            }
        }
        $stmt = self::statement(
            $pdo,
            'SELECT cache_key, stored_at, payload FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key IN ('
            . implode(',', array_fill(0, count($lookup), '?'))
            . ') LIMIT ' . count($lookup)
        );
        $stmt->execute(array_merge([flow_tenant_param()], $lookup));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        $reserveRows = [];
        foreach ($rows as $row) {
            $k = (string) ($row['cache_key'] ?? '');
            if (isset($back[$k])) {
                $row['cache_key'] = $back[$k];
                $reserveRows[$back[$k]] = $row;
            } else {
                $out[$k] = $row;
            }
        }

        return array_values($out + $reserveRows); // huvudnyckeln går före reservnyckeln
    }

    /**
     * Äldsta ixr-raden för aktuell rev (suffixet är :listrev:hsrev). null när ingen rad finns.
     * $suffix är inte indata: det byggs av rev-paret. % och _ escapas ändå.
     */
    public static function countCacheOldestIxr(PDO $pdo, string $suffix): ?int
    {
        if ($suffix === '' || $suffix[0] !== ':') {
            return null;
        }
        [$where, $wp] = self::ixrSuffixWhere($suffix);
        $stmt = self::statement(
            $pdo,
            'SELECT MIN(stored_at) AS oldest FROM inkorg_count_cache WHERE tenant_id = ? AND ' . $where
        );
        $stmt->execute(array_merge([flow_tenant_param()], $wp));
        $oldest = $stmt->fetchColumn();
        if ($oldest === false || $oldest === null || $oldest === '') {
            return null;
        }

        return (int) $oldest;
    }

    /** Tar bort ixr-rader för rev-suffixet som värmningen inte skrev om. */
    public static function countCacheDropOlderIxr(PDO $pdo, string $suffix, int $olderThan): void
    {
        if ($suffix === '' || $suffix[0] !== ':') {
            return;
        }
        [$where, $wp] = self::ixrSuffixWhere($suffix);
        self::statement(
            $pdo,
            'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND ' . $where . ' AND stored_at < ?'
        )->execute(array_merge([flow_tenant_param()], $wp, [$olderThan]));
    }

    /**
     * Sätter stored_at till $refreshFrom för giltiga ixr-rader (samma rev-suffix) som värmningen inte skrev om:
     * stored_at < $refreshFrom och stored_at > $refreshFrom - $ttl. Utgångna rader rörs inte (de tas av DropOlder).
     */
    public static function countCacheTouchOlderIxr(PDO $pdo, string $suffix, int $refreshFrom, int $ttl): void
    {
        if ($suffix === '' || $suffix[0] !== ':') {
            return;
        }
        [$where, $wp] = self::ixrSuffixWhere($suffix);
        self::statement(
            $pdo,
            'UPDATE inkorg_count_cache SET stored_at = ? WHERE tenant_id = ? AND ' . $where . ' AND stored_at < ? AND stored_at > ?'
        )->execute(array_merge([$refreshFrom, flow_tenant_param()], $wp, [$refreshFrom, $refreshFrom - $ttl]));
    }

    /** @return array{__listrev: string, __hsrev: string} */
    public static function countCacheRevs(PDO $pdo): array
    {
        $listKey = self::revCacheKey('__listrev');
        $hsKey = self::revCacheKey('__hsrev');
        $stmt = self::statement($pdo, 'SELECT cache_key, payload FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key IN (?, ?, ?) LIMIT 3');
        $ixrKey = flow_tenant_settings_key('__ixr');
        $stmt->execute([flow_tenant_param(), $listKey, $hsKey, $ixrKey]);
        $out = ['__listrev' => '0', '__hsrev' => '0'];
        $haveResult = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ($row['cache_key'] ?? '');
            if ($key === $ixrKey) {
                $haveResult = (string) ($row['payload'] ?? '') === '1';
                continue;
            }
            if ($key === $listKey) {
                $out['__listrev'] = (string) max(0, (int) ($row['payload'] ?? 0));
            } elseif ($key === $hsKey) {
                $out['__hsrev'] = (string) max(0, (int) ($row['payload'] ?? 0));
            }
        }
        $GLOBALS['_FLOW_IX_RESULT_SQL_ON'] = $haveResult;

        return $out;
    }

    public static function countCacheBump(PDO $pdo, string $key): void
    {
        if ($key !== '__listrev' && $key !== '__hsrev') {
            return;
        }
        $now = time();
        $insert = 'INSERT INTO inkorg_count_cache (tenant_id, cache_key, stored_at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $update = 'UPDATE inkorg_count_cache SET stored_at = ?, payload = CAST(payload AS UNSIGNED) + 1 WHERE tenant_id = ? AND cache_key = ?';
        } else {
            $update = 'UPDATE inkorg_count_cache SET stored_at = ?, payload = CAST(payload AS INTEGER) + 1 WHERE tenant_id = ? AND cache_key = ?';
        }
        $stored = self::revCacheKey($key);
        flow_tenant_upsert($pdo, 'inkorg_count_cache', ['cache_key' => $stored], $insert, $update, [$stored, $now, '1'], [$now, flow_tenant_param(), $stored]);
    }

    /** Högst 500 gamla ixr-rader per svep. Aktuell token behålls. */
    public static function countCacheDropOldResults(PDO $pdo, string $listrev, string $hsrev): void
    {
        $GLOBALS['_FLOW_IX_CACHE_DROP'] = (int) ($GLOBALS['_FLOW_IX_CACHE_DROP'] ?? 0) + 1;
        $tenant = (string) flow_tenant_param();
        $like = 'ixr:' . $tenant . ':%';
        $keep = 'ixr:' . $tenant . ':%:' . $listrev . ':' . $hsrev;
        $keepReserve = $keep . ':o' . $tenant; // KOM-176: reservnyckel för aktuell token behålls
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            self::statement($pdo, 'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key LIKE ? AND cache_key NOT LIKE ? AND cache_key NOT LIKE ? LIMIT 500')
                ->execute([flow_tenant_param(), $like, $keep, $keepReserve]);

            return;
        }
        self::statement(
            $pdo,
            'DELETE FROM inkorg_count_cache WHERE tenant_id = ? AND rowid IN (SELECT rowid FROM inkorg_count_cache WHERE tenant_id = ? AND cache_key LIKE ? AND cache_key NOT LIKE ? AND cache_key NOT LIKE ? LIMIT 500)'
        )->execute([flow_tenant_param(), flow_tenant_param(), $like, $keep, $keepReserve]);
    }

    /** @return list<string> */
    public static function viewsColumns(PDO $pdo): array
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM ' . flow_kt_name('inkorg_views', $pdo));
        } else {
            $stmt = $pdo->query('PRAGMA table_info(' . flow_kt_name('inkorg_views', $pdo) . ')');
        }
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $have = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = (string) ($row['Field'] ?? $row['name'] ?? '');
            if ($name !== '') {
                $have[] = $name;
            }
        }

        return $have;
    }

    /**
     * @param list<string> $columns
     * @return list<array<string, mixed>>
     */
    public static function viewsRows(PDO $pdo, array $columns): array
    {
        $stmt = flow_tenant_query($pdo, 'SELECT ' . implode(', ', $columns) . ' FROM ' . flow_kt_name('inkorg_views', $pdo) . ' WHERE tenant_id = ?');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public static function graphInsertStatement(PDO $pdo, bool $mysql): PDOStatement
    {
        $sql = $mysql
            ? 'INSERT IGNORE INTO graph_hook_queue (tenant_id, idem_key, company, message_id, queued_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO graph_hook_queue (tenant_id, idem_key, company, message_id, queued_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)';

        return self::statement($pdo, $sql);
    }

    public static function graphExistsStatement(PDO $pdo): PDOStatement
    {
        // Fas 4: parametrar [flow_tenant_param(), idem_key].
        return self::statement($pdo, 'SELECT 1 FROM graph_hook_queue WHERE tenant_id = ? AND idem_key = ?');
    }

    /** @return list<array<string, mixed>> */
    public static function graphDueRows(PDO $pdo, int $cap): array
    {
        $rows = flow_tenant_query(
            $pdo,
            'SELECT idem_key, company, message_id, attempts, queued_at FROM graph_hook_queue WHERE tenant_id = ? AND attempts < '
            . $cap
            . ' ORDER BY queued_at, idem_key'
        )->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public static function graphClaimStatement(PDO $pdo): PDOStatement
    {
        // Fas 4: parametrar [flow_tenant_param(), idem_key, attempts].
        return self::statement($pdo, 'UPDATE graph_hook_queue SET attempts = attempts + 1 WHERE tenant_id = ? AND idem_key = ? AND attempts = ?');
    }

    public static function graphDeleteStatement(PDO $pdo): PDOStatement
    {
        // Fas 4: parametrar [flow_tenant_param(), idem_key].
        return self::statement($pdo, 'DELETE FROM graph_hook_queue WHERE tenant_id = ? AND idem_key = ?');
    }

    private static function statement(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Inkorgens fråga gick inte att förbereda.');
        }

        return $stmt;
    }
}

function flow_inbox_count_cache_forget_runtime(PDO $pdo): void
{
    InboxRestRepository::countCacheForgetRuntime($pdo);
}
