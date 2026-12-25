<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/ThreadRepository.php';
require_once __DIR__ . '/MessageRepository.php';
require_once __DIR__ . '/RestRepository.php';

/**
 * Inkorgens samlade datalager: trådar, lista och vyräkning.
 * Bricka och lista använder viewPlanWhere. src/inkorg_store.php laddar klassen
 * och behåller de gamla funktionsnamnen.
 */

final class FlowPdoInkorgStore
{
    use InboxThreadSql;
    use InboxMessageSql;

    private bool $reopen = false;

    /** Ett omförsök pågår. Nästa sats får inte öppna en tredje anslutning. */
    private int $goneRetry = 0;

    /** Kolumnen contact_id finns och får användas. Sidan skapar den inte. */
    private bool $listContactReady = false;

    /** null följer flaggan. true eller false tvingar kökolumnerna. */
    private ?bool $jsonColsOverride = null;

    /** null följer sökflaggan. true eller false tvingar search_text. */
    private ?bool $searchColsOverride = null;

    /** Kötal per bolag och person. Töms när en listrad skrivs. */
    private array $queueCountCache = [];

    /** Ogiltig JSON dök upp efter proben. Nästa försök använder JSON_VALID. */
    private bool $jsonGuardForce = false;

    private ?bool $jsonValidMemo = null;

    private ?string $jsonValidRev = null;

    /**
     * Räkningar i den här processen. Nyckeln är md5 av SQL plus argument.
     * En int är countViewPlan, en lista är countViewPlans.
     *
     * @var array<string, int|list<int>>
     */
    private static array $planCountMemo = [];

    public function __construct(private ?PDO $pdo)
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $driver = $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_inkorg_tables($this->pdo(), $driver);
        // De genererade kolumnerna skapas av migreringssteget (flow_ensure_inkorg_list_gen_cols), inte här.
        if (flow_inkorg_search_cols_flag() && function_exists('flow_inkorg_ensure_list_search_text')) {
            flow_inkorg_ensure_list_search_text($this->pdo(), $driver);
        }
    }

    public function disconnect(): void
    {
        if ($this->pdo instanceof PDO && function_exists('flow_pdo_rollback_quiet')) {
            flow_pdo_rollback_quiet($this->pdo);
        }
        $this->pdo = null;
    }

    public function hasPdo(): bool
    {
        return $this->pdo instanceof PDO;
    }

    public function holdsPdo(PDO $pdo): bool
    {
        return $this->pdo === $pdo;
    }

    public function adoptPdo(PDO $pdo): void
    {
        $this->pdo = $pdo;
        $this->reopen = false;
        $this->ensureUtf8mb4($pdo);
    }

    /** Ny anslutning ska läsa och skriva utf8mb4. Sqlite hoppas över. */
    private function ensureUtf8mb4(PDO $pdo): void
    {
        try {
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $sql = function_exists('flow_pdo_mysql_names_sql')
            ? flow_pdo_mysql_names_sql()
            : 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci';
        try {
            $pdo->exec($sql);
        } catch (Throwable) {
        }
    }

    /**
     * 2006/2013: byt anslutning, sätt utf8mb4, kör samma sats en gång till.
     * Öppen transaktion lämnas åt flow_pdo_transaction. Har hjälparen redan
     * bytt anslutning kastas felet vidare så satsen inte körs en tredje gång.
     * Skrivning är idempotent på id (message-id-hash eller tråd-id).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function trySql(callable $fn): mixed
    {
        if ($this->goneRetry > 0) {
            return $fn();
        }
        $before = $this->pdo;
        try {
            return $fn();
        } catch (PDOException $e) {
            if (!function_exists('flow_pdo_mysql_gone') || !flow_pdo_mysql_gone($e)) {
                throw $e;
            }
            $dead = $before instanceof PDO ? $before : $this->pdo;
            if ($this->pdo !== $before) {
                throw $e;
            }
            if ($dead instanceof PDO && function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($dead)) {
                throw $e;
            }
            $known = $dead instanceof PDO && function_exists('flow_pdo_replaced') ? flow_pdo_replaced($dead) : null;
            if ($known instanceof PDO) {
                $this->adoptPdo($known);
                throw $e;
            }
            $this->goneRetry++;
            flow_inkorg_trace_event('store.sql_gone_retry', $e);
            try {
                try {
                    $this->reconnectAfterGone();
                } catch (Throwable $re) {
                    flow_inkorg_trace_event('store.reconnect_catch', $re);
                }
                return $fn();
            } catch (PDOException $again) {
                if (function_exists('flow_pdo_mysql_gone') && flow_pdo_mysql_gone($again) && function_exists('flow_pdo_log_gone')) {
                    flow_pdo_log_gone($again, 'inkorg');
                }
                throw $again;
            } finally {
                $this->goneRetry--;
            }
        }
    }

    private function reconnectAfterGone(): void
    {
        $dead = $this->pdo;
        $fresh = null;
        if ($dead instanceof PDO && function_exists('flow_pdo_replace')) {
            try {
                $fresh = flow_pdo_replace($dead);
            } catch (Throwable) {
                $fresh = null;
            }
        }
        if (!$fresh instanceof PDO) {
            $this->disconnect();
            $fresh = $this->pdo();
        }
        $this->adoptPdo($fresh);
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        if ($this->reopen) {
            throw new RuntimeException('Databasen är inte öppen.');
        }
        $this->reopen = true;
        try {
            $this->pdo = flow_pdo_store_connect();
        } finally {
            $this->reopen = false;
        }

        return $this->pdo;
    }

    /** Finns inkorg_list.customer_email kvar? contacts.drop_customer_fields kan ta bort den. */
    private function listEmailColumn(): bool
    {
        return !function_exists('flow_copy_column_present') || flow_copy_column_present($this->pdo(), 'inkorg_list', 'customer_email');
    }

    /** Uttryck för trådens e-post: kolumnen, eller row_json.customer_email när kolumnen är borta. */
    private function listEmailExpr(string $alias = ''): string
    {
        $p = $alias === '' ? '' : $alias . '.';
        if ($this->listEmailColumn()) {
            return $p . 'customer_email';
        }
        if ($this->useGenCols()) {
            return $p . $this->jsonCol('json_email');
        }

        return $this->isMysql()
            ? "LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(" . $p . "row_json, '$.customer_email')), ''))"
            : "lower(COALESCE(json_extract(" . $p . "row_json, '$.customer_email'), ''))";
    }

    /** SELECT-del: kolumnen, eller uttrycket AS customer_email. */
    private function listEmailSelect(): string
    {
        return $this->listEmailColumn() ? 'customer_email' : $this->listEmailExpr() . ' AS customer_email';
    }

    private function isMysql(): bool
    {
        return $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function setJsonColsOverride(?bool $on): void
    {
        $this->jsonColsOverride = $on;
    }

    public function useJsonCols(): bool
    {
        if ($this->jsonColsOverride === false) {
            return false;
        }
        $want = $this->jsonColsOverride === true || (function_exists('flow_inkorg_json_cols_flag') && flow_inkorg_json_cols_flag());
        if (!$want) {
            return false;
        }

        return function_exists('flow_inkorg_list_json_cols_ready') && flow_inkorg_list_json_cols_ready($this->pdo());
    }

    /** list_open, hs_import och json_email (migreringen flow_ensure_inkorg_list_gen_cols). Cachad kontroll, ingen fråga mot schemat per GET. */
    public function useGenCols(): bool
    {
        if ($this->jsonColsOverride === false) {
            return false;
        }
        $want = $this->jsonColsOverride === true || (function_exists('flow_inkorg_json_cols_flag') && flow_inkorg_json_cols_flag());

        return $want && function_exists('flow_inkorg_list_gen_cols_ready') && flow_inkorg_list_gen_cols_ready($this->pdo());
    }

    /**
     * plan_type, plan_park, plan_closed och plan_flags (migreringen flow_ensure_inkorg_list_plan_cols). Kräver de genererade
     * kolumnerna från useGenCols (list_open, hs_import) som täckande indexet också bygger på. Av när inget annat gäller.
     */
    public function usePlanCols(): bool
    {
        if ($this->jsonColsOverride === false) {
            return false;
        }

        return $this->useGenCols() && function_exists('flow_inkorg_list_plan_cols_ready') && flow_inkorg_list_plan_cols_ready($this->pdo());
    }

    /** v2: plan_offer_l, plan_offer_o, plan_tagtxt (flaggan inkorg_list_plan_cols_v2). Av: planerna läser offerten ur JSON. */
    public function usePlanOfferCols(): bool
    {
        return $this->usePlanCols() && function_exists('flow_inkorg_list_plan_offer_ready') && flow_inkorg_list_plan_offer_ready($this->pdo());
    }

    /**
     * Söktextkolumnen. Bara FLOW_INKORG_SEARCH_COLS, inte köflaggan.
     * Saknas kolumnen är svaret falskt och sökningen stannar på JSON.
     */
    public function useSearchText(): bool
    {
        if ($this->searchColsOverride === false) {
            return false;
        }
        $want = $this->searchColsOverride === true || (function_exists('flow_inkorg_search_cols_flag') && flow_inkorg_search_cols_flag());
        if (!$want) {
            return false;
        }

        return function_exists('flow_inkorg_list_search_text_ready') && flow_inkorg_list_search_text_ready($this->pdo());
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withJsonColsFallback(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            if (!$this->useJsonCols() && !$this->useGenCols() && !$this->usePlanCols()) {
                throw $e;
            }
            if (function_exists('flow_inkorg_list_json_cols_forget')) {
                flow_inkorg_list_json_cols_forget($this->pdo());
            }
            if (function_exists('flow_inkorg_list_gen_cols_forget')) {
                flow_inkorg_list_gen_cols_forget($this->pdo());
            }
            if (function_exists('flow_inkorg_list_plan_cols_forget')) {
                flow_inkorg_list_plan_cols_forget($this->pdo());
            }
            if (function_exists('flow_inkorg_list_plan_offer_forget')) {
                flow_inkorg_list_plan_offer_forget($this->pdo());
            }
            $prev = $this->jsonColsOverride;
            $this->jsonColsOverride = false;
            try {
                return $fn();
            } finally {
                $this->jsonColsOverride = $prev;
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withSearchTextFallback(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            if (!$this->useSearchText() || stripos($e->getMessage(), 'search_text') === false) {
                throw $e;
            }
            if (function_exists('flow_inkorg_list_search_text_forget')) {
                flow_inkorg_list_search_text_forget($this->pdo());
            }
            $prev = $this->searchColsOverride;
            $this->searchColsOverride = false;
            try {
                return $fn();
            } finally {
                $this->searchColsOverride = $prev;
            }
        }
    }

    private function jsonCol(string $name): string
    {
        return $this->isMysql() ? '`' . $name . '`' : $name;
    }

    /** Vyplanens genererade kolumn (plan_*). Anropas bara när usePlanCols() är sant. */
    private function planCol(string $name): string
    {
        return $this->jsonCol($name);
    }

    private function jsonStatusExpr(): string
    {
        return $this->useJsonCols() ? $this->jsonCol('status') : $this->jsonScalar('$.status');
    }

    private function jsonAssigneeExpr(): string
    {
        return $this->useJsonCols() ? $this->jsonCol('assignee') : $this->jsonScalar('$.assignee');
    }

    /** @param array<string,mixed> $dbRow */
    private function decodeRow(array $dbRow): ?array
    {
        $raw = $dbRow['row_json'] ?? '';
        $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (is_string($data)) {
            $again = json_decode($data, true);
            if (is_array($again)) {
                $data = $again;
            }
        }
        if (!is_array($data)) {
            $data = $this->listStub($dbRow);
        }
        if (!is_array($data)) {
            return null;
        }

        return $this->applyListColumns($data, $dbRow);
    }

    /**
     * Kolumnerna är det sidan räknar när row_json saknas eller är dubbelkodad.
     *
     * @param array<string,mixed> $dbRow
     * @return array<string,mixed>|null
     */
    private function listStub(array $dbRow): ?array
    {
        $id = trim((string) ($dbRow['id'] ?? ''));
        $status = trim((string) ($dbRow['list_status'] ?? ''));
        $company = trim((string) ($dbRow['company'] ?? ''));
        if ($id === '' && $status === '' && $company === '') {
            return null;
        }

        return [
            'id' => $id,
            'company' => $company,
            'status' => $status === '' ? 'open' : $status,
            'deleted' => $status === 'deleted',
            'updated_at' => (string) ($dbRow['list_at'] ?? ''),
            'customer_email' => (string) ($dbRow['customer_email'] ?? ''),
            'tags' => [],
            'labels' => [],
        ];
    }

    /**
     * list_status open är Öppen även när JSON säger stängd, raderad eller saknar status.
     * JSON-status open lämnas, även när kolumnen säger stängd.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $dbRow
     * @return array<string,mixed>
     */
    private function applyListColumns(array $data, array $dbRow): array
    {
        $id = trim((string) ($dbRow['id'] ?? ''));
        if ($id !== '' && trim((string) ($data['id'] ?? '')) === '') {
            $data['id'] = $id;
        }
        $company = trim((string) ($dbRow['company'] ?? ''));
        if ($company !== '' && trim((string) ($data['company'] ?? '')) === '') {
            $data['company'] = $company;
        }
        $at = trim((string) ($dbRow['list_at'] ?? ''));
        if ($at !== '' && trim((string) ($data['updated_at'] ?? '')) === '') {
            $data['updated_at'] = $at;
        }
        $email = trim((string) ($dbRow['customer_email'] ?? ''));
        $contactId = trim((string) ($data['contact_id'] ?? $dbRow['contact_id'] ?? ''));
        // Länkad tråd: inget kontaktmejl läses in här. customer_email lämnas som tråden har den
        // (flow_lead_send_recipient läser den). Skärmen visar kontakten via contact_id
        // (inkorg_fast.php flow_inkorg_fast_list_row tar bort kundfälten på länkade trådar).
        $linkedRow = array_key_exists('customer_email', $dbRow) && $contactId !== '';
        if (!$linkedRow && $email !== '' && trim((string) ($data['customer_email'] ?? '')) === '') {
            $data['customer_email'] = $email;
        }
        if (!array_key_exists('list_status', $dbRow)) {
            return $data;
        }
        $status = trim((string) $dbRow['list_status']);
        $json = trim((string) ($data['status'] ?? ''));
        if ($status === 'deleted') {
            $data['deleted'] = true;
            if ($json === '') {
                $data['status'] = 'closed';
            }

            return $data;
        }
        // Kolumnen är inte raderad. list_status open är Öppen även när JSON säger stängd eller raderad.
        $data['deleted'] = false;
        if ($json === 'open' || $status === 'open') {
            $data['status'] = 'open';

            return $data;
        }
        if (in_array($status, ['waiting_customer', 'waiting_supplier'], true) && ($json === '' || $json === 'closed' || $json === 'deleted')) {
            $data['status'] = $status;
        } elseif ($status === 'closed' && $json === '') {
            $data['status'] = 'closed';
        }

        return $data;
    }

    /** Monoton räknare. MAX(updated_at) saknar bråkdelar, så två skrivningar samma sekund annars ger samma fingerprint. */
    private function writeRev(): string
    {
        try {
            $pdo = $this->pdo();
            $driver = $this->isMysql() ? 'mysql' : 'sqlite';
            $raw = function_exists('flow_settings_value') ? (string) (flow_settings_value($pdo, $driver, flow_tenant_settings_key('inkorg_write_rev')) ?? '0') : '0';

            return (string) (int) $raw;
        } catch (Throwable) {
            return '0';
        }
    }

    private function bumpWriteRev(): void
    {
        try {
            $pdo = $this->pdo();
            $driver = $this->isMysql() ? 'mysql' : 'sqlite';
            if ($driver === 'mysql') {
                $sql = 'INSERT INTO settings (`key`, value) VALUES (?, \'1\') ON DUPLICATE KEY UPDATE value = CAST(value AS UNSIGNED) + 1';
            } else {
                $sql = 'INSERT INTO settings ("key", value) VALUES (?, \'1\') ON CONFLICT("key") DO UPDATE SET value = CAST(value AS INTEGER) + 1';
            }
            $pdo->prepare($sql)->execute([flow_tenant_settings_key('inkorg_write_rev')]); // per kund: en kunds skrivning ändrar inte en annans fingerprint
            unset($GLOBALS['_FLOW_IX_MSG_REV'], $GLOBALS['_FLOW_IX_THR_REV']);
            if (function_exists('flow_settings_cache_forget')) {
                flow_settings_cache_forget($pdo, $driver, flow_tenant_settings_key('inkorg_write_rev'));
            }
        } catch (Throwable) {
        }
    }

    /** Listans fingerprint: COUNT, MAX(received_at) och MAX(updated_at) på mejl, COUNT och MAX(updated_at) på trådar. Inte filens mtime. */
    public function listFingerprint(): string
    {
        return 'sql|' . $this->messagesRevision() . '|sql|' . $this->threadsRevision();
    }

    /** @param callable(): mixed $fn */
    private function transaction(callable $fn): mixed
    {
        $this->noteStampBefore();
        if (!flow_pdo_tx_busy($this->pdo()) && function_exists('flow_inkorg_side_ensure')) {
            flow_inkorg_side_ensure($this->pdo());
        }

        return flow_pdo_transaction($this->pdo(), static function () use ($fn): mixed {
            return $fn();
        });
    }

    /** @param callable(array{messages:list<array<string,mixed>>}|null): array{0:mixed,1:?array{messages:list<array<string,mixed>>}} $fn */
    public function lockedMessages(callable $fn): mixed
    {
        $threads = [];
        $out = $this->ownTouches(function () use ($fn, &$threads): mixed {
            return $this->transaction(function () use ($fn, &$threads): mixed {
                $loaded = $this->listMessages();
                $before = [];
                foreach ($loaded as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = mb_substr(trim((string) ($row['id'] ?? '')), 0, 191);
                    if ($id === '') {
                        continue;
                    }
                    $before[$id] = [
                        'canon' => $this->rowCanon($row),
                        'thread_id' => (string) (flow_inkorg_message_index_fields($row)['thread_id'] ?? ''),
                    ];
                }
                $doc = ['messages' => $loaded];
                [$result, $new] = $fn($doc);
                if ($new !== null && is_array($new)) {
                    $messages = is_array($new['messages'] ?? null) ? $new['messages'] : [];
                    $threads = $this->applyMessageDiff($before, $messages);
                }

                return $result;
            });
        });
        $this->refreshTouchedThreads($threads);

        return $out;
    }

    /** @param callable(array{threads:array<string,array<string,mixed>>}|null): array{0:mixed,1:?array{threads:array<string,array<string,mixed>>}} $fn */
    public function lockedThreads(callable $fn): mixed
    {
        $touched = [];
        $out = $this->ownTouches(function () use ($fn, &$touched): mixed {
            return $this->transaction(function () use ($fn, &$touched): mixed {
                $loaded = $this->threadsMap();
                $before = [];
                foreach ($loaded as $id => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $tid = mb_substr(trim((string) $id), 0, 191);
                    if ($tid === '') {
                        continue;
                    }
                    $before[$tid] = ['canon' => $this->rowCanon($row)];
                }
                $doc = ['threads' => $loaded];
                [$result, $new] = $fn($doc);
                if ($new !== null && is_array($new)) {
                    $threads = is_array($new['threads'] ?? null) ? $new['threads'] : [];
                    $touched = $this->applyThreadDiff($before, $threads);
                }

                return $result;
            });
        });
        $this->refreshTouchedThreads($touched);

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function rowCanon(array $row): string
    {
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '';
    }

    private function noteInkorgTouch(string $kind, string $id): void
    {
        if (!isset($GLOBALS['_FLOW_INKORG_SQL_TOUCHES']) || !is_array($GLOBALS['_FLOW_INKORG_SQL_TOUCHES'])) {
            return;
        }
        $GLOBALS['_FLOW_INKORG_SQL_TOUCHES'][] = $kind . ':' . $id;
    }

    /** @param list<string> $ids */
    private function refreshTouchedThreads(array $ids): void
    {
        if ($ids === [] || !function_exists('flow_inkorg_sql_refresh_thread')) {
            return;
        }
        foreach (array_values(array_unique($ids)) as $tid) {
            $tid = trim((string) $tid);
            if ($tid === '') {
                continue;
            }
            try {
                $this->touchListThread($tid);
            } catch (Throwable) {
            }
        }
    }

    /**
     * UPSERT bara rader vars kanon ändrats. DELETE bara id som försvann.
     * Liststämpeln lämnas. Berörda trådar fräschas efter commit.
     *
     * @param array<string, array{canon:string, thread_id:string}> $before
     * @param list<array<string, mixed>> $messages
     * @return list<string>
     */
    private function applyMessageDiff(array $before, array $messages): array
    {
        $after = [];
        foreach ($messages as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = mb_substr(trim((string) ($row['id'] ?? '')), 0, 191);
            if ($id === '') {
                continue;
            }
            $after[$id] = $row;
        }
        $threads = [];
        foreach ($after as $id => $row) {
            $canon = $this->rowCanon($row);
            $tid = (string) (flow_inkorg_message_index_fields($row)['thread_id'] ?? '');
            $prev = $before[$id] ?? null;
            if (!is_array($prev) || (string) ($prev['canon'] ?? '') !== $canon) {
                $this->upsertMessage($id, $row);
                $this->noteInkorgTouch('message', $id);
                if ($tid !== '') {
                    $threads[] = $tid;
                }
                $oldTid = is_array($prev) ? (string) ($prev['thread_id'] ?? '') : '';
                if ($oldTid !== '' && $oldTid !== $tid) {
                    $threads[] = $oldTid;
                }
            }
        }
        foreach ($before as $id => $prev) {
            if (isset($after[$id])) {
                continue;
            }
            $this->deleteMessage((string) $id);
            $this->noteInkorgTouch('message', (string) $id);
            $oldTid = (string) ($prev['thread_id'] ?? '');
            if ($oldTid !== '') {
                $threads[] = $oldTid;
            }
        }

        return $threads;
    }

    /**
     * @param array<string, array{canon:string}> $before
     * @param array<string, array<string, mixed>> $threads
     * @return list<string>
     */
    private function applyThreadDiff(array $before, array $threads): array
    {
        $after = [];
        foreach ($threads as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = mb_substr(trim((string) $id), 0, 191);
            if ($tid === '') {
                continue;
            }
            $after[$tid] = $row;
        }
        $touched = [];
        foreach ($after as $tid => $row) {
            $prev = $before[$tid]['canon'] ?? null;
            if ($prev !== $this->rowCanon($row)) {
                $this->upsertThread((string) $tid, $row);
                $this->noteInkorgTouch('thread', (string) $tid);
                $touched[] = (string) $tid;
            }
        }
        foreach ($before as $tid => $_prev) {
            if (isset($after[$tid])) {
                continue;
            }
            if ((int) ($GLOBALS['_FLOW_THREAD_DELETE_LOCK'] ?? 0) !== 1) {
                throw new RuntimeException('Ärendet kan bara raderas via Radera.');
            }
            $this->deleteThread((string) $tid);
            $this->noteInkorgTouch('thread', (string) $tid);
            $touched[] = (string) $tid;
        }

        return $touched;
    }

    public function deleteThread(string $id): void
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return;
        }
        $this->trySql(function () use ($id): void {
            if (!function_exists('flow_thread_sql_delete')) {
                require_once __DIR__ . '/restore_entities.php';
            }
            flow_thread_sql_delete($this->pdo(), $id);
            $this->bumpWriteRev();
        });
    }

    /** @param array<string,array<string,mixed>> $threads */
    public function replaceThreads(array $threads): void
    {
        $this->clearListStamp();
        foreach ($threads as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = trim((string) $id);
            if ($tid === '') {
                continue;
            }
            $this->upsertThread($tid, $row);
        }
    }

    /** @param list<array<string,mixed>> $messages */
    public function upsertMessageBatch(array $messages): int
    {
        $n = 0;
        foreach ($messages as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $this->upsertMessage($id, $row);
            $n++;
        }
        return $n;
    }

    /** @param array<string,array<string,mixed>> $threads */
    public function upsertThreadBatch(array $threads): int
    {
        $n = 0;
        foreach ($threads as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = trim((string) $id);
            if ($tid === '') {
                continue;
            }
            $this->upsertThread($tid, $row);
            $n++;
        }
        return $n;
    }

    /**
     * Purge får inte radera trådar, mejl eller kontakter.
     * Anropet finns kvar så migreringen kan fråga, och svaret är alltid 0.
     *
     * @param list<string> $keep
     */
    public function purgeMissing(string $table, array $keep): int
    {
        unset($table, $keep);

        return 0;
    }

    /** @param callable(array<string,mixed>): array<string,mixed> $fn */
    public function updateThread(string $id, callable $fn): array
    {
        $id = mb_substr(trim($id), 0, 191);
        $next = $this->ownTouches(function () use ($id, $fn): array {
            return $this->transaction(function () use ($id, $fn): array {
                $cur = $this->threadsByIds([$id])[$id] ?? null;
                if (!is_array($cur)) {
                    $cur = $this->listRow($id);
                }
                if (!is_array($cur)) {
                    $cur = ['status' => 'open', 'tags' => []];
                }
                $next = $fn($cur);
                if (!is_array($next)) {
                    $next = $cur;
                }
                $relinkUndo = !empty($GLOBALS['_FLOW_INKORG_RELINK_UNDO']);
                $offerClose = !empty($GLOBALS['_FLOW_OFFER_CLOSE']);
                // Spärrarna gäller bara när skrivningen tar bort ett redan satt contact_id.
                // En tråd utan kontakt ska alltid gå att stänga, slänga, läsa och tilldela.
                $hadContact = trim((string) ($cur['contact_id'] ?? '')) !== '';
                if (!$relinkUndo && !$offerClose && $hadContact
                    && function_exists('flow_contacts_strict_active') && flow_contacts_strict_active()
                    && (string) ($next['status'] ?? '') === 'closed'
                    && trim((string) ($next['contact_id'] ?? '')) === ''
                    && function_exists('flow_contacts_strict_inbox_has_reminder')
                    && flow_contacts_strict_inbox_has_reminder($id)
                ) {
                    throw new InvalidArgumentException(flow_contacts_strict_link_message('inbox'));
                }
                if (!$relinkUndo && function_exists('flow_contacts_strict_inbox_adopt')) {
                    $next = flow_contacts_strict_inbox_adopt($id, $next);
                }
                if ($hadContact && function_exists('flow_contacts_strict_assert_inbox')) {
                    $check = $next;
                    $check['id'] = $id;
                    flow_contacts_strict_assert_inbox($check);
                }
                $this->upsertThread($id, $next);
                unset($GLOBALS['_FLOW_INKORG_META'], $GLOBALS['_FLOW_INKORG_META_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);

                return $next;
            });
        });

        if (!is_array($next)) {
            throw new RuntimeException('Inkorgen kan inte sparas.');
        }
        $this->listTouched = false;
        try {
            $this->listTouched = $this->touchListThread($id);
        } catch (Throwable) {
        }

        return $next;
    }

    /**
     * Flera mejl- och trådskrivningar i en transaktion (sammanslagning och återställning av ärenden).
     * $fn skriver med upsertMessage/upsertThread/deleteMessage och returnerar berörda tråd-id; allt rullas tillbaka vid kast.
     * Listraderna för tråd-id:na byggs om efter commit, som i updateMessage.
     *
     * @param callable(): list<string> $fn
     */
    public function writeAtomic(callable $fn): void
    {
        $tids = [];
        $this->ownTouches(function () use ($fn, &$tids): mixed {
            return $this->transaction(function () use ($fn, &$tids): mixed {
                $tids = $fn();
                unset($GLOBALS['_FLOW_INKORG_MSGS'], $GLOBALS['_FLOW_INKORG_MSGS_FP'], $GLOBALS['_FLOW_INKORG_META'], $GLOBALS['_FLOW_INKORG_META_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT']);

                return null;
            });
        });
        $this->refreshTouchedThreads($tids);
    }

    /** Sant när senaste updateThread redan byggde om trådens listrad (flow_inkorg_thread_write hoppar då över en andra, identisk ombyggnad). */
    public function listTouchedByUpdate(): bool
    {
        return $this->listTouched;
    }

    /**
     * Ett mejl. lockedMessages läser hela inkorg_messages.
     *
     * @param callable(array<string,mixed>): array<string,mixed> $fn
     * @return array<string,mixed>|null
     */
    public function updateMessage(string $id, callable $fn): ?array
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return null;
        }
        $tids = [];
        $next = $this->ownTouches(function () use ($id, $fn, &$tids): ?array {
            return $this->transaction(function () use ($id, $fn, &$tids): ?array {
                $cur = $this->messagesByIds([$id])[$id] ?? null;
                if (!is_array($cur)) {
                    return null;
                }
                $mut = $fn($cur);
                if (!is_array($mut)) {
                    $mut = $cur;
                }
                if ($this->rowCanon($mut) !== $this->rowCanon($cur)) {
                    $this->upsertMessage($id, $mut);
                    $this->noteInkorgTouch('message', $id);
                    // Trådens listrad och stämpeln rättas efter commit (upsertMessage hoppar över dem inne i transaktionen).
                    $tids = [(string) (flow_inkorg_message_index_fields($mut)['thread_id'] ?? ''), (string) (flow_inkorg_message_index_fields($cur)['thread_id'] ?? '')];
                }

                return $mut;
            });
        });
        $this->refreshTouchedThreads($tids);

        return is_array($next) ? $next : null;
    }

    /**
     * @param array<string, mixed> $plan
     */
    public function countViewPlan(array $plan): int
    {
        return $this->withSearchTextFallback(function () use ($plan): int {
            return $this->withJsonColsFallback(function () use ($plan): int {
                return $this->withValidJson(function () use ($plan): int {
                    [$sql, $args] = $this->viewPlanCountSql($plan);
                    $run = function () use ($sql, $args): int {
                        $stmt = $this->pdo()->prepare($sql);
                        $stmt->execute($args);

                        return (int) $stmt->fetchColumn();
                    };
                    $n = (int) ($plan['older_than'] ?? 0) > 0 ? $run() : $this->cachedCount($sql, $args, $run);
                    if ((string) ($plan['mode'] ?? '') === 'klart') {
                        $GLOBALS['_FLOW_LIST_HISTORIK_ROWS'] = $n;
                    }

                    return $n;
                });
            });
        });
    }

    /**
     * Samma predikat som countViewPlan, ett svep. Klart sätter samma historik-tal som en ensam räkning.
     *
     * @param list<array<string, mixed>> $plans
     * @return list<int>
     */
    public function countViewPlans(array $plans): array
    {
        if ($plans === []) {
            return [];
        }

        return $this->withSearchTextFallback(function () use ($plans): array {
            return $this->withJsonColsFallback(function () use ($plans): array {
                return $this->withValidJson(function () use ($plans): array {
                    return $this->countViewPlansRun($plans);
                });
            });
        });
    }

    /**
     * Select, yttre villkor och argument för den samlade vyplansräkningen.
     *
     * @param array<int, array<string, mixed>> $normalized
     * @param list<int> $missing
     * @return array{0: string, 1: string, 2: list<mixed>}
     */
    private function viewPlanAggregate(array $normalized, array $missing): array
    {
        $select = [];
        $args = [];
        $companies = [];
        $bare = false;
        // Samma sökord i alla planer (menyns tal): sökvillkoret testas en gång i yttre WHERE, inte i varje CASE (KOM-176).
        $qs = [];
        foreach ($missing as $i) {
            $qs[mb_strtolower(trim((string) ($normalized[$i]['q'] ?? '')))] = true;
        }
        $sharedQ = '';
        if (count($qs) === 1 && (string) array_key_first($qs) !== '') {
            $sharedQ = trim((string) ($normalized[$missing[0]]['q'] ?? ''));
        }
        foreach ($missing as $i) {
            $planOne = $normalized[$i];
            if ($sharedQ !== '') {
                $planOne['q'] = '';
            }
            [$where, $oneArgs] = $this->viewPlanWhere($planOne);
            $select[] = 'SUM(CASE WHEN ' . ($where === '' ? '1' : '(' . $where . ')') . ' THEN 1 ELSE 0 END)';
            array_push($args, ...$oneArgs);
            $company = (string) ($normalized[$i]['company'] ?? '');
            if ($company === 'branch') {
                $company = 'branch';
            }
            if ($company === '') {
                $bare = true;
                continue;
            }
            $companies[$company] = true;
        }
        $outer = '1 = 1';
        $outerArgs = [flow_tenant_param()];
        if (!$bare && count($companies) === 1) {
            [$companySql, $companyArgs] = $this->companySql((string) array_key_first($companies));
            $outer .= ' AND ' . $companySql;
            array_push($outerArgs, ...$companyArgs);
        }
        if ($sharedQ !== '') {
            [$searchSql, $searchArgs] = $this->historikSearchSql($sharedQ);
            if ($searchSql !== '') {
                $outer .= ' AND ' . (preg_replace('/^\s*AND\s+/i', '', $searchSql) ?? $searchSql);
                array_push($outerArgs, ...$searchArgs);
            }
        }

        return [implode(', ', $select), $outer, array_merge($args, $outerArgs)];
    }

    /** Delar som mätvarianten tar bort ur vyplanen (offert, ansvarig, typ). Tom i all riktig drift. */
    private array $planSkip = [];

    /**
     * Läsmätning: samma plan med en del bortplockad i taget, ms per variant. Bara tal. Aldrig i riktig drift (planSkip är tom).
     *
     * @param array<string, mixed> $plan
     * @return array<string, int>
     */
    public function measurePlanParts(array $plan): array
    {
        $out = [];
        $index = $this->usePlanOfferCols() ? FLOW_INKORG_PLAN_OFFER_INDEX : ($this->usePlanCols() ? FLOW_INKORG_PLAN_COLS_INDEX : '');
        foreach (['full' => [], 'utan_offert' => ['offert'], 'utan_ansvarig' => ['ansvarig'], 'utan_typ' => ['typ'], 'utan_rowjson' => ['rowjson'], 'bas' => ['offert', 'ansvarig', 'typ']] as $name => $skip) {
            $this->planSkip = $skip;
            try {
                [$selectSql, $outer, $args] = $this->viewPlanAggregate([$plan], [0]);
                [$tpl, $hint] = $this->listAggregateSql($selectSql, $outer, $index);
                $res = flow_sql_explain_timed($this->pdo(), str_replace('{HINT}', $hint, $tpl), $args);
                $out[$name] = $res['error'] ? -1 : (int) $res['ms'];
            } catch (Throwable) {
                $out[$name] = -1;
            } finally {
                $this->planSkip = [];
            }
        }
        // Rader som kan nå det dyra JSON-testet: tagtexten kapad (>= längdgränsen) och/eller otilldelad. Bara index-läsning.
        try {
            $company = (string) ($plan['company'] ?? '');
            $cSql = '1 = 1';
            $cArgs = [];
            if ($company !== '') {
                [$cSql, $cArgs] = $this->companySql($company);
            }
            $none = 'TRIM(' . $this->jsonAssigneeExpr() . ") = ''";
            $cut = ($this->isMysql() ? 'CHAR_LENGTH' : 'length') . '(' . $this->planCol('plan_tagtxt') . ') >= ' . FLOW_INKORG_PLAN_TAGTXT_LEN;
            $r = $this->planPartsRowCounts($cSql, $cArgs, $none, $cut);
            $out['rader'] = (int) ($r[0] ?? 0);
            $out['orena_rader'] = $this->usePlanOfferCols() ? $this->planOfferUncleanRows(true) : -1;
            $out['otilldelade'] = (int) ($r[1] ?? 0);
            $out['tagtext_kapad'] = (int) ($r[2] ?? 0);
            $out['otilldelade_kapad'] = (int) ($r[3] ?? 0);
        } catch (Throwable) {
            $out['rader'] = $out['otilldelade'] = $out['tagtext_kapad'] = $out['otilldelade_kapad'] = -1;
        }

        return $out;
    }

    /**
     * Läsmätning (hook inbox.aggregate_explain): EXPLAIN och tid för vyplansfrågan med och utan ledtråd. Bara tekniska fält.
     *
     * @param list<array<string, mixed>> $plans
     * @return array<string, mixed>
     */
    public function explainViewPlans(array $plans): array
    {
        $idx = array_keys($plans);
        [$selectSql, $outer, $args] = $this->viewPlanAggregate($plans, $idx);
        $out = ['useJsonCols' => $this->useJsonCols(), 'usePlanCols' => $this->usePlanCols(), 'usePlanOfferCols' => $this->usePlanOfferCols(), 'index_exists' => $this->planCoverIndexExists()];
        foreach (['no_hint' => '', 'hint' => FLOW_INKORG_PLAN_COLS_INDEX] as $name => $index) {
            [$tpl, $hint] = $this->listAggregateSql($selectSql, $outer, $index);
            $sql = str_replace('{HINT}', $hint, $tpl);
            $out[$name] = flow_sql_explain_timed($this->pdo(), $sql, $args);
        }

        return $out;
    }

    /** Slow-logg-tillägg: antal plan-CASE, bolagsnyckelns längd och hash8 (eller co=multi när bolagen blandas). Ingen data. */
    private function aggNote(array $normalized, array $missing): string
    {
        $cos = [];
        foreach ($missing as $i) {
            $cos[(string) ($normalized[$i]['company'] ?? '')] = true;
        }
        $co = count($cos) === 1 ? (string) array_key_first($cos) : '';

        return 'plans=' . count($missing) . ' co=' . (count($cos) === 1 ? strlen($co) . ':' . substr(sha1($co), 0, 8) : 'multi' . count($cos));
    }

    private function planCoverIndexExists(): bool
    {
        try {
            $sql = $this->isMysql()
                ? 'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
                : "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?";
            $st = $this->pdo()->prepare($sql);
            $st->execute(['inkorg_list', FLOW_INKORG_PLAN_COLS_INDEX]);

            return (int) $st->fetchColumn() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $plans
     * @return list<int>
     */
    private function countViewPlansRun(array $plans): array
    {
        // Mätläge (hook inbox.aggregate_explain): hoppa över resultatcachen så att den riktiga frågan körs.
        $open = empty($GLOBALS['_FLOW_PLAN_COLD']) && $this->viewPlanMemoOpen();
        $pair = $open ? flow_inkorg_rev_pair($this->pdo()) : null;
        $normalized = [];
        $one = [];
        $missing = [];
        $out = [];
        $lookup = [];
        $firstOf = [];
        $dups = [];
        foreach ($plans as $i => $plan) {
            if (!is_array($plan)) {
                $plan = [];
            }
            $normalized[$i] = $plan;
            if ((int) ($plan['older_than'] ?? 0) > 0) {
                $missing[] = $i;
                continue;
            }
            [$oneSql, $oneArgs] = $this->viewPlanCountSql($plan);
            $one[$i] = [$oneSql, $oneArgs];
            $memoKey = self::planCountKey($oneSql, $oneArgs);
            // Samma fråga och argument som en tidigare plan: räkna en gång (värmningen skickar samma plan för många personer).
            if (isset($firstOf[$memoKey])) {
                $dups[$i] = $firstOf[$memoKey];
                continue;
            }
            $firstOf[$memoKey] = $i;
            if ($open && empty($GLOBALS['_FLOW_IX_WARM_REFRESH']) && isset(self::$planCountMemo[$memoKey]) && is_int(self::$planCountMemo[$memoKey])) {
                $out[$i] = self::$planCountMemo[$memoKey];
                continue;
            }
            if ($open && is_array($pair)) {
                $lookup[$i] = flow_inkorg_result_key($oneSql, $oneArgs, $pair);
            } else {
                $missing[] = $i;
            }
        }
        if ($lookup !== []) {
            $found = flow_inkorg_result_read_many($this->pdo(), array_values($lookup));
            foreach ($lookup as $i => $cacheKey) {
                if (!array_key_exists($cacheKey, $found)) {
                    $missing[] = $i;
                    continue;
                }
                $hit = (int) $found[$cacheKey];
                $out[$i] = $hit;
                [$oneSql, $oneArgs] = $one[$i];
                self::$planCountMemo[self::planCountKey($oneSql, $oneArgs)] = $hit;
            }
        }
        if ($missing !== []) {
            [$selectSql, $outer, $aggArgs] = $this->viewPlanAggregate($normalized, $missing);
            $GLOBALS['_FLOW_AGG_NOTE'] = $this->aggNote($normalized, $missing);
            // Vyplanens räkning läses ur det täckande indexet när det finns (flaggan ok), annars väljer planeraren det smala.
            $row = $this->listAggregateRow($selectSql, $outer, $aggArgs, $this->usePlanOfferCols() ? FLOW_INKORG_PLAN_OFFER_INDEX : ($this->usePlanCols() ? FLOW_INKORG_PLAN_COLS_INDEX : ''));
            foreach ($missing as $pos => $i) {
                $n = (int) ($row[$pos] ?? 0);
                $out[$i] = $n;
                // Yttre WHERE är tenant_id och, när alla planer delar bolag, det bolaget.
                // Båda ligger redan i viewPlanWhere, så SUM är samma tal som COUNT.
                if ($open && is_array($pair) && (int) ($normalized[$i]['older_than'] ?? 0) <= 0 && isset($one[$i])) {
                    [$oneSql, $oneArgs] = $one[$i];
                    self::$planCountMemo[self::planCountKey($oneSql, $oneArgs)] = $n;
                    flow_inkorg_result_write($this->pdo(), flow_inkorg_result_key($oneSql, $oneArgs, $pair), $n);
                }
            }
        }
        foreach ($dups as $i => $first) {
            $out[$i] = (int) ($out[$first] ?? 0);
        }
        ksort($out);
        $list = [];
        foreach ($normalized as $i => $plan) {
            $n = (int) ($out[$i] ?? 0);
            if ((string) ($plan['mode'] ?? '') === 'klart') {
                $GLOBALS['_FLOW_LIST_HISTORIK_ROWS'] = $n;
            }
            $list[] = $n;
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $plan
     * @return list<string>
     */
    public function idsViewPlan(array $plan, int $limit, int $offset): array
    {
        $limit = $limit < 0 ? 0 : $limit;
        $offset = $offset < 0 ? 0 : $offset;
        if ($limit === 0) {
            return [];
        }

        return $this->withSearchTextFallback(function () use ($plan, $limit, $offset): array {
            return $this->withJsonColsFallback(function () use ($plan, $limit, $offset): array {
                return $this->withValidJson(function () use ($plan, $limit, $offset): array {
                    // Live-mätning 9/12 (hook inbox.aggregate_explain, hq): nuvarande SQL 104–1420 ms, omskrivningen 2–5 ms, samma id i samma ordning i alla fyra lägen.
                    [$sql, $args] = $this->idsRewriteSql($plan, $limit, $offset);
                    $open = $this->viewPlanMemoOpen() && (int) ($plan['older_than'] ?? 0) <= 0;
                    $ids = flow_inkorg_result_cached($this->pdo(), $sql, $args, $open, function () use ($sql, $args): array {
                        $stmt = $this->pdo()->prepare($sql);
                        $stmt->execute($args);
                        $found = [];
                        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                            $id = (string) $id;
                            if ($id !== '') {
                                $found[] = $id;
                            }
                        }

                        return $found;
                    });

                    return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
                });
            });
        });
    }

    /**
     * Id-listans gamla SQL. Produktionen kör idsRewriteSql sedan live-mätningen 9/12; denna finns kvar som jämförelse i hooken inbox.aggregate_explain.
     *
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: list<mixed>}
     */
    private function idsCurrentSql(array $plan, int $limit, int $offset): array
    {
        [$where, $args] = $this->viewPlanWhere($plan);
        $sql = flow_inbox_list_id_sql();
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return [$sql . ' ORDER BY list_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $args];
    }

    /**
     * Omskrivningen (bara hooken inbox.aggregate_explain, mätning 4b): inre SELECT läser täckande indexet, yttre slår upp list_at via PK.
     * Egen tenant_id = ? i inre och yttre (args: tenant, where-args, tenant). $mysqlHint: null = avgör ur drivrutinen (test kan tvinga true).
     *
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: list<mixed>}
     */
    public function idsRewriteSql(array $plan, int $limit, int $offset, ?bool $mysqlHint = null): array
    {
        [$where, $args] = $this->viewPlanWhere($plan);
        $index = $this->usePlanOfferCols() ? FLOW_INKORG_PLAN_OFFER_INDEX : ($this->usePlanCols() ? FLOW_INKORG_PLAN_COLS_INDEX : '');
        $hint = ($index !== '' && ($mysqlHint ?? $this->isMysql())) ? ' USE INDEX (' . $index . ')' : '';
        $sql = flow_inbox_list_id_rewrite_sql($hint, $where, $limit, $offset);

        return [$sql, array_merge([flow_tenant_param()], $args, [flow_tenant_param()])];
    }

    /**
     * Hook inbox.aggregate_explain: EXPLAIN och två mätta körningar per id-variant, samt om de ger samma id i samma ordning.
     * ms = ms_first (första, kall körning). ms_second (varm, hoppas över om första gav error, då -1) är den jämförbara siffran.
     * Ordningen styrs av $rewriteFirst. $deadline (microtime, 0 = ingen) kontrolleras före varje körning. Bara tal, aldrig id:n.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function explainIdsViewPlan(array $plan, int $limit = 50, bool $rewriteFirst = false, float $deadline = 0.0): array
    {
        try {
            $out = ['usePlanCols' => $this->usePlanCols()];
            $sqls = ['current' => $this->idsCurrentSql($plan, $limit, 0), 'rewrite' => $this->idsRewriteSql($plan, $limit, 0)];
            $order = $rewriteFirst ? ['rewrite', 'current'] : ['current', 'rewrite'];
            $ids = [];
            $late = static fn(): bool => $deadline > 0.0 && microtime(true) > $deadline;
            foreach ($order as $name) {
                if ($late()) {
                    $out[$name] = ['error' => true, 'skipped' => true, 'ms' => -1, 'ms_first' => -1, 'ms_second' => -1];
                    continue;
                }
                $out[$name] = flow_sql_explain_timed($this->pdo(), $sqls[$name][0], $sqls[$name][1], $ids[$name]);
                $out[$name]['ms_first'] = $out[$name]['ms'];
                $out[$name]['ms_second'] = -1;
            }
            foreach ($order as $name) {
                if ($out[$name]['error'] || $late()) {
                    continue;
                }
                $out[$name]['ms_second'] = flow_sql_explain_timed($this->pdo(), $sqls[$name][0], $sqls[$name][1])['ms'];
            }
        } catch (Throwable) {
            return ['error' => true];
        }
        $bad = $out['current']['error'] || $out['rewrite']['error'];
        $out['rows_current'] = $out['current']['error'] ? -1 : count($ids['current']);
        $out['rows_rewrite'] = $out['rewrite']['error'] ? -1 : count($ids['rewrite']);
        $out['same_order'] = !$bad && $ids['current'] === $ids['rewrite'];

        return $out;
    }

    public function countList(): int
    {
        try {
            return flow_inbox_list_count($this->pdo());
        } catch (Throwable) {
            return -1;
        }
    }

    /** @return array<string,mixed>|null */
    public function listRow(string $id): ?array
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '') {
            return null;
        }
        try {
            $raw = flow_inbox_list_row_json($this->pdo(), $id);
        } catch (Throwable) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : null;
    }

    public function listStamp(): string
    {
        if ($this->listBuilt === false) {
            return '';
        }
        try {
            $raw = InboxRestRepository::countCachePayload($this->pdo(), flow_tenant_settings_key('__stamp'));
        } catch (Throwable $e) {
            flow_inkorg_trace_event('store.list_stamp_catch', $e);
            $this->listBuilt = false;
            return '';
        }
        $stamp = is_string($raw) ? $raw : '';
        $this->listBuilt = $stamp !== '';

        return $stamp;
    }

    public function setListStamp(string $stamp): void
    {
        $this->cacheUpsert(flow_tenant_settings_key('__stamp'), $stamp);
        $this->listBuilt = $stamp !== '';
    }

    public function clearListStamp(): void
    {
        try {
            InboxRestRepository::countCacheClear($this->pdo());
        } catch (Throwable) {
        }
        $this->listBuilt = false;
    }

    /** @param list<array<string,mixed>> $rows */
    public function replaceListRows(array $rows): void
    {
        $keep = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = mb_substr(trim((string) ($row['id'] ?? '')), 0, 191);
            if ($id === '') {
                continue;
            }
            $this->saveListRow($row);
            $keep[] = $id;
        }
        $this->deleteListRowsExcept($keep);
    }

    /**
     * Samma urval som flow_inkorg_view_plan_matches. Bara inkorg_list.
     *
     * @param array<string, mixed> $plan
     * @return array{0: string, 1: list<mixed>}
     */
    public function viewPlanWhere(array $plan): array
    {
        $where = [];
        $args = [];
        $company = (string) ($plan['company'] ?? '');
        if ($company !== '') {
            [$companySql, $companyArgs] = $this->companySql($company);
            $where[] = $companySql;
            array_push($args, ...$companyArgs);
        } else {
            $where[] = 'tenant_id = ?'; // fas 4
            $args[] = flow_tenant_param();
        }
        $mode = (string) ($plan['mode'] ?? 'alla');
        $granska = $mode === 'granska';
        if ($granska) {
            $mode = 'att-gora';
        }
        $status = $this->jsonStatusExpr();
        $park = $this->viewParkExpr();
        $planCols = $this->usePlanCols();
        $today = (string) ($plan['today'] ?? '');
        $passed = '(' . $park . " <> '' AND substr(replace(" . $park . ", 'T', ' '), 1, 10) < ?)";
        $waiting = $status . " IN ('waiting_customer', 'waiting_supplier')";
        $openish = '(' . $status . " IN ('open', '') OR (" . $waiting . ' AND ' . $passed . '))';
        $uncertain = '';
        $uncertainArgs = [];
        $uncertainSql = function () use ($plan, &$uncertain, &$uncertainArgs): string {
            if ($uncertain === '') {
                $bag = [];
                $uncertain = $this->viewUncertainSql(array_map('strval', (array) ($plan['hs_open_ids'] ?? [])), $bag);
                $uncertainArgs = $bag;
            }

            return $uncertain;
        };
        $markedClosed = '(' . $this->menuImportSql() . ' AND ' . $this->menuClosedMarkerSql() . ')';
        // Skräppost är dold med status spam. De lägen som visar dolda rader utesluter den; övriga kräver redan ej dold.
        $junk = '(NOT ' . $this->notDeletedSql() . ' AND ' . $status . " = 'spam')";
        if (in_array($mode, ['klart', 'skrap', 'alla'], true) && (string) ($plan['folder'] ?? '') !== 'alla') {
            $where[] = 'NOT ' . $junk;
        }
        if ($mode === 'skrappost') {
            $where[] = $junk;
        } elseif ($mode === 'att-gora' || $mode === 'oppen') {
            $where[] = $this->listStatusSql(false);
            $where[] = 'NOT ' . $uncertainSql();
            array_push($args, ...$uncertainArgs);
            $where[] = 'NOT ' . $markedClosed;
            $where[] = '(' . $openish . " OR list_status = 'open')";
            $args[] = $today;
            if ($mode === 'att-gora') {
                $skip = array_merge(flow_inkorg_view_type_aliases('Information'), flow_inkorg_view_type_aliases('Skräp'));
                $marks = implode(',', array_fill(0, count($skip), '?'));
                $where[] = $this->viewTypeExpr() . ' NOT IN (' . $marks . ')';
                array_push($args, ...$skip);
            }
        } elseif ($mode === 'vantar') {
            $where[] = $this->notDeletedSql();
            $where[] = $waiting;
            $where[] = 'NOT ' . $passed;
            $where[] = 'NOT ' . $markedClosed;
            $args[] = $today;
        } elseif ($mode === 'klart') {
            $where[] = '(NOT (' . $this->notDeletedSql() . ') OR ' . $status . " = 'closed' OR " . $uncertainSql() . ' OR ' . $markedClosed . ')';
            array_push($args, ...$uncertainArgs);
        } elseif ($mode === 'information') {
            $types = flow_inkorg_view_type_aliases('Information');
            $marks = implode(',', array_fill(0, count($types), '?'));
            $where[] = $this->notDeletedSql();
            $where[] = 'NOT ' . $uncertainSql();
            array_push($args, ...$uncertainArgs);
            $where[] = 'NOT ' . $markedClosed;
            $where[] = $status . " IN ('open', '')";
            $where[] = $this->viewTypeExpr() . ' IN (' . $marks . ')';
            array_push($args, ...$types);
        } elseif ($mode === 'skrap') {
            $types = flow_inkorg_view_type_aliases('Skräp');
            $marks = implode(',', array_fill(0, count($types), '?'));
            $skrapSql = $planCols ? '(' . $this->planCol('plan_flags') . ' & 4) = 4' : $this->viewTagSql('$.tags');
            // Papperskorgen (deleted) syns i Skräp, även utan Skräp-typ (#1267). Stängda ingår inte.
            $where[] = 'COALESCE(' . $status . ", '') <> 'closed'";
            $where[] = '(' . $this->viewTypeExpr() . ' IN (' . $marks . ') OR ' . $skrapSql . ' OR NOT ' . $this->notDeletedSql() . ')';
            array_push($args, ...$types);
            if (!$planCols) {
                $args[] = 'skrap';
            }
        }
        if ($granska) {
            $where[] = $this->viewReviewSql();
        }
        $this->viewAssigneeSql($plan, $where, $args);
        $offer = (string) ($plan['offer'] ?? '');
        if ($offer !== '') {
            $where[] = '(' . $this->viewOfferSql() . ')';
            $args[] = mb_strtolower($offer);
            $args[] = mb_strtolower($offer);
            $args[] = $offer;
            $args[] = $offer === 'laddbox' ? 'laddbox' : '__none__';
            $args[] = $offer;
        }
        $typeIn = array_values(array_filter(array_map('strval', (array) ($plan['type_in'] ?? []))));
        if ($typeIn !== []) {
            $marks = implode(',', array_fill(0, count($typeIn), '?'));
            $where[] = $this->viewTypeExpr() . ' IN (' . $marks . ')';
            array_push($args, ...$typeIn);
        }
        $typeNot = array_values(array_filter(array_map('strval', (array) ($plan['type_not'] ?? []))));
        if ($typeNot !== []) {
            $marks = implode(',', array_fill(0, count($typeNot), '?'));
            $where[] = $this->viewTypeExpr() . ' NOT IN (' . $marks . ')';
            array_push($args, ...$typeNot);
        }
        if ((string) ($plan['folder'] ?? '') === 'alla') {
            $where[] = $this->notDeletedSql();
            $where[] = $status . " NOT IN ('closed', 'stängd', 'stangd')";
        }
        if ((string) ($plan['folder'] ?? '') === 'inkorg' && empty($plan['service'])) {
            $typeIn = array_map('strval', (array) ($plan['type_in'] ?? []));
            if (!in_array('Service', $typeIn, true) && !in_array('Support', $typeIn, true) && $planCols) {
                $where[] = '(' . $this->planCol('plan_flags') . ' & 3) = 0';
            } elseif (!in_array('Service', $typeIn, true) && !in_array('Support', $typeIn, true)) {
                $doc = $this->jsonDoc();
                foreach (['$.tags', '$.manual_tags'] as $path) {
                    if ($this->isMysql()) {
                        $where[] = "NOT JSON_CONTAINS(COALESCE(JSON_EXTRACT(" . $doc . ", '" . $path . "'), JSON_ARRAY()), JSON_QUOTE('service'))";
                    } else {
                        $where[] = "NOT EXISTS (SELECT 1 FROM json_each(COALESCE(json_extract(" . $doc . ", '" . $path . "'), '[]')) AS je WHERE je.value = 'service')";
                    }
                }
            }
        }
        if ((string) ($plan['folder'] ?? '') === 'service' && $planCols) {
            $where[] = '(' . $this->planCol('plan_flags') . ' & 2) = 2';
        } elseif ((string) ($plan['folder'] ?? '') === 'service') {
            $doc = $this->jsonDoc();
            if ($this->isMysql()) {
                $where[] = "JSON_CONTAINS(COALESCE(JSON_EXTRACT(" . $doc . ", '$.manual_tags'), JSON_ARRAY()), JSON_QUOTE('service'))";
            } else {
                $where[] = "EXISTS (SELECT 1 FROM json_each(COALESCE(json_extract(" . $doc . ", '$.manual_tags'), '[]')) AS je WHERE je.value = 'service')";
            }
        } elseif (!empty($plan['service'])) {
            $types = array_values(array_unique(array_merge(
                flow_inkorg_view_type_aliases('Service'),
                flow_inkorg_view_type_aliases('Support')
            )));
            $marks = implode(',', array_fill(0, count($types), '?'));
            $skip = array_merge(flow_inkorg_view_type_aliases('Information'), flow_inkorg_view_type_aliases('Skräp'));
            $skipMarks = implode(',', array_fill(0, count($skip), '?'));
            $serviceSql = $planCols
                ? '(' . $this->planCol('plan_flags') . ' & 3) <> 0'
                : $this->viewTagSql('$.tags') . ' OR ' . $this->viewTagSql('$.manual_tags');
            $where[] = '(' . $this->viewTypeExpr() . ' IN (' . $marks . ') OR ' . $serviceSql . ')';
            $where[] = $this->viewTypeExpr() . ' NOT IN (' . $skipMarks . ')';
            array_push($args, ...$types);
            if (!$planCols) {
                $args[] = 'service';
                $args[] = 'service';
            }
            array_push($args, ...$skip);
        }
        $tag = trim((string) ($plan['tag'] ?? ''));
        if ($tag !== '') {
            $where[] = $this->viewTagSql('$.tags');
            $args[] = $tag;
        }
        // Sparad vy med taggar (tags_any): en träff räcker (#1263).
        $tagsAny = array_values(array_map('strval', (array) ($plan['tags_any'] ?? [])));
        if ($tagsAny !== []) {
            $where[] = '(' . implode(' OR ', array_fill(0, count($tagsAny), $this->viewTagSql('$.tags'))) . ')';
            array_push($args, ...$tagsAny);
        }
        if (is_array($plan['show'] ?? null)) {
            $or = [];
            $orArgs = [];
            foreach ($plan['show'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $kind = (string) ($item[0] ?? '');
                $value = (string) ($item[1] ?? '');
                if ($kind === 'type' && $value !== '') {
                    $or[] = $this->viewTypeExpr() . ' = ?';
                    $orArgs[] = $value;
                } elseif ($kind === 'tag' && $value !== '') {
                    $or[] = $this->viewTagSql('$.tags');
                    $orArgs[] = $value;
                }
            }
            $where[] = $this->notDeletedSql();
            $skip = flow_inkorg_view_type_aliases('Skräp');
            $marks = implode(',', array_fill(0, count($skip), '?'));
            $where[] = $this->viewTypeExpr() . ' NOT IN (' . $marks . ')';
            array_push($args, ...$skip);
            if ($or !== []) {
                $where[] = '(' . implode(' OR ', $or) . ')';
                array_push($args, ...$orArgs);
            }
        }
        $priority = (int) ($plan['priority'] ?? 0);
        if ($priority > 0) {
            if ($this->isMysql()) {
                $where[] = "CAST(COALESCE(JSON_EXTRACT(" . $this->jsonDoc() . ", '$.labels.priority'), 0) AS SIGNED) = ?";
            } else {
                $where[] = "CAST(COALESCE(json_extract(row_json, '$.labels.priority'), 0) AS INTEGER) = ?";
            }
            $args[] = $priority;
        }
        $older = (int) ($plan['older_than'] ?? 0);
        if ($older > 0) {
            $where[] = 'CAST(' . $this->viewAgeSql() . ' AS INTEGER) < CAST(? AS INTEGER)';
            $args[] = (int) ($plan['now'] ?? time()) - $older;
        }
        $q = trim((string) ($plan['q'] ?? ''));
        if ($q !== '') {
            [$searchSql, $searchArgs] = $this->historikSearchSql($q);
            if ($searchSql !== '') {
                $where[] = preg_replace('/^\s*AND\s+/i', '', $searchSql) ?? $searchSql;
                array_push($args, ...$searchArgs);
            }
        }
        return [implode(' AND ', $where), $args];
    }

    /** @param list<string> $openIds @param list<mixed> $args */
    private function viewUncertainSql(array $openIds, array &$args): string
    {
        $status = $this->jsonStatusExpr();
        $import = $this->menuImportSql();
        $notSpecial = $status . " NOT IN ('closed', 'waiting_customer', 'waiting_supplier', 'spam', 'stängd', 'stangd')";
        $planCols = $this->usePlanCols();
        $statusSource = $planCols
            ? '(' . $this->planCol('plan_flags') . ' & 16) = 0'
            : $this->jsonScalar('$.status_source') . " NOT IN ('manual', 'helpscout')";
        $closed = [];
        if ($planCols) {
            $closed[] = $this->planCol('plan_closed') . ' = 0';
        } else {
            foreach (['$.closed_at', '$.closedAt', '$.hs_closed_at', '$.meta.closed_at', '$.meta.closedAt', '$.meta.hs_closed_at'] as $path) {
                $closed[] = $this->jsonScalar($path) . " = ''";
            }
        }
        $idSql = '';
        if ($openIds !== []) {
            $marks = implode(',', array_fill(0, count($openIds), '?'));
            $idSql = ' AND id NOT IN (' . $marks . ')';
            foreach ($openIds as $id) {
                $args[] = mb_substr($id, 0, 191);
            }
        }

        return '(' . $import . ' AND ' . $notSpecial . ' AND ' . $statusSource . ' AND ' . implode(' AND ', $closed) . $idSql . ')';
    }

    /** Senaste inkommande mejlet, annars list_at. Samma gräns som flow_inkorg_view_age_ts. */
    private function viewAgeSql(): string
    {
        $stamp = "replace(substr(COALESCE(NULLIF(list_at, ''), '1970-01-01 00:00:00'), 1, 19), 'T', ' ')";
        if ($this->isMysql()) {
            // MariaDB/MySQL saknar strftime (#1630). UNIX_TIMESTAMP tolkar i sessionens tidszon,
            // så värdet räknas om till UTC som SQLites strftime('%s') och PHP:s strtotime (UTC).
            return "CAST(COALESCE(UNIX_TIMESTAMP(CONVERT_TZ(" . $stamp . ", @@session.time_zone, '+00:00')), 0) AS SIGNED)";
        }
        $list = "CAST(strftime('%s', " . $stamp . ") AS INTEGER)";
        $msg = "(SELECT MAX(CAST(strftime('%s', replace(substr(json_extract(je.value, '$.received_at'), 1, 19), 'T', ' ')) AS INTEGER)) FROM json_each(COALESCE(json_extract(" . $this->jsonDoc() . ", '$.messages'), '[]')) AS je WHERE COALESCE(json_extract(je.value, '$.internal_note'), 0) NOT IN (1, '1', 'true') AND COALESCE(json_extract(je.value, '$.source'), '') NOT LIKE 'outbound%' AND COALESCE(json_extract(je.value, '$.received_at'), '') <> '')";

        return 'COALESCE(' . $msg . ', ' . $list . ')';
    }

    private function viewParkExpr(): string
    {
        if ($this->usePlanCols()) {
            return $this->planCol('plan_park');
        }
        $until = $this->jsonScalar('$.park_until');
        $waiting = $this->jsonScalar('$.waiting_until');

        return 'CASE WHEN ' . $until . " <> '' THEN " . $until . ' ELSE ' . $waiting . ' END';
    }

    private function viewTypeExpr(): string
    {
        if (in_array('typ', $this->planSkip, true)) {
            return "''"; // bara mätvarianten (measurePlanParts): konstant i stället för kolumnen
        }
        if ($this->usePlanCols()) {
            return $this->planCol('plan_type');
        }
        $labels = $this->jsonScalar('$.labels.type');
        $list = $this->jsonScalar('$.list_type');

        return 'CASE WHEN ' . $labels . " <> '' THEN " . $labels . ' ELSE ' . $list . ' END';
    }

    private function viewReviewSql(): string
    {
        $doc = $this->jsonDoc();
        if ($this->usePlanCols()) {
            $flag = '(' . $this->planCol('plan_flags') . ' & 8) = 8';
        } elseif ($this->isMysql()) {
            $flag = "JSON_EXTRACT(" . $doc . ", '$.needs_review') IN (true, 1, '1', 'true') OR JSON_EXTRACT(" . $doc . ", '$.labels.needs_review') IN (true, 1, '1', 'true')";
        } else {
            $flag = "json_extract(" . $doc . ", '$.needs_review') IN (1, '1', 'true') OR json_extract(" . $doc . ", '$.labels.needs_review') IN (1, '1', 'true')";
        }

        return '(' . $flag . ' OR ' . $this->viewTypeExpr() . " IN ('Oklassad', ''))";
    }

    private function viewTagSql(string $path): string
    {
        $doc = $this->jsonDoc();
        if ($this->isMysql()) {
            return "JSON_CONTAINS(COALESCE(JSON_EXTRACT(" . $doc . ", '" . $path . "'), JSON_ARRAY()), JSON_QUOTE(?))";
        }

        return "EXISTS (SELECT 1 FROM json_each(COALESCE(json_extract(" . $doc . ", '" . $path . "'), '[]')) AS je WHERE je.value = ?)";
    }

    /** Ren platt strängarray som inte är kapad: tagtexten avgör offerten utan row_json. Samma villkor i CASE och i förfrågan nedan. */
    private function planTagTxtCleanSql(): string
    {
        $len = $this->isMysql() ? 'CHAR_LENGTH' : 'length';
        $tagTxt = $this->planCol('plan_tagtxt');

        return '(' . $len . '(' . $tagTxt . ') < ' . FLOW_INKORG_PLAN_TAGTXT_LEN . " AND ($tagTxt = '' OR (SUBSTR($tagTxt, 1, 1) = '['"
            . " AND INSTR(SUBSTR($tagTxt, 2), '[') = 0 AND INSTR($tagTxt, '{') = 0 AND INSTR($tagTxt, CHAR(92)) = 0)))";
    }

    /**
     * Antal rader för kunden som kräver JSON-reserven (inte ren; NULL räknas som oren, som CASE gör). Bara täckande indexet.
     * $count=false stannar vid första raden (LIMIT 1).
     */
    public function planOfferUncleanRows(bool $count = false): int
    {
        return $this->planOfferUncleanCount($this->planTagTxtCleanSql(), $count);
    }

    /** @var array<string, bool> request-minne per kund: ingen TTL, ett nytt orent värde slår igenom nästa request. */
    private static array $planOfferJsonMemo = [];

    private function planOfferNeedsJson(): bool
    {
        if (in_array('rowjson', $this->planSkip, true)) {
            return false; // bara mätvarianten (measurePlanParts)
        }
        $key = (string) flow_tenant_param();
        if (!isset(self::$planOfferJsonMemo[$key])) {
            try {
                self::$planOfferJsonMemo[$key] = $this->planOfferUncleanRows() > 0;
            } catch (Throwable) {
                return true; // oklart: den exakta reservvägen
            }
        }

        return self::$planOfferJsonMemo[$key];
    }

    private function viewOfferSql(): string
    {
        $label = 'LOWER(' . $this->jsonScalar('$.labels.offer') . ')';
        $offer = 'LOWER(' . $this->jsonScalar('$.offer') . ')';

        return $label . ' = ? OR ' . $offer . ' = ? OR ' . $this->viewTagSql('$.tags') . ' OR (? = \'laddbox\' AND ' . $this->viewTagSql('$.tags') . ')';
    }

    /**
     * @param array<string, mixed> $plan
     * @param list<string> $where
     * @param list<mixed> $args
     */
    private function viewAssigneeSql(array $plan, array &$where, array &$args): void
    {
        $mode = trim((string) ($plan['ansvarig'] ?? ''));
        if ($mode === '' || in_array('ansvarig', $this->planSkip, true)) {
            return;
        }
        $assignee = $this->jsonAssigneeExpr();
        $flat = "LOWER(REPLACE(TRIM(" . $assignee . "), ' ', ''))";
        $mine = "LOWER(REPLACE(TRIM(?), ' ', ''))";
        $needles = array_values(array_filter(array_map('strval', (array) ($plan['needles'] ?? []))));
        $likes = array_values(array_filter(array_map('strval', (array) ($plan['likes'] ?? []))));
        if ($mode === 'otilldelad') {
            $where[] = 'TRIM(' . $assignee . ") = ''";

            return;
        }
        if ($mode === 'mig-ingens') {
            if ($needles === []) {
                $where[] = 'TRIM(' . $assignee . ") = ''";

                return;
            }
            $parts = [];
            foreach ($needles as $needle) {
                $parts[] = $flat . ' = ' . $mine;
                $args[] = $needle;
            }
            foreach ($likes as $like) {
                $parts[] = $assignee . ' LIKE ?';
                $args[] = $like;
            }
            $person = $parts === [] ? '0' : '(' . implode(' OR ', $parts) . ')';
            $where[] = '(' . $person . ' OR TRIM(' . $assignee . ") = '')";

            return;
        }
        if ($mode === 'egna' && trim((string) ($plan['me'] ?? '')) === '') {
            return;
        }
        if ($needles === [] && $mode !== 'others') {
            $where[] = '0';

            return;
        }
        $parts = [];
        foreach ($needles as $needle) {
            $parts[] = $flat . ' = ' . $mine;
            $args[] = $needle;
        }
        foreach ($likes as $like) {
            $parts[] = $assignee . ' LIKE ?';
            $args[] = $like;
        }
        $person = $parts === [] ? '0' : '(' . implode(' OR ', $parts) . ')';
        if ($mode === 'mig' || ($mode !== 'egna' && $mode !== 'others' && $mode !== 'otilldelad')) {
            $where[] = $person;

            return;
        }
        if ($mode === 'others') {
            $where[] = 'TRIM(' . $assignee . ") <> '' AND NOT " . $person;

            return;
        }
        $offers = array_values(array_filter(array_map('strval', (array) ($plan['offers'] ?? []))));
        if ($offers === [] || in_array('offert', $this->planSkip, true)) {
            $where[] = $person;

            return;
        }
        $offerParts = [];
        $planOffer = $this->usePlanOfferCols();
        foreach ($offers as $offer) {
            if ($planOffer && preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $offer) === 1) {
                // v2: offertkolumnerna. Ren platt strängarray som inte är kapad avgörs i texten (INSTR av "ord", utan row_json);
                // allt annat (kapad, objekt, nästlat, backslash, skalär) går på det exakta JSON-testet.
                // Har kunden ingen sådan rad nämns row_json inte alls i frågan (annars läser MySQL off-page-dokumentet per rad).
                $tagTxt = $this->planCol('plan_tagtxt');
                $lo = mb_strtolower($offer);
                if (!$this->planOfferNeedsJson()) {
                    $offerParts[] = '(' . $this->planCol('plan_offer_l') . ' = ? OR ' . $this->planCol('plan_offer_o') . " = ? OR INSTR($tagTxt, ?) > 0)";
                    array_push($args, $lo, $lo, '"' . $offer . '"');
                    continue;
                }
                $offerParts[] = '(' . $this->planCol('plan_offer_l') . ' = ? OR ' . $this->planCol('plan_offer_o') . ' = ? OR (CASE WHEN '
                    . $this->planTagTxtCleanSql() . " THEN INSTR($tagTxt, ?) > 0 ELSE " . $this->viewTagSql('$.tags') . ' END))';
                array_push($args, $lo, $lo, '"' . $offer . '"', $offer);
                continue;
            }
            $offerParts[] = $this->viewOfferSql();
            $args[] = mb_strtolower($offer);
            $args[] = mb_strtolower($offer);
            $args[] = $offer;
            $args[] = $offer === 'laddbox' ? 'laddbox' : '__none__';
            $args[] = $offer;
        }
        $where[] = '(' . $person . ' OR (TRIM(' . $assignee . ") = '' AND (" . implode(' OR ', $offerParts) . ')))';
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{0:string,1:list<mixed>}|null
     */
    private function viewFilterWhere(array $filter): ?array
    {
        if (!empty($filter['review']) || !empty($filter['awaiting_quote']) || array_key_exists('show', $filter)) {
            return null;
        }
        if (trim((string) ($filter['q'] ?? '')) !== '') {
            return null;
        }
        $assignee = (string) ($filter['assignee'] ?? '');
        if ($assignee !== '') {
            return null;
        }
        $tagsAny = array_values(array_map('strval', (array) ($filter['tags_any'] ?? [])));
        if (in_array('ingen', $tagsAny, true)) {
            return null;
        }
        $where = [];
        $args = [];
        $company = (string) ($filter['company'] ?? '');
        if ($company === 'branch') {
            $company = 'branch';
        }
        if ($company !== '') {
            [$companySql, $companyArgs] = $this->companySql($company);
            $where[] = $companySql;
            array_push($args, ...$companyArgs);
        } else {
            $where[] = 'tenant_id = ?'; // fas 4
            $args[] = flow_tenant_param();
        }
        if (!empty($filter['deleted'])) {
            $where[] = "list_status = 'deleted'";
        } else {
            $status = array_values(array_filter(
                array_map('strval', (array) ($filter['status'] ?? [])),
                static fn (string $one): bool => $one !== ''
            ));
            if ($status === []) {
                $where[] = $this->listStatusSql(false);
            } else {
                $marks = implode(',', array_fill(0, count($status), '?'));
                $in = 'list_status IN (' . $marks . ')';
                if (in_array('open', $status, true)) {
                    $in = '(' . $in . " OR list_status IS NULL OR list_status = '')";
                }
                $where[] = $in;
                array_push($args, ...$status);
            }
        }
        $tag = trim((string) ($filter['tag'] ?? ''));
        if ($tag !== '') {
            $where[] = $this->jsonTagHasSql();
            $args[] = $tag;
        }
        $tagOr = [];
        foreach ($tagsAny as $one) {
            if ($one === '' || $one === 'ingen') {
                continue;
            }
            $tagOr[] = $this->jsonTagHasSql();
            $args[] = $one;
        }
        if ($tagOr !== []) {
            $where[] = '(' . implode(' OR ', $tagOr) . ')';
        }
        $types = array_values(array_filter(array_map('strval', (array) ($filter['types'] ?? [])), static fn (string $one): bool => $one !== ''));
        $oneType = trim((string) ($filter['type'] ?? ''));
        if ($oneType !== '') {
            $types[] = $oneType;
        }
        $types = array_values(array_unique($types));
        if ($types !== []) {
            $marks = implode(',', array_fill(0, count($types), '?'));
            $where[] = $this->jsonScalar('$.labels.type') . ' IN (' . $marks . ')';
            array_push($args, ...$types);
        }
        $skip = array_values(array_filter(array_map('strval', (array) ($filter['types_not'] ?? [])), static fn (string $one): bool => $one !== ''));
        if ($skip !== []) {
            $marks = implode(',', array_fill(0, count($skip), '?'));
            $where[] = $this->jsonScalar('$.labels.type') . ' NOT IN (' . $marks . ')';
            array_push($args, ...$skip);
        }

        return [implode(' AND ', $where), $args];
    }

    /**
     * Sidomenyns tal mot samma rader som listWorking, utan row_json.
     * Filter som inte kan uttryckas här blir -1 och räknas i PHP.
     *
     * @param list<array{0:string,1:array<string,mixed>}> $pending
     * @return array<string, int>
     */
    public function countMenuMatches(array $pending): array
    {
        $out = [];
        $select = [];
        $args = [];
        $ids = [];
        $companies = [];
        $bare = false;
        foreach ($pending as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                continue;
            }
            $id = (string) $pair[0];
            $filter = is_array($pair[1]) ? $pair[1] : [];
            if ($id === '') {
                continue;
            }
            $built = $this->menuMatchWhere($filter);
            if ($built === null) {
                $out[$id] = -1;
                continue;
            }
            [$where, $oneArgs] = $built;
            $select[] = 'SUM(CASE WHEN ' . ($where === '' ? '1' : '(' . $where . ')') . ' THEN 1 ELSE 0 END)';
            array_push($args, ...$oneArgs);
            $ids[] = $id;
            $company = (string) ($filter['company'] ?? '');
            if ($company === 'branch') {
                $company = 'branch';
            }
            if ($company === '') {
                $bare = true;
            } else {
                $companies[$company] = true;
            }
        }
        if ($select === []) {
            return $out;
        }
        $outer = '1 = 1';
        $outerArgs = [flow_tenant_param()];
        if (!$bare && count($companies) === 1) {
            [$companySql, $companyArgs] = $this->companySql((string) array_key_first($companies));
            $outer .= ' AND ' . $companySql . ' AND ' . $this->listStatusSql(false);
            array_push($outerArgs, ...$companyArgs);
        }
        $aggSelect = implode(', ', $select);
        $aggArgs = array_merge($args, $outerArgs);
        // Resultatcachen (nycklad på SQL, args, listrev och hsrev, som cachedCount). Utanför cachen i transaktion.
        [$aggSql] = $this->listAggregateSql($aggSelect, $outer);
        $row = flow_inkorg_result_cached(
            $this->pdo(),
            $aggSql,
            $aggArgs,
            $this->viewPlanMemoOpen(),
            fn (): array => $this->listAggregateRow($aggSelect, $outer, $aggArgs)
        );
        if (!is_array($row)) {
            $row = $this->listAggregateRow($aggSelect, $outer, $aggArgs);
        }
        foreach ($ids as $i => $id) {
            $out[$id] = (int) ($row[$i] ?? 0);
        }

        return $out;
    }

    /**
     * Samma träff som flow_inkorg_thread_matches på en listWorking-rad
     * (kolumnerna skriver över status, deleted och tomt bolag).
     *
     * @param array<string, mixed> $filter
     * @return array{0:string,1:list<mixed>}|null
     */
    private function menuMatchWhere(array $filter): ?array
    {
        if (!empty($filter['review']) || array_key_exists('show', $filter) || trim((string) ($filter['q'] ?? '')) !== '') {
            return null;
        }
        if ((string) ($filter['folder'] ?? '') !== '' || !empty($filter['historik']) || !empty($filter['brand']) || (int) ($filter['priority'] ?? 0) !== 0) {
            return null;
        }
        if (trim((string) ($filter['offer'] ?? '')) !== '' || trim((string) ($filter['queue'] ?? '')) !== '') {
            return null;
        }
        if (!empty($filter['awaiting_quote'])) {
            if (!function_exists('flow_lead_is_lead') || !function_exists('flow_lead_infer_offer')) {
                return ['1 = 0', []];
            }

            return null;
        }
        $types = array_values(array_filter(array_map('strval', (array) ($filter['types'] ?? [])), static fn (string $one): bool => $one !== ''));
        if ($types === ['Skräp']) {
            return null;
        }
        $want = array_values(array_filter(array_map('strval', (array) ($filter['status'] ?? [])), static fn (string $one): bool => $one !== ''));
        if (in_array('closed', $want, true)) {
            return array_diff($want, ['closed']) === [] ? ['1 = 0', []] : null;
        }
        $company = (string) ($filter['company'] ?? '');
        $where = [];
        $args = [];
        if ($company !== '') {
            $column = $company === 'branch' ? 'branch' : $company;
            [$companySql, $companyArgs] = $this->companySql($column);
            $where[] = $companySql;
            array_push($args, ...$companyArgs);
            $where[] = 'CASE WHEN ' . $this->jsonScalar('$.company') . " <> '' THEN " . $this->jsonScalar('$.company') . ' ELSE company END = ?';
            $args[] = $company;
        } else {
            $where[] = 'tenant_id = ?';
            $args[] = flow_tenant_param();
        }
        $where[] = $this->listStatusSql(false);
        if (!empty($filter['deleted'])) {
            $where[] = "list_status = 'deleted'";
        } else {
            $where[] = "(list_status IS NULL OR list_status <> 'deleted')";
        }
        $openIds = [];
        if (function_exists('flow_inkorg_hs_open_cap')) {
            $cap = flow_inkorg_hs_open_cap();
            $openIds = array_map('strval', array_keys((array) ($cap['open'] ?? [])));
        }
        $uncertainArgs = [];
        $uncertainSql = $this->viewUncertainSql($openIds, $uncertainArgs);
        $eff = $this->menuEffStatusSql();
        // Stängningsmärke på en import är stängd före den osäkra statusen, samma ordning som thread_status.
        $marked = '(' . $this->menuImportSql() . ' AND ' . $this->menuClosedMarkerSql() . ')';
        $thread = static function () use ($uncertainSql, $uncertainArgs, $eff, $marked, &$args): string {
            array_push($args, ...$uncertainArgs);

            return 'CASE WHEN ' . $marked . " THEN 'closed' WHEN " . $uncertainSql . " THEN 'closed' WHEN " . $eff . " = '' THEN 'open' ELSE " . $eff . ' END';
        };
        $park = $this->viewParkExpr();
        $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
        // Samma datumprefix som vyplanen. Appens TZ är Stockholm, så det är samma dag som park_date_passed.
        $passed = static function () use ($park, $today, &$args): string {
            $args[] = $today;

            return '(' . $park . " <> '' AND substr(replace(" . $park . ", 'T', ' '), 1, 10) < ?)";
        };
        $hasKind = function_exists('flow_inkorg_filter_has_kind') && flow_inkorg_filter_has_kind($filter);
        $assignee = (string) ($filter['assignee'] ?? '');
        $skip = array_values(array_filter(array_map('strval', (array) ($filter['types_not'] ?? [])), static fn (string $one): bool => $one !== ''));
        $parkView = function_exists('flow_inkorg_filter_is_park_view') && flow_inkorg_filter_is_park_view($filter);
        $limits = $want !== [] || $hasKind || $assignee !== '' || $skip !== [];
        if ($parkView) {
            $statusSql = $thread();
            $marks = implode(',', array_fill(0, count($want), '?'));
            $where[] = $statusSql . ' IN (' . $marks . ')';
            array_push($args, ...$want);
            $where[] = 'NOT ' . $passed();
            $where[] = 'NOT ' . $this->menuClosedMarkerSql();
        } elseif ($limits) {
            $openSql = $thread();
            $dueSql = $thread();
            $where[] = '(' . $openSql . " = 'open' OR (" . $dueSql . " IN ('waiting_customer', 'waiting_supplier') AND " . $passed() . '))';
        }
        $tag = trim((string) ($filter['tag'] ?? ''));
        if ($tag !== '') {
            $where[] = $this->menuTagSql($tag, $args);
        }
        $tagsAny = array_values(array_map('strval', (array) ($filter['tags_any'] ?? [])));
        $tagOr = [];
        $ingen = false;
        foreach ($tagsAny as $one) {
            if ($one === '') {
                continue;
            }
            if ($one === 'ingen') {
                $ingen = true;
                continue;
            }
            $tagOr[] = $this->menuTagSql($one, $args);
        }
        if ($ingen) {
            $tagOr[] = $this->menuIngenSql($args);
        }
        if ($tagOr !== []) {
            $where[] = '(' . implode(' OR ', $tagOr) . ')';
        }
        $oneType = trim((string) ($filter['type'] ?? ''));
        if ($oneType !== '') {
            $types[] = $oneType;
        }
        $types = array_values(array_unique($types));
        if ($types !== []) {
            $marks = implode(',', array_fill(0, count($types), '?'));
            $where[] = $this->jsonScalar('$.labels.type') . ' IN (' . $marks . ')';
            array_push($args, ...$types);
        }
        if ($skip !== []) {
            $marks = implode(',', array_fill(0, count($skip), '?'));
            $where[] = $this->jsonScalar('$.labels.type') . ' NOT IN (' . $marks . ')';
            array_push($args, ...$skip);
        }
        if ($assignee !== '') {
            $cur = $this->jsonScalar('$.assignee');
            if ($assignee === 'none') {
                $where[] = $cur . " = ''";
            } else {
                $me = $assignee;
                if ($assignee === 'me') {
                    $me = function_exists('flow_who_me_person') ? (string) ((flow_who_me_person() ?? [])['id'] ?? '') : '';
                    if ($me === '') {
                        $where[] = '1 = 0';
                    }
                }
                if ($me !== '') {
                    $where[] = 'LOWER(' . $cur . ') = LOWER(?)';
                    $args[] = $me;
                }
            }
        }

        return [implode(' AND ', $where), $args];
    }

    /** Status efter applyListColumns. list_status vinner över JSON när kolumnen finns. */
    private function menuEffStatusSql(): string
    {
        $json = $this->jsonStatusExpr();

        return 'CASE'
            . " WHEN list_status = 'deleted' THEN CASE WHEN " . $json . " <> '' THEN " . $json . " ELSE 'closed' END"
            . " WHEN " . $json . " = 'open' OR list_status = 'open' THEN 'open'"
            . " WHEN list_status IN ('waiting_customer', 'waiting_supplier') AND " . $json . " IN ('', 'closed', 'deleted') THEN list_status"
            . " WHEN list_status = 'closed' AND " . $json . " = '' THEN 'closed'"
            . ' ELSE ' . $json
            . ' END';
    }

    private function menuImportSql(): string
    {
        if ($this->useGenCols()) {
            return '(' . $this->jsonCol('hs_import') . ' = 1)';
        }
        $pred = '(' . $this->jsonScalar('$.import_source') . " = 'helpscout_import' OR " . $this->jsonScalar('$.source') . " = 'helpscout_import')";

        return "(row_json LIKE '%helpscout%import%' AND " . $pred . ')';
    }

    /** Icke-tomt stängningsmärke. Samma nycklar som flow_inkorg_hs_closed_marker, trimmat. */
    private function menuClosedMarkerSql(): string
    {
        if ($this->usePlanCols()) {
            return '(' . $this->planCol('plan_closed') . ' = 2)';
        }
        $parts = [];
        foreach (['$.closed_at', '$.closedAt', '$.hs_closed_at', '$.meta.closed_at', '$.meta.closedAt', '$.meta.hs_closed_at'] as $path) {
            $parts[] = "TRIM(" . $this->jsonScalar($path) . ") <> ''";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /** @param list<mixed> $args */
    private function menuTagSql(string $tag, array &$args): string
    {
        $viewTags = function_exists('flow_inkorg_product_view_tags') ? flow_inkorg_product_view_tags() : [];
        $sql = $this->jsonTagHasSql();
        $args[] = $tag;
        if (!in_array($tag, $viewTags, true)) {
            return $sql;
        }

        return '(' . $sql . ' AND ' . $this->jsonScalar('$.labels.type') . " <> 'Information')";
    }

    /** ingen = ingen produktetikett bland de effektiva etiketterna. @param list<mixed> $args */
    private function menuIngenSql(array &$args): string
    {
        $prod = function_exists('flow_inkorg_product_tag_ids') ? array_values(array_filter(array_map('strval', flow_inkorg_product_tag_ids()))) : [];
        if ($prod === []) {
            return '1';
        }
        $viewTags = function_exists('flow_inkorg_product_view_tags') ? flow_inkorg_product_view_tags() : [];
        $type = $this->jsonScalar('$.labels.type');
        $any = [];
        foreach ($prod as $tag) {
            $any[] = $this->jsonTagHasSql();
            $args[] = $tag;
        }
        $fail = '(' . $type . " <> 'Information' AND (" . implode(' OR ', $any) . '))';
        $kept = array_values(array_diff($prod, $viewTags));
        if ($kept !== []) {
            $info = [];
            foreach ($kept as $tag) {
                $info[] = $this->jsonTagHasSql();
                $args[] = $tag;
            }
            $fail = '(' . $fail . ' OR (' . $type . " = 'Information' AND (" . implode(' OR ', $info) . ')))';
        }

        return 'NOT ' . $fail;
    }

    /** Etikett i $.tags. En platshållare. */
    private function jsonTagHasSql(): string
    {
        $doc = $this->jsonDoc();
        if ($this->isMysql()) {
            return "JSON_CONTAINS(COALESCE(JSON_EXTRACT(" . $doc . ", '$.tags'), JSON_ARRAY()), JSON_QUOTE(?))";
        }

        return "EXISTS (SELECT 1 FROM json_each(COALESCE(json_extract(" . $doc . ", '$.tags'), '[]')) AS je WHERE je.value = ?)";
    }

    /**
     * Samma statusgräns som mappfiltret. list_status closed med JSON-status open är en arbetsrad.
     * NULL räknas som öppen: NOT IN utesluter NULL i SQL. Flaggan ändrar inte predikatet.
     */
    private function listStatusSql(bool $historik): string
    {
        // Sidvisning (GET) läser bara kolumnen. JSON-grenen tolkar row_json för varje stängd rad (958 ms i live);
        // bara när ticken nyligen räknat 0 avvikande rader (countListStatusDrift); annars gäller det fulla predikatet.
        // Tickens egen uppvärmning (countWorking, counts_refresh) använder samma genväg: den värmer bara räkningar
        // som sidan läser färskt, och JSON-grenen kostade 15-19 s var 10:e minut.
        // Genererad kolumn: databasen håller list_open i synk med både list_status och JSON, så ingen drift och ingen genväg behövs.
        if ($this->useGenCols()) {
            return $this->jsonCol('list_open') . ($historik ? ' = 0' : ' = 1');
        }
        $viaTick = !empty($GLOBALS['_FLOW_TICK']);
        if (($viaTick || (function_exists('flow_request_is_web_view') && flow_request_is_web_view())) && $this->columnOnlyIsSafe()) {
            return $historik
                ? "list_status IN ('closed', 'deleted')"
                : "(list_status IS NULL OR list_status = '' OR list_status NOT IN ('closed', 'deleted'))";
        }
        $doc = $this->jsonDoc();
        $openJson = $this->isMysql()
            ? "JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '$.status')) = 'open'"
            : "json_extract(" . $doc . ", '$.status') = 'open'";
        $jsonOpen = '(' . $openJson . ' AND ' . $this->notDeletedSql() . ')';
        if ($historik) {
            return "list_status IN ('closed', 'deleted') AND NOT " . $jsonOpen;
        }

        return "(list_status IS NULL OR list_status = '' OR list_status NOT IN ('closed', 'deleted') OR " . $jsonOpen . ")";
    }

    /**
     * Tick: räknar (SELECT, ingen skrivning av ärenden) stängda/raderade list_status vars JSON säger öppen.
     * Antalet och tidsstämpeln cachas i settings som "tid:antal". Högst ett varv per 6 timmar (21600 s): COUNT med JSON_EXTRACT över hela tabellen är dyr.
     */
    public function countListStatusDrift(bool $force = false): int
    {
        $pdo = $this->pdo();
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        $cached = $this->driftCache($pdo, $driver);
        if (!$force && $cached !== null && (time() - $cached[0]) < 21600) {
            return $cached[1];
        }
        $doc = $this->jsonDoc();
        $openJson = $this->isMysql()
            ? "JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '$.status')) = 'open'"
            : "json_extract(" . $doc . ", '$.status') = 'open'";
        $predicate = $this->useGenCols() ? $this->jsonCol('list_open') . ' = 1' : $openJson . ' AND ' . $this->notDeletedSql();
        $n = (int) $this->withValidJson(fn (): mixed => $this->countClosedListRows($predicate));
        flow_settings_put($pdo, $driver, flow_tenant_settings_key('inkorg_list_drift_count'), time() . ':' . $n);

        return $n;
    }

    /** @return array{0:int,1:int}|null [tidsstämpel, antal] eller null när okänd. */
    private function driftCache(PDO $pdo, string $driver): ?array
    {
        $raw = (string) (flow_settings_value($pdo, $driver, flow_tenant_settings_key('inkorg_list_drift_count')) ?? '');

        return preg_match('/^(\d+):(\d+)$/', $raw, $m) ? [(int) $m[1], (int) $m[2]] : null;
    }

    /** Genvägen kräver en färsk (< 7 h, längre än räkningens 6 h) räkning som är 0. Annars gäller det fulla predikatet. */
    private function columnOnlyIsSafe(): bool
    {
        try {
            $c = $this->driftCache($this->pdo(), $this->isMysql() ? 'mysql' : 'sqlite');
        } catch (Throwable) {
            return false;
        }

        return $c !== null && $c[1] === 0 && (time() - $c[0]) < 25200;
    }

    /** JSON-text. MySQL gör JSON null till strängen "null", som räknas som tom. */
    /** Ogiltig JSON räknas som tomt dokument. Ingen probe: den skannade hela tabellen per höjning. */
    private function jsonDoc(): string
    {
        if ($this->isMysql()) {
            return "IF(JSON_VALID(row_json), row_json, '{}')";
        }

        return "CASE WHEN json_valid(row_json) THEN row_json ELSE '{}' END";
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withValidJson(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            if ($this->jsonGuardForce || !flow_inkorg_json_error_3141($e)) {
                throw $e;
            }
            $this->jsonGuardForce = true;
            $this->jsonValidMemo = false;
            $this->jsonValidRev = null;

            return $fn();
        }
    }

    /**
     * @param callable(): int $run
     */
    private function cachedCount(string $sql, array $args, callable $run): int
    {
        $open = $this->viewPlanMemoOpen();
        $key = self::planCountKey($sql, $args);
        if ($open && isset(self::$planCountMemo[$key]) && is_int(self::$planCountMemo[$key])) {
            return self::$planCountMemo[$key];
        }
        $n = (int) flow_inkorg_result_cached($this->pdo(), $sql, $args, $open, $run);
        if ($open) {
            self::$planCountMemo[$key] = $n;
        }

        return $n;
    }

    private function jsonScalar(string $path): string
    {
        $doc = $this->jsonDoc();
        if ($this->isMysql()) {
            $raw = "JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '" . $path . "'))";
        } else {
            $raw = "json_extract(" . $doc . ", '" . $path . "')";
        }

        return "COALESCE(NULLIF($raw, 'null'), '')";
    }

    private function notDeletedSql(): string
    {
        if (in_array('typ', $this->planSkip, true)) {
            return '(1 = 1)';
        }
        if ($this->useJsonCols()) {
            return '(' . $this->jsonCol('deleted') . ' = 0)';
        }
        $doc = $this->jsonDoc();
        if ($this->isMysql()) {
            $full = "(JSON_EXTRACT(" . $doc . ", '$.deleted') IS NULL OR JSON_EXTRACT(" . $doc . ", '$.deleted') = false OR JSON_EXTRACT(" . $doc . ", '$.deleted') = 0)";
        } else {
            $full = "(json_extract(" . $doc . ", '$.deleted') IS NULL OR json_extract(" . $doc . ", '$.deleted') IN (0, 'false', '0'))";
        }

        return "(row_json NOT LIKE '%\"deleted\"%' OR " . $full . ')';
    }

    /** @return array{0: string, 1: list<string>} */
    private function companySql(string $company): array
    {
        // Fas 4: kunden först, så att varje lista som byggs på bolaget har `tenant_id = ?` på toppnivå.
        $company = mb_substr($company, 0, 32);
        if ($company === 'branch') {
            return ['tenant_id = ? AND company IN (?, ?)', [flow_tenant_param(), 'branch', 'branch']];
        }

        return ['tenant_id = ? AND company = ?', [flow_tenant_param(), $company]];
    }

    /** Skräppost hör inte till Historik. */
    private function notJunkSql(): string
    {
        return flow_inbox_not_junk_sql();
    }

    /**
     * Sidan filtrerar på list_status, som är indexerad. JSON-status läses inte för varje rad.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function historikPageSql(string $company, string $assignee, string $me, string $q): array
    {
        $this->ensureListStatus();
        [$companySql, $args] = $this->companySql($company);
        [$assigneeSql, $assigneeArgs] = $this->historikAssigneeSql($assignee, $me);
        [$searchSql, $searchArgs] = $this->historikSearchSql($q);

        return [
            $companySql . ' AND list_status IN (\'closed\', \'deleted\') AND ' . $this->notJunkSql() . $assigneeSql . $searchSql,
            array_merge($args, [flow_tenant_param()], $assigneeArgs, $searchArgs),
        ];
    }

    /** Träff-id:n från söktabellen, eller null när den inte ska användas (reserv: instr nedan). */
    private function historikSearchDocIds(string $q): ?array
    {
        $hits = SearchDocRepository::on($this->pdo())->searchOrNull('inkorg', $q, ['limit' => SearchDocRepository::READ_CAP]);
        if ($hits === null || count($hits) >= SearchDocRepository::READ_CAP) {
            return null;
        }

        return array_map(static fn (array $h): string => (string) $h['record_id'], $hits);
    }

    /** Tak för kontaktträffar som slås upp till list-id:n. Över taket används kontaktgrenen som underfråga. */
    private const SEARCH_CONTACT_ID_CAP = 400;

    /** @var array<string, list<string>|null> */
    private array $contactListIdsMemo = [];

    /**
     * List-id:n (inkorg_list, denna kund) vars kontakt matchar sökordet, samma predikat som kontaktgrenen. null när det är fler än taket.
     * Memoiseras bara per request (tenant + normaliserat sökord), aldrig mellan requests, så träffarna är alltid färska.
     *
     * @return list<string>|null
     */
    private function historikContactListIds(string $q): ?array
    {
        $memoKey = (int) flow_tenant_param() . '|' . mb_strtolower(trim($q));
        if (array_key_exists($memoKey, $this->contactListIdsMemo)) {
            return $this->contactListIdsMemo[$memoKey];
        }
        $t0 = microtime(true);
        try {
            $found = (new ThreadRepository($this->pdo()))->listIdsByContactSearch($q, self::SEARCH_CONTACT_ID_CAP + 1);
        } catch (Throwable) {
            return null;
        } finally {
            if (function_exists('flow_timing_add')) {
                flow_timing_add('sok_ids', microtime(true) - $t0);
            }
        }

        return $this->contactListIdsMemo[$memoKey] = count($found) > self::SEARCH_CONTACT_ID_CAP ? null : array_values($found);
    }

    /** @return array{0: string, 1: list<string>} */
    private function historikSearchSql(string $q): array
    {
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return ['', []];
        }
        $ids = $this->historikSearchDocIds($q);
        if ($ids !== null) {
            // KOM-176: kontaktträffarna slås upp en gång (cachat per sökord) till list-id:n, så att varje plan, varje sparad vy och
            // den samlade vyplansfrågan bara testar id IN (...) i stället för kontakttabellen per rad. Samma träffar som kontaktgrenen.
            $contactIds = class_exists('ContactRepository') ? $this->historikContactListIds($q) : [];
            if ($contactIds !== null) {
                $all = array_values(array_unique(array_merge($ids, $contactIds)));
                if ($all === []) {
                    return [' AND (1 = 0)', []];
                }

                return [' AND id IN (' . implode(',', array_fill(0, count($all), '?')) . ')', $all];
            }
            // För många kontaktträffar: kontaktgrenen som förut (icke-korrelerad IN).
            $parts = [];
            $args = [];
            if ($ids !== []) {
                $parts[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                $args = $ids;
            }
            $parts[] = ContactRepository::inboxListSearchExistsSql($this->isMysql());
            $args = array_merge($args, [flow_tenant_param(), $q, $q, $q]);

            return [' AND (' . implode(' OR ', $parts) . ')', $args];
        }
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        $expr = function_exists('flow_inkorg_search_text_expr')
            ? flow_inkorg_search_text_expr($driver, $this->listEmailColumn(), false)
            : '';
        if ($expr === '') {
            $mail = $this->listEmailExpr();
            $expr = $this->isMysql()
                ? "LOWER(CONCAT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.search_hay')), ''), ' ', " . $mail . ", ' ', COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.customer_name')), ''), ' ', COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.list_snippet')), '')))"
                : "lower(COALESCE(json_extract(row_json, '$.search_hay'), '') || ' ' || " . $mail . " || ' ' || COALESCE(json_extract(row_json, '$.customer_name'), '') || ' ' || COALESCE(json_extract(row_json, '$.list_snippet'), ''))";
        }
        if ($this->useSearchText()) {
            $col = $this->jsonCol(FLOW_INKORG_SEARCH_TEXT_COL);
            if ($this->isMysql()) {
                $col = '(' . $col . ') COLLATE utf8mb4_bin';
                $hay = "LOWER(CONCAT(COALESCE(" . $col . ", ''), ' ', " . $expr . "))";
            } else {
                $hay = "lower(COALESCE(" . $col . ", '') || ' ' || " . $expr . ")";
            }
        } else {
            $hay = $expr;
        }
        $sql = ' AND (instr(' . $hay . ', ?) > 0';
        $args = [$q];
        if (class_exists('ContactRepository')) {
            $sql .= ' OR ' . ContactRepository::inboxListSearchExistsSql($this->isMysql());
            $args[] = flow_tenant_param();
            $args[] = $q;
            $args[] = $q;
            $args[] = $q;
        }
        $sql .= ')';

        return [$sql, $args];
    }

    private function jsonPath(string $column, string $path): string
    {
        if ($this->isMysql()) {
            return "JSON_UNQUOTE(JSON_EXTRACT($column, '$path'))";
        }

        return "json_extract($column, '$path')";
    }

    /** @return array{0: string, 1: list<string>} */
    private function historikAssigneeSql(string $assignee, string $me): array
    {
        if ($assignee !== 'me' && $assignee !== 'others') {
            return ['', []];
        }
        $expr = $this->isMysql()
            ? "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.assignee')), '')"
            : "COALESCE(json_extract(row_json, '$.assignee'), '')";
        $flat = "LOWER(REPLACE(TRIM(" . $expr . "), ' ', ''))";
        $mine = "LOWER(REPLACE(TRIM(?), ' ', ''))";
        if ($assignee === 'me') {
            if ($me === '') {
                return [' AND 1 = 0', []];
            }

            // Egna Historik: bara personens egna, inte hela otilldelade arkivet.
            // Samma person som Mina: Jonathan L och JonathanL är samma id.
            return [' AND ' . $expr . " <> '' AND " . $flat . ' = ' . $mine, [$me]];
        }

        return [' AND ' . $expr . " <> '' AND " . $flat . ' <> ' . $mine, [$me]];
    }

    private bool $listStatusReady = false;

    private ?bool $listStatusFlag = null;

    private function ensureListStatus(): void
    {
        if ($this->listStatusReady) {
            return;
        }
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        if (function_exists('flow_inkorg_ensure_list_status')) {
            flow_inkorg_ensure_list_status($this->pdo(), $driver);
        }
        $this->listStatusReady = true;
    }

    private function ensureListContact(): bool
    {
        if ($this->listContactReady) {
            return true;
        }
        if (!function_exists('flow_inkorg_ensure_list_contact')) {
            return false;
        }
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        if (!flow_inkorg_ensure_list_contact($this->pdo(), $driver)) {
            return false;
        }
        $this->listContactReady = true;

        return true;
    }

    /** @return list<string> */
    private function contactIdsForEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        $ids = [];
        try {
            foreach (flow_contacts_repo($this->pdo())->selectColumn('contacts', 'id', 'owner_email = ?', [$email]) as $id) {
                $id = trim((string) $id);
                if ($id !== '') {
                    $ids[$id] = $id;
                }
            }
        } catch (Throwable) {
            return [];
        }
        try {
            foreach (flow_contacts_repo($this->pdo())->selectColumn('contact_emails', 'contact_id', 'email = ?', [$email]) as $id) {
                $id = trim((string) $id);
                if ($id !== '') {
                    $ids[$id] = $id;
                }
            }
        } catch (Throwable) {
        }

        return array_values($ids);
    }

    public function countCacheGet(string $key, int $ttl): ?array
    {
        $row = InboxRestRepository::countCacheRow($this->pdo(), mb_substr($key, 0, 191));
        if (!is_array($row)) {
            return null;
        }
        if (time() - (int) ($row['stored_at'] ?? 0) > $ttl) {
            return null;
        }
        $data = json_decode((string) ($row['payload'] ?? ''), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $payload */
    public function countCachePut(string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        $this->cacheUpsert(mb_substr($key, 0, 191), $json);
    }

    public function importCacheGet(string $key): ?array
    {
        try {
            $raw = InboxRestRepository::importCachePayload($this->pdo(), mb_substr($key, 0, 64));
        } catch (Throwable $e) {
            flow_inkorg_trace_event('store.import_cache_catch', $e);

            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $payload */
    public function importCachePut(string $key, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        try {
            $key = mb_substr($key, 0, 64);
            InboxRestRepository::importCacheUpsert($this->pdo(), $this->isMysql(), $key, $json);
        } catch (Throwable) {
        }
    }

    private function cacheUpsert(string $key, string $payload): void
    {
        InboxRestRepository::countCacheUpsert($this->pdo(), $this->isMysql(), mb_substr($key, 0, 191), time(), $payload);
    }

    private ?bool $listBuilt = null;

    private bool $listTouched = false;

    private function touchListThread(string $tid, bool $stamp = true): bool
    {
        if ($this->skipListTouch || $tid === '') {
            return false;
        }
        if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($this->pdo())) {
            // Raden och stämpeln rättas efter commit (flow_inkorg_rev_after_close), annars halkar stämpeln och nästa tick bygger om.
            if ($this->touchOwned === 0) {
                $GLOBALS['_FLOW_IX_LIST_PENDING'][spl_object_id($this->pdo())]['tids'][$tid] = true;
            }

            return false;
        }
        if (!function_exists('flow_inkorg_sql_refresh_thread') && function_exists('flow_inkorg_thread_row')) {
            // Lätta sidor (Notiser, Utskick) laddar inte inkorg_fast.php. Att rensa stämpeln där gjorde att nästa
            // ix_part=counts/app byggde om hela listan (alla mejl och trådar, ~3 s). Raden rättas i stället här.
            foreach (['inkorg_klassning.php', 'inkorg_fast.php'] as $file) {
                require_once dirname(__DIR__, 2) . '/' . $file;
            }
        }
        if (!function_exists('flow_inkorg_sql_refresh_thread')) {
            $this->clearListStamp();
            return false;
        }
        flow_inkorg_sql_refresh_thread($this, $tid, $stamp);

        return true;
    }

    private bool $skipListTouch = false;

    /** Större än 0 medan lockedMessages, lockedThreads, updateMessage och updateThread kör sin egen transaktion: de rättar trådarna själva efter commit, så touch köas inte. */
    private int $touchOwned = 0;

    /** Sann när den yttersta ownTouches själv öppnar transaktionen (ingen yttre): då rättar och stämplar butiken själv efter commit. */
    private bool $ownTx = false;

    /** @param callable(): mixed $fn */
    private function ownTouches(callable $fn): mixed
    {
        if ($this->touchOwned === 0) {
            $this->ownTx = !(function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($this->pdo()));
        }
        $this->touchOwned++;
        try {
            return $fn();
        } finally {
            $this->touchOwned--;
        }
    }

    /**
     * Skrivning med känd tråd som ska lämna listan i synk: var stämpeln färsk före, sätts den till fingerprinten efter,
     * men bara om stämpeln fortfarande har exakt värdet från före-kontrollen (annars har catch-upen eller en annan skrivare
     * rört den, och den lämnas). Är en transaktion öppen köas värdet och stämpeln sätts efter commit.
     * Ett kast lämnar stämpeln orörd (tickens catch-up tar resten). Flaggan för lätt stängning lyfts medan fingerprinten läses.
     *
     * @param callable(): mixed $write
     */
    public function withListStampSync(callable $write): mixed
    {
        $before = $this->listStampFreshValue();
        $out = $write();
        if ($before !== null) {
            if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($this->pdo())) {
                $GLOBALS['_FLOW_IX_LIST_PENDING'][spl_object_id($this->pdo())]['stamp'] ??= $before;
            } else {
                $this->setListStampNow($before);
            }
        }

        return $out;
    }

    /** Ocachad jämförelse stämpel == fingerprint (tom stämpel och sentinel räknas aldrig som färska). */
    public function listStampFresh(): bool
    {
        return $this->listStampFreshValue() !== null;
    }

    /** Stämpelvärdet om det är färskt, annars null. Rev-minnet töms först så att jämförelsen verkligen är ocachad. */
    private function listStampFreshValue(): ?string
    {
        $light = $GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'] ?? null;
        unset($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT']);
        try {
            $this->forgetRevCache();
            $stamp = $this->listStamp();

            return $stamp !== '' && !str_starts_with($stamp, 'catchup|') && $stamp === $this->listFingerprint() ? $stamp : null;
        } finally {
            if ($light !== null) {
                $GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'] = $light;
            }
        }
    }

    private function forgetRevCache(): void
    {
        $id = spl_object_id($this->pdo());
        unset($GLOBALS['_FLOW_IX_MSG_REV'][$id], $GLOBALS['_FLOW_IX_THR_REV'][$id]);
    }

    /**
     * Skrivning i en öppen transaktion: kom ihåg om stämpeln var färsk innan den första skrivningen (värdet, eller '' om inte).
     * Flushen efter commit sätter stämpeln bara när den var färsk här; en redan halkad stämpel välsignas aldrig.
     */
    private function noteStampBefore(): void
    {
        try {
            if ($this->skipListTouch || ($this->touchOwned > 0 && $this->ownTx) || !function_exists('flow_pdo_tx_busy') || !flow_pdo_tx_busy($this->pdo())) {
                return;
            }
            $id = spl_object_id($this->pdo());
            if (!isset($GLOBALS['_FLOW_IX_LIST_PENDING'][$id]['stamp'])) {
                $GLOBALS['_FLOW_IX_LIST_PENDING'][$id]['stamp'] = $this->listStampFreshValue() ?? '';
            }
        } catch (Throwable) {
        }
    }

    /** Sätter stämpeln till fingerprinten, men bara om den fortfarande är exakt $expect (en extra läsning). */
    private function setListStampNow(string $expect): void
    {
        $light = $GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'] ?? null;
        unset($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT']);
        try {
            // Fingerprinten (flera frågor) läses först och stämpeln jämförs direkt före skrivningen: minsta möjliga läs-skriv-fönster.
            // shortcut: en sentinel som sätts mellan jämförelsen och UPDATE skrivs fortfarande över; villkorad UPDATE om det någonsin syns.
            $this->forgetRevCache();
            $fp = $this->listFingerprint();
            if ($this->listStamp() !== $expect) {
                flow_inkorg_trace_event('list_stamp.moved');

                return;
            }
            $this->setListStamp($fp);
        } finally {
            if ($light !== null) {
                $GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'] = $light;
            }
        }
    }

    /**
     * Efter commit: tråd-id som köades medan transaktionen var öppen får sin listrad rättad, och en köad stämpelsättning görs.
     *
     * @param array{tids?: array<string, true>, stamp?: string} $pending
     */
    public function flushPendingListTouches(array $pending): void
    {
        $cap = max(1, (int) ($GLOBALS['_FLOW_INKORG_FLUSH_CAP'] ?? self::LIST_FLUSH_MAX_THREADS));
        $deadline = microtime(true) + (float) ($GLOBALS['_FLOW_INKORG_FLUSH_SECONDS'] ?? self::LIST_FLUSH_MAX_SECONDS);
        $complete = true;
        $done = 0;
        foreach (array_keys($pending['tids'] ?? []) as $tid) {
            $tid = trim((string) $tid);
            if ($tid === '') {
                continue;
            }
            if ($done >= $cap || microtime(true) >= $deadline) {
                // Resten lämnas åt tickens catch-up, och stämpeln sätts inte (den halkar kvar så catch-upen ser dem).
                $complete = false;
                flow_inkorg_trace_event('list_flush.cut');
                break;
            }
            $done++;
            try {
                $fail = $GLOBALS['_FLOW_INKORG_FLUSH_FAIL'] ?? null; // tester: ett kast i flushen
                if ($fail instanceof Throwable) {
                    unset($GLOBALS['_FLOW_INKORG_FLUSH_FAIL']);
                    $GLOBALS['_FLOW_INKORG_FLUSH_SAW_COMMITTING'] = !empty($GLOBALS['_FLOW_PDO_COMMITTING']); // test: flaggan ska vara tom här
                    throw $fail;
                }
                // Stämpeln sätts samlat efter slingan, inte per tråd (en halkad stämpel får inte välsignas).
                $this->touchListThread($tid, false);
            } catch (Throwable $e) {
                $complete = false;
                if ($e instanceof FlowPdoCommitUnknownException || ($e instanceof PDOException && function_exists('flow_pdo_mysql_gone') && flow_pdo_mysql_gone($e))) {
                    flow_inkorg_trace_event('list_flush.gone', $e);
                    break;
                }
            }
        }
        $expect = (string) ($pending['stamp'] ?? '');
        if ($complete && $expect !== '') {
            $this->setListStampNow($expect);
        }
    }

    /** Tak för trådar som rättas direkt efter en commit; resten tar tickens catch-up. */
    private const LIST_FLUSH_MAX_THREADS = 25;

    /** Tidsgräns (s) för samma rättning. */
    private const LIST_FLUSH_MAX_SECONDS = 1.5;

    /** @return list<array<string,mixed>> */
    private function decodeList(PDOStatement $stmt): array
    {
        $dbRows = [];
        foreach ($stmt->fetchAll() as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $dbRows[] = $dbRow;
        }
        $out = [];
        foreach ($dbRows as $dbRow) {
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    /**
     * Öppna arbetsrader, nyast först. Första frågan tar bara listmetadata.
     * row_json hämtas i ett andra steg för de rader sidan visar.
     *
     * @return list<array<string,mixed>>
     */
    public function listWorking(string $company, int $limit = 0, string $beforeAt = '', string $beforeId = ''): array
    {
        $this->backfillListStatus();
        $GLOBALS['_FLOW_LIST_WORKING_CALLS'] = (int) ($GLOBALS['_FLOW_LIST_WORKING_CALLS'] ?? 0) + 1;
        $limit = max(0, $limit);
        $beforeAt = mb_substr($beforeAt, 0, 40);
        $beforeId = mb_substr($beforeId, 0, 191);

        return $this->withJsonColsFallback(function () use ($company, $limit, $beforeAt, $beforeId): array {
            [$companySql, $args] = $this->companySql($company);
            $sql = 'SELECT id, company, list_status, list_at, ' . $this->listEmailSelect() . flow_inbox_list_from_where_sql() . $companySql . ' AND ' . $this->listStatusSql(false);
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
            $metas = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $dbRow) {
                if (is_array($dbRow)) {
                    $metas[] = $dbRow;
                }
            }
            $rows = $this->hydrateListMetas($metas, $limit > 0);
            $GLOBALS['_FLOW_LIST_WORKING_FETCHED'] = (int) ($GLOBALS['_FLOW_LIST_WORKING_FETCHED'] ?? 0) + count($rows);

            return $rows;
        });
    }

    /**
     * row_json bara för de rader sidan visar. Ordningen följer $metas.
     *
     * @param list<array<string,mixed>> $metas
     * @return list<array<string,mixed>>
     */
    private function hydrateListMetas(array $metas, bool $cursor = false): array
    {
        $ids = [];
        foreach ($metas as $meta) {
            $id = (string) ($meta['id'] ?? '');
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        $jsonById = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo()->prepare(flow_inbox_list_row_json_in_sql($marks));
            $stmt->execute(array_merge([flow_tenant_param()], $chunk));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (string) ($row['id'] ?? '');
                if ($id !== '') {
                    $jsonById[$id] = $row['row_json'] ?? '';
                }
            }
        }
        $out = [];
        foreach ($metas as $meta) {
            $id = (string) ($meta['id'] ?? '');
            $dbRow = $meta;
            if (array_key_exists($id, $jsonById)) {
                $dbRow['row_json'] = $jsonById[$id];
            }
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded)) {
                if ($cursor) {
                    $decoded['_list_at'] = (string) ($meta['list_at'] ?? '');
                    $decoded['_list_id'] = (string) ($meta['id'] ?? '');
                }
                $out[] = $decoded;
            }
        }

        return $out;
    }

    public function forgetQueueCounts(): void
    {
        $this->queueCountCache = [];
        self::forgetViewPlanCounts();
    }

    /** Bara request-minnet. Revisionsnyckeln lämnas, så ett test kan läsa resultatcachen. */
    public static function forgetViewPlanMemo(): void
    {
        self::$planCountMemo = [];
        self::$planOfferJsonMemo = [];
    }

    /** Tömmer request-cachen för vyräkningar. Anropas när inkorg_list skrivs, och från tester. */
    public static function forgetViewPlanCounts(): void
    {
        self::forgetViewPlanMemo();
        if (function_exists('flow_hs_import_historik_count_memo_forget')) {
            flow_hs_import_historik_count_memo_forget();
        }
        if (function_exists('flow_inkorg_listrev_touch')) {
            flow_inkorg_listrev_touch();
        }
    }

    /** Tal inne i en transaktion får inte ligga kvar efter rollback. */
    private function viewPlanMemoOpen(): bool
    {
        try {
            return !flow_pdo_tx_busy($this->pdo());
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<mixed> $args */
    private static function planCountKey(string $sql, array $args): string
    {
        $packed = json_encode([$sql, $args], JSON_UNESCAPED_UNICODE);

        return md5(is_string($packed) ? $packed : $sql);
    }

    /** @param array<string, mixed> $plan @return array{0: string, 1: list<mixed>} */
    private function viewPlanCountSql(array $plan): array
    {
        [$where, $args] = $this->viewPlanWhere($plan);
        $sql = flow_inbox_list_count_sql();
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return [$sql, $args];
    }

    /**
     * Kötal. Med kökolumner läses status och assignee där, annars ur row_json.
     * branch räknas som branch. Samma bolag och person läses en gång tills en rad skrivs.
     *
     * @return array{mina:int, otilldelade:int, oppna:int, parkerade:int, stangda:int}
     */
    public function queueCounts(string $company, string $me): array
    {
        $companyKey = $company === 'branch' ? 'branch' : mb_substr($company, 0, 32);
        $meKey = mb_strtolower(str_replace(' ', '', trim($me)));
        $cacheKey = $companyKey . '|' . $meKey;
        if (isset($this->queueCountCache[$cacheKey])) {
            return $this->queueCountCache[$cacheKey];
        }
        $GLOBALS['_FLOW_QUEUE_COUNTS_SQL'] = (int) ($GLOBALS['_FLOW_QUEUE_COUNTS_SQL'] ?? 0) + 1;
        $out = $this->withJsonColsFallback(function () use ($companyKey, $me): array {
            $this->backfillListStatus();
            [$companySql, $args] = $this->companySql($companyKey);
            $status = $this->jsonStatusExpr();
            $assignee = $this->jsonAssigneeExpr();
            $columnOpen = "list_status = 'open'";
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
                SUM(CASE WHEN ' . $shut . ' THEN 1 ELSE 0 END) AS stangda'
                . flow_inbox_list_from_where_sql() . $companySql;
            $stmt = $this->pdo()->prepare($sql);
            $stmt->execute(array_merge($minaArgs, [flow_tenant_param()], $args));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $row = is_array($row) ? $row : [];
            $out = [];
            foreach (['mina', 'otilldelade', 'oppna', 'parkerade', 'stangda'] as $key) {
                $out[$key] = (int) ($row[$key] ?? 0);
            }

            return $out;
        });
        if (!is_array($out)) {
            $out = ['mina' => 0, 'otilldelade' => 0, 'oppna' => 0, 'parkerade' => 0, 'stangda' => 0];
        }
        $this->queueCountCache[$cacheKey] = $out;

        return $out;
    }

    /**
     * Samma WHERE som listan (viewPlanWhere) för flera vyer.
     *
     * @param array<string, array<string, mixed>> $plans vy-id => plan
     * @return array<string, int>
     */
    public function badgeCounts(array $plans): array
    {
        $ids = [];
        $list = [];
        foreach ($plans as $id => $plan) {
            if (!is_string($id) || !is_array($plan)) {
                continue;
            }
            $ids[] = $id;
            $list[] = $plan;
        }
        // En samlad fråga (countViewPlans) i stället för en per vy. Svaret följer indatats ordning.
        $nums = $list === [] ? [] : $this->countViewPlans($list);
        $out = [];
        foreach ($ids as $i => $id) {
            $out[$id] = (int) ($nums[$i] ?? 0);
        }

        return $out;
    }

    /**
     * Ett ärende på id. Läser inte hela trådlistan.
     * Meddelande-id utan egen tråd ger tråden mejlet ligger i.
     */
    public function openThread(string $id): ?array
    {
        $id = mb_substr(trim($id), 0, 191);
        if ($id === '' || !empty($GLOBALS['_FLOW_INKORG_OPENING'])) {
            return null;
        }
        $GLOBALS['_FLOW_INKORG_OPENING'] = true;
        try {
            $GLOBALS['_FLOW_INKORG_OPEN_ONE'] = (int) ($GLOBALS['_FLOW_INKORG_OPEN_ONE'] ?? 0) + 1;
            $tid = $id;
            $msgs = $this->findMessagesByThread($id);
            if ($msgs === []) {
                $one = $this->messagesByIds([$id]);
                $msg = $one[$id] ?? null;
                if (!is_array($msg)) {
                    if ($this->threadsByIds([$id]) === []) {
                        return null;
                    }
                } else {
                    $tid = (string) ($msg['thread_id'] ?? $id);
                    $msgs = $tid === $id ? [$msg] : $this->findMessagesByThread($tid);
                }
            }
            usort($msgs, static fn (array $a, array $b): int => strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? '')));
            $meta = (array) ($this->threadsByIds([$tid])[$tid] ?? []);
            $this->noteDirectRows(count($msgs) + ($meta === [] ? 0 : 1));
            if (!function_exists('flow_inkorg_thread_row')) {
                return null;
            }

            return flow_inkorg_thread_row($tid, $msgs, $meta);
        } finally {
            unset($GLOBALS['_FLOW_INKORG_OPENING']);
        }
    }

    /**
     * Flera ärenden på id, ett svep. Inte hela tabellen.
     * shortcut: högst 200 id, höj om en kontakt ska visa fler ärenden.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function openThreads(array $ids): array
    {
        $want = [];
        foreach ($ids as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id === '') {
                continue;
            }
            $want[$id] = true;
            if (count($want) >= 200) {
                break;
            }
        }
        if ($want === [] || !empty($GLOBALS['_FLOW_INKORG_OPENING']) || !function_exists('flow_inkorg_thread_row')) {
            return [];
        }
        $keys = array_keys($want);
        $msgs = $this->messagesForThreads($keys);
        $meta = $this->threadsByIds($keys);
        $read = 0;
        foreach ($msgs as $list) {
            $read += count($list);
        }
        $this->noteDirectRows($read + count($meta));
        $GLOBALS['_FLOW_INKORG_OPENING'] = true;
        try {
            $out = [];
            foreach ($keys as $tid) {
                $list = $msgs[$tid] ?? [];
                if ($list === [] && !isset($meta[$tid])) {
                    continue;
                }
                usort($list, static fn (array $a, array $b): int => strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? '')));
                $out[] = flow_inkorg_thread_row($tid, $list, (array) ($meta[$tid] ?? []));
            }

            return $out;
        } finally {
            unset($GLOBALS['_FLOW_INKORG_OPENING']);
        }
    }

    /**
     * Tråd-id som kan höra till en kontakt. Inte hela inkorgen.
     * shortcut: högst 200 träffar per fråga, höj om en kontakt har fler ärenden.
     *
     * @param list<string> $emails
     * @return list<string>
     */
    public function threadIdsForContact(string $contactId, array $emails, string $mobile): array
    {
        $found = [];
        $contactId = mb_substr(trim($contactId), 0, 64);
        $clean = [];
        foreach ($emails as $email) {
            $email = mb_strtolower(trim((string) $email));
            if ($email === '' || !str_contains($email, '@')) {
                continue;
            }
            $clean[mb_substr($email, 0, 191)] = true;
            if (count($clean) >= 20) {
                break;
            }
        }
        $emails = array_keys($clean);
        if ($contactId !== '') {
            foreach (array_merge($this->listIdsByContact($contactId), $this->threadIdsByContactJson($contactId)) as $id) {
                $found[$id] = true;
            }
        }
        foreach (array_merge($this->listIdsByEmails($emails), $this->threadIdsByFromAddr($emails)) as $id) {
            $found[$id] = true;
        }
        $mobile = flow_norm_phone(trim($mobile));
        if (preg_match('/^\+46\d{7,10}$/', $mobile) === 1) {
            $national = substr($mobile, 3);
            foreach ([$mobile, '0' . $national, '0046' . $national] as $needle) {
                foreach ($this->threadIdsByMobileNeedle($needle) as $id) {
                    $found[$id] = true;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Sant när en annan rad än de egna har contact_id i JSON. Ett svar, inte hela tabellen.
     *
     * @param list<string> $ownIds
     */
    public function contactIdUsedByOther(string $table, string $contactId, array $ownIds): bool
    {
        if (!in_array($table, ['inkorg_list', 'inkorg_threads'], true) || !flow_sql_ident_ok($table)) {
            return true;
        }
        $contactId = trim($contactId);
        if ($contactId === '') {
            return true;
        }
        $own = [];
        foreach ($ownIds as $id) {
            $id = mb_substr(trim((string) $id), 0, 191);
            if ($id !== '') {
                $own[$id] = true;
            }
        }
        $expr = $this->jsonPath('row_json', '$.contact_id');
        $sql = 'SELECT id FROM ' . $table . ' WHERE tenant_id = ? AND ' . $expr . ' = ?';
        $args = [flow_tenant_param(), $contactId];
        $skip = array_keys($own);
        if ($skip !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($skip), '?')) . ')';
            $args = array_merge($args, $skip);
        }
        $sql .= flow_sql_limit_clause(1);
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        $hit = $stmt->fetchColumn();
        $this->noteDirectRows($hit === false || $hit === null ? 0 : 1);

        return $hit !== false && $hit !== null && (string) $hit !== '';
    }

    /** Nyaste sparade mottagningstiden för en källa (graph-hq). En rad, inte alla mejl. */
    public function latestReceivedUnixForSource(string $source): int
    {
        $source = trim($source);
        if ($source === '' || strlen($source) > 64) {
            return 0;
        }

        return $this->maxReceivedUnixForSource($source);
    }

    /** @param array<string, true> $ids */
    private function collectThreadIds(array &$ids, string $sql, array $args): void
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $this->noteDirectRows(is_array($rows) ? count($rows) : 0);
        foreach (is_array($rows) ? $rows : [] as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
    }

    private function noteDirectRows(int $n): void
    {
        $GLOBALS['_FLOW_INKORG_OPEN_ROWS'] = (int) ($GLOBALS['_FLOW_INKORG_OPEN_ROWS'] ?? 0) + max(0, $n);
    }

}
