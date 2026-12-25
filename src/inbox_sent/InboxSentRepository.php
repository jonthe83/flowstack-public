<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SQL mot inbox_sent för skickat-loggen, spärrens rader och notisernas offertläsning.
 * CREATE ligger kvar i flow_ensure_inbox_sent. Ögonblicksbildens egna frågor
 * ligger kvar i SnapshotsRepository. Inkorgens övriga läsning ligger kvar i
 * InboxRestRepository. Inget utskick.
 */
final class InboxSentRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function ensure(): void
    {
        $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_inbox_sent($this->pdo, $driver);
    }

    /** @return array<string, mixed>|null */
    public function findIdem(string $threadId, string $kind, string $bodyHash): ?array
    {
        $have = $this->pdo->prepare('SELECT id, from_addr, snapshot_json FROM inbox_sent WHERE tenant_id = ? AND thread_id = ? AND kind = ? AND body_hash = ? LIMIT 1');
        $have->execute([flow_tenant_param(), $threadId, $kind, $bodyHash]);
        $row = $have->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateFromAddr(int $id, string $from): void
    {
        $this->pdo->prepare('UPDATE inbox_sent SET from_addr = ? WHERE tenant_id = ? AND id = ?')->execute([$from, flow_tenant_param(), $id]);
    }

    public function updateSnapshot(int $id, string $snapJson): void
    {
        $this->pdo->prepare('UPDATE inbox_sent SET snapshot_json = ? WHERE tenant_id = ? AND id = ?')->execute([$snapJson, flow_tenant_param(), $id]);
    }

    public function insertRow(
        string $createdAt,
        string $threadId,
        string $via,
        string $actor,
        string $kind,
        string $outcome,
        string $channel,
        string $bodyHash,
        string $from,
        string $snapJson
    ): void {
        $this->pdo->prepare(
            'INSERT INTO inbox_sent (tenant_id, created_at, thread_id, via, actor, kind, outcome, channel, body_hash, from_addr, snapshot_json) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $createdAt,
            $threadId,
            $via,
            $actor,
            $kind,
            $outcome,
            $channel,
            $bodyHash,
            $from,
            $snapJson,
        ]);
    }

    /** @return array<int, array<string, mixed>>|false */
    public function listChronological(): array|false
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, created_at, thread_id, via, actor, kind, outcome, channel, from_addr FROM inbox_sent WHERE tenant_id = ? ORDER BY id ASC');

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function guardLog(
        string $createdAt,
        string $threadId,
        string $via,
        string $actor,
        string $kind,
        string $outcome,
        string $channel,
        string $bodyHash,
        string $rcptHash
    ): void {
        $this->pdo->prepare(
            'INSERT INTO inbox_sent (tenant_id, created_at, thread_id, via, actor, kind, outcome, channel, body_hash, rcpt_hash) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $createdAt,
            $threadId,
            $via,
            $actor,
            $kind,
            $outcome,
            $channel,
            $bodyHash,
            $rcptHash,
        ]);
    }

    public function guardLatestAutoAt(string $channel): mixed
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at FROM inbox_sent WHERE tenant_id = ? AND via = ? AND channel = ? AND outcome = ? AND kind = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([flow_tenant_param(), 'auto', $channel, 'sent', 'guard']);

        return $stmt->fetchColumn();
    }

    /**
     * Demons mejltak (src/demo_open.php): högst $max mejl per tenant_id sedan $hourStart (rullande timme).
     * Skriver en rad (kind demo:send, slumpmärke i body_hash) och räknar om med den; över taket backas raden
     * (stängt hellre än över taket vid samtidiga anrop). Räknaren ligger i send_guard-loggen, ingen ny tabell.
     */
    public function demoMailReserve(string $now, string $hourStart, string $token, int $max): bool
    {
        $this->guardLog($now, '', 'manual', '', 'demo:send', 'reserved', 'email', $token, '');
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM inbox_sent WHERE tenant_id = ? AND kind = ? AND outcome = ? AND channel = ? AND created_at >= ?');
        $count->execute([flow_tenant_param(), 'demo:send', 'reserved', 'email', $hourStart]);
        if ((int) $count->fetchColumn() <= $max) {
            return true;
        }
        $this->pdo->prepare('UPDATE inbox_sent SET outcome = ? WHERE tenant_id = ? AND kind = ? AND body_hash = ?')
            ->execute(['blocked', flow_tenant_param(), 'demo:send', $token]);

        return false;
    }

    /** @return array<int, mixed>|false */
    public function guardDuplicateStamps(string $channel, string $rcptHash, string $bodyHash): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at FROM inbox_sent WHERE tenant_id = ? AND channel = ? AND rcpt_hash = ? AND body_hash = ? AND outcome = ? ORDER BY id DESC LIMIT 5'
        );
        $stmt->execute([flow_tenant_param(), $channel, $rcptHash, $bodyHash, 'sent']);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<int, array<string, mixed>>|false */
    public function guardDiagRows(string $threadId): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at, kind, actor, channel FROM inbox_sent WHERE tenant_id = ? AND thread_id = ? ORDER BY id DESC LIMIT 20'
        );
        $stmt->execute([flow_tenant_param(), $threadId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function offerResendRows(): array
    {
        $stmt = flow_tenant_query($this->pdo, "SELECT created_at, thread_id, kind, outcome FROM inbox_sent WHERE tenant_id = ? AND kind IN ('offert', 'resend')");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** CRM-historiken: skickade per tråd. @param list<string> $threadIds @return list<array<string, mixed>> */
    public function crmCountByThread(int $tenant, array $threadIds): array
    {
        $in = implode(',', array_fill(0, count($threadIds), '?'));
        $sql = 'SELECT thread_id, COUNT(*) AS n FROM inbox_sent WHERE tenant_id = ? AND thread_id IN (' . $in . ') GROUP BY thread_id LIMIT 1000';
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge([$tenant], $threadIds));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Antal rader och högsta id för aktuell kund (ingår i inkorgens ändringsstämpel). @return array{0: mixed, 1: mixed}|null */
    public function countAndMaxId(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*), COALESCE(MAX(id), 0) FROM inbox_sent WHERE tenant_id = ?');
        $stmt->execute([flow_tenant_param()]);
        $row = $stmt->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : null;
    }
}

function flow_inbox_sent_repo(PDO $pdo): InboxSentRepository
{
    return InboxSentRepository::on($pdo);
}
