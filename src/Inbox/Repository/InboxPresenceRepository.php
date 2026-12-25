<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Lightweight presence tracking for thread collision warnings.
 * Rows auto-expire (60 s stale threshold). Best-effort: failures never break the page.
 */
final class FlowInboxPresenceRepository
{
    private const STALE_SECONDS = 60;
    private const CLEANUP_SECONDS = 300;

    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function ensure(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS inkorg_thread_presence (
                    tenant_id INT NOT NULL,
                    thread_id VARCHAR(64) NOT NULL,
                    person_id VARCHAR(64) NOT NULL,
                    person_name VARCHAR(191) NOT NULL DEFAULT '',
                    activity VARCHAR(16) NOT NULL DEFAULT 'viewing',
                    last_seen DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, thread_id, person_id),
                    KEY idx_presence_thread (tenant_id, thread_id, last_seen)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci"
            );

            return;
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS inkorg_thread_presence (
                tenant_id INTEGER NOT NULL,
                thread_id TEXT NOT NULL,
                person_id TEXT NOT NULL,
                person_name TEXT NOT NULL DEFAULT '',
                activity TEXT NOT NULL DEFAULT 'viewing',
                last_seen TEXT NOT NULL,
                PRIMARY KEY (tenant_id, thread_id, person_id)
            )"
        );
    }

    public function heartbeat(int $tenant, string $threadId, string $personId, string $personName, string $activity): void
    {
        if (!in_array($activity, ['viewing', 'composing'], true)) {
            $activity = 'viewing';
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($this->isMysql()) {
            $this->pdo->prepare(
                'INSERT INTO inkorg_thread_presence (tenant_id, thread_id, person_id, person_name, activity, last_seen)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE person_name = VALUES(person_name), activity = VALUES(activity), last_seen = VALUES(last_seen)'
            )->execute([$tenant, $threadId, $personId, $personName, $activity, $now]);

            return;
        }
        $this->pdo->prepare(
            'INSERT OR REPLACE INTO inkorg_thread_presence (tenant_id, thread_id, person_id, person_name, activity, last_seen)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$tenant, $threadId, $personId, $personName, $activity, $now]);
    }

    public function leave(int $tenant, string $threadId, string $personId): void
    {
        $this->pdo->prepare(
            'DELETE FROM inkorg_thread_presence WHERE tenant_id = ? AND thread_id = ? AND person_id = ?'
        )->execute([$tenant, $threadId, $personId]);
    }

    /** @return list<array{person_name: string, activity: string}> */
    public function activeInThread(int $tenant, string $threadId, string $excludePersonId): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        $st = $this->pdo->prepare(
            'SELECT person_name, activity FROM inkorg_thread_presence
             WHERE tenant_id = ? AND thread_id = ? AND person_id <> ? AND last_seen >= ?'
        );
        $st->execute([$tenant, $threadId, $excludePersonId, $cutoff]);

        return array_map(static fn(array $r): array => [
            'person_name' => (string) $r['person_name'],
            'activity' => (string) $r['activity'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function cleanup(int $tenant): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::CLEANUP_SECONDS);
        $st = $this->pdo->prepare('DELETE FROM inkorg_thread_presence WHERE tenant_id = ? AND last_seen < ?');
        $st->execute([$tenant, $cutoff]);

        return $st->rowCount();
    }
}
