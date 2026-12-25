<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__, 2) . '/search/search_doc_hooks.php';
require_once dirname(__DIR__, 2) . '/kontakter/AktivitetSql.php';

/**
 * Inkorgens SQL för trådar och listan.
 * SQLite och MySQL. Anropas av FlowPdoInkorgStore och av domänen.
 */
trait InboxThreadSql
{


    public function threadsRevision(): string
    {
        $pdo = $this->pdo();
        $id = spl_object_id($pdo);
        if (!empty($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'])) {
            $cached = $GLOBALS['_FLOW_IX_THR_REV'][$id] ?? null;

            return is_string($cached) ? $cached : 'light';
        }
        $GLOBALS['_FLOW_IX_THR_REV_SCAN'] = (int) ($GLOBALS['_FLOW_IX_THR_REV_SCAN'] ?? 0) + 1;
        $busy = function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo);
        if (!$busy && isset($GLOBALS['_FLOW_IX_THR_REV'][$id]) && is_string($GLOBALS['_FLOW_IX_THR_REV'][$id])) {
            return $GLOBALS['_FLOW_IX_THR_REV'][$id];
        }
        $row = flow_tenant_query($pdo, ThreadRepository::SQL_REVISION)->fetch(PDO::FETCH_NUM);
        $base = is_array($row) ? implode(':', $row) : '0';
        $rev = $base . ':r' . $this->writeRev();
        if (!$busy) {
            $GLOBALS['_FLOW_IX_THR_REV'][$id] = $rev;
        }

        return $rev;
    }


    public function noteListRebuild(): void
    {
        try {
            $driver = $this->isMysql() ? 'mysql' : 'sqlite';
            $key = 'inkorg_list_rebuilds';
            $now = time();
            $raw = function_exists('flow_settings_value') ? (string) (flow_settings_value($this->pdo(), $driver, $key) ?? '') : '';
            $cut = $now - 3600;
            $times = [];
            foreach (explode(',', $raw) as $part) {
                $t = (int) $part;
                if ($part !== '' && $t >= $cut) {
                    $times[] = (string) $t;
                }
            }
            $times[] = (string) $now;
            if (count($times) > 300) {
                $times = array_slice($times, -300);
            }
            if (function_exists('flow_settings_put')) {
                flow_settings_put($this->pdo(), $driver, $key, implode(',', $times));
            }
        } catch (Throwable) {
        }
    }


    /** @return array<string,array<string,mixed>> */
    public function threadsMap(): array
    {
        $GLOBALS['_FLOW_INKORG_THREADS_ALL'] = (int) ($GLOBALS['_FLOW_INKORG_THREADS_ALL'] ?? 0) + 1;
        $out = [];
        foreach (flow_tenant_query($this->pdo(), 'SELECT id, row_json FROM inkorg_threads WHERE tenant_id = ?')->fetchAll() as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $id = (string) ($dbRow['id'] ?? '');
            $decoded = $this->decodeRow($dbRow);
            if ($id !== '' && is_array($decoded)) {
                $out[$id] = $decoded;
            }
        }
        return $out;
    }


    /**
     * Trådar som hör till en kontakt. Läser bara rader vars json nämner id:t, och avgör exakt i PHP.
     *
     * @return array<string,array<string,mixed>>
     */
    public function threadsForContact(string $contactId): array
    {
        $contactId = trim($contactId);
        if ($contactId === '') {
            return [];
        }
        $out = [];
        $stmt = flow_tenant_query($this->pdo(), 'SELECT id, row_json FROM inkorg_threads WHERE tenant_id = ? AND row_json LIKE ?', ['%' . $contactId . '%']);
        while (($dbRow = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded) && trim((string) ($decoded['contact_id'] ?? '')) === $contactId) {
                $out[(string) ($dbRow['id'] ?? '')] = $decoded;
            }
        }

        return $out;
    }

    /** @param list<string> $ids @return array<string,array<string,mixed>> */
    public function threadsByIds(array $ids): array
    {
        return $this->rowsByIds('inkorg_threads', $ids);
    }


    public function countThreads(): int
    {
        return (int) flow_tenant_query($this->pdo(), 'SELECT COUNT(*) FROM inkorg_threads WHERE tenant_id = ?')->fetchColumn();
    }


    /** @param array<string,mixed> $row */
    public function upsertThread(string $id, array $row): void
    {
        $id = mb_substr(trim($id), 0, 191);
        $idx = flow_inkorg_thread_index_fields($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || $id === '') {
            throw new RuntimeException('Inkorgen kan inte sparas.');
        }
        $this->noteStampBefore();
        $this->trySql(function () use ($id, $idx, $json): void {
            $insert = 'INSERT INTO inkorg_threads (tenant_id, id, status, updated_at, row_json)
                    VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)';
            if ($this->isMysql()) {
                $sql = $insert . ' ON DUPLICATE KEY UPDATE status = VALUES(status), updated_at = VALUES(updated_at), row_json = VALUES(row_json)';
            } else {
                $sql = $insert . ' ON CONFLICT(id) DO UPDATE SET status = excluded.status, updated_at = excluded.updated_at, row_json = excluded.row_json';
            }
            // Fas 4: tråd-id är globalt till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
            flow_tenant_upsert($this->pdo(), 'inkorg_threads', ['id' => $id], $insert, $sql, [$id, $idx['status'], $idx['updated_at'], $json]);
            $this->bumpWriteRev();
            $this->touchListThread($id);
        });
    }


    /** Bara klockkolumnen, så listcachen ser läst/oläst. row_json.updated_at och status lämnas. */
    public function touchThreadClock(string $id): void
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return;
        }
        $stamp = date('Y-m-d H:i:s');
        $cur = $this->pdo()->prepare('SELECT updated_at FROM inkorg_threads WHERE tenant_id = ? AND id = ?');
        $cur->execute([flow_tenant_param(), $id]);
        $prev = (string) $cur->fetchColumn();
        if ($prev === $stamp) {
            $stamp = date('Y-m-d H:i:s', time() + 1);
        }
        $this->pdo()->prepare('UPDATE inkorg_threads SET updated_at = ? WHERE tenant_id = ? AND id = ?')->execute([$stamp, flow_tenant_param(), $id]);
        $this->bumpWriteRev();
        $cur = $this->listStamp();
        // Under tickens helbygge (sentinel, FLOW_INKORG_CATCHUP_SENTINEL i sql_lista.php, som kanske inte är laddad här) görs stämpeln inte färsk.
        if ($cur !== '' && !str_starts_with($cur, 'catchup|')) {
            $this->setListStamp($this->listFingerprint());
        }
    }


    /** @param list<string> $keep */
    private function deleteListRowsExcept(array $keep): void
    {
        $have = array_fill_keys($keep, true);
        $drop = [];
        $stmt = flow_tenant_query($this->pdo(), 'SELECT id FROM inkorg_list WHERE tenant_id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (string) $id;
            if ($id !== '' && !isset($have[$id])) {
                $drop[] = $id;
            }
        }
        foreach (array_chunk($drop, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $tenantSql = 'DELETE FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $placeholders . ')';
            $this->pdo()->prepare($tenantSql)->execute(array_merge([flow_tenant_param()], $chunk));
        }
        if ($drop !== []) {
            flow_search_doc_delete($this->pdo(), 'inkorg', $drop);
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
    }


    /**
     * Listraderna för REST-API:t (/api/v1/inbox), nyast först, utan raderade. $statuses tom = alla icke raderade.
     * Tenantfiltret sitter i frågan. Raden avkodas men filtreras (kategori, bolagsbehörighet) av anroparen.
     *
     * @param list<string> $statuses lagrade list_status-värden
     * @return list<array{id: string, list_status: string, row: array<string, mixed>}>
     */
    public function apiListRows(array $statuses, int $limit, int $offset): array
    {
        [$where, $args] = $this->apiListWhere($statuses);
        $sql = 'SELECT id, list_status, row_json FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ') ORDER BY list_at DESC, id ASC' . flow_sql_limit_clause(max(1, $limit), max(0, $offset));
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
            $row = json_decode((string) ($dbRow['row_json'] ?? ''), true);
            if (is_array($row)) {
                $out[] = ['id' => (string) $dbRow['id'], 'list_status' => (string) $dbRow['list_status'], 'row' => $row];
            }
        }

        return $out;
    }

    /** Antal listrader som apiListRows ser (utan raderade). @param list<string> $statuses */
    public function apiListCount(array $statuses): int
    {
        [$where, $args] = $this->apiListWhere($statuses);
        $sql = 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ')';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }

    /** Villkor utan tenantfiltret (anroparen sätter `tenant_id = ?`, första argumentet är tenant). @param list<string> $statuses @return array{0: string, 1: list<mixed>} */
    private function apiListWhere(array $statuses): array
    {
        $where = 'list_status <> ?';
        $args = [flow_tenant_param(), 'deleted'];
        if ($statuses !== []) {
            $where .= ' AND list_status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            $args = array_merge($args, array_values($statuses));
        }

        return [$where, $args];
    }

    /** @return list<array<string,mixed>> */
    public function listForCompany(string $company): array
    {
        $GLOBALS['_FLOW_LIST_COMPANY_CALLS'] = (int) ($GLOBALS['_FLOW_LIST_COMPANY_CALLS'] ?? 0) + 1;
        $tenantSql = 'SELECT id, company, list_status, list_at, ' . $this->listEmailSelect() . ', row_json FROM inkorg_list WHERE tenant_id = ? AND company = ? ORDER BY list_at DESC';
        $stmt = $this->pdo()->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), mb_substr($company, 0, 32)]);

        return $this->decodeList($stmt);
    }


    /** Stängda och raderade rader. Öppna ärenden läses inte. Sidan använder historikKeys, inte den här. */
    public function listHistorik(string $company): array
    {
        $GLOBALS['_FLOW_LIST_HISTORIK_FULL'] = (int) ($GLOBALS['_FLOW_LIST_HISTORIK_FULL'] ?? 0) + 1;
        $this->backfillListStatus();
        [$companySql, $args] = $this->companySql($company);
        // Fas 4: tenant_id = ? på toppnivå, även när bolagsvillkoret har det.
        $stmt = $this->pdo()->prepare(
            'SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND ' . $companySql . ' AND ' . $this->listStatusSql(true) . ' AND ' . $this->notJunkSql() . ' ORDER BY list_at DESC, id DESC'
        );
        $stmt->execute([flow_tenant_param(), ...$args, flow_tenant_param()]);
        $rows = $this->decodeList($stmt);
        $GLOBALS['_FLOW_LIST_HISTORIK_ROWS'] = count($rows);

        return $rows;
    }


    /**
     * Öppna arbetsrader, nyast först. $limit 0 läser hela träffmängden.
     * Annars en sida: rader strikt äldre än ($beforeAt, $beforeId), samma ordning som hela listan.
     *
     * @return list<array<string,mixed>>
     */
    public function listWorking(string $company, int $limit = 0, string $beforeAt = '', string $beforeId = ''): array
    {
        $this->backfillListStatus();
        $GLOBALS['_FLOW_LIST_WORKING_CALLS'] = (int) ($GLOBALS['_FLOW_LIST_WORKING_CALLS'] ?? 0) + 1;
        [$companySql, $args] = $this->companySql($company);
        $limit = max(0, $limit);
        $sql = 'SELECT id, company, list_status, list_at, ' . $this->listEmailSelect() . ', row_json FROM inkorg_list WHERE ' . $companySql . ' AND ' . $this->listStatusSql(false);
        $beforeAt = mb_substr($beforeAt, 0, 40);
        $beforeId = mb_substr($beforeId, 0, 191);
        if ($beforeAt !== '') {
            $sql .= ' AND (list_at < ? OR (list_at = ? AND id < ?))';
            $args[] = $beforeAt;
            $args[] = $beforeAt;
            $args[] = $beforeId;
        }
        $sql .= ' ORDER BY list_at DESC, id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
            $GLOBALS['_FLOW_LIST_WORKING_LIMIT'] = $limit;
        }
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (!is_array($decoded)) {
                continue;
            }
            if ($limit > 0) {
                $decoded['_list_at'] = (string) ($dbRow['list_at'] ?? '');
                $decoded['_list_id'] = (string) ($dbRow['id'] ?? '');
            }
            $rows[] = $decoded;
        }
        $GLOBALS['_FLOW_LIST_WORKING_FETCHED'] = (int) ($GLOBALS['_FLOW_LIST_WORKING_FETCHED'] ?? 0) + count($rows);

        return $rows;
    }


    /** @param list<string> $ids @return list<string> */
    public function existingIds(array $ids): array
    {
        $want = [];
        foreach ($ids as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id !== '') {
                $want[$id] = true;
            }
        }
        $have = [];
        foreach (array_chunk(array_keys($want), 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT id FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $marks . ')';
            $stmt = $this->pdo()->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $id = (string) $id;
                if ($id !== '') {
                    $have[] = $id;
                }
            }
        }

        return $have;
    }


    /**
     * Kötal utan row_json. Samma gräns som flow_inkorg_queue_ok:
     * öppen är inte väntar-kund, väntar-leverantör eller stängd, och inte raderad.
     * Mina jämför personen efter TRIM och utan mellanslag, så Sam L och Sam W hålls isär.
     * Otilldelade är tom efter TRIM. MySQL gör JSON null till strängen "null".
     *
     * @return array{mina:int, otilldelade:int, oppna:int, parkerade:int, stangda:int}
     */
    public function queueCounts(string $company, string $me): array
    {
        $this->backfillListStatus();
        [$companySql, $args] = $this->companySql($company);
        $status = $this->jsonScalar('$.status');
        $assignee = $this->jsonScalar('$.assignee');
        $columnOpen = "list_status = 'open'";
        // Öppen kolumn är en arbetsrad även när JSON säger raderad.
        $alive = '(' . $this->notDeletedSql() . ' OR ' . $columnOpen . ')';
        $open = $alive . ' AND (' . $status . " NOT IN ('waiting_supplier', 'waiting_customer', 'closed') OR " . $columnOpen . ')';
        $parked = $alive . ' AND ' . $status . " = 'waiting_supplier' AND list_status <> 'open'";
        $shut = '(NOT (' . $alive . ') OR ' . $status . " IN ('waiting_customer', 'closed')) AND list_status <> 'open' AND " . $this->notJunkSql();
        $me = mb_substr(trim($me), 0, 191);
        $minaSql = '0';
        $minaArgs = [];
        if ($me !== '') {
            $flat = "LOWER(REPLACE(TRIM(%s), ' ', ''))";
            $minaSql = 'SUM(CASE WHEN ' . $open . ' AND ' . sprintf($flat, $assignee) . ' = ' . sprintf($flat, '?') . ' THEN 1 ELSE 0 END)';
            $minaArgs[] = $me;
        }
        $sql = 'SELECT
            ' . $minaSql . ' AS mina,
            SUM(CASE WHEN ' . $open . ' AND TRIM(' . $assignee . ") = '' THEN 1 ELSE 0 END) AS otilldelade,
            SUM(CASE WHEN " . $open . ' THEN 1 ELSE 0 END) AS oppna,
            SUM(CASE WHEN ' . $parked . ' THEN 1 ELSE 0 END) AS parkerade,
            SUM(CASE WHEN ' . $shut . ' THEN 1 ELSE 0 END) AS stangda
            FROM inkorg_list WHERE ' . $companySql;
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_merge($minaArgs, [flow_tenant_param()], $args));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $row = is_array($row) ? $row : [];
        $out = [];
        foreach (['mina', 'otilldelade', 'oppna', 'parkerade', 'stangda'] as $key) {
            $out[$key] = (int) ($row[$key] ?? 0);
        }

        return $out;
    }


    /**
     * Antal rader i inkorg_list för en vy. -1 när filtret kräver att trådar byggs.
     * row_json lämnar inte databasen, och importindexet läses inte.
     *
     * @param array<string, mixed> $filter
     */
    public function countViewFilter(array $filter): int
    {
        $built = $this->viewFilterWhere($filter);
        if ($built === null) {
            return -1;
        }
        [$where, $args] = $built;
        // Fas 4: tenant_id = ? på toppnivå, även när filtret har det (bolaget).
        $sql = 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ?';
        if ($where !== '') {
            $sql .= ' AND ' . $where;
        }
        $GLOBALS['_FLOW_VIEW_FILTER_SQL'] = (int) ($GLOBALS['_FLOW_VIEW_FILTER_SQL'] ?? 0) + 1;
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $args));

        return (int) $stmt->fetchColumn();
    }


    /**
     * Alla räknebara vyer i ett svep. Filter som kräver trådar blir -1.
     *
     * @param list<array{0:string,1:array<string,mixed>}> $pending
     * @return array<string, int>
     */
    public function countViewFilters(array $pending): array
    {
        $companies = [];
        $bare = false;
        foreach ($pending as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $filter = is_array($pair[1]) ? $pair[1] : [];
            $company = (string) ($filter['company'] ?? '');
            if ($company === 'branch') {
                $company = 'branch';
            }
            if ($company === '') {
                $bare = true;
                continue;
            }
            $companies[$company] = true;
        }
        $GLOBALS['_FLOW_VIEW_FILTER_COMPANY'] = (!$bare && count($companies) === 1) ? (string) array_key_first($companies) : '';
        $out = [];
        $select = [];
        $args = [];
        $ids = [];
        foreach ($pending as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $id = (string) $pair[0];
            $filter = is_array($pair[1]) ? $pair[1] : [];
            if ($id === '') {
                continue;
            }
            $built = $this->viewFilterWhere($filter);
            if ($built === null) {
                $out[$id] = -1;
                continue;
            }
            [$where, $oneArgs] = $built;
            $cond = $where === '' ? '1' : $where;
            $select[] = 'SUM(CASE WHEN ' . $cond . ' THEN 1 ELSE 0 END) AS c' . count($ids);
            array_push($args, ...$oneArgs);
            $ids[] = $id;
        }
        if ($select === []) {
            return $out;
        }
        $GLOBALS['_FLOW_VIEW_FILTER_SQL'] = (int) ($GLOBALS['_FLOW_VIEW_FILTER_SQL'] ?? 0) + 1;
        $stmt = $this->pdo()->prepare('SELECT ' . implode(', ', $select) . ' FROM inkorg_list WHERE tenant_id = ?');
        $args[] = flow_tenant_param();
        $stmt->execute($args);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        if (!is_array($row)) {
            $row = [];
        }
        foreach ($ids as $i => $id) {
            $out[$id] = (int) ($row[$i] ?? 0);
        }

        return $out;
    }


    /** Arbetsrader för bolaget. Samma predikat som listWorking, utan row_json. */
    /**
     * En rad med aggregat (SUM/COUNT) över kundens inkorg_list. Anroparen bygger select och villkor ('1 = 1' när inget), tenant_id sätts här. Första bundna värdet efter select-argumenten är tenant.
     *
     * @param list<mixed> $args
     * @return list<mixed>
     */
    /**
     * @return array{0: string, 1: string} SQL med platshållaren {HINT}, samt ledtråden som ska in i den.
     */
    private function listAggregateSql(string $select, string $where, string $index = ''): array
    {
        // $index: konstant ur koden. Planeraren väljer annars det smala indexet och räknar JSON per rad (CLA-127).
        $hint = $index === '' ? '' : ($this->isMysql() ? ' USE INDEX (' . $index . ')' : ' INDEXED BY ' . $index);

        return ['SELECT ' . $select . ' FROM inkorg_list{HINT} WHERE tenant_id = ? AND (' . $where . ')', $hint];
    }

    /** Bolagsnycklar och antal listrader för kunden (hook inbox.aggregate_explain). Nycklarna är bolagsnamn, inte persondata. */
    public function companyRowCounts(int $limit = 30): array
    {
        $st = $this->pdo()->prepare('SELECT company, COUNT(*) AS n FROM inkorg_list WHERE tenant_id = ? GROUP BY company ORDER BY n DESC LIMIT ' . max(1, $limit));
        $st->execute([flow_tenant_param()]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) ($r['company'] ?? '')] = (int) ($r['n'] ?? 0);
        }

        return $out;
    }

    /**
     * Diagnostal för hook inbox.aggregate_explain: antal rader, otilldelade, kapad tagtext och båda. Bara siffror.
     *
     * @param list<mixed> $cArgs
     * @return list<mixed>
     */
    public function planPartsRowCounts(string $cSql, array $cArgs, string $none, string $cut): array
    {
        $sql = 'SELECT COUNT(*), SUM(CASE WHEN ' . $none . ' THEN 1 ELSE 0 END), SUM(CASE WHEN ' . $cut . ' THEN 1 ELSE 0 END), SUM(CASE WHEN ' . $none . ' AND ' . $cut
            . ' THEN 1 ELSE 0 END) FROM inkorg_list WHERE tenant_id = ? AND (' . $cSql . ')';
        $st = $this->pdo()->prepare($sql);
        $st->execute(array_merge([flow_tenant_param()], $cArgs));

        return $st->fetch(PDO::FETCH_NUM) ?: [];
    }

    /** Rader för kunden vars tagtext inte är ren (villkoret kommer från anroparen). NULL räknas oren. Bara täckande indexet. */
    public function planOfferUncleanCount(string $cleanSql, bool $count): int
    {
        $sql = 'SELECT ' . ($count ? 'COUNT(*)' : '1') . ' FROM inkorg_list WHERE tenant_id = ? AND COALESCE(' . $cleanSql . ', 0) = 0' . ($count ? '' : ' LIMIT 1');
        $st = $this->pdo()->prepare($sql);
        $st->execute([flow_tenant_param()]);
        $v = $st->fetchColumn();

        return $count ? (int) $v : ($v === false ? 0 : 1);
    }

    private function listAggregateRow(string $select, string $where, array $args, string $index = ''): array
    {
        [$sql, $hint] = $this->listAggregateSql($select, $where, $index);
        try {
            $stmt = $this->pdo()->prepare(str_replace('{HINT}', $hint, $sql));
            $stmt->execute($args);
        } catch (PDOException $e) {
            if ($hint === '') {
                throw $e;
            }
            // Indexet saknas (MySQL 1176, sqlite "no such index"): kör om utan ledtråd. Loggas högst en gång per timme, utan data.
            $logged = function_exists('apcu_add') && @apcu_add('flow_inkorg_cover_hint_miss', 1, 3600);
            static $last = 0;
            if (!$logged && !function_exists('apcu_add') && time() - $last >= 3600) {
                $logged = true;
                $last = time();
            }
            if ($logged) {
                error_log('inkorg: täckande index ' . $index . ' kunde inte användas, räknar utan ledtråd');
            }
            $stmt = $this->pdo()->prepare(str_replace('{HINT}', '', $sql));
            $stmt->execute($args);
        }
        $row = $stmt->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }

    /** Antal stängda eller raderade listrader som ändå är öppna enligt $predicate (driftkontrollen). */
    private function countClosedListRows(string $predicate): int
    {
        $sql = "SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND list_status IN ('closed', 'deleted') AND " . $predicate;

        return (int) flow_tenant_query($this->pdo(), $sql)->fetchColumn();
    }

    public function countWorking(string $company): int
    {
        if (function_exists('flow_request_is_reminders_page') && flow_request_is_reminders_page()) {
            $GLOBALS['_FLOW_REMINDER_SKIPPED_INBOX_COUNT'] = (int) ($GLOBALS['_FLOW_REMINDER_SKIPPED_INBOX_COUNT'] ?? 0) + 1;

            return 0;
        }
        $this->backfillListStatus();
        [$companySql, $args] = $this->companySql($company);
        $stmt = $this->pdo()->prepare('SELECT COUNT(*) FROM inkorg_list WHERE ' . $companySql . ' AND ' . $this->listStatusSql(false));
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }


    public function countHistorik(string $company, string $assignee = '', string $me = '', string $q = ''): int
    {
        [$where, $args] = $this->historikPageSql($company, $assignee, $me, $q);
        $sql = 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ')';
        $args = array_merge([flow_tenant_param()], $args);
        $open = $this->viewPlanMemoOpen();
        $n = (int) flow_inkorg_result_cached($this->pdo(), $sql, $args, $open, function () use ($sql, $args): int {
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute($args);

            return (int) $stmt->fetchColumn();
        });
        $GLOBALS['_FLOW_LIST_HISTORIK_ROWS'] = $n;

        return $n;
    }


    /** @return list<array<string,mixed>> */
    public function listHistorikPage(string $company, int $limit, int $offset, string $assignee = '', string $me = '', string $q = ''): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        [$where, $args] = $this->historikPageSql($company, $assignee, $me, $q);
        $stmt = $this->pdo()->prepare(
            'SELECT row_json FROM inkorg_list WHERE ' . $where . ' ORDER BY list_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($args);

        return $this->decodeList($stmt);
    }


    /**
     * Bara id och datum, så en sida kan väljas utan att läsa row_json.
     *
     * @return list<array{id:string, at:string}>
     */
    public function historikKeys(string $company, int $limit, int $offset, string $assignee = '', string $me = '', string $q = ''): array
    {
        $limit = max(0, $limit);
        $offset = max(0, $offset);
        if ($limit === 0) {
            return [];
        }
        $GLOBALS['_FLOW_HISTORIK_KEY_LIMIT'] = $limit;
        [$where, $args] = $this->historikPageSql($company, $assignee, $me, $q);
        $sql = 'SELECT id, list_at FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ') ORDER BY list_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $args = array_merge([flow_tenant_param()], $args);
        $open = $this->viewPlanMemoOpen();
        $cached = flow_inkorg_result_cached($this->pdo(), $sql, $args, $open, function () use ($sql, $args): array {
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute($args);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $out[] = ['id' => $id, 'at' => (string) ($row['list_at'] ?? '')];
            }

            return $out;
        });
        if (!is_array($cached)) {
            return [];
        }
        $out = [];
        foreach ($cached as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = ['id' => $id, 'at' => (string) ($row['at'] ?? '')];
        }

        return $out;
    }


    /**
     * Träffar i Historik för en sökning. Öppna rader och övriga stängda rader läses inte.
     *
     * @return list<array<string,mixed>>
     */
    public function listHistorikMatching(string $company, string $q, int $limit = 0): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $t0 = microtime(true);
        try {
            [$where, $args] = $this->historikPageSql($company, '', '', $q);
            $sql = 'SELECT id FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ') ORDER BY list_at DESC, id DESC';
            $args = array_merge([flow_tenant_param()], $args);
            $limit = max(0, $limit);
            if ($limit > 0) {
                $sql .= ' LIMIT ' . $limit;
                $GLOBALS['_FLOW_LIST_HISTORIK_MATCH_LIMIT'] = $limit;
            }
            // Cachar bara id:n (inget kundinnehåll på disk). Nyckeln är md5 av SQL + argument och rev-paret (sökordet i klartext
            // ligger aldrig i nyckeln); skrivrevisionen läggs till uttryckligen så varje inkorgsskrivning ger ny nyckel.
            $keySql = $sql . ' /*hist_match rev=' . $this->writeRev() . '*/';
            $ids = flow_inkorg_result_cached($this->pdo(), $keySql, $args, $this->viewPlanMemoOpen(), function () use ($sql, $args): array {
                $stmt = $this->pdo()->prepare($sql);
                $stmt->execute($args);

                return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            });
            if (!is_array($ids) || $ids === []) {
                return [];
            }

            return $this->listRowsByIds(array_values($ids));
        } finally {
            if (function_exists('flow_timing_add')) {
                flow_timing_add('hist_search', microtime(true) - $t0);
            }
        }
    }


    /** @param list<string> $ids @return list<array<string,mixed>> */
    public function listRowsByIds(array $ids): array
    {
        $want = [];
        foreach ($ids as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id !== '') {
                $want[] = $id;
            }
        }
        if ($want === []) {
            return [];
        }
        $byId = [];
        foreach (array_chunk($want, 400) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $tenantSql = 'SELECT id, row_json FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $marks . ')';
            $stmt = $this->pdo()->prepare($tenantSql);
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $decoded = $this->decodeRow($row);
                $id = (string) ($row['id'] ?? '');
                if ($id !== '' && is_array($decoded)) {
                    $byId[$id] = $decoded;
                }
            }
        }
        $out = [];
        foreach ($want as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }

        return $out;
    }


    /**
     * En sida tråd-id för inkorg.threads. Räknar och begränsar i SQL.
     *
     * @param list<string> $ownerIds
     * @param list<string> $ownerOffers
     * @param list<string> $serviceTypes
     * @param list<string> $serviceStatuses
     * @return array{total:int, ids:list<string>}
     */
    public function pageInboxThreads(
        string $status,
        string $company,
        array $ownerIds,
        string $ownerName,
        array $ownerOffers,
        array $serviceTypes,
        array $serviceStatuses,
        int $limit,
        int $offset
    ): array {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $GLOBALS['_FLOW_INKORG_THREAD_PAGE'] = (int) ($GLOBALS['_FLOW_INKORG_THREAD_PAGE'] ?? 0) + 1;
        [$where, $args] = $this->inboxThreadSql($status, $company, $ownerIds, $ownerName, $ownerOffers, $serviceTypes, $serviceStatuses);
        // Fas 4: listraden hör till samma kund (ON l.tenant_id = ?), tråden filtreras i WHERE.
        $tenant = flow_tenant_param();
        $args = array_merge([$tenant, $tenant], $args);
        $tenantSql = 'SELECT COUNT(*) FROM inkorg_threads t LEFT JOIN inkorg_list l ON l.tenant_id = ? AND l.id = t.id WHERE t.tenant_id = ? AND ' . $where;
        $count = $this->pdo()->prepare($tenantSql);
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $stmt = $this->pdo()->prepare(
            'SELECT t.id FROM inkorg_threads t LEFT JOIN inkorg_list l ON l.tenant_id = ? AND l.id = t.id WHERE t.tenant_id = ? AND ' . $where
            . ' ORDER BY t.updated_at DESC, t.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($args);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (string) $id;
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return ['total' => $total, 'ids' => $ids];
    }


    public function listStatusBackfillDone(): bool
    {
        if ($this->listStatusFlag === true) {
            return true;
        }
        if (!function_exists('flow_settings_value')) {
            return false;
        }
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        $done = flow_settings_value($this->pdo(), $driver, flow_tenant_settings_key('inkorg_list_status_backfill')) === 'ok';
        if ($done) {
            $this->listStatusFlag = true;
        }

        return $done;
    }


    /**
     * @param list<string> $ownerIds
     * @param list<string> $ownerOffers
     * @param list<string> $serviceTypes
     * @param list<string> $serviceStatuses
     * @return array{0: string, 1: list<string>}
     */
    private function inboxThreadSql(
        string $status,
        string $company,
        array $ownerIds,
        string $ownerName,
        array $ownerOffers,
        array $serviceTypes,
        array $serviceStatuses
    ): array {
        $deleted = $this->jsonPath('t.row_json', '$.deleted_at');
        $where = ["(COALESCE($deleted, '') = '')"];
        $args = [];
        if ($status === 'open' || $status === 'closed') {
            $where[] = 't.status = ?';
            $args[] = $status;
        } else {
            $where[] = "t.status <> 'deleted'";
        }
        $company = mb_substr(trim($company), 0, 32);
        if ($company !== '') {
            $companies = $company === 'branch' ? ['branch', 'branch'] : [$company];
            $marks = implode(',', array_fill(0, count($companies), '?'));
            $threadCompany = $this->jsonPath('t.row_json', '$.company');
            $where[] = "($threadCompany IN ($marks) OR l.company IN ($marks))";
            $args = array_merge($args, $companies, $companies);
        }
        $ownerName = trim($ownerName);
        $ownerIds = array_values(array_filter(array_map(static fn($id): string => mb_substr(trim((string) $id), 0, 64), $ownerIds)));
        $ownerOffers = array_values(array_unique(array_filter(array_map(static fn($offer): string => mb_strtolower(trim((string) $offer)), $ownerOffers))));
        if ($ownerName !== '' || $ownerIds !== []) {
            $assignee = "LOWER(COALESCE(" . $this->jsonPath('t.row_json', '$.assignee') . ", ''))";
            $parts = [];
            if ($ownerName !== '') {
                $parts[] = $assignee . ' = LOWER(?)';
                $args[] = $ownerName;
            }
            if ($ownerIds !== []) {
                $marks = implode(',', array_fill(0, count($ownerIds), '?'));
                $parts[] = $assignee . ' IN (' . $marks . ')';
                foreach ($ownerIds as $id) {
                    $args[] = mb_strtolower($id);
                }
            }
            if ($ownerOffers !== []) {
                $marks = implode(',', array_fill(0, count($ownerOffers), '?'));
                $offerParts = [];
                foreach (['t.row_json', 'l.row_json'] as $column) {
                    $offerParts[] = 'LOWER(COALESCE(' . $this->jsonPath($column, '$.offer') . ", '')) IN ($marks)";
                    $offerParts[] = 'LOWER(COALESCE(' . $this->jsonPath($column, '$.labels.offer') . ", '')) IN ($marks)";
                }
                $parts[] = "($assignee = '' AND (" . implode(' OR ', $offerParts) . '))';
                for ($i = 0; $i < 4; $i++) {
                    foreach ($ownerOffers as $offer) {
                        $args[] = $offer;
                    }
                }
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        $serviceStatuses = array_values(array_filter(array_map('strval', $serviceStatuses), static fn(string $s): bool => $s === 'open' || $s === 'closed'));
        if ($serviceStatuses !== []) {
            $marks = implode(',', array_fill(0, count($serviceStatuses), '?'));
            $where[] = 't.status IN (' . $marks . ')';
            $args = array_merge($args, $serviceStatuses);
        }
        $serviceTypes = array_values(array_filter(array_map(static fn($type): string => mb_substr(trim((string) $type), 0, 80), $serviceTypes)));
        if ($serviceTypes !== []) {
            $marks = implode(',', array_fill(0, count($serviceTypes), '?'));
            $typeSql = [];
            foreach ([
                ['l.row_json', '$.list_type'],
                ['l.row_json', '$.labels.type'],
                ['t.row_json', '$.labels.type'],
            ] as [$column, $path]) {
                $typeSql[] = $this->jsonPath($column, $path) . " IN ($marks)";
            }
            $typeSql[] = 'EXISTS (SELECT 1 FROM inkorg_messages m WHERE m.tenant_id = ? AND m.thread_id = t.id AND ' . $this->jsonPath('m.row_json', '$.labels.type') . " IN ($marks))";
            $where[] = '(' . implode(' OR ', $typeSql) . ')';
            for ($i = 0; $i < 3; $i++) {
                $args = array_merge($args, $serviceTypes);
            }
            $args[] = flow_tenant_param(); // delfrågan mot inkorg_messages
            $args = array_merge($args, $serviceTypes);
        }
        $where[] = 'EXISTS (SELECT 1 FROM inkorg_messages m WHERE m.tenant_id = ? AND m.thread_id = t.id)';
        $args[] = flow_tenant_param();

        return [implode(' AND ', $where), $args];
    }


    public function backfillListStatus(): int
    {
        $this->ensureListStatus();
        if ($this->listStatusBackfillDone()) {
            return 0;
        }
        $check = flow_tenant_query($this->pdo(), 'SELECT 1 FROM inkorg_list WHERE tenant_id = ? AND (list_status IS NULL OR list_status = \'\') LIMIT 1');
        if ($check->fetchColumn() === false) {
            return 0;
        }
        if ($this->isMysql()) {
            $sql = 'UPDATE inkorg_list SET list_status = CASE
                WHEN JSON_EXTRACT(row_json, \'$.deleted\') = true THEN \'deleted\'
                WHEN COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.status\')), \'\') = \'\' THEN \'open\'
                ELSE JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.status\'))
            END WHERE tenant_id = ? AND (list_status IS NULL OR list_status = \'\')';
        } else {
            $sql = 'UPDATE inkorg_list SET list_status = CASE
                WHEN json_extract(row_json, \'$.deleted\') IN (1, \'true\', \'1\') THEN \'deleted\'
                WHEN json_extract(row_json, \'$.status\') IS NULL OR json_extract(row_json, \'$.status\') = \'\' THEN \'open\'
                ELSE json_extract(row_json, \'$.status\')
            END WHERE tenant_id = ? AND (list_status IS NULL OR list_status = \'\')';
        }
        $n = flow_tenant_query($this->pdo(), $sql)->rowCount();
        if ($n > 0) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
        if ($n > 0 && function_exists('flow_settings_put')) {
            $driver = $this->isMysql() ? 'mysql' : 'sqlite';
            if (flow_settings_put($this->pdo(), $driver, flow_tenant_settings_key('inkorg_list_status_backfill'), 'ok')) {
                $this->listStatusFlag = true;
            }
        }

        return $n;
    }


    /** @return list<array<string,mixed>> */
    public function listForCustomer(string $email, int $limit = 0): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        $cap = mb_substr($email, 0, 191);
        $ids = $this->contactIdsForEmail($cap);
        $args = [flow_tenant_param(), $cap];
        $sql = 'SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND (' . $this->listEmailExpr() . ' = ?';
        if ($ids !== [] && $this->ensureListContact()) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $sql .= ' OR contact_id IN (' . $marks . ')';
            $args = array_merge($args, $ids);
        }
        $sql .= ') AND ' . $this->notJunkSql() . ' ORDER BY list_at DESC';
        $args[] = flow_tenant_param();
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);

        return $this->decodeList($stmt);
    }


    /** @param array<string,mixed> $row */
    public function saveListRow(array $row): void
    {
        $id = mb_substr(trim((string) ($row['id'] ?? '')), 0, 191);
        if ($id === '') {
            return;
        }
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        $company = mb_substr((string) ($row['company'] ?? ''), 0, 32);
        $email = mb_substr(mb_strtolower((string) ($row['customer_email'] ?? '')), 0, 191);
        $at = mb_substr((string) ($row['updated_at'] ?? ''), 0, 40);
        $status = flow_inkorg_list_row_status($row);
        $contactId = mb_substr(trim((string) ($row['contact_id'] ?? '')), 0, 64);
        $this->ensureListStatus();
        // Kolumnlistan byggs efter vad som finns. Utan customer_email ligger e-posten kvar i row_json.
        $cols = ['id' => $id, 'company' => $company];
        if ($this->listEmailColumn()) {
            $cols['customer_email'] = $email;
        }
        $cols += ['list_at' => $at, 'list_status' => $status];
        if ($this->ensureListContact()) {
            $cols['contact_id'] = $contactId;
        }
        $cols['row_json'] = $json;
        $names = array_keys($cols);
        $update = array_values(array_filter($names, static fn (string $c): bool => $c !== 'id'));
        $marks = implode(', ', array_fill(0, count($names), '?'));
        $colList = implode(', ', $names);
        $insert = 'INSERT INTO inkorg_list (tenant_id, ' . $colList . ') VALUES (' . flow_tenant_sql_id() . ', ' . $marks . ')';
        if ($this->isMysql()) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => $c . ' = VALUES(' . $c . ')', $update));
        } else {
            $sql = $insert . ' ON CONFLICT(id) DO UPDATE SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = excluded.' . $c, $update));
        }
        // Fas 4: tråd-id är globalt till KOM-34. En annan kunds rad ger nyckelfel, aldrig överskrivning.
        flow_tenant_upsert($this->pdo(), 'inkorg_list', ['id' => $id], $insert, $sql, array_values($cols));
        $row['id'] = $id;
        flow_search_doc_inkorg_upsert($this->pdo(), $row, $status); // söktabellen, får aldrig fälla skrivningen
        if (method_exists($this, 'forgetQueueCounts')) {
            $this->forgetQueueCounts();
        }
        // Bara den nya vyräknaren. En ombyggnad på huvudspåret ska lämna probe-nycklar.
        if (($GLOBALS['_FLOW_INKORG_NEW_VIEWS'] ?? null) === true && function_exists('flow_inkorg_view_cache_forget')) {
            flow_inkorg_view_cache_forget($this->pdo());
        }
    }


    /**
     * Ny eller ändrad länk. Skriver bara contact_id, både i kolumnen och i raden.
     * Namn, e-post, telefon och adress lämnas. Saknas kolumnen uppdateras raden
     * ändå, så tick kan fylla kolumnen sedan.
     */
    public function assignListContact(string $id, string $contactId): bool
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return false;
        }
        $contactId = mb_substr(trim($contactId), 0, 64);
        $column = $this->ensureListContact();
        try {
            $stmt = $this->pdo()->prepare('SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND id = ?');
            $stmt->execute([flow_tenant_param(), $id]);
            $raw = $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
        if (!is_string($raw)) {
            return false;
        }
        $data = json_decode($raw, true);
        $json = null;
        if (is_array($data) && (string) ($data['contact_id'] ?? '') !== $contactId) {
            $data['contact_id'] = $contactId;
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $json = is_string($encoded) ? $encoded : null;
        }
        if ($column) {
            if (is_string($json)) {
                $this->pdo()->prepare('UPDATE inkorg_list SET contact_id = ?, row_json = ? WHERE tenant_id = ? AND id = ?')->execute([$contactId, $json, flow_tenant_param(), $id]);
            } else {
                $this->pdo()->prepare('UPDATE inkorg_list SET contact_id = ? WHERE tenant_id = ? AND id = ?')->execute([$contactId, flow_tenant_param(), $id]);
            }
            FlowPdoInkorgStore::forgetViewPlanCounts();

            return true;
        }
        if (is_string($json)) {
            $this->pdo()->prepare('UPDATE inkorg_list SET row_json = ? WHERE tenant_id = ? AND id = ?')->execute([$json, flow_tenant_param(), $id]);
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }

        return true;
    }


    /**
     * Senaste ärendena för en kontakt. Index på contact_id.
     * Sidan skannar inte row_json när kolumnen saknas.
     */
    public function listForContact(string $contactId, int $limit = 40): array
    {
        $contactId = mb_substr(trim($contactId), 0, 64);
        if ($contactId === '') {
            return [];
        }
        $limit = max(1, min(80, $limit));
        $tail = ' AND list_status <> \'deleted\' ORDER BY list_at DESC, id DESC LIMIT ' . $limit;
        if ($this->ensureListContact()) {
            $tenantSql = 'SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?' . $tail;
            $stmt = $this->pdo()->prepare($tenantSql);
            $stmt->execute([flow_tenant_param(), $contactId]);

            return $this->decodeList($stmt);
        }
        $page = function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl();
        try {
            $tenantSql = 'SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?' . $tail;
            $stmt = $this->pdo()->prepare($tenantSql);
            $stmt->execute([flow_tenant_param(), $contactId]);

            return $this->decodeList($stmt);
        } catch (Throwable) {
            if ($page) {
                return [];
            }
        }
        $expr = $this->isMysql()
            ? 'JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')) = ?'
            : 'json_extract(row_json, \'$.contact_id\') = ?';
        $stmt = $this->pdo()->prepare(
            'SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND ' . $expr . ' ORDER BY list_at DESC, id DESC LIMIT ' . $limit
        );
        $stmt->execute([flow_tenant_param(), $contactId]);

        return $this->decodeList($stmt);
    }


    /** @return list<string> */
    public function listIdsByContact(string $contactId): array
    {
        $ids = [];
        $this->collectThreadIds(
            $ids,
            'SELECT id FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?' . flow_sql_limit_clause(200),
            [flow_tenant_param(), $contactId]
        );

        return array_keys($ids);
    }

    /** @return list<string> */
    public function threadIdsByContactJson(string $contactId): array
    {
        $ids = [];
        $expr = $this->jsonPath('row_json', '$.contact_id');
        $this->collectThreadIds(
            $ids,
            'SELECT id FROM inkorg_threads WHERE tenant_id = ? AND ' . $expr . ' = ?' . flow_sql_limit_clause(200),
            [flow_tenant_param(), $contactId]
        );

        return array_keys($ids);
    }

    /** @param list<string> $emails @return list<string> */
    public function listIdsByEmails(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $ids = [];
        $marks = implode(',', array_fill(0, count($emails), '?'));
        $this->collectThreadIds(
            $ids,
            'SELECT id FROM inkorg_list WHERE tenant_id = ? AND customer_email IN (' . $marks . ')' . flow_sql_limit_clause(200),
            array_merge([flow_tenant_param()], $emails)
        );

        return array_keys($ids);
    }

    public function deleteListRow(string $id): void
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return;
        }
        $this->pdo()->prepare('DELETE FROM inkorg_list WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
        flow_search_doc_delete($this->pdo(), 'inkorg', [$id]);
        FlowPdoInkorgStore::forgetViewPlanCounts();
    }
}

/** Villkor mot inkorg_list: inte skräppost (dold med status spam). Kolumnen i inkorg_threads slås upp på nyckeln, bara för raderade rader; ingen JSON i WHERE. En parameter: flow_tenant_param(). */
function flow_inbox_not_junk_sql(): string
{
    return "NOT (list_status = 'deleted' AND EXISTS (SELECT 1 FROM inkorg_threads WHERE inkorg_threads.tenant_id = ? AND inkorg_threads.id = inkorg_list.id AND inkorg_threads.status = 'spam'))";
}

/**
 * Tråd- och listrader. Enda stället som kör SQL mot inkorg_threads och inkorg_list
 * utanför traiten ovan, som FlowPdoInkorgStore använder.
 */
final class ThreadRepository
{
    /** Fingerprintens trådfråga (threadsRevision); MessageRepository::explainCatchup kör samma sträng. */
    public const SQL_REVISION = 'SELECT COUNT(*), COALESCE(MAX(updated_at), "") FROM inkorg_threads WHERE tenant_id = ?';
    public const SQL_COUNT_UPDATED_AFTER = 'SELECT COUNT(*) FROM inkorg_threads WHERE tenant_id = ? AND updated_at > ?';

    public static function sqlIdsUpdatedSince(int $cap): string
    {
        return 'SELECT id FROM inkorg_threads WHERE tenant_id = ? AND updated_at >= ? ORDER BY id LIMIT ' . max(1, $cap);
    }

    public function __construct(private PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Globalt sök (Sök-sidan): trådar vars kundadress matchar ($like är redan escapad med '!' och omgiven av %). Bara den smala kolumnen, ingen row_json. Nyast först, alltid LIMIT.
     *
     * @return list<array<string,mixed>> id, customer_email, contact_id, row_json
     */
    public function searchList(string $like, int $limit): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT id, customer_email, contact_id, row_json FROM inkorg_list WHERE tenant_id = ? AND list_status <> 'deleted' AND customer_email LIKE ? ESCAPE '!' ORDER BY list_at DESC, id DESC" . flow_sql_limit_clause(max(1, min(50, $limit)))
        );
        $stmt->execute([flow_tenant_param(), $like]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Senaste trådarna (ej raderade) för vikt sökning i PHP. Högst $scan rader, nyast först. Ingen textfiltrering i SQL.
     *
     * @return list<array<string,mixed>> id, customer_email, contact_id, row_json
     */
    public function recentForSearch(int $scan): array
    {
        $stmt = $this->pdo()->prepare(
            "SELECT id, customer_email, contact_id, row_json FROM inkorg_list WHERE tenant_id = ? AND list_status <> 'deleted' ORDER BY list_at DESC, id DESC" . flow_sql_limit_clause(max(1, min(1000, $scan)))
        );
        $stmt->execute([flow_tenant_param()]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Rader för träff-id:n från söktabellen (ej raderade), i samma ordning som id:na. Id som saknas i listan hoppas över.
     *
     * @param list<string> $ids
     * @return list<array<string,mixed>> id, customer_email, contact_id, row_json
     */
    public function rowsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
        $byId = [];
        foreach (array_chunk($ids, 200) as $part) {
            $in = implode(',', array_fill(0, count($part), '?'));
            $stmt = $this->pdo()->prepare(
                "SELECT id, customer_email, contact_id, row_json FROM inkorg_list WHERE tenant_id = ? AND list_status <> 'deleted' AND id IN (" . $in . ')'
                . flow_sql_limit_clause(count($part))
            );
            $stmt->execute(array_merge([flow_tenant_param()], $part));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $byId[(string) $r['id']] = $r;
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

    /**
     * Antal trådar per kontakt för de givna id:na (samma villkor som moduleRowsForContact: inga statusvillkor).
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
        $sql = 'SELECT contact_id, COUNT(*) AS n FROM inkorg_list WHERE tenant_id = ? AND contact_id IN (' . $in . ') GROUP BY contact_id';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));

        return self::countMap($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Tid för mejltråd som Y-m-d H:i:s (list_at är text och kan ha T och tidszon). Tomt värde ger NULL-lik tom sträng. */
    private const LIST_AT = "replace(substr(list_at, 1, 19), 'T', ' ')";

    /**
     * Senaste trådtid per kontakt, en fråga för alla id («Senast i kontakt»). Tenant först, tomt contact_id räknas inte.
     *
     * @param list<string> $ids
     * @return array<string,string> kontakt-id => Y-m-d H:i:s
     */
    public function lastActivityForContacts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, MAX(' . self::LIST_AT . ') AS last_at FROM inkorg_list WHERE tenant_id = ? AND contact_id IN (' . $in . ") AND list_at <> '' GROUP BY contact_id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (string) $r['last_at'];
        }

        return $out;
    }

    /**
     * Underfråga: kontakter med en tråd från och med $from (Y-m-d H:i:s). Okorrelerad, eget tenant-villkor, aldrig NULL eller tomt id
     * (en enda NULL gör att NOT IN aldrig matchar). Läggs in som `id [NOT] IN (...)` mot contacts.
     *
     * @return array{sql:string,args:list<mixed>}
     */
    public function recentContactsSql(string $from): array
    {
        return [
            'sql' => 'SELECT ' . FlowKontaktAktivitetSql::contactIdExpr($this->pdo) . " FROM inkorg_list WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND list_at <> '' AND " . self::LIST_AT . ' >= ?',
            'args' => [flow_tenant_param(), $from],
        ];
    }

    /**
     * Tidslinjen: trådar för kontakten, nyast först, högst $limit (1..50). ev_at = Y-m-d H:i:s. Ämnet ur row_json som i kortets modul.
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return list<array<string,mixed>> id, ev_at, list_status, subject, first_subject
     */
    public function timelineRowsForContact(string $contactId, ?array $cursor, int $limit): array
    {
        $mysql = $this->mysql();
        $subject = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.subject'))" : "json_extract(row_json, '\$.subject')";
        $first = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.first.subject'))" : "json_extract(row_json, '\$.first.subject')";
        $cur = FlowKontaktAktivitetSql::cursorWhere(self::LIST_AT, 'id', $cursor, false);
        $base = ' FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?' . " AND list_at <> ''" . $cur['sql']
            . ' ORDER BY ev_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit)));
        $args = array_merge([flow_tenant_param(), $contactId], $cur['args']);
        $fullSql = 'SELECT id, ' . self::LIST_AT . ' AS ev_at, list_status, ' . $subject . ' AS subject, ' . $first . ' AS first_subject' . $base;
        $plainSql = 'SELECT id, ' . self::LIST_AT . ' AS ev_at, list_status' . $base;
        // Ämnet ur row_json kan saknas eller vara ogiltig JSON: faller tillbaka på en fråga utan det.
        foreach ([$fullSql, $plainSql] as $sql) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($args);

                return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
            } catch (Throwable) {
            }
        }

        return [];
    }

    /** @param list<array<string,mixed>> $rows @return array<string,int> */
    private static function countMap(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['contact_id']] = (int) $r['n'];
        }

        return $out;
    }

    private function mysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $args = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function backfillListContact(string $driver): void
    {
        if ($driver === 'mysql') {
            $this->pdo->prepare(
                'UPDATE inkorg_list SET contact_id = LEFT(JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')), 64)
                 WHERE tenant_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')) IS NOT NULL
                   AND JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')) <> \'\'
                   AND JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')) <> \'null\'
                   AND (contact_id = \'\' OR contact_id <> LEFT(JSON_UNQUOTE(JSON_EXTRACT(row_json, \'$.contact_id\')), 64))'
            )->execute([flow_tenant_param()]);
            if (class_exists('FlowPdoInkorgStore', false)) {
                FlowPdoInkorgStore::forgetViewPlanCounts();
            }

            return;
        }
        $this->pdo->prepare(
            'UPDATE inkorg_list SET contact_id = substr(json_extract(row_json, \'$.contact_id\'), 1, 64)
             WHERE tenant_id = ? AND json_extract(row_json, \'$.contact_id\') IS NOT NULL
               AND json_extract(row_json, \'$.contact_id\') <> \'\'
               AND json_extract(row_json, \'$.contact_id\') <> \'null\'
               AND (contact_id IS NULL OR contact_id = \'\' OR contact_id <> substr(json_extract(row_json, \'$.contact_id\'), 1, 64))'
        )->execute([flow_tenant_param()]);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
    }

    /** Fas 4: platshållaren `flow_list.tenant_id = ?` får flow_tenant_param() på sin plats hos anroparen. */
    public static function listJoinOnThread(): string
    {
        return ' LEFT JOIN inkorg_list flow_list ON flow_list.tenant_id = ? AND flow_list.id = b.id';
    }

    /** Fas 4: delfrågan har en egen platshållare `l.tenant_id = ?`. Anroparen lägger flow_tenant_param() sist i sina parametrar. */
    public static function closedListExclude(string $idExpr): string
    {
        return ' AND NOT EXISTS (SELECT 1 FROM inkorg_list l WHERE l.tenant_id = ? AND l.id = ' . $idExpr . ' AND l.list_status IN (\'closed\', \'deleted\'))';
    }

    /** @return list<array<string, mixed>> */
    public function allListRows(): array
    {
        return $this->all('SELECT id, company, contact_id, row_json, list_status FROM inkorg_list WHERE tenant_id = ?', [flow_tenant_param()]);
    }

    /** @return list<array<string, mixed>> */
    public function allThreadIdJson(): array
    {
        return $this->all('SELECT id, row_json FROM inkorg_threads WHERE tenant_id = ?', [flow_tenant_param()]);
    }

    public function listRowJson(string $id): mixed
    {
        $stmt = $this->pdo->prepare('SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn();
    }

    public function updateListCompany(string $id, string $company, string $json): void
    {
        $this->pdo->prepare('UPDATE inkorg_list SET company = ?, row_json = ? WHERE tenant_id = ? AND id = ?')->execute([$company, $json, flow_tenant_param(), $id]);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
    }

    /**
     * Tråd-id med updated_at >= $from, stigande, högst $cap.
     *
     * @return list<string>
     */
    public function idsUpdatedSince(string $from, int $cap): array
    {
        $stmt = $this->pdo->prepare(self::sqlIdsUpdatedSince($cap));
        $stmt->execute([flow_tenant_param(), $from]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Antal trådrader med updated_at strikt över $after. */
    public function countUpdatedAfter(string $after): int
    {
        $stmt = $this->pdo->prepare(self::SQL_COUNT_UPDATED_AFTER);
        $stmt->execute([flow_tenant_param(), $after]);

        return (int) $stmt->fetchColumn();
    }

    public function countListWhere(string $where, array $args): int
    {
        $tenantSql = 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND (' . $where . ')';
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute(array_merge([flow_tenant_param()], $args));

        return (int) $stmt->fetchColumn();
    }

    /** @param list<string> $companies */
    public function countOpenInCompanies(array $companies): int
    {
        $marks = implode(',', array_fill(0, count($companies), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND company IN (' . $marks . ") AND (list_status IS NULL OR list_status = '' OR list_status NOT IN ('closed', 'deleted'))"
        );
        $stmt->execute(array_merge([flow_tenant_param()], array_values($companies)));

        return (int) $stmt->fetchColumn();
    }

    /**
     * Översiktens kort: öppna ärenden och dina (se dashboard_stats_inkorg). Null vid fel eller saknad tabell.
     *
     * @return array{open:int,mine:int}|null
     */
    public function dashboardOpenCounts(string $meId): ?array
    {
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $open = "(list_status IS NULL OR list_status NOT IN ('closed', 'deleted', 'waiting_customer', 'waiting_supplier'))";
        $meId = mb_strtolower(str_replace(' ', '', trim($meId)));
        $params = [];
        $mine = '0';
        if ($meId !== '') {
            $valid = $mysql ? 'JSON_VALID(row_json)' : 'json_valid(row_json)';
            $json = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.assignee'))" : "json_extract(row_json, '$.assignee')";
            $mine = 'SUM(CASE WHEN ' . $open . ' AND CASE WHEN ' . $valid . " THEN LOWER(REPLACE(TRIM(COALESCE(" . $json . ", '')), ' ', '')) ELSE '' END = ? THEN 1 ELSE 0 END)";
            $params[] = $meId;
        }
        $row = $this->dashboardRow(
            'SELECT COALESCE(SUM(CASE WHEN ' . $open . ' THEN 1 ELSE 0 END), 0) AS n_open, COALESCE(' . $mine . ', 0) AS n_mine FROM inkorg_list WHERE tenant_id = ?',
            array_merge($params, [flow_tenant_param()])
        );

        return $row === null ? null : ['open' => $row['n_open'], 'mine' => $row['n_mine']];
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

    /**
     * Läge för flow_status: öppna listrader och rader med list_at från $sinceAt, nyast först.
     * Två avgränsade frågor, ingen skrivning. Returnerar högst $limit + 1 öppna rader så att
     * anroparen ser om taket nåddes.
     *
     * @return array{open: list<array<string, mixed>>, recent: list<array<string, mixed>>, waiting: array<string, int>}
     */
    public function flowStatusRows(string $sinceAt, int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        $cols = 'SELECT id, company, list_at, list_status, row_json FROM inkorg_list WHERE tenant_id = ?';
        $tenant = flow_tenant_param();
        // shortcut: full genomläsning av inkorg_list, indexen börjar på company. Lägg index (list_at) när
        // hooken körs på schema; schemaändring kräver Jonathans ja. $limit + 1 i båda frågorna visar taket.
        $open = $this->all(
            $cols . " AND (list_status IS NULL OR list_status NOT IN ('closed', 'deleted', 'waiting_customer', 'waiting_supplier')) ORDER BY list_at DESC" . flow_sql_limit_clause($limit + 1),
            [$tenant]
        );
        $recent = $this->all(
            $cols . ' AND list_at >= ? ORDER BY list_at DESC' . flow_sql_limit_clause($limit + 1),
            [$tenant, mb_substr($sinceAt, 0, 40)]
        );

        // Väntande tar inte plats under taket: de räknas för sig.
        $waiting = [];
        foreach ($this->all("SELECT list_status, COUNT(*) AS n FROM inkorg_list WHERE tenant_id = ? AND list_status IN ('waiting_customer', 'waiting_supplier') GROUP BY list_status", [$tenant]) as $w) {
            $waiting[(string) $w['list_status']] = (int) $w['n'];
        }

        return ['open' => $open, 'recent' => $recent, 'waiting' => $waiting];
    }

    /** @return list<array<string, mixed>> */
    public function idCompanyRows(): array
    {
        return $this->all('SELECT id, company FROM inkorg_list WHERE tenant_id = ?', [flow_tenant_param()]);
    }

    /** @return list<array<string, mixed>> */
    public function threadsWithQuoteMark(): array
    {
        return $this->all("SELECT id, row_json FROM inkorg_threads WHERE tenant_id = ? AND (row_json LIKE '%quote_sent%' OR row_json LIKE '%Offert (%')", [flow_tenant_param()]);
    }

    /** @param list<string> $ids @return list<array<string, mixed>> */
    public function listCompanyForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $tenantSql = 'SELECT id, company FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $place . ')';
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($ids)));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    public function listStatus(string $id): mixed
    {
        $stmt = $this->pdo->prepare('SELECT list_status FROM inkorg_list WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), mb_substr($id, 0, 191)]);

        return $stmt->fetchColumn();
    }

    /** @return list<string> */
    public function listIdsForContact(string $contactId): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?');
        $stmt->execute([flow_tenant_param(), $contactId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $out[] = (string) $id;
        }

        return $out;
    }

    /** @return list<string> */
    public function threadIdsForContactJson(string $contactId): array
    {
        $expr = $this->mysql()
            ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.contact_id')) = ?"
            : "json_extract(row_json, '$.contact_id') = ?";
        $tenantSql = 'SELECT id FROM inkorg_threads WHERE tenant_id = ? AND ' . $expr;
        $stmt = $this->pdo->prepare($tenantSql);
        $stmt->execute([flow_tenant_param(), $contactId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $out[] = (string) $id;
        }

        return $out;
    }

    /** @param list<string> $columns @return list<array<string, mixed>> */
    public function selectListColumns(array $columns): array
    {
        return $this->selectColumns('inkorg_list', $columns);
    }

    /** @param list<string> $columns @return list<array<string, mixed>> */
    public function selectThreadColumns(array $columns): array
    {
        return $this->selectColumns('inkorg_threads', $columns);
    }

    /** @param list<string> $columns @return list<array<string, mixed>> */
    private function selectColumns(string $table, array $columns): array
    {
        if ($table !== 'inkorg_list' && $table !== 'inkorg_threads') {
            return [];
        }
        $parts = [];
        foreach ($columns as $col) {
            if (is_string($col) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col) === 1) {
                $parts[] = $col;
            }
        }
        if ($parts === []) {
            return [];
        }
        $tenantSql = 'SELECT ' . implode(', ', $parts) . ' FROM ' . $table . ' WHERE tenant_id = ?';
        $rows = flow_tenant_query($this->pdo, $tenantSql)->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /** @param list<string> $select @return list<array<string, mixed>> */
    public function selectListIdent(array $select): array
    {
        $parts = [];
        foreach ($select as $col) {
            $col = (string) $col;
            if (function_exists('flow_contacts_link_backfill_ident')) {
                $parts[] = flow_contacts_link_backfill_ident($col);
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col) === 1) {
                $parts[] = $col;
            }
        }
        if ($parts === []) {
            return [];
        }
        return flow_tenant_query($this->pdo, 'SELECT ' . implode(', ', $parts) . ' FROM inkorg_list WHERE tenant_id = ?')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>>|null */
    public function rowsForContact(string $contactId): ?array
    {
        $mysql = $this->mysql();
        $json = static function (string $expr, string $path) use ($mysql): string {
            return $mysql
                ? "JSON_UNQUOTE(JSON_EXTRACT(" . $expr . ", '" . $path . "'))"
                : "json_extract(" . $expr . ", '" . $path . "')";
        };
        $sql = 'SELECT id, list_at, list_status, '
            . $json('row_json', '$.subject') . ' AS subject, '
            . $json('row_json', '$.first.subject') . ' AS first_subject '
            . 'FROM inkorg_list WHERE tenant_id = ? AND contact_id = ? ORDER BY list_at DESC, id DESC';
        try {
            return $this->all($sql, [flow_tenant_param(), $contactId]);
        } catch (Throwable) {
            try {
                return $this->all(
                    'SELECT id, list_at, list_status FROM inkorg_list WHERE tenant_id = ? AND contact_id = ? ORDER BY list_at DESC, id DESC',
                    [flow_tenant_param(), $contactId]
                );
            } catch (Throwable) {
                return [];
            }
        }
    }

    /**
     * Kontaktkortets Inkorg-modul: COUNT + första listfrågan som lyckas, LIMIT $cap. Null när COUNT eller alla listfrågor kastar (anroparen faller tillbaka på rowsForContact).
     *
     * @return array{total:int,rows:list<array<string,mixed>>}|null
     */
    public function moduleRowsForContact(string $contactId, int $cap, bool $mysql): ?array
    {
        $args = [flow_tenant_param(), $contactId];
        $countSql = 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?';
        $limit = ' ORDER BY list_at DESC, id DESC LIMIT ' . (int) $cap;
        $where = ' FROM inkorg_list WHERE tenant_id = ? AND contact_id = ?';
        $jsonSubject = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.subject'))" : "json_extract(row_json, '\$.subject')";
        $jsonFirst = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.first.subject'))" : "json_extract(row_json, '\$.first.subject')";
        $fullSql = 'SELECT id, list_at, list_status, ' . $jsonSubject . ' AS subject, ' . $jsonFirst . ' AS first_subject' . $where . $limit;
        $plainSql = 'SELECT id, list_at, list_status' . $where . $limit;
        try {
            $stmt = $this->pdo->prepare($countSql);
            $stmt->execute($args);
            $total = (int) $stmt->fetchColumn();
        } catch (Throwable) {
            return null;
        }
        foreach ([$fullSql, $plainSql] as $sql) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($args);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                return ['total' => $total, 'rows' => is_array($rows) ? $rows : []];
            } catch (Throwable) {
            }
        }

        return null;
    }

    /**
     * Trådar per kontakt (inkorg_list.contact_id), för offertkön som bor i QuoteRepository. Tenant-filter.
     *
     * @param list<string> $ids
     * @return array<string,list<string>> kontakt-id => tråd-id:n
     */
    public function threadIdsByContact(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, id FROM inkorg_list WHERE tenant_id = ? AND contact_id IN (' . $in . ')';
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']][] = (string) $r['id'];
        }

        return $out;
    }

    public function threadRowJson(string $id): mixed
    {
        $stmt = $this->pdo->prepare('SELECT row_json FROM inkorg_threads WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function threadStatusRow(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT row_json, status FROM inkorg_threads WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function threadExists(string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT id FROM inkorg_threads WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return (string) $stmt->fetchColumn() === $id;
    }

    /** @return list<string> */
    public function allThreadIds(): array
    {
        $out = [];
        foreach (flow_tenant_query($this->pdo, 'SELECT id FROM inkorg_threads WHERE tenant_id = ?') as $row) {
            $out[] = is_array($row) ? (string) ($row['id'] ?? '') : '';
        }

        return $out;
    }

    /**
     * Backfill av search_doc: nästa sida listrader efter $afterId (id-ordning).
     *
     * @return list<array{id:string,status:string,row_json:string}>
     */
    public function listRowsAfter(string $afterId, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, list_status AS status, row_json FROM inkorg_list WHERE tenant_id = ? AND id > ? ORDER BY id' . flow_sql_limit_clause($limit)
        );
        $stmt->execute([flow_tenant_param(), $afterId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function deleteById(string $id): void
    {
        $this->pdo->prepare('DELETE FROM inkorg_threads WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
    }

    public function insertThread(string $id, string $status, string $updatedAt, string $json): void
    {
        $this->pdo->prepare('INSERT INTO inkorg_threads (tenant_id, id, status, updated_at, row_json) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)')
            ->execute([$id, $status, $updatedAt, $json]);
    }

    public function countOpenList(): int
    {
        try {
            return (int) flow_tenant_query($this->pdo, "SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND list_status NOT IN ('closed', 'deleted')")->fetchColumn();
        } catch (Throwable) {
            return -1;
        }
    }

    public function countClosedList(): int
    {
        try {
            return (int) flow_tenant_query($this->pdo, "SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ? AND list_status IN ('closed', 'deleted')")->fetchColumn();
        } catch (Throwable) {
            return -1;
        }
    }

    /** @return array{ok:bool,n:int,error:string} */
    public function countReport(): array
    {
        try {
            $n = (int) flow_tenant_query($this->pdo, 'SELECT COUNT(*) FROM inkorg_threads WHERE tenant_id = ?')->fetchColumn();

            return ['ok' => true, 'n' => $n, 'error' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'n' => 0, 'error' => 'Tabellen gick inte att läsa.'];
        }
    }

    /** @return array{ok:bool,rows:list<array<string,mixed>>,error:string} */
    public function groupedCompanyStatusReport(): array
    {
        try {
            $stmt = flow_tenant_query($this->pdo, 'SELECT company, list_status, COUNT(*) AS n FROM inkorg_list WHERE tenant_id = ? GROUP BY company, list_status');
            $rows = [];
            foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rows[] = [
                    'company' => (string) ($row['company'] ?? ''),
                    'list_status' => (string) ($row['list_status'] ?? ''),
                    'n' => (int) ($row['n'] ?? 0),
                ];
            }

            return ['ok' => true, 'rows' => $rows, 'error' => ''];
        } catch (Throwable) {
            return ['ok' => false, 'rows' => [], 'error' => 'Tabellen gick inte att läsa.'];
        }
    }

    /** @return list<string> */
    public function contactIdsSince(string $since): array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT contact_id FROM inkorg_list WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> \'\' AND list_at >= ?');
            $stmt->execute([flow_tenant_param(), $since]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
                $out[] = (string) $value;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    public function putListEmailInJson(string $email, string $id): int
    {
        $sql = $this->mysql()
            ? "UPDATE inkorg_list SET row_json = JSON_SET(COALESCE(NULLIF(row_json, ''), '{}'), '$.customer_email', ?) WHERE tenant_id = ? AND id = ? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(COALESCE(NULLIF(row_json, ''), '{}'), '$.customer_email')), '') = ''"
            : "UPDATE inkorg_list SET row_json = json_set(COALESCE(NULLIF(row_json, ''), '{}'), '$.customer_email', ?) WHERE tenant_id = ? AND id = ? AND COALESCE(json_extract(COALESCE(NULLIF(row_json, ''), '{}'), '$.customer_email'), '') = ''";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$email, flow_tenant_param(), $id]);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }

        return $stmt->rowCount();
    }

    public function removeListEmailFromJson(string $id, string $email): void
    {
        $sql = $this->mysql()
            ? "UPDATE inkorg_list SET row_json = JSON_REMOVE(row_json, '$.customer_email') WHERE tenant_id = ? AND id = ? AND JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.customer_email')) = ?"
            : "UPDATE inkorg_list SET row_json = json_remove(row_json, '$.customer_email') WHERE tenant_id = ? AND id = ? AND json_extract(row_json, '$.customer_email') = ?";
        $this->pdo->prepare($sql)->execute([flow_tenant_param(), $id, $email]);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
    }

    public function replaceListJsonClearingEmail(string $json, string $id, string $beforeJson): void
    {
        $stmt = $this->pdo->prepare('UPDATE inkorg_list SET row_json = ?, customer_email = ? WHERE tenant_id = ? AND id = ? AND row_json = ?');
        $stmt->execute([$json, '', flow_tenant_param(), $id, $beforeJson]);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }
    }

    public function restoreListJsonAndEmail(string $json, string $emailBefore, string $id, string $raw): int
    {
        $stmt = $this->pdo->prepare('UPDATE inkorg_list SET row_json = ?, customer_email = ? WHERE tenant_id = ? AND id = ? AND row_json = ? AND customer_email = ?');
        $stmt->execute([$json, $emailBefore, flow_tenant_param(), $id, $raw, '']);
        if (class_exists('FlowPdoInkorgStore', false)) {
            FlowPdoInkorgStore::forgetViewPlanCounts();
        }

        return $stmt->rowCount();
    }

    /**
     * Kundkortet: kontaktens ärenden (id, list_at, list_status, row_json), nyast först. Null när tabellen inte går att läsa.
     *
     * @return list<array<string, mixed>>|null
     */
    public function listRowsForContact(int|string $tenant, string $contactId): ?array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT id, list_at, list_status, row_json FROM inkorg_list WHERE tenant_id = ? AND contact_id = ? ORDER BY list_at DESC, id DESC');
            $stmt->execute([$tenant, $contactId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return is_array($rows) ? $rows : [];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Ärenden som en affär pekar på (deal_links). Tenant först och bundna id. Med $contactId måste ärendet ha just den kontakten
     * (kontrollen vid koppling); utan visas redan godkända kopplingar även om affärens kontakt bytts. Läsning, fel ger tomt.
     *
     * @param list<string> $ids
     * @return list<array<string,mixed>> id, list_at, list_status, contact_id, subject, first_subject
     */
    public function rowsForDealLinks(array $ids, ?string $contactId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn (string $v): bool => $v !== '')));
        if ($ids === []) {
            return [];
        }
        $mysql = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $in = implode(',', array_fill(0, count($ids), '?'));
        $where = ' FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $in . ')' . ($contactId !== null ? ' AND contact_id = ?' : '');
        $args = array_merge([flow_tenant_param()], $ids, $contactId !== null ? [$contactId] : []);
        $jsonSubject = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.subject'))" : "json_extract(row_json, '\$.subject')";
        $jsonFirst = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(row_json, '\$.first.subject'))" : "json_extract(row_json, '\$.first.subject')";
        foreach (['SELECT id, list_at, list_status, contact_id, ' . $jsonSubject . ' AS subject, ' . $jsonFirst . ' AS first_subject', 'SELECT id, list_at, list_status, contact_id'] as $select) {
            try {
                $sql = $select . $where;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($args);

                return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
            } catch (Throwable) {
            }
        }

        return [];
    }


    /**
     * List-id:n (denna kund) vars kontakt matchar sökordet. Kastar vidare vid fel.
     *
     * @return list<string>
     */
    public function listIdsByContactSearch(string $q, int $limit): array
    {
        $isMysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $sql = 'SELECT id FROM inkorg_list WHERE tenant_id = ? AND ' . ContactRepository::inboxListSearchExistsSql($isMysql)
            . ' LIMIT ' . max(1, $limit);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), flow_tenant_param(), $q, $q, $q]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}

function flow_inbox_threads(PDO $pdo): ThreadRepository
{
    return new ThreadRepository($pdo);
}

/** Fas 4: anroparen lägger till ett WHERE med `tenant_id = ?` (companySql eller viewPlanWhere har det). */
function flow_inbox_list_count_sql(): string
{
    return 'SELECT COUNT(*) FROM inkorg_list';
}

/** Fas 4: anroparen lägger till ett WHERE med `tenant_id = ?` (companySql eller viewPlanWhere har det). */
function flow_inbox_list_id_sql(): string
{
    return 'SELECT id FROM inkorg_list';
}

/** Omskrivningen av id-listan (bara mätning, hook inbox.aggregate_explain): inre SELECT på täckande indexet, yttre slår upp list_at via PK. Egen tenant_id = ? i båda. */
function flow_inbox_list_id_rewrite_sql(string $hint, string $where, int $limit, int $offset): string
{
    $sql = 'SELECT l.id FROM inkorg_list l JOIN (SELECT tenant_id, id FROM inkorg_list@H@ WHERE tenant_id = ? AND (' . $where
        . ')) w ON w.tenant_id = l.tenant_id AND w.id = l.id WHERE l.tenant_id = ? ORDER BY l.list_at DESC, l.id DESC LIMIT '
        . max(0, $limit) . ' OFFSET ' . max(0, $offset);

    return str_replace('@H@', $hint, $sql);
}

function flow_inbox_list_from_where_sql(): string
{
    return ' FROM inkorg_list WHERE ';
}

/** Fas 4: första parametern är flow_tenant_param(), sedan id:na. */
function flow_inbox_list_row_json_in_sql(string $marks): string
{
    return 'SELECT id, row_json FROM inkorg_list WHERE tenant_id = ? AND id IN (' . $marks . ')';
}

function flow_inbox_list_count(PDO $pdo): int
{
    return (int) flow_tenant_query($pdo, 'SELECT COUNT(*) FROM inkorg_list WHERE tenant_id = ?')->fetchColumn();
}

function flow_inbox_list_row_json(PDO $pdo, string $id): ?string
{
    $stmt = $pdo->prepare('SELECT row_json FROM inkorg_list WHERE tenant_id = ? AND id = ?');
    $stmt->execute([flow_tenant_param(), $id]);
    $raw = $stmt->fetchColumn();

    return is_string($raw) && $raw !== '' ? $raw : null;
}

function flow_inbox_list_status(PDO $pdo, string $id): ?string
{
    $id = mb_substr(trim($id), 0, 191);
    if ($id === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT list_status FROM inkorg_list WHERE tenant_id = ? AND id = ?');
    $stmt->execute([flow_tenant_param(), $id]);
    $raw = $stmt->fetchColumn();
    if ($raw === false || $raw === null) {
        return null;
    }

    return (string) $raw;
}
