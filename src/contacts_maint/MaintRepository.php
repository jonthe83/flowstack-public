<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once dirname(__DIR__) . '/contacts/ContactRepository.php';

/**
 * SQL för kontaktunderhållets egna tabeller och de frågor underhållet kör.
 * contacts, contact_emails och inkorg_contacts ligger kvar i ContactRepository.
 * CREATE för contacts_sole_undo, contacts_merge_undo och contact_conflict_undo
 * ligger kvar i db.php. Dynamiska identifierare skickas in som tidigare.
 * Inget utskick.
 */
final class ContactMaintRepository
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

    public function query(string $sql): PDOStatement|false
    {
        return $this->pdo->query($sql);
    }

    public function prepare(string $sql): PDOStatement|false
    {
        return $this->pdo->prepare($sql);
    }

    public function exec(string $sql): int|false
    {
        return $this->pdo->exec($sql);
    }

    private function statement(string $sql): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            throw new PDOException('Frågan gick inte att förbereda.');
        }

        return $stmt;
    }

    public function markMergeUndoneAt(string $stamp, string $undoId): void
    {
        $this->statement('UPDATE contacts_merge_undo SET undone_at = ? WHERE tenant_id = ? AND undo_id = ?')->execute([$stamp, flow_tenant_param(), $undoId]);
    }

    /** Parametrar: undo_id, tenant. */
    public function mergeUndoFor(string $undoId): PDOStatement
    {
        return $this->statement('SELECT id, undo_id, kind, tbl, row_key, col, old_value, new_value, status, undone_at FROM contacts_merge_undo WHERE undo_id = ? AND tenant_id = ? ORDER BY id ASC');
    }

    public function markMergeDone(int|string $logId): void
    {
        $this->statement('UPDATE contacts_merge_undo SET status = ? WHERE tenant_id = ? AND id = ?')->execute(['done', flow_tenant_param(), $logId]);
    }

    public function markMergeDoneCleared(int|string $logId): void
    {
        $this->statement('UPDATE contacts_merge_undo SET new_value = ?, status = ? WHERE tenant_id = ? AND id = ?')->execute(['', 'done', flow_tenant_param(), $logId]);
    }

    /** @param array<string, mixed> $row */
    public function insertMergePending(array $row): int
    {
        $this->statement(
            'INSERT INTO contacts_merge_undo (tenant_id, undo_id, created_at, kind, tbl, row_key, col, old_value, new_value, status) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            (string) ($row['undo_id'] ?? ''),
            (string) ($row['created_at'] ?? ''),
            (string) ($row['kind'] ?? ''),
            (string) ($row['tbl'] ?? ''),
            (string) ($row['row_key'] ?? ''),
            (string) ($row['col'] ?? ''),
            $row['old_value'] ?? null,
            $row['new_value'] ?? null,
            'pending',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function markMergeKindDone(string $undoId, string $kind): void
    {
        $this->statement("UPDATE contacts_merge_undo SET status = 'done' WHERE tenant_id = ? AND undo_id = ? AND kind = ? AND status = 'pending'")->execute([flow_tenant_param(), $undoId, $kind]);
    }

    public function markMergeRowDone(string $undoId, string $kind, string $rowKey): void
    {
        $this->statement("UPDATE contacts_merge_undo SET status = 'done' WHERE tenant_id = ? AND undo_id = ? AND kind = ? AND row_key = ? AND status = 'pending'")->execute([flow_tenant_param(), $undoId, $kind, $rowKey]);
    }

    public function mergeUndoChronological(): PDOStatement|false
    {
        $stmt = $this->statement('SELECT undo_id, created_at, kind, tbl, row_key, col, old_value, new_value FROM contacts_merge_undo WHERE tenant_id = ? ORDER BY created_at ASC, id ASC');
        $stmt->execute([flow_tenant_param()]);

        return $stmt;
    }

    public function markConflictBatchUndone(string $batch): void
    {
        $this->statement('UPDATE contact_conflict_undo SET undone = 1 WHERE tenant_id = ? AND batch_id = ?')->execute([flow_tenant_param(), $batch]);
    }

    public function conflictUndoInsert(): PDOStatement
    {
        return $this->statement('INSERT INTO contact_conflict_undo (tenant_id, batch_id, seq, kind, entity, entity_id, before_json, after_json, created_at, undone) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, 0)');
    }

    public function latestOpenConflictBatch(): PDOStatement|false
    {
        $stmt = $this->statement('SELECT batch_id FROM contact_conflict_undo WHERE tenant_id = ? AND undone = 0 ORDER BY id DESC LIMIT 1');
        $stmt->execute([flow_tenant_param()]);

        return $stmt;
    }

    /** Parametrar: batch_id, tenant. */
    public function conflictUndoForBatch(): PDOStatement
    {
        return $this->statement('SELECT batch_id, seq, kind, entity, entity_id, before_json, after_json FROM contact_conflict_undo WHERE batch_id = ? AND undone = 0 AND tenant_id = ? ORDER BY seq ASC');
    }

    /** Parametrar: batch_id, kind, tenant. */
    public function soleUndoMaxSeq(): PDOStatement
    {
        return $this->statement('SELECT COALESCE(MAX(seq), 0) FROM contacts_sole_undo WHERE batch_id = ? AND kind = ? AND tenant_id = ?');
    }

    public function markSoleUndoKind(string $batch, string $kind): void
    {
        $this->statement('UPDATE contacts_sole_undo SET undone = 1 WHERE tenant_id = ? AND batch_id = ? AND kind = ?')->execute([flow_tenant_param(), $batch, $kind]);
    }

    public function insertInboxLinkUndo(): PDOStatement
    {
        return $this->statement(
            'INSERT INTO inbox_link_contacts_undo (tenant_id, undo_id, created_at, thread_id, tbl, old_contact_id, new_contact_id, action, old_value) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?)'
        );
    }

    /** Parametrar: new_contact_id, old_value, id, action, new_contact_id, tenant. */
    public function finishInboxLinkUndo(): PDOStatement
    {
        return $this->statement(
            'UPDATE inbox_link_contacts_undo SET new_contact_id = ?, old_value = ? WHERE id = ? AND action = ? AND new_contact_id = ? AND tenant_id = ?'
        );
    }

    /** Parametrar: id, action, tenant. */
    public function inboxLinkUndoValues(): PDOStatement
    {
        return $this->statement('SELECT new_contact_id, old_value FROM inbox_link_contacts_undo WHERE id = ? AND action = ? AND tenant_id = ?');
    }

    /** Parametrar: id, action, new_contact_id, tenant. */
    public function deletePendingInboxLink(): PDOStatement
    {
        return $this->statement('DELETE FROM inbox_link_contacts_undo WHERE id = ? AND action = ? AND new_contact_id = ? AND tenant_id = ?');
    }

    /** Parametrar: id, tenant. */
    public function inboxLinkUndoId(): PDOStatement
    {
        return $this->statement('SELECT id FROM inbox_link_contacts_undo WHERE id = ? AND tenant_id = ?');
    }

    /** Parametrar: undone_at, id, action, new_contact_id, tenant. */
    public function markInboxLinkRowUndone(): PDOStatement
    {
        return $this->statement(
            'UPDATE inbox_link_contacts_undo SET undone_at = ? WHERE id = ? AND action = ? AND new_contact_id = ? AND undone_at IS NULL AND tenant_id = ?'
        );
    }

    /** Parametrar: undone_at, undo_id, tenant. */
    public function markInboxLinkBatchUndone(): PDOStatement
    {
        return $this->statement('UPDATE inbox_link_contacts_undo SET undone_at = ? WHERE undo_id = ? AND undone_at IS NULL AND tenant_id = ?');
    }

    /** @return list<array<string, mixed>> */
    public function readInboxLinkUndoRows(string $undoId): array
    {
        $stmt = $this->statement(
            'SELECT undo_id, thread_id, tbl, old_contact_id, new_contact_id, action, old_value, undone_at'
            . ' FROM inbox_link_contacts_undo WHERE tenant_id = ? AND undo_id = ? ORDER BY id'
        );
        $stmt->execute([flow_tenant_param(), $undoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function readInboxLinkVerifyRows(string $undoId): array
    {
        $stmt = $this->statement(
            'SELECT id, thread_id, tbl, new_contact_id, action, old_value FROM inbox_link_contacts_undo WHERE tenant_id = ? AND undo_id = ? ORDER BY id'
        );
        $stmt->execute([flow_tenant_param(), $undoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function ensureSnapshotTables(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contacts_write_snapshot (
                    tenant_id INT NOT NULL,
                    snapshot_id VARCHAR(40) NOT NULL,
                    kind VARCHAR(16) NOT NULL,
                    entity_id VARCHAR(64) NOT NULL,
                    row_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (snapshot_id, kind, entity_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS contacts_write_snapshot_meta (
                    tenant_id INT NOT NULL,
                    snapshot_id VARCHAR(40) NOT NULL,
                    created_at DATETIME NOT NULL,
                    contact_count INT NOT NULL,
                    inbox_count INT NOT NULL,
                    PRIMARY KEY (snapshot_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            flow_ensure_tenant_indexes($this->pdo, $driver, ['contacts_write_snapshot', 'contacts_write_snapshot_meta']);

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts_write_snapshot (
                tenant_id INTEGER NOT NULL,
                snapshot_id TEXT NOT NULL,
                kind TEXT NOT NULL,
                entity_id TEXT NOT NULL,
                row_json TEXT NOT NULL,
                created_at TEXT NOT NULL,
                PRIMARY KEY (snapshot_id, kind, entity_id)
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts_write_snapshot_meta (
                tenant_id INTEGER NOT NULL,
                snapshot_id TEXT PRIMARY KEY,
                created_at TEXT NOT NULL,
                contact_count INTEGER NOT NULL,
                inbox_count INTEGER NOT NULL
            )'
        );
        flow_ensure_tenant_indexes($this->pdo, $driver, ['contacts_write_snapshot', 'contacts_write_snapshot_meta']);
    }

    public function snapshotMetaProbe(): PDOStatement
    {
        return $this->statement('SELECT 1 FROM contacts_write_snapshot_meta WHERE tenant_id = ? AND snapshot_id = ?');
    }

    public function insertSnapshot(): PDOStatement
    {
        return $this->statement(
            'INSERT INTO contacts_write_snapshot (tenant_id, snapshot_id, kind, entity_id, row_json, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        );
    }

    public function insertSnapshotMeta(string $id, string $now, int $contactCount, int $inboxCount): void
    {
        $this->statement(
            'INSERT INTO contacts_write_snapshot_meta (tenant_id, snapshot_id, created_at, contact_count, inbox_count) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)'
        )->execute([$id, $now, $contactCount, $inboxCount]);
    }

    public function latestSnapshotId(): PDOStatement
    {
        // false är inte «ingen snapshot». Den gamla kedjan anropade fetchColumn och kastade.
        $stmt = $this->pdo->prepare(
            'SELECT snapshot_id FROM contacts_write_snapshot_meta WHERE tenant_id = ? ORDER BY created_at DESC, snapshot_id DESC LIMIT 1'
        );
        if (!$stmt instanceof PDOStatement || !$stmt->execute([flow_tenant_param()])) {
            throw new PDOException('Frågan gick inte att köra.');
        }

        return $stmt;
    }

    /**
     * Behåller de $keep senaste ögonblicksbilderna och tar bort äldre, högst 500 rader per DELETE och
     * högst $maxSnapshots bilder per anrop (de äldsta först; resten tas vid nästa bild, så webbanropet
     * som tar bilden inte blockeras av en lång eftersläpning). Meta-raden tas sist, så ett avbrutet
     * varv återupptas nästa gång. Returnerar antal borttagna rader.
     * $timeUp (om satt, den dagliga ticken) frågas före varje bild och varje 500-radersvarv; en bild som inte hann
     * klart behåller sin meta-rad och tas nästa gång.
     */
    public function pruneSnapshots(int $keep, int $maxSnapshots = 2, ?callable $timeUp = null): int
    {
        $keep = max(1, $keep);
        $stmt = flow_tenant_query(
            $this->pdo,
            'SELECT snapshot_id FROM contacts_write_snapshot_meta WHERE tenant_id = ? ORDER BY created_at DESC, snapshot_id DESC LIMIT ' . $keep
        );
        $kept = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        if (count($kept) < $keep) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($kept), '?'));
        $old = $this->statement(
            'SELECT snapshot_id FROM contacts_write_snapshot_meta WHERE tenant_id = ? AND snapshot_id NOT IN (' . $marks . ') ORDER BY created_at, snapshot_id LIMIT ' . max(1, $maxSnapshots)
        );
        $old->execute(array_merge([flow_tenant_param()], $kept));
        $removed = 0;
        $budget = max(1, $maxSnapshots);
        foreach ($old->fetchAll(PDO::FETCH_COLUMN) ?: [] as $snapshotId) {
            if ($timeUp !== null && $timeUp()) {
                return $removed;
            }
            $budget--;
            $snapshotId = (string) $snapshotId;
            $rows = $this->deleteSnapshotRows($snapshotId, $timeUp);
            $removed += $rows;
            if ($timeUp !== null && $timeUp()) {
                // Kanske inte klar: meta-raden står kvar, så resten tas nästa gång.
                return $removed;
            }
            $this->statement('DELETE FROM contacts_write_snapshot_meta WHERE tenant_id = ? AND snapshot_id = ?')->execute([flow_tenant_param(), $snapshotId]);
            $removed++;
        }
        if ($budget <= 0 || ($timeUp !== null && $timeUp())) {
            return $removed;
        }
        // Rader utan meta-rad (avbruten bild). Bilder med meta-rad hör till $old och tas bara inom taket ovan.
        $orphans = $this->statement(
            'SELECT DISTINCT snapshot_id FROM contacts_write_snapshot WHERE tenant_id = ? AND snapshot_id NOT IN (' . $marks . ') '
            . 'AND snapshot_id NOT IN (SELECT snapshot_id FROM contacts_write_snapshot_meta WHERE tenant_id = ?) LIMIT ' . $budget
        );
        $orphans->execute(array_merge([flow_tenant_param()], $kept, [flow_tenant_param()]));
        foreach ($orphans->fetchAll(PDO::FETCH_COLUMN) ?: [] as $snapshotId) {
            if ($timeUp !== null && $timeUp()) {
                return $removed;
            }
            $removed += $this->deleteSnapshotRows((string) $snapshotId, $timeUp);
        }

        return $removed;
    }

    private function deleteSnapshotRows(string $snapshotId, ?callable $timeUp = null): int
    {
        $removed = 0;
        for ($guard = 0; $guard < 200; $guard++) {
            if ($guard > 0 && $timeUp !== null && $timeUp()) {
                break;
            }
            $sel = $this->statement('SELECT kind, entity_id FROM contacts_write_snapshot WHERE tenant_id = ? AND snapshot_id = ? LIMIT 500');
            $sel->execute([flow_tenant_param(), $snapshotId]);
            $rows = $sel->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                break;
            }
            $byKind = [];
            foreach ($rows as $row) {
                $byKind[(string) $row['kind']][] = (string) $row['entity_id'];
            }
            foreach ($byKind as $kind => $ids) {
                $del = $this->statement(
                    'DELETE FROM contacts_write_snapshot WHERE tenant_id = ? AND snapshot_id = ? AND kind = ? AND entity_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
                );
                $del->execute(array_merge([flow_tenant_param(), $snapshotId, (string) $kind], $ids));
                $removed += $del->rowCount();
            }
        }

        return $removed;
    }

    public function snapshotMetaFor(): PDOStatement
    {
        return $this->statement('SELECT contact_count, inbox_count FROM contacts_write_snapshot_meta WHERE tenant_id = ? AND snapshot_id = ?');
    }

    public function snapshotRowsOrdered(): PDOStatement
    {
        return $this->statement(
            'SELECT entity_id, row_json FROM contacts_write_snapshot WHERE tenant_id = ? AND snapshot_id = ? AND kind = ? ORDER BY entity_id'
        );
    }

    public function snapshotRows(): PDOStatement
    {
        return $this->statement('SELECT entity_id, row_json FROM contacts_write_snapshot WHERE tenant_id = ? AND snapshot_id = ? AND kind = ?');
    }

    public function prepareSetting(string $keySql): PDOStatement
    {
        return $this->statement('SELECT value FROM settings WHERE ' . $keySql . ' = ?');
    }

    public function deleteSetting(string $keySql, string $key): void
    {
        $this->statement('DELETE FROM settings WHERE ' . $keySql . ' = ?')->execute([$key]);
    }

    public function insertSetting(string $keySql, string $key, string $value): void
    {
        $this->statement('INSERT INTO settings (' . $keySql . ', value) VALUES (?, ?)')->execute([$key, $value]);
    }

    public function countCustomersWithContactId(): int
    {
        require_once dirname(__DIR__) . '/customers/CustomerRepository.php';

        return flow_customer_repository($this->pdo)->countWithContactId();
    }

    public function updateContactId(string $table, string $contactId, int $id): int
    {
        $tenant = in_array($table, FLOW_TENANT_TABLES, true); // fas 4: bara den aktuella kundens rad
        $stmt = $this->statement('UPDATE ' . $table . ' SET contact_id = ? WHERE ' . ($tenant ? 'tenant_id = ? AND ' : '') . 'id = ?');
        $stmt->execute($tenant ? [$contactId, flow_tenant_param(), $id] : [$contactId, $id]);

        return $stmt->rowCount();
    }

    /**
     * Tabeller där contact_id ingår i primärnyckeln. $qt, $tw och $whereCols kommer färdigcitterade
     * från flow_contacts_merge_qi / flow_contacts_merge_tenant_where; värden är alltid bundna.
     *
     * @param list<mixed> $tp
     * @return list<array<string, mixed>>
     */
    public function keyRowsOf(string $qt, string $tw, array $tp, string $contactId): array
    {
        $sql = 'SELECT * FROM ' . $qt . ' WHERE ' . $tw . 'contact_id = ?';
        $stmt = $this->statement($sql);
        $stmt->execute([...$tp, $contactId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function countKeyRowsOf(string $qt, string $tw, array $tp, string $contactId): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $qt . ' WHERE ' . $tw . 'contact_id = ?';
        $stmt = $this->statement($sql);
        $stmt->execute([...$tp, $contactId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param list<string> $whereCols färdigcitterade kolumner */
    public function countKeyRow(string $qt, string $tw, array $tp, array $whereCols, array $keyVals): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $qt . ' WHERE ' . $tw . implode(' AND ', $whereCols);
        $stmt = $this->statement($sql);
        $stmt->execute([...$tp, ...$keyVals]);

        return (int) $stmt->fetchColumn();
    }

    /** Flytta en rad (vald via hela primärnyckeln) till annan contact_id. Kastar PDOException vid dubblettnyckel. */
    public function moveKeyRow(string $qt, string $tw, array $tp, array $whereCols, array $keyVals, string $newContactId): void
    {
        $sql = 'UPDATE ' . $qt . ' SET contact_id = ? WHERE ' . $tw . implode(' AND ', $whereCols);
        $this->statement($sql)->execute([$newContactId, ...$tp, ...$keyVals]);
    }

    public function deleteKeyRow(string $qt, string $tw, array $tp, array $whereCols, array $keyVals): void
    {
        $sql = 'DELETE FROM ' . $qt . ' WHERE ' . $tw . implode(' AND ', $whereCols);
        $this->statement($sql)->execute([...$tp, ...$keyVals]);
    }

    /** @param list<string> $qCols färdigcitterade kolumner */
    public function insertKeyRow(string $qt, array $qCols, array $vals): void
    {
        $sql = 'INSERT INTO ' . $qt . ' (' . implode(',', $qCols) . ') VALUES (' . implode(',', array_fill(0, count($qCols), '?')) . ')';
        $this->statement($sql)->execute($vals);
    }

    public function setMergeUndoValues(int|string $logId, string $old, string $new): void
    {
        $this->statement('UPDATE contacts_merge_undo SET old_value = ?, new_value = ? WHERE tenant_id = ? AND id = ?')->execute([$old, $new, flow_tenant_param(), $logId]);
    }

    public function setMergeUndoOld(int|string $logId, string $old): void
    {
        $this->statement('UPDATE contacts_merge_undo SET old_value = ? WHERE tenant_id = ? AND id = ?')->execute([$old, flow_tenant_param(), $logId]);
    }

    /** @return list<array<string, mixed>> */
    public function snapshotSealRows(): array
    {
        $stmt = $this->statement("SELECT id, before_json, undone FROM contacts_sole_undo WHERE tenant_id = ? AND kind = 'snapshot' ORDER BY id");
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }
}

function flow_contacts_sole_audit_fold_sql(string $expr): string
{
    $expr = "COALESCE($expr, '')";
    foreach (['Å' => 'a', 'Ä' => 'a', 'Ö' => 'o', 'å' => 'a', 'ä' => 'a', 'ö' => 'o'] as $from => $to) {
        $expr = "REPLACE($expr, '" . $from . "', '" . $to . "')";
    }
    $expr = "LOWER(TRIM($expr))";
    for ($i = 0; $i < 4; $i++) {
        $expr = "REPLACE($expr, '  ', ' ')";
    }

    return $expr;
}

function flow_contacts_sole_audit_digits_sql(string $expr): string
{
    $expr = "COALESCE($expr, '')";
    foreach ([' ', '-', '+', '(', ')', '.', '/', "\u{00A0}"] as $char) {
        $expr = "REPLACE($expr, '" . $char . "', '')";
    }

    return $expr;
}

function flow_contacts_sole_audit_phone_sql(bool $mysql, string $expr): string
{
    $digits = flow_contacts_sole_audit_digits_sql($expr);
    $tail = $mysql ? "CONCAT('0', SUBSTR($digits, 3))" : "('0' || SUBSTR($digits, 3))";

    return "CASE WHEN $digits LIKE '46%' AND LENGTH($digits) >= 11 THEN $tail ELSE $digits END";
}

function flow_contacts_sole_audit_json_text(bool $mysql, string $column, string $path): string
{
    if (preg_match('/^\$(\.[A-Za-z_][A-Za-z0-9_]*)+$/', $path) !== 1) {
        return "''";
    }
    if ($mysql) {
        $extract = "JSON_UNQUOTE(JSON_EXTRACT($column, '$path'))";

        return "CASE WHEN JSON_VALID($column) THEN NULLIF($extract, 'null') ELSE NULL END";
    }

    return "CASE WHEN json_valid($column) THEN json_extract($column, '$path') ELSE NULL END";
}

/**
 * @param array<string, true> $cols
 * @param list<string> $paths
 */
function flow_contacts_sole_audit_value_sql(bool $mysql, string $alias, array $cols, ?string $jsonCol, string $column, array $paths): string
{
    $pieces = [];
    if ($column !== '' && isset($cols[$column]) && preg_match('/^[a-z_]+$/', $column) === 1) {
        $pieces[] = "NULLIF(TRIM(COALESCE($alias.$column, '')), '')";
    }
    if ($jsonCol !== null && isset($cols[$jsonCol]) && preg_match('/^[a-z_]+$/', $jsonCol) === 1) {
        foreach ($paths as $path) {
            $pieces[] = "NULLIF(TRIM(COALESCE(" . flow_contacts_sole_audit_json_text($mysql, $alias . '.' . $jsonCol, $path) . ", '')), '')";
        }
    }
    if ($pieces === []) {
        return "''";
    }

    return 'COALESCE(' . implode(', ', $pieces) . ", '')";
}

function flow_contacts_sole_audit_company_sql(string $expr): string
{
    $fold = flow_contacts_sole_audit_fold_sql($expr);

    return "CASE WHEN $fold IN ('hq', 'flow') THEN 'hq' WHEN $fold IN ('branch', 'branch') THEN 'branch' ELSE '' END";
}

function flow_contacts_sole_audit_sql(bool $mysql, array $spec, array $cols, array $contactCols, array $listCols = [], bool $ids = false): string
{
    $table = (string) $spec['table'];
    $jsonCol = is_string($spec['json_col'] ?? null) ? (string) $spec['json_col'] : null;
    $company = flow_contacts_sole_audit_company_sql(flow_contacts_sole_audit_value_sql(
        $mysql,
        'b',
        $cols,
        $jsonCol,
        (string) $spec['company_col'],
        is_array($spec['company_paths']) ? $spec['company_paths'] : []
    ));
    $listJoin = '';
    if ($table === 'inkorg_threads' && isset($listCols['id'])) {
        $listCompany = flow_contacts_sole_audit_company_sql(flow_contacts_sole_audit_value_sql(
            $mysql,
            'flow_list',
            $listCols,
            isset($listCols['row_json']) ? 'row_json' : null,
            isset($listCols['company']) ? 'company' : '',
            ['$.company', '$.brand']
        ));
        $company = "CASE WHEN ($company) <> '' THEN ($company) ELSE ($listCompany) END";
        if (!class_exists('ThreadRepository')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
        }
        $listJoin = ThreadRepository::listJoinOnThread();
    }
    $cid = flow_contacts_sole_audit_value_sql(
        $mysql,
        'b',
        $cols,
        $jsonCol,
        (string) $spec['contact_col'],
        is_array($spec['contact_paths']) ? $spec['contact_paths'] : []
    );
    $phone = flow_contacts_sole_audit_value_sql($mysql, 'b', $cols, $jsonCol, (string) $spec['phone_col'], is_array($spec['phone_paths']) ? $spec['phone_paths'] : []);
    $email = flow_contacts_sole_audit_value_sql($mysql, 'b', $cols, $jsonCol, (string) $spec['email_col'], is_array($spec['email_paths']) ? $spec['email_paths'] : []);
    $name = flow_contacts_sole_audit_value_sql($mysql, 'b', $cols, $jsonCol, (string) $spec['name_col'], is_array($spec['name_paths']) ? $spec['name_paths'] : []);
    $address = flow_contacts_sole_audit_value_sql($mysql, 'b', $cols, $jsonCol, (string) $spec['address_col'], is_array($spec['address_paths']) ? $spec['address_paths'] : []);
    $join = 'LEFT JOIN (SELECT NULL AS id, NULL AS owner_email, NULL AS owner_phone, NULL AS owner_name_fold, NULL AS row_json WHERE 0) c ON 0';
    $street = "''";
    $postal = "''";
    if (isset($contactCols['id'])) {
        $join = ContactRepository::auditContactJoin($cid);
        if (isset($contactCols['row_json'])) {
            $street = flow_contacts_sole_audit_value_sql($mysql, 'c', $contactCols, 'row_json', '', ['$.street']);
            $postal = flow_contacts_sole_audit_digits_sql(flow_contacts_sole_audit_value_sql(
                $mysql,
                'c',
                $contactCols,
                'row_json',
                isset($contactCols['postal_code']) ? 'postal_code' : '',
                ['$.postal_code']
            ));
        }
    }
    $emailLive = isset($contactCols['owner_email']) ? "LOWER(TRIM(COALESCE(c.owner_email, '')))" : "''";
    $phoneLive = isset($contactCols['owner_phone']) ? flow_contacts_sole_audit_phone_sql($mysql, 'c.owner_phone') : "''";
    $nameLive = isset($contactCols['owner_name_fold']) ? flow_contacts_sole_audit_fold_sql('c.owner_name_fold') : "''";
    $hit = isset($contactCols['id']) ? 'CASE WHEN c.id IS NOT NULL THEN 1 ELSE 0 END' : '0';
    $threadCopy = $table === 'inkorg_threads' || $table === 'inkorg_list';
    $emailSum = $threadCopy
        ? '0'
        : 'SUM(CASE WHEN contact_hit = 1 AND email_copy <> \'\' AND email_live <> \'\' AND email_copy <> email_live THEN 1 ELSE 0 END)';
    $nameSum = $threadCopy
        ? '0'
        : 'SUM(CASE WHEN contact_hit = 1 AND name_copy <> \'\' AND name_live <> \'\' AND name_copy <> name_live THEN 1 ELSE 0 END)';
    $addrWhen = 'addr_copy <> \'\' AND ('
        . '(addr_street <> \'\' AND NOT (INSTR(addr_copy, addr_street) > 0 AND SUBSTR(addr_copy, INSTR(addr_copy, addr_street) + LENGTH(addr_street), 1) IN (\'\', \' \', \',\', \'.\')))'
        . ' OR (LENGTH(addr_postal) >= 5 AND INSTR(addr_digits, addr_postal) = 0)'
        . ')';
    $phoneWhen = 'phone_copy <> \'\' AND phone_live <> \'\' AND phone_copy <> phone_live';
    $inner = 'SELECT ' . ($ids ? 'b.id AS row_id, ' : '') . $company . ' AS company_key, ' . $cid . ' AS cid, ' . $hit . ' AS contact_hit, '
        . flow_contacts_sole_audit_phone_sql($mysql, $phone) . ' AS phone_copy, ' . $phoneLive . ' AS phone_live, '
        . 'LOWER(TRIM(' . $email . ')) AS email_copy, ' . $emailLive . ' AS email_live, '
        . flow_contacts_sole_audit_fold_sql($name) . ' AS name_copy, ' . $nameLive . ' AS name_live, '
        . flow_contacts_sole_audit_fold_sql($address) . ' AS addr_copy, '
        . flow_contacts_sole_audit_digits_sql($address) . ' AS addr_digits, '
        . flow_contacts_sole_audit_fold_sql($street) . ' AS addr_street, '
        . $postal . ' AS addr_postal'
        . ' FROM ' . $table . ' b' . $listJoin . ' ' . $join
        . (in_array($table, FLOW_TENANT_TABLES, true) ? ' WHERE b.tenant_id = ?' : ''); // fas 4: bara den aktuella kundens rader
    if ($ids) {
        return 'SELECT company_key, row_id FROM (' . $inner . ') flow_audit WHERE contact_hit = 1 AND ((' . $phoneWhen . ') OR (' . $addrWhen . '))';
    }

    return 'SELECT company_key, COUNT(*) AS total,'
        . ' SUM(CASE WHEN cid = \'\' THEN 1 ELSE 0 END) AS empty_contact_id,'
        . ' SUM(CASE WHEN cid <> \'\' AND contact_hit = 0 THEN 1 ELSE 0 END) AS missing_contact,'
        . ' SUM(CASE WHEN contact_hit = 1 AND ' . $phoneWhen . ' THEN 1 ELSE 0 END) AS d_phone,'
        . ' ' . $emailSum . ' AS d_email,'
        . ' ' . $nameSum . ' AS d_name,'
        . ' SUM(CASE WHEN contact_hit = 1 AND ' . $addrWhen . ' THEN 1 ELSE 0 END) AS d_address'
        . ' FROM (' . $inner . ') flow_audit GROUP BY company_key';
}

function flow_contacts_maint_repo(PDO $pdo): ContactMaintRepository
{
    return ContactMaintRepository::on($pdo);
}
