<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/kontakter/AktivitetSql.php';

/**
 * Enda stället som kör SQL mot bokningstabellen, för både SQLite och MySQL.
 * Ångerraden booking_delete_undo och orderlänken booking_order_link_log
 * skrivs också här. Tabellen booking_delete_undo skapas kvar i db.php.
 * Anropare skickar värden. Frågetexten stannar här.
 */
final class FlowBookingRepository
{
    /** Mjukraderad bokning (status 'deleted') syns inte för läsare, bara för ångra. */
    private const LIVE = " AND status <> 'deleted'";

    public function __construct(private PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function driver(): string
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            return 'sqlite';
        }

        return $driver === 'mysql' ? 'mysql' : 'sqlite';
    }

    private function ident(string $name): string
    {
        if (function_exists('flow_sql_ident_ok')) {
            if (!flow_sql_ident_ok($name)) {
                throw new InvalidArgumentException('Ogiltig kolumn.');
            }

            return $name;
        }
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('Ogiltig kolumn.');
        }

        return $name;
    }

    /** @param list<string> $columns
     *  @return list<string>
     */
    private function idents(array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[] = $this->ident($column);
        }

        return $out;
    }

    /** Fas 4: aktuell kund, första parametern i varje `tenant_id = ?`. */
    private function tenant(): int
    {
        return function_exists('flow_tenant_param') ? flow_tenant_param() : 1;
    }

    /** flow_tenant_query, eller samma sak för tenant 1 när repot laddas utan db.php (fristående tester). */
    private function tq(string $sql, array $params = []): PDOStatement
    {
        if (function_exists('flow_tenant_query')) {
            return flow_tenant_query($this->pdo, $sql, $params);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([1], array_values($params)));

        return $stmt;
    }

    private static function sqlTenant(): string
    {
        return function_exists('flow_tenant_sql_id') ? flow_tenant_sql_id() : '1';
    }

    /**
     * Raden som förut, utan tenant_id (kunden är redan vald). Undo-JSON och export ser ut som före fas 4.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function plain(array $row): array
    {
        unset($row['tenant_id']);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private static function plainRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = self::plain($row);
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function raw(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $this->tq('SELECT * FROM bookings WHERE tenant_id = ? AND id = ?' . self::LIVE, [$id])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::plain($row) : null;
    }

    /** Som raw men ser också mjukraderade rader (ångra, PK-krock). @return array<string, mixed>|null */
    public function rawAny(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $this->tq('SELECT * FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::plain($row) : null;
    }

    /** @param list<int> $ids
     *  @return list<array<string, mixed>>
     */
    public function rawIn(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->tq('SELECT * FROM bookings WHERE tenant_id = ? AND id IN (' . $marks . ')' . self::LIVE, array_values($ids));

        return self::plainRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** De av bokningarna som har börjat före $before och varken är avbokade eller borttagna.
     *  @param list<int> $ids
     *  @return list<int>
     */
    public function passedIds(array $ids, string $before): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->tq('SELECT id FROM bookings WHERE tenant_id = ? AND id IN (' . $marks . ") AND starts_at < ? AND status <> 'cancelled'" . self::LIVE, [...array_values($ids), $before]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $ids
     *  @return list<array<string, mixed>>
     */
    public function warmRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $copy = function_exists('flow_copy_select') && function_exists('flow_copy_columns')
            ? flow_copy_select($this->pdo, 'bookings', flow_copy_columns('bookings'))
            : 'customer_name, email, phone, address';
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT id, customer_id, ' . $copy . ', notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at' . (self::headingPresent($this->pdo) ? ', heading' : '') . ' FROM bookings WHERE tenant_id = ? AND id IN (' . $place . ')' . self::LIVE
        );
        $stmt->execute(array_merge([$this->tenant()], array_values($ids)));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function between(string $from, string $to, ?string $company, bool $endsSort, bool $companyColumn): array
    {
        $end = function_exists('flow_sql_booking_ends_after')
            ? flow_sql_booking_ends_after($endsSort)
            : "COALESCE(NULLIF(ends_at, ''), starts_at) > ?";
        $copy = function_exists('flow_copy_select') && function_exists('flow_copy_columns')
            ? flow_copy_select($this->pdo, 'bookings', flow_copy_columns('bookings'))
            : 'customer_name, email, phone, address';
        $cols = 'id, customer_id, ' . $copy . ', notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at' . (self::headingPresent($this->pdo) ? ', heading' : '');
        if ($company !== null && $companyColumn) {
            $sql = 'SELECT ' . $cols . ' FROM bookings WHERE tenant_id = ? AND company = ? AND status = ? AND starts_at < ? AND ' . $end . ' ORDER BY starts_at ASC';
            $params = [$this->tenant(), $company, 'booked', $to, $from];
        } else {
            $sql = 'SELECT ' . $cols . ' FROM bookings WHERE tenant_id = ? AND status = ? AND starts_at < ? AND ' . $end . ' ORDER BY starts_at ASC';
            $params = [$this->tenant(), 'booked', $to, $from];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Bokningar som kan överlappa [$from, $to) (förfilter för kalenderloggen; PHP avgör exakt).
     *
     * @return list<int>
     */
    public function idsOverlapping(string $from, string $to): array
    {
        $stmt = $this->tq('SELECT id FROM bookings WHERE tenant_id = ? AND starts_at < ? AND (starts_at >= ? OR ends_at > ?)', [$to, $from, $from]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Globalt sök (Sök-sidan): bokningar vars kund, e-post eller adress innehåller texten ($like är redan escapad med '!' och omgiven av %). Kopiekolumner som tagits bort hoppas över.
     *
     * @return list<array<string, mixed>> id, customer_name, address, job_type, starts_at
     */
    public function search(string $like, int $limit): array
    {
        $cols = $this->searchCols();
        if ($cols === []) {
            return [];
        }
        $parts = array_map(static fn (string $c): string => $c . " LIKE ? ESCAPE '!'", $cols);

        return $this->tq(
            'SELECT id, ' . $this->searchSelect($cols) . ', job_type, starts_at, contact_id FROM bookings WHERE tenant_id = ?' . self::LIVE . ' AND (' . implode(' OR ', $parts) . ') ORDER BY starts_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit))),
            array_fill(0, count($cols), $like)
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Senaste bokningarna (ej raderade) för vikt sökning i PHP. Högst $scan rader. Ingen textfiltrering i SQL.
     *
     * @return list<array<string, mixed>> id, customer_name, email, address, job_type, starts_at, contact_id
     */
    public function recentForSearch(int $scan): array
    {
        $cols = $this->searchCols();
        if ($cols === []) {
            return [];
        }

        return $this->tq(
            'SELECT id, ' . $this->searchSelect($cols) . ', job_type, starts_at, contact_id FROM bookings WHERE tenant_id = ?' . self::LIVE . ' ORDER BY starts_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(1000, $scan)))
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Finns mötesrubriken (kolumnen heading)? Saknas den tills migreringen kört läses och skrivs den inte. Cachas per anslutning. */
    public static function headingPresent(PDO $pdo): bool
    {
        $store = flow_pdo_cache('booking_heading');
        if (isset($store[$pdo])) {
            return (bool) $store[$pdo];
        }
        $found = false;
        try {
            $rows = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? $pdo->query('SHOW COLUMNS FROM `bookings`')->fetchAll(PDO::FETCH_ASSOC)
                : $pdo->query('PRAGMA table_info(bookings)')->fetchAll(PDO::FETCH_ASSOC);
            foreach (is_array($rows) ? $rows : [] as $col) {
                if (is_array($col) && (string) ($col['Field'] ?? $col['name'] ?? '') === 'heading') {
                    $found = true;
                }
            }
        } catch (Throwable) {
            return false;
        }
        $store[$pdo] = $found;

        return $found;
    }

    /** Sökbara kopiekolumner som finns kvar. */
    private function searchCols(): array
    {
        return array_values(array_filter(['customer_name', 'email', 'address'], fn (string $c): bool => flow_copy_column_present($this->pdo, 'bookings', $c)));
    }

    /** SELECT-lista för sökkolumnerna. Saknad kolumn blir tom sträng. */
    private function searchSelect(array $cols): string
    {
        $out = [];
        foreach (['customer_name', 'email', 'address'] as $c) {
            $out[] = in_array($c, $cols, true) ? $c : "'' AS " . $c;
        }

        return implode(', ', $out);
    }

    /** @return list<array<string, mixed>> */
    public function createdBetween(string $from, string $to): array
    {
        $stmt = $this->tq(
            'SELECT * FROM bookings WHERE tenant_id = ? AND status = ? AND created_at >= ? AND created_at < ? ORDER BY created_at ASC',
            ['booked', $from, $to]
        );

        return self::plainRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string, mixed>> */
    public function updatedBetween(string $from, string $to, ?string $startsFrom = null): array
    {
        // Parametrar i ordning: status, from, to, startsFrom. startsFrom gör att urvalet bara tar kommande bokningar.
        $sql = 'SELECT * FROM bookings WHERE tenant_id = ? AND status = ? AND updated_at >= ? AND updated_at < ?';
        $params = ['booked', $from, $to];
        if ($startsFrom !== null) {
            $sql .= ' AND starts_at >= ?';
            $params[] = $startsFrom;
        }
        $stmt = $this->tq($sql . ' ORDER BY updated_at ASC', $params);

        return self::plainRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string, mixed>> */
    public function listAll(?int $limit, int $offset): array
    {
        $tail = function_exists('flow_sql_limit_clause') ? flow_sql_limit_clause($limit, $offset) : '';

        return self::plainRows($this->tq('SELECT * FROM bookings WHERE tenant_id = ? AND id > 0' . self::LIVE . ' ORDER BY id ASC' . $tail)->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Samma UNION och ORDER BY som tidigare. Likadana tidsstämplar
     * avgörs av databasen, inte av en sortering i PHP.
     *
     * @return list<string>
     */
    public function recentAssignees(int $limit): array
    {
        $limit = max(1, min(20, $limit));
        if (!class_exists(ReminderRepository::class, false)) {
            require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
        }
        $sql = 'SELECT assignee FROM (
            SELECT assignee, updated_at FROM bookings WHERE tenant_id = ? AND assignee <> \'\'
            UNION ALL
            ' . ReminderRepository::statement('rfed2105215') . '
        ) t GROUP BY assignee ORDER BY MAX(updated_at) DESC LIMIT ' . $limit;
        $rows = $this->tq($sql, [$this->tenant()])->fetchAll(PDO::FETCH_ASSOC); // bokningar och påminnelser: tenant var
        $names = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $names[] = (string) ($row['assignee'] ?? '');
        }

        return array_values(array_filter($names));
    }

    /** @param list<string> $columns
     *  @param list<mixed> $params
     */
    public function insertAuto(array $columns, array $params): int
    {
        return flow_sql_insert_id($this->pdo, 'bookings', $columns, $params);
    }

    /** Mjuk radering: raden finns kvar med status 'deleted' och döljs för alla läsare. */
    public function softDelete(int $id, string $now): int
    {
        $stmt = $this->pdo->prepare('UPDATE bookings SET status = ?, updated_at = ? WHERE tenant_id = ? AND id = ?' . self::LIVE);
        $stmt->execute(['deleted', $now, $this->tenant(), $id]);

        return $stmt->rowCount();
    }

    /** Ångra en mjuk radering: tillbaka till $status. 0 när raden inte är mjukraderad. */
    public function undelete(int $id, string $status, ?string $updatedAt): int
    {
        $status = $status === '' || $status === 'deleted' ? 'booked' : $status;
        $sql = $updatedAt !== null
            ? 'UPDATE bookings SET status = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND status = ?'
            : 'UPDATE bookings SET status = ? WHERE tenant_id = ? AND id = ? AND status = ?';
        $params = $updatedAt !== null ? [$status, $updatedAt, $this->tenant(), $id, 'deleted'] : [$status, $this->tenant(), $id, 'deleted'];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function lockRead(int $id, string $driver): ?array
    {
        if ($driver !== 'mysql') {
            $this->tq('UPDATE bookings SET updated_at = updated_at WHERE tenant_id = ? AND id = ?', [$id]);
        }
        $sql = 'SELECT * FROM bookings WHERE tenant_id = ? AND id = ?' . self::LIVE . ($driver === 'mysql' ? ' FOR UPDATE' : '');
        $row = $this->tq($sql, [$id])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::plain($row) : null;
    }

    /** @param array<string, mixed> $sets */
    public function patch(int $id, array $sets, mixed $expected): void
    {
        $parts = [];
        $params = [];
        foreach ($sets as $col => $value) {
            $parts[] = $this->ident((string) $col) . ' = ?';
            $params[] = $value;
        }
        $params[] = $this->tenant();
        $params[] = $id;
        $set = implode(', ', $parts);
        if ($expected === null) {
            $sql = 'UPDATE bookings SET ' . $set . ' WHERE tenant_id = ? AND id = ? AND updated_at IS NULL';
        } else {
            $sql = 'UPDATE bookings SET ' . $set . ' WHERE tenant_id = ? AND id = ? AND updated_at = ?';
            $params[] = $expected;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    /** @return list<array<string, mixed>> */
    public function debugDay(string $toSql, string $fromSql, bool $endsSort): array
    {
        $end = function_exists('flow_sql_booking_ends_after')
            ? flow_sql_booking_ends_after($endsSort)
            : "COALESCE(NULLIF(ends_at, ''), starts_at) > ?";
        $copy = function_exists('flow_copy_select') && function_exists('flow_copy_columns')
            ? flow_copy_select($this->pdo, 'bookings', flow_copy_columns('bookings'))
            : 'customer_name, email, phone, address';
        $stmt = $this->pdo->prepare(
            'SELECT id, customer_id, ' . $copy . ', notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at
             FROM bookings
             WHERE tenant_id = ?' . self::LIVE . ' AND starts_at < ? AND ' . $end . '
             ORDER BY starts_at ASC
             LIMIT 400'
        );
        $stmt->execute([$this->tenant(), $toSql, $fromSql]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function hasColumn(string $column, string $driver): bool
    {
        $this->ident($column);
        if ($driver === 'mysql') {
            $stmt = $this->pdo->query('SHOW COLUMNS FROM bookings LIKE ' . $this->pdo->quote($column));

            return $stmt instanceof PDOStatement && $stmt->fetch() !== false;
        }
        $stmt = $this->pdo->query('PRAGMA table_info(bookings)');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
            if (is_array($col) && (string) ($col['name'] ?? '') === $column) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function columnNames(): array
    {
        $names = [];
        if ($this->driver() === 'mysql') {
            $rows = $this->pdo->query('SHOW COLUMNS FROM `bookings`');
            foreach ($rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
                $names[] = (string) ($col['Field'] ?? '');
            }
        } else {
            $rows = $this->pdo->query('PRAGMA table_info(bookings)');
            foreach ($rows ? $rows->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
                $names[] = (string) ($col['name'] ?? '');
            }
        }
        $out = [];
        foreach ($names as $name) {
            if ($name !== '' && (!function_exists('flow_sql_ident_ok') || flow_sql_ident_ok($name))) {
                $out[] = $name;
            }
        }

        return $out;
    }

    public function exists(int $id): bool
    {
        return $this->tq('SELECT 1 FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetchColumn() !== false;
    }

    public function touchUpdatedAt(int $id): void
    {
        $this->tq('UPDATE bookings SET updated_at = updated_at WHERE tenant_id = ? AND id = ?', [$id]);
    }

    /** @param list<string> $names
     *  @param list<mixed> $params
     */
    public function insertNamed(array $names, array $params): void
    {
        $names = $this->idents($names);
        // Fas 4: raden hör alltid till aktuell kund. En tenant_id i indata (gammal ångerrad, kopia) används aldrig.
        $keep = array_keys(array_filter($names, static fn (string $name): bool => strtolower($name) !== 'tenant_id'));
        $names = array_values(array_intersect_key($names, array_flip($keep)));
        $params = array_values(array_intersect_key(array_values($params), array_flip($keep)));
        $marks = implode(', ', array_fill(0, count($names), '?'));
        $list = implode(', ', $names);
        $sqlText = 'INSERT INTO bookings (tenant_id, ' . $list . ') VALUES (' . self::sqlTenant() . ', ' . $marks . ')';
        $this->pdo->prepare($sqlText)->execute($params);
    }

    /** @param array<string, mixed> $row */
    public function insertExplicit(array $row): void
    {
        $names = [];
        $params = [];
        foreach ($row as $col => $value) {
            $names[] = $this->ident((string) $col);
            $params[] = $value;
        }
        if ($names === []) {
            return;
        }
        $this->insertNamed($names, $params);
    }

    /** @return array{id:int,starts_at:string,ends_at:string}|null */
    public function idTimes(int $id): ?array
    {
        $row = $this->tq('SELECT id, starts_at, ends_at FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'starts_at' => (string) ($row['starts_at'] ?? ''),
            'ends_at' => (string) ($row['ends_at'] ?? ''),
        ];
    }

    public function backfillEndsSort(): void
    {
        $this->tq(
            "UPDATE bookings SET ends_sort = CASE WHEN ends_at IS NULL OR ends_at = '' THEN starts_at ELSE ends_at END"
            . " WHERE tenant_id = ? AND (ends_sort IS NULL OR ends_sort = '')"
        );
    }

    /** @return list<array<string, mixed>> */
    public function nonCanonCompanies(): array
    {
        $stmt = $this->tq("SELECT id, company FROM bookings WHERE tenant_id = ? AND (company IS NULL OR company NOT IN ('hq', 'branch'))");
        $rows = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function setCompany(int $id, string $company): void
    {
        $this->pdo->prepare('UPDATE bookings SET company = ? WHERE tenant_id = ? AND id = ?')->execute([$company, $this->tenant(), $id]);
    }

    /** @return list<int> */
    public function allIds(): array
    {
        $ids = [];
        foreach ($this->tq('SELECT id FROM bookings WHERE tenant_id = ?') as $row) {
            $ids[] = (int) (is_array($row) ? ($row['id'] ?? 0) : $row);
        }

        return $ids;
    }

    public function setContactIfEmpty(int $id, string $contactId): void
    {
        $this->pdo->prepare("UPDATE bookings SET contact_id = ? WHERE tenant_id = ? AND id = ? AND (contact_id IS NULL OR contact_id = '')")->execute([$contactId, $this->tenant(), $id]);
    }

    public function clearContact(int $id): void
    {
        $this->tq('UPDATE bookings SET contact_id = NULL WHERE tenant_id = ? AND id = ?', [$id]);
    }

    public function setContact(int $id, string $contactId): void
    {
        $this->pdo->prepare('UPDATE bookings SET contact_id = ? WHERE tenant_id = ? AND id = ?')->execute([$contactId, $this->tenant(), $id]);
    }

    public function bumpAutoIncrement(int $next): void
    {
        $this->pdo->exec('ALTER TABLE bookings AUTO_INCREMENT = ' . $next);
    }

    /** @return array{type:string,found:bool} */
    public function jobTypeColumn(): array
    {
        $stmt = $this->pdo->query("SHOW COLUMNS FROM bookings LIKE 'job_type'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($col)) {
            return ['found' => false, 'type' => ''];
        }

        return ['found' => true, 'type' => strtolower((string) ($col['Type'] ?? ''))];
    }

    public function widenJobType(): void
    {
        $this->pdo->exec('ALTER TABLE bookings MODIFY job_type VARCHAR(64) DEFAULT NULL');
    }

    /** @param array<string, string> $wanted */
    public function ensureColumns(array $wanted, string $driver, bool $force = false): void
    {
        flow_ensure_table_columns($this->pdo, 'bookings', $wanted, $driver, $force);
    }

    public function createCompanyStatusIndex(string $driver): void
    {
        $sql = $driver === 'mysql'
            ? 'CREATE INDEX bookings_company_status_starts ON bookings (company, status, starts_at)'
            : 'CREATE INDEX IF NOT EXISTS bookings_company_status_starts ON bookings (company, status, starts_at)';
        if (function_exists('flow_list_index_create')) {
            flow_list_index_create($this->pdo, $sql);

            return;
        }
        $this->pdo->exec($sql);
    }

    public function companyOf(int $id): ?string
    {
        $value = $this->tq('SELECT company FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * Antal levande bokningar per kontakt för de givna id:na (samma villkor som countForContact).
     *
     * @param list<string> $ids
     * @return array<string,int>
     */
    public function countsForContacts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, COUNT(*) AS n FROM bookings WHERE tenant_id = ? AND contact_id IN (' . $in . ')' . self::LIVE . ' GROUP BY contact_id';
        $rows = $this->tq($sql, $ids)->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['contact_id']] = (int) $r['n'];
        }

        return $out;
    }

    /** Som countsForContacts men avbokade räknas inte heller (CRM-relation). */
    public function countsActiveForContacts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, COUNT(*) AS n FROM bookings WHERE tenant_id = ? AND contact_id IN (' . $in . ") AND status NOT IN ('deleted', 'cancelled') GROUP BY contact_id";
        $out = [];
        foreach ($this->tq($sql, $ids)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (int) $r['n'];
        }

        return $out;
    }

    /** Bokningar som räknas som kontakt: inte raderade, inte avbokade. */
    private const CONTACT_STATUS = " AND status NOT IN ('deleted', 'cancelled')";

    /**
     * Senaste bokningstid per kontakt som redan har varit ($now, Y-m-d H:i:s): en framtida bokning är ingen kontakt än. En fråga för alla id.
     *
     * @param list<string> $ids
     * @return array<string,string> kontakt-id => starts_at
     */
    public function lastStartForContacts(array $ids, string $now): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, MAX(starts_at) AS last_at FROM bookings WHERE tenant_id = ? AND contact_id IN (' . $in . ') AND starts_at <= ?' . self::CONTACT_STATUS . ' GROUP BY contact_id';
        $out = [];
        foreach ($this->tq($sql, array_merge($ids, [$now]))->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (string) $r['last_at'];
        }

        return $out;
    }

    /**
     * Underfråga: kontakter med en bokning från $from till $now (Y-m-d H:i:s). Okorrelerad, eget tenant-villkor, aldrig NULL-id.
     *
     * @return array{sql:string,args:list<mixed>}
     */
    public function pastContactsSql(string $from, string $now): array
    {
        return [
            'sql' => 'SELECT ' . FlowKontaktAktivitetSql::contactIdExpr($this->pdo) . " FROM bookings WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND starts_at >= ? AND starts_at <= ?" . self::CONTACT_STATUS,
            'args' => [$this->tenant(), $from, $now],
        ];
    }

    /**
     * Tidslinjen: kontaktens bokningar (även kommande), nyast först, högst $limit (1..50). Raderade syns inte, avbokade syns med sin status.
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return list<array<string,mixed>> id, ev_at, status, job_type, assignee
     */
    public function timelineRowsForContact(string $contactId, ?array $cursor, int $limit): array
    {
        $cur = FlowKontaktAktivitetSql::cursorWhere('starts_at', 'id', $cursor, true);
        $sql = 'SELECT id, starts_at AS ev_at, status, job_type, assignee FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE
            . $cur['sql'] . ' ORDER BY starts_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit)));

        return array_values($this->tq($sql, array_merge([$contactId], $cur['args']))->fetchAll(PDO::FETCH_ASSOC));
    }

    public function countForContact(string $contactId): int
    {
        return (int) $this->tq('SELECT COUNT(*) FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE, [$contactId])->fetchColumn();
    }

    public function count(): int
    {
        return (int) $this->tq('SELECT COUNT(*) FROM bookings WHERE tenant_id = ?')->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function allOrdered(): array
    {
        return self::plainRows($this->tq('SELECT * FROM bookings WHERE tenant_id = ? ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<int> */
    public function idsForContact(string $contactId, int $limit = 0): array
    {
        $sql = 'SELECT id FROM bookings WHERE tenant_id = ? AND contact_id = ? ORDER BY id';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $stmt = $this->tq($sql, [$contactId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<array{customer_id:int,contact_id:string}> */
    public function contactPairs(): array
    {
        $rows = [];
        foreach ($this->tq("SELECT customer_id, contact_id FROM bookings WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'customer_id' => (int) ($row['customer_id'] ?? 0),
                'contact_id' => trim((string) ($row['contact_id'] ?? '')),
            ];
        }

        return $rows;
    }

    public function lockCustomerKey(bool $on, bool $ok = true): void
    {
        $mysql = $this->driver() === 'mysql';
        if ($on) {
            $this->pdo->exec($mysql ? 'LOCK TABLES customers WRITE, bookings READ, settings WRITE' : 'BEGIN IMMEDIATE');

            return;
        }
        $this->pdo->exec($mysql ? 'UNLOCK TABLES' : ($ok ? 'COMMIT' : 'ROLLBACK'));
    }

    /** @return list<string> */
    public function activeContactIdsSince(string $since): array
    {
        $stmt = $this->tq("SELECT contact_id FROM bookings WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND starts_at >= ?" . self::LIVE, [$since]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $id = trim((string) $value);
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<int> */
    public function reminderIds(): array
    {
        $ids = [];
        $stmt = $this->tq('SELECT reminder_id FROM bookings WHERE tenant_id = ? AND reminder_id > 0');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $id = (int) (is_array($row) ? ($row['reminder_id'] ?? 0) : 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<array{id:int,reminder_id:int}> */
    public function reminderLinks(): array
    {
        $rows = [];
        $stmt = $this->tq('SELECT id, reminder_id FROM bookings WHERE tenant_id = ? AND reminder_id > 0');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'id' => (int) ($row['id'] ?? 0),
                'reminder_id' => (int) ($row['reminder_id'] ?? 0),
            ];
        }

        return $rows;
    }

    public function repointReminder(int $id, int $from, int $to): int
    {
        $stmt = $this->pdo->prepare('UPDATE bookings SET reminder_id = ? WHERE tenant_id = ? AND id = ? AND reminder_id = ?');
        $stmt->execute([$to, $this->tenant(), $id, $from]);

        return $stmt->rowCount();
    }

    public function reminderIdOf(int $id): int
    {
        return (int) $this->tq('SELECT reminder_id FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetchColumn();
    }

    public function idMatches(int $id): bool
    {
        return (int) $this->tq('SELECT id FROM bookings WHERE tenant_id = ? AND id = ?', [$id])->fetchColumn() === $id;
    }

    /** @param list<string> $cols
     *  @return array<string, mixed>|null
     */
    public function firstByReminder(array $cols, int $reminderId): ?array
    {
        $cols = $this->idents($cols);
        $stmt = $this->tq('SELECT ' . implode(', ', $cols) . ' FROM bookings WHERE tenant_id = ? AND reminder_id = ?' . self::LIVE . ' ORDER BY id ASC LIMIT 1', [$reminderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $cols
     *  @return array<string, mixed>|null
     */
    public function selectId(array $cols, int $id): ?array
    {
        $cols = $this->idents($cols);
        $stmt = $this->tq('SELECT ' . implode(', ', $cols) . ' FROM bookings WHERE tenant_id = ? AND id = ?' . self::LIVE, [$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $cols
     *  @return list<array<string, mixed>>
     */
    public function forContacts(array $contactIds, array $cols): array
    {
        if ($contactIds === []) {
            return [];
        }
        $cols = $this->idents($cols);
        $marks = implode(', ', array_fill(0, count($contactIds), '?'));
        $stmt = $this->tq('SELECT ' . implode(', ', $cols) . ' FROM bookings WHERE tenant_id = ? AND contact_id IN (' . $marks . ')' . self::LIVE, array_values($contactIds));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function forContactSchedule(string $contactId, bool $withOrder): array
    {
        $sql = $withOrder
            ? 'SELECT id, starts_at, order_id FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE
            : 'SELECT id, starts_at FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE;
        $stmt = $this->tq($sql, [$contactId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function setOrderIfEmpty(int $id, int $orderId): int
    {
        $stmt = $this->pdo->prepare("UPDATE bookings SET order_id = ? WHERE tenant_id = ? AND id = ? AND (order_id IS NULL OR order_id = '' OR order_id = 0)");
        $stmt->execute([$orderId, $this->tenant(), $id]);

        return $stmt->rowCount();
    }

    public function clearOrder(int $id, int $orderId): void
    {
        $this->tq('UPDATE bookings SET order_id = NULL WHERE tenant_id = ? AND id = ? AND order_id = ?', [$id, $orderId]);
    }

    public function releaseOrder(int $id, int $orderId): int
    {
        return $this->tq('UPDATE bookings SET order_id = NULL WHERE tenant_id = ? AND id = ? AND order_id = ?', [$id, $orderId])->rowCount();
    }

    /** Revision för sidcachen (src/view_cache.php): antal, senaste ändring och högsta id. Alla bokningar, även avbokade och raderade. Bara läsning. */
    public function viewStamp(): string
    {
        $row = $this->tq('SELECT COUNT(*), IFNULL(MAX(updated_at), \'\'), IFNULL(MAX(id), 0) FROM bookings WHERE tenant_id = ?')->fetch(PDO::FETCH_NUM);

        return is_array($row) ? implode('|', array_map(static fn ($v): string => (string) $v, $row)) : '0';
    }

    /** @param list<string> $ids
     *  @return list<array{contact_id:string,n:int,u:string}>
     */
    public function groupedByContacts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->tq('SELECT contact_id, COUNT(*) AS n, MAX(updated_at) AS u FROM bookings WHERE tenant_id = ? AND contact_id IN (' . $marks . ')' . self::LIVE . ' GROUP BY contact_id', array_values($ids));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'contact_id' => (string) ($row['contact_id'] ?? ''),
                'n' => (int) ($row['n'] ?? 0),
                'u' => (string) ($row['u'] ?? ''),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function moduleRows(string $contactId, int $limit = 0): array
    {
        $sql = 'SELECT id, starts_at, status FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE . ' ORDER BY starts_at DESC, id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $stmt = $this->tq($sql, [$contactId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Bokningar som en affär pekar på (deal_links). Tenant först, bundna id, borttagna syns inte. Med $contactId måste
     * bokningen ha just den kontakten (kontrollen vid koppling). Läsning, fel ger tomt. En bokning är en rad, aldrig en serieförekomst.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>> id, starts_at, status, contact_id
     */
    public function rowsForDealLinks(array $ids, ?string $contactId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT id, starts_at, status, contact_id FROM bookings WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            . ($contactId !== null ? ' AND contact_id = ?' : '') . self::LIVE;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $ids, $contactId !== null ? [$contactId] : []));

            return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public function detailedForContact(string $contactId, int $limit): array
    {
        $limit = max(1, $limit);
        $copy = function_exists('flow_copy_select') && function_exists('flow_copy_columns')
            ? flow_copy_select($this->pdo, 'bookings', flow_copy_columns('bookings'))
            : 'customer_name, email, phone, address';
        $stmt = $this->pdo->prepare(
            'SELECT id, customer_id, ' . $copy . ', notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE . ' ORDER BY starts_at DESC, id DESC LIMIT ' . $limit
        );
        $stmt->execute([$this->tenant(), $contactId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Kontorets kontakt-id. Bokningsdelarna går inte att lyfta ur UNION utan att
     * ändra ordning och träffar, så hela den befintliga frågan körs här.
     *
     * @return list<string>
     */
    public function officeBookSameSql(): string
    {
        return 'SELECT contact_id FROM bookings WHERE tenant_id = ? AND company = ? AND contact_id <> \'\'' . self::LIVE;
    }

    public function officeBookOtherSql(): string
    {
        return 'SELECT contact_id FROM bookings WHERE tenant_id = ? AND contact_id <> \'\' AND company <> \'\' AND company <> ?' . self::LIVE;
    }

    public function officeContactSql(): string
    {
        if (!function_exists('flow_contacts_repo')) {
            require_once dirname(__DIR__) . '/contacts/ContactRepository.php';
        }
        if (!function_exists('flow_reminder_sql')) {
            require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
        }
        if (!function_exists('flow_order_repository')) {
            require_once dirname(__DIR__) . '/orders/OrderRepository.php';
        }
        $contacts = flow_contacts_repo($this->pdo);
        $orders = flow_order_repository();

        return $contacts->officeCompanyIdSql() . '
            UNION
            ' . flow_reminder_sql('roffice1') . '
            UNION
            ' . $this->officeBookSameSql() . '
            UNION
            ' . $orders->officePurchaseSql() . '
            UNION
            ' . $contacts->officeEmptyUnlinkedSql() . '
                ' . flow_reminder_sql('roffice2') . '
                UNION
                ' . $this->officeBookOtherSql() . '
                UNION
                ' . $orders->officePurchaseOtherSql() . '
            )';
    }

    /**
     * Parametrar till officeContactSql(), i ordning: kontakt-, påminnelse-, boknings- och orderdelarna börjar med tenant (fas 4), resten är kontoret.
     *
     * @return list<int|string>
     */
    public function officeContactArgs(string $office): array
    {
        $tenant = $this->tenant();

        return [$tenant, $office, $tenant, $office, $tenant, $office, $tenant, $office, $tenant, $tenant, $office, $tenant, $office, $tenant, $office];
    }

    /** @param list<string> $select
     *  @param list<string> $where
     *  @param list<mixed> $args
     *  @return list<array<string, mixed>>
     */
    public function stateHits(array $select, array $where, array $args): array
    {
        $select = $this->idents($select);
        $list = implode(', ', $select);
        $any = implode(' OR ', $where);
        $stmt = $this->tq('SELECT ' . $list . ' FROM bookings WHERE tenant_id = ?' . self::LIVE . ' AND (' . $any . ') LIMIT 20', $args);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function byOrder(string $select, int $orderId): array
    {
        $stmt = $this->tq('SELECT ' . $select . ' FROM bookings WHERE tenant_id = ? AND order_id = ?' . self::LIVE . ' LIMIT 20', [$orderId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function oneSelected(string $select, int $id): ?array
    {
        $stmt = $this->tq('SELECT ' . $select . ' FROM bookings WHERE tenant_id = ? AND id = ?' . self::LIVE, [$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function ensureIsolationProbeTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS bookings (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            contact_id TEXT NOT NULL DEFAULT \'\'
        )'
        );
    }

    public function isolationInsert(string $id, string $contactId): void
    {
        $this->pdo->prepare('INSERT INTO bookings (tenant_id, id, contact_id) VALUES (' . self::sqlTenant() . ', ?, ?)')->execute([$id, $contactId]);
    }

    /** @return list<array<string, mixed>> */
    public function isolationBaselineRows(): array
    {
        if (!function_exists('flow_contacts_repo')) {
            require_once dirname(__DIR__) . '/contacts/ContactRepository.php';
        }
        if (!class_exists(ReminderRepository::class, false)) {
            require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
        }
        if (!function_exists('flow_order_repository')) {
            require_once dirname(__DIR__) . '/orders/OrderRepository.php';
        }
        $stmt = $this->pdo->prepare('SELECT reminders.id, reminders.contact_id, bookings.id, '
            . 'purchases.id FROM ('
            . ReminderRepository::statement('risojoin')
            . ') reminders '
            . flow_contacts_repo($this->pdo)->isolationContactsJoinSql()
            . ' JOIN bookings ON bookings.contact_id = contacts.id AND bookings.tenant_id = ? JOIN ('
            . flow_order_repository()->isolationProbeSql()
            . ') purchases ON purchases.contact_id = contacts.id');

        $tenant = function_exists('flow_tenant_param') ? flow_tenant_param() : 1;

        return $stmt && $stmt->execute([$tenant, $tenant, $tenant, $tenant]) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []; // påminnelser, kontakter, bokningar, ordrar
    }

    public function insertDeleteUndo(string $undoId, string $createdAt, int $bookingId, string $bookingJson, string $calendarLogJson): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO booking_delete_undo (tenant_id, undo_id, created_at, booking_id, booking_json, calendar_log_json) VALUES (' . self::sqlTenant() . ', ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$undoId, $createdAt, $bookingId, $bookingJson, $calendarLogJson]);
    }

    public function deleteOpenUndo(string $undoId): void
    {
        $this->tq('DELETE FROM booking_delete_undo WHERE tenant_id = ? AND undo_id = ? AND undone_at IS NULL', [$undoId]);
    }

    /** @return array<string, mixed>|null */
    public function readDeleteUndo(string $undoId): ?array
    {
        $stmt = $this->tq(
            'SELECT undo_id, booking_id, booking_json, calendar_log_json, undone_at FROM booking_delete_undo WHERE tenant_id = ? AND undo_id = ? ORDER BY id LIMIT 1',
            [$undoId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markDeleteUndo(string $undoId, string $now): int
    {
        $mark = $this->pdo->prepare('UPDATE booking_delete_undo SET undone_at = ? WHERE tenant_id = ? AND undo_id = ? AND undone_at IS NULL');
        $mark->execute([$now, $this->tenant(), $undoId]);

        return $mark->rowCount();
    }

    /**
     * Höjer bara räknaren för bookings när den återställda raden ligger
     * på eller över nästa id. Saknas tabellen händer inget.
     */
    public function bumpIdSeq(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            return;
        }
        if ($driver === 'mysql') {
            $stmt = $this->pdo->query("SHOW TABLES LIKE 'flow_id_seq'");
            $exists = $stmt !== false && $stmt->fetchColumn() !== false;
        } else {
            $stmt = $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'flow_id_seq'");
            $exists = $stmt !== false && (bool) $stmt->fetchColumn();
        }
        if (!$exists) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT next_id FROM flow_id_seq WHERE name = ?');
        $stmt->execute(['bookings']);
        $next = $stmt->fetchColumn();
        if ($next === false || (int) $next > $id) {
            return;
        }
        $this->pdo->prepare('UPDATE flow_id_seq SET next_id = ? WHERE name = ?')->execute([$id + 1, 'bookings']);
    }

    public function ensureOrderLinkLog(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS booking_order_link_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                undo_id VARCHAR(64) NOT NULL,
                booking_id INT NOT NULL,
                order_id INT NOT NULL,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY booking_order_link_undo (undo_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            flow_ensure_tenant_indexes($this->pdo, 'mysql', ['booking_order_link_log']);

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_order_link_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            undo_id TEXT NOT NULL,
            booking_id INTEGER NOT NULL,
            order_id INTEGER NOT NULL,
            undone INTEGER NOT NULL DEFAULT 0
        )'
        );
        flow_ensure_tenant_indexes($this->pdo, 'sqlite', ['booking_order_link_log']);
    }

    public function insertOrderLink(string $undoId, int $bookingId, int $orderId): void
    {
        $this->pdo->prepare('INSERT INTO booking_order_link_log (tenant_id, undo_id, booking_id, order_id, undone) VALUES (' . self::sqlTenant() . ', ?, ?, ?, 0)')
            ->execute([$undoId, $bookingId, $orderId]);
    }

    /** @return list<mixed> */
    public function openOrderLinks(string $undoId): array
    {
        $stmt = $this->tq('SELECT booking_id, order_id FROM booking_order_link_log WHERE tenant_id = ? AND undo_id = ? AND undone = 0', [$undoId]);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public function markOrderLinkUndone(string $undoId, int $bookingId): void
    {
        $this->tq('UPDATE booking_order_link_log SET undone = 1 WHERE tenant_id = ? AND undo_id = ? AND booking_id = ? AND undone = 0', [$undoId, $bookingId]);
    }

    /**
     * Instrumentpanelen: bokade bokningar per vecka (veckostart 0..3) och framåt från $tomorrowStart.
     * Null när tabellen inte går att läsa.
     *
     * @param list<string> $weekStarts fyra måndagar
     * @return array{n_week0:int,n_week1:int,n_week2:int,n_ahead:int}|null
     */
    public function dashboardWeekCounts(array $weekStarts, string $tomorrowStart): ?array
    {
        $sql = 'SELECT COALESCE(SUM(CASE WHEN starts_at >= ? AND starts_at < ? THEN 1 ELSE 0 END), 0) AS n_week0,'
            . ' COALESCE(SUM(CASE WHEN starts_at >= ? AND starts_at < ? THEN 1 ELSE 0 END), 0) AS n_week1,'
            . ' COALESCE(SUM(CASE WHEN starts_at >= ? AND starts_at < ? THEN 1 ELSE 0 END), 0) AS n_week2,'
            . ' COALESCE(SUM(CASE WHEN starts_at >= ? THEN 1 ELSE 0 END), 0) AS n_ahead'
            . ' FROM bookings WHERE tenant_id = ? AND status = ? AND starts_at >= ?';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                $weekStarts[0], $weekStarts[1], $weekStarts[1], $weekStarts[2], $weekStarts[2], $weekStarts[3],
                $tomorrowStart, flow_tenant_param(), 'booked', $weekStarts[0],
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }

        return array_map(static fn (mixed $v): int => (int) $v, $row);
    }

    /**
     * Kundkortet: kontaktens bokningar, äldst först. Faller tillbaka på färre kolumner när job_type/assignee saknas.
     *
     * @return list<array<string, mixed>>
     */
    public function kundkortRowsForContact(int|string $tenant, string $contactId): array
    {
        foreach ([
            'SELECT id, starts_at, status, job_type, assignee FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE . ' ORDER BY starts_at ASC, id ASC',
            'SELECT id, starts_at, status FROM bookings WHERE tenant_id = ? AND contact_id = ?' . self::LIVE . ' ORDER BY starts_at ASC, id ASC',
        ] as $sql) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$tenant, $contactId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                return is_array($rows) ? $rows : [];
            } catch (Throwable) {
            }
        }

        return [];
    }

    /**
     * Läsmätning (Super Flow Admin → Mätning): id för bokningar som slutat före $idag (YYYY-MM-DD).
     * Tar tenant explicit, kör bara SELECT.
     *
     * @return list<int>
     */
    public function idsEndedBefore(int $tenant, string $idag): array
    {
        $s = $this->pdo->prepare('SELECT id FROM bookings WHERE tenant_id = ? AND ends_at < ?');
        $s->execute([$tenant, $idag . ' 00:00:00']);

        return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }
}

function flow_booking_repository(PDO $pdo): FlowBookingRepository
{
    return new FlowBookingRepository($pdo);
}


function flow_bookings_product_contact_select(): string
{
    // Två parametrar: tenant och produkt (fas 4).
    return "SELECT contact_id FROM bookings WHERE tenant_id = ? AND job_type = ? AND contact_id IS NOT NULL AND contact_id != '' AND status <> 'deleted'";
}


function flow_calendar_sql_fold_expr(string $driver, string $expr): string
{
    $fn = $driver === 'mysql' ? 'LOWER' : 'lower';
    $rep = $driver === 'mysql' ? 'REPLACE' : 'replace';
    $out = $expr;
    foreach (['Å' => 'å', 'Ä' => 'ä', 'Ö' => 'ö', 'Ø' => 'ø', 'Æ' => 'æ', 'É' => 'é', 'Ü' => 'ü'] as $from => $to) {
        $out = $rep . '(' . $out . ', ' . flow_calendar_sql_string_lit($from) . ', ' . flow_calendar_sql_string_lit($to) . ')';
    }
    $out = $fn . '(' . $out . ')';
    foreach (['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'ø' => 'o', 'æ' => 'ae', 'é' => 'e', 'ü' => 'u'] as $from => $to) {
        $out = $rep . '(' . $out . ', ' . flow_calendar_sql_string_lit($from) . ', ' . flow_calendar_sql_string_lit($to) . ')';
    }

    return $out;
}

function flow_calendar_sql_string_lit(string $value): string
{
    return "'" . str_replace("'", "''", $value) . "'";
}

function flow_calendar_sql_digits_expr(string $driver, string $expr): string
{
    $rep = $driver === 'mysql' ? 'REPLACE' : 'replace';
    $out = 'IFNULL(' . $expr . ", '')";
    if ($driver === 'mysql') {
        // Samma explicita kollation som haystacken (fel 1270 vid blandad kollation i REPLACE); literaler och bunden parameter är coercible.
        $out = 'CONVERT(' . $out . ' USING utf8mb4) COLLATE utf8mb4_swedish_ci';
    }
    foreach ([' ', '-', '+', '(', ')', '.', '/'] as $ch) {
        $out = $rep . '(' . $out . ', ' . flow_calendar_sql_string_lit($ch) . ", '')";
    }

    return $out;
}

function flow_calendar_sql_job_label_expr(string $driver): string
{
    // Kundens jobb (src/job_types.php): nycklarna är a-z0-9_ och sökorden går genom literalen, så inget kan bryta ut ur SQL:en.
    $case = 'CASE job_type';
    foreach (flow_job_config() as $key => $job) {
        $case .= ' WHEN ' . flow_calendar_sql_string_lit($key) . ' THEN ' . flow_calendar_sql_string_lit((string) $job['search']);
    }

    return $case . " ELSE IFNULL(job_type, '') END";
}


function flow_calendar_sql_hay_expr(string $driver, bool $withOrderId, ?PDO $pdo = null): string
{
    $job = flow_calendar_sql_job_label_expr($driver);
    // Borttagen kopiekolumn (contacts.drop_customer_fields) blir NULL, som i flow_copy_select. Finns den: samma SQL som förr.
    $col = static fn (string $name): string => $pdo instanceof PDO && !flow_copy_column_present($pdo, 'bookings', $name) ? 'NULL' : $name;
    $customer = $col('customer_name');
    $address = $col('address');
    $email = $col('email');
    $phone = $col('phone');
    if ($driver === 'mysql') {
        $parts = "CONCAT_WS(' ', {$customer}, {$address}, {$email}, {$phone}, notes, job_type, assignee, " . $job;
        if ($withOrderId) {
            $parts .= ", CAST(order_id AS CHAR)";
        }
        // Kolumnerna kan ha olika implicit kollation i drift; då blir CONCAT_WS utf8mb4_bin/NONE och REPLACE fäller 1270 (fel 1746).
        $parts = 'CONVERT(' . $parts . ') USING utf8mb4) COLLATE utf8mb4_swedish_ci';
    } else {
        $parts = "IFNULL({$customer}, '') || ' ' || IFNULL({$address}, '') || ' ' || IFNULL({$email}, '') || ' ' || IFNULL({$phone}, '') || ' ' || IFNULL(notes, '') || ' ' || IFNULL(job_type, '') || ' ' || IFNULL(assignee, '') || ' ' || " . $job;
        if ($withOrderId) {
            $parts .= " || ' ' || IFNULL(CAST(order_id AS TEXT), '')";
        }
    }

    return flow_calendar_sql_fold_expr($driver, $parts);
}


/**
 * @param array{fold:string,digits:string} $needle
 * @return list<array<string, mixed>>
 */
function flow_calendar_search_bookings_sql(FlowPdoStore $store, array $needle, string $company, int $fetch, string $cut): array
{
    $pdo = $store->pdo();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $withOrder = false;
    if (function_exists('flow_bookings_link_has_column')) {
        $withOrder = flow_bookings_link_has_column($pdo, 'order_id');
    }
    $hay = flow_calendar_sql_hay_expr($driver, $withOrder, $pdo);
    $digitsExpr = flow_calendar_sql_digits_expr($driver, flow_copy_column_present($pdo, 'bookings', 'phone') ? 'phone' : 'NULL');
    $mode = function_exists('flow_booking_query_mode') ? flow_booking_query_mode($pdo) : ['company' => false];
    $cols = 'id, customer_id, ' . flow_copy_select($pdo, 'bookings', flow_copy_columns('bookings')) . ', notes, assignee, assignees, company, job_type, starts_at, ends_at, status, contact_id, created_at, updated_at';
    if ($withOrder) {
        $cols .= ', order_id';
    }
    $where = ['status = ?'];
    $params = [flow_tenant_param(), 'booked'];
    if ($company !== '' && !empty($mode['company'])) {
        $where[] = 'company = ?';
        $params[] = $company;
    }
    $or = [];
    if ($needle['fold'] !== '') {
        $instr = $driver === 'mysql' ? 'INSTR' : 'instr';
        $or[] = $instr . '(' . $hay . ', ?) > 0';
        $params[] = $needle['fold'];
    }
    if ($needle['digits'] !== '' && strlen($needle['digits']) >= 3) {
        $instr = $driver === 'mysql' ? 'INSTR' : 'instr';
        $or[] = $instr . '(' . $digitsExpr . ', ?) > 0';
        $params[] = $needle['digits'];
    }
    if ($or === []) {
        return [];
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
    $sql = 'SELECT ' . $cols . ' FROM bookings WHERE tenant_id = ? AND ' . implode(' AND ', $where)
        . ' ORDER BY CASE WHEN starts_at >= ? THEN 0 ELSE 1 END ASC'
        . ', CASE WHEN starts_at >= ? THEN starts_at END ASC'
        . ', CASE WHEN starts_at < ? THEN starts_at END DESC'
        . ', id ASC LIMIT ' . (int) $fetch;
    $params[] = $cut;
    $params[] = $cut;
    $params[] = $cut;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $booking = flow_hydrate_booking($row);
        if ($withOrder && (int) ($row['order_id'] ?? 0) > 0) {
            $booking['order_id'] = (int) $row['order_id'];
        }
        if (function_exists('flow_booking_company') && flow_booking_company($booking) !== $company) {
            continue;
        }
        if (!flow_calendar_search_row_match($booking, $needle['fold'], $needle['digits'])) {
            continue;
        }
        $rows[] = $booking;
    }

    return $rows;
}
