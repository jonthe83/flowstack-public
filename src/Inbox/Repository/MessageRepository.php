<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Inkorgens SQL för meddelanden och anteckningar.
 * SQLite och MySQL. Anropas av FlowPdoInkorgStore och av domänen.
 */
trait InboxMessageSql
{

    /** @return list<array<string,mixed>> */
    public function listMessages(): array
    {
        $GLOBALS['_FLOW_INKORG_MESSAGES_ALL'] = (int) ($GLOBALS['_FLOW_INKORG_MESSAGES_ALL'] ?? 0) + 1;
        $out = [];
        foreach (flow_tenant_query($this->pdo(), 'SELECT row_json FROM inkorg_messages WHERE tenant_id = ?')->fetchAll() as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }
        return $out;
    }


    public function messagesRevision(): string
    {
        $pdo = $this->pdo();
        $id = spl_object_id($pdo);
        if (!empty($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'])) {
            $cached = $GLOBALS['_FLOW_IX_MSG_REV'][$id] ?? null;

            return is_string($cached) ? $cached : 'light';
        }
        $GLOBALS['_FLOW_IX_MSG_REV_SCAN'] = (int) ($GLOBALS['_FLOW_IX_MSG_REV_SCAN'] ?? 0) + 1;
        $busy = function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo);
        if (!$busy && isset($GLOBALS['_FLOW_IX_MSG_REV'][$id]) && is_string($GLOBALS['_FLOW_IX_MSG_REV'][$id])) {
            return $GLOBALS['_FLOW_IX_MSG_REV'][$id];
        }
        $row = flow_tenant_query($pdo, MessageRepository::SQL_REVISION)->fetch(PDO::FETCH_NUM);
        $base = is_array($row) ? implode(':', $row) : '0';
        $rev = $base . ':r' . $this->writeRev();
        if (!$busy) {
            $GLOBALS['_FLOW_IX_MSG_REV'][$id] = $rev;
        }

        return $rev;
    }


    /** @param list<string> $ids @return array<string,array<string,mixed>> */
    public function messagesByIds(array $ids): array
    {
        return $this->rowsByIds('inkorg_messages', $ids);
    }


    /** @param list<string> $ids @return array<string,array<string,mixed>> */
    private function rowsByIds(string $table, array $ids): array
    {
        if ($table !== 'inkorg_messages' && $table !== 'inkorg_threads') {
            return [];
        }
        $want = [];
        foreach ($ids as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id !== '') {
                $want[$id] = true;
            }
        }
        $out = [];
        foreach (array_chunk(array_keys($want), 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT id, row_json FROM ' . $table . ' WHERE tenant_id = ? AND id IN (' . $placeholders . ')';
            $fetched = $this->trySql(function () use ($sql, $chunk): array {
                $stmt = $this->pdo()->prepare($sql);
                $stmt->execute(array_merge([flow_tenant_param()], $chunk));
                $rows = $stmt->fetchAll();

                return is_array($rows) ? $rows : [];
            });
            foreach ($fetched as $dbRow) {
                if (!is_array($dbRow)) {
                    continue;
                }
                $id = (string) ($dbRow['id'] ?? '');
                $decoded = $this->decodeRow($dbRow);
                if ($id !== '' && is_array($decoded)) {
                    $out[$id] = $decoded;
                }
            }
        }

        return $out;
    }


    public function countMessages(bool $notes): int
    {
        $stmt = $this->pdo()->prepare('SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND is_note = ?');
        $stmt->execute([flow_tenant_param(), $notes ? 1 : 0]);
        return (int) $stmt->fetchColumn();
    }


    public function deleteMessage(string $id): void
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return;
        }
        $this->trySql(function () use ($id): void {
            $this->pdo()->prepare('DELETE FROM inkorg_messages WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
            $this->bumpWriteRev();
        });
    }


    /** @param array<string,mixed> $row */
    public function upsertMessage(string $id, array $row): void
    {
        $id = mb_substr(trim($id), 0, 191);
        $idx = flow_inkorg_message_index_fields($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || $id === '') {
            throw new RuntimeException('Inkorgen kan inte sparas.');
        }
        $updatedAt = date('Y-m-d H:i:s');
        $this->noteStampBefore();
        $this->trySql(function () use ($id, $idx, $json, $updatedAt): void {
            $insert = 'INSERT INTO inkorg_messages (tenant_id, id, thread_id, received_at, from_addr, is_note, updated_at, row_json)
                    VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?)';
            if ($this->isMysql()) {
                $sql = $insert . ' ON DUPLICATE KEY UPDATE thread_id = VALUES(thread_id), received_at = VALUES(received_at),
                    from_addr = VALUES(from_addr), is_note = VALUES(is_note), updated_at = VALUES(updated_at), row_json = VALUES(row_json)';
            } else {
                $sql = $insert . ' ON CONFLICT(id) DO UPDATE SET thread_id = excluded.thread_id, received_at = excluded.received_at,
                    from_addr = excluded.from_addr, is_note = excluded.is_note, updated_at = excluded.updated_at, row_json = excluded.row_json';
            }
            // Fas 4: meddelande-id är globalt till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
            flow_tenant_upsert($this->pdo(), 'inkorg_messages', ['id' => $id], $insert, $sql, [$id, $idx['thread_id'], $idx['received_at'], $idx['from_addr'], $idx['is_note'], $updatedAt, $json]);
            $this->bumpWriteRev();
            $this->touchListThread((string) $idx['thread_id']);
        });
    }


    /**
     * En sida tråd-id (stigande id) som inte är markerade som stängda. Läser inga rader, bara id.
     * $after: börja efter detta id. $upTo: sista id som får ingå (varvet runt vid rotation).
     *
     * @return list<string>
     */
    public function openThreadIdsPage(string $after, int $n, string $upTo = ''): array
    {
        $key = "COALESCE(NULLIF(m.thread_id, ''), m.id)";
        $sql = 'SELECT DISTINCT ' . $key . ' AS tid FROM inkorg_messages m WHERE m.tenant_id = ? AND ' . $key . ' > ?';
        $args = [flow_tenant_param(), $after];
        if ($upTo !== '') {
            $sql .= ' AND ' . $key . ' <= ?';
            $args[] = $upTo;
        }
        $args[] = flow_tenant_param();
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM inkorg_threads t WHERE t.tenant_id = ? AND t.id = ' . $key . " AND t.status <> 'open')"
            . ' ORDER BY tid LIMIT ' . max(1, $n);
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }


    /** @return list<array<string,mixed>> */
    public function findMessagesByThread(string $threadId): array
    {
        $threadId = trim($threadId);
        if ($threadId === '') {
            return [];
        }
        $stmt = $this->pdo()->prepare('SELECT row_json FROM inkorg_messages WHERE tenant_id = ? AND thread_id = ? ORDER BY received_at ASC');
        $stmt->execute([flow_tenant_param(), $threadId]);
        $out = [];
        foreach ($stmt->fetchAll() as $dbRow) {
            if (is_array($dbRow)) {
                $decoded = $this->decodeRow($dbRow);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            }
        }
        return $out;
    }


    /**
     * Utgående mejl i kundens egna ärenden. Inte hela meddelandetabellen.
     *
     * @return list<array<string,mixed>>
     */
    public function findQuoteCandidates(string $email, string $since): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return [];
        }
        $since = trim($since);
        $cap = mb_substr($email, 0, 191);
        $ids = $this->ensureListContact() ? $this->contactIdsForEmail($cap) : [];
        $tenant = flow_tenant_param();
        $args = [$tenant, $tenant, $cap];
        $where = $this->listEmailExpr('l') . ' = ?';
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $where = '(' . $where . ' OR l.contact_id IN (' . $marks . '))';
            $args = array_merge($args, $ids);
        }
        $args[] = $since;
        $stmt = $this->pdo()->prepare(
            'SELECT m.row_json FROM inkorg_messages m
             INNER JOIN inkorg_list l ON l.tenant_id = ? AND l.id = m.thread_id
             WHERE m.tenant_id = ? AND ' . $where . ' AND m.is_note = 0
               AND (m.received_at IS NULL OR m.received_at = \'\' OR m.received_at >= ?)'
        );
        $stmt->execute($args);
        $out = [];
        foreach ($stmt->fetchAll() as $dbRow) {
            if (is_array($dbRow)) {
                $decoded = $this->decodeRow($dbRow);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            }
        }

        return $out;
    }


    /**
     * Utgående träffar för flera kunder i en fråga. Bara to, source och from, inte hela brevet.
     *
     * @param list<string> $emails
     * @return list<array{email:string,received_at:string,from_addr:string,msg_to:string,msg_source:string,msg_kind:string}>
     */
    public function quoteSentTouches(array $emails, string $since): array
    {
        $clean = [];
        foreach ($emails as $email) {
            $email = mb_substr(mb_strtolower(trim((string) $email)), 0, 191);
            if ($email !== '' && str_contains($email, '@')) {
                $clean[$email] = $email;
            }
        }
        $clean = array_values($clean);
        if ($clean === []) {
            return [];
        }
        $GLOBALS['_FLOW_QUOTE_INBOX_SQL'] = (int) ($GLOBALS['_FLOW_QUOTE_INBOX_SQL'] ?? 0) + 1;
        $marks = implode(',', array_fill(0, count($clean), '?'));
        $ids = [];
        $idEmail = [];
        $haveContact = $this->ensureListContact();
        if ($haveContact) {
            foreach ($clean as $email) {
                foreach ($this->contactIdsForEmail($email) as $id) {
                    $ids[$id] = $id;
                    $idEmail[$id] = $email;
                }
            }
        }
        $idMarks = $ids === [] ? '' : implode(',', array_fill(0, count($ids), '?'));
        if ($this->isMysql()) {
            $to = "JSON_UNQUOTE(JSON_EXTRACT(m.row_json, '$.to'))";
            $src = "JSON_UNQUOTE(JSON_EXTRACT(m.row_json, '$.source'))";
            $kind = "JSON_UNQUOTE(JSON_EXTRACT(m.row_json, '$.kind'))";
        } else {
            $to = "json_extract(m.row_json, '$.to')";
            $src = "json_extract(m.row_json, '$.source')";
            $kind = "json_extract(m.row_json, '$.kind')";
        }
        $sql = 'SELECT ' . $this->listEmailExpr('l') . ' AS email, ' . ($haveContact ? 'l.contact_id AS contact_id, ' : '') . 'm.received_at AS received_at, m.from_addr AS from_addr, '
            . $to . ' AS msg_to, ' . $src . ' AS msg_source, ' . $kind . ' AS msg_kind
            FROM inkorg_messages m
            INNER JOIN inkorg_list l ON l.tenant_id = ? AND l.id = m.thread_id
            WHERE m.tenant_id = ? AND (' . $this->listEmailExpr('l') . ' IN (' . $marks . ')';
        if ($idMarks !== '') {
            $sql .= ' OR l.contact_id IN (' . $idMarks . ')';
        }
        $sql .= ') AND m.is_note = 0
              AND (m.received_at IS NULL OR m.received_at = \'\' OR m.received_at >= ?)';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param(), flow_tenant_param()], $clean, array_values($ids), [trim($since)]));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
            if ($email === '') {
                $email = (string) ($idEmail[trim((string) ($row['contact_id'] ?? ''))] ?? '');
            }
            $out[] = [
                'email' => $email,
                'received_at' => (string) ($row['received_at'] ?? ''),
                'from_addr' => mb_strtolower(trim((string) ($row['from_addr'] ?? ''))),
                'msg_to' => (string) ($row['msg_to'] ?? ''),
                'msg_source' => (string) ($row['msg_source'] ?? ''),
                'msg_kind' => (string) ($row['msg_kind'] ?? ''),
            ];
        }

        return $out;
    }


    /** @return list<array<string,mixed>> */
    public function findMessagesByFrom(string $from): array
    {
        $from = mb_strtolower(trim($from), 'UTF-8');
        if ($from === '') {
            return [];
        }
        $stmt = $this->pdo()->prepare('SELECT row_json FROM inkorg_messages WHERE tenant_id = ? AND from_addr = ? LIMIT 50');
        $stmt->execute([flow_tenant_param(), mb_substr($from, 0, 191)]);
        $out = [];
        foreach ($stmt->fetchAll() as $dbRow) {
            if (is_array($dbRow)) {
                $decoded = $this->decodeRow($dbRow);
                if (is_array($decoded)) {
                    $out[] = $decoded;
                }
            }
        }
        return $out;
    }


    /**
     * Mejl för de trådar sidan visar. Inte hela meddelandetabellen.
     *
     * @param list<string> $threadIds
     * @return array<string, list<array<string,mixed>>>
     */
    public function messagesForThreads(array $threadIds): array
    {
        $want = [];
        foreach ($threadIds as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id !== '') {
                $want[$id] = true;
            }
        }
        $out = [];
        foreach (array_chunk(array_keys($want), 200) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo()->prepare(
                'SELECT thread_id, row_json FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . $marks . ') ORDER BY received_at ASC'
            );
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $decoded = $this->decodeRow($row);
                $tid = (string) ($row['thread_id'] ?? '');
                if ($tid === '' || !is_array($decoded)) {
                    continue;
                }
                $out[$tid][] = $decoded;
            }
        }

        return $out;
    }

    /** @param list<string> $emails @return list<string> */
    public function threadIdsByFromAddr(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($emails), '?'));
        $ids = [];
        $this->collectThreadIds(
            $ids,
            'SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND from_addr IN (' . $marks . ')' . flow_sql_limit_clause(200),
            array_merge([flow_tenant_param()], $emails)
        );

        return array_keys($ids);
    }

    /** @return list<string> */
    public function threadIdsByMobileNeedle(string $needle): array
    {
        $safe = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle);
        $plain = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(row_json, '-', ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '')";
        $sql = 'SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND ' . $plain . " LIKE ? ESCAPE '!'" . flow_sql_limit_clause(200);
        $ids = [];
        $this->collectThreadIds($ids, $sql, [flow_tenant_param(), '%' . $safe . '%']);

        return array_keys($ids);
    }

    /** Nyaste mottagningstiden för en källa. En rad, inte alla mejl. */
    public function maxReceivedUnixForSource(string $source): int
    {
        $sql = 'SELECT MAX(received_at) FROM inkorg_messages WHERE tenant_id = ? AND ' . $this->jsonPath('row_json', '$.source') . ' = ?';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute([flow_tenant_param(), $source]);
        $raw = $stmt->fetchColumn();
        $this->noteDirectRows($raw === false || $raw === null || $raw === '' ? 0 : 1);
        if (!is_string($raw) || trim($raw) === '') {
            return 0;
        }
        $ts = strtotime($raw);

        return $ts === false ? 0 : $ts;
    }
}

/**
 * Meddelanden och interna anteckningar. Enda stället som kör SQL mot inkorg_messages
 * utanför traiten ovan.
 */
final class MessageRepository
{
    /** Fingerprintens mejlfråga (messagesRevision); proben explainCatchup kör samma sträng. */
    public const SQL_REVISION = 'SELECT COUNT(*), COALESCE(MAX(received_at), ""), COALESCE(MAX(updated_at), "") FROM inkorg_messages WHERE tenant_id = ?';
    public const SQL_COUNT_UPDATED_AFTER = 'SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND updated_at > ?';

    public static function sqlThreadIdsUpdatedSince(int $cap): string
    {
        return "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND updated_at >= ? AND thread_id <> '' ORDER BY thread_id LIMIT " . max(1, $cap);
    }

    public static function sqlThreadIdsPage(int $n): string
    {
        return "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND thread_id <> '' AND thread_id > ? ORDER BY thread_id LIMIT " . max(1, $n);
    }

    /** Höjs när minnesfilens innehåll eller sökningens betydelse ändras: äldre filer ignoreras då. */
    private const MENTION_MEMORY_VERSION_ID = '2';

    public function __construct(private PDO $pdo)
    {
    }

    private function mysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** labels.type som SQL-uttryck: kolumnen labels_type när flaggan är redo, annars JSON-predikatet som förut. */
    private function labelTypeSql(bool $json = false): string
    {
        if (!$json && function_exists('flow_inkorg_label_col_ready') && flow_inkorg_label_col_ready($this->pdo)) {
            return 'labels_type';
        }

        return 'COALESCE(' . ($this->mysql()
            ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.labels.type'))"
            : "json_extract(row_json, '$.labels.type')") . ", '')";
    }

    /**
     * Mätning (hook inbox.aggregate_explain): flaggan och EXPLAIN för nyLead-frågan på kolumnen respektive JSON-vägen.
     * Bara tekniska fält och tal.
     *
     * @return array<string, mixed>
     */
    public function explainNyLead(): array
    {
        $sql = static fn (string $expr): string => 'SELECT thread_id, id FROM inkorg_messages WHERE tenant_id = ? AND is_note = 0 AND '
            . $expr . " = 'Ny lead' ORDER BY updated_at DESC LIMIT 200";
        $out = ['labelkolumn' => function_exists('flow_inkorg_label_col_ready') && flow_inkorg_label_col_ready($this->pdo) ? 1 : 0];
        $out['json'] = flow_sql_explain_timed($this->pdo, $sql($this->labelTypeSql(true)), [flow_tenant_param()]);
        if ($out['labelkolumn'] === 1) {
            $out['kolumn'] = flow_sql_explain_timed($this->pdo, $sql('labels_type'), [flow_tenant_param()]);
        }

        return $out;
    }

    /** Tak på körtiden för proben: MySQL i ms, MariaDB i sekunder. Den som inte finns ger fel och hoppas över. */
    private function capStatementTime(): void
    {
        if (!$this->mysql()) {
            return;
        }
        foreach (['SET SESSION MAX_EXECUTION_TIME = 8000', 'SET SESSION max_statement_time = 8'] as $set) {
            try {
                $this->pdo->exec($set);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Mätprobe för mentioningOfferThreads (bara SELECT, bara tal, aldrig id/adresser/text). Sökadressen matchar inget.
     *
     * @return array<string, mixed>
     */
    public function explainMentionScan(): array
    {
        $this->capStatementTime();
        try {
            if (!function_exists('flow_sql_explain_timed')) {
                require_once dirname(__DIR__, 2) . '/inkorg/aggregate_explain.php';
            }
            if (!function_exists('flow_sql_explain_timed')) {
                return ['error' => true];
            }
            $tenant = flow_tenant_param();
            $out = ['msgs_tenant' => -1, 'msgs_null_updated' => -1];
            try {
                $q = $this->pdo->prepare('SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ?');
                $q->execute([$tenant]);
                $out['msgs_tenant'] = (int) $q->fetchColumn();
            } catch (Throwable) {
            }
            try {
                $q = $this->pdo->prepare('SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND updated_at IS NULL');
                $q->execute([$tenant]);
                $out['msgs_null_updated'] = (int) $q->fetchColumn();
            } catch (Throwable) {
            }
            $t0 = microtime(true);
            $a = $this->pdo->prepare('SELECT id FROM inkorg_threads WHERE tenant_id = ? AND offer_mark = 1');
            $a->execute([$tenant]);
            $ids = array_map('strval', $a->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $c = $this->pdo->prepare("SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND offer_out = 1 AND thread_id <> ''");
            $c->execute([$tenant]);
            $cIds = array_map('strval', $c->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $out['s_ms'] = (int) round((microtime(true) - $t0) * 1000);
            $out['s_threads_a'] = count($ids);
            $out['s_threads_c'] = count($cIds);
            $out['chunks'] = (int) ceil(($out['s_threads_a'] + $out['s_threads_c']) / 400);
            $chunk = array_slice(array_values(array_unique(array_merge($ids, $cIds))), 0, 400);
            if ($chunk === []) {
                $out['scan'] = ['skipped' => true, 'error' => false];

                return $out;
            }
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $out['s_msgs_a_c'] = -1;
            $out['avg_json_bytes'] = -1;
            $args = array_merge([$tenant], $chunk);
            try {
                $sqlCount = 'SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . $in . ')';
                $q = $this->pdo->prepare($sqlCount);
                $q->execute($args);
                $out['s_msgs_a_c'] = (int) $q->fetchColumn();
            } catch (Throwable) {
            }
            try {
                $sqlAvg = 'SELECT AVG(LENGTH(row_json)) FROM (SELECT row_json FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . $in . ') LIMIT 200) t';
                $q = $this->pdo->prepare($sqlAvg);
                $q->execute($args);
                $out['avg_json_bytes'] = (int) round((float) $q->fetchColumn());
            } catch (Throwable) {
            }
            $sql = 'SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . implode(',', array_fill(0, count($chunk), '?'))
                . ") AND row_json LIKE ? ESCAPE '!'";
            $out['scan'] = flow_sql_explain_timed($this->pdo, $sql, array_merge([$tenant], $chunk, ['%zz-probe-ingen-traff@invalid.example%']));

            return $out;
        } catch (Throwable) {
            return ['error' => true];
        }
    }

    /**
     * Mätprobe för catch-up-frågorna (sql_lista.php, CLA-127): samma SQL som produktionen (konstanterna ovan och i
     * ThreadRepository), EXPLAIN och tid. Bara SELECT, bara tal, bool och tekniska ord, aldrig id/adresser/text.
     *
     * @return array<string, mixed>
     */
    public function explainCatchup(): array
    {
        $this->capStatementTime();
        try {
            if (!function_exists('flow_sql_explain_timed')) {
                require_once dirname(__DIR__, 2) . '/inkorg/aggregate_explain.php';
            }
            if (!function_exists('flow_sql_explain_timed')) {
                return ['error' => true];
            }
            if (!class_exists('ThreadRepository', false)) {
                require_once __DIR__ . '/ThreadRepository.php';
            }
            $tenant = flow_tenant_param();
            $driver = $this->mysql() ? 'mysql' : 'sqlite';
            $cap = (defined('FLOW_INKORG_CATCHUP_MAX_CHANGED') ? (int) FLOW_INKORG_CATCHUP_MAX_CHANGED : 200) + 1;
            $margin = defined('FLOW_INKORG_CATCHUP_MARGIN') ? (int) FLOW_INKORG_CATCHUP_MARGIN : 600;
            $max = ['', ''];
            foreach ([self::SQL_REVISION, ThreadRepository::SQL_REVISION] as $i => $sql) {
                try {
                    $q = $this->pdo->prepare($sql);
                    $q->execute([$tenant]);
                    $row = $q->fetch(PDO::FETCH_NUM);
                    $max[$i] = is_array($row) ? (string) end($row) : '';
                } catch (Throwable) {
                }
            }
            $from = static fn(string $m): string => date('Y-m-d H:i:s', $m === '' ? 0 : max(0, (int) strtotime($m) - $margin));
            $after = static fn(string $m): string => $m === '' ? '1970-01-01 00:00:00' : $m;
            $out = [
                'msgs_since' => flow_sql_explain_timed($this->pdo, self::sqlThreadIdsUpdatedSince($cap), [$tenant, $from($max[0])]),
                'threads_since' => flow_sql_explain_timed($this->pdo, ThreadRepository::sqlIdsUpdatedSince($cap), [$tenant, $from($max[1])]),
                'msgs_after' => flow_sql_explain_timed($this->pdo, self::SQL_COUNT_UPDATED_AFTER, [$tenant, $after($max[0])]),
                'threads_after' => flow_sql_explain_timed($this->pdo, ThreadRepository::SQL_COUNT_UPDATED_AFTER, [$tenant, $after($max[1])]),
                'page' => flow_sql_explain_timed($this->pdo, self::sqlThreadIdsPage(200), [$tenant, '']),
                'fp_msgs' => flow_sql_explain_timed($this->pdo, self::SQL_REVISION, [$tenant]),
                'fp_threads' => flow_sql_explain_timed($this->pdo, ThreadRepository::SQL_REVISION, [$tenant]),
            ];
            $flag = 'saknas';
            $out['idx_messages_updated'] = false;
            $out['idx_threads_updated'] = false;
            $out['list_rows'] = -1;
            $out['rebuilds_1h'] = -1;
            try {
                $raw = flow_settings_value($this->pdo, $driver, 'inkorg_revision_indexes_v1');
                $raw = is_string($raw) ? $raw : '';
                $flag = $raw === '' ? 'saknas' : ($raw === 'ok' ? 'ok' : (str_starts_with($raw, 'fail:') ? 'fail:' . substr(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '_', substr($raw, 5)), '_'), 0, 60) : 'annat'));
                $out['idx_messages_updated'] = in_array('inkorg_messages_tenant_updated', flow_existing_index_names($this->pdo, 'inkorg_messages', $driver), true);
                $out['idx_threads_updated'] = in_array('inkorg_threads_tenant_updated', flow_existing_index_names($this->pdo, 'inkorg_threads', $driver), true);
            } catch (Throwable) {
            }
            $out['idx_revision_flag'] = $flag;
            try {
                $out['list_rows'] = flow_inbox_list_count($this->pdo);
            } catch (Throwable) {
            }
            try {
                $cut = time() - 3600;
                $raw = (string) (flow_settings_value($this->pdo, $driver, 'inkorg_list_rebuilds') ?? '');
                $out['rebuilds_1h'] = count(array_filter(explode(',', $raw), static fn(string $t): bool => $t !== '' && (int) $t >= $cut));
            } catch (Throwable) {
            }

            return $out;
        } catch (Throwable) {
            return ['error' => true];
        }
    }

    /** @param list<string> $args @return list<array<string, mixed>> */
    private function all(string $sql, array $args = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<string> */
    public function idsLikeClassifyError(int $limit): array
    {
        $limit = max(1, $limit);
        $pdo = $this->pdo;
        $driver = $this->mysql() ? 'mysql' : 'sqlite';
        if (function_exists('flow_inkorg_classify_err_ready') && flow_inkorg_classify_err_ready($pdo, $driver)) {
            $sql = 'SELECT id FROM inkorg_messages WHERE tenant_id = ? AND classify_err = 1 ORDER BY updated_at DESC LIMIT ' . $limit;
            $stmt = $pdo->prepare($sql);
            $stmt->execute([flow_tenant_param()]);
        } else {
            $sql = 'SELECT id FROM inkorg_messages WHERE tenant_id = ? AND row_json LIKE ?'
                . ' AND row_json NOT LIKE ? AND row_json NOT LIKE ? ORDER BY updated_at DESC LIMIT ' . $limit;
            $stmt = $pdo->prepare($sql);
            $stmt->execute([flow_tenant_param(), '%"classify_error":%', '%"classify_error":""%', '%"classify_error":null%']);
        }
        $fetched = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return is_array($fetched) ? array_map('strval', $fetched) : [];
    }

    /**
     * Tråd-id för de senaste meddelandena av typen Ny lead, nyast först. Avgränsad läsning (LIMIT).
     * Ingen skrivning, ingen PHP-helscanning. Filtret går mot den genererade kolumnen labels_type när flaggan
     * inkorg_label_col_v1 är redo, annars mot labels.type (JSON) och index (tenant_id, updated_at).
     *
     * @return list<string>
     */
    public function nyLeadThreadIds(int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $rows = $this->all(
            'SELECT thread_id, id FROM inkorg_messages WHERE tenant_id = ? AND is_note = 0 AND ' . $this->labelTypeSql()
            . " = 'Ny lead' ORDER BY updated_at DESC LIMIT " . $limit,
            [flow_tenant_param()]
        );
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $tid = trim((string) ($row['thread_id'] ?? ''));
            if ($tid === '') {
                $tid = trim((string) ($row['id'] ?? ''));
            }
            if ($tid === '' || isset($seen[$tid])) {
                continue;
            }
            $seen[$tid] = true;
            $out[] = $tid;
        }

        return $out;
    }

    /**
     * De senaste meddelandena utan typ eller med typen Oklassad, nyast först. Avgränsad läsning
     * (LIMIT) för statushooken. Ingen skrivning.
     *
     * @return list<array<string, mixed>>
     */
    public function unclassifiedRows(int $limit): array
    {
        $limit = max(1, min(400, $limit));
        $rows = $this->all(
            'SELECT id, thread_id, row_json FROM inkorg_messages WHERE tenant_id = ? AND is_note = 0 AND ' . $this->labelTypeSql()
            . " IN ('', 'null', 'Oklassad') ORDER BY received_at DESC LIMIT " . $limit,
            [flow_tenant_param()]
        );
        $out = [];
        foreach ($rows as $row) {
            $msg = json_decode((string) ($row['row_json'] ?? ''), true);
            if (!is_array($msg)) {
                continue;
            }
            $msg['id'] = (string) ($row['id'] ?? ($msg['id'] ?? ''));
            if (trim((string) ($msg['thread_id'] ?? '')) === '') {
                $msg['thread_id'] = (string) ($row['thread_id'] ?? '');
            }
            $out[] = $msg;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function learnLabelRows(): array
    {
        $mysql = $this->mysql();
        $pick = static function (string $path) use ($mysql): string {
            return $mysql
                ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '" . $path . "'))"
                : "json_extract(row_json, '" . $path . "')";
        };
        $sql = 'SELECT id, thread_id, received_at, is_note, '
            . $pick('$.labels.type') . ' AS typ, '
            . $pick('$.labels.source') . ' AS src, '
            . $pick('$.labels.confidence') . ' AS conf, '
            . $pick('$.labels.needs_review') . ' AS review, '
            . $pick('$.source') . ' AS mailbox_source, '
            . $pick('$.graph_mailbox') . ' AS mailbox '
            . 'FROM inkorg_messages WHERE tenant_id = ?';
        try {
            $stmt = flow_tenant_query($this->pdo, $sql);
        } catch (Throwable) {
            return [];
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function linkBackfillRows(): array
    {
        $mysql = $this->mysql();
        $piece = static function (string $path) use ($mysql): string {
            if (function_exists('flow_contacts_sole_audit_json_text')) {
                return flow_contacts_sole_audit_json_text($mysql, 'row_json', $path);
            }

            return $mysql
                ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '" . $path . "'))"
                : "json_extract(row_json, '" . $path . "')";
        };
        $sql = 'SELECT thread_id, '
            . $piece('$.source') . ' AS source, '
            . $piece('$.graph_mailbox') . ' AS graph_mailbox, '
            . $piece('$.to') . ' AS msg_to, '
            . $piece('$.company') . ' AS company, '
            . $piece('$.brand') . ' AS brand, '
            . $piece('$.hs_mailbox_id') . ' AS hs_mailbox_id '
            . 'FROM inkorg_messages WHERE tenant_id = ?';
        $rows = flow_tenant_query($this->pdo, $sql)->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function quoteAndNoteRows(): array
    {
        if (function_exists('flow_request_is_reminders_page') && flow_request_is_reminders_page()) {
            $GLOBALS['_FLOW_REMINDER_SKIPPED_INBOX_SCAN'] = (int) ($GLOBALS['_FLOW_REMINDER_SKIPPED_INBOX_SCAN'] ?? 0) + 1;

            return [];
        }
        $GLOBALS['_FLOW_QUOTE_NOTE_SCAN'] = (int) ($GLOBALS['_FLOW_QUOTE_NOTE_SCAN'] ?? 0) + 1;
        $sql = "SELECT thread_id, row_json FROM inkorg_messages WHERE tenant_id = ? AND (is_note = 1 OR row_json LIKE '%[Bilaga:%' OR row_json LIKE '%Offert (%skickad%' OR row_json LIKE '%Offert skickades inte%' OR row_json LIKE '%utskicket misslyckades%' OR row_json LIKE '%Kort svar:%')";
        $rows = flow_tenant_query($this->pdo, $sql)->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string, mixed>> */
    public function rowsMentioningReminder(int $id, bool $withReceived): array
    {
        $sql = 'SELECT row_json' . ($withReceived ? ', received_at AS at_col' : '') . ' FROM inkorg_messages WHERE tenant_id = ? AND (row_json LIKE ? OR row_json LIKE ?) LIMIT 20';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), '%"reminder_id":' . $id . '%', '%"reminder_id": ' . $id . '%']);
        $fetched = $stmt->fetchAll();

        return is_array($fetched) ? $fetched : [];
    }

    /**
     * Mejl (inte anteckningar) i trådarna sedan ett datum, utan att öppna hela trådar: tråd-id => avkodade mejl.
     * Används av påminnelserna för att se om kunden svarat. Högst 500 trådar, ett svep.
     *
     * @param list<string> $threadIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function messagesSince(array $threadIds, string $sinceDay): array
    {
        $threadIds = array_slice(array_values(array_unique(array_filter($threadIds, static fn ($v): bool => is_string($v) && $v !== ''))), 0, 500);
        if ($threadIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT thread_id, row_json FROM inkorg_messages WHERE tenant_id = ? AND is_note = 0 AND received_at >= ? AND thread_id IN (' . implode(',', array_fill(0, count($threadIds), '?')) . ')');
        $stmt->execute(array_merge([flow_tenant_param(), $sinceDay], $threadIds));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = json_decode((string) $r['row_json'], true);
            if (is_array($m)) {
                $out[(string) $r['thread_id']][] = $m;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function forThreadOrdered(string $threadId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, from_addr, is_note, received_at, row_json FROM inkorg_messages WHERE tenant_id = ? AND thread_id = ? ORDER BY received_at ASC, id ASC'
        );
        $stmt->execute([flow_tenant_param(), $threadId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<string> */
    public function fromAddrsSince(string $since): array
    {
        $stmt = $this->pdo->prepare('SELECT from_addr FROM inkorg_messages WHERE tenant_id = ? AND received_at >= ? AND from_addr <> \'\'');
        $stmt->execute([flow_tenant_param(), $since]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $out[] = (string) $email;
        }

        return $out;
    }

    /**
     * Trådar där något mejl nämner texten (kundens e-postadress), högst $limit + 1 så anroparen ser om taket nåddes.
     * LIKE över row_json: full genomläsning i databasen, men utan att mejlen flyttas till PHP.
     *
     * @return list<string>
     */
    public function threadIdsMentioning(string $needle, int $limit): array
    {
        $needle = trim($needle);
        if ($needle === '') {
            return [];
        }
        // Samma adress flera gånger i en körning (varje köad offert, två kontroller per rad) söks en gång. Minnet gäller
        // bara så länge mejlbeståndets fingerprint är oförändrat (ny, ändrad eller borttagen mejlrad eller ny rad i sent-loggen, även från en annan process,
        // flyttar det) och högst 30 s. Det läses färskt vid varje anrop. Kan det inte läsas: inget minne.
        $rev = $this->freshWriteRev();
        $key = spl_object_id($this->pdo) . '|' . flow_tenant_param() . '|' . max(1, $limit) . '|' . $needle;
        $memo = $GLOBALS['_FLOW_MENTION_MEMO'][$key] ?? null;
        if ($rev !== '' && is_array($memo) && $memo['rev'] === $rev && $memo['at'] >= time() - 30) {
            return $memo['ids'];
        }
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle) . '%';
        $ids = $this->mentioningOfferThreads($like, max(1, $limit), $needle);
        if ($ids === null) {
            $stmt = $this->pdo->prepare(
                "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND row_json LIKE ? ESCAPE '!'" . flow_sql_limit_clause(max(1, $limit) + 1)
            );
            $GLOBALS['_FLOW_MENTION_SQL'] = (int) ($GLOBALS['_FLOW_MENTION_SQL'] ?? 0) + 1;
            $stmt->execute([flow_tenant_param(), $like]);
            $ids = array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (string $id): bool => $id !== ''));
        }
        if ($rev !== '') {
            if (count($GLOBALS['_FLOW_MENTION_MEMO'] ?? []) >= 200) {
                $GLOBALS['_FLOW_MENTION_MEMO'] = [];
            }
            $GLOBALS['_FLOW_MENTION_MEMO'][$key] = ['rev' => $rev, 'at' => time(), 'ids' => $ids];
        }

        return $ids;
    }

    /**
     * Alla trådar där något mejl nämner texten (en SQL-fråga, inget offerturval). För syskonstängning vid intag (#1327):
     * ett syskon är ofta ett vanligt formulär utan offert, som threadIdsMentioning (offertkandidater) inte ser.
     * Över $limit träffar returneras $limit+1 id, så anroparen ser taket och tar hela listan.
     *
     * @return list<string>
     */
    public function threadIdsMentioningAny(string $needle, int $limit): array
    {
        $needle = trim($needle);
        if ($needle === '') {
            return [];
        }
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle) . '%';
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND row_json LIKE ? ESCAPE '!'" . flow_sql_limit_clause(max(1, $limit) + 1)
        );
        $stmt->execute([flow_tenant_param(), $like]);

        return array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (string $id): bool => $id !== ''));
    }

    /**
     * Trådar där «offert skickad» kan stå i själva ärendet (flow_inkorg_quote_sent_in_thread), utan att bygga trådlistan.
     * Övermängd: offer_mark (quote_sent, eller drafts med sent), anteckningsutkast som både nämner Offert och skickad
     * (drafts utan sent-nyckel täcks inte av offer_mark), samt offer_out (utgående offertmejl). Mail_queue och sent-loggen läggs på av anroparen.
     * Null när kolumnerna inte är klara, när ett offertmejl saknar thread_id, vid fel eller när $limit överskrids: då hela listan.
     *
     * @return list<string>|null
     */
    public function quotedThreadCandidates(int $limit): ?array
    {
        try {
            if (!function_exists('flow_inkorg_offer_cols_ready') || !flow_inkorg_offer_cols_ready($this->pdo)) {
                return null;
            }
            $tenant = flow_tenant_param();
            $lone = $this->pdo->prepare("SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND offer_out = 1 AND thread_id = ''");
            $lone->execute([$tenant]);
            if ((int) $lone->fetchColumn() > 0) {
                return null;
            }
            $set = [];
            $a = $this->pdo->prepare("SELECT id FROM inkorg_threads WHERE tenant_id = ? AND (offer_mark = 1 OR (row_json LIKE '%Offert%' AND row_json LIKE '%skickad%'))");
            $a->execute([$tenant]);
            foreach ($a->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $set[(string) $id] = true;
            }
            $c = $this->pdo->prepare("SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND offer_out = 1 AND thread_id <> ''");
            $c->execute([$tenant]);
            foreach ($c->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $set[(string) $id] = true;
            }

            return count($set) > $limit ? null : array_map('strval', array_keys($set));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Kandidatmängden S: bara trådar där en offert kan ha gått ut (flow_quote_chain_thread_quoted är sann bara då):
     * (A) trådens quote_sent/drafts (offer_mark), (B) en offertrad i sent-loggen, (C) ett utgående offertmejl (offer_out).
     * S är en övermängd, så en tråd som nämner adressen men inte är i S aldrig kan ge fönsterträff. LIKE körs bara över S:s mejl
     * via index på thread_id. Null när kolumnerna inte är klara (flaggan inkorg_offer_cols_v1) eller något felar: då gamla frågan.
     *
     * @return list<string>|null
     */
    private function mentioningOfferThreads(string $like, int $limit, string $needle = ''): ?array
    {
        try {
            if (!function_exists('flow_inkorg_offer_cols_ready') || !flow_inkorg_offer_cols_ready($this->pdo)) {
                return null;
            }
            $tenant = flow_tenant_param();
            // Vattenmärket och NULL-antalet läses före sökningen: en skrivning under sökningen får updated_at >= W och tas med nästa gång.
            // Utan revisionsindexet (flaggan) ingen delta och inget filminne: dagens väg.
            $inc = $needle !== '' && $this->revisionIndexReady();
            $water = $inc ? $this->maxUpdatedAt() : '';
            $nulls = $inc ? $this->nullUpdatedCount() : -1;
            $inc = $inc && $nulls >= 0;
            $set = [];
            $a = $this->pdo->prepare('SELECT id FROM inkorg_threads WHERE tenant_id = ? AND offer_mark = 1');
            $a->execute([$tenant]);
            foreach ($a->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $set[(string) $id] = true;
            }
            $c = $this->pdo->prepare("SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND offer_out = 1 AND thread_id <> ''");
            $c->execute([$tenant]);
            foreach ($c->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $set[(string) $id] = true;
            }
            if (function_exists('flow_inbox_sent_load')) {
                foreach (flow_inbox_sent_load() as $row) {
                    $kind = is_array($row) ? mb_strtolower(trim((string) ($row['kind'] ?? ''))) : '';
                    $outcome = is_array($row) ? mb_strtolower(trim((string) ($row['outcome'] ?? ''))) : '';
                    if (in_array($kind, ['offert', 'offer', 'quote'], true) && ($outcome === '' || $outcome === 'sent')) {
                        $set[(string) ($row['thread_id'] ?? '')] = true;
                    }
                }
            }
            unset($set['']);
            $setIds = array_map('strval', array_keys($set));
            $mem = $inc && $water !== '' ? $this->mentionMemoryRead($needle, $limit) : null;
            // Antalet rader utan updated_at har ändrats (import, migrate_all): de syns inte i fönstret, så fullsökning.
            if ($mem !== null && $mem['nulls'] === $nulls) {
                $found = $this->mentionDelta($like, $set, $mem);
                if ($found !== null) {
                    $out = array_values(array_map('strval', array_keys($found)));
                    if (count($out) <= $limit) {
                        // saved lämnas orörd: gränsen räknas från senaste fullsökning, inte från senaste delta
                        $this->mentionMemoryWrite($needle, $limit, $water, $setIds, $out, $mem['saved'], $nulls, $mem);
                    }

                    return $out;
                }
            }
            $found = [];
            foreach (array_chunk($setIds, 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $find = "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (" . $marks . ") AND row_json LIKE ? ESCAPE '!'";
                $stmt = $this->pdo->prepare($find);
                $GLOBALS['_FLOW_MENTION_SQL'] = (int) ($GLOBALS['_FLOW_MENTION_SQL'] ?? 0) + 1;
                $stmt->execute(array_merge([$tenant], $chunk, [$like]));
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                    $found[(string) $id] = true;
                }
                if (count($found) > $limit) {
                    break; // anroparen ser taket och tar hela listan
                }
            }
            $out = array_values(array_map('strval', array_keys($found)));
            if ($inc && $water !== '' && count($out) <= $limit) {
                $this->mentionMemoryWrite($needle, $limit, $water, $setIds, $out, time(), $nulls, null); // en avbruten sökning (över taket) sparas aldrig
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Inkrementell sökning mot minnet: (tidigare träffar som fortfarande är i S) ∪ (mejl skrivna sedan vattenmärket, minus 10 min,
     * i trådar i S) ∪ (alla mejl i trådar som är nya i S). Fönstret börjar min(W, saved) − 2 h, så sommartid→vintertid och en commit
     * som kommer mer än 10 min efter date() ändå tas med. Rader utan updated_at (NULL, skrivna av import/data.migrate_all) syns inte
     * i fönstret: anroparen kräver därför att NULL-antalet är oförändrat sedan minnet skrevs, annars fullsökning. Null vid fel: då fullsökning.
     *
     * @param array<string, true> $set S nu
     * @param array{water: string, saved: int, nulls: int, s: array<string, true>, found: list<string>} $mem
     * @return array<string, true>|null
     */
    private function mentionDelta(string $like, array $set, array $mem): ?array
    {
        try {
            $w = strtotime($mem['water']);
            if ($w === false) {
                return null;
            }
            $cut = min($w, $mem['saved']) - 7200;
            $tenant = flow_tenant_param();
            $found = [];
            foreach ($mem['found'] as $id) {
                if (isset($set[$id])) {
                    $found[$id] = true;
                }
            }
            // Via indexet (tenant_id, updated_at): bara de senast skrivna mejlen, sedan snittet mot S i PHP.
            $sqlNew = "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND updated_at >= ? AND row_json LIKE ? ESCAPE '!'";
            $stmt = $this->pdo->prepare($sqlNew);
            $GLOBALS['_FLOW_MENTION_DELTA_SQL'] = (int) ($GLOBALS['_FLOW_MENTION_DELTA_SQL'] ?? 0) + 1;
            $stmt->execute([$tenant, date('Y-m-d H:i:s', $cut), $like]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                if (isset($set[(string) $id])) {
                    $found[(string) $id] = true;
                }
            }
            $fresh = array_keys(array_diff_key($set, $mem['s']));
            foreach (array_chunk(array_map('strval', $fresh), 400) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $sqlFresh = "SELECT DISTINCT thread_id FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (" . $marks . ") AND row_json LIKE ? ESCAPE '!'";
                $one = $this->pdo->prepare($sqlFresh);
                $GLOBALS['_FLOW_MENTION_DELTA_SQL'] = (int) ($GLOBALS['_FLOW_MENTION_DELTA_SQL'] ?? 0) + 1;
                $one->execute(array_merge([$tenant], $chunk, [$like]));
                foreach ($one->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                    $found[(string) $id] = true;
                }
            }

            return $found;
        } catch (Throwable) {
            return null;
        }
    }

    private function maxUpdatedAt(): string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT MAX(updated_at) FROM inkorg_messages WHERE tenant_id = ?');
            $stmt->execute([flow_tenant_param()]);

            return trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (Throwable) {
            return '';
        }
    }

    /** Antal mejl utan updated_at för kunden (samma index som fönstret). -1 vid fel. */
    private function nullUpdatedCount(): int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND updated_at IS NULL');
            $stmt->execute([flow_tenant_param()]);

            return (int) $stmt->fetchColumn();
        } catch (Throwable) {
            return -1;
        }
    }

    /** Indexet (tenant_id, updated_at, received_at) skapas av flow_inkorg_ensure_revision_indexes; flaggan är ok först när det finns. */
    private function revisionIndexReady(): bool
    {
        try {
            if (!function_exists('flow_settings_value') || !function_exists('flow_schema_flag_ok')) {
                return false;
            }
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';

            return flow_schema_flag_ok(flow_settings_value($this->pdo, $driver, 'inkorg_revision_indexes_v1'));
        } catch (Throwable) {
            return false;
        }
    }

    /** HMAC-nyckeln för minnesfilernas namn: egen fil (0600) under datakatalogen, skapas vid behov. Null om den inte går att läsa eller skapa. */
    private function mentionKey(): ?string
    {
        try {
            $path = flow_data_dir() . '/mention-hmac.key';
            $key = is_file($path) ? @file_get_contents($path) : false;
            if (is_string($key) && strlen($key) === 32) {
                return $key;
            }
            if (is_file($path)) {
                return null; // trasig eller halvskriven (en annan process skapar den): fullsökning
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return null;
            }
            $h = @fopen($path, 'x'); // atomiskt: bara en process skapar nyckeln
            if ($h === false) {
                return null;
            }
            @chmod($path, 0600);
            $key = random_bytes(32);
            $ok = fwrite($h, $key) === 32;
            fclose($h);
            if (!$ok) {
                @unlink($path);

                return null;
            }

            return $key;
        } catch (Throwable) {
            return null;
        }
    }

    /** Filen heter efter kund, tak och HMAC av adressen (nyckel i mention-hmac.key). Adressen står aldrig i klartext, och namnet går inte att knäcka med en ordlista. */
    private function mentionMemoryPath(string $needle, int $limit): ?string
    {
        $key = $this->mentionKey();
        if ($key === null) {
            return null;
        }
        $hash = hash_hmac('sha256', $needle, $key);

        return flow_data_dir() . '/cache/mention-' . flow_tenant_param() . '-' . $limit . '-' . $hash . '.txt';
    }

    /**
     * Minnet: rad 1 «mention2 version sparad vattenmärke nullantal», sedan «S:id» och «F:id» per rad (kandidatmängden och träffarna).
     * «sparad» är tiden för senaste fullsökning. Gammalt (6 h plus upp till 1 h jitter per adress), annan version, trasigt eller
     * oläsligt: null, och anroparen söker allt som förut.
     *
     * @return array{water: string, saved: int, nulls: int, s: array<string, true>, found: list<string>}|null
     */
    private function mentionMemoryRead(string $needle, int $limit): ?array
    {
        try {
            $path = $this->mentionMemoryPath($needle, $limit);
            $raw = $path !== null && is_file($path) ? @file_get_contents($path) : false;
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $lines = explode("\n", $raw);
            if (!str_ends_with($raw, "\nEND\n") || preg_match('/\Amention2 (\d+) (\d+) (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) (\d+)\z/', $lines[0], $m) !== 1 || $m[1] !== self::MENTION_MEMORY_VERSION_ID) {
                return null;
            }
            $ttl = 21600 + (hexdec(substr(hash_hmac('sha256', $needle, (string) $this->mentionKey()), 0, 4)) % 3600);
            $saved = (int) $m[2];
            if ($saved > time() + 60 || time() - $saved >= $ttl) {
                return null;
            }
            $s = [];
            $found = [];
            foreach (array_slice($lines, 1) as $line) {
                if ($line === 'END' || $line === '') {
                    continue;
                }
                if (str_starts_with($line, 'S:')) {
                    $s[substr($line, 2)] = true;
                } elseif (str_starts_with($line, 'F:')) {
                    $found[] = substr($line, 2);
                } else {
                    return null;
                }
            }

            return ['water' => $m[3], 'saved' => $saved, 'nulls' => (int) $m[4], 's' => $s, 'found' => $found];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $setIds
     * @param list<string> $found
     * @param array{water: string, saved: int, nulls: int, s: array<string, true>, found: list<string>}|null $prev minnet som lästes: oförändrat innehåll skrivs inte om
     */
    private function mentionMemoryWrite(string $needle, int $limit, string $water, array $setIds, array $found, int $saved, int $nulls, ?array $prev): void
    {
        try {
            if ($prev !== null && $prev['water'] === $water && $prev['nulls'] === $nulls && $prev['saved'] === $saved) {
                $a = array_map('strval', array_keys($prev['s']));
                $b = $setIds;
                $fa = $prev['found'];
                $fb = $found;
                sort($a);
                sort($b);
                sort($fa);
                sort($fb);
                if ($a === $b && $fa === $fb) {
                    return; // samma W, S, träffar och NULL-antal: ingen omskrivning
                }
            }
            $body = '';
            foreach ($setIds as $id) {
                if ($id === '' || preg_match('/[\r\n]/', $id) === 1) {
                    return; // ett id som inte går att skriva som rad: inget minne, fullsökning nästa gång
                }
                $body .= 'S:' . $id . "\n";
            }
            foreach ($found as $id) {
                if ($id === '' || preg_match('/[\r\n]/', $id) === 1) {
                    return;
                }
                $body .= 'F:' . $id . "\n";
            }
            $path = $this->mentionMemoryPath($needle, $limit);
            if ($path === null) {
                return;
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return;
            }
            $tmp = $dir . '/.mention-' . bin2hex(random_bytes(6));
            $text = 'mention2 ' . self::MENTION_MEMORY_VERSION_ID . ' ' . $saved . ' ' . $water . ' ' . $nulls . "\n" . $body . "END\n";
            if (@file_put_contents($tmp, $text, LOCK_EX) === false) {
                @unlink($tmp);

                return;
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) { // atomiskt: en samtidig läsare ser hela gamla eller hela nya filen
                @unlink($tmp);

                return;
            }
            if (random_int(1, 50) === 1) {
                foreach (glob($dir . '/mention-*.txt') ?: [] as $old) {
                    if (@filemtime($old) < time() - 86400) {
                        @unlink($old); // städar minnen som ingen läst på ett dygn (kan skapas igen)
                    }
                }
            }
        } catch (Throwable) {
            // inget minne: nästa anrop söker allt
        }
    }

    /**
     * Mejlbeståndets fingerprint rakt ur databasen (antal, senaste received_at och updated_at, plus skrivräknaren när den finns).
     * Ingen läsning av row_json, så den är billig mot LIKE-sökningen. Tom sträng om den inte kan läsas.
     * Egen färsk läsning, inte listFingerprint(): den använder cachade revisioner (_FLOW_IX_*_REV) och kan ge gammalt svar här.
     */
    private function freshWriteRev(): string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT COUNT(*), COALESCE(MAX(received_at), \'\'), COALESCE(MAX(updated_at), \'\') FROM inkorg_messages WHERE tenant_id = ?');
            $stmt->execute([flow_tenant_param()]);
            $row = $stmt->fetch(PDO::FETCH_NUM);
            if (!is_array($row)) {
                return '';
            }
            $col = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : '"key"';
            $settingSql = 'SELECT value FROM settings WHERE ' . $col . ' = ?'; // kolumnnamnet ur kod
            $w = $this->pdo->prepare($settingSql);
            $w->execute([flow_tenant_settings_key('inkorg_write_rev')]);

            // Sent-loggen är del (B) av S och ändrar inte inkorg_write_rev: antal och högsta id (primärnyckel, billigt) ingår.
            require_once dirname(__DIR__, 2) . '/inbox_sent/InboxSentRepository.php';
            $sentRow = InboxSentRepository::on($this->pdo)->countAndMaxId();
            if (!is_array($sentRow)) {
                return '';
            }

            return implode(':', $row) . ':r' . (string) ($w->fetchColumn() ?: '0') . ':s' . implode('.', $sentRow);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Antal mejl per tråd, anteckningar räknas inte. En fråga.
     *
     * @param list<string> $threadIds
     * @return array<string, int>
     */
    public function countForThreads(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT thread_id, COUNT(*) AS n FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . implode(',', array_fill(0, count($threadIds), '?')) . ')'
            . ' AND (is_note = 0 OR is_note IS NULL) GROUP BY thread_id'
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($threadIds)));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string) $row['thread_id']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Tidigaste kundmeddelandet per tråd. Anteckningar räknas inte.
     *
     * @param list<string> $threadIds
     * @return list<array<string, mixed>>
     */
    public function arrivedForThreads(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($threadIds), '?'));
        $sql = 'SELECT thread_id, MIN(received_at) AS arrived FROM inkorg_messages'
            . ' WHERE tenant_id = ? AND thread_id IN (' . $marks . ')'
            . ' AND (is_note = 0 OR is_note IS NULL)'
            . " AND received_at IS NOT NULL AND received_at <> ''"
            . ' GROUP BY thread_id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($threadIds)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Första riktiga mejlet per tråd: avsändare och ämne. En fråga per 200 trådar.
     *
     * @param list<string> $threadIds
     * @return array<string, array{from:string,from_name:string,subject:string}>
     */
    public function firstSenderForThreads(array $threadIds): array
    {
        $want = array_values(array_unique(array_filter(
            array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 191), $threadIds),
            static fn (string $t): bool => $t !== ''
        )));
        $out = [];
        foreach (array_chunk($want, 200) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->all(
                'SELECT thread_id, from_addr, row_json FROM inkorg_messages WHERE tenant_id = ? AND thread_id IN (' . $marks . ')'
                . ' AND (is_note = 0 OR is_note IS NULL) ORDER BY received_at ASC, id ASC',
                array_merge([flow_tenant_param()], $chunk)
            );
            foreach ($rows as $row) {
                $tid = (string) ($row['thread_id'] ?? '');
                if ($tid === '' || isset($out[$tid])) {
                    continue;
                }
                $json = json_decode((string) ($row['row_json'] ?? ''), true);
                $json = is_array($json) ? $json : [];
                $out[$tid] = [
                    'from' => trim((string) ($json['from'] ?? '')) !== '' ? trim((string) $json['from']) : trim((string) ($row['from_addr'] ?? '')),
                    'from_name' => trim((string) ($json['from_name'] ?? '')),
                    'subject' => trim((string) ($json['subject'] ?? '')),
                ];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function snapshotRows(): array
    {
        $rows = flow_tenant_query($this->pdo, 'SELECT id, thread_id, is_note, from_addr, row_json FROM inkorg_messages WHERE tenant_id = ? ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** Senaste updated_at bland meddelanden vars row_json.labels.source är $source (t.ex. 'llm'). Tom sträng om inget. Kastar vid SQL-fel. */
    public function maxUpdatedAtForLabelSource(int|string $tenant, string $source): string
    {
        // Två fasta satser, ingen strängbygge till prepare (SQL-regler avsnitt 8).
        $st = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? $this->pdo->prepare("SELECT MAX(updated_at) FROM inkorg_messages WHERE tenant_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.labels.source')) = ?")
            : $this->pdo->prepare("SELECT MAX(updated_at) FROM inkorg_messages WHERE tenant_id = ? AND json_extract(row_json, '\$.labels.source') = ?");
        $st->execute([$tenant, $source]);

        return (string) ($st->fetchColumn() ?: '');
    }

    /** Antal mejl för kunden vars row_json.labels.source är $source och som ändrats sedan $since (updated_at, Y-m-d H:i:s). Bara ett tal. Kastar vid SQL-fel. */
    public function countLabelSourceUpdatedSince(string $source, string $since): int
    {
        // Två fasta satser, ingen strängbygge till prepare (SQL-regler avsnitt 8).
        $st = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? $this->pdo->prepare("SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND updated_at >= ? AND JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.labels.source')) = ?")
            : $this->pdo->prepare("SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ? AND updated_at >= ? AND json_extract(row_json, '\$.labels.source') = ?");
        $st->execute([flow_tenant_param(), $since, $source]);

        return (int) $st->fetchColumn();
    }

    /**
     * Tråd-id med mejl ändrade sedan $from (updated_at >= $from), stigande, högst $cap. Tom thread_id hoppas över.
     *
     * @return list<string>
     */
    public function threadIdsUpdatedSince(string $from, int $cap): array
    {
        $stmt = $this->pdo->prepare(self::sqlThreadIdsUpdatedSince($cap));
        $stmt->execute([flow_tenant_param(), $from]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Antal mejlrader med updated_at strikt över $after. */
    public function countUpdatedAfter(string $after): int
    {
        $stmt = $this->pdo->prepare(self::SQL_COUNT_UPDATED_AFTER);
        $stmt->execute([flow_tenant_param(), $after]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Nästa del tråd-id (stigande, efter $after) bland trådar med mejl. Läser bara id.
     *
     * @return list<string>
     */
    public function threadIdsPage(string $after, int $n): array
    {
        $stmt = $this->pdo->prepare(self::sqlThreadIdsPage($n));
        $stmt->execute([flow_tenant_param(), $after]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** CRM-historiken: inkomna mejl (ej anteckningar) per avsändaradress. @param list<string> $addrs @return list<array<string, mixed>> */
    public function crmMessagesFrom(int $tenant, array $addrs): array
    {
        $in = implode(',', array_fill(0, count($addrs), '?'));
        $sql = 'SELECT from_addr, thread_id, row_json FROM inkorg_messages WHERE tenant_id = ? AND is_note = 0 AND from_addr IN (' . $in . ') LIMIT 1000';
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge([$tenant], $addrs));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{ok:bool,n:int,error:string} */
    public function countReport(): array
    {
        try {
            $n = (int) flow_tenant_query($this->pdo, 'SELECT COUNT(*) FROM inkorg_messages WHERE tenant_id = ?')->fetchColumn();

            return ['ok' => true, 'n' => $n, 'error' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'n' => 0, 'error' => 'Tabellen gick inte att läsa.'];
        }
    }
}

function flow_inbox_messages(PDO $pdo): MessageRepository
{
    return new MessageRepository($pdo);
}
