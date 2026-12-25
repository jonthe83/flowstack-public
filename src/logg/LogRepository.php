<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/users/WhoPickRepository.php';
require_once dirname(__DIR__) . '/webshop/WebshopRepository.php';

/**
 * Enda stället som kör SQL mot log_docs och log_lines.
 * CREATE TABLE för log_graph_week och log_graph_events ligger kvar här,
 * som i flow_log_ensure. DML mot de tabellerna ligger i GraphLogRepository.
 * Veckologgens frågor (calendar_event och dokumentet calendar_log) ligger här.
 * SQLite och MySQL. Inget utskick.
 * Anropare utanför lagret fortsätter anropa flow_log_*-funktionerna.
 */

final class LogRepository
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

    public function ensure(): void
    {
        flow_log_ensure($this->pdo);
    }

    public function tableExists(string $table): bool
    {
        return flow_log_table_exists($this->pdo, $table);
    }

    public function docGet(string $key): ?array
    {
        return flow_log_doc_get_pdo($this->pdo, $key);
    }

    /** @param array<string, mixed> $data */
    public function docPut(string $key, array $data): void
    {
        flow_log_doc_put_pdo($this->pdo, $key, $data);
    }

    /** Plattformsdokument (tenant_id 0, inte kundbundet). Bara för gemensamma listor som aldrig visas i appen. */
    public function docGetGlobal(string $key): ?array
    {
        return flow_log_doc_get_global_pdo($this->pdo, $key);
    }

    /** @param array<string, mixed> $data */
    public function docPutGlobal(string $key, array $data): void
    {
        flow_log_doc_put_global_pdo($this->pdo, $key, $data);
    }

    /** @return list<mixed>|false */
    public function distinctKinds(): array|false
    {
        $names = flow_tenant_query($this->pdo, 'SELECT DISTINCT kind FROM log_lines WHERE tenant_id = ?')->fetchAll(PDO::FETCH_COLUMN);

        return is_array($names) ? $names : false;
    }

    /**
     * Storleksdiagnos: bara kind och siffror, aldrig payload.
     *
     * @return list<array{kind:string,rows:int,bytes:int}>
     */
    public function kindSizes(): array
    {
        $rows = flow_tenant_query($this->pdo, 'SELECT kind, COUNT(*) AS n, SUM(LENGTH(payload)) AS b FROM log_lines WHERE tenant_id = ? GROUP BY kind ORDER BY b DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => ['kind' => (string) $r['kind'], 'rows' => (int) $r['n'], 'bytes' => (int) $r['b']], $rows ?: []);
    }

    /**
     * De $n nyaste app_error-raderna (payload), nyast först. Begränsad läsning för fel-sidan, ingen COUNT av hela typen.
     *
     * @return list<string>
     */
    public function appErrorTail(int $n): array
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ? ORDER BY id DESC' . flow_sql_limit_clause(max(1, min(2000, $n))));
        $stmt->execute([flow_tenant_param(), 'app_error']);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? array_values(array_filter($rows, static fn ($p): bool => is_string($p) && $p !== '')) : [];
    }

    public function appErrorRecentStatement(): PDOStatement
    {
        $stmt = $this->pdo->prepare('SELECT id, payload FROM log_lines WHERE tenant_id = ? AND kind = ? ORDER BY id DESC LIMIT 200');
        $stmt->execute([flow_tenant_param(), 'app_error']);

        return $stmt;
    }

    /**
     * Felloggens nyaste rader för läs-API:t (src/fellogg_api.php). Bara SELECT, ingen ensure. Index (tenant_id, kind).
     * Fingeravtryck och yta förfiltreras med LIKE på payload (json_encode utan mellanslag); domänen kontrollerar exakt.
     *
     * @return list<string> payload
     */
    public function appErrorNewest(int $limit, string $since = '', string $fingerprint = '', string $surface = ''): array
    {
        $sql = 'SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ?';
        $params = [flow_tenant_param(), 'app_error'];
        if ($since !== '') {
            $sql .= ' AND at >= ?';
            $params[] = $since;
        }
        $like = static fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
        if ($fingerprint !== '') {
            $sql .= " AND payload LIKE ? ESCAPE '!'";
            $params[] = '%"fingerprint":"' . $like($fingerprint) . '%';
        }
        if ($surface !== '') {
            $sql .= " AND payload LIKE ? ESCAPE '!'";
            $params[] = '%"surface":"' . $like($surface) . '"%';
        }
        $sql .= ' ORDER BY at DESC, id DESC' . flow_sql_limit_clause(max(1, min(200, $limit)));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? array_values(array_filter($rows, 'is_string')) : [];
    }

    /**
     * Plattformsvägen i felloggen: en annan kunds app_error med UTTRYCKLIGT tenant_id (aldrig flow_tenant_param). Bara
     * SELECT. Anropas bara via flow_fellogg_rows() (src/platform_status/PlatformStatusDomain.php) efter flow_is_platform_admin().
     *
     * @return list<string> payload
     */
    public function appErrorNewestForTenant(int $tenantId, int $limit): array
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ? ORDER BY at DESC, id DESC' . flow_sql_limit_clause(max(1, min(200, $limit))));
        $stmt->execute([$tenantId, 'app_error']);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? array_values(array_filter($rows, 'is_string')) : [];
    }

    /**
     * Kundvyn i felloggen: en kunds app_error med `at` från och med $since (Y-m-d H:i:s), nyast först, tak 2000. Uttryckligt
     * tenant_id (aldrig flow_tenant_param). Bara SELECT; kundfiltret (röda ≤48 h) körs efteråt i PlatformStatusDomain.
     *
     * @return list<string> payload
     */
    public function appErrorSinceForTenant(int $tenantId, string $since, int $limit = 2000): array
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ? AND at >= ? ORDER BY at DESC, id DESC' . flow_sql_limit_clause(max(1, min(2000, $limit))));
        $stmt->execute([$tenantId, 'app_error', $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? array_values(array_filter($rows, 'is_string')) : [];
    }

    /**
     * app_error efter markören $afterId, äldst först, för felloggens GitHub-steg (src/fellogg_github.php). Bara SELECT.
     * Index log_lines_tenant (tenant_id, kind) och PRIMARY KEY (id). $since ('' = ingen) begränsar första varvet.
     *
     * @return list<array{id:int, payload:string}>
     */
    public function appErrorAfter(int $afterId, string $since, int $limit): array
    {
        $sql = 'SELECT id, payload FROM log_lines WHERE tenant_id = ? AND kind = ? AND id > ?';
        $params = [flow_tenant_param(), 'app_error', max(0, $afterId)];
        if ($since !== '') {
            $sql .= ' AND at >= ?';
            $params[] = $since;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY id ASC' . flow_sql_limit_clause(max(1, min(500, $limit))));
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (is_string($r['payload'] ?? null)) {
                $out[] = ['id' => (int) $r['id'], 'payload' => $r['payload']];
            }
        }

        return $out;
    }

    public function updateAppErrorLine(string $hash, string $at, string $payload, int $id): void
    {
        $tenant = flow_tenant_param();
        $hash = flow_log_line_key($hash, $tenant);
        $upd = $this->pdo->prepare('UPDATE log_lines SET line_hash = ?, at = ?, payload = ? WHERE tenant_id = ? AND id = ? AND kind = ?');
        $upd->execute([$hash, $at, $payload, $tenant, $id, 'app_error']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function calendarEventIdPayloads(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, payload FROM log_lines WHERE tenant_id = ? AND kind = ?');
        $stmt->execute([flow_tenant_param(), 'calendar_event']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<int> $ids */
    public function deleteLineIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $deleteSql = 'DELETE FROM log_lines WHERE tenant_id = ? AND id IN (' . $marks . ')';
        $this->pdo->prepare($deleteSql)->execute(array_merge([flow_tenant_param()], array_values($ids)));
    }

    public function deleteLinesByKind(string $kind): void
    {
        $this->pdo->prepare('DELETE FROM log_lines WHERE tenant_id = ? AND kind = ?')->execute([flow_tenant_param(), $kind]);
    }

    /** Raderar en typ för en kund. $before tom = alla rader, annars bara at < $before. Returnerar antal borttagna. */
    public function deleteLinesByKindForTenant(int $tenantId, string $kind, string $before = ''): int
    {
        $sql = 'DELETE FROM log_lines WHERE tenant_id = ? AND kind = ?';
        $params = [$tenantId, $kind];
        if ($before !== '') {
            $sql .= ' AND at < ?';
            $params[] = $before;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    public function lineKindExists(string $kind): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM log_lines WHERE tenant_id = ? AND kind = ? LIMIT 1');
        $stmt->execute([flow_tenant_param(), $kind]);

        return (bool) $stmt->fetchColumn();
    }

    public function docKeyPresent(string $table, string $key): bool
    {
        if ($table === 'json_docs') {
            $table = flow_json_doc_table_for_key($this->pdo, $key); // json_docs_t, med läsreserv till gamla samma kund
        }
        $docSql = 'SELECT 1 FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . 'doc_key = ? LIMIT 1';
        $stmt = $this->pdo->prepare($docSql);
        $stmt->execute(flow_tenant_args($table, [$table === 'log_docs' ? flow_tenant_scoped_key($key) : $key]));

        return (bool) $stmt->fetchColumn();
    }

    /**
     * @param list<mixed> $params
     * @return list<mixed>
     */
    public function calendarDocColumn(string $table, string $where, array $params): array
    {
        if ($table === 'json_docs') {
            $table = flow_json_doc_table_for_key($this->pdo, (string) $params[0]); // första parametern är alltid doc_key
        }
        if (flow_log_is_mysql($this->pdo)) {
            $sql = 'SELECT jt.entry FROM ' . $table . ', JSON_TABLE(' . $table . '.payload, \'$.entries[*]\' COLUMNS (
            entry JSON PATH \'$\',
            starts_at VARCHAR(40) PATH \'$.starts_at\',
            ends_at VARCHAR(40) PATH \'$.ends_at\',
            prev_starts_at VARCHAR(40) PATH \'$.prev_starts_at\',
            prev_ends_at VARCHAR(40) PATH \'$.prev_ends_at\',
            booking_id VARCHAR(40) PATH \'$.booking_id\',
            entry_id VARCHAR(40) PATH \'$.id\'
        )) AS jt WHERE ' . $table . '.tenant_id = ? AND ' . $table . '.doc_key = ? AND (' . $where . ')';
        } else {
            $sql = 'SELECT j.value FROM ' . $table . ', json_each(' . $table . '.payload, \'$.entries\') AS j WHERE ' . $table . '.tenant_id = ? AND ' . $table . '.doc_key = ? AND (' . $where . ')';
        }
        if ($table === 'log_docs') { // json_docs har en global doc_key (flow_sql_doc_put) och får nyckeln oförändrad
            $params[0] = flow_tenant_scoped_key((string) $params[0]); // första parametern är alltid doc_key
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $params)); // $table är log_docs eller json_docs, båda tenant-tabeller
        $column = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($column) ? $column : [];
    }

    /**
     * @param list<mixed> $params
     * @return list<mixed>
     */
    public function calendarEventPayloads(string $where, array $params): array
    {
        $sql = 'SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = \'calendar_event\' AND (' . $where . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $params));
        $column = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($column) ? $column : [];
    }

    /** @return list<mixed> */
    public function calendarPayloadsSince(string $kind, string $since): array
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ? AND at >= ? LIMIT 2000');
        $stmt->execute([flow_tenant_param(), $kind, $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!is_array($rows)) {
            throw new PDOException('Frågan gick inte att läsa.');
        }

        return $rows;
    }
}

function flow_log_repo(PDO $pdo): LogRepository
{
    return LogRepository::on($pdo);
}

function flow_log_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function flow_log_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('log_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    // Kalenderns GET är ett läsfragment. CREATE där gör implicit commit och
    // kan kasta. Noteringen är en vanlig INSERT och ska ändå igenom.
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    $done[$pdo] = true;
    if (flow_log_is_mysql($pdo)) {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS log_docs (
                doc_key VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (doc_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS log_lines (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                kind VARCHAR(32) NOT NULL,
                line_hash CHAR(64) NOT NULL,
                at VARCHAR(40) NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY log_lines_kind_hash (kind, line_hash),
                KEY log_lines_kind_at (kind, at),
                KEY log_lines_kind_id (kind, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        try {
            $idx = $pdo->query("SHOW INDEX FROM log_lines WHERE Key_name = 'log_lines_kind_id'");
            $has = $idx instanceof PDOStatement && $idx->fetch() !== false;
            if (!$has) {
                $pdo->exec('ALTER TABLE log_lines ADD INDEX log_lines_kind_id (kind, id)');
            }
        } catch (Throwable) {
        }
        WhoPickRepository::on($pdo)->ensureLogSchema();
        $pdo->exec(WebshopRepository::mysqlSchemaSql());
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS log_graph_week (
                cache_key VARCHAR(255) NOT NULL,
                tenant_id INT NOT NULL,
                cached_at INT NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (cache_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS log_graph_events (
                email VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                booking_id INT UNSIGNED NOT NULL,
                event_id TEXT NOT NULL,
                PRIMARY KEY (email, booking_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        flow_ensure_tenant_indexes($pdo, 'mysql', ['log_graph_week', 'log_graph_events', 'log_docs', 'log_lines']);
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS log_docs (
            doc_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS log_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            kind TEXT NOT NULL,
            line_hash TEXT NOT NULL,
            at TEXT NOT NULL,
            payload TEXT NOT NULL,
            UNIQUE (kind, line_hash)
        )'
    );
    try {
        $pdo->exec('CREATE INDEX IF NOT EXISTS log_lines_kind_at ON log_lines (kind, at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS log_lines_kind_id ON log_lines (kind, id)');
    } catch (Throwable) {
        // Migrate-schemat har line_key och saknar id. Indexet får inte fälla läsningen.
    }
    WhoPickRepository::on($pdo)->ensureLogSchema();
    $pdo->exec(WebshopRepository::sqliteSchemaSql());
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS log_graph_week (
            cache_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            cached_at INTEGER NOT NULL,
            payload TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS log_graph_events (
            email TEXT NOT NULL,
            tenant_id INTEGER NOT NULL,
            booking_id INTEGER NOT NULL,
            event_id TEXT NOT NULL,
            PRIMARY KEY (email, booking_id)
        )'
    );
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['log_graph_week', 'log_graph_events', 'log_docs', 'log_lines']);
}

function flow_log_table_exists(PDO $pdo, string $table): bool
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return true;
    }
    try {
        if (flow_log_is_mysql($pdo)) {
            $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $stmt->execute([$table]);
            return (bool) $stmt->fetchColumn();
        }
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

function flow_log_doc_get_pdo(PDO $pdo, string $key): ?array
{
    $stmt = $pdo->prepare('SELECT payload FROM log_docs WHERE tenant_id = ? AND doc_key = ?');
    $stmt->execute([flow_tenant_param(), flow_tenant_scoped_key($key)]); // PK doc_key är global: kund > 1 får suffix
    $raw = $stmt->fetchColumn();
    if (($raw === false || $raw === '') && flow_tenant_scoped_key($key) !== $key) {
        // Läsreserv för rader skrivna före suffixet: gammal nyckel, samma tenant_id. Inget flyttas; nästa put skriver den suffixade.
        $stmt->execute([flow_tenant_param(), $key]);
        $raw = $stmt->fetchColumn();
    }
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function flow_log_doc_put_pdo(PDO $pdo, string $key, array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return;
    }
    $at = flow_log_now();
    $key = flow_tenant_scoped_key($key); // PK doc_key är global: kund > 1 får suffix, så kunderna aldrig delar rad
    $insert = 'INSERT INTO log_docs (tenant_id, doc_key, payload, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
    if (flow_log_is_mysql($pdo)) {
        $sql = $insert . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)';
    } else {
        $sql = $insert . ' ON CONFLICT(doc_key) DO UPDATE SET payload = excluded.payload, updated_at = excluded.updated_at';
    }
    flow_tenant_upsert($pdo, 'log_docs', ['doc_key' => $key], $insert, $sql, [$key, $json, $at]);
}

/** Plattformsrader i log_docs har tenant_id 0 (ingen kund): ingen kunds docGet/docPut når dem, och de blandar inte kunder. */
function flow_log_doc_get_global_pdo(PDO $pdo, string $key): ?array
{
    $stmt = $pdo->prepare('SELECT payload FROM log_docs WHERE tenant_id = ? AND doc_key = ?');
    $stmt->execute([0, $key]);
    $raw = $stmt->fetchColumn();
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

    return is_array($data) ? $data : null;
}

function flow_log_doc_put_global_pdo(PDO $pdo, string $key, array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return;
    }
    $at = flow_log_now();
    $update = $pdo->prepare('UPDATE log_docs SET payload = ?, updated_at = ? WHERE tenant_id = ? AND doc_key = ?');
    if (flow_log_doc_get_global_pdo($pdo, $key) !== null) {
        $update->execute([$json, $at, 0, $key]);

        return;
    }
    try {
        $pdo->prepare('INSERT INTO log_docs (tenant_id, doc_key, payload, updated_at) VALUES (0, ?, ?, ?)')->execute([$key, $json, $at]);
    } catch (PDOException $e) {
        if (!flow_pdo_is_duplicate($e)) {
            throw $e;
        }
        $update->execute([$json, $at, 0, $key]); // en annan tick hann före
    }
}

/**
 * Lagrad line_hash. UNIQUE (kind, line_hash) är global: kund 1 behåller hashen, kund N>1 får en egen
 * (sha256 av «tN:» + hashen), så att en identisk rad hos en annan kund inte ignoreras tyst.
 */
function flow_log_line_key(string $hash, ?int $tenant = null): string
{
    $tenant ??= function_exists('flow_tenant_param') ? flow_tenant_param() : 1; // utan tenant-kontext (migrering/test): kund 1

    return $tenant > 1 ? hash('sha256', 't' . $tenant . ':' . $hash) : $hash;
}

/**
 * Av $hashes (radhashar från en fil) de som redan finns för kund och kind. Ett svep med IN-listor
 * om högst 500, i stället för en fråga per rad (fel #577). Läser aldrig hela loggen.
 *
 * @param list<string> $hashes
 * @return array<string, true>
 */
function flow_log_line_hash_set(PDO $pdo, string $kind, array $hashes): array
{
    $keys = array_values(array_unique(array_map('flow_log_line_key', $hashes)));
    $set = [];
    foreach (array_chunk($keys, 500) as $chunk) {
        $sql = 'SELECT line_hash FROM log_lines WHERE tenant_id = ? AND kind = ? AND line_hash IN ('
            . implode(',', array_fill(0, count($chunk), '?')) . ')';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param(), $kind], $chunk));
        while (($hash = $stmt->fetchColumn()) !== false) {
            $set[(string) $hash] = true;
        }
    }
    return $set;
}

function flow_log_line_exists(PDO $pdo, string $kind, string $hash): bool
{
    $hash = flow_log_line_key($hash);
    $stmt = $pdo->prepare('SELECT 1 FROM log_lines WHERE tenant_id = ? AND kind = ? AND line_hash = ?');
    $stmt->execute([flow_tenant_param(), $kind, $hash]);
    return (bool) $stmt->fetchColumn();
}

function flow_log_line_insert(PDO $pdo, string $kind, string $hash, string $at, string $payload): void
{
    // Ett och samma tenant för nyckeln och kolumnen tenant_id, så de aldrig glider isär.
    $tenant = flow_tenant_param();
    $hash = flow_log_line_key($hash, $tenant);
    $sql = flow_log_is_mysql($pdo)
        ? 'INSERT IGNORE INTO log_lines (tenant_id, kind, line_hash, at, payload) VALUES (?, ?, ?, ?, ?)'
        : 'INSERT OR IGNORE INTO log_lines (tenant_id, kind, line_hash, at, payload) VALUES (?, ?, ?, ?, ?)';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tenant, $kind, $hash, $at, $payload]);
    if ($stmt->rowCount() > 0) {
        return;
    }
    // 0 rader: avsiktlig dedupe om raden redan är den här kundens, annars en tyst krock (R1/R3).
    $sqlCheck = 'SELECT 1 FROM log_lines WHERE tenant_id = ? AND kind = ? AND line_hash = ?';
    $check = $pdo->prepare($sqlCheck);
    $check->execute([$tenant, $kind, $hash]);
    if ($check->fetchColumn()) {
        return;
    }
    error_log('flow log_lines krock: kind=' . $kind . ' tenant=' . $tenant . ' raden skrevs inte och finns inte hos kunden');
    if (function_exists('flow_log_append_failed')) {
        flow_log_append_failed($kind, 'krock line_hash tenant ' . $tenant);
    }
}

function flow_log_line_count(PDO $pdo, string $kind): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM log_lines WHERE tenant_id = ? AND kind = ?');
    $stmt->execute([flow_tenant_param(), $kind]);
    return (int) $stmt->fetchColumn();
}

/** Antal rader av en sort sedan $since (samma tidsformat som loggens at, c). Bara ett tal. */
function flow_log_line_count_since(PDO $pdo, string $kind, string $since): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM log_lines WHERE tenant_id = ? AND kind = ? AND at >= ?');
    $stmt->execute([flow_tenant_param(), $kind, $since]);

    return (int) $stmt->fetchColumn();
}

/**
 * Payload-rader. Migrate-tabellen saknar id, log_store har id.
 *
 * @return list<array<string, mixed>>|null
 */
function flow_log_lines_payloads(PDO $pdo, string $kind): ?array
{
    $queries = [
        'SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ?',
        'SELECT payload FROM log_lines WHERE tenant_id = ? AND kind = ? ORDER BY id ASC',
    ];
    foreach ($queries as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([flow_tenant_param(), $kind]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $payload) {
                if (!is_string($payload) || $payload === '') {
                    continue;
                }
                $row = json_decode($payload, true);
                if (is_array($row)) {
                    $out[] = $row;
                }
            }

            return $out;
        } catch (Throwable) {
            continue;
        }
    }

    return null;
}

function flow_log_who_diag_prune(PDO $pdo): void
{
    $cut = flow_log_who_diag_cutoff();
    $pdo->prepare("DELETE FROM log_lines WHERE tenant_id = ? AND kind = 'who_diag' AND at <> '' AND at < ?")->execute([flow_tenant_param(), $cut]);
    $ids = flow_tenant_query($pdo, "SELECT id FROM log_lines WHERE tenant_id = ? AND kind = 'who_diag' ORDER BY id DESC LIMIT 3000")->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 3000) {
        return;
    }
    $min = (int) min(array_map('intval', $ids));
    $pdo->prepare("DELETE FROM log_lines WHERE tenant_id = ? AND kind = 'who_diag' AND id < ?")->execute([flow_tenant_param(), $min]);
}

/** Dygn som loggrader behålls. Rensningen och återimporten (backfill, JSONL) använder samma gräns. 60 dygn sedan Chefen 2026-11-26 (förut 180). */
function flow_log_retention_days(): int
{
    return 60;
}

/** Typer som rensas på ålder (ägarbeslut 22/11; test_lead och omtago_reopen Chefen 2026-11-26). who_diag och app_error har egen rensning. */
function flow_log_retention_kinds(): array
{
    return ['reminder_hook', 'reminder_follow', 'calendar_event', 'mail_system', 'test_lead', 'omtago_reopen'];
}

/**
 * Tar bort rader äldre än $days dygn för en typ, 500 per DELETE och högst 40 varv per anrop
 * (resten tas nästa dygn). $timeUp (om satt) frågas före varje varv. Rader utan tid (at tomt) kan inte åldersbestämmas och lämnas.
 * Returnerar antal borttagna rader.
 */
function flow_log_retention_prune(PDO $pdo, string $kind, int $days = 180, ?int $now = null, ?callable $timeUp = null): int
{
    if (!in_array($kind, flow_log_retention_kinds(), true)) {
        return 0;
    }
    $cut = date('Y-m-d H:i:s', ($now ?? time()) - max(1, $days) * 86400);
    $sel = $pdo->prepare("SELECT id FROM log_lines WHERE tenant_id = ? AND kind = ? AND at <> '' AND at < ? ORDER BY id LIMIT 500");
    $removed = 0;
    for ($round = 0; $round < 40; $round++) {
        if ($timeUp !== null && $timeUp()) {
            break;
        }
        $sel->execute([flow_tenant_param(), $kind, $cut]);
        $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($ids === []) {
            break;
        }
        $del = $pdo->prepare('DELETE FROM log_lines WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $del->execute(array_merge([flow_tenant_param()], $ids));
        $removed += $del->rowCount();
    }

    return $removed;
}

/** Billig delad stämpel (tom fil, filemtime) för att strypa kontroller över requests. Ej skrivbar katalog = aldrig färsk. */
/** Databasens identitet ur configen (ingen SQL): en stämpel får inte gälla en annan databas i samma datakatalog. */
function flow_log_db_identity(): string
{
    $db = flow_config()['db'] ?? [];
    $m = is_array($db['mysql'] ?? null) ? $db['mysql'] : [];
    $id = ((string) ($db['driver'] ?? '')) . '|' . (string) ($db['sqlite_path'] ?? '') . '|' . (string) ($m['host'] ?? '') . '|' . (string) ($m['name'] ?? '');

    return substr(sha1($id), 0, 10);
}

function flow_log_stamp_path(string $name): string
{
    return flow_fellogg_data_dir() . '/.stamp-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
}

function flow_log_stamp_fresh(string $name, int $ttl): bool
{
    $mtime = @filemtime(flow_log_stamp_path($name));

    return $mtime !== false && time() - $mtime < $ttl && time() >= $mtime;
}

function flow_log_stamp_touch(string $name): bool
{
    return @touch(flow_log_stamp_path($name));
}

/**
 * Tar bort äldsta app_error-rader när taket 10 MB passeras. Kontrollen (SUM över
 * hela kinden) körs högst en gång per request och 60 s per tenant; en rad kan alltså
 * överskrida taket med en minuts loggning. Går stämpeln inte att skriva körs den som förut.
 */
function flow_log_app_error_trim(PDO $pdo, bool $force = false): void
{
    $max = 10 * 1024 * 1024;
    if (!$force) {
        $ran = flow_pdo_cache('app_error_trim');
        $key = flow_tenant_param();
        $done = isset($ran[$pdo]) ? $ran[$pdo] : [];
        // Tidpunkt per tenant (inte bara "gjort"): en lång process (tick/cli/worker) trimmar igen efter 60 s. Framtida tid blockerar inte.
        if (isset($done[$key]) && time() >= $done[$key] && time() - $done[$key] < 60) {
            return;
        }
        $stamp = 'apperr-trim-' . flow_log_db_identity() . '-' . $key;
        if (flow_log_stamp_fresh($stamp, 60)) {
            $done[$key] = time();
            $ran[$pdo] = $done;
            return;
        }
        if (flow_log_stamp_touch($stamp)) {
            $done[$key] = time();
            $ran[$pdo] = $done;
        }
    }
    $sum = (int) flow_tenant_query($pdo, "SELECT COALESCE(SUM(LENGTH(payload)), 0) FROM log_lines WHERE tenant_id = ? AND kind = 'app_error'")->fetchColumn();
    while ($sum > $max) {
        $row = flow_tenant_query($pdo, "SELECT id, LENGTH(payload) AS n FROM log_lines WHERE tenant_id = ? AND kind = 'app_error' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        $pdo->prepare('DELETE FROM log_lines WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), (int) $row['id']]);
        $sum -= (int) ($row['n'] ?? 0);
    }
}

/** @return array{duplicate_rows:int,removed:int} */
function flow_log_dedupe_kind(PDO $pdo, string $kind, bool $dry): array
{
    $stmt = $pdo->prepare(
        'SELECT line_hash, COUNT(*) AS n, MIN(id) AS keep_id FROM log_lines WHERE tenant_id = ? AND kind = ? GROUP BY line_hash HAVING COUNT(*) > 1'
    );
    $stmt->execute([flow_tenant_param(), $kind]);
    $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($groups)) {
        return ['duplicate_rows' => 0, 'removed' => 0];
    }
    $duplicateRows = 0;
    foreach ($groups as $group) {
        $duplicateRows += max(0, (int) ($group['n'] ?? 0) - 1);
    }
    if ($dry || $duplicateRows === 0) {
        return ['duplicate_rows' => $duplicateRows, 'removed' => 0];
    }
    $del = $pdo->prepare('DELETE FROM log_lines WHERE tenant_id = ? AND kind = ? AND line_hash = ? AND id <> ?');
    $removed = 0;
    foreach ($groups as $group) {
        $hash = (string) ($group['line_hash'] ?? '');
        $keep = (int) ($group['keep_id'] ?? 0);
        if ($hash === '' || $keep < 1) {
            continue;
        }
        $del->execute([flow_tenant_param(), $kind, $hash, $keep]);
        $removed += $del->rowCount();
    }
    return ['duplicate_rows' => $duplicateRows, 'removed' => $removed];
}

