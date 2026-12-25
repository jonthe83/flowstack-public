<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver mail_queue och mail_queue_state.
 * SQLite och MySQL. Tabellerna skapas lat här, inte i schema/.
 * Jobbets text lagras som den kommer in. Inget utskick.
 */
final class FlowMailQueueRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        $done = flow_pdo_cache('mail_queue_ensure');
        if (isset($done[$this->pdo])) {
            return;
        }
        if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($this->pdo)) {
            return;
        }
        if (!flow_schema_ddl_allowed()) {
            return; // schema_ddl av: migreringssteget skapar tabellerna (flow_mail_queue_ensure i src/schema_registry.php), inte en förfrågan
        }
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_queue (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tenant_id INT NOT NULL,
            created_at DATETIME NOT NULL,
            sent_at DATETIME NULL,
            type VARCHAR(24) NOT NULL DEFAULT \'ovrigt\',
            status VARCHAR(24) NOT NULL DEFAULT \'waiting\',
            recipient VARCHAR(191) NOT NULL DEFAULT \'\',
            sender VARCHAR(191) NOT NULL DEFAULT \'\',
            subject VARCHAR(255) NOT NULL DEFAULT \'\',
            thread_id VARCHAR(191) NOT NULL DEFAULT \'\',
            company VARCHAR(32) NOT NULL DEFAULT \'\',
            product VARCHAR(32) NOT NULL DEFAULT \'\',
            handler VARCHAR(32) NOT NULL DEFAULT \'\',
            job LONGTEXT NULL,
            attempts INT NOT NULL DEFAULT 0,
            log TEXT NULL,
            PRIMARY KEY (id),
            KEY mail_queue_status (status, type, created_at),
            KEY mail_queue_rcpt (recipient, type, status),
            KEY mail_queue_thread (thread_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_queue_state (
            k VARCHAR(64) NOT NULL, tenant_id INT NOT NULL, v VARCHAR(255) NOT NULL DEFAULT \'\', PRIMARY KEY (k)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        } else {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            sent_at TEXT NULL,
            type TEXT NOT NULL DEFAULT \'ovrigt\',
            status TEXT NOT NULL DEFAULT \'waiting\',
            recipient TEXT NOT NULL DEFAULT \'\',
            sender TEXT NOT NULL DEFAULT \'\',
            subject TEXT NOT NULL DEFAULT \'\',
            thread_id TEXT NOT NULL DEFAULT \'\',
            company TEXT NOT NULL DEFAULT \'\',
            product TEXT NOT NULL DEFAULT \'\',
            handler TEXT NOT NULL DEFAULT \'\',
            job TEXT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            log TEXT NULL
        )');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_queue_status ON mail_queue (status, type, created_at)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_queue_rcpt ON mail_queue (recipient, type, status)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_queue_thread ON mail_queue (thread_id)');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_queue_state (k TEXT PRIMARY KEY, tenant_id INTEGER NOT NULL, v TEXT NOT NULL DEFAULT \'\')');
        }
        flow_ensure_tenant_indexes($this->pdo, $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite', ['mail_queue', 'mail_queue_state']);
        $done[$this->pdo] = true;
    }

    /** Fas 6: nyckeln k är global (PK). Tenant 1 behåller namnet, övriga får `.t{id}` (flow_tenant_settings_key). */
    public function stateGet(string $k): mixed
    {
        $st = $this->pdo->prepare('SELECT v FROM mail_queue_state WHERE tenant_id = ? AND k = ?');
        $st->execute([flow_tenant_param(), flow_tenant_settings_key($k)]);

        return $st->fetchColumn();
    }

    public function stateSet(string $k, string $v): void
    {
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $insert = 'INSERT INTO mail_queue_state (tenant_id, k, v) VALUES (' . flow_tenant_sql_id() . ', ?, ?)';
        $sql = $mysql
            ? $insert . ' ON DUPLICATE KEY UPDATE v = VALUES(v)'
            : $insert . ' ON CONFLICT(k) DO UPDATE SET v = excluded.v';
        $key = flow_tenant_settings_key($k);
        flow_tenant_upsert($this->pdo, 'mail_queue_state', ['k' => $key], $insert, $sql, [$key, $v]);
    }

    public function stateDelete(string $k): void
    {
        $st = $this->pdo->prepare('DELETE FROM mail_queue_state WHERE tenant_id = ? AND k = ?');
        $st->execute([flow_tenant_param(), flow_tenant_settings_key($k)]);
    }

    public function appendLog(int $id, string $stampedLine): void
    {
        $st = $this->pdo->prepare('SELECT log FROM mail_queue WHERE tenant_id = ? AND id = ?');
        $st->execute([flow_tenant_param(), $id]);
        $old = (string) ($st->fetchColumn() ?: '');
        $new = trim($old . "\n" . $stampedLine);
        $this->pdo->prepare('UPDATE mail_queue SET log = ? WHERE tenant_id = ? AND id = ?')->execute([mb_substr($new, -4000), flow_tenant_param(), $id]);
    }

    /** @return list<string> */
    public function offerSentProducts(string $email, string $since, int $exceptId): array
    {
        $st = $this->pdo->prepare("SELECT product FROM mail_queue WHERE tenant_id = ? AND type = 'offert' AND status = 'sent' AND recipient = ? AND sent_at >= ? AND id <> ?");
        $st->execute([flow_tenant_param(), $email, $since, $exceptId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $product) {
            $out[] = (string) $product;
        }

        return $out;
    }

    public function insert(
        string $createdAt,
        string $type,
        string $status,
        string $recipient,
        string $sender,
        string $subject,
        string $threadId,
        string $company,
        string $product,
        string $handler,
        ?string $job,
        string $log
    ): int {
        $this->pdo->prepare('INSERT INTO mail_queue (tenant_id, created_at, type, status, recipient, sender, subject, thread_id, company, product, handler, job, attempts, log) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?,?,?,0,?)')
            ->execute([
                $createdAt, $type, $status, $recipient, $sender, $subject,
                $threadId, $company, $product, $handler, $job, $log,
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Redan skickat utskick. status sent och sent_at satt, så dräneringen tar inte raden.
     */
    public function logSent(
        string $stamp,
        string $recipient,
        string $sender,
        string $subject,
        string $threadId,
        string $company,
        string $product,
        string $log
    ): void {
        $this->pdo->prepare('INSERT INTO mail_queue (tenant_id, created_at, sent_at, type, status, recipient, sender, subject, thread_id, company, product, handler, job, attempts, log) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?,?,?,?,NULL,0,?)')
            ->execute([
                $stamp, $stamp, 'offert', 'sent', $recipient, $sender, $subject,
                $threadId, $company, $product, 'manual_quote', $log,
            ]);
    }

    public function waitingCount(): int
    {
        return (int) flow_tenant_query($this->pdo, "SELECT COUNT(*) FROM mail_queue WHERE tenant_id = ? AND status = 'waiting'")->fetchColumn();
    }

    public function oldestWaitingCreatedAt(): mixed
    {
        return flow_tenant_query($this->pdo, "SELECT MIN(created_at) FROM mail_queue WHERE tenant_id = ? AND status = 'waiting'")->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function waitingRows(int $limit): array
    {
        $st = $this->pdo->prepare("SELECT * FROM mail_queue WHERE tenant_id = ? AND status = 'waiting' ORDER BY CASE WHEN type = 'offert' THEN 0 ELSE 1 END, created_at, id LIMIT " . (int) $limit);
        $st->execute([flow_tenant_param()]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** sent_at är claim-tiden medan raden är sending (ingen egen kolumn). Slutstatus nollar den igen. */
    public function claim(int $id, string $startedAt): bool
    {
        $claim = $this->pdo->prepare("UPDATE mail_queue SET status = 'sending', attempts = attempts + 1, sent_at = ? WHERE tenant_id = ? AND id = ? AND status = 'waiting'");
        $claim->execute([$startedAt, flow_tenant_param(), $id]);

        return $claim->rowCount() === 1;
    }

    /** Slutstatus tömmer job i samma UPDATE: inga bytes kvar i kön. waiting och sending rörs aldrig här. */
    public function setStatus(int $id, string $status): void
    {
        $sql = match ($status) {
            'dubblett_stoppad' => "UPDATE mail_queue SET status = 'dubblett_stoppad', sent_at = NULL, job = NULL WHERE tenant_id = ? AND id = ?",
            'stoppad' => "UPDATE mail_queue SET status = 'stoppad', sent_at = NULL, job = NULL WHERE tenant_id = ? AND id = ?",
            default => "UPDATE mail_queue SET status = 'failed', sent_at = NULL, job = NULL WHERE tenant_id = ? AND id = ?",
        };
        $this->pdo->prepare($sql)->execute([flow_tenant_param(), $id]);
    }

    /**
     * Samma svar (mottagare, typ, tråd, ämne och jobb) som redan väntar: dubbelklick. Bara waiting, och bara nyligen köade.
     */
    public function findWaitingTwin(string $recipient, string $type, string $threadId, string $subject, string $job, string $since): int
    {
        $st = $this->pdo->prepare("SELECT id FROM mail_queue WHERE tenant_id = ? AND status = 'waiting' AND type = ? AND recipient = ? AND thread_id = ? AND subject = ? AND job = ? AND created_at >= ? ORDER BY id LIMIT 1");
        $st->execute([flow_tenant_param(), $type, $recipient, $threadId, $subject, $job, $since]);

        return (int) ($st->fetchColumn() ?: 0);
    }

    /** Flyttar de $n äldsta raderna från $from till $to (waiting <-> pausad). Returnerar antal ändrade. */
    public function moveOldest(string $from, string $to, int $n): int
    {
        $sel = $this->pdo->prepare('SELECT id FROM mail_queue WHERE tenant_id = ? AND status = ? ORDER BY created_at, id LIMIT ' . (int) $n);
        $sel->execute([flow_tenant_param(), $from]);
        $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($ids === []) {
            return 0;
        }
        $upd = $this->pdo->prepare('UPDATE mail_queue SET status = ? WHERE tenant_id = ? AND status = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $upd->execute(array_merge([$to, flow_tenant_param(), $from], $ids));

        return $upd->rowCount();
    }

    /** Rader som fastnat i sending (claim före $cut). Antal. */
    public function countStuckSending(string $cut): int
    {
        return (int) flow_tenant_query($this->pdo, "SELECT COUNT(*) FROM mail_queue WHERE tenant_id = ? AND status = 'sending' AND sent_at < ?", [$cut])->fetchColumn();
    }

    /** Failed-rader som köades efter $since. Köttiden, eftersom failed inte har någon egen tid. */
    public function countFailedSince(string $since): int
    {
        return (int) flow_tenant_query($this->pdo, "SELECT COUNT(*) FROM mail_queue WHERE tenant_id = ? AND status = 'failed' AND created_at >= ?", [$since])->fetchColumn();
    }

    /** Fastnade sending-rader blir failed och tömmer job. Inget nytt försök: de kan ha lämnat servern. */
    public function failStuckSending(string $cut): int
    {
        $upd = $this->pdo->prepare("UPDATE mail_queue SET status = 'failed', sent_at = NULL, job = NULL WHERE tenant_id = ? AND status = 'sending' AND sent_at < ?");
        $upd->execute([flow_tenant_param(), $cut]);

        return $upd->rowCount();
    }

    public function markSent(int $id, string $sentAt, string $sender): void
    {
        $this->pdo->prepare("UPDATE mail_queue SET status = 'sent', sent_at = ?, sender = ?, job = NULL WHERE tenant_id = ? AND id = ?")->execute([$sentAt, $sender, flow_tenant_param(), $id]);
    }

    /**
     * Tömmer job på skickade rader äldre än $cut (ägarbeslut 22/11). Raden och dess metadata blir kvar.
     * Bara status sent rörs. 500 rader per UPDATE, högst 40 varv. $timeUp (om satt) frågas före varje varv.
     * Returnerar antal tömda rader.
     */
    public function purgeSentJobs(string $cut, ?callable $timeUp = null): int
    {
        $sel = $this->pdo->prepare("SELECT id FROM mail_queue WHERE tenant_id = ? AND status = 'sent' AND job IS NOT NULL AND COALESCE(sent_at, created_at) < ? ORDER BY id LIMIT 500");
        $cleared = 0;
        for ($round = 0; $round < 40; $round++) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            $sel->execute([flow_tenant_param(), $cut]);
            $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($ids === []) {
                break;
            }
            $upd = $this->pdo->prepare("UPDATE mail_queue SET job = NULL WHERE tenant_id = ? AND status = 'sent' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $upd->execute(array_merge([flow_tenant_param()], $ids));
            $cleared += $upd->rowCount();
        }

        return $cleared;
    }

    /**
     * Tömmer job på avslutade rader (sent, failed, stoppad, dubblett_stoppad) äldre än $cut (Chefen 2026-11-26).
     * Raden och metadata (status, mottagare, produkt, thread_id, tider, logg) blir kvar, så dubblett- och offertspärrarna
     * (offerSentProducts, offerActiveProducts, flow_mail_queue_sent_offer_thread_ids) svarar som förut: de läser aldrig job.
     * job läses bara för waiting-rader (waitingRows), som aldrig rörs här, inte heller pending eller sending.
     * 500 rader per UPDATE, högst 40 varv. $timeUp (om satt) frågas före varje varv. Returnerar antal tömda rader.
     */
    public function purgeDoneJobs(string $cut, ?callable $timeUp = null): int
    {
        $sel = $this->pdo->prepare("SELECT id FROM mail_queue WHERE tenant_id = ? AND status IN ('sent', 'failed', 'stoppad', 'dubblett_stoppad') AND job IS NOT NULL AND COALESCE(sent_at, created_at) < ? ORDER BY id LIMIT 500");
        $cleared = 0;
        for ($round = 0; $round < 40; $round++) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            $sel->execute([flow_tenant_param(), $cut]);
            $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($ids === []) {
                break;
            }
            $upd = $this->pdo->prepare("UPDATE mail_queue SET job = NULL WHERE tenant_id = ? AND status IN ('sent', 'failed', 'stoppad', 'dubblett_stoppad') AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $upd->execute(array_merge([flow_tenant_param()], $ids));
            $n = $upd->rowCount();
            $cleared += $n;
            if ($n === 0) {
                break;
            }
        }

        return $cleared;
    }

    /**
     * Engångsrensningens räkning för en kund: avslutade rader, deras job-bytes och väntande rader. Bara siffror.
     *
     * @return array{rows:int,job_rows:int,job_bytes:int,waiting_rows:int}
     */
    public function purgeCounts(int $tenant): array
    {
        $st = $this->pdo->prepare(
            "SELECT COUNT(*) AS n, SUM(CASE WHEN job IS NOT NULL THEN 1 ELSE 0 END) AS jobs,"
            . " COALESCE(SUM(LENGTH(job)), 0) AS bytes FROM mail_queue"
            . " WHERE tenant_id = ? AND status IN ('sent', 'failed', 'stoppad', 'dubblett_stoppad')"
        );
        $st->execute([$tenant]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $w = $this->pdo->prepare(
            "SELECT COUNT(*) FROM mail_queue WHERE tenant_id = ? AND status IN ('waiting', 'sending', 'pending')"
        );
        $w->execute([$tenant]);

        return [
            'rows' => (int) ($r['n'] ?? 0),
            'job_rows' => (int) ($r['jobs'] ?? 0),
            'job_bytes' => (int) ($r['bytes'] ?? 0),
            'waiting_rows' => (int) $w->fetchColumn(),
        ];
    }

    /**
     * Läsmätning (Super Flow Admin → Mätning): antal tlog- och tdet-nycklar för en kund. Tar tenant explicit.
     */
    public function tlogTdetCount(int $tenant): int
    {
        $st = $this->pdo->prepare(
            "SELECT COUNT(*) FROM mail_queue_state WHERE tenant_id = ? AND (k LIKE 'tlog%' OR k LIKE 'tdet%')"
        );
        $st->execute([$tenant]);

        return (int) $st->fetchColumn();
    }

    /**
     * Engångsrensning utan åldersgräns: tömmer job på alla avslutade rader för kunden. 500 per UPDATE, högst 40 varv.
     * Egen transaktion per varv när ingen redan pågår. Returnerar antal tömda rader.
     */
    public function purgeAllDoneJobs(int $tenant, ?callable $timeUp = null): int
    {
        $sel = $this->pdo->prepare(
            "SELECT id FROM mail_queue WHERE tenant_id = ? AND status IN ('sent', 'failed', 'stoppad', 'dubblett_stoppad')"
            . " AND job IS NOT NULL AND id > ? ORDER BY id LIMIT 500"
        );
        $changed = 0;
        $last = 0;
        for ($round = 0; $round < 40; $round++) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            $sel->execute([$tenant, $last]);
            $ids = $sel->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if ($ids === []) {
                break;
            }
            $last = (int) $ids[count($ids) - 1];
            $upd = $this->pdo->prepare(
                "UPDATE mail_queue SET job = NULL WHERE tenant_id = ? AND status IN ('sent', 'failed', 'stoppad', 'dubblett_stoppad')"
                . " AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"
            );
            $own = !$this->pdo->inTransaction();
            if ($own) {
                $this->pdo->beginTransaction();
            }
            try {
                $upd->execute(array_merge([$tenant], array_map('intval', $ids)));
                $changed += $upd->rowCount();
                if ($own) {
                    $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($own && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listRows(array $filters): array
    {
        $where = [];
        $args = [flow_tenant_param()];
        foreach (['status', 'type', 'recipient', 'thread_id'] as $k) {
            $v = trim((string) ($filters[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            $where[] = $k . ' = ?';
            $args[] = $k === 'recipient' ? strtolower($v) : $v;
        }
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        $sql = 'SELECT id, created_at, sent_at, type, status, recipient, sender, subject, thread_id, company, product, handler, attempts, log FROM mail_queue WHERE tenant_id = ?'
            . ($where ? ' AND ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ' . $limit;
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Köad eller skickad offert i mail_queue för tråden.
     * Samma statusar som flow_offer_send_one_mail_queue_blocks.
     *
     * @return list<array<string, mixed>>
     */
    public function offerActiveProducts(string $threadId): array
    {
        $st = $this->pdo->prepare(
            "SELECT product FROM mail_queue
             WHERE tenant_id = ? AND thread_id = ? AND type = 'offert'
               AND status IN ('queued', 'waiting', 'pending', 'sending', 'pausad', 'sent')"
        );
        $st->execute([flow_tenant_param(), $threadId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Offerter i mejlkön för inkorgslistan. Bitar om 200 trådar.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function offerRowsForThreads(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $st = $this->pdo->prepare(
                "SELECT id, thread_id, status, sent_at, created_at, sender, subject, product FROM mail_queue
                 WHERE tenant_id = ? AND type = 'offert' AND thread_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')
                 ORDER BY id'
            );
            $st->execute([flow_tenant_param(), ...$chunk]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            foreach (is_array($rows) ? $rows : [] as $row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Offert-rader (nyast först) för efterhandsrättning av offertloggen: id, tråd, produkt, status, sent_at.
     *
     * @param list<string> $threadIds
     * @return list<array<string, mixed>>
     */
    public function offerProofRows(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $st = $this->pdo->prepare(
            "SELECT id, thread_id, product, status, sent_at FROM mail_queue WHERE tenant_id = ? AND type = 'offert' AND thread_id IN ("
            . implode(',', array_fill(0, count($threadIds), '?')) . ') ORDER BY id DESC'
        );
        $st->execute([flow_tenant_param(), ...array_values($threadIds)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function threadRows(string $threadId): array
    {
        $st = $this->pdo->prepare('SELECT created_at, sent_at, type, status FROM mail_queue WHERE tenant_id = ? AND thread_id = ? ORDER BY id DESC LIMIT 20');
        $st->execute([flow_tenant_param(), $threadId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** Sant när tråden har någon rad i aktuell tenant. */
    public function threadHas(string $threadId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM mail_queue WHERE tenant_id = ? AND thread_id = ? LIMIT 1');
        $st->execute([flow_tenant_param(), $threadId]);

        return $st->fetchColumn() !== false;
    }
}

function flow_mail_queue_repo(PDO $pdo): FlowMailQueueRepository
{
    return new FlowMailQueueRepository($pdo);
}

/** @return list<string> */
function flow_mail_queue_sent_offer_thread_ids(PDO $pdo, string $since, int $limit): array
{
    $limit = max(1, min(20, $limit));
    $st = $pdo->prepare(
        "SELECT thread_id FROM mail_queue WHERE tenant_id = ? AND type = 'offert' AND status = 'sent' AND sent_at >= ? AND thread_id <> '' GROUP BY thread_id ORDER BY MAX(sent_at) DESC LIMIT " . $limit
    );
    $st->execute([flow_tenant_param(), $since]);
    $ids = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
        $tid = trim((string) $id);
        if ($tid !== '') {
            $ids[] = $tid;
        }
    }

    return $ids;
}

/** Alla trådar med en skickad offert i kön (för kandidaturval). Högst $limit + 1 id, så anroparen ser taket. @return list<string> */
function flow_mail_queue_sent_offer_all_thread_ids(PDO $pdo, int $limit): array
{
    $st = $pdo->prepare(
        "SELECT DISTINCT thread_id FROM mail_queue WHERE tenant_id = ? AND type = 'offert' AND status = 'sent' AND thread_id <> ''" . flow_sql_limit_clause(max(1, $limit) + 1)
    );
    $st->execute([flow_tenant_param()]);

    return array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (string $id): bool => $id !== ''));
}

/** @return array<string, mixed>|null */
function flow_mail_queue_latest_offer(PDO $pdo, string $threadId, string $mode): ?array
{
    $sql = $mode === 'sent'
        ? "SELECT sent_at, sender, subject, product FROM mail_queue WHERE tenant_id = ? AND thread_id = ? AND type = 'offert' AND status = 'sent' ORDER BY id DESC LIMIT 1"
        : "SELECT created_at, sender, subject, product, status FROM mail_queue WHERE tenant_id = ? AND thread_id = ? AND type = 'offert' AND status IN ('waiting', 'pending', 'sending') ORDER BY id DESC LIMIT 1";
    $st = $pdo->prepare($sql);
    $st->execute([flow_tenant_param(), $threadId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function flow_mail_queue_purge_sent_jobs(PDO $pdo, int $days = 30, ?int $now = null, ?callable $timeUp = null): int
{
    return flow_mail_queue_repo($pdo)->purgeSentJobs(date('Y-m-d H:i:s', ($now ?? time()) - max(1, $days) * 86400), $timeUp);
}

/** Som flow_mail_queue_purge_sent_jobs, men för alla avslutade statusar (se purgeDoneJobs). */
function flow_mail_queue_purge_done_jobs(PDO $pdo, int $days = 14, ?int $now = null, ?callable $timeUp = null): int
{
    return flow_mail_queue_repo($pdo)->purgeDoneJobs(date('Y-m-d H:i:s', ($now ?? time()) - max(1, $days) * 86400), $timeUp);
}
