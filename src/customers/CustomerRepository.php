<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot customers. SQLite och MySQL.
 * Tabellen skapas kvar i schema/ och src/migrate/customers.php.
 * Importen i flow_mysql_import_store_json ligger kvar i db.php.
 * Inget utskick.
 */
final class CustomerRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Kundisolation: kundnamn är unikt per kund. Gamla customers har global UNIQUE (name) och rörs inte; nya customers_t har
     * UNIQUE (tenant_id, name) och bevarar id (AUTO_INCREMENT, global som förut, så bookings.customer_id fortsätter peka rätt).
     */
    public function ensureCustomersT(): void
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS customers_t (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    tenant_id INT NOT NULL,
                    name VARCHAR(191) NOT NULL,
                    created_at DATETIME NOT NULL,
                    contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (id),
                    UNIQUE KEY customers_t_tenant_name (tenant_id, name),
                    KEY customers_t_contact_id (tenant_id, contact_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS customers_t (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tenant_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    contact_id TEXT NOT NULL DEFAULT \'\'
                )'
            );
            $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS customers_t_tenant_name ON customers_t (tenant_id, name)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS customers_t_contact_id ON customers_t (tenant_id, contact_id)');
        }
        flow_sql_id_seq_ensure($this->pdo); // räknartabellen för allocateId skapas här, utanför transaktion (DDL i MySQL committar implicit)
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK']) || $sapi === 'cli' || $sapi === 'phpdbg') {
            $this->copyLegacyCustomers(); // migrering, tick och CLI, inte varje sidvisning
        }
    }

    /**
     * Kopierar additivt gamla customers (id bevaras) till customers_t, en kund i taget. Idempotent (INSERT IGNORE, en
     * nyare rad i nya tabellen vinner). Bara kunder i tenants; rader utan säkert kund-id gissas aldrig till kund 1.
     */
    public function copyLegacyCustomers(): void
    {
        $ignore = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $contact = $this->hasContactColumn();
        $copy = $ignore . ' INTO customers_t (id, tenant_id, name, created_at' . ($contact ? ', contact_id' : '') . ') '
            . 'SELECT id, tenant_id, name, created_at' . ($contact ? ', contact_id' : '') . ' FROM customers WHERE tenant_id = ?';
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return;
        }
        foreach ($ids as $id) {
            try {
                $this->pdo->prepare($copy)->execute([(int) $id]);
            } catch (PDOException $e) {
                error_log('customers: kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
            }
        }
    }

    private bool $hasT = false;

    private function hasT(): bool
    {
        if ($this->hasT) {
            return true;
        }
        try {
            return $this->hasT = flow_table_exists($this->pdo, 'customers_t');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Kundens rader (utan tenant_id): customers_t först, rader som bara finns i gamla customers (samma kund) tas därifrån.
     *
     * @param list<mixed> $args
     * @return array<int, array<string, mixed>> id => rad
     */
    private function merged(string $and = '', array $args = []): array
    {
        $out = [];
        foreach ($this->hasT() ? ['customers_t', 'customers'] : ['customers'] as $table) {
            $sql = 'SELECT * FROM ' . $table . ' WHERE tenant_id = ?' . $and;
            foreach (flow_tenant_query($this->pdo, $sql, $args)->fetchAll() as $row) {
                if (is_array($row) && !isset($out[(int) $row['id']])) {
                    $out[(int) $row['id']] = self::plain($row);
                }
            }
        }
        ksort($out);

        return $out;
    }

    /** Samma uppdatering mot båda tabellerna; gamla (reserv) får vara utan kolumnen. @param list<mixed> $args */
    private function updateBoth(string $stmt, array $args): void
    {
        if ($this->hasT()) {
            $sql = str_replace('{t}', 'customers_t', $stmt);
            $this->pdo->prepare($sql)->execute($args);
        }
        try {
            $sql = str_replace('{t}', 'customers', $stmt);
            $this->pdo->prepare($sql)->execute($args);
        } catch (PDOException $e) {
            if (!$this->hasT()) {
                throw $e;
            }
            error_log('customers: gamla tabellen kunde inte uppdateras (' . $e->getCode() . ')');
        }
    }

    public function hasContactColumn(): bool
    {
        try {
            $rows = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? $this->pdo->query('SHOW COLUMNS FROM customers')->fetchAll(PDO::FETCH_ASSOC)
                : $this->pdo->query('PRAGMA table_info(customers)')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return false;
        }
        foreach (is_array($rows) ? $rows : [] as $col) {
            if ((string) ($col['Field'] ?? $col['name'] ?? '') === 'contact_id') {
                return true;
            }
        }

        return false;
    }

    public function hasContactIndex(): bool
    {
        try {
            if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                return $this->pdo->query("SHOW INDEX FROM customers WHERE Key_name = 'customers_contact_id'")->fetch() !== false;
            }
            foreach ($this->pdo->query('PRAGMA index_list(customers)')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ((string) ($r['name'] ?? '') === 'customers_contact_id') {
                    return true;
                }
            }
        } catch (Throwable) {
        }

        return false;
    }

    public function ensureContactIndex(): void
    {
        if (!$this->hasContactColumn() || $this->hasContactIndex()) {
            return;
        }
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->pdo->exec('CREATE INDEX ' . ($mysql ? '' : 'IF NOT EXISTS ') . 'customers_contact_id ON customers (contact_id)');
    }

    public function addContactColumn(): void
    {
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->pdo->exec($mysql
            ? "ALTER TABLE customers ADD COLUMN contact_id VARCHAR(64) NOT NULL DEFAULT ''"
            : "ALTER TABLE customers ADD COLUMN contact_id TEXT NOT NULL DEFAULT ''");
    }

    /**
     * false är inte 0. Undo skulle annars ta bort contact_id fast frågan inte gick.
     */
    public function countWithContactId(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND contact_id <> ''");
        if (!$stmt instanceof PDOStatement || !$stmt->execute([flow_tenant_param()])) {
            throw new PDOException('Frågan gick inte att köra.');
        }

        return (int) $stmt->fetchColumn();
    }

    /**
     * Tar bort kolumnen bara när ingen kund har en nyckel. Annars false.
     */
    public function dropAddedContactColumn(): bool
    {
        // Fas 4: kolumnen delas av alla kunder men räkningen ser bara den aktuella. Med tenant_mode på tas den inte bort.
        if ((function_exists('flow_tenant_mode') && flow_tenant_mode()) || flow_tenant_param() !== 1) {
            return false;
        }
        if ($this->countWithContactId() !== 0) {
            return false;
        }
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($this->hasContactIndex()) {
            $this->pdo->exec($mysql ? 'DROP INDEX customers_contact_id ON customers' : 'DROP INDEX IF EXISTS customers_contact_id');
        }
        $this->pdo->exec('ALTER TABLE customers DROP COLUMN contact_id');

        return true;
    }

    /** @return array<string, mixed>|null */
    public function readMarker(string $key): ?array
    {
        try {
            $col = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : 'key';
            $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE ' . $col . ' = ?');
            $stmt->execute([$key]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed>|null $marker */
    public function writeMarker(string $key, ?array $marker): void
    {
        $col = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : 'key';
        $this->pdo->prepare('DELETE FROM settings WHERE ' . $col . ' = ?')->execute([$key]);
        if ($marker !== null) {
            $this->pdo->prepare('INSERT INTO settings (' . $col . ', value) VALUES (?, ?)')->execute([
                $key,
                (string) json_encode($marker, JSON_UNESCAPED_SLASHES),
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function planRows(bool $hasCol): array
    {
        $keep = ['id', 'name'] + ($hasCol ? [2 => 'contact_id'] : []);

        return array_values(array_map(static fn (array $r): array => array_intersect_key($r, array_flip($keep)), $this->merged(' AND id > 0')));
    }

    /** @return list<array<string, mixed>> */
    public function undoRows(): array
    {
        return array_values(array_map(static fn (array $r): array => array_intersect_key($r, ['id' => 1, 'name' => 1, 'contact_id' => 1]), $this->merged()));
    }

    /** @param array<int, string> $set */
    public function assignEmptyContacts(array $set): void
    {
        foreach ($set as $id => $contactId) {
            $this->updateBoth("UPDATE {t} SET contact_id = ? WHERE tenant_id = ? AND id = ? AND contact_id = ''", [$contactId, flow_tenant_param(), $id]);
        }
    }

    /** @param array<int, string> $restore @param array<int, string> $now */
    public function restoreContacts(array $restore, array $now): void
    {
        foreach ($restore as $id => $prev) {
            $this->updateBoth('UPDATE {t} SET contact_id = ? WHERE tenant_id = ? AND id = ? AND contact_id = ?', [$prev, flow_tenant_param(), $id, $now[$id]]);
        }
    }

    public function setContactIfEmpty(int $id, string $contactId): void
    {
        $this->updateBoth("UPDATE {t} SET contact_id = ? WHERE tenant_id = ? AND id = ? AND contact_id = ''", [$contactId, flow_tenant_param(), $id]);
    }

    /** @return array<string, mixed>|null */
    public function findByContact(string $contactId): ?array
    {
        $contactId = trim($contactId);
        if ($contactId === '') {
            return null;
        }
        if (!$this->hasContactColumn()) {
            return null;
        }
        $rows = array_values($this->merged(' AND contact_id = ? AND id > 0', [$contactId]));

        return count($rows) === 1 ? $rows[0] : null;
    }

    /** @return array<string, mixed>|null */
    public function findByName(string $name): ?array
    {
        // Nyckeln är (tenant_id, name) i customers_t: samma namn hos en annan kund är en annan rad och syns aldrig här.
        $rows = $this->merged(' AND name = ?', [$name]);

        return $rows === [] ? null : $rows[array_key_first($rows)];
    }

    /**
     * Raden som förut, utan tenant_id (kunden är redan vald).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function plain(array $row): array
    {
        unset($row['tenant_id']);

        return $row;
    }

    /**
     * Lägsta id som är fritt i både customers och customers_t, över alla kunder. tenant_guard stänger med flit en fråga mot en
     * kundtabell utan tenant_id, så ett MAX över alla rader går inte att skriva. Därför två källor:
     * 1) MySQL: AUTO_INCREMENT för båda tabellerna ur information_schema (ingen kundtabell i satsen). Den ligger över varje rad,
     *    även tenant_id NULL, 0 eller okänd, och över explicit insatta id. Statistikcachen (MySQL 8) slås av för sessionen;
     *    MariaDB cachar inte.
     * 2) Alla drivrutiner: MAX(id) per kund i tenants, plus tenant_id 0 (spärren godkänner bara en bunden tenant_id).
     * shortcut: SQLite (bara testharnessen) saknar källa 1 och ser därför inte rader med tenant_id NULL; produktion är MySQL.
     */
    private static function idFloor(PDO $tx, bool $mysql): int
    {
        $floor = 1;
        if ($mysql) {
            try {
                $tx->exec('SET SESSION information_schema_stats_expiry = 0');
            } catch (PDOException) { // MariaDB: variabeln finns inte och cachen heller
            }
            $st = $tx->prepare('SELECT COALESCE(MAX(AUTO_INCREMENT), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)');
            $st->execute(['customers', 'customers_t']);
            $floor = max($floor, (int) $st->fetchColumn());
        }
        $tenants = array_map('intval', $tx->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN));
        foreach ([0, ...$tenants] as $tenant) {
            foreach (['SELECT COALESCE(MAX(id), 0) FROM customers WHERE tenant_id = ?', 'SELECT COALESCE(MAX(id), 0) FROM customers_t WHERE tenant_id = ?'] as $sql) {
                $st = $tx->prepare($sql);
                $st->execute([$tenant]);
                $floor = max($floor, 1 + (int) $st->fetchColumn());
            }
        }

        return $floor;
    }

    /**
     * Nytt kund-id för customers_t, oberoende av deployordning och backfill. Id är globalt (bookings.customer_id pekar på det utan
     * tenant_id), så det får aldrig krocka med något id i gamla customers (vilken tenant_id som helst, även NULL/0/okänd) eller i
     * customers_t. customers_t:s egen AUTO_INCREMENT räcker inte: den börjar på 1 och vet inget om gamla rader. Därför: en
     * räknarrad i flow_id_seq (låst FOR UPDATE, serialiserar samtidiga inserts) som alltid läggs över MAX(id) i båda tabellerna
     * (alla kunder, se idFloor) + 1 och aldrig går bakåt. Ingen DDL. Returnerar 0 när customers_t saknas (då gäller gamla vägen).
     */
    public function allocateId(): int
    {
        if (!$this->hasT()) {
            return 0;
        }
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        flow_sql_id_seq_ensure($this->pdo);

        return (int) flow_pdo_transaction($this->pdo, static function (PDO $tx) use ($mysql): int {
            $floor = self::idFloor($tx, $mysql);
            $tx->prepare($mysql
                ? 'INSERT INTO flow_id_seq (name, next_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE next_id = next_id'
                : 'INSERT INTO flow_id_seq (name, next_id) VALUES (?, ?) ON CONFLICT(name) DO NOTHING')->execute(['customers_all', $floor]);
            $st = $tx->prepare('SELECT next_id FROM flow_id_seq WHERE name = ?' . ($mysql ? ' FOR UPDATE' : ''));
            $st->execute(['customers_all']);
            $id = max((int) $st->fetchColumn(), $floor);
            $tx->prepare('UPDATE flow_id_seq SET next_id = ? WHERE name = ?')->execute([$id + 1, 'customers_all']);

            return $id;
        });
    }

    /** @return array{id:int,name:string,created_at:string} */
    public function insert(string $name, string $createdAt): array
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        if (!$this->hasT()) {
            // Före migreringen finns inte customers_t: då som förut i gamla tabellen.
            $id = flow_sql_insert_id($this->pdo, 'customers', ['name', 'created_at'], [$name, $createdAt]);
            if ($id <= 0) {
                throw new RuntimeException('Kunden gick inte att spara (inget id).');
            }
        } else {
            $id = $this->allocateId();
            $this->pdo->prepare('INSERT INTO customers_t (tenant_id, id, name, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)')->execute([$id, $name, $createdAt]);
            // Spegla till gamla tabellen med samma id (äldre läsare). Id:t är fritt där (se allocateId), så en dubblett är namnnyckeln
            // (customers_name_unique, global): customers_t bär ensam. En krock på id loggas som fel, aldrig tyst.
            try {
                $this->pdo->prepare('INSERT INTO customers (tenant_id, id, name, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)')->execute([$id, $name, $createdAt]);
            } catch (PDOException $e) {
                if (!flow_pdo_is_duplicate($e)) {
                    throw $e;
                }
                // MySQL: «for key 'customers.PRIMARY'», SQLite: «customers.id». Spärren tillåter ingen fråga över alla kunder.
                $msg = $e->getMessage();
                error_log(str_contains($msg, 'PRIMARY') || str_contains($msg, 'customers.id')
                    ? 'customers: ID-KROCK vid spegling till gamla tabellen (' . $e->getCode() . ')'
                    : 'customers: spegling till gamla tabellen nekades av namnnyckeln (' . $e->getCode() . ')');
            }
        }

        return [
            'id' => $id,
            'name' => $name,
            'created_at' => $createdAt,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $limit = null, int $offset = 0): array
    {
        $limitSql = flow_sql_limit_clause($limit, $offset);
        $order = flow_driver() === 'mysql' ? 'ORDER BY name' : 'ORDER BY name COLLATE NOCASE';
        $cols = 'id, tenant_id, name, created_at' . ($this->hasContactColumn() ? ', contact_id' : '');
        if ($this->hasT()) {
            // customers_t först; rader som bara finns i gamla customers (samma kund) kommer med.
            $sql = 'SELECT * FROM (SELECT ' . $cols . ' FROM customers_t WHERE tenant_id = ? AND id > 0 UNION ALL SELECT ' . $cols
                . ' FROM customers WHERE tenant_id = ? AND id > 0 AND id NOT IN (SELECT id FROM customers_t WHERE tenant_id = ?)) c ' . $order . $limitSql;
            $rows = flow_tenant_query($this->pdo, $sql, [flow_tenant_param(), flow_tenant_param()])->fetchAll();
        } else {
            $sql = 'SELECT * FROM customers WHERE tenant_id = ? AND id > 0 ' . $order . $limitSql;
            $rows = flow_tenant_query($this->pdo, $sql)->fetchAll();
        }

        return array_map(static fn (mixed $row): mixed => is_array($row) ? self::plain($row) : $row, $rows);
    }

    public function countAll(): int
    {
        return $this->hasT() ? count($this->merged()) : flow_table_count($this->pdo, 'customers');
    }

    /** @return list<array{id:int,name:string,created_at:string}> */
    public function snapshotRows(): array
    {
        $customers = [];
        foreach ($this->merged() as $row) {
            $customers[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $customers;
    }
}

function flow_customer_repository(PDO $pdo): CustomerRepository
{
    return new CustomerRepository($pdo);
}
