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

require_once dirname(__DIR__) . '/search/search_doc_hooks.php';

/**
 * Enda stället som kör SQL mot fullmakt_docs. SQLite och MySQL.
 * Skrivning av en hel rad går via flow_data_write så underhållsspärr
 * och upsert är desamma som tidigare. Anropare skickar värden, inte egen SQL.
 */
final class FullmaktRepository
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

    public function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public static function migrateMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS fullmakt_docs (
    token VARCHAR(64) NOT NULL,
    tenant_id INT NOT NULL,
    status VARCHAR(16) NOT NULL,
    created_at DATETIME DEFAULT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (token),
    KEY fullmakt_docs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS fullmakt_docs (
    token TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    status TEXT NOT NULL,
    created_at TEXT,
    payload TEXT NOT NULL
)
SQL;
    }

    /** @param list<array<string, mixed>> $rows */
    public static function writeRows(array $rows): void
    {
        if (flow_tenant_param() === 1) {
            flow_data_write('fullmakt', $rows);
            self::searchSyncRows(null, $rows);

            return;
        }
        // flow_migrate_upsert släpper bara tenant 1 (flytten från JSON). Kund ≠ 1 skriver sina egna rader här; token är slumpat.
        flow_data_write_guard();
        $pdo = flow_data_pdo();
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('Ingen SQL-databas.');
        }
        foreach ($rows as $row) {
            $token = (string) ($row['token'] ?? '');
            // En token som tillhör en annan kund ger ett fel på primärnyckeln här, och raden skrivs aldrig över.
            $own = $pdo->prepare('SELECT COUNT(*) FROM fullmakt_docs WHERE tenant_id = ? AND token = ?');
            $own->execute([flow_tenant_param(), $token]);
            if ((int) $own->fetchColumn() === 0) {
                $ins = $pdo->prepare('INSERT INTO fullmakt_docs (tenant_id, token, status, created_at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)');
                $ins->execute([$token, (string) $row['status'], $row['created_at'], (string) $row['payload']]);
                continue;
            }
            $upd = $pdo->prepare('UPDATE fullmakt_docs SET status = ?, created_at = ?, payload = ? WHERE tenant_id = ? AND token = ?');
            $upd->execute([(string) $row['status'], $row['created_at'], (string) $row['payload'], flow_tenant_param(), $token]);
        }
        self::searchSyncRows($pdo, $rows);
    }

    /** Söktabellen (search_doc): kopia av raden, aldrig ett fel utåt. En raderad post tas bort ur tabellen. */
    private function searchSync(string $token, string $status, string $payload): void
    {
        try {
            $doc = json_decode($payload, true);
            $doc = is_array($doc) ? $doc : [];
            if (trim((string) ($doc['esign_deleted_at'] ?? '')) !== '') {
                flow_search_doc_delete($this->pdo, 'esign', [$token]);

                return;
            }
            flow_search_doc_esign_upsert($this->pdo, $token, $doc, $status);
        } catch (Throwable $e) {
            error_log('search_doc: krok misslyckades (' . get_class($e) . ')');
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private static function searchSyncRows(?PDO $pdo, array $rows): void
    {
        try {
            $pdo ??= flow_data_pdo();
            if (!$pdo instanceof PDO) {
                return;
            }
            $self = new self($pdo);
            foreach ($rows as $row) {
                $self->searchSync((string) ($row['token'] ?? ''), (string) ($row['status'] ?? ''), (string) ($row['payload'] ?? ''));
            }
        } catch (Throwable $e) {
            error_log('search_doc: krok misslyckades (' . get_class($e) . ')');
        }
    }

    /**
     * Backfill av search_doc: nästa sida rader efter $afterId (token-ordning) som id, status, row_json (= payload).
     *
     * @return list<array{id:string,status:string,row_json:string}>
     */
    public function rowsAfter(string $afterId, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT token AS id, status, payload AS row_json FROM ' . $this->table() . ' WHERE tenant_id = ? AND token > ? ORDER BY token' . flow_sql_limit_clause($limit)
        );
        $stmt->execute([flow_tenant_param(), $afterId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Skriver aldrig över: finns token redan lämnas raden orörd. Sant om raden lades till. */
    public function insertIfMissing(string $token, string $status, ?string $created, string $payload): bool
    {
        $stmt = $this->pdo->prepare(
            ($this->isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE') . ' INTO ' . $this->table()
            . ' (tenant_id, ' . $this->ident('token') . ', ' . $this->ident('status') . ', '
            . $this->ident('created_at') . ', ' . $this->ident('payload') . ') VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)'
        );
        $stmt->execute([$token, $status, $created, $payload]);
        if ($stmt->rowCount() === 1) {
            $this->searchSync($token, $status, $payload);
        }

        return $stmt->rowCount() === 1;
    }

    public function ensureStatusIndex(): void
    {
        // Samma regel som tidigare: allt utom mysql får IF NOT EXISTS.
        $sqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql';
        $sql = 'CREATE INDEX ' . ($sqlite ? 'IF NOT EXISTS ' : '')
            . $this->ident('fullmakt_docs_status')
            . ' ON ' . $this->table()
            . ' (' . $this->ident('status') . ')';
        try {
            $this->pdo->exec($sql);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'Duplicate') !== false || stripos($msg, 'already exists') !== false) {
                return;
            }
            throw $e;
        }
    }

    /**
     * En rad. ok=false betyder att frågan föll, och då ska anroparen inte cacha.
     *
     * @return array{ok:bool,raw:?string}
     */
    public function selectPayload(string $token): array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT payload FROM ' . $this->table() . ' WHERE tenant_id = ? AND token = ?'
            );
            $stmt->execute([flow_tenant_param(), $token]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return ['ok' => false, 'raw' => null];
        }
        if (!is_string($raw) || $raw === '') {
            return ['ok' => true, 'raw' => null];
        }

        return ['ok' => true, 'raw' => $raw];
    }

    /**
     * En rad på token (tenant-filtrerad). null när raden saknas eller frågan föll.
     *
     * @return array<string, mixed>|null
     */
    public function selectRowByToken(string $token): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . $this->ident('token') . ', ' . $this->ident('status') . ', '
                . $this->ident('created_at') . ', ' . $this->ident('payload')
                . ' FROM ' . $this->table() . ' WHERE tenant_id = ? AND ' . $this->ident('token') . ' = ?'
            );
            $stmt->execute([flow_tenant_param(), $token]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Flera dokument i ett svep (kopplade till en kontakt eller affär), senast skapade först.
     *
     * @param list<string> $tokens
     * @return list<array<string, mixed>>
     */
    public function rowsByTokens(array $tokens): array
    {
        $rows = [];
        foreach (array_chunk($tokens, 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT token, status, created_at, payload FROM ' . $this->table() . ' WHERE tenant_id = ? AND token IN (' . $marks . ')';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            array_push($rows, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $rows;
    }

    /** @return list<mixed>|null null när frågan föll */
    public function selectTokensByStatus(string $status): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT token FROM ' . $this->table() . ' WHERE tenant_id = ? AND status = ?'
            );
            $stmt->execute([flow_tenant_param(), $status]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return null;
        }

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>>|null */
    public function selectTokenPayloadByStatus(string $status): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT token, payload FROM ' . $this->table() . ' WHERE tenant_id = ? AND status = ?'
            );
            $stmt->execute([flow_tenant_param(), $status]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }

        return is_array($rows) ? $rows : [];
    }

    /** @return list<mixed>|null */
    public function selectAllTokenColumn(): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . $this->ident('token') . ' FROM ' . $this->table() . ' WHERE tenant_id = ?'
            );
            $stmt->execute([flow_tenant_param()]);
        } catch (Throwable) {
            return null;
        }
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>>|null null när SQL saknas */
    public function selectCatalog(): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT '
                . $this->ident('token') . ', '
                . $this->ident('status') . ', '
                . $this->ident('created_at') . ', '
                . $this->ident('payload')
                . ' FROM ' . $this->table()
                . ' WHERE tenant_id = ?'
                . ' ORDER BY ' . $this->ident('created_at')
            );
            $stmt->execute([flow_tenant_param()]);
        } catch (Throwable) {
            return null;
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>>|null null när frågan föll */
    public function selectCatalogPage(int $limit, int $offset): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT '
                . $this->ident('token') . ', '
                . $this->ident('status') . ', '
                . $this->ident('created_at') . ', '
                . $this->ident('payload')
                . ' FROM ' . $this->table()
                . ' WHERE tenant_id = ?'
                . ' ORDER BY ' . $this->ident('created_at') . ', ' . $this->ident('token')
                . flow_sql_limit_clause($limit, $offset)
            );
            $stmt->execute([flow_tenant_param()]);
        } catch (Throwable) {
            return null;
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> tom lista när frågan föll */
    public function selectProbeRows(): array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT '
                . $this->ident('token') . ', '
                . $this->ident('payload')
                . ' FROM ' . $this->table()
                . ' WHERE tenant_id = ?'
                . ' ORDER BY ' . $this->ident('created_at')
            );
            $stmt->execute([flow_tenant_param()]);
        } catch (Throwable) {
            return [];
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Låst rad under pågående transaktion. FOR UPDATE bara utanför sqlite.
     *
     * @return array{payload:string,status:string}|null
     */
    public function selectPayloadStatus(string $token, bool $forUpdate): ?array
    {
        $sql = 'SELECT payload, status FROM ' . $this->table() . ' WHERE tenant_id = ? AND token = ?';
        if ($forUpdate && !$this->isSqlite()) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'payload' => (string) ($row['payload'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
        ];
    }

    public function markSignedIfPending(string $token, ?string $created, string $payload): int
    {
        $upd = $this->pdo->prepare(
            'UPDATE ' . $this->table()
            . " SET status = ?, created_at = ?, payload = ? WHERE tenant_id = ? AND token = ? AND status <> 'signed'"
        );
        $upd->execute(['signed', $created, $payload, flow_tenant_param(), $token]);
        if ($upd->rowCount() > 0) {
            $this->searchSync($token, 'signed', $payload);
        }

        return $upd->rowCount();
    }

    /** Skriver över en rad som inte är signerad. En signerad rad rörs inte, även när anroparen har en gammal kopia. */
    public function updateUnsigned(string $token, string $status, ?string $created, string $payload): int
    {
        $upd = $this->pdo->prepare(
            'UPDATE ' . $this->table()
            . " SET status = ?, created_at = ?, payload = ? WHERE tenant_id = ? AND token = ? AND status <> 'signed'"
        );
        $upd->execute([$status, $created, $payload, flow_tenant_param(), $token]);
        if ($upd->rowCount() > 0) {
            $this->searchSync($token, $status, $payload);
        }

        return $upd->rowCount();
    }

    /** Raderar kundens rad för token (tenant-filtrerad) och dess post i söktabellen. Antal raderade rader. */
    public function deleteToken(string $token): int
    {
        $del = $this->pdo->prepare('DELETE FROM fullmakt_docs WHERE tenant_id = ? AND token = ?');
        $del->execute([flow_tenant_param(), $token]);
        $count = $del->rowCount();
        if ($count > 0) {
            try {
                flow_search_doc_delete($this->pdo, 'esign', [$token]);
            } catch (Throwable $e) {
                error_log('search_doc: krok misslyckades (' . get_class($e) . ')');
            }
        }

        return $count;
    }

    /**
     * Tar notisen för en signerad rad med compare-and-set på payload.
     * Sant bara om signed_notified var exakt false och vår UPDATE ändrade raden.
     */
    public function claimNotify(string $token): bool
    {
        try {
            $table = $this->table();
            $tenantSql = 'SELECT payload FROM ' . $table . " WHERE tenant_id = ? AND token = ? AND status = 'signed'";
            $sel = $this->pdo->prepare($tenantSql);
            $sel->execute([flow_tenant_param(), $token]);
            $old = $sel->fetchColumn();
            if (!is_string($old)) {
                return false;
            }
            $doc = json_decode($old, true);
            if (!is_array($doc) || !array_key_exists('signed_notified', $doc) || $doc['signed_notified'] !== false) {
                return false;
            }
            $doc['signed_notified'] = true;
            $new = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($new)) {
                return false;
            }
            $tenantSql = 'UPDATE ' . $table . ' SET payload = ? WHERE tenant_id = ? AND token = ? AND payload = ?';
            $upd = $this->pdo->prepare($tenantSql);
            $upd->execute([$new, flow_tenant_param(), $token, $old]);

            return $upd->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('fullmakt: notis kunde inte markeras (' . get_class($e) . ')');

            return false;
        }
    }

    /** Tar bort s3_original ur payloaden när objektet är gallrat. Compare-and-set: en samtidig ändring skrivs aldrig över. */
    public function forgetS3Original(string $token, string $key): bool
    {
        try {
            $table = $this->table();
            $tenantSql = 'SELECT payload FROM ' . $table . ' WHERE tenant_id = ? AND token = ?';
            $sel = $this->pdo->prepare($tenantSql);
            $sel->execute([flow_tenant_param(), $token]);
            $old = $sel->fetchColumn();
            $doc = is_string($old) ? json_decode($old, true) : null;
            if (!is_array($doc) || ($doc['s3_original']['key'] ?? null) !== $key) {
                return false;
            }
            unset($doc['s3_original']);
            $new = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($new)) {
                return false;
            }
            $tenantSql = 'UPDATE ' . $table . ' SET payload = ? WHERE tenant_id = ? AND token = ? AND payload = ?';
            $upd = $this->pdo->prepare($tenantSql);
            $upd->execute([$new, flow_tenant_param(), $token, $old]);

            return $upd->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('fullmakt: S3-referensen kunde inte tas bort (' . get_class($e) . ')');

            return false;
        }
    }

    private function table(): string
    {
        return $this->ident('fullmakt_docs');
    }

    /**
     * Översiktens kort (se dashboard_stats_esign): utestående, signerade senaste veckan och gamla. Null vid fel eller saknad tabell.
     *
     * @return array{outstanding:int,signed:int,old:int}|null
     */
    public function dashboardCounts(string $weekAgoLocal, string $weekAgoIso, ?string $nowLocal, ?string $expiryCutoff): ?array
    {
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $valid = $mysql ? 'JSON_VALID(payload)' : 'json_valid(payload)';
        $testRaw = $mysql ? "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.test')), '')" : "CAST(COALESCE(json_extract(payload, '$.test'), '') AS TEXT)";
        $notTest = 'NOT (CASE WHEN ' . $valid . ' THEN ' . $testRaw . " IN ('1', 'true') ELSE 0 END)";
        $nowLocal = $nowLocal ?? date('Y-m-d H:i:s');
        $expiryCutoff = $expiryCutoff ?? date('Y-m-d H:i:s', strtotime($nowLocal . ' -30 days') ?: time());
        $live = ['pending', 'opened', 'partial'];
        $run = function (string $notExpired, array $expArgs) use ($live, $notTest, $weekAgoLocal): ?array {
            return $this->dashboardRow(
                'SELECT COALESCE(SUM(CASE WHEN status IN (?, ?, ?) AND ' . $notExpired . ' AND ' . $notTest . ' THEN 1 ELSE 0 END), 0) AS n_outstanding,'
                . ' COALESCE(SUM(CASE WHEN status IN (?, ?, ?) AND created_at IS NOT NULL AND created_at < ? AND ' . $notExpired . ' AND ' . $notTest . ' THEN 1 ELSE 0 END), 0) AS n_old'
                . ' FROM fullmakt_docs WHERE tenant_id = ?',
                array_merge($live, $expArgs, $live, [$weekAgoLocal], $expArgs, [flow_tenant_param()])
            );
        };
        $out = $run(
            "((expires_at IS NOT NULL AND expires_at <> '' AND expires_at > ?) OR ((expires_at IS NULL OR expires_at = '') AND (created_at IS NULL OR created_at >= ?)))",
            [$nowLocal, $expiryCutoff]
        ) ?? $run('(created_at IS NULL OR created_at >= ?)', [$expiryCutoff]); // kolumnen expires_at saknas
        if ($out === null) {
            return null;
        }
        $at = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.signed_at'))" : "json_extract(payload, '$.signed_at')";
        $signed = $this->dashboardRow(
            'SELECT COUNT(*) AS n_signed FROM fullmakt_docs WHERE tenant_id = ? AND status = ? AND CASE WHEN ' . $valid . " THEN SUBSTR(COALESCE(" . $at . ", ''), 1, 19) ELSE '' END >= ? AND " . $notTest,
            [flow_tenant_param(), 'signed', $weekAgoIso]
        );

        return ['outstanding' => $out['n_outstanding'], 'signed' => $signed['n_signed'] ?? 0, 'old' => $out['n_old']];
    }

    /**
     * Dokument som väntar på signatur eller har nekats, senast skapade först (Att göra). Payload tolkas av anroparen.
     *
     * @return list<array{token:string,status:string,created_at:?string,payload:string}>
     */
    public function openRows(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT token, status, created_at, payload FROM fullmakt_docs WHERE tenant_id = ? AND status IN (?, ?, ?, ?) ORDER BY created_at DESC' . flow_sql_limit_clause($limit)
        );
        $stmt->execute([flow_tenant_param(), 'pending', 'opened', 'partial', 'declined']);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Som dashboard_row i src/dashboard_stats.php: en rad som heltal, null vid fel. @return array<string,int>|null */
    private function dashboardRow(string $sql, array $params): ?array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_values($params));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }

        return is_array($row) ? array_map(static fn (mixed $v): int => (int) $v, $row) : null;
    }

    private function ident(string $name): string
    {
        if (!function_exists('flow_migrate_ident')) {
            throw new RuntimeException('SQL saknas.');
        }

        return flow_migrate_ident($this->pdo, $name);
    }
}


function flow_fullmakt_set_expires(PDO $pdo, string $token, ?string $sqlValue): void
{
    $stmt = $pdo->prepare('UPDATE ' . flow_migrate_ident($pdo, 'fullmakt_docs') . ' SET expires_at = ? WHERE tenant_id = ? AND token = ?');
    $stmt->execute([$sqlValue, flow_tenant_param(), $token]);
}

function flow_fullmakt_set_uploader(PDO $pdo, string $token, ?string $who): void
{
    $stmt = $pdo->prepare('UPDATE ' . flow_migrate_ident($pdo, 'fullmakt_docs') . ' SET uploaded_by = ? WHERE tenant_id = ? AND token = ?');
    $stmt->execute([$who, flow_tenant_param(), $token]);
}

/** @return list<array<string, mixed>> */
function flow_fullmakt_all_rows(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT token, status, created_at, payload FROM ' . flow_migrate_ident($pdo, 'fullmakt_docs') . ' WHERE tenant_id = ?');
    $stmt->execute([flow_tenant_param()]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

/** @return 'claimed'|'busy'|'missing' */
function flow_fullmakt_claim_send(PDO $pdo, string $token, string $stamp, string $cutoff): string
{
    $stmt = $pdo->prepare(
        'UPDATE ' . flow_migrate_ident($pdo, 'fullmakt_docs')
        . ' SET last_sent_at = ? WHERE tenant_id = ? AND token = ? AND (last_sent_at IS NULL OR last_sent_at = \'\' OR last_sent_at < ?)'
    );
    $stmt->execute([$stamp, flow_tenant_param(), $token, $cutoff]);
    if ($stmt->rowCount() === 1) {
        return 'claimed';
    }
    $seen = $pdo->prepare('SELECT token FROM ' . flow_migrate_ident($pdo, 'fullmakt_docs') . ' WHERE tenant_id = ? AND token = ?');
    $seen->execute([flow_tenant_param(), $token]);

    return $seen->fetchColumn() !== false ? 'busy' : 'missing';
}

/**
 * Högst 40 rader efter $after i tokenordning, så att gallringen kan bläddra förbi rader som inte har något kvar att gallra.
 *
 * @return list<array<string, mixed>>
 */
function flow_fullmakt_purge_rows(PDO $pdo, string $after = ''): array
{
    $stmt = $pdo->prepare(
        'SELECT token, status, payload FROM ' . flow_migrate_ident($pdo, 'fullmakt_docs')
        . ' WHERE tenant_id = ? AND status IN (\'revoked\', \'expired\', \'signed\', \'pending\', \'opened\') AND token > ?'
        . ' ORDER BY token LIMIT 40'
    );
    $stmt->execute([flow_tenant_param(), $after]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

/** @return list<array<string, mixed>> */
function flow_fullmakt_expire_rows(PDO $pdo, ?string $nowUtc = null): array
{
    $nowUtc ??= gmdate('Y-m-d H:i:s');
    $table = flow_migrate_ident($pdo, 'fullmakt_docs');
    // Bara rader med utgångsdatum: NULL sorteras först och skulle annars täcka alla 40 platserna (fynd 14).
    $stmt = $pdo->prepare(
        'SELECT token, status, payload, expires_at FROM ' . $table
        . ' WHERE tenant_id = ? AND status IN (\'pending\', \'opened\', \'partial\') AND expires_at IS NOT NULL AND expires_at <= ?'
        . ' ORDER BY expires_at LIMIT 40'
    );
    $stmt->execute([flow_tenant_param(), $nowUtc]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}
