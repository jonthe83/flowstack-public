<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * All SQL för «Påminn mig om inget svar» (inkorg_paminnelser). Varje fråga börjar med tenant_id = ? från
 * flow_tenant_param(), aldrig från indata, och alla värden är bundna parametrar. Inget raderas: en borttagen
 * påminnelse får status cancelled. Ingen kod här skickar något utåt (se tests/inkorg_paminnelse_test.php).
 * status: pending (väntar) | fired (ärendet öppnades igen) | cancelled (kund svarade, ändrad eller borttagen).
 */
final class FlowInkorgPaminRepository
{
    private const COLS = 'id, thread_id, message_id, due_date, status, set_by, set_at, fired_at, cancelled_at, cancel_reason';

    public function __construct(private PDO $pdo)
    {
    }

    private function tenant(): int
    {
        return flow_tenant_param();
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    /** Skapar tabellen när appen får (flow_schema_ddl_allowed). Deployens schema_runner gör annars jobbet. */
    public function ensure(): void
    {
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_inkorg_paminnelse_table($this->pdo, $this->driver());
        }
    }

    /** Aktiv (väntande) påminnelse för tråden, annars null. @return array<string, mixed>|null */
    public function pendingFor(string $thread): ?array
    {
        try {
            $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM inkorg_paminnelser WHERE tenant_id = ? AND thread_id = ? AND status = ? ORDER BY id DESC' . flow_sql_limit_clause(1));
            $st->execute([$this->tenant(), $thread, 'pending']);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }

        return is_array($row) ? $row : null;
    }

    /**
     * Ny väntande påminnelse. Tidigare väntande och utlösta på samma tråd ersätts (cancelled/replaced) i samma
     * transaktion; samma message_id igen ger samma rad (uppdateras, aldrig dubbel).
     */
    public function replaceWith(string $thread, string $message, string $due, string $by, string $now): void
    {
        $this->ensure();
        $run = function (PDO $pdo) use ($thread, $message, $due, $by, $now): void {
            $t = $this->tenant();
            $pdo->prepare('UPDATE inkorg_paminnelser SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE tenant_id = ? AND thread_id = ? AND status IN (?, ?) AND message_id <> ?')
                ->execute(['cancelled', $now, 'replaced', $t, $thread, 'pending', 'fired', $message]);
            // Finns raden redan (samma svar igen) uppdateras den; MySQL:s rowCount räknar bara ändrade rader, så vi frågar först.
            $has = $pdo->prepare('SELECT id FROM inkorg_paminnelser WHERE tenant_id = ? AND thread_id = ? AND message_id = ?' . flow_sql_limit_clause(1));
            $has->execute([$t, $thread, $message]);
            if ($has->fetchColumn() !== false) {
                $pdo->prepare('UPDATE inkorg_paminnelser SET due_date = ?, status = ?, set_by = ?, set_at = ?, fired_at = NULL, cancelled_at = NULL, cancel_reason = ? WHERE tenant_id = ? AND thread_id = ? AND message_id = ?')
                    ->execute([$due, 'pending', mb_substr($by, 0, 191), $now, '', $t, $thread, $message]);
            } else {
                $pdo->prepare('INSERT INTO inkorg_paminnelser (tenant_id, thread_id, message_id, due_date, status, set_by, set_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)')
                    ->execute([$thread, $message, $due, 'pending', mb_substr($by, 0, 191), $now]);
            }
        };
        $this->tx($run);
    }

    /** Utlösta påminnelser på tråden ersätts när användaren svarar igen (märket «Inget svar sedan» ska inte bli kvar). */
    public function clearFired(string $thread, string $now): void
    {
        $this->pdo->prepare('UPDATE inkorg_paminnelser SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE tenant_id = ? AND thread_id = ? AND status = ?')
            ->execute(['cancelled', $now, 'replaced', $this->tenant(), $thread, 'fired']);
    }

    /** Nytt datum på den väntande påminnelsen. Sant om det fanns en väntande (även när datumet är det samma som förut). */
    public function changeDue(string $thread, string $due): bool
    {
        if ($this->pendingFor($thread) === null) {
            return false;
        }
        $this->pdo->prepare('UPDATE inkorg_paminnelser SET due_date = ? WHERE tenant_id = ? AND thread_id = ? AND status = ?')
            ->execute([$due, $this->tenant(), $thread, 'pending']);

        return true;
    }

    /** Avbryter den väntande påminnelsen (raden finns kvar). Sant om en rad ändrades. */
    public function cancelPending(string $thread, string $reason, string $now): bool
    {
        $st = $this->pdo->prepare('UPDATE inkorg_paminnelser SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE tenant_id = ? AND thread_id = ? AND status = ?');
        $st->execute(['cancelled', $now, $reason, $this->tenant(), $thread, 'pending']);

        return $st->rowCount() > 0;
    }

    /** Förfallna väntande påminnelser (due_date <= $today), äldst först. @return list<array<string, mixed>> */
    public function due(string $today, int $limit): array
    {
        try {
            $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM inkorg_paminnelser WHERE tenant_id = ? AND status = ? AND due_date <= ? ORDER BY due_date, id' . flow_sql_limit_clause($limit));
            $st->execute([$this->tenant(), 'pending', $today]);

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }

    /** Sätter raden till fired/cancelled. Bara en väntande rad ändras, så två sopningar kan inte dubbla. */
    public function finish(int $id, string $status, string $reason, string $now): void
    {
        $sql = $status === 'fired'
            ? 'UPDATE inkorg_paminnelser SET status = ?, fired_at = ?, cancel_reason = ? WHERE tenant_id = ? AND id = ? AND status = ?'
            : 'UPDATE inkorg_paminnelser SET status = ?, cancelled_at = ?, cancel_reason = ? WHERE tenant_id = ? AND id = ? AND status = ?';
        $this->pdo->prepare($sql)
            ->execute([$status, $now, $reason, $this->tenant(), $id, 'pending']);
    }

    /**
     * Utlösta påminnelser för en lista tråd-id, ett svep (för Att göra: «Inget svar sedan <datum>»). Bara de som utlöstes
     * de senaste 30 dagarna: äldre är glömda, och frågan (och mejlläsningen efter den) växer då inte med tiden.
     *
     * @param list<string> $threads
     * @return array<string, array<string, mixed>> tråd-id => rad
     */
    public function firedFor(array $threads, ?int $now = null): array
    {
        $threads = array_slice(array_values(array_unique(array_filter($threads, static fn ($v): bool => is_string($v) && $v !== ''))), 0, 500);
        if ($threads === []) {
            return [];
        }
        try {
            $st = $this->pdo->prepare('SELECT ' . self::COLS . ' FROM inkorg_paminnelser WHERE tenant_id = ? AND status = ? AND fired_at >= ? AND thread_id IN (' . implode(',', array_fill(0, count($threads), '?')) . ') ORDER BY id' . flow_sql_limit_clause(500));
            $st->execute(array_merge([$this->tenant(), 'fired', flow_inkorg_pamin_stamp(($now ?? time()) - 30 * 86400)], $threads));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['thread_id']] = $r; // nyaste sist vinner
            }

            return $out;
        } catch (PDOException) {
            return [];
        }
    }

    /** @param \Closure(PDO): void $fn */
    private function tx(\Closure $fn): void
    {
        if (!function_exists('flow_pdo_transaction')) {
            $fn($this->pdo);

            return;
        }
        flow_pdo_transaction($this->pdo, static function (PDO $tx) use ($fn): mixed {
            $fn($tx);

            return null;
        });
    }
}
