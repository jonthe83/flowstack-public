<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/kontakter/AktivitetSql.php';

/**
 * All SQL för affärer (deals, deal_events, deal_links). Varje fråga börjar med tenant_id = ? från flow_tenant_param(),
 * aldrig från indata, och alla värden är bundna parametrar. Affärer raderas aldrig: deleted_at döljer dem, och
 * en koppling döljs med removed_at. Ingen kod här skickar något utåt (se tests/affar_inga_utskick_test.php).
 */
final class FlowDealRepository
{
    private const COLS = 'id, name, contact_id, amount_ore, step, status, assignee, expected_close, note, next_step_text, next_step_date, company, created_by, created_at, updated_at';

    public function __construct(private PDO $pdo)
    {
    }

    private function tenant(): int
    {
        return flow_tenant_param();
    }

    /** Bolagsfiltret som listorna använder (flow_record_company_allowed); räknarna ska ge samma antal som listan. */
    private static function companyOk(mixed $company): bool
    {
        return !function_exists('flow_record_company_allowed') || flow_record_company_allowed($company);
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    /** Skapar tabellerna när appen får (flow_schema_ddl_allowed). Deployen kör schemat annars. */
    public function ensure(): void
    {
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_deal_tables($this->pdo, $this->driver());
        }
    }

    /** Kör $fn med ett repository på transaktionens anslutning. Affär och händelse sparas alltid ihop. */
    private function atomic(callable $fn): mixed
    {
        if (!function_exists('flow_pdo_transaction')) {
            return $fn($this);
        }

        return flow_pdo_transaction($this->pdo, static fn (PDO $tx): mixed => $fn(new self($tx)));
    }

    /** @param \Closure(): mixed $fn */
    private function guardWrite(\Closure $fn): mixed
    {
        try {
            $this->ensure(); // bara när appen får skapa tabeller; deployens schema_runner gör annars jobbet
            return $fn();
        } catch (PDOException $e) {
            error_log('deals: ' . substr($e->getMessage(), 0, 200));
            // InvalidArgumentException: bara den visar texten (422) i flow_public_error_text.
            throw new InvalidArgumentException('Kunde inte spara affären.');
        }
    }

    /** @param array<string, mixed> $f name, contact_id, amount_ore, step, status, assignee, expected_close, note, company, created_by, now */
    private function insertRow(array $f): int
    {
        $this->pdo->prepare(
            'INSERT INTO deals (tenant_id, name, contact_id, amount_ore, step, status, assignee, expected_close, note, company, created_by, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->tenant(), $f['name'], $f['contact_id'], $f['amount_ore'], $f['step'], $f['status'], $f['assignee'],
            $f['expected_close'], $f['note'], $f['company'], $f['created_by'], $f['now'], $f['now'],
        ]);

        return (int) $this->pdo->lastInsertId(); // egna AUTO_INCREMENT-tabeller, som contact_notes
    }

    public function addEvent(int $dealId, string $kind, ?string $body, string $author, string $now): void
    {
        $this->pdo->prepare('INSERT INTO deal_events (tenant_id, deal_id, kind, body, author_name, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->tenant(), $dealId, $kind, $body, mb_substr($author, 0, 191), $now]);
    }

    /** Ny affär och händelsen «created» i en transaktion. @param array<string, mixed> $f */
    public function createWithEvent(array $f, string $author): int
    {
        return (int) $this->guardWrite(fn (): int => (int) $this->atomic(static function (self $r) use ($f, $author): int {
            $id = $r->insertRow($f);
            $r->addEvent($id, 'created', 'Affären skapad.', $author, (string) $f['now']);

            return $id;
        }));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM deals WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$this->tenant(), $id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Affärer för listan. $filter: open | won | lost | all (fast match, ingen indata i SQL-texten).
     * $q söker i affärens namn och i de kontakter som sökningen redan hittat ($contactIds).
     *
     * @param list<string> $contactIds
     * @return list<array<string, mixed>>
     */
    public function listFor(string $filter, ?string $assignee, string $q, array $contactIds, int $limit = 500): array
    {
        $args = [$this->tenant()];
        [$extra, $extraArgs] = match ($filter) {
            'won' => [' AND status = ? AND step = ?', ['open', 'vunnen']],
            'lost' => [' AND status = ?', ['lost']],
            'all' => ['', []],
            default => [' AND status = ? AND step <> ?', ['open', 'vunnen']],
        };
        $sql = 'SELECT ' . self::COLS . ' FROM deals WHERE tenant_id = ? AND deleted_at IS NULL';
        $sql .= $extra;
        array_push($args, ...$extraArgs);
        if ($assignee !== null && $assignee !== '') {
            $sql .= ' AND assignee = ?';
            $args[] = $assignee;
        }
        $q = trim($q);
        if ($q !== '') {
            // ! som escape-tecken: fungerar likadant i MySQL och SQLite (backslash är olika i de två).
            $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $or = "name LIKE ? ESCAPE '!'";
            $args[] = $like;
            $contactIds = array_slice(array_values(array_unique(array_filter($contactIds, static fn ($v): bool => is_string($v) && $v !== ''))), 0, 50);
            if ($contactIds !== []) {
                $or .= ' OR contact_id IN (' . implode(',', array_fill(0, count($contactIds), '?')) . ')';
                array_push($args, ...$contactIds);
            }
            $sql .= ' AND (' . $or . ')';
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC' . flow_sql_limit_clause($limit);
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** @return list<array{status:string,step:string,n:int,sum_ore:int}> */
    public function counts(?string $assignee): array
    {
        $args = [$this->tenant()];
        $sql = 'SELECT status, step, company, COUNT(*) AS n, COALESCE(SUM(amount_ore), 0) AS sum_ore FROM deals WHERE tenant_id = ? AND deleted_at IS NULL';
        if ($assignee !== null && $assignee !== '') {
            $sql .= ' AND assignee = ?';
            $args[] = $assignee;
        }
        try {
            $st = $this->pdo->prepare($sql . ' GROUP BY status, step, company');
            $st->execute($args);
            $sum = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!self::companyOk($r['company'])) {
                    continue;
                }
                $k = (string) $r['status'] . '|' . (string) $r['step'];
                $sum[$k] ??= ['status' => (string) $r['status'], 'step' => (string) $r['step'], 'n' => 0, 'sum_ore' => 0];
                $sum[$k]['n'] += (int) $r['n'];
                $sum[$k]['sum_ore'] += (int) $r['sum_ore'];
            }

            return array_values($sum);
        } catch (PDOException) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public function forContact(string $contactId, int $cap): array
    {
        try {
            $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM deals WHERE tenant_id = ? AND contact_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC, id DESC' . flow_sql_limit_clause(max(1, $cap)));
            $st->execute([$this->tenant(), $contactId]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    public function countForContact(string $contactId): int
    {
        try {
            $st = $this->pdo->prepare('SELECT company, COUNT(*) AS n FROM deals WHERE tenant_id = ? AND contact_id = ? AND deleted_at IS NULL GROUP BY company');
            $st->execute([$this->tenant(), $contactId]);
            $n = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $n += self::companyOk($r['company']) ? (int) $r['n'] : 0;
            }

            return $n;
        } catch (PDOException) {
            return 0;
        }
    }

    /**
     * Antal affärer per kontakt, en fråga för alla id (sök-räknaren).
     *
     * @param list<string> $ids
     * @return array<string, int>
     */
    public function countsForContacts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($v): bool => is_string($v) && $v !== '')));
        if ($ids === []) {
            return [];
        }
        try {
            $st = $this->pdo->prepare(
                'SELECT contact_id, company, COUNT(*) AS n FROM deals WHERE tenant_id = ? AND deleted_at IS NULL AND contact_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY contact_id, company'
            );
            $st->execute(array_merge([$this->tenant()], $ids));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (self::companyOk($r['company'])) {
                    $out[(string) $r['contact_id']] = ($out[(string) $r['contact_id']] ?? 0) + (int) $r['n'];
                }
            }

            return $out;
        } catch (PDOException) {
            return [];
        }
    }

    /**
     * Senaste ändring av en affär per kontakt («Senast i kontakt»). deals.updated_at rörs av redigering, stegbyte, anteckning och
     * borttagning (update, setStepWithEvent, noteWithEvent, softDeleteWithEvent), inte av länkning. Raderade affärer räknas inte.
     * En fråga för alla id; bolagsfiltret som listorna använder tillämpas i PHP.
     *
     * @param list<string> $ids
     * @return array<string,string> kontakt-id => updated_at
     */
    public function lastUpdateForContacts(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($v): bool => is_string($v) && $v !== '')));
        if ($ids === []) {
            return [];
        }
        try {
            $st = $this->pdo->prepare(
                'SELECT contact_id, company, MAX(updated_at) AS last_at FROM deals WHERE tenant_id = ? AND deleted_at IS NULL AND contact_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY contact_id, company'
            );
            $st->execute(array_merge([$this->tenant()], $ids));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cid = (string) $r['contact_id'];
                $at = (string) $r['last_at'];
                if (self::companyOk($r['company']) && $at !== '' && $at > ($out[$cid] ?? '')) {
                    $out[$cid] = $at;
                }
            }

            return $out;
        } catch (PDOException) {
            return [];
        }
    }

    /**
     * Underfråga: kontakter med en affär ändrad från och med $from (Y-m-d H:i:s). Okorrelerad, eget tenant-villkor, aldrig NULL-id.
     * Bolagsfiltret kan inte uttryckas här: en affär i ett bolag användaren inte ser räknas som aktivitet. Tabellen saknas: tomt fragment.
     *
     * @return array{sql:string,args:list<mixed>}
     */
    public function updatedContactsSql(string $from): array
    {
        return $this->fragment("AND updated_at >= ?", [$from]);
    }

    /**
     * Underfråga: kontakter med minst en öppen, ej raderad affär (snabbvalet «Har öppen affär»). Öppen = som affärslistans filter «Öppna»:
     * status open och steget inte vunnen (en vunnen affär har status open men är avslutad).
     *
     * @return array{sql:string,args:list<mixed>}
     */
    public function openContactsSql(): array
    {
        return $this->fragment("AND status = 'open' AND step <> 'vunnen'", []); // som listans «Öppna» (listFor): vunnen och förlorad är stängda
    }

    /**
     * @param list<mixed> $args
     * @return array{sql:string,args:list<mixed>}
     */
    private function fragment(string $cond, array $args): array
    {
        try { // tabellen skapas av deployen; saknas den finns inga affärer
            $this->pdo->prepare('SELECT 1 FROM deals WHERE tenant_id = ? LIMIT 1')->execute([$this->tenant()]);
        } catch (PDOException) {
            return ['sql' => '', 'args' => []];
        }

        return [
            'sql' => 'SELECT ' . FlowKontaktAktivitetSql::contactIdExpr($this->pdo) . " FROM deals WHERE tenant_id = ? AND contact_id IS NOT NULL AND contact_id <> '' AND deleted_at IS NULL " . $cond,
            'args' => array_merge([$this->tenant()], $args),
        ];
    }

    /**
     * Tidslinjen: kontaktens affärer, senast ändrad först, högst $limit (1..50). Bolagsfiltret tillämpas i PHP (som kortets Affärer-ruta).
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return list<array<string, mixed>> id, name, amount_ore, step, status, company, ev_at
     */
    public function timelineRowsForContact(string $contactId, ?array $cursor, int $limit): array
    {
        $cur = FlowKontaktAktivitetSql::cursorWhere('updated_at', 'id', $cursor, true);
        try {
            $st = $this->pdo->prepare(
                'SELECT id, name, amount_ore, step, status, company, updated_at AS ev_at FROM deals WHERE tenant_id = ? AND contact_id = ? AND deleted_at IS NULL'
                . $cur['sql'] . ' ORDER BY updated_at DESC, id DESC' . flow_sql_limit_clause(max(1, min(50, $limit)))
            );
            $st->execute(array_merge([$this->tenant(), $contactId], $cur['args']));

            return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn (array $d): bool => self::companyOk($d['company'])));
        } catch (PDOException) {
            return [];
        }
    }

    /**
     * Ändrar fälten (vitlista, aldrig indatanycklar). Sant om en rad ändrades. $stepChange (step, eventBody, author) byter steget i samma
     * transaktion, så fält och steg sparas båda eller ingetdera. @param array<string, mixed> $f
     *
     * @param array{step:string,eventBody:string,author:string}|null $stepChange
     */
    public function update(int $id, array $f, ?array $stepChange = null): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $f, $stepChange): bool {
            $st = $r->pdo->prepare('UPDATE deals SET name = ?, contact_id = ?, company = ?, amount_ore = ?, assignee = ?, expected_close = ?, note = ?, next_step_text = ?, next_step_date = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$f['name'], $f['contact_id'], $f['company'], $f['amount_ore'], $f['assignee'], $f['expected_close'], $f['note'], $f['next_step_text'] ?? null, $f['next_step_date'] ?? null, $f['now'], $r->tenant(), $id]);
            $changed = $st->rowCount() > 0;
            if ($stepChange !== null) { // även när fälten var oförändrade (MySQL rowCount 0)
                $r->pdo->prepare('UPDATE deals SET step = ?, status = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL')
                    ->execute([$stepChange['step'], 'open', $r->tenant(), $id]);
                $r->addEvent($id, 'step', $stepChange['eventBody'], $stepChange['author'], (string) $f['now']);
            }

            return $changed;
        }));
    }

    /** Steg/läge och händelsen i en transaktion. Sant om en rad ändrades. */
    public function setStepWithEvent(int $id, string $step, string $status, string $eventKind, string $eventBody, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $step, $status, $eventKind, $eventBody, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE deals SET step = ?, status = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$step, $status, $now, $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $r->addEvent($id, $eventKind, $eventBody, $author, $now);

            return true;
        }));
    }

    /** Anteckning på tidslinjen. Sant om affären finns i tenanten. */
    public function noteWithEvent(int $id, string $body, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $body, $author, $now): bool {
            // SELECT först: MySQL räknar bara ändrade rader, och två anteckningar i samma sekund ändrar inte updated_at.
            $has = $r->pdo->prepare('SELECT id FROM deals WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $has->execute([$r->tenant(), $id]);
            if ($has->fetchColumn() === false) {
                return false;
            }
            $r->pdo->prepare('UPDATE deals SET updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL')->execute([$now, $r->tenant(), $id]);
            $r->addEvent($id, 'note', $body, $author, $now);

            return true;
        }));
    }

    /** Nästa steg och datum i en transaktion. Sant om affären finns i tenanten. */
    public function setNextStep(int $id, ?string $text, ?string $date, string $eventBody, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $text, $date, $eventBody, $author, $now): bool {
            $has = $r->pdo->prepare('SELECT id FROM deals WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $has->execute([$r->tenant(), $id]);
            if ($has->fetchColumn() === false) {
                return false;
            }
            $r->pdo->prepare('UPDATE deals SET next_step_text = ?, next_step_date = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL')
                ->execute([$text, $date, $now, $r->tenant(), $id]);
            $r->addEvent($id, 'next_step', $eventBody, $author, $now);

            return true;
        }));
    }

    /** «Ta bort» = dölj (deleted_at). Inget i området raderar rader. */
    public function softDeleteWithEvent(int $id, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE deals SET deleted_at = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$now, $now, $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $r->addEvent($id, 'deleted', 'Affären borttagen.', $author, $now);

            return true;
        }));
    }

    /** @return list<array<string, mixed>> */
    public function events(int $dealId, int $limit = 100): array
    {
        try {
            $st = $this->pdo->prepare('SELECT id, kind, body, author_name, created_at FROM deal_events WHERE tenant_id = ? AND deal_id = ? ORDER BY id DESC' . flow_sql_limit_clause($limit));
            $st->execute([$this->tenant(), $dealId]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public function links(int $dealId): array
    {
        try {
            $st = $this->pdo->prepare('SELECT id, kind, ref_id, created_at FROM deal_links WHERE tenant_id = ? AND deal_id = ? AND removed_at IS NULL ORDER BY id DESC' . flow_sql_limit_clause(50));
            $st->execute([$this->tenant(), $dealId]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    public function findLink(int $dealId, int $linkId): ?array
    {
        try {
            $st = $this->pdo->prepare('SELECT id, kind, ref_id FROM deal_links WHERE tenant_id = ? AND deal_id = ? AND id = ? AND removed_at IS NULL');
            $st->execute([$this->tenant(), $dealId, $linkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /** Koppling och händelsen i en transaktion. Idempotent: redan aktiv koppling ger ingen ny rad. */
    public function linkWithEvent(int $dealId, string $kind, string $refId, string $eventBody, string $author, string $now): void
    {
        $this->guardWrite(fn (): mixed => $this->atomic(static function (self $r) use ($dealId, $kind, $refId, $eventBody, $author, $now): void {
            $st = $r->pdo->prepare('SELECT id, removed_at FROM deal_links WHERE tenant_id = ? AND deal_id = ? AND kind = ? AND ref_id = ?');
            $st->execute([$r->tenant(), $dealId, $kind, $refId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && ($row['removed_at'] ?? null) === null) {
                return;
            }
            if (is_array($row)) {
                $r->pdo->prepare('UPDATE deal_links SET removed_at = NULL, created_by = ?, created_at = ? WHERE tenant_id = ? AND deal_id = ? AND id = ?')
                    ->execute([mb_substr($author, 0, 191), $now, $r->tenant(), $dealId, (int) $row['id']]);
            } else {
                $r->pdo->prepare('INSERT INTO deal_links (tenant_id, deal_id, kind, ref_id, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$r->tenant(), $dealId, $kind, $refId, mb_substr($author, 0, 191), $now]);
            }
            $r->addEvent($dealId, 'link', $eventBody, $author, $now);
        }));
    }

    /** Mjuk borttagning av kopplingen (removed_at) och händelsen. Sant om en aktiv koppling fanns. */
    public function unlinkWithEvent(int $dealId, int $linkId, string $eventBody, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($dealId, $linkId, $eventBody, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE deal_links SET removed_at = ? WHERE tenant_id = ? AND deal_id = ? AND id = ? AND removed_at IS NULL');
            $st->execute([$now, $r->tenant(), $dealId, $linkId]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $r->addEvent($dealId, 'unlink', $eventBody, $author, $now);

            return true;
        }));
    }
}

function flow_deal_repo(PDO $pdo): FlowDealRepository
{
    return new FlowDealRepository($pdo);
}
