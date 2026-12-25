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
 * Enda stället som kör SQL mot user_responsibility. SQLite och MySQL.
 * Etapp 12f (#446): nyckeln (tenant_id, person_id) ligger i nya tabellen user_responsibility_t. Gamla user_responsibility
 * ligger kvar orörd som läsreserv och dubbelskrivs. Tom tabell seedas av domänen, som tidigare.
 */
final class UserRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public static function mysqlSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS user_responsibility (
                person_id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                note TEXT NOT NULL,
                rules TEXT NOT NULL,
                updated_at DATETIME NOT NULL,
                updated_by VARCHAR(64) NOT NULL DEFAULT '',
                PRIMARY KEY (tenant_id, person_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function sqliteSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS user_responsibility (
                person_id TEXT NOT NULL,
                tenant_id INTEGER NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                rules TEXT NOT NULL DEFAULT '[]',
                updated_at TEXT NOT NULL,
                updated_by TEXT NOT NULL DEFAULT '',
                PRIMARY KEY (tenant_id, person_id)
            )
SQL;
    }

    public static function mysqlSchemaSqlT(): string
    {
        return str_replace('CREATE TABLE IF NOT EXISTS user_responsibility (', 'CREATE TABLE IF NOT EXISTS user_responsibility_t (', self::mysqlSchemaSql());
    }

    public static function sqliteSchemaSqlT(): string
    {
        return str_replace('CREATE TABLE IF NOT EXISTS user_responsibility (', 'CREATE TABLE IF NOT EXISTS user_responsibility_t (', self::sqliteSchemaSql());
    }

    public function ensureSchema(string $driver): void
    {
        if (flow_schema_ddl_allowed()) { // schema_ddl av: tabellerna skapas av migreringen (flow_migrate_*), inte av en förfrågan
            $this->pdo->exec($driver === 'mysql' ? self::mysqlSchemaSql() : self::sqliteSchemaSql());
            $this->pdo->exec($driver === 'mysql' ? self::mysqlSchemaSqlT() : self::sqliteSchemaSqlT());
        }
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK']) || $sapi === 'cli' || $sapi === 'phpdbg') {
            $this->copyLegacy(); // migrering, tick och CLI, inte varje sidvisning
        }
    }

    /**
     * Kopierar additivt gamla user_responsibility till user_responsibility_t, en kund i taget. Idempotent (nyckeln hoppar över
     * det som redan finns, en nyare rad i nya tabellen vinner). Bara kunder som finns i tenants. Rader med okänd kund (NULL, 0,
     * okänt id) kopieras aldrig och gissas aldrig till kund 1: de ligger kvar orörda i gamla tabellen (spärren tillåter ingen fråga utan
     * tenant_id, så de räknas inte; kända kunders rester loggas). Inget raderas.
     */
    public function copyLegacy(): void
    {
        $ignore = $this->driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $copy = $ignore . ' INTO user_responsibility_t (tenant_id, person_id, note, rules, updated_at, updated_by) '
            . 'SELECT tenant_id, person_id, note, rules, updated_at, updated_by FROM user_responsibility WHERE tenant_id = ?';
        $left = 'SELECT COUNT(*) FROM user_responsibility o WHERE o.tenant_id = ? AND NOT EXISTS '
            . '(SELECT 1 FROM user_responsibility_t n WHERE n.tenant_id = ? AND n.person_id = o.person_id)';
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return; // tenants saknas före tenant-migreringen: nästa körning tar det
        }
        foreach ($ids as $id) {
            try {
                $this->pdo->prepare($copy)->execute([(int) $id]);
                $check = $this->pdo->prepare($left);
                $check->execute([(int) $id, (int) $id]);
                $n = (int) $check->fetchColumn();
                if ($n > 0) {
                    error_log('user_responsibility: ' . $n . ' rader kunde inte kopieras till nya tabellen för kund ' . (int) $id);
                }
            } catch (PDOException $e) {
                error_log('user_responsibility: kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
            }
        }
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    public function countRows(): int
    {
        return count($this->all());
    }

    /**
     * Ny tabell först, rader som saknas där tas från gamla (samma kund). Okänd kund nekas av flow_tenant_param, aldrig kund 1.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $cols = 'SELECT person_id, note, rules, updated_at, updated_by FROM ';
        $rows = [];
        try {
            $stmt = $this->pdo->prepare($cols . 'user_responsibility_t WHERE tenant_id = ?');
            $stmt->execute([flow_tenant_param()]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $rows[(string) $r['person_id']] = $r;
            }
        } catch (PDOException $e) {
            error_log('user_responsibility_t saknas ännu, läser gamla tabellen (' . $e->getCode() . ')'); // före migreringen
        }
        $stmt = $this->pdo->prepare($cols . 'user_responsibility WHERE tenant_id = ?');
        $stmt->execute([flow_tenant_param()]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $rows[(string) $r['person_id']] ??= $r;
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    public function insert(string $personId, string $note, mixed $rules, string $at, string $by): void
    {
        $this->replace($personId, $note, $rules, $at, $by);
    }

    /**
     * Skriver ny tabell och dubbelt i gamla (äldre kod läser den). Upsert på kundens egen rad, ingen DELETE. En annan kunds
     * rad skrivs aldrig över: i nya tabellen finns ingen krock, i gamla (nyckel person_id på live) hoppas dubbelskrivningen över.
     */
    public function replace(string $personId, string $note, mixed $rules, string $at, string $by): void
    {
        $mysql = $this->driver() === 'mysql';
        $set = 'note = ' . ($mysql ? 'VALUES(note)' : 'excluded.note') . ', rules = ' . ($mysql ? 'VALUES(rules)' : 'excluded.rules')
            . ', updated_at = ' . ($mysql ? 'VALUES(updated_at)' : 'excluded.updated_at') . ', updated_by = ' . ($mysql ? 'VALUES(updated_by)' : 'excluded.updated_by');
        $params = [$personId, $note, $rules, $at, $by];
        $newOk = true;
        try {
            $this->upsertInto('user_responsibility_t', $set, $params, $mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT(tenant_id, person_id) DO UPDATE SET ');
        } catch (PDOException $e) {
            if (!flow_pdo_is_missing_table($e)) {
                throw $e; // bara «tabellen saknas» sväljs, annars kunde en sparning försvinna tyst
            }
            $newOk = false; // tabellen finns inte före migreringen: gamla bär ensam tills dess
            error_log('user_responsibility_t kunde inte skrivas (' . $e->getCode() . ')');
        }
        try {
            // Gamla nyckeln kan vara (person_id) eller (tenant_id, person_id): inget konfliktmål i SQLite.
            $this->upsertInto('user_responsibility', $set, $params, $mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT DO UPDATE SET ');
        } catch (PDOException $e) {
            if ($newOk && flow_pdo_is_duplicate($e)) {
                error_log('user_responsibility: dubbelskrivning till gamla tabellen nekades (' . $e->getCode() . ')'); // gamla nyckeln är en annan kunds
            } else {
                throw $e;
            }
        }
    }

    /** @param list<mixed> $params */
    private function upsertInto(string $table, string $set, array $params, string $conflict): void
    {
        $insert = 'INSERT INTO ' . $table . ' (tenant_id, person_id, note, rules, updated_at, updated_by) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        flow_tenant_upsert($this->pdo, $table, ['person_id' => $params[0]], $insert, $insert . $conflict . $set, $params);
    }
}
