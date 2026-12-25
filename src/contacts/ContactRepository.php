<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Enda stället som kör SQL mot contacts, contact_emails och inkorg_contacts.
 * SQLite och MySQL. Anropare skickar kolumner och villkor, inte tabellnamn i egen SQL.
 */
final class ContactRepository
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
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function probeTable(string $table): bool
    {
        try {
            flow_table_probe($this->pdo, $this->table($table));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function installCoreTables(string $driver): void
    {
        foreach ($this->coreTableSql($driver) as $sql) {
            $this->pdo->exec($sql);
        }
        if (function_exists('flow_ensure_tenant_indexes')) {
            flow_ensure_tenant_indexes($this->pdo, $driver, ['inkorg_contacts']); // fas 4: tabellen kan skapas efter migreringen
        }
        if ($driver === 'mysql') {
            return;
        }
        if (!function_exists('flow_list_index_create')) {
            return;
        }
        foreach ($this->sqliteBootstrapIndexSql() as $sql) {
            flow_list_index_create($this->pdo, $sql);
        }
    }

    /** @param list<string>|null $only */
    public function ensureDeclaredIndexes(string $driver, ?array $only = null): void
    {
        if (!function_exists('flow_existing_index_names') || !function_exists('flow_list_index_create')) {
            return;
        }
        foreach ($this->declaredIndexSql() as $table => $indexes) {
            $have = flow_existing_index_names($this->pdo, $table, $driver);
            foreach ($indexes as $name => $sql) {
                if ($only !== null && !in_array($name, $only, true)) {
                    continue;
                }
                if (!in_array($name, $have, true)) {
                    flow_list_index_create($this->pdo, $sql);
                }
            }
        }
    }

    /** @return array<string, string> */
    public static function secondaryIndexSpecs(): array
    {
        return [
            'contacts_email2' => 'contacts (email2)',
            'contacts_email3' => 'contacts (email3)',
        ];
    }

    /** @return array<string, string> */
    public static function searchPrefixSpecs(string $driver): array
    {
        return $driver === 'mysql'
            ? [
                'contacts_email_prefix' => 'contacts (owner_email(64))',
                'contacts_phone_prefix' => 'contacts (owner_phone(16))',
            ]
            : [
                'contacts_email_prefix' => 'contacts (owner_email)',
                'contacts_phone_prefix' => 'contacts (owner_phone)',
            ];
    }

    public function createContactEmailsTable(string $driver): void
    {
        $this->pdo->exec($driver === 'mysql'
            ? 'CREATE TABLE IF NOT EXISTS contact_emails (
                tenant_id INT NOT NULL,
                email VARCHAR(191) NOT NULL,
                contact_id VARCHAR(32) NOT NULL,
                PRIMARY KEY (tenant_id, email, contact_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            : 'CREATE TABLE IF NOT EXISTS contact_emails (
                tenant_id INTEGER NOT NULL,
                email TEXT NOT NULL,
                contact_id TEXT NOT NULL,
                PRIMARY KEY (tenant_id, email, contact_id)
            )');
    }

    public static function migrateContactsMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS contacts (
    id VARCHAR(32) NOT NULL,
    tenant_id INT NOT NULL,
    row_json LONGTEXT NOT NULL,
    street_key VARCHAR(191) NOT NULL DEFAULT '',
    postal_code VARCHAR(16) NOT NULL DEFAULT '',
    owner_email VARCHAR(191) NOT NULL DEFAULT '',
    owner_phone VARCHAR(32) NOT NULL DEFAULT '',
    owner_name_fold VARCHAR(191) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateContactsSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS contacts (
    id TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    row_json TEXT NOT NULL,
    street_key TEXT NOT NULL DEFAULT '',
    postal_code TEXT NOT NULL DEFAULT '',
    owner_email TEXT NOT NULL DEFAULT '',
    owner_phone TEXT NOT NULL DEFAULT '',
    owner_name_fold TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL;
    }

    public static function migrateInboxMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_contacts (
    id VARCHAR(64) NOT NULL,
    tenant_id INT NOT NULL,
    row_json LONGTEXT NOT NULL,
    email VARCHAR(191) NOT NULL DEFAULT '',
    mobile VARCHAR(32) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateInboxSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS inkorg_contacts (
    id TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    row_json TEXT NOT NULL,
    email TEXT NOT NULL DEFAULT '',
    mobile TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL
)
SQL;
    }

    public static function emailKeyIndexSql(string $driver): string
    {
        $name = defined('FLOW_EMAIL_KEY_INDEX') ? FLOW_EMAIL_KEY_INDEX : 'contact_emails_tenant_email_unique';

        return $driver === 'mysql'
            ? 'CREATE UNIQUE INDEX ' . $name . ' ON contact_emails (tenant_id, email)'
            : 'CREATE UNIQUE INDEX IF NOT EXISTS ' . $name . ' ON contact_emails (tenant_id, email)';
    }

    /** MySQL: ETT ALTER som byter det globala UNIQUE (email) mot UNIQUE (tenant_id, email); finns det nya redan släpps bara det gamla. */
    public static function emailKeyIndexSwapSql(string $old, string $new, bool $newExists): string
    {
        return 'ALTER TABLE contact_emails DROP INDEX ' . $old . ($newExists ? '' : ', ADD UNIQUE INDEX ' . $new . ' (tenant_id, email)');
    }

    public function emailKeyIndexExists(string $driver, string $name): bool
    {
        try {
            if ($driver === 'mysql') {
                $st = $this->pdo->prepare('SHOW INDEX FROM contact_emails WHERE Key_name = ?');
                $st->execute([$name]);

                return $st->fetch() !== false;
            }
            $st = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?");
            $st->execute([$name]);

            return $st->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    public function countDuplicateEmails(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM (SELECT email FROM contact_emails WHERE tenant_id = ? GROUP BY email HAVING COUNT(*) > 1) d');
        $stmt->execute([flow_tenant_param()]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{sql:string,args:list<string>,kind:string}
     */
    public static function searchClause(string $query, bool $useEmailTable = true): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['sql' => '', 'args' => [], 'kind' => 'empty'];
        }
        $kind = flow_kontakt_search_kind($query);
        if ($kind === 'email') {
            $span = flow_kontakt_prefix_span($query);
            if ($span !== null) {
                return [
                    'sql' => $useEmailTable
                        ? ' AND ((owner_email >= ? AND owner_email < ?) OR id IN (SELECT contact_id FROM contact_emails WHERE tenant_id = ? AND email >= ? AND email < ?))'
                        : ' AND (owner_email >= ? AND owner_email < ?)',
                    'args' => $useEmailTable
                        ? [$span['lower'], $span['upper'], flow_tenant_param(), $span['lower'], $span['upper']]
                        : [$span['lower'], $span['upper']],
                    'kind' => 'email',
                ];
            }
            $like = flow_kontakt_like_prefix($query);

            return [
                'sql' => $useEmailTable
                    ? ' AND (owner_email ' . $like['expr'] . ' OR id IN (SELECT contact_id FROM contact_emails WHERE tenant_id = ? AND email ' . $like['expr'] . '))'
                    : ' AND owner_email ' . $like['expr'],
                'args' => $useEmailTable ? [$like['pattern'], flow_tenant_param(), $like['pattern']] : [$like['pattern']],
                'kind' => 'email',
            ];
        }
        if ($kind === 'phone') {
            $prefixes = flow_kontakt_phone_prefixes($query);
            if ($prefixes !== []) {
                $parts = [];
                $args = [];
                foreach ($prefixes as $prefix) {
                    $span = flow_kontakt_prefix_span($prefix);
                    if ($span !== null) {
                        $parts[] = '(owner_phone >= ? AND owner_phone < ?)';
                        $args[] = $span['lower'];
                        $args[] = $span['upper'];
                        continue;
                    }
                    $like = flow_kontakt_like_prefix($prefix);
                    $parts[] = 'owner_phone ' . $like['expr'];
                    $args[] = $like['pattern'];
                }

                return [
                    'sql' => ' AND (' . implode(' OR ', $parts) . ')',
                    'args' => $args,
                    'kind' => 'phone',
                ];
            }
        }
        $like = '%' . flow_kontakt_like_bang($query) . '%';

        return [
            'sql' => ' AND (owner_name_fold LIKE ? ESCAPE \'!\' OR street_key LIKE ? ESCAPE \'!\' OR city_fold LIKE ? ESCAPE \'!\' OR postal_code LIKE ? ESCAPE \'!\' OR owner_email LIKE ? ESCAPE \'!\' OR owner_phone LIKE ? ESCAPE \'!\')',
            'args' => array_fill(0, 6, $like),
            'kind' => 'text',
        ];
    }

    /** Parametrar: tenant, kontor. */
    public function officeCompanyIdSql(): string
    {
        return 'SELECT id FROM contacts WHERE tenant_id = ? AND company = ?';
    }

    /** Första parametern är tenant. */
    public function officeEmptyUnlinkedSql(): string
    {
        return 'SELECT id FROM contacts WHERE tenant_id = ? AND company = \'\' AND id NOT IN (';
    }

    /** En parameter: tenant. */
    public function isolationContactsJoinSql(): string
    {
        return 'JOIN contacts ON contacts.id = reminders.contact_id AND contacts.tenant_id = ?';
    }

    public function officeUnionSql(): string
    {
        if (!function_exists('flow_booking_repository')) {
            require_once dirname(__DIR__) . '/bookings/repository.php';
        }

        return flow_booking_repository($this->pdo)->officeContactSql();
    }

    /**
     * Samma mängd som officeContactSql(), utan UNION.
     * En härledd UNION bygger hela kontorets id i en temptabell och kan spilla till disk.
     *
     * @return list<int|string>
     */
    public function officeMemberArgs(string $office): array
    {
        $tenant = function_exists('flow_tenant_param') ? flow_tenant_param() : 1;

        return [$office, $tenant, $office, $tenant, $office, $tenant, $office, $tenant, $office, $tenant, $office, $tenant, $office];
    }

    public function officeMemberSql(): string
    {
        if (!function_exists('flow_order_repository')) {
            require_once dirname(__DIR__) . '/orders/OrderRepository.php';
        }
        if (!function_exists('flow_reminder_sql')) {
            require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
        }
        $orders = flow_order_repository();
        if (!function_exists('flow_booking_repository')) {
            require_once dirname(__DIR__) . '/bookings/repository.php';
        }
        $bookings = flow_booking_repository($this->pdo);
        $bookSame = $bookings->officeBookSameSql();
        $bookOther = $bookings->officeBookOtherSql();

        return '(company = ?'
            . ' OR id IN (' . flow_reminder_sql('roffice1') . ')'
            . ' OR id IN (' . $bookSame . ')'
            . ' OR id IN (' . $orders->officePurchaseSql() . ')'
            . ' OR (company = \'\''
            . ' AND id NOT IN (' . flow_reminder_sql('roffice2') . ')'
            . ' AND id NOT IN (' . $bookOther . ')'
            . ' AND id NOT IN (' . $orders->officePurchaseOtherSql() . ')))';
    }

    /** @return array{n:int,m:string}|null */
    public function contactsStamp(): ?array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) AS n, MAX(updated_at) AS m FROM contacts WHERE tenant_id = ?');
            $stmt->execute([flow_tenant_param()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }

        return ['n' => (int) ($row['n'] ?? 0), 'm' => (string) ($row['m'] ?? '')];
    }

    /** @return array{0:int,1:string}|null */
    public function inboxStampRow(): ?array
    {
        try {
            $row = flow_tenant_query($this->pdo, 'SELECT COUNT(*), MAX(updated_at) FROM inkorg_contacts WHERE tenant_id = ?')->fetch(PDO::FETCH_NUM);
        } catch (Throwable) {
            return null;
        }

        return is_array($row) ? [(int) ($row[0] ?? 0), (string) ($row[1] ?? '')] : null;
    }

    /** @param list<string> $columns @param list<mixed> $params @return list<array<string, mixed>> */
    public function select(string $table, array $columns, string $where = '', array $params = [], string $suffix = ''): array
    {
        $sql = 'SELECT ' . $this->columnList($columns) . ' FROM ' . $this->table($table) . $this->scopedWhere($table, $where, $params);
        if ($suffix !== '') {
            $sql .= ' ' . $this->clause($suffix);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $params @return list<mixed> */
    public function selectColumn(string $table, string $column, string $where = '', array $params = [], string $suffix = ''): array
    {
        $sql = 'SELECT ' . $this->ident($column) . ' FROM ' . $this->table($table) . $this->scopedWhere($table, $where, $params);
        if ($suffix !== '') {
            $sql .= ' ' . $this->clause($suffix);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Omsättningsimporten: kontakter (id, row_json) efter cursor, i id-ordning.
     *
     * @return list<array{0:mixed,1:mixed}>
     */
    public function omsImportContactsPage(string $cursor, int $limit): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND id > ? ORDER BY id LIMIT ' . max(1, $limit), [$cursor]);

        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    /**
     * Omsättningsimporten: som omsImportContactsPage men med postnummer, ägarmejl och ägartelefon.
     *
     * @return list<array<int, mixed>>
     */
    public function omsImportContactsExportPage(string $cursor, int $limit): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, row_json, postal_code, owner_email, owner_phone FROM contacts WHERE tenant_id = ? AND id > ? ORDER BY id LIMIT ' . max(1, $limit), [$cursor]);

        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    /**
     * Omsättningsimporten: (id, row_json) för givna kontakt-id.
     *
     * @param list<string> $ids
     * @return list<array{0:mixed,1:mixed}>
     */
    public function omsImportContactRowsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND id IN (' . $marks . ')', array_values($ids));

        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    /** @param list<mixed> $params */
    public function countWhere(string $table, string $where = '', array $params = []): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->table($table) . $this->scopedWhere($table, $where, $params);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public function countContacts(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = ?');
        $stmt->execute([flow_tenant_param()]);

        return (int) $stmt->fetchColumn();
    }

    public function countInbox(): int
    {
        return (int) flow_tenant_query($this->pdo, 'SELECT COUNT(*) FROM inkorg_contacts WHERE tenant_id = ?')->fetchColumn();
    }

    /** @param list<mixed> $params @return array<string, mixed>|null */
    public function streetBuckets(string $where, array $params, bool $phpStreet = false): ?array
    {
        $filled = $this->addressFilledSql($phpStreet);
        // Gatutexten är tom eller inte. Ett CASE räcker; saknas är resten.
        if ($phpStreet) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) AS alla,
                    COALESCE(SUM(CASE WHEN ' . $filled . ' THEN 1 ELSE 0 END), 0) AS adress
                 FROM contacts WHERE tenant_id = ? AND (' . $this->clause($where) . ')'
            );
            $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $alla = (int) ($row['alla'] ?? 0);
            $adress = (int) ($row['adress'] ?? 0);

            return ['alla' => $alla, 'adress' => $adress, 'saknas' => $alla - $adress];
        }
        $empty = $this->addressEmptySql(false);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS alla,
                COALESCE(SUM(CASE WHEN ' . $filled . ' THEN 1 ELSE 0 END), 0) AS adress,
                COALESCE(SUM(CASE WHEN ' . $empty . ' THEN 1 ELSE 0 END), 0) AS saknas
             FROM contacts WHERE tenant_id = ? AND (' . $this->clause($where) . ')'
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** Adresschipet. phpStreet följer trim(street) i JSON, samma som PHP-listan. */
    public function addressFilledSql(bool $phpStreet): string
    {
        return $phpStreet ? $this->streetTextFilledSql() : "street_key <> ''";
    }

    public function addressEmptySql(bool $phpStreet): string
    {
        return $phpStreet ? $this->streetTextEmptySql() : "street_key = ''";
    }

    private function streetTextFilledSql(): string
    {
        return $this->streetPhpTrimExpr() . " <> ''";
    }

    private function streetTextEmptySql(): string
    {
        return $this->streetPhpTrimExpr() . " = ''";
    }

    /**
     * Tom efter PHP trim(): mellanslag, tab, LF, VT, CR och NUL.
     * TRIM() tar bara mellanslag. X'hh' är samma byte i MariaDB och SQLite.
     * char(0) är tom i SQLite, så NUL syns i HEX.
     */
    private function streetPhpTrimExpr(): string
    {
        $blank = 'IFNULL(' . $this->streetJsonSql() . ", '')";
        foreach ([9, 10, 11, 13, 32] as $code) {
            $blank = 'REPLACE(' . $blank . ", X'" . sprintf('%02X', $code) . "', '')";
        }

        return "REPLACE(HEX(" . $blank . "), '00', '')";
    }

    private function streetJsonSql(): string
    {
        if ($this->isMysql()) {
            // En tilldelning. Tre JSON_EXTRACT i CASE gjorde chipet långsammare än NULLIF.
            return "CASE WHEN JSON_TYPE(@flow_street := JSON_EXTRACT(row_json, '$.street')) = 'NULL' OR @flow_street IS NULL THEN NULL ELSE JSON_UNQUOTE(@flow_street) END";
        }

        return "json_extract(row_json, '$.street')";
    }

    /**
     * Distinkta trimmade värden i row_json för växelriktare och laddbox, en fråga.
     * Flest förekomster först, sedan alfabetiskt. Tomma och den öppna kontakten räknas inte.
     * shortcut: SQL läser högst 1000 rader totalt (LIMIT), PHP tar högst 500 per fält. Höj om fler fabrikat ska synas i listan.
     *
     * @return array{vaxelriktare:list<string>,laddbox:list<string>}
     */
    public function brandSuggestions(string $exceptId): array
    {
        $empty = ['vaxelriktare' => [], 'laddbox' => []];
        $inverter = $this->brandJsonExpr('$.vaxelriktare');
        $charger = $this->brandJsonExpr('$.laddbox');
        $params = [flow_tenant_param()];
        $inverterSql = "SELECT 'vaxelriktare' AS field, " . $inverter . ' AS brand FROM contacts WHERE tenant_id = ?';
        $chargerSql = "SELECT 'laddbox' AS field, " . $charger . ' AS brand FROM contacts WHERE tenant_id = ?';
        if ($exceptId !== '') {
            $inverterSql .= ' AND id <> ?';
            $chargerSql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        $params = array_merge($params, $params);
        $sql = 'SELECT field, brand, COUNT(*) AS n FROM (' . $inverterSql . ' UNION ALL ' . $chargerSql
            . ') AS brand_rows WHERE brand IS NOT NULL AND brand <> \'\' AND brand <> \'null\' GROUP BY field, brand ORDER BY field ASC, n DESC, brand ASC'
            . flow_sql_limit_clause(1000);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $grouped = ['vaxelriktare' => [], 'laddbox' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $field = (string) ($row['field'] ?? '');
            if (!isset($grouped[$field])) {
                continue;
            }
            $brand = trim((string) ($row['brand'] ?? ''));
            if ($brand === '') {
                continue;
            }
            $grouped[$field][] = ['brand' => $brand, 'n' => (int) ($row['n'] ?? 0)];
        }
        $out = $empty;
        foreach ($grouped as $field => $items) {
            usort($items, static function (array $a, array $b): int {
                if ($a['n'] !== $b['n']) {
                    return $b['n'] <=> $a['n'];
                }
                $byName = strcasecmp($a['brand'], $b['brand']);

                return $byName !== 0 ? $byName : strcmp($a['brand'], $b['brand']);
            });
            $names = [];
            foreach (array_slice($items, 0, 500) as $item) {
                $names[] = $item['brand'];
            }
            $out[$field] = $names;
        }

        return $out;
    }

    /** JSON-sökväg är en literal från brandSuggestions, aldrig indata. */
    private function brandJsonExpr(string $path): string
    {
        if ($this->isMysql()) {
            return "TRIM(JSON_UNQUOTE(JSON_EXTRACT(row_json, '" . $path . "')))";
        }

        return "trim(json_extract(row_json, '" . $path . "'))";
    }

    /**
     * Villkorsfilter. Fältet slås mot en vitlista, värdet binds. AND binder hårdare än OR.
     * Ofullständig rad (okänt fält, tomt värde, siffra på text, text på omsättning) hoppas över.
     *
     * @param list<string> $fields
     * @param list<string> $ops
     * @param list<string> $values
     * @param list<string> $joins koppling före rad 1, 2, …: eller, annars och
     * @return array{sql:string,args:list<mixed>}
     */
    public function listFilterClause(array $fields, array $ops, array $values, array $joins, string $office = ''): array
    {
        $parts = [];
        $args = [];
        $glue = [];
        $pending = 'AND';
        $n = max(count($fields), count($ops), count($values));
        for ($i = 0; $i < $n; $i++) {
            if ($i > 0) {
                $pending = trim((string) ($joins[$i - 1] ?? '')) === 'eller' ? 'OR' : 'AND';
            }
            $built = $this->filterOne((string) ($fields[$i] ?? ''), (string) ($ops[$i] ?? ''), (string) ($values[$i] ?? ''), $office);
            if ($built === null) {
                continue;
            }
            if ($parts !== []) {
                $glue[] = $pending;
            }
            $parts[] = $built['sql'];
            foreach ($built['args'] as $arg) {
                $args[] = $arg;
            }
        }
        if ($parts === []) {
            return ['sql' => '', 'args' => []];
        }
        $sql = $parts[0];
        foreach ($glue as $i => $op) {
            $sql .= ' ' . $op . ' ' . $parts[$i + 1];
        }

        return ['sql' => ' AND (' . $sql . ')', 'args' => $args];
    }

    /**
     * Sant när en villkorsrad bygger ett villkor i SQL-lagret. Rena kontroller utan databas:
     * fältet finns i vitlistan, operatorn passar fälttypen, värdet är icke-tomt och tolkas
     * (omsättning) eller är ett postnummer utan blanksteg. Används av både listFilterClause och «Aktivt».
     */
    public static function filterRowUsable(string $field, string $op, string $value): bool
    {
        $field = trim($field);
        $op = trim($op);
        $value = trim($value);
        if ($field === '' || $value === '' || !in_array($op, ['har', 'borjar', 'inte', 'gt', 'lt'], true)) {
            return false;
        }
        if ($field === 'omsattning') {
            return ($op === 'gt' || $op === 'lt') && self::filterKrOre($value) !== null;
        }
        if ($op === 'gt' || $op === 'lt') {
            return false;
        }
        $source = self::filterTextSource($field);
        if ($source['column'] === '' && $source['path'] === '') {
            return false;
        }
        if ($field === 'postal_code') {
            return str_replace(["\u{00A0}", ' '], '', $value) !== '';
        }

        return true;
    }

    /** @return array{sql:string,args:list<mixed>}|null */
    private function filterOne(string $field, string $op, string $value, string $office = ''): ?array
    {
        if (!self::filterRowUsable($field, $op, $value)) {
            return null;
        }
        $field = trim($field);
        $op = trim($op);
        $value = trim($value);
        if ($field === 'omsattning') {
            $ore = self::filterKrOre($value);
            if ($ore === null || !function_exists('flow_tenant_param')) {
                return null;
            }
            if (!function_exists('flow_table_exists') || !flow_table_exists($this->pdo, 'contact_omsattning')) {
                return ['sql' => '1 = 0', 'args' => []];
            }
            $cmp = $op === 'gt' ? '>' : '<';
            $col = match ($office) {
                'hq' => 'hq_ore',
                'branch' => 'branch_ore',
                default => 'total_ore',
            };

            return [
                'sql' => '(SELECT ' . $col . ' FROM contact_omsattning WHERE tenant_id = ? AND contact_id = contacts.id) ' . $cmp . ' ?',
                'args' => [flow_tenant_param(), $ore],
            ];
        }
        $expr = $this->filterTextExpr($field);
        if ($field === 'postal_code') {
            $value = str_replace(["\u{00A0}", ' '], '', $value);
        }
        $needle = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        $pattern = flow_kontakt_like_bang($needle);
        $pattern = $op === 'borjar' ? $pattern . '%' : '%' . $pattern . '%';
        $cmp = $op === 'inte'
            ? "COALESCE({$expr}, '') NOT LIKE ? ESCAPE '!'"
            : "{$expr} LIKE ? ESCAPE '!'";

        return ['sql' => $cmp, 'args' => [$pattern]];
    }

    /**
     * «50 000 kr», «50000:-», «50 000,-», «1 234,50», «-1 234,50» (eller «−», U+2212) → öre.
     * Med komma måste heltalsdelen vara «50000» eller tusentalsgrupperad «50.000».
     * Utan komma: exakt en punkt med 1–2 decimaler («1.5», «.5») är decimal. Annars är punkt
     * tusentalsavskiljare: «1.500» tolkas som 1 500 kr, «50.000» som 50 000 kr. Ogiltigt → null.
     */
    private static function filterKrOre(string $raw): ?int
    {
        $s = mb_strtolower(trim($raw));
        $s = (string) preg_replace('/[\s\x{00A0}\x{202F}\x{2009}\x{2007}]+/u', '', $s);
        $neg = false;
        $s = (string) preg_replace('/^[-\x{2212}]/u', '', $s, 1, $signs);
        if ($signs === 1) {
            $neg = true;
        }
        // Längre suffix först, så «kronor» hinner före «kr».
        $s = (string) preg_replace('/(kronor|sek|kr|:-|,-)\.?$/u', '', $s);
        $s = rtrim($s, '.');
        if ($s === '' || preg_match('/^[\d.,]+$/', $s) !== 1) {
            return null;
        }
        if (str_contains($s, ',')) {
            if (substr_count($s, ',') > 1) {
                return null;
            }
            [$int, $dec] = explode(',', $s, 2);
            if (preg_match('/^(\d+|\d{1,3}(\.\d{3})+)$/', $int) !== 1 || preg_match('/^\d+$/', $dec) !== 1) {
                return null;
            }
            $kr = (float) (str_replace('.', '', $int) . '.' . $dec);
        } elseif (str_contains($s, '.')) {
            if (preg_match('/^\d*\.\d{1,2}$/', $s) === 1) {
                $kr = (float) $s;
            } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s) === 1) {
                $kr = (float) str_replace('.', '', $s);
            } else {
                return null;
            }
        } else {
            if (preg_match('/^\d+$/', $s) !== 1) {
                return null;
            }
            $kr = (float) $s;
        }
        if ($neg) {
            $kr = -$kr;
        }
        $kr = max(-9.0e13, min(9.0e13, $kr));

        return (int) round($kr * 100);
    }

    /**
     * Vitlistad källa för textfält: kolumn eller JSON-sökväg. Okänt fält ger båda tomma.
     * Statisk och utan databas, så filterRowUsable kan använda den.
     *
     * @return array{column:string,path:string}
     */
    private static function filterTextSource(string $field): array
    {
        $column = match ($field) {
            'postal_code' => 'postal_code',
            'phone' => 'owner_phone',
            'email' => 'owner_email',
            default => '',
        };
        if ($column !== '') {
            return ['column' => $column, 'path' => ''];
        }
        $path = match ($field) {
            'street' => '$.street',
            'city' => '$.city',
            'fastighetsbeteckning' => '$.fastighetsbeteckning',
            'owner1' => '$.owners[0].name',
            'pnr1' => '$.owners[0].personnummer',
            'owner2' => '$.owners[1].name',
            'pnr2' => '$.owners[1].personnummer',
            'phone2' => '$.phone2',
            'email2' => '$.email2',
            'email3' => '$.email3',
            'vaxelriktare' => '$.vaxelriktare',
            'laddbox' => '$.laddbox',
            'ovrigt' => '$.ovrigt',
            default => '',
        };

        return ['column' => '', 'path' => $path];
    }

    /** SQL-uttryck för ett vitlistat textfält. Okänt fält ger tom sträng. */
    private function filterTextExpr(string $field): string
    {
        $source = self::filterTextSource($field);
        if ($source['column'] !== '') {
            return 'LOWER(' . $source['column'] . ')';
        }
        if ($source['path'] === '') {
            return '';
        }

        return 'LOWER(' . $this->brandJsonExpr($source['path']) . ')';
    }

    /**
     * Första kontakten vars övrigt innehåller nålen, i id-ordning.
     * shortcut: 40 json-träffar, höj om samma inkorgs-id ligger i fler fält än övrigt.
     */
    public function idByOvrigtNeedle(string $needle): ?string
    {
        if ($needle === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND INSTR(row_json, ?) > 0 ORDER BY id' . flow_sql_limit_clause(40)
        );
        $stmt->execute([flow_tenant_param(), $needle]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $data = json_decode((string) ($row['row_json'] ?? ''), true);
            if (is_array($data) && str_contains((string) ($data['ovrigt'] ?? ''), $needle)) {
                $id = (string) ($row['id'] ?? '');

                return $id !== '' ? $id : null;
            }
        }

        return null;
    }

    /**
     * Sidan utan att sortera row_json. Tom gata sist, samma ordning som CASE street_key = ''.
     * Över 400 rader läses i ett svep: listan ber om högst 250.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function selectPage(string $where, array $params, string $collate, int $limit, bool $phpStreet = false): array
    {
        $limit = (int) $limit;
        if ($limit > 400) {
            return $this->selectPageWide($where, $params, $collate, $limit, $phpStreet);
        }
        $ids = $this->pageIds($where, $params, $collate, $limit, $phpStreet);
        if ($ids === []) {
            return [];
        }
        $byId = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $place = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->select('contacts', ['id', 'row_json'], 'id IN (' . $place . ')', $chunk) as $row) {
                $byId[(string) ($row['id'] ?? '')] = $row;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }

        return $out;
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function selectPageWide(string $where, array $params, string $collate, int $limit, bool $phpStreet = false): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND (' . $this->clause($where) . ')'
            . $this->pageOrder($collate, $phpStreet, $where) . flow_sql_limit_clause($limit)
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $params @return list<string> */
    private function pageIds(string $where, array $params, string $collate, int $limit, bool $phpStreet = false): array
    {
        $order = ' ORDER BY sort_key' . $collate . ', sort_city' . $collate . ', id';
        $filledSql = $this->addressFilledSql($phpStreet);
        $emptySql = $this->addressEmptySql($phpStreet);
        // Läget läses ur adressvillkoret i where. street_key när sidan är ensam källa, gatutext annars.
        $mode = 'both';
        if (str_contains($where, $emptySql) && !str_contains($where, $filledSql)) {
            $mode = 'empty';
        } elseif (str_contains($where, $filledSql) && !str_contains($where, $emptySql)) {
            $mode = 'filled';
        }
        if ($mode !== 'both') {
            return $this->idQuery($where, $params, $order, $limit);
        }
        $filled = $this->idQuery($where . ' AND ' . $filledSql, $params, $order, $limit);
        if (count($filled) >= $limit) {
            return $filled;
        }

        return array_merge(
            $filled,
            $this->idQuery($where . ' AND ' . $emptySql, $params, $order, $limit - count($filled))
        );
    }

    /** @param list<mixed> $params @return list<string> */
    private function idQuery(string $where, array $params, string $order, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM contacts WHERE tenant_id = ? AND (' . $this->clause($where) . ')'
            . $order . flow_sql_limit_clause($limit)
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (string) $id;
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function pageOrder(string $collate, bool $phpStreet = false, string $where = ''): string
    {
        $tail = 'sort_key' . $collate . ', sort_city' . $collate . ', id';
        $emptySql = $this->addressEmptySql($phpStreet);
        $filledSql = $this->addressFilledSql($phpStreet);
        if ($where !== '' && (str_contains($where, $emptySql) || str_contains($where, $filledSql))) {
            return ' ORDER BY ' . $tail;
        }

        return ' ORDER BY CASE WHEN ' . $emptySql . ' THEN 1 ELSE 0 END, ' . $tail;
    }

    /** @param list<string> $columns @param list<mixed> $values */
    public function insertRow(string $table, array $columns, array $values): void
    {
        if (in_array('tenant_id', array_map('strtolower', $columns), true)) {
            throw new InvalidArgumentException('tenant_id sätts av repository.');
        }
        $cols = $this->columnList($columns);
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        if (self::tenantTable($table)) {
            $cols = 'tenant_id, ' . $cols;
            $marks = flow_tenant_sql_id() . ', ' . $marks;
        }
        $this->pdo->prepare('INSERT INTO ' . $this->table($table) . ' (' . $cols . ') VALUES (' . $marks . ')')->execute($values);
    }

    /** @param array<string, mixed> $sets @param list<mixed> $whereParams */
    public function updateRow(string $table, array $sets, string $where, array $whereParams): void
    {
        if ($sets === []) {
            return;
        }
        $parts = [];
        $params = [];
        foreach ($sets as $column => $value) {
            if (strtolower(trim((string) $column)) === 'tenant_id') {
                throw new InvalidArgumentException('tenant_id ändras inte.');
            }
            $parts[] = $this->ident((string) $column) . ' = ?';
            $params[] = $value;
        }
        $whereSql = $this->scopedWhere($table, $where, $whereParams);
        foreach ($whereParams as $value) {
            $params[] = $value;
        }
        $tenantSql = 'UPDATE ' . $this->table($table) . ' SET ' . implode(', ', $parts) . $whereSql;
        $this->pdo->prepare($tenantSql)->execute($params);
    }

    /** @param list<mixed> $params */
    public function deleteWhere(string $table, string $where, array $params): void
    {
        $tenantSql = 'DELETE FROM ' . $this->table($table) . $this->scopedWhere($table, $where, $params);
        $this->pdo->prepare($tenantSql)->execute($params);
    }

    public function deleteInbox(string $id): void
    {
        $this->pdo->prepare('DELETE FROM inkorg_contacts WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
    }

    /** Mjuk radering: raden (row_json som den ligger) och adresserna i arkivet med deleted_at och deleted_by. Uppdaterar en äldre arkivrad (återställd tidigare) i stället för att radera den. */
    public function archiveContact(string $id, string $rowJson, string $emailsJson, string $at, string $by, string $reason): void
    {
        $t = flow_tenant_param();
        $upd = $this->pdo->prepare('UPDATE contacts_deleted SET row_json = ?, emails_json = ?, deleted_at = ?, deleted_by = ?, reason = ? WHERE tenant_id = ? AND id = ?');
        $upd->execute([$rowJson, $emailsJson, $at, mb_substr($by, 0, 191), mb_substr($reason, 0, 32), $t, $id]);
        if ($upd->rowCount() > 0) {
            return;
        }
        $this->pdo->prepare('INSERT INTO contacts_deleted (tenant_id, id, row_json, emails_json, deleted_at, deleted_by, reason) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$t, $id, $rowJson, $emailsJson, $at, mb_substr($by, 0, 191), mb_substr($reason, 0, 32)]);
    }

    /** @return array<string, mixed>|null Arkivraden om kontakten är raderad (deleted_at satt). */
    public function deletedContact(string $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT id, row_json, emails_json, deleted_at, deleted_by, reason FROM contacts_deleted WHERE tenant_id = ? AND id = ? AND deleted_at IS NOT NULL AND deleted_at <> ''");
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> Raderade arkivrader för vyn Raderade, senast raderad först. */
    public function listDeleted(int $limit = 200): array
    {
        $stmt = $this->pdo->prepare("SELECT id, row_json, emails_json, deleted_at, deleted_by, reason FROM contacts_deleted WHERE tenant_id = ? AND deleted_at IS NOT NULL AND deleted_at <> '' ORDER BY deleted_at DESC, id DESC LIMIT " . max(1, $limit));
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** Ångra: nollställer deleted_at (och deleted_by). Arkivraden ligger kvar. */
    public function clearDeleted(string $id): void
    {
        $this->pdo->prepare("UPDATE contacts_deleted SET deleted_at = NULL, deleted_by = '' WHERE tenant_id = ? AND id = ?")->execute([flow_tenant_param(), $id]);
    }

    /** @param list<mixed> $values */
    public function upsertContact(bool $mysql, array $values): void
    {
        // id är primärnyckel för alla kunder (fas 4: (tenant_id, id) först när DEFAULT 1 tas bort). En upsert får aldrig
        // skriva över en annan kunds rad: finns id inte hos den här kunden blir det en vanlig INSERT, och en krock ger fel.
        $insert = 'INSERT INTO contacts (tenant_id, id, row_json, street_key, postal_code, owner_email, owner_phone, owner_name_fold, company, city_fold, sort_key, sort_city, list_ready, created_at, updated_at)
            VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)';
        if (!$this->ownsContact((string) ($values[0] ?? ''))) {
            try {
                $this->pdo->prepare($insert)->execute($values);

                return;
            } catch (PDOException $e) {
                if (!self::isDuplicate($e) || !$this->ownsContact((string) ($values[0] ?? ''))) {
                    throw $e;
                }
            }
        }
        if ($mysql) {
            $sql = $insert . '
                ON DUPLICATE KEY UPDATE row_json = VALUES(row_json), street_key = VALUES(street_key), postal_code = VALUES(postal_code),
                owner_email = VALUES(owner_email), owner_phone = VALUES(owner_phone), owner_name_fold = VALUES(owner_name_fold),
                company = VALUES(company), city_fold = VALUES(city_fold), sort_key = VALUES(sort_key), sort_city = VALUES(sort_city),
                list_ready = 1, updated_at = VALUES(updated_at)';
        } else {
            $sql = $insert . '
                ON CONFLICT(id) DO UPDATE SET row_json = excluded.row_json, street_key = excluded.street_key, postal_code = excluded.postal_code,
                owner_email = excluded.owner_email, owner_phone = excluded.owner_phone, owner_name_fold = excluded.owner_name_fold,
                company = excluded.company, city_fold = excluded.city_fold, sort_key = excluded.sort_key, sort_city = excluded.sort_city,
                list_ready = 1, updated_at = excluded.updated_at';
        }
        $this->pdo->prepare($sql)->execute($values);
    }

    /** Finns kontakten hos den här kunden? */
    public function ownsContact(string $id): bool
    {
        if ($id === '') {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM contacts WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn() !== false;
    }

    private static function isDuplicate(PDOException $e): bool
    {
        $msg = $e->getMessage();

        return (string) $e->getCode() === '23000' || str_contains($msg, 'UNIQUE constraint failed') || str_contains($msg, 'Duplicate entry');
    }

    /** @param list<mixed> $values */
    public function upsertInbox(bool $mysql, array $values): void
    {
        $insert = 'INSERT INTO inkorg_contacts (tenant_id, id, row_json, email, mobile, updated_at)
                VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE row_json = VALUES(row_json), email = VALUES(email), mobile = VALUES(mobile), updated_at = VALUES(updated_at)';
        } else {
            $sql = $insert . ' ON CONFLICT(id) DO UPDATE SET row_json = excluded.row_json, email = excluded.email, mobile = excluded.mobile, updated_at = excluded.updated_at';
        }
        $values = array_values($values);
        // Fas 4: id är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($this->pdo, 'inkorg_contacts', ['id' => (string) ($values[0] ?? '')], $insert, $sql, $values);
    }

    /** @param list<string> $emails @return list<mixed> */
    public function ownerEmailsIn(array $emails): array
    {
        return $this->columnIn('SELECT owner_email AS email FROM contacts WHERE tenant_id = ? AND owner_email IN (', $emails);
    }

    /** @param list<string> $emails @return list<mixed> */
    public function secondaryEmailsIn(string $column, array $emails): array
    {
        $column = $this->ident($column);
        if (!in_array($column, ['email2', 'email3'], true)) {
            return [];
        }

        return $this->columnIn('SELECT ' . $column . ' AS email FROM contacts WHERE tenant_id = ? AND ' . $column . ' IN (', $emails);
    }

    /** @param list<string> $emails @return list<mixed> */
    public function contactEmailsIn(array $emails): array
    {
        return $this->columnIn('SELECT email FROM contact_emails WHERE tenant_id = ? AND email IN (', $emails);
    }

    /** @return list<string> */
    public function idsByContactEmail(string $email): array
    {
        $email = trim($email);
        if ($email === '') {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT contact_id FROM contact_emails WHERE tenant_id = ? AND email = ? LIMIT 8');
        $stmt->execute([flow_tenant_param(), $email]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    public function idsByOwnerEmail(string $email): array
    {
        $email = trim($email);
        if ($email === '') {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id FROM contacts WHERE tenant_id = ? AND owner_email = ?');
        $stmt->execute([flow_tenant_param(), $email]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    public function idsBySecondaryEmail(string $column, string $email): array
    {
        $column = $this->ident($column);
        $email = trim($email);
        if (!in_array($column, ['email2', 'email3'], true) || $email === '') {
            return [];
        }
        $tenantSql = 'SELECT id FROM contacts WHERE tenant_id = ? AND ' . $column . ' = ?';
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $email]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Id på kontakter vars indexerade kolumn har exakt värdet. Alltid ORDER BY id och LIMIT 51 (50 + 1, så att anroparen ser att gränsen nåtts).
     *
     * @return list<string>
     */
    public function idsByIndexed(string $column, string $value): array
    {
        $value = trim($value);
        $sql = match ($column) {
            'owner_email' => 'SELECT id FROM contacts WHERE tenant_id = ? AND owner_email = ? ORDER BY id LIMIT 51',
            'owner_phone' => 'SELECT id FROM contacts WHERE tenant_id = ? AND owner_phone = ? ORDER BY id LIMIT 51',
            'street_key' => 'SELECT id FROM contacts WHERE tenant_id = ? AND street_key = ? ORDER BY id LIMIT 51',
            'email2' => 'SELECT id FROM contacts WHERE tenant_id = ? AND email2 = ? ORDER BY id LIMIT 51',
            'email3' => 'SELECT id FROM contacts WHERE tenant_id = ? AND email3 = ? ORDER BY id LIMIT 51',
            default => '',
        };
        if ($sql === '' || $value === '') {
            return [];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $value]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    // Exakt husnummer: nollutfyllt tal i sort_key (gatutexten), leadets nyckel, eller sparad nyckel som slutar på numret
    // (gammal nyckel med mellanslag). Rader utan nummer i gatutext och nyckel kan aldrig ge samma nyckel som ett lead med nummer.
    private const ADDRESS_FILTER = "(sort_key LIKE ? OR street_key = ? OR street_key LIKE ? OR street_key LIKE ? OR street_key LIKE ? OR street_key LIKE ?)";
    private const ADDRESS_BY_POSTAL_SQL = "SELECT id FROM contacts WHERE tenant_id = ? AND postal_code = ? AND " . self::ADDRESS_FILTER . " ORDER BY id LIMIT 51";
    private const ADDRESS_BY_CITY_NO_POSTAL_SQL = "SELECT id FROM contacts WHERE tenant_id = ? AND postal_code = '' AND city_fold LIKE ? ESCAPE '!' AND " . self::ADDRESS_FILTER . " ORDER BY id LIMIT 51";
    private const ADDRESS_BY_CITY_SQL = "SELECT id FROM contacts WHERE tenant_id = ? AND city_fold LIKE ? ESCAPE '!' AND " . self::ADDRESS_FILTER . " ORDER BY id LIMIT 51";

    /**
     * Id på kontakter vars adress kan träffa gatuprovet i flow_kontakt_find, oavsett hur kolumnen street_key är skriven
     * (gammal nyckel med mellanslag, tom nyckel). Anroparen räknar fram nyckeln ur raden och prövar träffen själv.
     * Postnummer ges: samma postnummer, eller rader utan postnummer på samma ort. Bara ort: samma ort.
     * Husnumret ska stämma exakt. Högst 51 rader per fråga (gränsen är 50, se candidateIds).
     *
     * @param list<string> $cityPrefixes ortformer (versalfria), prefix i city_fold, en fråga per form
     * @param string $streetKey leadets gatunyckel, till exempel «lingonvagen 9»
     * @return list<string>
     */
    public function idsByAddress(string $postal, array $cityPrefixes, string $number, string $streetKey = ''): array
    {
        $postal = trim($postal);
        $cityPrefixes = array_values(array_unique(array_filter(array_map('trim', $cityPrefixes), static fn (string $v): bool => $v !== '')));
        if ($number === '' || preg_match('/^\d+$/', $number) !== 1 || ($postal === '' && $cityPrefixes === [])) {
            return [];
        }
        $tok = preg_match('/^\S+ (\d+[a-zåäö])(?: |$)/u', $streetKey, $mm) === 1 ? $mm[1] : $number;
        $tail = [
            '%' . str_pad(ltrim($number, '0') === '' ? '0' : ltrim($number, '0'), 8, '0', STR_PAD_LEFT) . '%',
            $streetKey,
            '% ' . $number,
            '% ' . $number . ' %',
            '% ' . $tok, // bokstav ihopskriven med numret i gammal nyckel med mellanslag: «tall vagen 13a»
            '% ' . $tok . ' %',
        ];
        $ids = [];
        if ($postal !== '') {
            $stmt = $this->pdo->prepare(self::ADDRESS_BY_POSTAL_SQL);
            $stmt->execute(array_merge([flow_tenant_param(), $postal], $tail));
            array_push($ids, ...$this->idList($stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        foreach ($cityPrefixes as $prefix) {
            if (count($ids) > 50) {
                break;
            }
            $stmt = $this->pdo->prepare($postal !== '' ? self::ADDRESS_BY_CITY_NO_POSTAL_SQL : self::ADDRESS_BY_CITY_SQL);
            $stmt->execute(array_merge([flow_tenant_param(), str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%'], $tail));
            array_push($ids, ...$this->idList($stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** Finns rader som listbakfyllningen inte nått (list_ready = 0)? De har tomma city_fold och sort_key. */
    public function hasUnlistedRows(): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM contacts WHERE tenant_id = ? AND list_ready = 0 LIMIT 1');
        $stmt->execute([flow_tenant_param()]);

        return $stmt->fetchColumn() !== false;
    }

    /** Antal rader som listbakfyllningen inte nått. Bara en siffra, ingen kunddata. */
    public function countUnlistedRows(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = ? AND list_ready = 0');
        $stmt->execute([flow_tenant_param()]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Rader som listbakfyllningen inte nått kan inte sökas på ort eller gatutext (tomma city_fold och sort_key).
     * De som kan vara samma adress har samma postnummer eller saknar postnummer; saknar leadet postnummer tas alla. Högst 51 rader.
     *
     * @return list<string>
     */
    public function idsUnlistedByPostal(string $postal): array
    {
        $postal = trim($postal);
        if ($postal === '') {
            // Leadet saknar postnummer: flow_kontakt_find matchar också rader med postnummer på ort, så inget postnummerfilter.
            $stmt = $this->pdo->prepare('SELECT id FROM contacts WHERE tenant_id = ? AND list_ready = 0 ORDER BY id LIMIT 51');
            $stmt->execute([flow_tenant_param()]);
        } else {
            $stmt = $this->pdo->prepare("SELECT id FROM contacts WHERE tenant_id = ? AND list_ready = 0 AND (postal_code = '' OR postal_code = ?) ORDER BY id LIMIT 51");
            $stmt->execute([flow_tenant_param(), $postal]);
        }

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Id på kontakter vars row_json innehåller något av mönstren (LIKE, ! som escape, anroparen escapar).
     * Bara för det sällsynta fallet i omsättningen där adressen inte träffar: kundnummer eller personnummer
     * som inte har någon egen kolumn. Högst $limit + 1 id, så att anroparen ser att urvalet är för stort.
     *
     * Samma resultat som idsByRowJsonLikeSql, men utan att databasen går igenom alla rader med LIKE (#1411):
     * tenantens row_json läses i bitar och ett PHP-filter släpper bara igenom rader som LIKE KAN träffa
     * (superset); LIKE körs sedan på de få kandidaterna, så id och ordning bestäms alltid av SQL.
     *
     * @param list<string> $patterns
     * @return list<string>
     */
    public function idsByRowJsonLike(array $patterns, int $limit = 50): array
    {
        [$patterns, $limit] = $this->rowJsonLikeArgs($patterns, $limit);
        if ($patterns === []) {
            return [];
        }
        $regexes = self::rowJsonLikeRegexes($patterns);
        if ($regexes === null) {
            return $this->rowJsonLikeIds($patterns, $limit, []);
        }
        $candidates = [];
        $last = '';
        $scan = $this->pdo->prepare('SELECT id, row_json FROM contacts WHERE tenant_id = ? AND id > ? ORDER BY id LIMIT 500');
        do {
            $scan->execute([flow_tenant_param(), $last]);
            $rows = $scan->fetchAll(PDO::FETCH_NUM);
            foreach ($rows as [$id, $json]) {
                $last = (string) $id;
                if (self::rowJsonMayMatch((string) $json, $regexes)) {
                    $candidates[] = $last;
                }
            }
            if (count($candidates) > 500) {
                return $this->rowJsonLikeIds($patterns, $limit, []); // för grovt filter: som förut
            }
        } while (count($rows) === 500);

        return $candidates === [] ? [] : $this->rowJsonLikeIds($patterns, $limit, $candidates);
    }

    /** Den ursprungliga frågan: LIKE över alla tenantens rader. Facit för idsByRowJsonLike och reservväg. @return list<string> */
    public function idsByRowJsonLikeSql(array $patterns, int $limit = 50): array
    {
        [$patterns, $limit] = $this->rowJsonLikeArgs($patterns, $limit);

        return $patterns === [] ? [] : $this->rowJsonLikeIds($patterns, $limit, []);
    }

    /** @return array{0: list<string>, 1: int} */
    private function rowJsonLikeArgs(array $patterns, int $limit): array
    {
        $patterns = array_values(array_filter($patterns, static fn (string $p): bool => trim($p, '%') !== ''));

        return [$patterns, max(1, min(200, $limit))];
    }

    /** @param list<string> $patterns @param list<string> $onlyIds tom = alla tenantens rader @return list<string> */
    private function rowJsonLikeIds(array $patterns, int $limit, array $onlyIds): array
    {
        $where = implode(' OR ', array_fill(0, count($patterns), "row_json LIKE ? ESCAPE '!'"));
        // Bara platshållare och ett heltal i frågan; mönstren och id går som parametrar.
        $limitSql = (string) (int) ($limit + 1);
        if ($onlyIds === []) {
            $sql = 'SELECT id FROM contacts WHERE tenant_id = ? AND (' . $where . ') ORDER BY id LIMIT ' . $limitSql;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $patterns));
        } else {
            $in = implode(',', array_fill(0, count($onlyIds), '?'));
            $sql = 'SELECT id FROM contacts WHERE tenant_id = ? AND id IN (' . $in . ') AND (' . $where . ') ORDER BY id LIMIT ' . $limitSql;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $onlyIds, $patterns));
        }

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * True om någon regex (se rowJsonLikeRegexes) släpper igenom raden. Fel (ogiltig UTF-8, backtrack-gräns) ger true:
     * filtret får aldrig tappa en rad.
     *
     * @param list<array{0: string, 1: string}> $regexes
     */
    private static function rowJsonMayMatch(string $json, array $regexes): bool
    {
        if (preg_match('/[^\x09-\x0d\x20-\x7e]/', $json) === 0) {
            $hay = $json;
            $col = 0;
        } else {
            $hay = preg_replace('/[\x00-\x08\x0e-\x1f\x7f\x{80}-\x{10FFFF}]/u', "\x01", $json);
            if ($hay === null) {
                return true;
            }
            $col = 1;
        }
        foreach ($regexes as $re) {
            if (preg_match($re[$col], $hay) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Två regex per LIKE-mönster som tillsammans träffar allt LIKE kan träffa, oavsett kollation (utf8mb4_unicode_ci,
     * SQLite): LIKE jämför tecken för tecken. Bland ASCII är bara versal/gemen lika, utom styrtecknen (lika med
     * varandra), så styrtecken och allt icke-ASCII i raden får passa vilket mönstertecken som helst. [0] är för rader med
     * bara vanlig ASCII (snabb, exakt). [1] är för övriga rader efter att varje sådant tecken blivit \x01 (släpper igenom
     * \x01 för varje mönstertecken). Falska träffar rensar SQL bort efteråt. null = mönstret går inte att filtrera säkert
     * (icke-ASCII, ensamt avslutande escape).
     *
     * @param list<string> $patterns
     * @return list<array{0: string, 1: string}>|null
     */
    private static function rowJsonLikeRegexes(array $patterns): ?array
    {
        $out = [];
        foreach ($patterns as $p) {
            if (preg_match('/^[\x20-\x7e]+$/D', $p) !== 1) {
                return null;
            }
            $parts = [];
            for ($i = 0, $n = strlen($p); $i < $n; $i++) {
                $c = $p[$i];
                if ($c === '!') {
                    if ($i + 1 >= $n) {
                        return null;
                    }
                    $c = $p[++$i];
                } elseif ($c === '%') {
                    if ($parts === [] || $parts[count($parts) - 1] !== '%') {
                        $parts[] = '%';
                    }
                    continue;
                } elseif ($c === '_') {
                    $parts[] = '.';
                    continue;
                }
                $hex = sprintf('\x%02x', ord($c));
                $parts[] = [preg_quote($c, '/'), '[' . $hex . (ctype_alpha($c) ? sprintf('\x%02x', ord($c) ^ 0x20) : '') . '\x01]'];
            }
            $lead = $parts !== [] && $parts[0] === '%';
            $trail = $parts !== [] && $parts[count($parts) - 1] === '%';
            $lead && array_shift($parts);
            $trail && array_pop($parts);
            $pair = [];
            foreach ([0, 1] as $col) {
                $re = '';
                foreach ($parts as $part) {
                    $re .= is_array($part) ? $part[$col] : ($part === '%' ? '.*?' : '.');
                }
                $pair[$col] = '/' . ($lead ? '' : '\A') . $re . ($trail ? '' : '\z') . ($col === 0 ? '/si' : '/s');
            }
            $out[] = $pair;
        }

        return $out;
    }

    /** @return list<string> */
    public function idsByContactEmailLimited(string $email): array
    {
        $email = trim($email);
        if ($email === '') {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT contact_id FROM contact_emails WHERE tenant_id = ? AND email = ? ORDER BY contact_id LIMIT 51');
        $stmt->execute([flow_tenant_param(), $email]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    public function idsByStreetKey(string $streetKey, int $limit = 8): array
    {
        $streetKey = trim($streetKey);
        $limit = max(1, min(8, $limit));
        if ($streetKey === '') {
            return [];
        }
        $tenantSql = 'SELECT id FROM contacts WHERE tenant_id = ? AND street_key = ? LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $streetKey]);

        return $this->idList($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $ids @return list<array<string, mixed>> */
    public function selectSoleIds(array $ids, bool $wide): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $sql = $wide
            ? 'SELECT id, row_json, street_key, owner_email, owner_phone, owner_name_fold FROM contacts WHERE tenant_id = ? AND id IN (' . $marks . ')'
            : 'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND id IN (' . $marks . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($ids)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<string> $emails @return list<array<string, mixed>> */
    public function selectByLowerOwnerEmail(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($emails), '?'));
        $tenantSql = 'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND LOWER(owner_email) IN (' . $place . ') ORDER BY id';
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($emails)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<string> $phones @return list<array<string, mixed>> */
    public function selectByOwnerPhone(array $phones): array
    {
        if ($phones === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($phones), '?'));
        $tenantSql = 'SELECT id, row_json FROM contacts WHERE tenant_id = ? AND owner_phone IN (' . $place . ') ORDER BY id';
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($phones)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function selectNotListReady(int $limit = 400): array
    {
        $stmt = $this->pdo->prepare('SELECT id, row_json FROM contacts WHERE tenant_id = ? AND list_ready = 0 LIMIT ' . (int) $limit);
        $rows = $stmt && $stmt->execute([flow_tenant_param()]) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $values */
    public function updateListReady(array $values): void
    {
        $this->pdo->prepare('UPDATE contacts SET company = ?, city_fold = ?, sort_key = ?, sort_city = ?, list_ready = 1 WHERE id = ? AND tenant_id = ?')
            ->execute(array_merge(array_values($values), [flow_tenant_param()]));
    }

    /** @return list<array<string, mixed>> */
    public function selectIdRowJsonAfter(string $cursor, int $limit = 400): array
    {
        $stmt = $this->pdo->prepare('SELECT id, row_json FROM contacts WHERE tenant_id = ? AND id > ? ORDER BY id LIMIT ' . (int) $limit);
        $stmt->execute([flow_tenant_param(), $cursor]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function selectCompany(string $id): mixed
    {
        $stmt = $this->pdo->prepare('SELECT company FROM contacts WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn();
    }

    /** @return list<mixed> */
    public function distinctContactIdsByEmail(string $email, int $limit = 3): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT contact_id FROM contact_emails WHERE tenant_id = ? AND email = ? LIMIT ' . (int) $limit);
        $stmt->execute([flow_tenant_param(), $email]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function secondaryColumnsReady(): bool
    {
        try {
            if ($this->isMysql()) {
                $a = $this->pdo->query("SHOW COLUMNS FROM contacts LIKE 'email2'");
                $b = $this->pdo->query("SHOW COLUMNS FROM contacts LIKE 'email3'");

                return ($a instanceof PDOStatement && is_array($a->fetch(PDO::FETCH_ASSOC)))
                    && ($b instanceof PDOStatement && is_array($b->fetch(PDO::FETCH_ASSOC)));
            }
            $names = [];
            $info = $this->pdo->query('PRAGMA table_info(contacts)');
            foreach ($info instanceof PDOStatement ? $info->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
                if (is_array($col)) {
                    $names[] = (string) ($col['name'] ?? '');
                }
            }

            return in_array('email2', $names, true) && in_array('email3', $names, true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * E-post och telefon från kontakten. Tomt eller saknad rad ger tom sträng,
     * samma som NULLIF/COALESCE mot en LEFT JOIN.
     *
     * @param list<string> $ids
     * @return array<string, array{owner_email:string, owner_phone:string}>
     */
    public function ownerChannelsForIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $clean[$id] = $id;
            }
        }
        $out = [];
        foreach (array_chunk(array_values($clean), 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT id, owner_email, owner_phone FROM contacts WHERE tenant_id = ? AND id IN (' . $marks . ')';
            $stmt = $this->pdo->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach (is_array($fetched) ? $fetched : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $out[$id] = [
                    'owner_email' => (string) ($row['owner_email'] ?? ''),
                    'owner_phone' => (string) ($row['owner_phone'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<string> $ids
     * @return array<string, true>
     */
    public function existingContactIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $clean[$id] = $id;
            }
        }
        $out = [];
        foreach (array_chunk(array_values($clean), 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT id FROM contacts WHERE tenant_id = ? AND id IN (' . $marks . ')';
            $stmt = $this->pdo->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $id = (string) $id;
                if ($id !== '') {
                    $out[$id] = true;
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function reminderContactKeys(bool $hasEmail, bool $hasPhone, string $since): array
    {
        $sqlId = match (true) {
            $hasEmail && $hasPhone => 'rkeyboth',
            $hasEmail => 'rkeyemail',
            $hasPhone => 'rkeyphone',
            default => 'rkeynone',
        };
        $stmt = ReminderRepository::prepare($this->pdo, $sqlId);
        $stmt->execute([flow_tenant_param(), $since, $since, $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows)) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $ids[] = (string) ($row['contact_id'] ?? '');
            }
        }
        $channels = $this->ownerChannelsForIds($ids);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = trim((string) ($row['contact_id'] ?? ''));
            $channel = $cid !== '' ? ($channels[$cid] ?? null) : null;
            $ownerEmail = is_array($channel) ? (string) $channel['owner_email'] : '';
            $ownerPhone = is_array($channel) ? (string) $channel['owner_phone'] : '';
            $out[] = [
                'email' => $hasEmail ? ($ownerEmail !== '' ? $ownerEmail : (string) ($row['email'] ?? '')) : $ownerEmail,
                'phone' => $hasPhone ? ($ownerPhone !== '' ? $ownerPhone : (string) ($row['phone'] ?? '')) : $ownerPhone,
                'contact_id' => (string) ($row['contact_id'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
                'due_at' => (string) ($row['due_at'] ?? ''),
            ];
        }

        return $out;
    }

    /** @return list<mixed> */
    public function reminderEmails(bool $hasEmail): array
    {
        $stmt = ReminderRepository::query($this->pdo, $hasEmail ? 'rmailrows' : 'ridrows');
        $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (!is_array($rows)) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $ids[] = (string) ($row['contact_id'] ?? '');
            }
        }
        $channels = $this->ownerChannelsForIds($ids);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = trim((string) ($row['contact_id'] ?? ''));
            $owner = ($cid !== '' && isset($channels[$cid])) ? (string) $channels[$cid]['owner_email'] : '';
            $out[] = $hasEmail ? ($owner !== '' ? $owner : (string) ($row['email'] ?? '')) : $owner;
        }

        return $out;
    }

    /** En parameter efter dem i $idExpr: tenant. */
    public static function auditContactJoin(string $idExpr): string
    {
        if (str_contains($idExpr, ';') || str_contains($idExpr, '--') || str_contains($idExpr, '/*')) {
            throw new InvalidArgumentException('Ogiltigt villkor.');
        }

        return 'LEFT JOIN contacts c ON c.id = (' . $idExpr . ') AND c.tenant_id = ?';
    }

    public function inboxHasContactIdColumn(): bool
    {
        try {
            flow_tenant_query($this->pdo, 'SELECT contact_id FROM inkorg_contacts WHERE tenant_id = ? AND 1 = 0');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function ensureInboxContactIdColumn(): void
    {
        if ($this->inboxHasContactIdColumn()) {
            return;
        }
        $mysql = $this->isMysql();
        $this->pdo->exec($mysql
            ? 'ALTER TABLE inkorg_contacts ADD COLUMN contact_id VARCHAR(32) NOT NULL DEFAULT \'\''
            : 'ALTER TABLE inkorg_contacts ADD COLUMN contact_id TEXT NOT NULL DEFAULT \'\'');
        $this->pdo->exec($mysql
            ? 'CREATE INDEX inkorg_contacts_contact_id ON inkorg_contacts (contact_id)'
            : 'CREATE INDEX IF NOT EXISTS inkorg_contacts_contact_id ON inkorg_contacts (contact_id)');
    }

    /** @return array{row_json:string,owner_email:string,owner_phone:string,email2:string,email3:string}|null */
    public function verifyContact(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT row_json, owner_email, owner_phone, email2, email3 FROM contacts WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array{row_json:string,email:string,mobile:string}|null */
    public function verifyInbox(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT row_json, email, mobile FROM inkorg_contacts WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateInboxLink(string $id, string $json, ?string $contactId): void
    {
        if ($contactId === null) {
            $this->pdo->prepare('UPDATE inkorg_contacts SET row_json = ? WHERE tenant_id = ? AND id = ?')->execute([$json, flow_tenant_param(), $id]);

            return;
        }
        $this->pdo->prepare('UPDATE inkorg_contacts SET row_json = ?, contact_id = ? WHERE tenant_id = ? AND id = ?')->execute([$json, $contactId, flow_tenant_param(), $id]);
    }

    public function installIsolationSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            email TEXT NOT NULL DEFAULT \'\',
            phone TEXT NOT NULL DEFAULT \'\'
        )'
        );
    }

    public function isolationInsertContact(string $id, string $email, string $phone): void
    {
        // Isolationsmiljön är syntetisk och har bara tenant 1 (och laddar inte src/db.php).
        $this->pdo->prepare('INSERT INTO contacts (tenant_id, id, email, phone) VALUES (1, ?, ?, ?)')->execute([$id, $email, $phone]);
    }

    /** @return list<mixed> */
    public function isolationJoinSample(): array
    {
        if (!function_exists('flow_booking_repository')) {
            require_once dirname(__DIR__) . '/bookings/repository.php';
        }

        return flow_booking_repository($this->pdo)->isolationBaselineRows();
    }

    public function countEmailLink(string $email, string $contactId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM contact_emails WHERE tenant_id = ? AND email = ? AND contact_id = ?');
        $stmt->execute([flow_tenant_param(), $email, $contactId]);

        return (int) $stmt->fetchColumn();
    }

    public function retargetEmail(string $newId, string $email, string $oldId): void
    {
        $this->pdo->prepare('UPDATE contact_emails SET contact_id = ? WHERE tenant_id = ? AND email = ? AND contact_id = ?')->execute([$newId, flow_tenant_param(), $email, $oldId]);
    }

    public function deleteEmailLink(string $email, string $contactId): void
    {
        $this->pdo->prepare('DELETE FROM contact_emails WHERE tenant_id = ? AND email = ? AND contact_id = ?')->execute([flow_tenant_param(), $email, $contactId]);
    }

    public function insertEmailLink(string $email, string $contactId): void
    {
        $this->pdo->prepare('INSERT INTO contact_emails (tenant_id, email, contact_id) VALUES (' . flow_tenant_sql_id() . ', ?, ?)')->execute([$email, $contactId]);
    }

    /** @return list<string> */
    private function coreTableSql(string $driver): array
    {
        if ($driver === 'mysql') {
            return [
                'CREATE TABLE IF NOT EXISTS contacts (
                id VARCHAR(32) NOT NULL,
                tenant_id INT NOT NULL,
                row_json LONGTEXT NOT NULL,
                street_key VARCHAR(191) NOT NULL DEFAULT \'\',
                postal_code VARCHAR(16) NOT NULL DEFAULT \'\',
                owner_email VARCHAR(191) NOT NULL DEFAULT \'\',
                owner_phone VARCHAR(32) NOT NULL DEFAULT \'\',
                owner_name_fold VARCHAR(191) NOT NULL DEFAULT \'\',
                email2 VARCHAR(191) NOT NULL DEFAULT \'\',
                email3 VARCHAR(191) NOT NULL DEFAULT \'\',
                company VARCHAR(32) NOT NULL DEFAULT \'\',
                city_fold VARCHAR(191) NOT NULL DEFAULT \'\',
                sort_key VARCHAR(191) NOT NULL DEFAULT \'\',
                sort_city VARCHAR(191) NOT NULL DEFAULT \'\',
                list_ready TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY contacts_street_key (street_key),
                KEY contacts_postal_code (postal_code),
                KEY contacts_owner_email (owner_email),
                KEY contacts_owner_phone (owner_phone),
                KEY contacts_owner_name_fold (owner_name_fold),
                KEY contacts_company (company),
                KEY contacts_city_fold (city_fold),
                KEY contacts_sort_key (sort_key),
                KEY contacts_list_ready (list_ready)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS inkorg_contacts (
                id VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                row_json LONGTEXT NOT NULL,
                email VARCHAR(191) NOT NULL DEFAULT \'\',
                mobile VARCHAR(32) NOT NULL DEFAULT \'\',
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY inkorg_contacts_email (email),
                KEY inkorg_contacts_mobile (mobile)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        return [
            'CREATE TABLE IF NOT EXISTS contacts (
                id TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                row_json TEXT NOT NULL,
                street_key TEXT NOT NULL DEFAULT \'\',
                postal_code TEXT NOT NULL DEFAULT \'\',
                owner_email TEXT NOT NULL DEFAULT \'\',
                owner_phone TEXT NOT NULL DEFAULT \'\',
                owner_name_fold TEXT NOT NULL DEFAULT \'\',
                email2 TEXT NOT NULL DEFAULT \'\',
                email3 TEXT NOT NULL DEFAULT \'\',
                company TEXT NOT NULL DEFAULT \'\',
                city_fold TEXT NOT NULL DEFAULT \'\',
                sort_key TEXT NOT NULL DEFAULT \'\',
                sort_city TEXT NOT NULL DEFAULT \'\',
                list_ready INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS inkorg_contacts (
                id TEXT PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                row_json TEXT NOT NULL,
                email TEXT NOT NULL DEFAULT \'\',
                mobile TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL
            )',
        ];
    }

    /** @return list<string> */
    private function sqliteBootstrapIndexSql(): array
    {
        return [
            'CREATE INDEX IF NOT EXISTS contacts_street_key ON contacts (street_key)',
            'CREATE INDEX IF NOT EXISTS contacts_postal_code ON contacts (postal_code)',
            'CREATE INDEX IF NOT EXISTS contacts_owner_email ON contacts (owner_email)',
            'CREATE INDEX IF NOT EXISTS contacts_owner_phone ON contacts (owner_phone)',
            'CREATE INDEX IF NOT EXISTS contacts_owner_name_fold ON contacts (owner_name_fold)',
            'CREATE INDEX IF NOT EXISTS inkorg_contacts_email ON inkorg_contacts (email)',
            'CREATE INDEX IF NOT EXISTS inkorg_contacts_mobile ON inkorg_contacts (mobile)',
        ];
    }

    /** @return array<string, array<string, string>> */
    private function declaredIndexSql(): array
    {
        return [
            'contacts' => [
                'contacts_street_key' => 'CREATE INDEX contacts_street_key ON contacts (street_key)',
                'contacts_postal_code' => 'CREATE INDEX contacts_postal_code ON contacts (postal_code)',
                'contacts_owner_email' => 'CREATE INDEX contacts_owner_email ON contacts (owner_email)',
                'contacts_owner_phone' => 'CREATE INDEX contacts_owner_phone ON contacts (owner_phone)',
                'contacts_owner_name_fold' => 'CREATE INDEX contacts_owner_name_fold ON contacts (owner_name_fold)',
                'contacts_company' => 'CREATE INDEX contacts_company ON contacts (company)',
                'contacts_city_fold' => 'CREATE INDEX contacts_city_fold ON contacts (city_fold)',
                'contacts_sort_key' => 'CREATE INDEX contacts_sort_key ON contacts (sort_key)',
                'contacts_list_ready' => 'CREATE INDEX contacts_list_ready ON contacts (list_ready)',
                'contacts_stamp' => 'CREATE INDEX contacts_stamp ON contacts (tenant_id, updated_at)',
            ],
            'inkorg_contacts' => [
                'inkorg_contacts_email' => 'CREATE INDEX inkorg_contacts_email ON inkorg_contacts (email)',
                'inkorg_contacts_mobile' => 'CREATE INDEX inkorg_contacts_mobile ON inkorg_contacts (mobile)',
            ],
        ];
    }

    /** @param list<string> $values @return list<mixed> */
    /** @param mixed $rows @return list<string> */
    private function idList(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $ids = [];
        foreach ($rows as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function columnIn(string $prefix, array $values): array
    {
        if ($values === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($values), '?'));
        $stmt = $this->pdo->prepare($prefix . $ph . ')');
        $stmt->execute(array_merge([flow_tenant_param()], array_values($values)));
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<string> $columns */
    private function columnList(array $columns): string
    {
        if ($columns === []) {
            throw new InvalidArgumentException('Ingen kolumn.');
        }
        $out = [];
        foreach ($columns as $column) {
            $out[] = $this->ident((string) $column);
        }

        return implode(', ', $out);
    }

    private function ident(string $name): string
    {
        $name = trim($name);
        $name = trim($name, '`"');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Ogiltig kolumn.');
        }

        return $name;
    }

    private function table(string $name): string
    {
        $name = $this->ident($name);
        if (!in_array($name, ['contacts', 'contact_emails', 'inkorg_contacts'], true)) {
            throw new InvalidArgumentException('Ogiltig tabell.');
        }

        return $name;
    }

    /** Tabeller i repositoryt som har tenant_id (inkorg_contacts sedan fas 4 Inkorg). */
    private static function tenantTable(string $table): bool
    {
        return in_array($table, ['contacts', 'contact_emails', 'inkorg_contacts'], true);
    }

    /**
     * ` WHERE tenant_id = ? AND (villkor)` för tenant-tabeller, med tenant först i $params. Andra tabeller som förut.
     *
     * @param list<mixed> $params
     */
    private function scopedWhere(string $table, string $where, array &$params): string
    {
        if (!self::tenantTable($table)) {
            return $where === '' ? '' : ' WHERE ' . $this->clause($where);
        }
        $params = array_merge([flow_tenant_param()], array_values($params));

        return ' WHERE tenant_id = ?' . ($where === '' ? '' : ' AND (' . $this->clause($where) . ')');
    }

    private function clause(string $sql): string
    {
        if (str_contains($sql, ';') || str_contains($sql, '--') || str_contains($sql, '/*')) {
            throw new InvalidArgumentException('Ogiltigt villkor.');
        }

        return $sql;
    }

    public function omsattningInvoiceProbe(): bool
    {
        try {
            flow_table_probe($this->pdo, 'contact_omsattning_invoice');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function ensureOmsattning(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning (
                    tenant_id INT NOT NULL,
                    contact_id VARCHAR(32) NOT NULL,
                    address_key VARCHAR(191) NOT NULL DEFAULT \'\',
                    hq_ore BIGINT NOT NULL DEFAULT 0,
                    branch_ore BIGINT NOT NULL DEFAULT 0,
                    total_ore BIGINT NOT NULL DEFAULT 0,
                    hq_count INT NOT NULL DEFAULT 0,
                    branch_count INT NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (contact_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_t (
                    tenant_id INT NOT NULL,
                    contact_id VARCHAR(32) NOT NULL,
                    company_key VARCHAR(32) NOT NULL,
                    address_key VARCHAR(191) NOT NULL DEFAULT \'\',
                    omsattning_ore BIGINT NOT NULL DEFAULT 0,
                    omsattning_count INT NOT NULL DEFAULT 0,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, contact_id, company_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_invoice (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    document_number VARCHAR(32) NOT NULL,
                    contact_id VARCHAR(32) NOT NULL DEFAULT \'\',
                    address_key VARCHAR(191) NOT NULL DEFAULT \'\',
                    ex_vat_ore BIGINT NOT NULL DEFAULT 0,
                    cancelled TINYINT NOT NULL DEFAULT 0,
                    matched_by VARCHAR(24) NOT NULL DEFAULT \'\',
                    customer_number VARCHAR(32) NOT NULL DEFAULT \'\',
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (company, document_number)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_customer (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    customer_number VARCHAR(32) NOT NULL,
                    address1 VARCHAR(191) NOT NULL DEFAULT \'\',
                    address2 VARCHAR(191) NOT NULL DEFAULT \'\',
                    city VARCHAR(80) NOT NULL DEFAULT \'\',
                    org_digits VARCHAR(16) NOT NULL DEFAULT \'\',
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (company, customer_number)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_state (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    phase VARCHAR(24) NOT NULL DEFAULT \'\',
                    page_no INT NOT NULL DEFAULT 1,
                    lastmodified VARCHAR(32) NOT NULL DEFAULT \'\',
                    pending_json TEXT NOT NULL,
                    cleared TINYINT NOT NULL DEFAULT 0,
                    inc_page INT NOT NULL DEFAULT 1,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (company)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_invoice_t (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    document_number VARCHAR(32) NOT NULL,
                    contact_id VARCHAR(32) NOT NULL DEFAULT \'\',
                    address_key VARCHAR(191) NOT NULL DEFAULT \'\',
                    ex_vat_ore BIGINT NOT NULL DEFAULT 0,
                    cancelled TINYINT NOT NULL DEFAULT 0,
                    matched_by VARCHAR(24) NOT NULL DEFAULT \'\',
                    customer_number VARCHAR(32) NOT NULL DEFAULT \'\',
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, company, document_number)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_customer_t (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    customer_number VARCHAR(32) NOT NULL,
                    address1 VARCHAR(191) NOT NULL DEFAULT \'\',
                    address2 VARCHAR(191) NOT NULL DEFAULT \'\',
                    city VARCHAR(80) NOT NULL DEFAULT \'\',
                    org_digits VARCHAR(16) NOT NULL DEFAULT \'\',
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, company, customer_number)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_state_t (
                    tenant_id INT NOT NULL,
                    company VARCHAR(16) NOT NULL,
                    phase VARCHAR(24) NOT NULL DEFAULT \'\',
                    page_no INT NOT NULL DEFAULT 1,
                    lastmodified VARCHAR(32) NOT NULL DEFAULT \'\',
                    pending_json TEXT NOT NULL,
                    cleared TINYINT NOT NULL DEFAULT 0,
                    inc_page INT NOT NULL DEFAULT 1,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, company)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning (
                    tenant_id INTEGER NOT NULL,
                    contact_id TEXT NOT NULL PRIMARY KEY,
                    address_key TEXT NOT NULL DEFAULT \'\',
                    hq_ore INTEGER NOT NULL DEFAULT 0,
                    branch_ore INTEGER NOT NULL DEFAULT 0,
                    total_ore INTEGER NOT NULL DEFAULT 0,
                    hq_count INTEGER NOT NULL DEFAULT 0,
                    branch_count INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_t (
                    tenant_id INTEGER NOT NULL,
                    contact_id TEXT NOT NULL,
                    company_key TEXT NOT NULL,
                    address_key TEXT NOT NULL DEFAULT \'\',
                    omsattning_ore INTEGER NOT NULL DEFAULT 0,
                    omsattning_count INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (tenant_id, contact_id, company_key)
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_invoice (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL,
                    document_number TEXT NOT NULL,
                    contact_id TEXT NOT NULL DEFAULT \'\',
                    address_key TEXT NOT NULL DEFAULT \'\',
                    ex_vat_ore INTEGER NOT NULL DEFAULT 0,
                    cancelled INTEGER NOT NULL DEFAULT 0,
                    matched_by TEXT NOT NULL DEFAULT \'\',
                    customer_number TEXT NOT NULL DEFAULT \'\',
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (company, document_number)
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_customer (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL,
                    customer_number TEXT NOT NULL,
                    address1 TEXT NOT NULL DEFAULT \'\',
                    address2 TEXT NOT NULL DEFAULT \'\',
                    city TEXT NOT NULL DEFAULT \'\',
                    org_digits TEXT NOT NULL DEFAULT \'\',
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (company, customer_number)
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_state (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL PRIMARY KEY,
                    phase TEXT NOT NULL DEFAULT \'\',
                    page_no INTEGER NOT NULL DEFAULT 1,
                    lastmodified TEXT NOT NULL DEFAULT \'\',
                    pending_json TEXT NOT NULL DEFAULT \'[]\',
                    cleared INTEGER NOT NULL DEFAULT 0,
                    inc_page INTEGER NOT NULL DEFAULT 1,
                    updated_at TEXT NOT NULL
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_invoice_t (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL,
                    document_number TEXT NOT NULL,
                    contact_id TEXT NOT NULL DEFAULT \'\',
                    address_key TEXT NOT NULL DEFAULT \'\',
                    ex_vat_ore INTEGER NOT NULL DEFAULT 0,
                    cancelled INTEGER NOT NULL DEFAULT 0,
                    matched_by TEXT NOT NULL DEFAULT \'\',
                    customer_number TEXT NOT NULL DEFAULT \'\',
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (tenant_id, company, document_number)
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_customer_t (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL,
                    customer_number TEXT NOT NULL,
                    address1 TEXT NOT NULL DEFAULT \'\',
                    address2 TEXT NOT NULL DEFAULT \'\',
                    city TEXT NOT NULL DEFAULT \'\',
                    org_digits TEXT NOT NULL DEFAULT \'\',
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (tenant_id, company, customer_number)
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contact_omsattning_state_t (
                    tenant_id INTEGER NOT NULL,
                    company TEXT NOT NULL,
                    phase TEXT NOT NULL DEFAULT \'\',
                    page_no INTEGER NOT NULL DEFAULT 1,
                    lastmodified TEXT NOT NULL DEFAULT \'\',
                    pending_json TEXT NOT NULL DEFAULT \'[]\',
                    cleared INTEGER NOT NULL DEFAULT 0,
                    inc_page INTEGER NOT NULL DEFAULT 1,
                    updated_at TEXT NOT NULL,
                    PRIMARY KEY (tenant_id, company)
                )'
            );
        }
        if (function_exists('flow_ensure_table_columns')) {
            $text = $driver === 'mysql' ? 'TEXT NULL' : 'TEXT';
            $int = $driver === 'mysql' ? 'BIGINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
            flow_ensure_table_columns($this->pdo, 'contact_omsattning', [
                'address_key' => $text,
                'hq_ore' => $int,
                'branch_ore' => $int,
                'total_ore' => $int,
                'hq_count' => $driver === 'mysql' ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'branch_count' => $driver === 'mysql' ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'updated_at' => $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT',
            ], $driver);
            flow_ensure_table_columns($this->pdo, 'contact_omsattning_invoice', [
                'contact_id' => $text,
                'address_key' => $text,
                'ex_vat_ore' => $int,
                'cancelled' => $driver === 'mysql' ? 'TINYINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
                'matched_by' => $text,
                'customer_number' => $text,
                'updated_at' => $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT',
            ], $driver);
        }
        foreach ([
            'contact_omsattning_invoice_contact' => 'contact_omsattning_invoice (contact_id)',
            'contact_omsattning_invoice_address' => 'contact_omsattning_invoice (address_key)',
        ] as $name => $on) {
            try {
                $this->pdo->exec('CREATE INDEX ' . ($driver === 'sqlite' ? 'IF NOT EXISTS ' : '') . $name . ' ON ' . $on);
            } catch (Throwable) {
            }
        }
        flow_ensure_tenant_indexes($this->pdo, $driver, ['contact_omsattning', 'contact_omsattning_invoice', 'contact_omsattning_customer', 'contact_omsattning_state']);
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK']) || $sapi === 'cli' || $sapi === 'phpdbg') {
            $this->copyLegacyOmsattning(); // migrering, tick och CLI, inte varje sidvisning
        }
    }

    /**
     * Etapp 12g (#445): kopierar additivt gamla contact_omsattning (en rad per kontakt, kolumnerna hq_ore/branch_ore) till
     * contact_omsattning_t (en rad per kontakt och bolagsnyckel), en kund i taget. Idempotent (nyckeln hoppar över det som redan
     * finns, en nyare rad i nya tabellen vinner). Bara kunder som finns i tenants. Rader med okänd kund (NULL, 0, okänt id) kopieras
     * aldrig och gissas aldrig till kund 1: de ligger kvar orörda i gamla tabellen (spärren tillåter ingen fråga utan tenant_id,
     * så de räknas inte; kända kunders rester loggas). Inget raderas eller skrivs över.
     * Högst en lyckad körning per 6 timmar per databas (settings), och högst en försök per 30 minuter (även misslyckade, så att
     * ett fel i kopieringen eller en oläsbar settings inte gör att varje sidvisning kör den). Migrering (_FLOW_SCHEMA_DDL) och
     * CLI/phpdbg kör alltid. Varje körning loggas en rad med skäl=ok|kund_fel|put_fel|las_fel|busy|tidsbudget.
     * Tidsbudget: i tick högst 2,5 s (mellan kunder och tabeller, aldrig mitt i en INSERT). Hinns det inte avbryts kopieringen
     * rent, lyckad-stämpeln skrivs inte och nästa försök sker efter 30 min. Migrering och CLI har ingen gräns.
     */
    public function copyLegacyOmsattning(): void
    {
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $forced = !empty($GLOBALS['_FLOW_SCHEMA_DDL']) || $sapi === 'cli' || $sapi === 'phpdbg';
        $this->omsLegacyReadFault = '';
        $this->omsLegacyOverBudget = false;
        if (!$forced && !$this->omsLegacyCopyDue($driver)) {
            return; // försökt eller körd nyligen: tick-vändor och sidvisningar hoppar över den tunga kopieringen
        }
        // Tidsbudget bara utanför migrering och CLI. $GLOBALS['_FLOW_OMS_COPY_DEADLINE'] (mikrotid) är testkroken.
        $deadline = $forced ? null : (float) ($GLOBALS['_FLOW_OMS_COPY_DEADLINE'] ?? microtime(true) + 2.5);
        $putOk = $this->omsLegacyStampTry($driver); // före arbetet: även ett fel eller avbrott räknas som försök
        $ignore = $driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $copies = [];
        foreach (['hq' => ['hq_ore', 'hq_count'], 'branch' => ['branch_ore', 'branch_count']] as $key => [$ore, $count]) {
            $copies[] = $ignore . ' INTO contact_omsattning_t (tenant_id, contact_id, company_key, address_key, omsattning_ore, omsattning_count, updated_at) '
                . "SELECT tenant_id, contact_id, '" . $key . "', COALESCE(address_key, ''), COALESCE(" . $ore . ', 0), COALESCE(' . $count . ", 0), COALESCE(updated_at, '1970-01-01 00:00:00') "
                . 'FROM contact_omsattning WHERE tenant_id = ?';
        }
        $ok = $this->copyLegacyOmsattningKeys($deadline);
        $left = 'SELECT COUNT(*) FROM contact_omsattning o WHERE o.tenant_id = ? AND NOT EXISTS '
            . '(SELECT 1 FROM contact_omsattning_t n WHERE n.tenant_id = ? AND n.contact_id = o.contact_id)';
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            $ids = []; // tenants saknas före tenant-migreringen: nästa försök tar det
            $ok = false;
        }
        foreach ($ids as $id) {
            if ($this->omsLegacyPastBudget($deadline)) {
                break;
            }
            try {
                foreach ($copies as $copy) {
                    if ($this->omsLegacyPastBudget($deadline)) {
                        break;
                    }
                    $this->pdo->prepare($copy)->execute([(int) $id]);
                }
                if ($this->omsLegacyPastBudget($deadline)) {
                    break;
                }
                $check = $this->pdo->prepare($left);
                $check->execute([(int) $id, (int) $id]);
                if ((int) $check->fetchColumn() > 0) {
                    error_log('contact_omsattning: rader för en kund kunde inte kopieras till nya tabellen');
                }
            } catch (PDOException $e) {
                $ok = false;
                error_log('contact_omsattning: kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
            }
        }
        if ($this->omsLegacyOverBudget) {
            $ok = false; // avbrutet på tidsbudget: ingen lyckad-stämpel, så nästa försök kopierar resten
        }
        if ($ok) {
            // Lyckad körning: 6 timmars spärr. Misslyckad körning har bara försökstämpeln (30 min).
            $putOk = flow_settings_put($this->pdo, $driver, self::OMS_LEGACY_COPY_KEY, (string) time()) && $putOk;
        }
        $reason = match (true) {
            $this->omsLegacyReadFault !== '' => $this->omsLegacyReadFault,
            $this->omsLegacyOverBudget => 'tidsbudget',
            !$ok => 'kund_fel',
            !$putOk => 'put_fel',
            default => 'ok',
        };
        $this->omsLegacyLog($reason);
    }

    /** Settings-nyckel för tidsstämpeln för senaste lyckade kopieringen (en per databas). */
    private const OMS_LEGACY_COPY_KEY = 'oms_legacy_copy_at';
    /** Settings-nyckel för tidsstämpeln för senaste försök (lyckat eller ej). */
    private const OMS_LEGACY_TRY_KEY = 'oms_legacy_copy_try_at';
    private const OMS_LEGACY_APCU = 'flow_oms_legacy_try_at';
    /** Senaste försöket i denna process: håller spärren när settings inte kan läsas eller skrivas. */
    private static int $omsLegacyTryLocal = 0;
    /** Läsfel i denna körning: 'busy', 'las_fel' eller '' (inget). */
    private string $omsLegacyReadFault = '';
    /** Kopieringen avbröts på tidsbudget i denna körning. */
    private bool $omsLegacyOverBudget = false;

    /** Sant när tidsbudgeten är slut. Markerar avbrottet i $omsLegacyOverBudget. Utan deadline: aldrig. */
    private function omsLegacyPastBudget(?float $deadline): bool
    {
        if ($deadline === null || microtime(true) < $deadline) {
            return false;
        }
        $this->omsLegacyOverBudget = true;

        return true;
    }

    /**
     * Körs om: inget försök de senaste 30 minuterna (settings, process eller APCu) och ingen lyckad körning de senaste 6 timmarna.
     * Okänt läge (läsfel) kör högst en gång per 30 minuter, inte varje sidvisning. Framtida stämplar räknas inte.
     */
    private function omsLegacyCopyDue(string $driver): bool
    {
        $now = time();
        $tryAt = $this->omsLegacyStampRead($driver, self::OMS_LEGACY_TRY_KEY);
        $apcuTry = function_exists('apcu_fetch') ? (int) apcu_fetch(self::OMS_LEGACY_APCU) : 0;
        $tries = array_filter([self::$omsLegacyTryLocal, $apcuTry, $tryAt ?? 0], static fn (int $t): bool => $t > 0 && $t <= $now);
        if ($tries !== [] && $now - max($tries) < 30 * 60) {
            return false;
        }
        $copyAt = $this->omsLegacyStampRead($driver, self::OMS_LEGACY_COPY_KEY);

        return $copyAt === null || $copyAt > $now || $now - $copyAt >= 6 * 3600;
    }

    /** Läser en tidsstämpel i settings. Null: saknas, ej siffror, eller läsning misslyckades (då sätts $omsLegacyReadFault). */
    private function omsLegacyStampRead(string $driver, string $key): ?int
    {
        $read = flow_settings_read($this->pdo, $driver, $key);
        if (!$read['ok']) {
            $this->omsLegacyReadFault = $read['busy'] ? 'busy' : 'las_fel';

            return null;
        }

        return $read['value'] !== null && ctype_digit($read['value']) ? (int) $read['value'] : null;
    }

    /** Stämplar försöket i process, APCu (om den finns) och settings. Returnerar om settings-skrivningen lyckades. */
    private function omsLegacyStampTry(string $driver): bool
    {
        $now = time();
        self::$omsLegacyTryLocal = $now;
        if (function_exists('apcu_store')) {
            apcu_store(self::OMS_LEGACY_APCU, $now, 30 * 60);
        }

        return flow_settings_put($this->pdo, $driver, self::OMS_LEGACY_TRY_KEY, (string) $now);
    }

    /** En loggrad per körning, utan data. Skäl: ok|kund_fel|put_fel|las_fel|busy. */
    private function omsLegacyLog(string $reason): void
    {
        if (!function_exists('flow_log_app_error')) {
            return;
        }
        try {
            flow_log_app_error('omsattning', flow_log_mask_text('gamla omsättningen kopierad: skäl=' . $reason), ['level' => 'info']); // skälet står i texten; warning gav felnivå och felrättarärenden
        } catch (Throwable) {
        }
    }

    /** Kolumner (utöver tenant_id) som kopieras och skrivs för de tre omsättningstabellerna med nyckel per kund. */
    private const OMS_KEYED = [
        'contact_omsattning_invoice' => [['company', 'document_number'], ['contact_id', 'address_key', 'ex_vat_ore', 'cancelled', 'matched_by', 'customer_number', 'updated_at']],
        'contact_omsattning_customer' => [['company', 'customer_number'], ['address1', 'address2', 'city', 'org_digits', 'updated_at']],
        'contact_omsattning_state' => [['company'], ['phase', 'page_no', 'lastmodified', 'pending_json', 'cleared', 'inc_page', 'updated_at']],
    ];

    /**
     * Kundisolation: kopierar additivt de tre omsättningstabellerna (global nyckel utan tenant_id) till <namn>_t med nyckel
     * (tenant_id, …), en kund i taget. Idempotent (INSERT IGNORE, en nyare rad i nya tabellen vinner). Bara kunder i tenants.
     * Rader utan säkert kund-id gissas aldrig till kund 1. Gamla tabellerna ändras inte.
     */
    private function copyLegacyOmsattningKeys(?float $deadline = null): bool
    {
        $ignore = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return false;
        }
        $ok = true;
        foreach (self::OMS_KEYED as $base => [$keys, $vals]) {
            $cols = implode(', ', [...$keys, ...$vals]);
            $copy = $ignore . ' INTO ' . $base . '_t (tenant_id, ' . $cols . ') SELECT tenant_id, ' . $cols . ' FROM ' . $base . ' WHERE tenant_id = ?';
            foreach ($ids as $id) {
                if ($this->omsLegacyPastBudget($deadline)) {
                    return false;
                }
                try {
                    $this->pdo->prepare($copy)->execute([(int) $id]);
                } catch (PDOException $e) {
                    $ok = false;
                    error_log($base . ': kopiering för en kund misslyckades (' . $e->getCode() . ')'); // gamla tabellen är läsreserv
                }
            }
        }

        return $ok;
    }

    /** Finns <bas>_t ännu? Bara ja cachas, en gång per PDO (on() ger ny instans varje anrop). Före migreringen läser och skriver koden gamla tabellen. */
    private function omsHasT(string $base): bool
    {
        $memo = flow_pdo_cache('oms_has_t'); // tabellerna delas av alla kunder: ja gäller oavsett tenant
        if (isset($memo[$this->pdo][$base])) {
            return true;
        }
        try {
            $has = flow_table_exists($this->pdo, $base . '_t');
        } catch (Throwable) {
            return false;
        }
        if ($has) {
            $bag = $memo[$this->pdo] ?? [];
            $bag[$base] = true;
            $memo[$this->pdo] = $bag;
        }

        return $has;
    }

    /** Tabellen att läsa listor från: nya när den finns, annars gamla. */
    private function omsRead(string $base): string
    {
        return $this->omsHasT($base) ? $base . '_t' : $base;
    }

    /**
     * Skriver en rad i <bas>_t (nyckel per kund) och dubbelt i gamla tabellen (äldre läsare, reserv). En annan kunds rad i gamla
     * tabellen skrivs aldrig över: nyckelkrock där nekas tyst när nya tabellen tog emot raden.
     *
     * @param list<mixed> $params värden i ordning: nyckelkolumnerna, sedan övriga kolumner
     */
    private function omsUpsert(string $driver, string $base, array $params): void
    {
        [$keys, $vals] = self::OMS_KEYED[$base];
        $cols = [...$keys, ...$vals];
        $marks = implode(',', array_fill(0, count($cols), '?'));
        $set = [];
        foreach ($vals as $v) {
            $set[] = $driver === 'mysql' ? $v . '=VALUES(' . $v . ')' : $v . '=excluded.' . $v;
        }
        $keyAssoc = array_combine($keys, array_slice($params, 0, count($keys)));
        $newOk = $this->omsHasT($base);
        foreach ($newOk ? [$base . '_t', $base] : [$base] as $table) {
            $insert = 'INSERT INTO ' . $table . ' (tenant_id, ' . implode(', ', $cols) . ') VALUES (' . flow_tenant_sql_id() . ',' . $marks . ')';
            $conflict = ($table === $base ? '' : 'tenant_id, ') . implode(', ', $keys);
            $upsert = $insert . ($driver === 'mysql'
                ? ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set)
                : ' ON CONFLICT(' . $conflict . ') DO UPDATE SET ' . implode(', ', $set));
            try {
                flow_tenant_upsert($this->pdo, $table, $keyAssoc, $insert, $upsert, $params);
            } catch (PDOException $e) {
                if ($newOk && $table === $base && flow_pdo_is_duplicate($e)) {
                    error_log($base . ': dubbelskrivning till gamla tabellen nekades (' . $e->getCode() . ')'); // gamla nyckeln är en annan kunds
                    continue;
                }
                throw $e;
            }
        }
    }

    /**
     * En rad: nya tabellen först, saknas den där tas gamla raden (samma kund).
     *
     * @param list<mixed> $args nyckelvärden
     * @return array<string, mixed>|null
     */
    private function omsRow(string $base, string $select, string $where, array $args): ?array
    {
        foreach ($this->omsHasT($base) ? [$base . '_t', $base] : [$base] as $table) {
            $sql = 'SELECT ' . $select . ' FROM ' . $table . ' WHERE tenant_id = ? AND ' . $where;
            $row = flow_tenant_query($this->pdo, $sql, $args)->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    /** Samma UPDATE/DELETE mot båda tabellerna (nya när den finns).
     * @param list<mixed> $args */
    private function omsExecBoth(string $base, string $stmt, array $args): void
    {
        foreach ($this->omsHasT($base) ? [$base . '_t', $base] : [$base] as $table) {
            $sql = str_replace('{t}', $table, $stmt);
            $this->pdo->prepare($sql)->execute($args);
        }
    }

    /**
     * Nya tabellerna (<bas>_t) har PRIMARY KEY (tenant_id, nyckel): en flerrads-upsert kan bara träffa aktuell kunds egna rader, så den
     * behöver varken förhämtning eller ägarskapsfråga. Fel (tabell saknas m.m.) lämnar chunken åt den vanliga vägen.
     *
     * @param list<string> $keys
     * @param list<string> $vals
     * @param array<int, list<mixed>> $rows
     * @return list<int>
     */
    private function omsFastUpsertT(string $driver, string $table, array $keys, array $vals, array $rows): array
    {
        $cols = [...$keys, ...$vals];
        $one = '(' . flow_tenant_sql_id() . ',' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $set = [];
        foreach ($vals as $v) {
            $set[] = $driver === 'mysql' ? $v . '=VALUES(' . $v . ')' : $v . '=excluded.' . $v;
        }
        $tail = $driver === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set)
            : ' ON CONFLICT(tenant_id, ' . implode(', ', $keys) . ') DO UPDATE SET ' . implode(', ', $set);
        $left = [];
        foreach (array_chunk(array_keys($rows), 100) as $chunk) {
            $args = [];
            foreach ($chunk as $i) {
                array_push($args, ...array_values($rows[$i]));
            }
            try {
                $sql = 'INSERT INTO ' . $table . ' (tenant_id, ' . implode(', ', $cols) . ') VALUES ' . implode(',', array_fill(0, count($chunk), $one)) . $tail;
                $this->pdo->prepare($sql)->execute($args);
            } catch (PDOException) {
                array_push($left, ...$chunk);
            }
        }

        return $left;
    }

    /**
     * Snabb väg för många rader i en gammal tabell (global nyckel) med tenant_id och nyckel $keys (ett eller två nyckelfält). Förhämtar vilka nycklar
     * aktuell kund redan har (IN-fråga), skriver nya rader med flerrads-INSERT och befintliga med UPDATE ... WHERE tenant_id = ?
     * AND nyckel. Allt oväntat (nyckelkrock mot en annan kunds rad i en tabell med global nyckel, saknad tabell, UPDATE utan träff)
     * lämnas åt anroparen, som kör den vanliga flow_tenant_upsert-vägen rad för rad, där ägarskapet prövas. Varje sats har
     * tenant_id, så en annan kunds rad varken läses eller skrivs här. Senaste raden per nyckel vinner.
     *
     * @param list<string> $keys
     * @param list<string> $vals
     * @param array<int, list<mixed>> $rows värden i kolumnordning: nyckelkolumnerna, sedan $vals
     * @return list<int> index i $rows som inte skrevs här
     */
    private function omsFastWrite(string $driver, string $table, array $keys, array $vals, array $rows): array
    {
        if (str_ends_with($table, '_t')) {
            return $this->omsFastUpsertT($driver, $table, $keys, $vals, $rows);
        }
        $nk = count($keys);
        $last = [];
        foreach ($rows as $i => $r) {
            $last[implode("\0", array_map('strval', array_slice($r, 0, $nk)))] = $i;
        }
        $exists = [];
        try {
            if ($nk === 1) {
                $values = array_unique(array_map(static fn (int $i): string => (string) $rows[$i][0], $last));
                foreach (array_chunk(array_values($values), 200) as $chunk) {
                    $sql = 'SELECT ' . $keys[0] . ' FROM ' . $table . ' WHERE tenant_id = ? AND ' . $keys[0] . ' IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
                    foreach (flow_tenant_query($this->pdo, $sql, $chunk)->fetchAll(PDO::FETCH_COLUMN) as $v) {
                        $exists[(string) $v] = true;
                    }
                }
            } else {
                $d = [array_unique(array_map(static fn (int $i): string => (string) $rows[$i][0], $last)), array_unique(array_map(static fn (int $i): string => (string) $rows[$i][1], $last))];
                $g = count($d[0]) <= count($d[1]) ? 0 : 1; // gruppera på kolumnen med färre värden, IN på den andra
                $o = 1 - $g;
                foreach ($d[$g] as $gv) {
                    foreach (array_chunk(array_values($d[$o]), 200) as $chunk) {
                        $sql = 'SELECT ' . $keys[0] . ', ' . $keys[1] . ' FROM ' . $table . ' WHERE tenant_id = ? AND ' . $keys[$g] . ' = ? AND ' . $keys[$o] . ' IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
                        foreach (flow_tenant_query($this->pdo, $sql, [$gv, ...$chunk])->fetchAll(PDO::FETCH_NUM) as $v) {
                            $exists[$v[0] . "\0" . $v[1]] = true;
                        }
                    }
                }
            }
        } catch (PDOException) {
            return array_keys($rows); // tabellen saknas eller läsningen nekades: allt går den vanliga vägen
        }
        $left = [];
        $fresh = [];
        $old = [];
        foreach ($last as $k => $i) {
            if (isset($exists[$k])) {
                $old[] = $i;
            } else {
                $fresh[] = $i;
            }
        }
        $cols = [...$keys, ...$vals];
        $one = '(' . flow_tenant_sql_id() . ',' . implode(',', array_fill(0, count($cols), '?')) . ')';
        foreach (array_chunk($fresh, 100) as $chunk) {
            $args = [];
            foreach ($chunk as $i) {
                array_push($args, ...array_values($rows[$i]));
            }
            try {
                $sql = 'INSERT INTO ' . $table . ' (tenant_id, ' . implode(', ', $cols) . ') VALUES ' . implode(',', array_fill(0, count($chunk), $one));
                $this->pdo->prepare($sql)->execute($args);
            } catch (PDOException) {
                array_push($left, ...$chunk); // nyckelkrock eller fel: rad för rad, där ägarskapet prövas
            }
        }
        if ($old !== []) {
            try {
                $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', array_map(static fn (string $v): string => $v . ' = ?', $vals))
                    . ' WHERE tenant_id = ? AND ' . implode(' AND ', array_map(static fn (string $k): string => $k . ' = ?', $keys));
                $upd = $this->pdo->prepare($sql);
            } catch (PDOException) {
                return array_keys($rows);
            }
            foreach ($old as $i) {
                $r = array_values($rows[$i]);
                try {
                    $upd->execute([...array_slice($r, $nk), flow_tenant_param(), ...array_slice($r, 0, $nk)]);
                    if ($upd->rowCount() < 1) {
                        $left[] = $i; // MySQL ger 0 för oförändrad rad: den vanliga vägen avgör
                    }
                } catch (PDOException) {
                    $left[] = $i;
                }
            }
        }
        sort($left);

        return $left;
    }

    /**
     * Som omsUpsert för många rader av samma tabell: snabb väg per tabell (nya och gamla), resten rad för rad som förut.
     *
     * @param array<int, list<mixed>> $rows
     */
    private function omsUpsertMany(string $driver, string $base, array $rows): void
    {
        [$keys, $vals] = self::OMS_KEYED[$base];
        // Senaste raden per nyckel vinner (som gamla vägen): annars kan en äldre dubblett i en misslyckad sats skrivas efter en nyare
        // i en annan sats när radvisa vägen tar över. Indexen behålls, så $slow och $rows[$i] pekar rätt.
        $last = [];
        foreach ($rows as $i => $r) {
            $last[implode("\0", array_map('strval', array_slice($r, 0, count($keys))))] = $i;
        }
        $rows = array_intersect_key($rows, array_flip($last));
        $slow = [];
        foreach ($this->omsHasT($base) ? [$base . '_t', $base] : [$base] as $table) {
            foreach ($this->omsFastWrite($driver, $table, $keys, $vals, $rows) as $i) {
                $slow[$i] = true;
            }
        }
        ksort($slow);
        foreach (array_keys($slow) as $i) {
            $this->omsUpsert($driver, $base, $rows[$i]);
        }
    }

    /**
     * Sparade summor för en kontakt: nya tabellen först, saknas kontakten där tas gamla raden (samma kund). Okänd kund nekas av
     * flow_tenant_param, aldrig kund 1.
     *
     * @return array<string, array{ore:int,count:int}> bolagsnyckel => belopp (öre) och antal fakturor
     */
    public function omsattningStored(string $id): array
    {
        $out = [];
        try {
            $stmt = $this->pdo->prepare('SELECT company_key, omsattning_ore, omsattning_count FROM contact_omsattning_t WHERE tenant_id = ? AND contact_id = ?');
            $stmt->execute([flow_tenant_param(), $id]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(string) $r['company_key']] = ['ore' => (int) $r['omsattning_ore'], 'count' => (int) $r['omsattning_count']];
            }
        } catch (PDOException $e) {
            error_log('contact_omsattning_t saknas ännu, läser gamla tabellen (' . $e->getCode() . ')'); // före migreringen
        }
        if ($out !== []) {
            return $out;
        }
        $stmt = $this->pdo->prepare('SELECT hq_ore, branch_ore, hq_count, branch_count FROM contact_omsattning WHERE tenant_id = ? AND contact_id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($r)) {
            $out = ['hq' => ['ore' => (int) $r['hq_ore'], 'count' => (int) $r['hq_count']],
                'branch' => ['ore' => (int) $r['branch_ore'], 'count' => (int) $r['branch_count']]];
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    public function omsattningUpsertInvoice(string $driver, string $company, array $row, string $now): void
    {
        $this->omsUpsert($driver, 'contact_omsattning_invoice', [
            $company,
            (string) $row['document_number'],
            (string) $row['contact_id'],
            (string) $row['address_key'],
            (int) $row['ex_vat_ore'],
            (int) $row['cancelled'],
            (string) $row['matched_by'],
            (string) $row['customer_number'],
            $now,
        ]);
    }

    /**
     * Som omsattningUpsertInvoice för många fakturor i samma bolag: samma rader i samma tabeller, färre frågor.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function omsattningUpsertInvoices(string $driver, string $company, array $rows, string $now): void
    {
        $params = [];
        foreach ($rows as $row) {
            $params[] = [$company, (string) $row['document_number'], (string) $row['contact_id'], (string) $row['address_key'], (int) $row['ex_vat_ore'], (int) $row['cancelled'], (string) $row['matched_by'], (string) $row['customer_number'], $now];
        }
        if ($params !== []) {
            $this->omsUpsertMany($driver, 'contact_omsattning_invoice', $params);
        }
    }

    /**
     * Som omsattningUpsertContact för många kontakter. Det som inte går den snabba vägen (nyckelkrock, tabell saknas) skrivs
     * med omsattningUpsertContact, med samma felhantering som förut.
     *
     * @param array<string, array{0:string,1:array<string, int>}> $items kontakt-id => [adressnyckel, summor]
     */
    public function omsattningUpsertContacts(string $driver, array $items, string $now): void
    {
        $tRows = [];
        $tOwner = [];
        $lRows = [];
        $lOwner = [];
        foreach ($items as $id => [$key, $sums]) {
            $id = (string) $id;
            foreach (array_keys($sums) as $company) {
                $company = (string) $company;
                if ($company === 'total' || str_ends_with($company, '_count')) {
                    continue;
                }
                $tRows[] = [$id, $company, $key, (int) $sums[$company], (int) ($sums[$company . '_count'] ?? 0), $now];
                $tOwner[] = $id;
            }
            $lRows[] = [$id, $key, (int) $sums['hq'], (int) $sums['branch'], (int) $sums['total'], (int) $sums['hq_count'], (int) $sums['branch_count'], $now];
            $lOwner[] = $id;
        }
        $slow = [];
        foreach ($this->omsFastWrite($driver, 'contact_omsattning_t', ['contact_id', 'company_key'], ['address_key', 'omsattning_ore', 'omsattning_count', 'updated_at'], $tRows) as $i) {
            $slow[$tOwner[$i]] = true;
        }
        foreach ($this->omsFastWrite($driver, 'contact_omsattning', ['contact_id'], ['address_key', 'hq_ore', 'branch_ore', 'total_ore', 'hq_count', 'branch_count', 'updated_at'], $lRows) as $i) {
            $slow[$lOwner[$i]] = true;
        }
        foreach (array_keys($slow) as $id) {
            $id = (string) $id;
            $this->omsattningUpsertContact($driver, $id, $items[$id][0], $items[$id][1], $now);
        }
    }

    /**
     * Fakturaraderna som räknas in i summan för flera kontakter, en fråga per 50 (UNION ALL med samma villkor som
     * omsattningSumRows, så att databasens jämförelse av id och adressnyckel är densamma som förut).
     *
     * @param array<string, string> $addressKeys kontakt-id => adressnyckel
     * @return array<string, list<array<string, mixed>>> kontakt-id => rader (company, document_number, ex_vat_ore)
     */
    public function omsattningSumRowsMany(array $addressKeys): array
    {
        $out = [];
        $table = $this->omsRead('contact_omsattning_invoice');
        foreach (array_chunk(array_map('strval', array_keys($addressKeys)), 50) as $chunk) {
            $parts = [];
            $args = [];
            foreach ($chunk as $n => $id) {
                $parts[] = 'SELECT ' . $n . ' AS n, company, document_number, ex_vat_ore FROM ' . $table
                    . ' WHERE tenant_id = ? AND cancelled = 0 AND (contact_id = ? OR (matched_by = ? AND address_key <> \'\' AND address_key = ?))';
                array_push($args, flow_tenant_param(), $id, 'address', (string) $addressKeys[$id]);
            }
            $stmt = $this->pdo->prepare(implode(' UNION ALL ', $parts));
            $stmt->execute($args);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[$chunk[(int) $row['n']]][] = $row;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function omsattningSumRows(string $id, string $addressKey): array
    {
        $sql = 'SELECT company, document_number, ex_vat_ore FROM ' . $this->omsRead('contact_omsattning_invoice')
            . ' WHERE tenant_id = ? AND cancelled = 0 AND (contact_id = ? OR (matched_by = ? AND address_key <> \'\' AND address_key = ?))';
        $stmt = flow_tenant_query($this->pdo, $sql, [$id, 'address', $addressKey]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function omsattningDeleteContact(string $id): void
    {
        // Gamla tabellen: som förut. Nya: nollas (ingen DELETE), så ingen rad försvinner.
        try {
            flow_tenant_query($this->pdo, 'UPDATE contact_omsattning_t SET omsattning_ore = 0, omsattning_count = 0 WHERE tenant_id = ? AND contact_id = ?', [$id]);
        } catch (PDOException $e) {
            error_log('contact_omsattning_t kunde inte nollas (' . $e->getCode() . ')'); // tabellen finns inte före migreringen
        }
        flow_tenant_query($this->pdo, 'DELETE FROM contact_omsattning WHERE tenant_id = ? AND contact_id = ?', [$id]);
    }

    /** @param array<string, int> $sums */
    public function omsattningUpsertContact(string $driver, string $id, string $addressKey, array $sums, string $now): void
    {
        $insert = 'INSERT INTO contact_omsattning (tenant_id, contact_id, address_key, hq_ore, branch_ore, total_ore, hq_count, branch_count, updated_at) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?,?,?)';
        $sql = $driver === 'mysql'
            ? $insert . ' ON DUPLICATE KEY UPDATE address_key=VALUES(address_key), hq_ore=VALUES(hq_ore), branch_ore=VALUES(branch_ore), total_ore=VALUES(total_ore), hq_count=VALUES(hq_count), branch_count=VALUES(branch_count), updated_at=VALUES(updated_at)'
            : $insert . ' ON CONFLICT(contact_id) DO UPDATE SET address_key=excluded.address_key, hq_ore=excluded.hq_ore, branch_ore=excluded.branch_ore, total_ore=excluded.total_ore, hq_count=excluded.hq_count, branch_count=excluded.branch_count, updated_at=excluded.updated_at';
        // Ny tabell: en rad per bolagsnyckel i $sums (nycklar utan _count och total). Gamla tabellen dubbelskrivs för äldre läsare.
        $mysql = $driver === 'mysql';
        $newOk = true;
        $tIns = 'INSERT INTO contact_omsattning_t (tenant_id, contact_id, company_key, address_key, omsattning_ore, omsattning_count, updated_at) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?,?)';
        $tSql = $tIns . ($mysql
            ? ' ON DUPLICATE KEY UPDATE address_key=VALUES(address_key), omsattning_ore=VALUES(omsattning_ore), omsattning_count=VALUES(omsattning_count), updated_at=VALUES(updated_at)'
            : ' ON CONFLICT(tenant_id, contact_id, company_key) DO UPDATE SET address_key=excluded.address_key, omsattning_ore=excluded.omsattning_ore, omsattning_count=excluded.omsattning_count, updated_at=excluded.updated_at');
        foreach (array_keys($sums) as $company) {
            $company = (string) $company;
            if ($company === 'total' || str_ends_with($company, '_count')) {
                continue;
            }
            try {
                flow_tenant_upsert($this->pdo, 'contact_omsattning_t', ['contact_id' => $id, 'company_key' => $company], $tIns, $tSql, [
                    $id, $company, $addressKey, (int) $sums[$company], (int) ($sums[$company . '_count'] ?? 0), $now,
                ]);
            } catch (PDOException $e) {
                if (flow_pdo_is_duplicate($e)) {
                    throw $e;
                }
                $newOk = false; // tabellen finns inte före migreringen: gamla bär ensam tills dess
                error_log('contact_omsattning_t kunde inte skrivas (' . $e->getCode() . ')');
                break;
            }
        }
        try {
            flow_tenant_upsert($this->pdo, 'contact_omsattning', ['contact_id' => $id], $insert, $sql, [
                $id,
                $addressKey,
                (int) $sums['hq'],
                (int) $sums['branch'],
                (int) $sums['total'],
                (int) $sums['hq_count'],
                (int) $sums['branch_count'],
                $now,
            ]);
        } catch (PDOException $e) {
            if ($newOk && flow_pdo_is_duplicate($e)) {
                error_log('contact_omsattning: dubbelskrivning till gamla tabellen nekades (' . $e->getCode() . ')'); // gamla nyckeln (contact_id) är en annan kunds
            } else {
                throw $e;
            }
        }
    }

    public function omsattningRepointInvoices(string $from, string $to): void
    {
        $this->omsExecBoth('contact_omsattning_invoice', 'UPDATE {t} SET contact_id = ? WHERE tenant_id = ? AND contact_id = ?', [$to, flow_tenant_param(), $from]);
    }

    /** @return array<string, mixed>|null */
    public function omsattningCustomerRow(string $company, string $number): ?array
    {
        return $this->omsRow('contact_omsattning_customer', 'address1, address2, city, org_digits, customer_number', 'company = ? AND customer_number = ?', [$company, $number]);
    }

    /**
     * Kundrader för flera kundnummer, högst två frågor per 200 nummer (nya tabellen, sedan gamla för de som saknas där).
     * Samma urval som omsattningCustomerRow: nya tabellens rad vinner, annars gamla (samma kund, tenant_id = aktuell kund).
     *
     * @param list<string> $numbers
     * @return array<string, array<string, mixed>> kundnummer => rad
     */
    public function omsattningCustomerRows(string $company, array $numbers): array
    {
        $found = [];
        $todo = array_values(array_unique(array_map('strval', $numbers)));
        $want = []; // databasen jämför kundnummer skiftlägesokänsligt och utan avslutande blanksteg (MySQL), så träffen nycklas på det
        foreach ($todo as $n) {
            $want[strtolower(rtrim($n))][] = $n;
        }
        foreach ($this->omsHasT('contact_omsattning_customer') ? ['contact_omsattning_customer_t', 'contact_omsattning_customer'] : ['contact_omsattning_customer'] as $table) {
            foreach (array_chunk($todo, 200) as $chunk) {
                $sql = 'SELECT address1, address2, city, org_digits, customer_number FROM ' . $table
                    . ' WHERE tenant_id = ? AND company = ? AND customer_number IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
                foreach (flow_tenant_query($this->pdo, $sql, [$company, ...$chunk])->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    foreach ($want[strtolower(rtrim((string) $row['customer_number']))] ?? [] as $n) {
                        $found[$n] ??= $row;
                    }
                }
            }
            $todo = array_values(array_filter($todo, static fn (string $n): bool => !isset($found[$n])));
            if ($todo === []) {
                break;
            }
        }

        return $found;
    }

    /**
     * Redan inlästa fakturor bland $docs (en fråga per 200 nummer, nya tabellen och sedan den gamla för det som saknas): dokumentnummer => rad.
     * Används av den inkrementella synken för att hoppa över kända fakturor utan getInvoice.
     *
     * @param list<string> $docs
     * @return array<string, array{cancelled:int,contact_id:string,address_key:string,matched_by:string,customer_number:string}>
     */
    public function omsattningKnownInvoices(string $company, array $docs): array
    {
        $found = [];
        $todo = array_values(array_unique(array_map('strval', $docs)));
        $want = []; // som omsattningCustomerRows: databasen jämför skiftlägesokänsligt och utan avslutande blanksteg
        foreach ($todo as $d) {
            $want[strtolower(rtrim($d))][] = $d;
        }
        foreach ($this->omsHasT('contact_omsattning_invoice') ? ['contact_omsattning_invoice_t', 'contact_omsattning_invoice'] : ['contact_omsattning_invoice'] as $table) {
            foreach (array_chunk($todo, 200) as $chunk) {
                $sql = 'SELECT document_number, cancelled, contact_id, address_key, matched_by, customer_number FROM ' . $table
                    . ' WHERE tenant_id = ? AND company = ? AND document_number IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
                foreach (flow_tenant_query($this->pdo, $sql, [$company, ...$chunk])->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    foreach ($want[strtolower(rtrim((string) $row['document_number']))] ?? [] as $d) {
                        $found[$d] ??= [
                            'cancelled' => (int) $row['cancelled'],
                            'contact_id' => (string) $row['contact_id'],
                            'address_key' => (string) $row['address_key'],
                            'matched_by' => (string) $row['matched_by'],
                            'customer_number' => (string) $row['customer_number'],
                        ];
                    }
                }
            }
            $todo = array_values(array_filter($todo, static fn (string $d): bool => !isset($found[$d])));
            if ($todo === []) {
                break;
            }
        }

        return $found;
    }

    public function omsattningSaveCustomer(string $driver, string $company, string $number, string $address1, string $address2, string $city, string $org, string $now): void
    {
        $this->omsUpsert($driver, 'contact_omsattning_customer', [$company, $number, $address1, $address2, $city, $org, $now]);
    }

    /** @return array<string, mixed>|null */
    public function omsattningStateRow(string $company): ?array
    {
        return $this->omsRow('contact_omsattning_state', 'phase, page_no, lastmodified, pending_json, cleared, inc_page, updated_at', 'company = ?', [$company]);
    }

    /** Stämplar bara updated_at på bolagets state-rad (båda tabellerna), för turordningen efter ett försök utan sparat tillstånd. */
    public function omsattningTouchState(string $company, string $now): void
    {
        $this->omsExecBoth('contact_omsattning_state', 'UPDATE {t} SET updated_at = ? WHERE tenant_id = ? AND company = ?', [$now, flow_tenant_param(), $company]);
    }

    public function omsattningSaveState(string $driver, string $company, string $phase, int $pageNo, string $lastmodified, string $pending, int $cleared, int $incPage, string $now): void
    {
        $this->omsUpsert($driver, 'contact_omsattning_state', [$company, $phase, $pageNo, $lastmodified, $pending, $cleared, $incPage, $now]);
    }

    /** @return list<array<string, mixed>> */
    public function omsattningCompanyInvoices(string $company): array
    {
        $sql = 'SELECT contact_id, address_key, matched_by, ex_vat_ore, cancelled FROM ' . $this->omsRead('contact_omsattning_invoice') . ' WHERE tenant_id = ? AND company = ?';
        $stmt = flow_tenant_query($this->pdo, $sql, [$company]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<string> */
    public function omsattningDistinctContacts(string $company): array
    {
        $sql = 'SELECT DISTINCT contact_id FROM ' . $this->omsRead('contact_omsattning_invoice') . ' WHERE tenant_id = ? AND company = ? AND contact_id <> \'\'';
        $stmt = flow_tenant_query($this->pdo, $sql, [$company]);
        $ids = [];
        while ($id = $stmt->fetchColumn()) {
            $ids[] = (string) $id;
        }

        return $ids;
    }

    public function omsattningDeleteCompanyInvoices(string $company): void
    {
        $this->omsExecBoth('contact_omsattning_invoice', 'DELETE FROM {t} WHERE tenant_id = ? AND company = ?', [flow_tenant_param(), $company]);
    }

    /**
     * Kontaktgren mot inkorg_contacts för inkorgssök (contact_id IN, icke-korrelerad). Anroparen binder tenant_id och sedan q tre gånger.
     * Kolumnen contact_id kommer från den yttre inkorg_list-frågan.
     */
    public static function inboxListSearchExistsSql(bool $mysql): string
    {
        if ($mysql) {
            $name = "LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(c.row_json, '$.name')), ''))";
            $emails = "LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(c.row_json, '$.emails')), ''))";
        } else {
            $name = "lower(COALESCE(json_extract(c.row_json, '$.name'), ''))";
            $emails = "lower(COALESCE(json_extract(c.row_json, '$.emails'), ''))";
        }

        // Icke-korrelerad IN i stället för korrelerad EXISTS: MySQL materialiserar kontaktträffarna en gång
        // i stället för att köra underfrågan för varje stängd rad (KOM-176). Samma träffar, samma argumentordning.
        return "contact_id <> '' AND contact_id IN (SELECT c.id FROM inkorg_contacts c WHERE c.tenant_id = ?"
            . ' AND (instr(lower(c.email), ?) > 0 OR instr(' . $name . ', ?) > 0 OR instr(' . $emails . ', ?) > 0))';
    }

    // CRM (contact_relation): kontaktfrågorna ligger här, relationstabellen skrivs i src/crm. Alla med tenant_id = ? och LIMIT.

    /** @return list<array<string, mixed>> */
    public function crmJobBatch(int $tenant, string $cursor, string $beforeGrok, string $before, int $limit): array
    {
        $st = $this->pdo->prepare('SELECT c.id AS id, c.owner_email AS owner_email, r.step AS step FROM contacts c LEFT JOIN contact_relation r ON r.tenant_id = c.tenant_id AND r.contact_id = c.id WHERE c.tenant_id = ? AND c.id > ? AND (r.contact_id IS NULL OR (r.source = \'auto\' AND r.updated_at < CASE WHEN r.step = \'grok\' THEN ? ELSE ? END)) ORDER BY c.id LIMIT ' . max(1, $limit));
        $st->execute([$tenant, $cursor, $beforeGrok, $before]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<string> $ids @return list<array<string, mixed>> */
    public function crmEmailsFor(int $tenant, array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, email FROM contact_emails WHERE tenant_id = ? AND contact_id IN (' . $in . ') LIMIT 1000';
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge([$tenant], $ids));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function crmList(int $tenant, string $filter, int $limit, int $offset): array
    {
        $sql = 'SELECT c.id AS contact_id, c.row_json, c.owner_name_fold, COALESCE(r.relation, \'okänd\') AS relation, COALESCE(r.source, \'\') AS source, COALESCE(r.confidence, 0) AS confidence
            FROM contacts c LEFT JOIN contact_relation r ON r.tenant_id = c.tenant_id AND r.contact_id = c.id
            WHERE c.tenant_id = ?';
        $args = [$tenant];
        if ($filter === 'okänd') {
            $sql .= ' AND (r.contact_id IS NULL OR r.relation = ?)';
            $args[] = 'okänd';
        } elseif ($filter !== '') {
            $sql .= ' AND r.relation = ?';
            $args[] = $filter;
        }
        $sql .= ' ORDER BY c.updated_at DESC, c.id LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $st = $this->pdo->prepare($sql);
        $st->execute($args);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function crmRelationGroups(int $tenant): array
    {
        $st = $this->pdo->prepare('SELECT r.relation AS relation, COUNT(*) AS n FROM contact_relation r JOIN contacts c ON c.tenant_id = r.tenant_id AND c.id = r.contact_id WHERE r.tenant_id = ? AND c.tenant_id = ? GROUP BY r.relation LIMIT 20');
        $st->execute([$tenant, $tenant]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function crmContactCount(int $tenant): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = ? LIMIT 1');
        $st->execute([$tenant]);

        return (int) $st->fetchColumn();
    }

    public function crmContactExists(int $tenant, string $contactId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM contacts WHERE tenant_id = ? AND id = ? LIMIT 1');
        $st->execute([$tenant, $contactId]);
        $ok = $st->fetchColumn() !== false;
        $st->closeCursor();

        return $ok;
    }

    /** @return list<array<string, mixed>> */
    public function crmUnclassifiedRecent(int $tenant, string $since, int $limit): array
    {
        $st = $this->pdo->prepare('SELECT c.id AS contact_id, c.row_json AS row_json, c.owner_name_fold AS fold, c.created_at AS created_at FROM contact_relation r JOIN contacts c ON c.tenant_id = r.tenant_id AND c.id = r.contact_id WHERE r.tenant_id = ? AND c.tenant_id = ? AND r.relation = \'okänd\' AND r.source = \'auto\' AND c.created_at >= ? ORDER BY c.created_at DESC LIMIT ' . max(1, $limit));
        $st->execute([$tenant, $tenant, $since]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function crmUnclassifiedRecentCount(int $tenant, string $since): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM contact_relation r JOIN contacts c ON c.tenant_id = r.tenant_id AND c.id = r.contact_id WHERE r.tenant_id = ? AND c.tenant_id = ? AND r.relation = \'okänd\' AND r.source = \'auto\' AND c.created_at >= ? LIMIT 1');
        $st->execute([$tenant, $tenant, $since]);

        return (int) $st->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function crmDetail(int $tenant, string $contactId): ?array
    {
        $st = $this->pdo->prepare('SELECT c.id AS contact_id, c.row_json AS row_json, c.owner_name_fold AS fold, r.relation AS relation, r.source AS source, r.confidence AS confidence, r.reason AS reason, r.updated_at AS updated_at FROM contacts c LEFT JOIN contact_relation r ON r.tenant_id = c.tenant_id AND r.contact_id = c.id WHERE c.tenant_id = ? AND c.id = ? LIMIT 1');
        $st->execute([$tenant, $contactId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $row : null;
    }
}

function flow_contacts_repo(PDO $pdo): ContactRepository
{
    return ContactRepository::on($pdo);
}


/**
 * @param list<mixed> $params
 * @return list<array<string, mixed>>
 */
function flow_contacts_audience_rows(PDO $pdo, string $whereSql, array $params, int $limit, int $offset): array
{
    $sql = 'SELECT id, owner_email, email2, email3, owner_name_fold FROM contacts WHERE tenant_id = ? AND ('
        . $whereSql
        . ') ORDER BY id LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

/**
 * Keyset-variant av flow_contacts_audience_rows: rader med id > $afterId, i id-ordning. Ingen OFFSET (O(n) totalt).
 * id är primärnyckel (NOT NULL). En rad med tomt id utesluts av id > '' och kan normalt inte finnas.
 *
 * @param list<mixed> $params
 * @return list<array<string, mixed>>
 */
function flow_contacts_audience_rows_after(PDO $pdo, string $whereSql, array $params, int $limit, string $afterId): array
{
    $sql = 'SELECT id, owner_email, email2, email3, owner_name_fold FROM contacts WHERE tenant_id = ? AND ('
        . $whereSql
        . ') AND id > ? ORDER BY id LIMIT ' . $limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([flow_tenant_param()], array_values($params), [$afterId]));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}
