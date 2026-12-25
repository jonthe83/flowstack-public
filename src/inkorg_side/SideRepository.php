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
 * Enda stället som kör SQL mot inkorg_side_doc, inkorg_side_correction och inkorg_side_flag.
 * SQLite och MySQL. Körschemat och migrate-schemat är oförändrade, var för sig.
 */
final class SideRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    /**
     * Lagrat namn. PRIMARY KEY (name) är global: kund 1 behåller namnet, kund N>1 får «tN:» före. Utåt gäller det logiska namnet.
     */
    public static function storedName(string $name, int $tenant): string
    {
        $stored = $tenant > 1 ? 't' . $tenant . ':' . $name : $name;
        if (strlen($stored) > 64) {
            throw new InvalidArgumentException('Namnet på sidodokumentet är för långt.');
        }

        return $stored;
    }

    private function key(string $name): string
    {
        return self::storedName($name, flow_tenant_param());
    }

    public function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public static function docMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_doc (
                name VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                imported TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function docSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_doc (
            name TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL,
            imported INTEGER NOT NULL DEFAULT 0
        )
SQL;
    }

    public static function correctionMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_correction (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                line LONGTEXT NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function correctionSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_correction (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            line TEXT NOT NULL
        )
SQL;
    }

    public static function flagMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_flag (
                name VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                imported TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function flagSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_flag (
            name TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            imported INTEGER NOT NULL DEFAULT 0
        )
SQL;
    }

    public static function migrateMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_doc (
    name VARCHAR(64) NOT NULL,
    tenant_id INT NOT NULL,
    payload LONGTEXT NOT NULL,
    imported TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_side_doc (
    name TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    payload TEXT NOT NULL,
    imported INTEGER NOT NULL DEFAULT 0
)
SQL;
    }

    public function ensure(): void
    {
        $done = flow_pdo_cache('inkorg_side_ensure');
        if (isset($done[$this->pdo])) {
            return;
        }
        if (flow_pdo_tx_busy($this->pdo)) {
            return;
        }
        if (!flow_schema_ddl_allowed()) {
            // schema_ddl av: bara kontrollera att tabellerna finns (cachas per anslutning). Migreringen skapar dem.
            $seen = flow_pdo_cache('inkorg_side_seen');
            if (!isset($seen[$this->pdo])) {
                $driver = $this->isMysql() ? 'mysql' : 'sqlite';
                $all = true;
                try {
                    foreach (['inkorg_side_doc', 'inkorg_side_correction', 'inkorg_side_flag'] as $table) {
                        $all = $all && flow_tenant_table_exists($this->pdo, $driver, $table);
                    }
                } catch (Throwable) {
                    $all = false;
                }
                $seen[$this->pdo] = $all;
            }

            return;
        }
        if ($this->isMysql()) {
            $this->pdo->exec(self::docMysqlSql());
            $this->pdo->exec(self::correctionMysqlSql());
            $this->pdo->exec(self::flagMysqlSql());
            flow_ensure_tenant_indexes($this->pdo, 'mysql', ['inkorg_side_doc', 'inkorg_side_correction', 'inkorg_side_flag']);
            $done[$this->pdo] = true;

            return;
        }
        $this->pdo->exec(self::docSqliteSql());
        $this->pdo->exec(self::correctionSqliteSql());
        $this->pdo->exec(self::flagSqliteSql());
        flow_ensure_tenant_indexes($this->pdo, 'sqlite', ['inkorg_side_doc', 'inkorg_side_correction', 'inkorg_side_flag']);
        $done[$this->pdo] = true;
    }

    /**
     * @return array{payload: string, imported: int}|null
     */
    public function lock(string $name, string $encoded): ?array
    {
        $name = $this->key($name);
        if ($this->isMysql()) {
            $this->pdo->prepare('INSERT IGNORE INTO inkorg_side_doc (tenant_id, name, payload, imported) VALUES (' . flow_tenant_sql_id() . ', ?, ?, 0)')->execute([$name, $encoded]);
            $stmt = $this->pdo->prepare('SELECT payload, imported FROM inkorg_side_doc WHERE tenant_id = ? AND name = ? FOR UPDATE');
        } else {
            $stmt = $this->pdo->prepare('SELECT payload, imported FROM inkorg_side_doc WHERE tenant_id = ? AND name = ?');
        }
        $stmt->execute([flow_tenant_param(), $name]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            // name är global: storedName() ger varje kund egna nycklar, så en annan kunds rad krockar inte.
            $this->pdo->prepare('INSERT INTO inkorg_side_doc (tenant_id, name, payload, imported) VALUES (' . flow_tenant_sql_id() . ', ?, ?, 0)')->execute([$name, $encoded]);

            return null;
        }

        return [
            'payload' => (string) ($row['payload'] ?? ''),
            'imported' => (int) ($row['imported'] ?? 0),
        ];
    }

    public function save(string $name, string $json, int $imported): void
    {
        $name = $this->key($name);
        $insert = 'INSERT INTO inkorg_side_doc (tenant_id, name, payload, imported) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $sql = $this->isMysql()
            ? $insert . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload), imported = VALUES(imported)'
            : $insert . ' ON CONFLICT(name) DO UPDATE SET payload = excluded.payload, imported = excluded.imported';
        flow_tenant_upsert($this->pdo, 'inkorg_side_doc', ['name' => $name], $insert, $sql, [$name, $json, $imported]);
    }

    public function payload(string $name): string|false
    {
        $name = $this->key($name);
        $stmt = $this->pdo->prepare('SELECT payload FROM inkorg_side_doc WHERE tenant_id = ? AND name = ?');
        $stmt->execute([flow_tenant_param(), $name]);
        $payload = $stmt->fetchColumn();

        return $payload === false ? false : (string) $payload;
    }

    /**
     * @return array{payload: string, imported: int}|null
     */
    public function row(string $name): ?array
    {
        $name = $this->key($name);
        $stmt = $this->pdo->prepare('SELECT payload, imported FROM inkorg_side_doc WHERE tenant_id = ? AND name = ?');
        $stmt->execute([flow_tenant_param(), $name]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        return [
            'payload' => (string) ($row['payload'] ?? ''),
            'imported' => (int) ($row['imported'] ?? 0),
        ];
    }

    public function flagImported(string $name): bool
    {
        $name = $this->key($name);
        if ($this->isMysql()) {
            $this->pdo->prepare('INSERT IGNORE INTO inkorg_side_flag (tenant_id, name, imported) VALUES (' . flow_tenant_sql_id() . ', ?, 0)')->execute([$name]);
            $stmt = $this->pdo->prepare('SELECT imported FROM inkorg_side_flag WHERE tenant_id = ? AND name = ? FOR UPDATE');
        } else {
            $stmt = $this->pdo->prepare('SELECT imported FROM inkorg_side_flag WHERE tenant_id = ? AND name = ?');
        }
        $stmt->execute([flow_tenant_param(), $name]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            $this->pdo->prepare('INSERT INTO inkorg_side_flag (tenant_id, name, imported) VALUES (' . flow_tenant_sql_id() . ', ?, 0)')->execute([$name]);

            return false;
        }

        return (int) $value === 1;
    }

    public function flagSet(string $name): void
    {
        $name = $this->key($name);
        $insert = 'INSERT INTO inkorg_side_flag (tenant_id, name, imported) VALUES (' . flow_tenant_sql_id() . ', ?, 1)';
        $sql = $this->isMysql()
            ? $insert . ' ON DUPLICATE KEY UPDATE imported = VALUES(imported)'
            : $insert . ' ON CONFLICT(name) DO UPDATE SET imported = excluded.imported';
        flow_tenant_upsert($this->pdo, 'inkorg_side_flag', ['name' => $name], $insert, $sql, [$name]);
    }

    /** @return list<string> */
    public function correctionLines(): array
    {
        $out = [];
        $stmt = flow_tenant_query($this->pdo, 'SELECT line FROM inkorg_side_correction WHERE tenant_id = ?');
        foreach ($stmt as $dbRow) {
            if (is_array($dbRow)) {
                $out[] = (string) ($dbRow['line'] ?? '');
            }
        }

        return $out;
    }

    public function insertCorrection(string $line): void
    {
        $this->pdo->prepare('INSERT INTO inkorg_side_correction (tenant_id, line) VALUES (' . flow_tenant_sql_id() . ', ?)')->execute([$line]);
    }
}
