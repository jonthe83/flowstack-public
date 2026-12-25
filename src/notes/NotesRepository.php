<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot notes och notes_state. SQLite och MySQL.
 * Nyckeln är (tenant_id, id) i nya tabellerna notes_t och notes_state_t. Gamla notes och notes_state ligger kvar orörda.
 * Kunden har migrerats när sin rad i notes_state_t (id 1) finns. Då läses och skrivs bara de nya tabellerna. Före dess läses
 * de gamla för kunden, och första skrivningen kopierar kundens rader additivt (INSERT IGNORE), markören sist. Ingen rad raderas
 * i gamla tabellerna, och en borttagen anteckning i nya tabellen kan därför aldrig komma tillbaka från de gamla.
 * Inget utskick.
 */
final class NotesRepository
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
        // flow_notes_store_driver släpper igenom fel. SQLite-SQL ska inte väljas då.
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** @return list<string> */
    public static function schemaSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS notes_t (
                tenant_id INT NOT NULL,
                id INT UNSIGNED NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (tenant_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS notes_state_t (
                tenant_id INT NOT NULL,
                id TINYINT UNSIGNED NOT NULL,
                next_id INT UNSIGNED NOT NULL,
                imported TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS notes_t (
            tenant_id INTEGER NOT NULL,
            id INTEGER NOT NULL,
            payload TEXT NOT NULL,
            PRIMARY KEY (tenant_id, id)
        )',
            'CREATE TABLE IF NOT EXISTS notes_state_t (
            tenant_id INTEGER NOT NULL,
            id INTEGER NOT NULL,
            next_id INTEGER NOT NULL,
            imported INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (tenant_id, id)
        )',
        ];
    }

    /**
     * Migreringssteget (db.php) och CLI/tick: skapar de nya tabellerna och kopierar alla kunders rader additivt.
     * Sidvisningar kör ingen DDL och ingen kopiering här; den sker vid första skrivningen per kund.
     */
    public function ensureSchema(string $driver): void
    {
        if (flow_schema_ddl_allowed()) { // schema_ddl av: tabellerna skapas av schemat, inte av en förfrågan
            $this->applySchema(self::schemaSql($driver));
        }
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK']) || $sapi === 'cli' || $sapi === 'phpdbg') {
            $this->copyLegacyAll();
        }
    }

    /** @param list<string> $statements */
    public function applySchema(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /** Kopierar varje kunds gamla rader, en kund i taget. Fel för en kund stoppar inte de andra. */
    public function copyLegacyAll(): void
    {
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return; // tenants saknas före tenant-migreringen: nästa körning tar det
        }
        foreach ($ids as $id) {
            try {
                $this->copyLegacyFor((int) $id);
            } catch (PDOException $e) {
                error_log('notes: kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är kvar
            }
        }
    }

    /**
     * Additiv kopiering av en kunds gamla rader. Görs bara en gång: när markören i notes_state_t finns används inte de gamla
     * längre, så en senare radering i nya tabellen kan inte ge tillbaka raden. Markören skrivs sist.
     */
    public function copyLegacyFor(int $tenant): void
    {
        if ($this->migratedFor($tenant)) {
            return;
        }
        $ignore = $this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $this->pdo->prepare($ignore . ' INTO notes_t (tenant_id, id, payload) SELECT tenant_id, id, payload FROM notes WHERE tenant_id = ?')
            ->execute([$tenant]);
        $this->pdo->prepare(
            $ignore . ' INTO notes_state_t (tenant_id, id, next_id, imported) SELECT ?, 1,'
            . ' COALESCE((SELECT next_id FROM notes_state WHERE tenant_id = ? AND id = 1), 1),'
            . ' COALESCE((SELECT imported FROM notes_state WHERE tenant_id = ? AND id = 1), 0)'
        )->execute([$tenant, $tenant, $tenant]);
    }

    private function migratedFor(int $tenant): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM notes_state_t WHERE tenant_id = ? AND id = 1');

            return $stmt->execute([$tenant]) && $stmt->fetchColumn() !== false;
        } catch (PDOException) {
            return false; // tabellen saknas före migreringen: läs gamla
        }
    }

    private function migrated(): bool
    {
        return $this->migratedFor(flow_tenant_param());
    }

    public function isImported(): bool
    {
        $sql = $this->migrated()
            ? 'SELECT imported FROM notes_state_t WHERE tenant_id = ? AND id = 1'
            : 'SELECT imported FROM notes_state WHERE tenant_id = ? AND id = 1';
        $stmt = $this->pdo->prepare($sql);
        $value = $stmt && $stmt->execute([flow_tenant_param()]) ? $stmt->fetchColumn() : false;

        return $value !== false && (int) $value === 1;
    }

    /** @return array{next_id:int,imported:int} */
    public function state(): array
    {
        $sql = $this->migrated()
            ? 'SELECT next_id, imported FROM notes_state_t WHERE tenant_id = ? AND id = 1'
            : 'SELECT next_id, imported FROM notes_state WHERE tenant_id = ? AND id = 1';
        $stmt = $this->pdo->prepare($sql);
        $row = $stmt && $stmt->execute([flow_tenant_param()]) ? $stmt->fetch() : false;
        if (!is_array($row)) {
            return ['next_id' => 1, 'imported' => 0];
        }
        $next = (int) ($row['next_id'] ?? 1);

        return ['next_id' => $next > 0 ? $next : 1, 'imported' => (int) ($row['imported'] ?? 0) === 1 ? 1 : 0];
    }

    /**
     * Kundens skrivningar en i taget. Ska köras först i transaktionen: låsande läsning ger ingen ögonblicksbild i InnoDB, så läsningen efteråt
     * ser det som nyss sparades. Utan låset får två samtidiga sparningar samma version (och två nya anteckningar samma id).
     */
    public function lockState(): void
    {
        if ($this->isMysql()) {
            $st = $this->pdo->prepare('SELECT next_id FROM notes_state_t WHERE tenant_id = ? AND id = 1 FOR UPDATE');
            $st->execute([flow_tenant_param()]);
            $st->fetchAll();
        }
    }

    public function putState(int $nextId, int $imported): void
    {
        $this->copyLegacyFor(flow_tenant_param());
        $tenant = flow_tenant_sql_id();
        if ($this->isMysql()) {
            $this->pdo->prepare(
                'INSERT INTO notes_state_t (tenant_id, id, next_id, imported) VALUES (' . $tenant . ', 1, ?, ?)
             ON DUPLICATE KEY UPDATE next_id = VALUES(next_id), imported = VALUES(imported)'
            )->execute([$nextId, $imported]);

            return;
        }
        $this->pdo->prepare(
            'INSERT INTO notes_state_t (tenant_id, id, next_id, imported) VALUES (' . $tenant . ', 1, ?, ?)
         ON CONFLICT(tenant_id, id) DO UPDATE SET next_id = excluded.next_id, imported = excluded.imported'
        )->execute([$nextId, $imported]);
    }

    /** @return list<array<string, mixed>> */
    public function orderedPayloads(): array
    {
        return $this->payloadRows($this->migrated()
            ? 'SELECT id, payload FROM notes_t WHERE tenant_id = ? ORDER BY id'
            : 'SELECT id, payload FROM notes WHERE tenant_id = ? ORDER BY id');
    }

    /** @return list<array<string, mixed>> */
    public function storedPayloads(): array
    {
        return $this->payloadRows($this->migrated()
            ? 'SELECT id, payload FROM notes_t WHERE tenant_id = ?'
            : 'SELECT id, payload FROM notes WHERE tenant_id = ?');
    }

    /** @return array<int, true> */
    public function idSet(): array
    {
        $have = [];
        $sql = $this->migrated() ? 'SELECT id FROM notes_t WHERE tenant_id = ?' : 'SELECT id FROM notes WHERE tenant_id = ?';
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute([flow_tenant_param()])) {
            return $have;
        }
        foreach ($stmt as $dbRow) {
            if (is_array($dbRow)) {
                $have[(int) ($dbRow['id'] ?? 0)] = true;
            }
        }

        return $have;
    }

    public function hasId(int $id): bool
    {
        $sql = $this->migrated()
            ? 'SELECT id FROM notes_t WHERE tenant_id = ? AND id = ?'
            : 'SELECT id FROM notes WHERE tenant_id = ? AND id = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn() !== false;
    }

    public function insertIgnore(int $id, string $payload): void
    {
        $this->copyLegacyFor(flow_tenant_param());
        $this->pdo->prepare(
            ($this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO notes_t (tenant_id, id, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?)'
        )->execute([$id, $payload]);
    }

    /** Upsert på kundens egen rad (tenant_id, id). En annan kunds rad med samma id påverkas aldrig. */
    public function upsert(int $id, string $payload): void
    {
        $this->copyLegacyFor(flow_tenant_param());
        $tenant = flow_tenant_sql_id();
        if ($this->isMysql()) {
            $this->pdo->prepare(
                'INSERT INTO notes_t (tenant_id, id, payload) VALUES (' . $tenant . ', ?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)'
            )->execute([$id, $payload]);

            return;
        }
        $this->pdo->prepare(
            'INSERT INTO notes_t (tenant_id, id, payload) VALUES (' . $tenant . ', ?, ?) ON CONFLICT(tenant_id, id) DO UPDATE SET payload = excluded.payload'
        )->execute([$id, $payload]);
    }

    public function deleteId(int $id): void
    {
        $this->copyLegacyFor(flow_tenant_param());
        $this->pdo->prepare('DELETE FROM notes_t WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
    }

    /** @return list<array<string, mixed>> */
    private function payloadRows(string $sql): array
    {
        $out = [];
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false || !$stmt->execute([flow_tenant_param()])) {
            return $out;
        }
        foreach ($stmt as $dbRow) {
            if (is_array($dbRow)) {
                $out[] = $dbRow;
            }
        }

        return $out;
    }
}

function flow_notes_repo(PDO $pdo): NotesRepository
{
    return NotesRepository::on($pdo);
}
