<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
require_once dirname(__DIR__) . '/bookings/repository.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot sms_sent, sms_sent_state,
 * booking_move_queue och booking_move_sent. SQLite och MySQL.
 * CREATE för sms_sent deklareras i sms_store och körs här.
 */
final class FlowSmsRepository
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
        try {
            return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<string> $statements */
    public function applySchema(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->pdo->exec($sql);
        }
    }

    public function isImported(): bool
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT imported FROM sms_sent_state WHERE tenant_id = ? ORDER BY id LIMIT 1');
        $value = $stmt ? $stmt->fetchColumn() : false;

        return $value !== false && (int) $value === 1;
    }

    public function markImported(): void
    {
        // fas 4: en rad per kund, id = tenant_id (tenant 1 behåller id = 1), som send_guard_state.
        $seedSql = ($this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO sms_sent_state (tenant_id, id, imported) VALUES (' . flow_tenant_sql_id() . ', ' . flow_tenant_sql_id() . ', 0)';
        $this->pdo->exec($seedSql);
        flow_tenant_query($this->pdo, 'UPDATE sms_sent_state SET imported = 1 WHERE tenant_id = ?');
    }

    /**
     * Kalenderloggens sms-rader: bokningar som kan överlappa [$from, $to) (samma urval som
     * flow_calendar_log_sent_lines gör exakt i PHP, här bara som förfilter) plus de matchade ids.
     * Övriga rader lämnas kvar i databasen: ingen JSON-avkodning av hela historiken.
     *
     * @param list<int> $matchedIds
     * @return array<string, array<string, mixed>>
     */
    public function readWeek(string $from, string $to, array $matchedIds): array
    {
        $out = [];
        // Boknings-SQL ligger i FlowBookingRepository; här bara sms_sent-frågan med de id som kommer därifrån.
        $ids = flow_booking_repository($this->pdo)->idsOverlapping($from, $to);
        $ids = array_values(array_unique(array_filter(array_merge($ids, array_map('intval', $matchedIds)), static fn(int $id): bool => $id > 0)));
        foreach (array_chunk($ids, 400) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = flow_tenant_query($this->pdo, 'SELECT booking_id, payload FROM sms_sent WHERE tenant_id = ? AND booking_id IN (' . $marks . ')', $chunk);
            $this->collect($stmt->fetchAll(PDO::FETCH_ASSOC), $out);
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }

    /** @param list<array<string, mixed>> $dbRows @param array<string, array<string, mixed>> $out */
    private function collect(array $dbRows, array &$out): void
    {
        foreach ($dbRows as $dbRow) {
            $row = json_decode((string) ($dbRow['payload'] ?? ''), true);
            if (is_array($row)) {
                $out[(string) (int) ($dbRow['booking_id'] ?? 0)] = $row;
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function readAll(): array
    {
        $out = [];
        foreach (flow_tenant_query($this->pdo, 'SELECT booking_id, payload FROM sms_sent WHERE tenant_id = ?')->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $row = json_decode((string) ($dbRow['payload'] ?? ''), true);
            if (!is_array($row)) {
                continue;
            }
            $out[(string) (int) ($dbRow['booking_id'] ?? 0)] = $row;
        }

        return $out;
    }

    /**
     * Boknings-id som har en post i sms_sent (SMS skickat). En fråga för alla id, tenant_id i frågan.
     *
     * @param list<string> $ids
     * @return array<string, true>
     */
    public function sentBookingIdsIn(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $have = [];
        foreach (flow_tenant_query($this->pdo, 'SELECT booking_id FROM sms_sent WHERE tenant_id = ? AND booking_id IN (' . $in . ')', $ids)->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
            if (is_array($dbRow)) {
                $have[(string) (int) ($dbRow['booking_id'] ?? 0)] = true;
            }
        }

        return $have;
    }

    /** @return array<string, true> */
    public function bookingIdSet(): array
    {
        $have = [];
        foreach (flow_tenant_query($this->pdo, 'SELECT booking_id FROM sms_sent WHERE tenant_id = ?')->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
            if (is_array($dbRow)) {
                $have[(string) (int) ($dbRow['booking_id'] ?? 0)] = true;
            }
        }

        return $have;
    }

    public function insertIgnore(int $bookingId, string $payload): void
    {
        // fas 4: booking_id är global nyckel. En annan kunds rad ignoreras här; lockPayload och upsert ser den aldrig som egen (fail-closed).
        $verb = $this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $this->pdo->prepare($verb . ' INTO sms_sent (tenant_id, booking_id, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?)')->execute([$bookingId, $payload]);
    }

    public function upsert(int $bookingId, string $payload): void
    {
        $insert = 'INSERT INTO sms_sent (tenant_id, booking_id, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?)';
        $upsert = $this->isMysql()
            ? $insert . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload)'
            : $insert . ' ON CONFLICT(booking_id) DO UPDATE SET payload = excluded.payload';
        flow_tenant_upsert($this->pdo, 'sms_sent', ['booking_id' => $bookingId], $insert, $upsert, [$bookingId, $payload]);
    }

    public function lockPayload(int $bookingId): mixed
    {
        $sql = 'SELECT payload FROM sms_sent WHERE tenant_id = ? AND booking_id = ?';
        if ($this->isMysql()) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = flow_tenant_query($this->pdo, $sql, [$bookingId]);

        return $stmt->fetchColumn();
    }

    public static function migrateMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS sms_sent (
    booking_id INT UNSIGNED NOT NULL,
    tenant_id INT NOT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS sms_sent (
    booking_id INTEGER PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    payload TEXT NOT NULL
)
SQL;
    }

    public function ensureMoveTables(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS booking_move_queue (
                    booking_id INT UNSIGNED NOT NULL,
                    tenant_id INT NOT NULL,
                    starts_at VARCHAR(32) NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (booking_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS booking_move_sent (
                    booking_id INT UNSIGNED NOT NULL,
                    tenant_id INT NOT NULL,
                    starts_at VARCHAR(32) NOT NULL,
                    sent_at DATETIME NOT NULL,
                    PRIMARY KEY (booking_id, starts_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            flow_ensure_tenant_indexes($this->pdo, 'mysql', ['booking_move_queue', 'booking_move_sent']);

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_move_queue (
                booking_id INTEGER PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                starts_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_move_sent (
                booking_id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL,
                starts_at TEXT NOT NULL,
                sent_at TEXT NOT NULL,
                PRIMARY KEY (booking_id, starts_at)
            )'
        );
        flow_ensure_tenant_indexes($this->pdo, 'sqlite', ['booking_move_queue', 'booking_move_sent']);
    }

    public function queueUpsert(int $id, string $startsAt, string $now): void
    {
        $insert = 'INSERT INTO booking_move_queue (tenant_id, booking_id, starts_at, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $upsert = $this->isMysql()
            ? $insert . '
                 ON DUPLICATE KEY UPDATE starts_at = VALUES(starts_at), updated_at = VALUES(updated_at)'
            : $insert . '
             ON CONFLICT(booking_id) DO UPDATE SET
                starts_at = excluded.starts_at,
                updated_at = excluded.updated_at';
        // Fas 4: PRIMARY KEY (booking_id) är global tills DEFAULT 1 tas bort. Upsert bara på egen rad.
        flow_tenant_upsert($this->pdo, 'booking_move_queue', ['booking_id' => $id], $insert, $upsert, [$id, $startsAt, $now]);
    }

    public function queueDelete(int $id): void
    {
        flow_tenant_query($this->pdo, 'DELETE FROM booking_move_queue WHERE tenant_id = ? AND booking_id = ?', [$id]);
    }

    /** @return list<array{booking_id:int,starts_at:string}> */
    public function queuePending(): array
    {
        $stmt = flow_tenant_query(
            $this->pdo,
            'SELECT booking_id, starts_at FROM booking_move_queue WHERE tenant_id = ? ORDER BY updated_at ASC LIMIT 20'
        );
        $out = [];
        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) ?: [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                'booking_id' => (int) ($row['booking_id'] ?? 0),
                'starts_at' => (string) ($row['starts_at'] ?? ''),
            ];
        }

        return $out;
    }

    public function sentHas(int $id, string $startsAt): bool
    {
        return flow_tenant_query($this->pdo, 'SELECT 1 FROM booking_move_sent WHERE tenant_id = ? AND booking_id = ? AND starts_at = ? LIMIT 1', [$id, $startsAt])->fetchColumn() !== false;
    }

    public function sentClaim(int $id, string $startsAt, string $now): bool
    {
        if ($this->isMysql()) {
            $stmt = $this->pdo->prepare(
                'INSERT IGNORE INTO booking_move_sent (tenant_id, booking_id, starts_at, sent_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)'
            );
            $stmt->execute([$id, $startsAt, $now]);

            return $stmt->rowCount() > 0;
        }
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO booking_move_sent (tenant_id, booking_id, starts_at, sent_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)'
        );
        $stmt->execute([$id, $startsAt, $now]);

        return (int) $this->pdo->query('SELECT changes()')->fetchColumn() > 0;
    }

    public function sentRelease(int $id, string $startsAt): void
    {
        flow_tenant_query($this->pdo, 'DELETE FROM booking_move_sent WHERE tenant_id = ? AND booking_id = ? AND starts_at = ?', [$id, $startsAt]);
    }

    /**
     * @return array{booking_move_queue:list<array<string, mixed>>, booking_move_sent:list<array<string, mixed>>}
     */
    public function moveRowsFor(int $id): array
    {
        $queue = flow_tenant_query($this->pdo, 'SELECT booking_id, starts_at, updated_at FROM booking_move_queue WHERE tenant_id = ? AND booking_id = ?', [$id]);
        $sent = flow_tenant_query($this->pdo, 'SELECT booking_id, starts_at, sent_at FROM booking_move_sent WHERE tenant_id = ? AND booking_id = ? ORDER BY starts_at ASC', [$id]);
        $queueRows = [];
        foreach ($queue->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $queueRows[] = [
                'booking_id' => (int) ($row['booking_id'] ?? 0),
                'starts_at' => (string) ($row['starts_at'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }
        $sentRows = [];
        foreach ($sent->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sentRows[] = [
                'booking_id' => (int) ($row['booking_id'] ?? 0),
                'starts_at' => (string) ($row['starts_at'] ?? ''),
                'sent_at' => (string) ($row['sent_at'] ?? ''),
            ];
        }

        return ['booking_move_queue' => $queueRows, 'booking_move_sent' => $sentRows];
    }
}

function flow_sms_repo(PDO $pdo): FlowSmsRepository
{
    return FlowSmsRepository::on($pdo);
}
