<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället med DML mot log_graph_week och log_graph_events.
 * CREATE TABLE ligger kvar i flow_log_ensure, tillsammans med övriga loggtabeller.
 */
final class GraphLogRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    private function mysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** @return array<string, mixed>|null */
    public function weekRow(string $key): ?array
    {
        $row = flow_tenant_query($this->pdo, 'SELECT cached_at, payload FROM log_graph_week WHERE tenant_id = ? AND cache_key = ?', [$key])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function upsertWeek(string $key, int $at, string $json): void
    {
        $insert = 'INSERT INTO log_graph_week (tenant_id, cache_key, cached_at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        if ($this->mysql()) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE cached_at = VALUES(cached_at), payload = VALUES(payload)';
        } else {
            $sql = $insert . ' ON CONFLICT(cache_key) DO UPDATE SET cached_at = excluded.cached_at, payload = excluded.payload';
        }
        // Fas 4: PRIMARY KEY (cache_key) är global tills DEFAULT 1 tas bort. Upsert bara på egen rad.
        flow_tenant_upsert($this->pdo, 'log_graph_week', ['cache_key' => $key], $insert, $sql, [$key, $at, $json]);
    }

    public function deleteWeeks(): void
    {
        flow_tenant_query($this->pdo, 'DELETE FROM log_graph_week WHERE tenant_id = ?');
    }

    public function eventMissing(string $email, int $bookingId): bool
    {
        return !flow_tenant_query($this->pdo, 'SELECT 1 FROM log_graph_events WHERE tenant_id = ? AND email = ? AND booking_id = ?', [$email, $bookingId])->fetchColumn();
    }

    public function insertEvent(string $email, int $bookingId, string $eventId): void
    {
        $this->pdo->prepare('INSERT INTO log_graph_events (tenant_id, email, booking_id, event_id) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)')
            ->execute([$email, $bookingId, $eventId]);
    }

    /**
     * Ålder per cache-nyckel. Anroparen har redan sett att tabellen finns.
     *
     * @param list<string> $keys
     * @return array<string, int>
     */
    public function cachedAts(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $stmt = flow_tenant_query($this->pdo, 'SELECT cache_key, cached_at FROM log_graph_week WHERE tenant_id = ? AND cache_key IN (' . $marks . ')', array_values($keys));
        $ages = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ages[(string) ($row['cache_key'] ?? '')] = (int) ($row['cached_at'] ?? 0);
        }

        return $ages;
    }

    public function weekExists(string $key): bool
    {
        return (bool) flow_tenant_query($this->pdo, 'SELECT 1 FROM log_graph_week WHERE tenant_id = ? AND cache_key = ?', [$key])->fetchColumn();
    }

    public function insertWeek(string $key, int $at, string $json): void
    {
        $this->pdo->prepare('INSERT INTO log_graph_week (tenant_id, cache_key, cached_at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)')
            ->execute([$key, $at, $json]);
    }
}
