<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället med SQL mot booking_outlook_events, booking_resource_audit
 * och outlook_sync_state. MySQL och SQLite använder samma kolumner.
 * DDL för log_graph_* stannar i flow_log_ensure. Den här klassen skapar
 * bara Outlook-tabellerna, på samma villkor som tidigare.
 */
final class CalendarRepository
{
    /** Fas 4: tenant-tabellerna som ensureTables() skapar. */
    private const TABLES = ['booking_outlook_events', 'booking_resource_audit', 'outlook_sync_state', 'outlook_sync_state_t'];

    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function driver(): string
    {
        $name = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return $name === 'mysql' ? 'mysql' : 'sqlite';
    }

    public function ensureTables(): void
    {
        if ($this->driver() === 'mysql') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS booking_outlook_events (
                    booking_id INT UNSIGNED NOT NULL,
                    tenant_id INT NOT NULL,
                    resource VARCHAR(191) NOT NULL,
                    email VARCHAR(191) NOT NULL,
                    graph_event_id TEXT NOT NULL,
                    show_as VARCHAR(32) NOT NULL DEFAULT \'busy\',
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (booking_id, resource),
                    KEY booking_outlook_email (email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS booking_resource_audit (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    tenant_id INT NOT NULL,
                    created_at DATETIME NOT NULL,
                    booking_id INT UNSIGNED NOT NULL,
                    resources TEXT NOT NULL,
                    dry TINYINT(1) NOT NULL DEFAULT 0,
                    changed TINYINT(1) NOT NULL DEFAULT 0,
                    PRIMARY KEY (id),
                    KEY booking_resource_audit_booking (booking_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS outlook_sync_state (
                    email VARCHAR(191) NOT NULL,
                    tenant_id INT NOT NULL,
                    delta_link TEXT NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            // Etapp 12e: ny tabell med nyckeln (tenant_id, email). Den gamla ligger kvar orörd som läsreserv.
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS outlook_sync_state_t (
                    tenant_id INT NOT NULL,
                    email VARCHAR(191) NOT NULL,
                    delta_link TEXT NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            flow_ensure_tenant_indexes($this->pdo, 'mysql', self::TABLES);
            $this->copyLegacyDeltaIfBatch();

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_outlook_events (
                booking_id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL,
                resource TEXT NOT NULL,
                email TEXT NOT NULL,
                graph_event_id TEXT NOT NULL,
                show_as TEXT NOT NULL DEFAULT \'busy\',
                updated_at TEXT NOT NULL,
                PRIMARY KEY (booking_id, resource)
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS booking_outlook_email ON booking_outlook_events (email)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS booking_resource_audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                created_at TEXT NOT NULL,
                booking_id INTEGER NOT NULL,
                resources TEXT NOT NULL,
                dry INTEGER NOT NULL DEFAULT 0,
                changed INTEGER NOT NULL DEFAULT 0
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS outlook_sync_state (
                email TEXT NOT NULL,
                tenant_id INTEGER NOT NULL,
                delta_link TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, email)
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS outlook_sync_state_t (
                tenant_id INTEGER NOT NULL,
                email TEXT NOT NULL,
                delta_link TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, email)
            )'
        );
        flow_ensure_tenant_indexes($this->pdo, 'sqlite', self::TABLES);
        $this->copyLegacyDeltaIfBatch();
    }

    /**
     * Etapp 12e: kopierar additivt gamla outlook_sync_state till outlook_sync_state_t, en kund i taget (tenant-spärren kräver
     * `tenant_id = ?`). Idempotent: nyckeln hoppar över det som redan finns, så en nyare rad i nya tabellen vinner. Bara kunder som
     * finns i tenants kopieras. Rader med okänd kund (NULL, 0 eller ett id som inte finns) gissas aldrig till kund 1: de ligger kvar,
     * orörda, i gamla tabellen. Inget raderas eller skrivs över. Fel loggas och sidan fortsätter (reserven läser gamla tabellen).
     */
    public function copyLegacyDelta(): void
    {
        $ignore = $this->driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $copy = $ignore . ' INTO outlook_sync_state_t (tenant_id, email, delta_link, updated_at) '
            . 'SELECT tenant_id, email, delta_link, updated_at FROM outlook_sync_state WHERE tenant_id = ?';
        $left = 'SELECT COUNT(*) FROM outlook_sync_state o WHERE o.tenant_id = ? AND NOT EXISTS '
            . '(SELECT 1 FROM outlook_sync_state_t n WHERE n.tenant_id = ? AND n.email = o.email)';
        try {
            $ids = $this->pdo->query('SELECT id FROM tenants WHERE id >= 1')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            return; // tenants saknas före tenant-migreringen: väntat, nästa körning tar det
        }
        foreach ($ids as $id) {
            try {
                $this->pdo->prepare($copy)->execute([(int) $id]);
                $check = $this->pdo->prepare($left);
                $check->execute([(int) $id, (int) $id]);
                $n = (int) $check->fetchColumn();
                if ($n > 0) {
                    error_log('outlook_sync_state: ' . $n . ' rader kunde inte kopieras till nya tabellen för kund ' . (int) $id);
                }
            } catch (PDOException $e) {
                // Gamla tabellen utan tenant_id före migreringen, eller annat fel: nästa kund prövas ändå, gamla tabellen är läsreserv.
                error_log('outlook_sync_state: kopiering för en kund misslyckades (' . $e->getCode() . ')');
            }
        }
    }

    /** Kopieringen hör till migrering, tick och CLI, inte till varje POST (en fråga per kund plus en skrivsats). */
    private function copyLegacyDeltaIfBatch(): void
    {
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if (!empty($GLOBALS['_FLOW_SCHEMA_DDL']) || !empty($GLOBALS['_FLOW_TICK']) || $sapi === 'cli' || $sapi === 'phpdbg') {
            $this->copyLegacyDelta();
        }
    }

    public function hasBookingResource(int $bookingId, string $resource): bool
    {
        return (bool) flow_tenant_query($this->pdo, 'SELECT 1 FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ? AND resource = ?', [$bookingId, $resource])->fetchColumn();
    }

    public function insertImported(int $bookingId, string $resource, string $email, string $eventId, string $showAs, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO booking_outlook_events (tenant_id, booking_id, resource, email, graph_event_id, show_as, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)'
        )->execute([$bookingId, $resource, $email, $eventId, $showAs, $now]);
    }

    /** @return list<array<string, mixed>> */
    public function bookingIdRowsForGraph(string $eventId): array
    {
        $rows = flow_tenant_query($this->pdo, 'SELECT booking_id FROM booking_outlook_events WHERE tenant_id = ? AND graph_event_id = ?', [$eventId])->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public function graphEventId(int $bookingId, string $email): mixed
    {
        return flow_tenant_query($this->pdo, 'SELECT graph_event_id FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ? AND email = ? LIMIT 1', [$bookingId, $email])->fetchColumn();
    }

    public function upsertEvent(int $bookingId, string $resource, string $email, string $eventId, string $showAs, string $now): void
    {
        flow_tenant_query($this->pdo, 'DELETE FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ? AND email = ? AND resource <> ?', [$bookingId, $email, $resource]);
        $insert = 'INSERT INTO booking_outlook_events (tenant_id, booking_id, resource, email, graph_event_id, show_as, updated_at)
             VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)';
        if ($this->driver() === 'mysql') {
            $upsert = $insert . '
                 ON DUPLICATE KEY UPDATE email = VALUES(email), graph_event_id = VALUES(graph_event_id), show_as = VALUES(show_as), updated_at = VALUES(updated_at)';
        } else {
            $upsert = $insert . '
             ON CONFLICT(booking_id, resource) DO UPDATE SET
                email = excluded.email,
                graph_event_id = excluded.graph_event_id,
                show_as = excluded.show_as,
                updated_at = excluded.updated_at';
        }
        // Fas 4: PRIMARY KEY (booking_id, resource) är global tills DEFAULT 1 tas bort. Upsert bara på egen rad.
        flow_tenant_upsert($this->pdo, 'booking_outlook_events', ['booking_id' => $bookingId, 'resource' => $resource], $insert, $upsert, [$bookingId, $resource, $email, $eventId, $showAs, $now]);
    }

    public function deleteByBookingEmail(int $bookingId, string $email): void
    {
        flow_tenant_query($this->pdo, 'DELETE FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ? AND email = ?', [$bookingId, $email]);
    }

    /** @return list<array<string, mixed>> */
    public function eventsForBooking(int $bookingId): array
    {
        $rows = flow_tenant_query($this->pdo, 'SELECT booking_id, resource, email, graph_event_id, show_as FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ? ORDER BY resource', [$bookingId])->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    /** @return PDOStatement|false */
    public function graphEventIdStatement(): PDOStatement|false
    {
        return flow_tenant_query($this->pdo, 'SELECT graph_event_id FROM booking_outlook_events WHERE tenant_id = ?');
    }

    /** @return list<array<string, mixed>> */
    public function resourceRows(int $bookingId): array
    {
        $rows = flow_tenant_query($this->pdo, 'SELECT resource, email, show_as FROM booking_outlook_events WHERE tenant_id = ? AND booking_id = ?', [$bookingId])->fetchAll();

        return is_array($rows) ? $rows : [];
    }

    public function insertAudit(string $now, int $bookingId, string $resources, int $dry, int $changed): void
    {
        $this->pdo->prepare(
            'INSERT INTO booking_resource_audit (tenant_id, created_at, booking_id, resources, dry, changed) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        )->execute([$now, $bookingId, $resources, $dry, $changed]);
    }

    /** Ny tabell först, sedan gamla (samma kund) när raden saknas. Okänd kund nekas av flow_tenant_param, aldrig kund 1 som reserv. */
    public function deltaLink(string $email): mixed
    {
        try {
            $link = flow_tenant_query($this->pdo, 'SELECT delta_link FROM outlook_sync_state_t WHERE tenant_id = ? AND email = ?', [$email])->fetchColumn();
            if ($link !== false) {
                return $link;
            }
        } catch (PDOException $e) {
            error_log('outlook_sync_state_t saknas ännu, läser gamla tabellen (' . $e->getCode() . ')'); // före migreringen
        }

        return flow_tenant_query($this->pdo, 'SELECT delta_link FROM outlook_sync_state WHERE tenant_id = ? AND email = ?', [$email])->fetchColumn();
    }

    /** Skriver ny tabell och dubbelt i gamla (äldre kod läser den). Samma kund i båda, aldrig en annan kunds rad. */
    public function saveDelta(string $email, string $link, string $now): void
    {
        $insertNew = 'INSERT INTO outlook_sync_state_t (tenant_id, email, delta_link, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $insertOld = 'INSERT INTO outlook_sync_state (tenant_id, email, delta_link, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        $mysql = $this->driver() === 'mysql';
        $dup = ' ON DUPLICATE KEY UPDATE delta_link = VALUES(delta_link), updated_at = VALUES(updated_at)';
        $set = ' DO UPDATE SET delta_link = excluded.delta_link, updated_at = excluded.updated_at';
        $upsertNew = $insertNew . ($mysql ? $dup : ' ON CONFLICT(tenant_id, email)' . $set);
        // Gamla tabellen kan ha nyckeln (email) eller (tenant_id, email): inget konfliktmål i SQLite.
        $upsertOld = $insertOld . ($mysql ? $dup : ' ON CONFLICT' . $set);
        $newOk = true;
        try {
            flow_tenant_upsert($this->pdo, 'outlook_sync_state_t', ['email' => $email], $insertNew, $upsertNew, [$email, $link, $now]);
        } catch (PDOException $e) {
            if (!flow_pdo_is_missing_table($e)) {
                throw $e; // bara «tabellen saknas» sväljs, annars kunde en sparning försvinna tyst
            }
            $newOk = false; // tabellen finns inte före migreringen: gamla bär ensam tills dess
            error_log('outlook_sync_state_t kunde inte skrivas (' . $e->getCode() . ')');
        }
        // flow_tenant_upsert skyddar även medan gamla tabellen har nyckeln (email).
        try {
            flow_tenant_upsert($this->pdo, 'outlook_sync_state', ['email' => $email], $insertOld, $upsertOld, [$email, $link, $now]);
        } catch (PDOException $e) {
            if ($newOk && flow_pdo_is_duplicate($e)) {
                error_log('outlook_sync_state: dubbelskrivning till gamla tabellen nekades (' . $e->getCode() . ')'); // gamla nyckeln är en annan kunds
            } else {
                throw $e;
            }
        }
    }

    public function updateShow(string $showAs, string $now, int $bookingId, string $email): void
    {
        $this->pdo->prepare('UPDATE booking_outlook_events SET show_as = ?, updated_at = ? WHERE tenant_id = ? AND booking_id = ? AND email = ?')
            ->execute([$showAs, $now, flow_tenant_param(), $bookingId, $email]);
    }

    /** @return PDOStatement|false */
    public function allEventsStatement(): PDOStatement|false
    {
        return flow_tenant_query($this->pdo, 'SELECT booking_id, resource, email, graph_event_id, show_as FROM booking_outlook_events WHERE tenant_id = ?');
    }

    /**
     * Läsmätning (Super Flow Admin → Mätning): alla Outlook-händelser för en kund, och hur många av dem
     * som hör till $endedBookingIds (bokningar som slutat). Räknas i PHP, ingen JOIN mot bookings.
     *
     * @param list<int> $endedBookingIds
     * @return array{outlook: int, outlook_slutade: int}
     */
    public function outlookMatningCounts(int $tenant, array $endedBookingIds): array
    {
        $ended = array_flip($endedBookingIds);
        $s = $this->pdo->prepare('SELECT booking_id FROM booking_outlook_events WHERE tenant_id = ?');
        $s->execute([$tenant]);
        $rows = $s->fetchAll(PDO::FETCH_COLUMN);

        return [
            'outlook' => count($rows),
            'outlook_slutade' => count(array_filter($rows, static fn ($id): bool => isset($ended[(int) $id]))),
        ];
    }
}
