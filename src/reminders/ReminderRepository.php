<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/kontakter/AktivitetSql.php';

/**
 * Enda stället med påminnelse-SQL (reminders, reminder_lists, reminder_admin_audit).
 * SQLite och MySQL använder samma satser. Anropare kör dem via prepare/query/exec här.
 * Fas 4: varje sats har `tenant_id = ?` som första platshållare i WHERE (anroparen skickar flow_tenant_param() där)
 * och varje INSERT har tenant_id först i kolumnlistan.
 */
final class ReminderRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public static function statement(string $id): string
    {
        $sql = self::catalog()[$id] ?? null;
        if (!is_string($sql)) {
            throw new RuntimeException('Okänd påminnelse-SQL.');
        }

        // Fas 4: INSERT har tenant_id först och värdet som tal (flow_tenant_sql_id), så att fönstret kan ta bort det.
        return str_contains($sql, '__TENANT__') ? str_replace('__TENANT__', flow_tenant_sql_id(), $sql) : $sql;
    }

    public static function prepare(PDO $pdo, string $id, string $suffix = ''): PDOStatement
    {
        $stmt = $pdo->prepare(self::applyLive($pdo, $id, self::statement($id) . $suffix));
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Påminnelsefrågan gick inte att förbereda.');
        }

        return $stmt;
    }

    /**
     * Satsen utan egna parametrar. Fas 4: den enda platshållaren är `tenant_id = ?`, så den körs med aktuell tenant.
     *
     * @return PDOStatement|false
     */
    public static function query(PDO $pdo, string $id, string $suffix = '')
    {
        $sql = self::applyLive($pdo, $id, self::statement($id) . $suffix);
        $stmt = $pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement || !$stmt->execute([flow_tenant_param()])) {
            return false;
        }

        return $stmt;
    }

    /** @return int|false */
    public static function exec(PDO $pdo, string $id)
    {
        return $pdo->exec(self::statement($id));
    }

    /** @return array<string, string> */
    private static function catalog(): array
    {
        $json = <<<'JSON'
{"r585c90169a":"SELECT 1 FROM reminders WHERE tenant_id = ? AND booking_id = ? LIMIT 1","rf60dd0c97c":"SELECT id FROM reminders WHERE tenant_id = ? AND booking_id = ?","r1c136789c9":"SELECT id, company, assignee, assignees, person, contact_id, thread_id FROM reminders WHERE tenant_id = ? AND id > 0","rf5ff8d3218":"UPDATE reminders SET company = ?, updated_at = ? WHERE tenant_id = ? AND id = ?","r1f89793f84":"SELECT id, company, assignee, assignees, person FROM reminders WHERE tenant_id = ? AND id = ?","r6e16ef4ada":"SELECT company, assignee, assignees, person FROM reminders WHERE tenant_id = ? AND contact_id = ? AND id > 0","r4ec341d95c":"SELECT id, company, assignee, assignees, person, contact_id FROM reminders WHERE tenant_id = ? AND thread_id = ? AND id > 0","r8e016dad52":" FROM reminders WHERE tenant_id = ?","rffec953e1b":"SELECT thread_id FROM reminders WHERE tenant_id = ? AND booking_id = ? AND id > 0","ra3dd91c2b2":"FROM reminders WHERE tenant_id = ? AND contact_id IN (","raa9b48f275":" FROM reminders WHERE tenant_id = ? AND contact_id IN (","ra1aa54a8cd":" FROM reminders WHERE tenant_id = ? AND contact_id = ? AND id > 0 LIMIT 40","rea373b951e":"SELECT booking_id, contact_id FROM reminders WHERE tenant_id = ? AND booking_id > 0 AND contact_id IS NOT NULL AND contact_id <> ''","r238845f838":" FROM reminders WHERE tenant_id = ? AND booking_id = ? AND id > 0 ORDER BY id","ra2e5962a66":"SELECT thread_id FROM reminders WHERE tenant_id = ?","r1028f06072":"SELECT 1 FROM reminders WHERE tenant_id = ? AND thread_id = ? LIMIT 1","r006a970627":"SELECT contact_id FROM reminders WHERE tenant_id = ? AND thread_id = ? AND contact_id IS NOT NULL AND contact_id <> '' ORDER BY id DESC LIMIT 1","re549f7b3c7":"SELECT thread_id, contact_id FROM reminders WHERE tenant_id = ? AND thread_id IN (","rbd2201fa30":"SELECT contact_id FROM reminders WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND (updated_at >= ? OR due_at >= ? OR created_at >= ?)","r33acf9a201":"SELECT * FROM reminders WHERE tenant_id = ? AND booking_id = ? ORDER BY id DESC LIMIT 1","r0ea6ed33d1":"SELECT company FROM reminders WHERE tenant_id = ? AND id = ?","r5d499f1ff2":"SELECT COUNT(*) FROM reminders WHERE tenant_id = ? AND contact_id = ?","r6b4d88b409":" FROM reminders WHERE tenant_id = ? AND id > 0","r03f44b1e08":"SELECT thread_id FROM reminders WHERE tenant_id = ? AND id > 0 AND thread_id IS NOT NULL AND TRIM(thread_id) <> ''","re478168282":"UPDATE reminders SET contact_id = ? WHERE tenant_id = ? AND id = ?","r700d3dcdaa":"SELECT id, thread_id, contact_id, company, note, title FROM reminders WHERE tenant_id = ? AND id > 0","rd7b9e94d35":"SELECT * FROM reminders WHERE tenant_id = ? AND id > 0 AND (","rba56bde9ed":"INSERT INTO reminders (tenant_id, id, contact_id) VALUES (1, ?, ?)","r6dd06e5ea7":"SELECT id, due_at, completed_at, title FROM reminders WHERE tenant_id = ? AND contact_id = ? ORDER BY due_at DESC, id DESC","reab1cdc45a":"SELECT id, due_at, completed_at FROM reminders WHERE tenant_id = ? AND contact_id = ? ORDER BY due_at DESC, id DESC","rcfcaef531e":"UPDATE reminders SET contact_id = ? WHERE tenant_id = ? AND id = ? AND (contact_id IS NULL OR contact_id = '')","r7594c4f311":"UPDATE reminders SET contact_id = NULL WHERE tenant_id = ? AND id = ?","rd6b8207e9b":" FROM reminders WHERE tenant_id = ? AND contact_id = ? ORDER BY updated_at DESC, id DESC LIMIT ","r670092702a":"SELECT id FROM reminders WHERE tenant_id = ? ORDER BY id LIMIT 1","ree303977ff":"UPDATE reminders SET contact_id = '' WHERE tenant_id = ? AND id = ?","rc1e99fbadc":"SELECT id, title, note, thread_id FROM reminders WHERE tenant_id = ? AND thread_id = ? AND id > 0","r6f23e8802e":"SELECT * FROM reminders WHERE tenant_id = ? AND id = ?","rf6fa9704ed":"INSERT INTO reminder_admin_audit (\n            tenant_id, created_at, reminder_id, action,\n            old_owner, new_owner,\n            old_street, new_street, old_zip, new_zip, old_city, new_city,\n            contact_id,\n            old_contact_street, old_contact_zip, old_contact_city,\n            new_contact_street, new_contact_zip, new_contact_city,\n            old_email, new_email,\n            undone\n        ) VALUES (__TENANT__, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)","r66fede3c98":"SELECT id, created_at, reminder_id, action, old_owner, new_owner,\n            old_street, new_street, old_zip, new_zip, old_city, new_city,\n            contact_id, old_contact_street, old_contact_zip, old_contact_city,\n            new_contact_street, new_contact_zip, new_contact_city,\n            old_email, new_email, undone\n         FROM reminder_admin_audit WHERE tenant_id = ? ORDER BY id","r25adeb7bc6":", company, created_at, updated_at FROM reminders WHERE tenant_id = ?","r5518a10300":"SELECT COUNT(*) FROM reminders WHERE tenant_id = ?","r3c61db5e28":"SELECT id FROM reminders WHERE tenant_id = ? AND contact_id = ? AND id != ?","r9fc3ee0ac0":"SELECT * FROM reminders WHERE tenant_id = ? AND contact_id = ? AND id > 0 AND (","r1055bf18e2":"SELECT * FROM reminders WHERE tenant_id = ? AND thread_id = ? AND id > 0 ORDER BY id DESC","r7ec375825b":"SELECT id FROM reminders WHERE tenant_id = ?","r757afa825b":"SELECT id FROM reminder_lists WHERE tenant_id = ? ORDER BY id ASC LIMIT 1","r1bcd9dab43":"SELECT id FROM reminders WHERE tenant_id = ? AND ","r754d633896":"SELECT COUNT(*) FROM reminders WHERE tenant_id = ? AND id > 0 AND ","r1b56d46dcc":" AS v, COUNT(*) AS n FROM reminders WHERE tenant_id = ? AND id > 0 AND company IN (","rad18ed06ca":"SELECT assignees AS v, COUNT(*) AS n FROM reminders WHERE tenant_id = ? AND id > 0 AND company IN (","r2b5b860309":" THEN 1 ELSE 0 END) AS assignees\n             FROM reminders WHERE tenant_id = ? AND id > 0 AND company IN (","rd0791a4bb8":" FROM reminders WHERE tenant_id = ? AND list_id = ? AND id > 0 AND ","r0640bbffde":"SELECT 1 FROM reminders WHERE tenant_id = ? AND id = ? AND ","r0b187a1c51":"SELECT * FROM reminders WHERE tenant_id = ? AND id > 0 AND (completed_at IS NULL OR completed_at = '') AND contact_id IS NOT NULL AND contact_id != ''","r1ffe6b64f4":"SELECT completed_at FROM reminders WHERE tenant_id = ? AND id = ?","r2d47ffc313":"SELECT * FROM reminders WHERE tenant_id = ? AND id IN (","r44c0e57ebd":"INSERT INTO reminder_lists (tenant_id, name, created_at) VALUES (__TENANT__, ?, ?)","r82421a7122":"SELECT id FROM reminder_lists WHERE tenant_id = ? AND id = ?","rd8a6e91ec6":"SELECT id FROM reminders WHERE tenant_id = ? AND id IN (","rfc3c2bc61a":"DELETE FROM reminders WHERE tenant_id = ? AND id IN (","rf53fdb288e":"SELECT id FROM reminders WHERE tenant_id = ? AND id = ?","raba200d140":" FROM reminders WHERE tenant_id = ? AND list_id = ? AND id > 0","r1f82b73a54":" FROM reminders WHERE tenant_id = ? AND id IN (","r5e64b12668":"SELECT id, completed_at FROM reminders WHERE tenant_id = ? AND completed_at IS NOT NULL","r00622f3987":"SELECT * FROM reminders WHERE tenant_id = ? AND id > 0","r69fb949fc2":"UPDATE reminders SET ringt = ringt + 1, updated_at = ? WHERE tenant_id = ? AND id = ?","r8ef358b0bb":"UPDATE reminders SET pratat = pratat + 1, updated_at = ? WHERE tenant_id = ? AND id = ?","rebd84c1513":"UPDATE reminders SET mailat = mailat + 1, updated_at = ? WHERE tenant_id = ? AND id = ?","r76c9059c7f":"UPDATE reminders SET smsat = smsat + 1, updated_at = ? WHERE tenant_id = ? AND id = ?","rd82e4242c6":"SELECT * FROM reminders WHERE tenant_id = ? AND booking_id = ? AND completed_at IS NULL LIMIT 1","rfed2105215":"SELECT assignee, updated_at FROM reminders WHERE tenant_id = ? AND assignee IS NOT NULL AND assignee <> ''","r41e5400c23":"SELECT * FROM reminders WHERE tenant_id = ? ORDER BY id ASC","r16090ce012":"SELECT COUNT(*), IFNULL(MAX(updated_at), ''), IFNULL(MAX(id), 0) FROM reminders WHERE tenant_id = ? AND company = ?","remailkey01":"SELECT r.contact_id, r.completed_at, r.due_at, r.tags, r.updated_at, r.created_at, l.name AS list_name FROM reminders r LEFT JOIN reminder_lists l ON l.tenant_id = ? AND l.id = r.list_id WHERE r.tenant_id = ? AND r.contact_id IN (","remailkey02":"JOIN reminders r ON r.tenant_id = ? AND r.id = p.reminder_id WHERE r.contact_id IN (","roffice1":"SELECT contact_id FROM reminders WHERE tenant_id = ? AND company = ? AND contact_id <> ''","roffice2":"SELECT contact_id FROM reminders WHERE tenant_id = ? AND contact_id <> '' AND company <> '' AND company <> ?","rmailrows":"SELECT contact_id, email FROM reminders WHERE tenant_id = ? AND id > 0","ridrows":"SELECT contact_id FROM reminders WHERE tenant_id = ? AND id > 0","rkeyboth":"SELECT contact_id, email, phone, created_at, updated_at, due_at FROM reminders WHERE tenant_id = ? AND (updated_at >= ? OR created_at >= ? OR due_at >= ?)","rkeyemail":"SELECT contact_id, email, created_at, updated_at, due_at FROM reminders WHERE tenant_id = ? AND (updated_at >= ? OR created_at >= ? OR due_at >= ?)","rkeyphone":"SELECT contact_id, phone, created_at, updated_at, due_at FROM reminders WHERE tenant_id = ? AND (updated_at >= ? OR created_at >= ? OR due_at >= ?)","rkeynone":"SELECT contact_id, created_at, updated_at, due_at FROM reminders WHERE tenant_id = ? AND (updated_at >= ? OR created_at >= ? OR due_at >= ?)","risojoin":"SELECT id, contact_id FROM reminders WHERE tenant_id = ?"}
JSON;
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Påminnelse-SQL gick inte att läsa.');
        }
        $out = [];
        foreach ($decoded as $id => $sql) {
            if (is_string($id) && is_string($sql)) {
                $out[$id] = $sql;
            }
        }

        return $out;
    }

    public static function prepareLiteral(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Påminnelsefrågan gick inte att förbereda.');
        }

        return $stmt;
    }

    /** @return PDOStatement|false */
    public static function queryLiteral(PDO $pdo, string $sql)
    {
        return $pdo->query($sql);
    }

    /**
     * Anteckningar för påminnelser vars anteckning kan innehålla sökordet (överurval).
     * PHP-filtret avgör träffen. Mönstren är LIKE med ESCAPE '!' och bindas av anroparen.
     *
     * @return array<int, mixed> id => rå note
     */
    public static function noteCandidates(PDO $pdo, string $like, string $kelvin, string $dotted): array
    {
        $stmt = self::prepareLiteral($pdo, "SELECT id, note FROM reminders WHERE tenant_id = ? AND (note LIKE ? ESCAPE '!' OR note LIKE ? ESCAPE '!' OR note LIKE ? ESCAPE '!')");
        $stmt->execute([flow_tenant_param(), $like, $kelvin, $dotted]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $out[(int) $row['id']] = $row['note'];
            }
        }

        return $out;
    }

    /** @return int|false */
    public static function execLiteral(PDO $pdo, string $sql)
    {
        return $pdo->exec($sql);
    }

    /**
     * Kundkortet: kontaktens påminnelser (utan raderade). Reservkedja för äldre scheman:
     * utan deleted_at, sedan utan assignee. Null när ingen variant går att köra.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function forContact(PDO $pdo, string|int $tenant, string $contactId): ?array
    {
        $order = ' ORDER BY due_at ASC, id ASC';
        $base = ' FROM reminders WHERE tenant_id = ? AND contact_id = ?';
        $variants = [
            'SELECT id, due_at, completed_at, title, assignee' . $base . " AND (deleted_at IS NULL OR deleted_at = '')" . $order,
            'SELECT id, due_at, completed_at, title, assignee' . $base . $order,
            'SELECT id, due_at, completed_at, title' . $base . $order,
        ];
        foreach ($variants as $sql) {
            try {
                $stmt = self::prepareLiteral($pdo, $sql);
                $stmt->execute([$tenant, $contactId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                return is_array($rows) ? $rows : [];
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>|null
     */
    public static function titlesByIds(PDO $pdo, string|int $tenant, array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = self::prepareLiteral($pdo, 'SELECT id, title FROM reminders WHERE tenant_id = ? AND id IN (' . $marks . ')');
            $stmt->execute(array_merge([$tenant], array_values($ids)));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return is_array($rows) ? $rows : [];
        } catch (Throwable) {
            return null;
        }
    }

    public static function tableExists(PDO $pdo, string $table): bool
    {
        if (preg_match('/\A[a-z_]+\z/', $table) !== 1) {
            return false;
        }
        if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
            return true;
        }
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $stmt = self::queryLiteral($pdo, 'SHOW TABLES LIKE ' . $pdo->quote($table));

                return $stmt !== false && (bool) $stmt->fetchColumn();
            }
            $stmt = self::queryLiteral($pdo, "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table));

            return $stmt !== false && (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    public static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        if (preg_match('/\A[a-z_]+\z/', $table) !== 1 || preg_match('/\A[a-z_]+\z/', $column) !== 1) {
            return false;
        }
        if (!self::tableExists($pdo, $table)) {
            return false;
        }
        if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
            return true;
        }
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $stmt = self::queryLiteral($pdo, 'SHOW COLUMNS FROM `' . $table . '` LIKE ' . $pdo->quote($column));

                return $stmt !== false && (bool) $stmt->fetch();
            }
            $stmt = self::queryLiteral($pdo, 'PRAGMA table_info(' . $table . ')');
            foreach ($stmt ? $stmt->fetchAll() : [] as $row) {
                if (is_array($row) && (string) ($row['name'] ?? '') === $column) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public static function databaseScopeName(PDO $pdo): string
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = self::queryLiteral($pdo, 'SELECT DATABASE()');

            return $stmt instanceof PDOStatement ? (string) $stmt->fetchColumn() : '';
        }
        $stmt = self::queryLiteral($pdo, 'PRAGMA database_list');
        $row = $stmt instanceof PDOStatement ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return is_array($row) ? (string) ($row['file'] ?? '') : '';
    }

    /** @return list<array<string, mixed>> */
    public static function ortKeyRows(PDO $pdo): array
    {
        $tbl = flow_kt_name('json_docs', $pdo);
        $sql = "SELECT doc_key, payload FROM " . $tbl . " WHERE tenant_id = ? AND doc_key LIKE 'ort\\_%' ESCAPE '\\'";
        $stmt = flow_tenant_query($pdo, $sql);
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $rows = $stmt->fetchAll();
        $rows = is_array($rows) ? $rows : [];
        if ($tbl === 'json_docs_t' && flow_table_exists($pdo, 'json_docs')) { // läsreserv: gamla raden samma kund, _t vinner per nyckel
            $old = flow_tenant_query($pdo, "SELECT doc_key, payload FROM json_docs WHERE tenant_id = ? AND doc_key LIKE 'ort\\_%' ESCAPE '\\'");
            $have = array_column($rows, 'doc_key');
            foreach ($old instanceof PDOStatement ? $old->fetchAll() : [] as $row) {
                if (!in_array($row['doc_key'], $have, true)) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    public static function ensureDedupeLog(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        if ($driver === 'mysql') {
            self::execLiteral(
                $pdo,
                'CREATE TABLE IF NOT EXISTS reminder_dedupe_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                batch_id VARCHAR(64) NOT NULL,
                reminder_id INT NOT NULL,
                kept_id INT NOT NULL,
                role VARCHAR(16) NOT NULL,
                contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
                product VARCHAR(32) NOT NULL DEFAULT \'\',
                old_note TEXT,
                old_completed_at DATETIME DEFAULT NULL,
                old_booking_id INT DEFAULT NULL,
                old_thread_id VARCHAR(64) DEFAULT NULL,
                old_ringt INT NOT NULL DEFAULT 0,
                old_pratat INT NOT NULL DEFAULT 0,
                old_mailat INT NOT NULL DEFAULT 0,
                old_smsat INT NOT NULL DEFAULT 0,
                order_moved TINYINT(1) NOT NULL DEFAULT 0,
                booking_ids TEXT,
                undone TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY reminder_dedupe_log_batch (batch_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            self::ensureTenantIndex($pdo, $driver, 'reminder_dedupe_log');

            return;
        }
        self::execLiteral(
            $pdo,
            'CREATE TABLE IF NOT EXISTS reminder_dedupe_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                batch_id TEXT NOT NULL,
                reminder_id INTEGER NOT NULL,
                kept_id INTEGER NOT NULL,
                role TEXT NOT NULL,
                contact_id TEXT NOT NULL DEFAULT \'\',
                product TEXT NOT NULL DEFAULT \'\',
                old_note TEXT,
                old_completed_at TEXT,
                old_booking_id INTEGER,
                old_thread_id TEXT,
                old_ringt INTEGER NOT NULL DEFAULT 0,
                old_pratat INTEGER NOT NULL DEFAULT 0,
                old_mailat INTEGER NOT NULL DEFAULT 0,
                old_smsat INTEGER NOT NULL DEFAULT 0,
                order_moved INTEGER NOT NULL DEFAULT 0,
                booking_ids TEXT,
                undone INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )'
        );
        self::execLiteral($pdo, 'CREATE INDEX IF NOT EXISTS reminder_dedupe_log_batch ON reminder_dedupe_log (batch_id)');
        self::ensureTenantIndex($pdo, $driver, 'reminder_dedupe_log');
    }

    /** Fas 4: loggtabellerna kan skapas efter migreringen, så tenant-indexet läggs när de skapas. */
    private static function ensureTenantIndex(PDO $pdo, string $driver, string $table): void
    {
        if (function_exists('flow_ensure_tenant_indexes')) {
            flow_ensure_tenant_indexes($pdo, $driver, [$table]);
        }
    }

    /** @param list<mixed> $values */
    public static function insertDedupeLog(PDO $pdo, array $values): void
    {
        self::prepareLiteral(
            $pdo,
            'INSERT INTO reminder_dedupe_log (
            tenant_id, batch_id, reminder_id, kept_id, role, contact_id, product,
            old_note, old_completed_at, old_booking_id, old_thread_id,
            old_ringt, old_pratat, old_mailat, old_smsat,
            order_moved, booking_ids, undone, created_at
        ) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
        )->execute($values);
    }

    /** @return list<array<string, mixed>> */
    public static function dedupeLogForBatch(PDO $pdo, string $batch): array
    {
        $stmt = self::prepareLiteral($pdo, 'SELECT * FROM reminder_dedupe_log WHERE tenant_id = ? AND batch_id = ? AND undone = 0 ORDER BY id ASC');
        $stmt->execute([flow_tenant_param(), $batch]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public static function markDedupeUndone(PDO $pdo, string $batch): void
    {
        self::prepareLiteral($pdo, 'UPDATE reminder_dedupe_log SET undone = 1 WHERE tenant_id = ? AND batch_id = ? AND undone = 0')->execute([flow_tenant_param(), $batch]);
    }

    public static function createRestoreLog(PDO $pdo, string $driver): void
    {
        if ($driver === 'mysql') {
            self::execLiteral(
                $pdo,
                'CREATE TABLE IF NOT EXISTS reminder_restore_log (
                    tenant_id INT NOT NULL,
                    batch_id VARCHAR(64) NOT NULL,
                    id INT UNSIGNED NOT NULL,
                    source_file VARCHAR(255) DEFAULT NULL,
                    inserted_at DATETIME NOT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    KEY reminder_restore_log_batch (batch_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            self::ensureTenantIndex($pdo, $driver, 'reminder_restore_log');

            return;
        }
        self::execLiteral(
            $pdo,
            'CREATE TABLE IF NOT EXISTS reminder_restore_log (
                    tenant_id INTEGER NOT NULL,
                    batch_id TEXT NOT NULL,
                    id INTEGER NOT NULL,
                    source_file TEXT,
                    inserted_at TEXT NOT NULL,
                    completed_at TEXT
                )'
        );
        self::ensureRestoreLogIndex($pdo);
        self::ensureTenantIndex($pdo, $driver, 'reminder_restore_log');
    }

    public static function ensureRestoreLogIndex(PDO $pdo): void
    {
        self::execLiteral($pdo, 'CREATE INDEX IF NOT EXISTS reminder_restore_log_batch ON reminder_restore_log (batch_id)');
    }

    /** @param list<mixed> $values */
    public static function insertRestoreLog(PDO $pdo, array $values): void
    {
        self::prepareLiteral(
            $pdo,
            'INSERT INTO reminder_restore_log (tenant_id, batch_id, id, source_file, inserted_at, completed_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        )->execute($values);
    }

    public static function restoreLogForBatch(PDO $pdo, string $batch, bool $withCompleted): PDOStatement
    {
        $sql = $withCompleted
            ? 'SELECT id, source_file, completed_at FROM reminder_restore_log WHERE tenant_id = ? AND batch_id = ? ORDER BY id ASC'
            : 'SELECT id, source_file FROM reminder_restore_log WHERE tenant_id = ? AND batch_id = ? ORDER BY id ASC';
        $stmt = self::prepareLiteral($pdo, $sql);
        $stmt->execute([flow_tenant_param(), $batch]);

        return $stmt;
    }

    /**
     * Standardlistan id 1 när kunden inte har någon lista, som schemats INSERT ... WHERE NOT EXISTS gjorde före fas 4
     * (anropas av migreringen direkt efter schemat). Bara tenant 1: id 1 är en global nyckel tills den blir
     * (tenant_id, id). Andra kunder får sin lista när den behövs (FlowPdoStore::defaultListId).
     */
    public static function ensureDefaultList(PDO $pdo, string $driver): void
    {
        if (flow_tenant_param() !== 1) {
            return;
        }
        $sql = 'INSERT INTO reminder_lists (tenant_id, id, name, created_at) SELECT ' . flow_tenant_sql_id() . ', 1, ?, '
            . ($driver === 'mysql' ? 'NOW() FROM DUAL' : "datetime('now')")
            . ' WHERE NOT EXISTS (SELECT 1 FROM reminder_lists WHERE tenant_id = ? LIMIT 1)';
        self::prepareLiteral($pdo, $sql)->execute(['Påminnelser', flow_tenant_param()]);
    }

    /**
     * UPDATE av en rad hos aktuell kund. $set är `kolumn = ?, ...` (kontrollerade kolumnnamn). Parametrarna till execute:
     * värdena i $set, sedan flow_tenant_param() och id.
     */
    public static function updateById(PDO $pdo, string $set): PDOStatement
    {
        return self::prepareLiteral($pdo, 'UPDATE reminders SET ' . $set . ' WHERE tenant_id = ? AND id = ?');
    }

    /**
     * INSERT med kolumnerna i $columns (kontrollerade namn) för aktuell kund: tenant_id först och värdet som tal
     * (flow_tenant_sql_id). Parametrarna till execute: ett värde per kolumn.
     *
     * @param list<string> $columns
     */
    public static function insertColumns(PDO $pdo, array $columns): PDOStatement
    {
        foreach ($columns as $column) {
            if (preg_match('/\A[a-z_]+\z/', (string) $column) !== 1) {
                throw new InvalidArgumentException('Ogiltig kolumn.');
            }
        }
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $list = implode(', ', $columns);
        $tenant = flow_tenant_sql_id();
        $sql = 'INSERT INTO reminders (tenant_id, ' . $list . ') VALUES (' . $tenant . ', ' . $marks . ')';

        return self::prepareLiteral($pdo, $sql);
    }

    /** Satser som listar synliga rader. Get-by-id och skrivningar ingår inte. */
    public static function hidesLiveRows(string $id): bool
    {
        static $ids = [
            'raba200d140' => true,
            'rd6b8207e9b' => true,
            'r6dd06e5ea7' => true,
            'reab1cdc45a' => true,
            'r585c90169a' => true,
            'rf60dd0c97c' => true,
            'r1028f06072' => true,
            'rd82e4242c6' => true,
            'r5d499f1ff2' => true,
            'r1055bf18e2' => true,
            // Felpåminnelse per tråd. Raderad rad är inte kvar, samma som flow.
            'rc1e99fbadc' => true,
        ];

        return isset($ids[$id]);
    }

    /**
     * Antal påminnelser per kontakt för de givna id:na, med samma borttagningsfilter som kortet.
     *
     * @param list<string> $ids
     * @return array<string,int>
     */
    public static function countsForContacts(PDO $pdo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, COUNT(*) AS n FROM reminders WHERE tenant_id = ? AND contact_id IN (' . $in . ')' . self::liveClause($pdo) . ' GROUP BY contact_id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Senast klarmarkerad påminnelse per kontakt («Senast i kontakt»): klar = kontakten skedde, en skapad eller förfallen är ingen kontakt.
     * En fråga för alla id, papperskorgen räknas inte.
     *
     * @param list<string> $ids
     * @return array<string,string> kontakt-id => completed_at
     */
    public static function lastDoneForContacts(PDO $pdo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, MAX(completed_at) AS last_at FROM reminders WHERE tenant_id = ? AND contact_id IN (' . $in . ')'
            . ' AND completed_at IS NOT NULL' . self::liveClause($pdo) . ' GROUP BY contact_id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (string) $r['last_at'];
        }

        return $out;
    }

    /**
     * Underfråga: kontakter med en påminnelse klarmarkerad från och med $from (Y-m-d H:i:s). Okorrelerad, eget tenant-villkor, aldrig NULL-id.
     *
     * @return array{sql:string,args:list<mixed>}
     */
    public static function doneContactsSql(PDO $pdo, string $from): array
    {
        return [
            'sql' => 'SELECT ' . FlowKontaktAktivitetSql::contactIdExpr($pdo) . " FROM reminders WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND completed_at IS NOT NULL AND completed_at >= ?"
                . self::liveClause($pdo),
            'args' => [flow_tenant_param(), $from],
        ];
    }

    /**
     * Tidslinjen: kontaktens påminnelser, nyast först, högst $limit (1..50). Tid = klar-tid, annars förfallotid, annars skapad.
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return list<array<string,mixed>> id, title, ev_at, completed_at, assignee
     */
    public static function timelineRowsForContact(PDO $pdo, string $contactId, ?array $cursor, int $limit): array
    {
        $at = 'COALESCE(completed_at, due_at, created_at)';
        $cur = FlowKontaktAktivitetSql::cursorWhere($at, 'id', $cursor, true);
        $sql = 'SELECT id, title, ' . $at . ' AS ev_at, completed_at, assignee FROM reminders WHERE tenant_id = ? AND contact_id = ?'
            . self::liveClause($pdo) . $cur['sql'] . ' ORDER BY ev_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit)));
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param(), $contactId], $cur['args']));

            return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Påminnelser som en affär pekar på (deal_links). Tenant först, bundna id, raderade (papperskorgen) syns inte.
     * Med $contactId måste påminnelsen ha just den kontakten (kontrollen vid koppling). Läsning, fel ger tomt.
     *
     * @param list<string> $ids
     * @return list<array<string,mixed>> id, title, due_at, completed_at, contact_id
     */
    public static function rowsForDealLinks(PDO $pdo, array $ids, ?string $contactId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $sql = 'SELECT id, title, due_at, completed_at, contact_id FROM reminders WHERE tenant_id = ? AND id > 0 AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')' . ($contactId !== null ? ' AND contact_id = ?' : '') . self::liveClause($pdo);
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge([flow_tenant_param()], $ids, $contactId !== null ? [$contactId] : []));

            return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    public static function liveClause(PDO $pdo): string
    {
        if (!self::trashColumnReady($pdo)) {
            return '';
        }

        return " AND (deleted_at IS NULL OR deleted_at = '')";
    }

    public static function withLiveRows(string $id, string $sql, ?PDO $pdo): string
    {
        if (!$pdo instanceof PDO || !self::hidesLiveRows($id) || !self::trashColumnReady($pdo)) {
            return $sql;
        }

        return self::insertLiveClause($sql);
    }

    /**
     * deleted_at/deleted_by. Skapas först när någon raderar, inte vid sidvisning.
     */
    public static function ensureTrashColumns(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $atType = $driver === 'mysql' ? 'DATETIME NULL DEFAULT NULL' : 'TEXT';
        $byType = $driver === 'mysql' ? 'VARCHAR(191) NULL DEFAULT NULL' : 'TEXT';
        if (!self::hasColumnRaw($pdo, 'reminders', 'deleted_at')) {
            self::execLiteral($pdo, 'ALTER TABLE reminders ADD COLUMN deleted_at ' . $atType);
        }
        if (!self::hasColumnRaw($pdo, 'reminders', 'deleted_by')) {
            self::execLiteral($pdo, 'ALTER TABLE reminders ADD COLUMN deleted_by ' . $byType);
        }
        self::trashReadyMap()[$pdo] = self::hasColumnRaw($pdo, 'reminders', 'deleted_at');
    }

    public static function markTrashed(PDO $pdo, int $id, string $at, string $by): int
    {
        self::ensureTrashColumns($pdo);
        $stmt = self::prepareLiteral(
            $pdo,
            'UPDATE reminders SET deleted_at = ?, deleted_by = ?, updated_at = ? WHERE tenant_id = ? AND id = ?'
        );
        $stmt->execute([$at, $by !== '' ? $by : null, $at, flow_tenant_param(), $id]);
        self::trashReadyMap()[$pdo] = true;

        return $stmt->rowCount();
    }

    /**
     * Papperskorgen: mjukt raderade påminnelser, senast raderade först.
     *
     * $companySql/$companyParams: bolagsvillkor i SQL (som flow_company_allowed), så gränsen gäller tillåtna rader.
     *
     * @param list<mixed> $companyParams
     * @return list<array<string, mixed>>
     */
    public static function listTrashed(PDO $pdo, int $limit = 200, string $companySql = '', array $companyParams = []): array
    {
        if (!self::trashColumnReady($pdo)) {
            return [];
        }
        $stmt = self::prepareLiteral(
            $pdo,
            "SELECT * FROM reminders WHERE tenant_id = ? AND deleted_at IS NOT NULL AND deleted_at <> ''"
            . ($companySql !== '' ? ' AND (' . $companySql . ')' : '')
            . ' ORDER BY deleted_at DESC, id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(array_merge([flow_tenant_param()], $companyParams));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? array_values($rows) : [];
    }

    public static function markRestored(PDO $pdo, int $id, string $at): void
    {
        self::ensureTrashColumns($pdo);
        self::prepareLiteral(
            $pdo,
            'UPDATE reminders SET deleted_at = NULL, deleted_by = NULL, updated_at = ? WHERE tenant_id = ? AND id = ?'
        )->execute([$at, flow_tenant_param(), $id]);
        self::trashReadyMap()[$pdo] = true;
    }

    /**
     * @return array{deleted_at:?string,deleted_by:?string}
     */
    public static function trashStamp(PDO $pdo, int $id): array
    {
        $empty = ['deleted_at' => null, 'deleted_by' => null];
        if (!self::trashColumnReady($pdo)) {
            return $empty;
        }
        $stmt = self::prepareLiteral($pdo, 'SELECT deleted_at, deleted_by FROM reminders WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $empty;
        }
        $at = trim((string) ($row['deleted_at'] ?? ''));
        $by = trim((string) ($row['deleted_by'] ?? ''));

        return [
            'deleted_at' => $at !== '' ? $at : null,
            'deleted_by' => $by !== '' ? $by : null,
        ];
    }

    /** @return WeakMap<PDO, bool> */
    private static function trashReadyMap(): WeakMap
    {
        return flow_pdo_cache('reminders_trash_ready');
    }

    private static function applyLive(PDO $pdo, string $id, string $sql): string
    {
        return self::withLiveRows($id, $sql, $pdo);
    }

    private static function insertLiveClause(string $sql): string
    {
        $clause = " AND (deleted_at IS NULL OR deleted_at = '')";
        if (preg_match('/\sORDER\s+BY\b/i', $sql, $match, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $match[0][1];

            return substr($sql, 0, $at) . $clause . substr($sql, $at);
        }
        if (preg_match('/\sLIMIT\b/i', $sql, $match, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $match[0][1];

            return substr($sql, 0, $at) . $clause . substr($sql, $at);
        }

        return $sql . $clause;
    }

    private static function trashColumnReady(PDO $pdo): bool
    {
        $map = self::trashReadyMap();
        if (isset($map[$pdo])) {
            return $map[$pdo];
        }
        $ready = self::hasColumnRaw($pdo, 'reminders', 'deleted_at');
        $map[$pdo] = $ready;

        return $ready;
    }

    private static function hasColumnRaw(PDO $pdo, string $table, string $column): bool
    {
        if (preg_match('/\A[a-z_]+\z/', $table) !== 1 || preg_match('/\A[a-z_]+\z/', $column) !== 1) {
            return false;
        }
        try {
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $stmt = self::queryLiteral($pdo, 'SHOW COLUMNS FROM `' . $table . '` LIKE ' . $pdo->quote($column));

                return $stmt !== false && (bool) $stmt->fetch();
            }
            $stmt = self::queryLiteral($pdo, 'PRAGMA table_info(' . $table . ')');
            foreach ($stmt ? $stmt->fetchAll() : [] as $row) {
                if (is_array($row) && (string) ($row['name'] ?? '') === $column) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Instrumentpanelens påminnelseräkning för kunden (id > 0 utesluter papperskorgen).
     * Returnerar heltal per kolumn, eller null när tabellen inte går att läsa.
     *
     * @return array{n_ongoing:int,n_today:int,n_late:int,n_mine:int}|null
     */
    public function dashboardCounts(string $todayStart, string $tomorrowStart, ?string $meName): ?array
    {
        $open = "(completed_at IS NULL OR completed_at = '')";
        $due = "due_at IS NOT NULL AND due_at <> ''";
        $whoSql = '0';
        $whoArgs = [];
        if ($meName !== null && trim($meName) !== '' && function_exists('flow_reminder_assignee_sql')) {
            try {
                [$whoSql, $whoArgs] = flow_reminder_assignee_sql($this->pdo, $meName, null);
            } catch (Throwable) {
                [$whoSql, $whoArgs] = ['0', []];
            }
        }
        $sql = 'SELECT COALESCE(SUM(CASE WHEN ' . $open . ' THEN 1 ELSE 0 END), 0) AS n_ongoing,'
            . ' COALESCE(SUM(CASE WHEN ' . $open . ' AND ' . $due . ' AND due_at >= ? AND due_at < ? THEN 1 ELSE 0 END), 0) AS n_today,'
            . ' COALESCE(SUM(CASE WHEN ' . $open . ' AND ' . $due . ' AND due_at < ? THEN 1 ELSE 0 END), 0) AS n_late,'
            . ' COALESCE(SUM(CASE WHEN ' . $open . ' AND (' . $whoSql . ') THEN 1 ELSE 0 END), 0) AS n_mine'
            . ' FROM reminders WHERE tenant_id = ? AND id > 0';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_values(array_merge([$todayStart, $tomorrowStart, $todayStart], $whoArgs, [flow_tenant_param()])));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }

        return array_map(static fn (mixed $v): int => (int) $v, $row);
    }

    /** Demoseeden: kontakt-id till påminnelse-id för en tenant. @return array<string,int> */
    public function idsByContactForTenant(int $tenant): array
    {
        $stmt = $this->pdo->prepare('SELECT id, contact_id FROM reminders WHERE tenant_id = ?');
        $stmt->execute([$tenant]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (int) $r['id'];
        }

        return $out;
    }

    /**
     * Påminnelser med en exakt titel på en lista, öppna och klara. $limit 0 är alla rader.
     *
     * @return list<array<string,mixed>>
     */
    public static function remindersWithTitle(PDO $pdo, int $listId, string $title, int $limit = 30): array
    {
        $sql = 'SELECT ' . flow_reminder_list_columns(true, $pdo) . self::statement('raba200d140')
            . ' AND title = ? ORDER BY id ASC';
        if ($limit > 0) {
            $sql .= flow_sql_limit_clause($limit, 0);
        }
        $sql = self::withLiveRows('raba200d140', $sql, $pdo);
        $stmt = self::prepareLiteral($pdo, $sql);
        $stmt->execute([flow_tenant_param(), $listId, $title]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $out[] = flow_hydrate_reminder($row);
            }
        }

        return $out;
    }

    /** Demoseeden: första listan med namnet för en tenant, eller null. */
    public function listIdByNameForTenant(int $tenant, string $name): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM reminder_lists WHERE tenant_id = ? AND name = ? ORDER BY id LIMIT 1');
        $stmt->execute([$tenant, $name]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}

function flow_reminder_sql(string $id): string
{
    $sql = ReminderRepository::statement($id);
    if (!ReminderRepository::hidesLiveRows($id) || !empty($GLOBALS['_FLOW_REMINDER_SQL_LIVE'])) {
        return $sql;
    }
    $GLOBALS['_FLOW_REMINDER_SQL_LIVE'] = 1;
    try {
        $pdo = null;
        if (function_exists('flow_store')) {
            $store = flow_store();
            if ($store instanceof FlowPdoStore) {
                $pdo = $store->pdo();
            }
        }

        return ReminderRepository::withLiveRows($id, $sql, $pdo);
    } catch (Throwable) {
        return $sql;
    } finally {
        unset($GLOBALS['_FLOW_REMINDER_SQL_LIVE']);
    }
}

function flow_reminder_repository(PDO $pdo): ReminderRepository
{
    return ReminderRepository::on($pdo);
}

/** @param list<string> $columns @param list<mixed> $values */
function flow_reminder_insert_id(PDO $pdo, array $columns, array $values): int
{
    return flow_sql_insert_id($pdo, 'reminders', $columns, $values);
}

function flow_reminder_list_insert_id(PDO $pdo, string $name, string $createdAt): int
{
    return flow_sql_insert_id($pdo, 'reminder_lists', ['name', 'created_at'], [$name, $createdAt]);
}


function flow_reminders_product_contact_select(): string
{
    return "SELECT contact_id FROM reminders WHERE tenant_id = ? AND job_type = ? AND contact_id IS NOT NULL AND contact_id != ''";
}
