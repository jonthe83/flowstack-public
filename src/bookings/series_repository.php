<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * All SQL för återkommande bokningar (booking_series, booking_series_exceptions). Varje fråga börjar med
 * tenant_id = ? från flow_tenant_param(), aldrig från indata. Serier raderas aldrig: status 'cancelled' döljer dem.
 * Ingen kod här skickar något utåt (se tests/bokning_serie_inga_utskick_test.php).
 */
final class FlowBookingSeriesRepository
{
    /** Kolumner i booking_series som domänen får skriva (vitlista, aldrig indata). */
    public const SERIES_COLUMNS = [
        'status', 'freq', 'interval_n', 'weekdays', 'anchor_date', 'start_time', 'end_time', 'end_kind', 'end_count',
        'until_date', 'seq_offset', 'split_from', 'customer_id', 'contact_id', 'customer_name', 'heading', 'email',
        'phone', 'address', 'notes', 'assignee', 'assignees', 'company', 'job_type', 'created_by', 'created_at', 'updated_at',
    ];

    /** Innehållsfält som ett undantag kan överskriva (NULL = ärv från serien). */
    public const EXCEPTION_FIELDS = ['customer_name', 'contact_id', 'email', 'phone', 'address', 'notes', 'assignee', 'assignees', 'job_type'];

    private const SELECT_SERIES = 'id, status, freq, interval_n, weekdays, anchor_date, start_time, end_time, end_kind, end_count, until_date, seq_offset, split_from, customer_id, contact_id, customer_name, heading, email, phone, address, notes, assignee, assignees, company, job_type, created_by, created_at, updated_at';
    private const SELECT_EXC = 'id, series_id, occ_date, kind, starts_at, ends_at, customer_name, contact_id, email, phone, address, notes, assignee, assignees, job_type, updated_at';

    public function __construct(private PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function tenant(): int
    {
        return flow_tenant_param();
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    /** Skapar tabellerna när appen får (flow_schema_ddl_allowed). Deployen kör schemat annars. */
    public function ensure(): void
    {
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_booking_series_tables($this->pdo, $this->driver());
        }
    }

    /**
     * Aktiva serier som kan ha en gång i datumfönstret (Y-m-d). Tabell saknas eller databasfel: inga serier,
     * så kalendern ser ut som förut.
     *
     * @return list<array<string, mixed>>
     */
    public function activeInWindow(string $fromDate, string $toDate): array
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT ' . self::SELECT_SERIES . ' FROM booking_series WHERE tenant_id = ? AND status = ? AND anchor_date <= ?'
                . ' AND (until_date IS NULL OR until_date >= ?) ORDER BY anchor_date DESC, id DESC' . flow_sql_limit_clause(1000)
            );
            $st->execute([$this->tenant(), 'active', $toDate, $fromDate]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $st = $this->pdo->prepare('SELECT ' . self::SELECT_SERIES . ' FROM booking_series WHERE tenant_id = ? AND id = ?');
            $st->execute([$this->tenant(), $id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Undantag för givna serier med ursprungsdatum i intervallet.
     *
     * @param list<int> $seriesIds
     * @return array<int, array<string, array<string, mixed>>> series_id => occ_date => rad
     */
    public function exceptionsFor(array $seriesIds, string $fromDate, string $toDate): array
    {
        $seriesIds = array_values(array_unique(array_filter(array_map('intval', $seriesIds), static fn(int $i): bool => $i > 0)));
        if ($seriesIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($seriesIds), '?'));
        try {
            $st = $this->pdo->prepare(
                'SELECT ' . self::SELECT_EXC . ' FROM booking_series_exceptions WHERE tenant_id = ? AND series_id IN (' . $in . ')'
                . ' AND occ_date >= ? AND occ_date <= ?' . flow_sql_limit_clause(5000)
            );
            $st->execute(array_merge([$this->tenant()], $seriesIds, [$fromDate, $toDate]));
        } catch (PDOException) {
            return [];
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['series_id']][(string) $row['occ_date']] = $row;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function exception(int $seriesId, string $occDate): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::SELECT_EXC . ' FROM booking_series_exceptions WHERE tenant_id = ? AND series_id = ? AND occ_date = ?');
        $st->execute([$this->tenant(), $seriesId, $occDate]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    public function insertSeries(array $data): int
    {
        $cols = [];
        $vals = [];
        foreach (self::SERIES_COLUMNS as $col) {
            if (array_key_exists($col, $data)) {
                $cols[] = $col;
                $vals[] = $data[$col];
            }
        }
        $colList = implode(', ', $cols);
        $marks = implode(', ', array_fill(0, count($cols), '?'));
        $tid = flow_tenant_sql_id();
        $sql = "INSERT INTO booking_series (tenant_id, {$colList}) VALUES ({$tid}, {$marks})";
        $this->pdo->prepare($sql)->execute($vals);

        return (int) $this->pdo->lastInsertId(); // egna AUTO_INCREMENT-tabeller, som contact_notes
    }

    /** @param array<string, mixed> $fields */
    public function updateSeries(int $id, array $fields): void
    {
        $sets = [];
        $vals = [];
        foreach (self::SERIES_COLUMNS as $col) {
            if (array_key_exists($col, $fields)) {
                $sets[] = $col . ' = ?';
                $vals[] = $fields[$col];
            }
        }
        if ($sets === []) {
            return;
        }
        $vals[] = $this->tenant();
        $vals[] = $id;
        $setList = implode(', ', $sets);
        $sql = "UPDATE booking_series SET {$setList} WHERE tenant_id = ? AND id = ?";
        $this->pdo->prepare($sql)->execute($vals);
    }

    /**
     * Skapar eller uppdaterar undantaget för en gång. Bara de givna fälten skrivs (övriga behåller sitt värde).
     *
     * @param array<string, mixed> $fields kind, starts_at, ends_at och EXCEPTION_FIELDS
     */
    public function upsertException(int $seriesId, string $occDate, array $fields, string $now): void
    {
        $allowed = array_merge(['kind', 'starts_at', 'ends_at'], self::EXCEPTION_FIELDS);
        $fields = array_intersect_key($fields, array_flip($allowed));
        if ($this->exception($seriesId, $occDate) === null) {
            $cols = array_keys($fields);
            $colList = $cols === [] ? '' : ', ' . implode(', ', $cols);
            $marks = str_repeat(', ?', count($cols));
            $tid = flow_tenant_sql_id();
            $sql = "INSERT INTO booking_series_exceptions (tenant_id, series_id, occ_date, updated_at{$colList}) VALUES ({$tid}, ?, ?, ?{$marks})";
            $this->pdo->prepare($sql)->execute(array_merge([$seriesId, $occDate, $now], array_values($fields)));

            return;
        }
        $sets = ['updated_at = ?'];
        $vals = [$now];
        foreach ($fields as $col => $val) {
            $sets[] = $col . ' = ?';
            $vals[] = $val;
        }
        $vals[] = $this->tenant();
        $vals[] = $seriesId;
        $vals[] = $occDate;
        $setList = implode(', ', $sets);
        $sql = "UPDATE booking_series_exceptions SET {$setList} WHERE tenant_id = ? AND series_id = ? AND occ_date = ?";
        $this->pdo->prepare($sql)->execute($vals);
    }

    /**
     * «Hela serien»: nollställer överskrivningen i de givna fälten (NULL = ärv). kind och avbokade gånger rörs inte.
     *
     * @param list<string> $cols vitlistade kolumnnamn (EXCEPTION_FIELDS, starts_at, ends_at)
     */
    public function clearExceptionFields(int $seriesId, array $cols, string $now): void
    {
        $allowed = array_merge(['starts_at', 'ends_at'], self::EXCEPTION_FIELDS);
        $cols = array_values(array_intersect($cols, $allowed));
        if ($cols === []) {
            return;
        }
        $sets = array_map(static fn(string $c): string => $c . ' = NULL', $cols);
        $setList = implode(', ', $sets);
        $sql = "UPDATE booking_series_exceptions SET {$setList}, updated_at = ? WHERE tenant_id = ? AND series_id = ? AND kind = ?";
        $this->pdo->prepare($sql)->execute([$now, $this->tenant(), $seriesId, 'changed']);
    }

    /** Delning: undantag från och med $fromDate hör till den nya serien. Inget raderas. */
    public function moveExceptions(int $fromSeries, int $toSeries, string $fromDate): void
    {
        $this->pdo->prepare('UPDATE booking_series_exceptions SET series_id = ? WHERE tenant_id = ? AND series_id = ? AND occ_date >= ?')
            ->execute([$toSeries, $this->tenant(), $fromSeries, $fromDate]);
    }

    /**
     * Seriens senare delar (delningar, rekursivt via split_from). Samma kund, högst 50 delar.
     *
     * @return list<int>
     */
    public function descendants(int $id): array
    {
        $found = [];
        $level = [$id];
        for ($depth = 0; $depth < 50 && $level !== []; $depth++) {
            $in = implode(',', array_fill(0, count($level), '?'));
            $sql = 'SELECT id FROM booking_series WHERE tenant_id = ? AND split_from IN (' . $in . ')' . flow_sql_limit_clause(50);
            $st = $this->pdo->prepare($sql);
            $st->execute(array_merge([$this->tenant()], $level));
            $level = array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $found, [$id]));
            array_push($found, ...$level);
        }

        return $found;
    }

    /**
     * Hela kedjan av delningar som serien ingår i: äldsta delen, den här och alla senare. Samma kund.
     *
     * @return list<int>
     */
    public function chain(int $id): array
    {
        $root = $id;
        for ($i = 0; $i < 50; $i++) {
            $row = $this->find($root);
            $parent = $row === null ? 0 : (int) ($row['split_from'] ?? 0);
            if ($parent <= 0 || $this->find($parent) === null) {
                break;
            }
            $root = $parent;
        }

        return array_values(array_unique(array_merge([$root], $this->descendants($root))));
    }

    /**
     * «Den här och kommande»: alla delar i kedjan som börjar efter $occ, oavsett i vilken ordning delningarna gjordes
     * (en delning mitt i en redan delad serie ger syskon, inte barn, så split_from räcker inte). Samma kund.
     *
     * @return list<array<string, mixed>> serieraderna, äldsta först
     */
    public function laterParts(int $id, string $occ): array
    {
        $ids = array_values(array_diff($this->chain($id), [$id]));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->pdo->prepare(
            'SELECT ' . self::SELECT_SERIES . ' FROM booking_series WHERE tenant_id = ? AND id IN (' . $in . ') AND anchor_date > ? ORDER BY anchor_date, id' . flow_sql_limit_clause(50)
        );
        $st->execute(array_merge([$this->tenant()], $ids, [$occ]));

        return array_values($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Antal undantagsrader för serien (test och diagnos). */
    public function exceptionCount(int $seriesId): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM booking_series_exceptions WHERE tenant_id = ? AND series_id = ?');
        $st->execute([$this->tenant(), $seriesId]);

        return (int) $st->fetchColumn();
    }
}

function flow_booking_series_repo(PDO $pdo): FlowBookingSeriesRepository
{
    return new FlowBookingSeriesRepository($pdo);
}
