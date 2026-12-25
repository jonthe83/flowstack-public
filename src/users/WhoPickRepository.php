<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Enda stället som kör SQL mot log_who_picks. SQLite och MySQL.
 * log_store skapar tabellen med samma text som tidigare. Migrate-schemat är oförändrat.
 */
final class WhoPickRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public static function logMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS log_who_picks (
                pick_key VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                person VARCHAR(64) NOT NULL,
                picked_at BIGINT NOT NULL,
                PRIMARY KEY (pick_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function logSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS log_who_picks (
            pick_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            person TEXT NOT NULL,
            picked_at INTEGER NOT NULL
        )
SQL;
    }

    public static function migrateMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS log_who_picks (
    pick_key VARCHAR(191) NOT NULL,
    tenant_id INT NOT NULL,
    person VARCHAR(64) NOT NULL,
    picked_at BIGINT NOT NULL,
    PRIMARY KEY (pick_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS log_who_picks (
    pick_key TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    person TEXT NOT NULL,
    picked_at INTEGER NOT NULL
)
SQL;
    }

    public function ensureLogSchema(): void
    {
        $this->pdo->exec($this->isMysql() ? self::logMysqlSql() : self::logSqliteSql());
        flow_ensure_tenant_indexes($this->pdo, $this->isMysql() ? 'mysql' : 'sqlite', ['log_who_picks']);
    }

    /** log_who_picks_t (nyckel (tenant_id, pick_key)) när migreringen skapat den, annars gamla tabellen. */
    private function table(): string
    {
        return flow_kt_name('log_who_picks', $this->pdo);
    }

    public function countRows(): int
    {
        return (int) flow_tenant_query($this->pdo, 'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE tenant_id = ?')->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        $out = [];
        foreach (flow_tenant_query($this->pdo, 'SELECT pick_key, person, picked_at FROM ' . $this->table() . ' WHERE tenant_id = ?') as $row) {
            $out[] = $row;
        }

        return $out;
    }

    public function upsert(string $key, string $person, int $at): void
    {
        $insert = 'INSERT INTO ' . $this->table() . ' (tenant_id, pick_key, person, picked_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $sql = $this->isMysql()
            ? $insert . ' ON DUPLICATE KEY UPDATE person = VALUES(person), picked_at = VALUES(picked_at)'
            : $insert . ' ON CONFLICT(' . ($this->table() === 'log_who_picks' ? '' : 'tenant_id, ') . 'pick_key) DO UPDATE SET person = excluded.person, picked_at = excluded.picked_at';
        flow_tenant_upsert($this->pdo, $this->table(), ['pick_key' => $key], $insert, $sql, [$key, $person, $at]);
    }

    /**
     * Nycklar som saknas i tabellen. Samma filter och SELECT 1 som importen hade.
     *
     * @param array<mixed> $map
     * @return array<string, mixed>
     */
    public function missingFromMap(array $map): array
    {
        $missing = [];
        $sel = 'SELECT 1 FROM ' . $this->table() . ' WHERE tenant_id = ? AND pick_key = ?';
        $stmt = $this->pdo->prepare($sel);
        foreach ($map as $key => $row) {
            if (!is_string($key) || $key === '' || !is_array($row)) {
                continue;
            }
            $stmt->execute([flow_tenant_param(), $key]);
            if (!$stmt->fetchColumn()) {
                $missing[$key] = $row;
            }
        }

        return $missing;
    }

    /** @param array<string, mixed> $missing */
    public function insertMissing(array $missing): void
    {
        $sql = $this->isMysql()
            ? 'INSERT INTO ' . $this->table() . ' (tenant_id, pick_key, person, picked_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?) ON DUPLICATE KEY UPDATE pick_key = pick_key'
            : 'INSERT OR IGNORE INTO ' . $this->table() . ' (tenant_id, pick_key, person, picked_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $ins = $this->pdo->prepare($sql);
        foreach ($missing as $key => $row) {
            $ins->execute([$key, (string) ($row['person'] ?? ''), (int) ($row['at'] ?? 0)]);
        }
    }
}
