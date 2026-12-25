<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/sla.php';

/**
 * All SQL för ärenden (cases, case_events). Varje fråga börjar med tenant_id = ? från flow_tenant_param(),
 * aldrig från indata. Ärenden raderas aldrig: deleted_at döljer dem. Ingen kod här skickar något utåt.
 */
final class FlowCaseRepository
{
    private const COLS = 'id, case_number, subject, contact_id, status, priority, assignee, group_name, source, inbox_thread_id, deal_id, company, created_by, created_at, updated_at, first_reply_at, resolved_at, last_customer_at, last_reply_at';

    public function __construct(private PDO $pdo)
    {
    }

    private function tenant(): int
    {
        return flow_tenant_param();
    }

    /** Koden driftsätts före migreringen: utan klockans kolumner ska ärenden ändå gå att läsa och ändra. */
    private function hasSlaCols(): bool
    {
        return flow_sql_has_column($this->pdo, 'cases', 'sla_paused_at') && flow_sql_has_column($this->pdo, 'cases', 'sla_paused_min');
    }

    private function cols(): string
    {
        return self::COLS . ($this->hasSlaCols() ? ', sla_paused_at, sla_paused_min' : ', NULL AS sla_paused_at, 0 AS sla_paused_min');
    }

    private static function companyOk(mixed $company): bool
    {
        return !function_exists('flow_record_company_allowed') || flow_record_company_allowed($company);
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    public function ensure(): void
    {
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_case_tables($this->pdo, $this->driver());
        }
    }

    private function atomic(callable $fn): mixed
    {
        if (!function_exists('flow_pdo_transaction')) {
            return $fn($this);
        }

        return flow_pdo_transaction($this->pdo, static fn (PDO $tx): mixed => $fn(new self($tx)));
    }

    private function guardWrite(\Closure $fn): mixed
    {
        try {
            $this->ensure();
            return $fn();
        } catch (PDOException $e) {
            error_log('cases: ' . substr($e->getMessage(), 0, 200));
            throw new InvalidArgumentException('Kunde inte spara ärendet.');
        }
    }

    public function nextNumber(): int
    {
        $st = $this->pdo->prepare('SELECT COALESCE(MAX(case_number), 0) + 1 FROM cases WHERE tenant_id = ?');
        $st->execute([$this->tenant()]);

        return (int) $st->fetchColumn();
    }

    /** @param array<string, mixed> $f */
    public function createWithEvent(array $f, string $author): int
    {
        return (int) $this->guardWrite(fn (): int => (int) $this->atomic(static function (self $r) use ($f, $author): int {
            $f['case_number'] = $r->nextNumber();
            $r->pdo->prepare(
                'INSERT INTO cases (tenant_id, case_number, subject, contact_id, status, priority, assignee, group_name, source, inbox_thread_id, deal_id, company, created_by, created_at, updated_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $r->tenant(), $f['case_number'], $f['subject'], $f['contact_id'], $f['status'], $f['priority'], $f['assignee'],
                $f['group_name'], $f['source'], $f['inbox_thread_id'], $f['deal_id'], $f['company'], $f['created_by'], $f['now'], $f['now'],
            ]);
            $id = (int) $r->pdo->lastInsertId();
            $r->addEvent($id, 'created', 'Ärendet skapat.', true, $author, (string) $f['now']);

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
            $sql = 'SELECT ' . $this->cols() . ' FROM cases WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL';
            $st = $this->pdo->prepare($sql);
            $st->execute([$this->tenant(), $id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<string> $contactIds
     * @return list<array<string, mixed>>
     */
    public function listFor(string $filter, ?string $assignee, string $me, string $q, array $contactIds, int $limit = 500): array
    {
        $args = [$this->tenant()];
        [$extra, $extraArgs] = match ($filter) {
            'my_open' => [" AND status IN ('ny','oppen') AND assignee = ?", [$me]],
            'unassigned' => [" AND status IN ('ny','oppen') AND assignee = ''", []],
            'waiting' => [' AND status = ?', ['vantar']],
            'resolved' => [' AND status = ?', ['lost']],
            'all' => ['', []],
            default => [" AND status IN ('ny','oppen') AND assignee = ?", [$me]],
        };
        $sql = 'SELECT ' . $this->cols() . ' FROM cases WHERE tenant_id = ? AND deleted_at IS NULL';
        $sql .= $extra;
        array_push($args, ...$extraArgs);
        if ($assignee !== null && $assignee !== '') {
            $sql .= ' AND assignee = ?';
            $args[] = $assignee;
        }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $or = "subject LIKE ? ESCAPE '!'";
            $args[] = $like;
            $contactIds = array_slice(array_values(array_unique(array_filter($contactIds, static fn ($v): bool => is_string($v) && $v !== ''))), 0, 50);
            if ($contactIds !== []) {
                $or .= ' OR contact_id IN (' . implode(',', array_fill(0, count($contactIds), '?')) . ')';
                array_push($args, ...$contactIds);
            }
            $sql .= ' AND (' . $or . ')';
        }
        // Ärenden med gående klocka först. Domänen sorterar listan.
        // shortcut: över $limit ärenden med gående klocka faller de som ändrats längst tillbaka bort, även försenade; sortera på SLA i SQL om en kund når dit.
        $sql .= " ORDER BY CASE WHEN status IN ('ny','oppen') THEN 0 ELSE 1 END, updated_at DESC, id DESC" . flow_sql_limit_clause($limit);
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** @return array{my_open:int,unassigned:int,waiting:int,resolved:int,all:int} */
    public function counts(string $me): array
    {
        $out = ['my_open' => 0, 'unassigned' => 0, 'waiting' => 0, 'resolved' => 0, 'all' => 0];
        try {
            $st = $this->pdo->prepare('SELECT status, assignee, company, COUNT(*) AS n FROM cases WHERE tenant_id = ? AND deleted_at IS NULL GROUP BY status, assignee, company');
            $st->execute([$this->tenant()]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!self::companyOk($r['company'])) {
                    continue;
                }
                $n = (int) $r['n'];
                $status = (string) $r['status'];
                $who = (string) $r['assignee'];
                $out['all'] += $n;
                if ($status === 'lost') {
                    $out['resolved'] += $n;
                } elseif ($status === 'vantar') {
                    $out['waiting'] += $n;
                } elseif ($who === '' && in_array($status, ['ny', 'oppen'], true)) {
                    $out['unassigned'] += $n;
                    if ($me === '') {
                        $out['my_open'] += $n;
                    }
                } elseif ($who === $me && in_array($status, ['ny', 'oppen'], true)) {
                    $out['my_open'] += $n;
                }
            }
        } catch (PDOException) {
        }

        return $out;
    }

    /** @param array<string, mixed> $f */
    public function update(int $id, array $f): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $f): bool {
            $st = $r->pdo->prepare(
                'UPDATE cases SET subject = ?, contact_id = ?, company = ?, priority = ?, assignee = ?, group_name = ?, updated_at = ?'
                . ' WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL'
            );
            $st->execute([$f['subject'], $f['contact_id'], $f['company'], $f['priority'], $f['assignee'], $f['group_name'], $f['now'], $r->tenant(), $id]);

            return $st->rowCount() > 0;
        }));
    }

    public function setStatus(int $id, string $status, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $status, $author, $now): bool {
            $c = $r->find($id);
            if ($c === null) {
                return false;
            }
            // Klockan: pausen börjar när ärendet väntar eller löses och räknas in när det öppnas igen.
            $pausedAt = $c['sla_paused_at'] ?? (flow_case_sla_stopped((string) $c['status']) ? $r->lastStatusAt($id) : null);
            $pausedMin = (int) $c['sla_paused_min'];
            if (flow_case_sla_stopped($status)) {
                $pausedAt ??= $now;
            } elseif ($pausedAt !== null) {
                $pausedMin += flow_case_sla_minutes((string) $pausedAt, $now);
                $pausedAt = null;
            }
            $resolvedAt = match ($status) {
                'lost' => $now,
                'vantar' => $c['resolved_at'],
                default => null,
            };
            $sla = $r->hasSlaCols();
            $st = $r->pdo->prepare('UPDATE cases SET status = ?, updated_at = ?, resolved_at = ?' . ($sla ? ', sla_paused_at = ?, sla_paused_min = ?' : '') . ' WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$status, $now, $resolvedAt, ...($sla ? [$pausedAt, $pausedMin] : []), $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $label = match ($status) {
                'ny' => 'Ny',
                'oppen' => 'Öppen',
                'vantar' => 'Väntar på kund',
                'lost' => 'Löst',
                default => $status,
            };
            $r->addEvent($id, 'status', 'Status ändrad till ' . $label . '.', true, $author, $now);

            return true;
        }));
    }

    /** Senaste statusbytet: pausens början för ärenden som redan väntade när sla_paused_at infördes. */
    private function lastStatusAt(int $id): ?string
    {
        $st = $this->pdo->prepare("SELECT MAX(created_at) FROM case_events WHERE tenant_id = ? AND case_id = ? AND kind = 'status'");
        $st->execute([$this->tenant(), $id]);
        $at = $st->fetchColumn();

        return is_string($at) && $at !== '' ? $at : null;
    }

    /** Makrots händelse och ändringar i en transaktion. null = värdet ändras inte. */
    public function applyMacro(int $id, string $event, ?string $status, ?string $priority, ?string $assignee, string $author, string $now): void
    {
        $this->guardWrite(fn (): mixed => $this->atomic(static function (self $r) use ($id, $event, $status, $priority, $assignee, $author, $now): void {
            $r->addEvent($id, 'macro', $event, true, $author, $now);
            if ($status !== null) {
                $r->setStatus($id, $status, $author, $now);
            }
            if ($priority !== null) {
                $r->setPriority($id, $priority, $author, $now);
            }
            if ($assignee !== null) {
                $r->setAssignee($id, $assignee, $author, $now);
            }
        }));
    }

    public function setAssignee(int $id, string $assignee, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $assignee, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE cases SET assignee = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$assignee, $now, $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $body = $assignee !== '' ? 'Tilldelad till ' . $assignee . '.' : 'Tilldelningen borttagen.';
            $r->addEvent($id, 'assign', $body, true, $author, $now);

            return true;
        }));
    }

    public function setPriority(int $id, string $priority, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $priority, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE cases SET priority = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$priority, $now, $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $label = match ($priority) {
                'lag' => 'Låg',
                'normal' => 'Normal',
                'hog' => 'Hög',
                'bradskande' => 'Brådskande',
                default => $priority,
            };
            $r->addEvent($id, 'priority', 'Prioritet ändrad till ' . $label . '.', true, $author, $now);

            return true;
        }));
    }

    public function addEvent(int $id, string $kind, ?string $body, bool $isInternal, string $author, string $now): void
    {
        $this->pdo->prepare('INSERT INTO case_events (tenant_id, case_id, kind, body, is_internal, author_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->tenant(), $id, $kind, $body, $isInternal ? 1 : 0, mb_substr($author, 0, 191), $now]);
    }

    public function addReplyEvent(int $id, string $body, string $author, string $now, bool $isFirst): void
    {
        $this->atomic(static function (self $r) use ($id, $body, $author, $now, $isFirst): void {
            $r->addEvent($id, 'public_reply', $body, false, $author, $now);
            $r->markReply($id, $now, $isFirst);
        });
    }

    public function markReply(int $id, string $now, bool $isFirst): void
    {
        if ($isFirst) {
            $this->pdo->prepare('UPDATE cases SET last_reply_at = ?, updated_at = ?, first_reply_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL')
                ->execute([$now, $now, $now, $this->tenant(), $id]);
        } else {
            $this->pdo->prepare('UPDATE cases SET last_reply_at = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL')
                ->execute([$now, $now, $this->tenant(), $id]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function events(int $caseId, int $limit = 100): array
    {
        try {
            $st = $this->pdo->prepare('SELECT id, kind, body, is_internal, author_name, created_at FROM case_events WHERE tenant_id = ? AND case_id = ? ORDER BY id DESC' . flow_sql_limit_clause($limit));
            $st->execute([$this->tenant(), $caseId]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    public function softDeleteWithEvent(int $id, string $author, string $now): bool
    {
        return (bool) $this->guardWrite(fn (): bool => (bool) $this->atomic(static function (self $r) use ($id, $author, $now): bool {
            $st = $r->pdo->prepare('UPDATE cases SET deleted_at = ?, updated_at = ? WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL');
            $st->execute([$now, $now, $r->tenant(), $id]);
            if ($st->rowCount() < 1) {
                return false;
            }
            $r->addEvent($id, 'deleted', 'Ärendet borttaget.', true, $author, $now);

            return true;
        }));
    }

    /** @return list<array<string, mixed>> */
    public function forContact(string $contactId, int $cap): array
    {
        try {
            $sql = 'SELECT ' . $this->cols() . ' FROM cases WHERE tenant_id = ? AND contact_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC, id DESC' . flow_sql_limit_clause(max(1, $cap));
            $st = $this->pdo->prepare($sql);
            $st->execute([$this->tenant(), $contactId]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    public function countForContact(string $contactId): int
    {
        try {
            $st = $this->pdo->prepare('SELECT company, COUNT(*) AS n FROM cases WHERE tenant_id = ? AND contact_id = ? AND deleted_at IS NULL GROUP BY company');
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
}

function flow_case_repo(PDO $pdo): FlowCaseRepository
{
    return new FlowCaseRepository($pdo);
}
