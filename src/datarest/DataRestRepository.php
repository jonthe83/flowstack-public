<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SQL för cutover, återställning, kvarvarande dokument, lead-tabeller och tickens frågor.
 * SQLite och MySQL. Dynamiska identifierare kommer redan citerade från anroparen.
 * CREATE för data_jobs ligger kvar i db.php. Den här filen skapar bara tabeller
 * som tidigare skapades i cutover, återställning och lead.
 * log_lines och contacts_sole_undo körs i sina egna förråd.
 * Inget utskick.
 */
final class FlowDataRestRepository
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

    public function querySql(string $sql): PDOStatement|false
    {
        return $this->pdo->query($sql);
    }

    public function execSql(string $sql): int|false
    {
        return $this->pdo->exec($sql);
    }

    /** @param list<mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    public function intQuery(string $sql): int
    {
        $stmt = $this->querySql($sql);
        if (!$stmt instanceof PDOStatement) {
            throw new PDOException('Frågan gick inte att köra.');
        }

        return (int) $stmt->fetchColumn();
    }

    public function changes(): int
    {
        return $this->intQuery('SELECT changes()');
    }

    /** @param list<mixed> $keys */
    public function deleteIn(string $table, string $pk, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $marks = implode(', ', array_fill(0, count($keys), '?'));
        if (in_array(strtolower(trim($table, '`"')), FLOW_TENANT_TABLES, true)) { // fas 4: bara den aktuella kundens rader
            $this->run('DELETE FROM ' . $table . ' WHERE tenant_id = ? AND ' . $pk . ' IN (' . $marks . ')', array_merge([flow_tenant_param()], array_values($keys)));
            if (strtolower(trim($table, '`"')) === 'json_docs_t' && flow_table_exists($this->pdo, 'json_docs')) { // läsreserven får inte återuppväcka raden
                $this->run('DELETE FROM json_docs WHERE tenant_id = ? AND ' . $pk . ' IN (' . $marks . ')', array_merge([flow_tenant_param()], array_values($keys)));
            }

            return;
        }
        $this->run('DELETE FROM ' . $table . ' WHERE ' . $pk . ' IN (' . $marks . ')', $keys);
    }

    public function payloadColumn(string $table, string $pk, string $key): mixed
    {
        return $this->run(
            'SELECT payload FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . $pk . ' = ?',
            flow_tenant_args($table, [$key])
        )->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function externalExhausted(string $table, string $attempts, string $claimed, string $now): array
    {
        $rows = $this->run(
            'SELECT job_key, kind, attempts FROM ' . $table
            . ' WHERE ' . flow_tenant_and($table) . $attempts . ' >= 3 AND (' . $claimed . ' IS NULL OR ' . $claimed . ' <= ?)',
            flow_tenant_args($table, [$now])
        )->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function countStar(string $table): int
    {
        if (flow_is_tenant_table($table)) {
            return (int) $this->run('SELECT COUNT(*) FROM ' . $table . ' WHERE tenant_id = ?', [flow_tenant_param()])->fetchColumn();
        }

        return $this->intQuery('SELECT COUNT(*) FROM ' . $table);
    }

    /** @return list<mixed> */
    public function externalTrimKeys(string $table, string $jobKey, string $claimed, int $extra, string $now): array
    {
        $rows = $this->run(
            'SELECT ' . $jobKey . ' FROM ' . $table
            . ' WHERE ' . flow_tenant_and($table) . '(' . $claimed . ' IS NULL OR ' . $claimed . ' <= ?)'
            . ' ORDER BY seq ASC, job_key ASC LIMIT ' . $extra,
            flow_tenant_args($table, [$now])
        )->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    public function externalClaimRows(
        string $table,
        string $claimedCol,
        string $attemptsCol,
        int $limit,
        string $now,
        bool $mysql,
        bool $skipLocked
    ): PDOStatement {
        $lock = $mysql ? ($skipLocked ? ' FOR UPDATE SKIP LOCKED' : ' FOR UPDATE') : '';
        $sql = 'SELECT job_key, kind, queued_at, seq, payload, attempts, claimed_until, claim_token FROM ' . $table
            . ' WHERE ' . flow_tenant_and($table) . '(' . $claimedCol . ' IS NULL OR ' . $claimedCol . ' <= ?) AND ' . $attemptsCol . ' < 3'
            . ' ORDER BY seq ASC, job_key ASC LIMIT ' . $limit
            . $lock;

        return $this->run($sql, flow_tenant_args($table, [$now]));
    }

    public function externalClaimUpdate(
        string $table,
        string $claimedCol,
        string $attemptsCol,
        string $tokenCol,
        string $until,
        string $token,
        string $key
    ): void {
        $this->run(
            'UPDATE ' . $table . ' SET ' . $claimedCol . ' = ?, ' . $attemptsCol . ' = ' . $attemptsCol . ' + 1, '
            . $tokenCol . ' = ? WHERE ' . flow_tenant_and($table) . 'job_key = ?',
            array_merge([$until, $token], flow_tenant_args($table, [$key]))
        );
    }

    public function externalDeleteToken(string $table, string $pk, string $tokenCol, string $key, string $token): int
    {
        return $this->run(
            'DELETE FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . $pk . ' = ? AND ' . $tokenCol . ' = ?',
            flow_tenant_args($table, [$key, $token])
        )->rowCount();
    }

    public function externalRetryClear(
        string $table,
        string $pk,
        string $claimed,
        string $tokenCol,
        string $key,
        string $token
    ): int {
        return $this->run(
            'UPDATE ' . $table . ' SET ' . $claimed . ' = NULL, ' . $tokenCol . ' = NULL WHERE ' . flow_tenant_and($table) . $pk
            . ' = ? AND ' . $tokenCol . ' = ?',
            flow_tenant_args($table, [$key, $token])
        )->rowCount();
    }

    public function externalRenew(
        string $table,
        string $pk,
        string $claimed,
        string $tokenCol,
        string $next,
        string $key,
        string $token
    ): int {
        return $this->run(
            'UPDATE ' . $table . ' SET ' . $claimed . ' = ? WHERE ' . flow_tenant_and($table) . $pk . ' = ? AND ' . $tokenCol . ' = ?',
            array_merge([$next], flow_tenant_args($table, [$key, $token]))
        )->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function externalExisting(string $table, string $pk, string $key, bool $mysql): ?array
    {
        $sql = 'SELECT seq, attempts FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . $pk . ' = ?';
        if ($mysql) {
            $sql .= ' FOR UPDATE';
        }
        $got = $this->run($sql, flow_tenant_args($table, [$key]))->fetch(PDO::FETCH_ASSOC);

        return is_array($got) ? $got : null;
    }

    public function maxSeq(string $table): int
    {
        if (flow_is_tenant_table($table)) {
            return (int) $this->run('SELECT COALESCE(MAX(seq), -1) FROM ' . $table . ' WHERE tenant_id = ?', [flow_tenant_param()])->fetchColumn();
        }

        return $this->intQuery('SELECT COALESCE(MAX(seq), -1) FROM ' . $table);
    }

    public function probeTable(string $table): PDOStatement|false
    {
        if (flow_is_tenant_table($table)) { // fas 4: provet går igenom spärren (och fönstret)
            return $this->run('SELECT 1 FROM ' . $table . ' WHERE tenant_id = ? LIMIT 1', [flow_tenant_param()]);
        }

        return $this->querySql('SELECT 1 FROM ' . $table . ' LIMIT 1');
    }

    /**
     * @param list<string> $quoted
     * @return array<string, mixed>|null
     */
    public function fetchBySendKey(string $table, array $quoted, string $sendKeyCol, string $sendKey): ?array
    {
        if ($quoted === []) {
            return null;
        }
        $row = $this->run(
            'SELECT ' . implode(', ', $quoted) . ' FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . $sendKeyCol . ' = ?',
            flow_tenant_args($table, [$sendKey])
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $quoted @param list<mixed> $values */
    public function insertIgnore(bool $mysql, string $table, array $quoted, array $values): int
    {
        $marks = implode(', ', array_fill(0, count($quoted), '?'));
        if (flow_is_tenant_table($table)) { // fas 4: raden hör till aktuell kund; en annan kunds nyckel ignoreras, skrivs aldrig över
            array_unshift($quoted, 'tenant_id');
            $marks = flow_tenant_sql_id() . ', ' . $marks;
        }
        $sql = ($mysql ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ')
            . $table . ' (' . implode(', ', $quoted) . ') VALUES (' . $marks . ')';

        return $this->run($sql, $values)->rowCount();
    }

    /** @param list<string> $assignments @param list<mixed> $values */
    public function updateAssignments(string $table, array $assignments, string $pk, array $values): void
    {
        if ($assignments === []) {
            return;
        }
        $this->run(
            'UPDATE ' . $table . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $pk . ' = ?' . (flow_is_tenant_table($table) ? ' AND tenant_id = ?' : ''),
            array_merge(array_values($values), flow_tenant_args($table, []))
        );
    }

    /** @return list<mixed>|null null när frågan inte gav ett statement */
    public function orderedKeys(string $table, string $pk, string $at): ?array
    {
        $stmt = $this->run('SELECT ' . $pk . ' FROM ' . $table . (flow_is_tenant_table($table) ? ' WHERE tenant_id = ?' : '') . ' ORDER BY ' . $at . ' ASC, ' . $pk . ' ASC', flow_tenant_args($table, []));
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $params @return list<mixed> */
    public function column(string $sql, array $params): array
    {
        $rows = $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function updatedPairs(string $pkIdent, string $updatedIdent, string $table): array
    {
        $stmt = $this->run(
            'SELECT ' . $pkIdent . ', ' . $updatedIdent . ' FROM ' . $table . (flow_is_tenant_table($table) ? ' WHERE tenant_id = ?' : ''),
            flow_tenant_args($table, [])
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<mixed> $args */
    public function scalar(string $sql, array $args = []): int
    {
        return (int) $this->run($sql, $args)->fetchColumn();
    }

    public function jsonDocPayload(string $docKey): mixed
    {
        return flow_json_doc_raw($this->pdo(), $docKey);
    }

    /** @return array{ok:bool,n:int,error:string} */
    public function countScalar(string $sql): array
    {
        try {
            $stmt = $this->querySql($sql);
            $n = $stmt instanceof PDOStatement ? (int) $stmt->fetchColumn() : 0;

            return ['ok' => true, 'n' => $n, 'error' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'n' => 0, 'error' => 'Tabellen gick inte att läsa.'];
        }
    }

    /** @return array{ok:bool,rows:list<array<string,mixed>>,error:string} */
    public function countGrouped(string $sql): array
    {
        try {
            $stmt = $this->querySql($sql);
            $rows = [];
            foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rows[] = [
                    'company' => (string) ($row['company'] ?? $row['list_company'] ?? ''),
                    'list_status' => (string) ($row['list_status'] ?? ''),
                    'n' => (int) ($row['n'] ?? 0),
                ];
            }

            return ['ok' => true, 'rows' => $rows, 'error' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'rows' => [], 'error' => 'Tabellen gick inte att läsa.'];
        }
    }

    /** @param list<mixed> $args @return list<mixed> */
    public function joinedRow(string $sql, array $args): array
    {
        $row = $this->run($sql, $args)->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }

    public function ensureLeadTables(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->execSql(
                'CREATE TABLE IF NOT EXISTS inbox_lead_party (
                thread_id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                email VARCHAR(191) NOT NULL DEFAULT \'\',
                name VARCHAR(191) NOT NULL DEFAULT \'\',
                phone VARCHAR(64) NOT NULL DEFAULT \'\',
                source_id VARCHAR(64) NOT NULL DEFAULT \'\',
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (thread_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->execSql(
                'CREATE TABLE IF NOT EXISTS lead_send_block (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                source_id VARCHAR(64) NOT NULL DEFAULT \'\',
                path VARCHAR(32) NOT NULL DEFAULT \'\',
                reason VARCHAR(64) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->execSql(
                'CREATE TABLE IF NOT EXISTS lead_resend_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                thread_id VARCHAR(191) NOT NULL DEFAULT \'\',
                from_addr VARCHAR(191) NOT NULL DEFAULT \'\',
                pdf_name VARCHAR(191) NOT NULL DEFAULT \'\',
                source_id VARCHAR(64) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->tenantIndex($driver, 'inbox_lead_party');
            $this->tenantIndex($driver, 'lead_send_block');
            $this->tenantIndex($driver, 'lead_resend_log');

            return;
        }
        $this->execSql(
            'CREATE TABLE IF NOT EXISTS inbox_lead_party (
            thread_id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            email TEXT NOT NULL DEFAULT \'\',
            name TEXT NOT NULL DEFAULT \'\',
            phone TEXT NOT NULL DEFAULT \'\',
            source_id TEXT NOT NULL DEFAULT \'\',
            updated_at TEXT NOT NULL
        )'
        );
        $this->execSql(
            'CREATE TABLE IF NOT EXISTS lead_send_block (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            source_id TEXT NOT NULL DEFAULT \'\',
            path TEXT NOT NULL DEFAULT \'\',
            reason TEXT NOT NULL DEFAULT \'\'
        )'
        );
        $this->execSql(
            'CREATE TABLE IF NOT EXISTS lead_resend_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            thread_id TEXT NOT NULL DEFAULT \'\',
            from_addr TEXT NOT NULL DEFAULT \'\',
            pdf_name TEXT NOT NULL DEFAULT \'\',
            source_id TEXT NOT NULL DEFAULT \'\'
        )'
        );
        $this->tenantIndex($driver, 'inbox_lead_party');
        $this->tenantIndex($driver, 'lead_send_block');
        $this->tenantIndex($driver, 'lead_resend_log');
    }

    /** @return array<string, mixed> */
    public function leadParty(string $tid): array
    {
        $row = $this->run(
            'SELECT email, name, phone, source_id FROM inbox_lead_party WHERE tenant_id = ? AND thread_id = ?',
            [flow_tenant_param(), $tid]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /** CRM-regler: vilka av adresserna är leadparter hos kunden. @param list<string> $emails @return list<array<string, mixed>> */
    public function crmLeadEmails(int $tenant, array $emails): array
    {
        $in = implode(',', array_fill(0, count($emails), '?'));
        $sql = 'SELECT DISTINCT email FROM inbox_lead_party WHERE tenant_id = ? AND email IN (' . $in . ') LIMIT 200';
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge([$tenant], $emails));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $values */
    public function leadPartyUpsert(bool $mysql, array $values): void
    {
        $insert = 'INSERT INTO inbox_lead_party (tenant_id, thread_id, email, name, phone, source_id, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)';
        if ($mysql) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE email = VALUES(email), name = VALUES(name), phone = VALUES(phone), source_id = VALUES(source_id), updated_at = VALUES(updated_at)';
        } else {
            $sql = $insert . ' ON CONFLICT(thread_id) DO UPDATE SET email = excluded.email, name = excluded.name, phone = excluded.phone, source_id = excluded.source_id, updated_at = excluded.updated_at';
        }
        $values = array_values($values);
        // Fas 4: thread_id är global till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($this->pdo, 'inbox_lead_party', ['thread_id' => (string) ($values[0] ?? '')], $insert, $sql, $values);
    }

    public function leadBlock(string $at, string $source, string $path): void
    {
        $this->run(
            'INSERT INTO lead_send_block (tenant_id, created_at, source_id, path, reason) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)',
            [$at, $source, $path, 'lead_source']
        );
    }

    public function leadResend(string $at, string $tid, string $from, string $pdf, string $source): void
    {
        $this->run(
            'INSERT INTO lead_resend_log (tenant_id, created_at, thread_id, from_addr, pdf_name, source_id) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)',
            [$at, $tid, $from, $pdf, $source]
        );
    }

    public function ensureDeleteAudit(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->execSql(
                'CREATE TABLE IF NOT EXISTS record_delete_audit (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                entity VARCHAR(16) NOT NULL,
                entity_id VARCHAR(191) NOT NULL,
                actor VARCHAR(191) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->tenantIndex($driver, 'record_delete_audit');

            return;
        }
        $this->execSql(
            'CREATE TABLE IF NOT EXISTS record_delete_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            entity TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            actor TEXT NOT NULL DEFAULT \'\'
        )'
        );
        $this->tenantIndex($driver, 'record_delete_audit');
    }

    /** Fas 4: tabellen kan skapas efter migreringen, så tenant-indexet läggs när den skapas. */
    private function tenantIndex(string $driver, string $table): void
    {
        if (function_exists('flow_ensure_tenant_indexes')) {
            flow_ensure_tenant_indexes($this->pdo, $driver, [$table]);
        }
    }

    public function insertDeleteAudit(string $at, string $entity, string $id, string $actor): void
    {
        $this->run(
            'INSERT INTO record_delete_audit (tenant_id, created_at, entity, entity_id, actor) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)',
            [$at, $entity, $id, $actor]
        );
    }

    public function ensureInkorgThreads(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->execSql(
                'CREATE TABLE IF NOT EXISTS inkorg_threads (
                id VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT \'open\',
                updated_at DATETIME DEFAULT NULL,
                row_json LONGTEXT NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->tenantIndex($driver, 'inkorg_threads');

            return;
        }
        $this->execSql(
            'CREATE TABLE IF NOT EXISTS inkorg_threads (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'open\',
            updated_at TEXT,
            row_json TEXT NOT NULL
        )'
        );
        $this->tenantIndex($driver, 'inkorg_threads');
    }

    public function remainUpsert(bool $mysql, string $table, string $pk, string $id, string $json, string $at): void
    {
        if ($mysql) {
            $sql = 'INSERT INTO ' . $table . ' (' . $pk . ', payload, updated_at) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO ' . $table . ' (' . $pk . ', payload, updated_at) VALUES (?, ?, ?)'
                . ' ON CONFLICT(' . $pk . ') DO UPDATE SET payload = excluded.payload, updated_at = excluded.updated_at';
        }
        $this->run($sql, [$id, $json, $at]);
    }

    /** Skapar raden bara om den saknas. Skriver aldrig över. */
    public function remainInsertIfMissing(bool $mysql, string $table, string $pk, string $id, string $json, string $at): void
    {
        $head = $mysql ? 'INSERT IGNORE INTO ' : 'INSERT OR IGNORE INTO ';
        $this->run($head . $table . ' (' . $pk . ', payload, updated_at) VALUES (?, ?, ?)', [$id, $json, $at]);
    }

    /**
     * Läser raden och låser den till transaktionen slutar: FOR UPDATE i MySQL, en tom
     * UPDATE först i SQLite (tar skrivlåset innan läsningen). Kör bara i en transaktion.
     */
    public function remainPayloadLocked(bool $mysql, string $table, string $pk, string $id): mixed
    {
        if ($mysql) {
            return $this->run('SELECT payload FROM ' . $table . ' WHERE ' . $pk . ' = ? FOR UPDATE', [$id])->fetchColumn();
        }
        $this->run('UPDATE ' . $table . ' SET updated_at = updated_at WHERE ' . $pk . ' = ?', [$id]);

        return $this->payloadColumn($table, $pk, $id);
    }
}

function flow_datarest_repo(PDO $pdo): FlowDataRestRepository
{
    return FlowDataRestRepository::on($pdo);
}
