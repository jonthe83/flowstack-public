<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Write.php';

/**
 * Återkommande bokningar → enskilda händelser i kundens egen kalender, de närmaste 60 dagarna (Kalender våg 2). Samma växel, konton och
 * anrop som Write.php (enkelriktat, attendees tom, ingen inbjudan). Bokningsflödet är orört: tickjobbet «kalender_skriv» jämför seriernas
 * gånger med det som redan är skrivet (sig) och gör bara skillnaden. Så följer flyttade, delade och avbokade gånger med utan egna krokar.
 * Gånger före i dag rörs aldrig. Laddas bara av tick och av läslagret (kund > 1).
 */

const FLOW_MAIL_CALS_DAYS = 60;
const FLOW_MAIL_CALS_PER_TICK = 10; // händelser per konto och tick; tickjobbets tidsgräns gäller också

/** Tabellen mail_calendar_series_events: en rad per kund, konto, serie och gång. Raderas aldrig. Alla frågor har tenant_id i WHERE. */
final class FlowMailCalendarSeries
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_series_events (
                tenant_id INT NOT NULL,
                account_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                series_id INT NOT NULL,
                occ_date VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                starts_at VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                event_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                sig VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                want VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                tries INT NOT NULL DEFAULT 0,
                next_try BIGINT NOT NULL DEFAULT 0,
                ver INT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, account_id, series_id, occ_date),
                KEY mail_calendar_series_events_day (tenant_id, account_id, occ_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');

            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_series_events (
            tenant_id INTEGER NOT NULL,
            account_id TEXT NOT NULL,
            series_id INTEGER NOT NULL,
            occ_date TEXT NOT NULL,
            starts_at TEXT NOT NULL DEFAULT \'\',
            event_id TEXT NOT NULL DEFAULT \'\',
            sig TEXT NOT NULL DEFAULT \'\',
            want TEXT NOT NULL DEFAULT \'\',
            tries INTEGER NOT NULL DEFAULT 0,
            next_try INTEGER NOT NULL DEFAULT 0,
            ver INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (tenant_id, account_id, series_id, occ_date)
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_calendar_series_events_day ON mail_calendar_series_events (tenant_id, account_id, occ_date)');
    }

    /** @return array<string, array<string, mixed>> «serie|datum» => rad, från och med $fromDate */
    public function rows(int $tenant, string $account, string $fromDate): array
    {
        $st = $this->pdo->prepare('SELECT series_id, occ_date, starts_at, event_id, sig, want, tries, next_try, ver FROM mail_calendar_series_events WHERE tenant_id = ? AND account_id = ? AND occ_date >= ?');
        $st->execute([$tenant, $account, $fromDate]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['series_id'] . '|' . $r['occ_date']] = $r;
        }

        return $out;
    }

    /** Tar gången för ett försök. False när en annan tick hann före. @param array<string, mixed>|null $r raden som den lästes */
    public function claim(int $tenant, string $account, int $series, string $occ, ?array $r, string $want, int $tries, string $startsAt): bool
    {
        $now = flow_mail_calendar_write_now();
        $wait = max(FLOW_MAIL_CALW_CLAIM, FLOW_MAIL_CALW_BACKOFF[min($tries, count(FLOW_MAIL_CALW_BACKOFF)) - 1]); // misslyckas försöket gäller väntetiden
        if ($r === null) {
            try {
                $this->pdo->prepare('INSERT INTO mail_calendar_series_events (tenant_id, account_id, series_id, occ_date, starts_at, want, tries, next_try, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$tenant, $account, $series, $occ, $startsAt, $want, $tries, $now + $wait, $now]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    return false;
                }
                throw $e;
            }

            return true;
        }
        $st = $this->pdo->prepare('UPDATE mail_calendar_series_events SET starts_at = ?, want = ?, tries = ?, next_try = ?, updated_at = ? WHERE tenant_id = ? AND account_id = ? AND series_id = ? AND occ_date = ? AND want = ? AND tries = ? AND next_try = ?');
        $st->execute([$startsAt, $want, $tries, $now + $wait, $now, $tenant, $account, $series, $occ, $r['want'], $r['tries'], $r['next_try']]);

        return $st->rowCount() === 1;
    }

    /** Växeln slås på: gånger som misslyckats får nya försök direkt. */
    public function retry(int $tenant, string $account): void
    {
        try {
            $this->pdo->prepare('UPDATE mail_calendar_series_events SET tries = 0, next_try = 0 WHERE tenant_id = ? AND account_id = ? AND tries > 0')->execute([$tenant, $account]);
        } catch (PDOException $e) {
            if (!flow_mail_calendar_write_table_missing($e)) { // tabellen skapas vid deploy
                throw $e;
            }
        }
    }

    /** Lyckat försök. En borttagen händelse höjer ver, så att nästa skapande får ett nytt id hos leverantören. */
    public function done(int $tenant, string $account, int $series, string $occ, string $sig, string $eventId): void
    {
        $this->pdo->prepare('UPDATE mail_calendar_series_events SET sig = ?, event_id = ?, tries = 0, next_try = 0, ver = ver + ?, updated_at = ? WHERE tenant_id = ? AND account_id = ? AND series_id = ? AND occ_date = ?')
            ->execute([$sig, $eventId, $eventId === '' ? 1 : 0, flow_mail_calendar_write_now(), $tenant, $account, $series, $occ]);
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_calendar_series_events. */
function flow_ensure_mail_calendar_series(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowMailCalendarSeries($pdo))->ensure();
}

/**
 * Händelser i kontots kalender som Flowstack själv har lagt dit. Läslagret hoppar över dem: bokningen syns redan.
 *
 * @return array<string, true>
 */
function flow_mail_calendar_written_ids(PDO $pdo, int $tenant, string $account): array
{
    $out = [];
    foreach (['SELECT event_id FROM mail_calendar_events WHERE tenant_id = ? AND account_id = ?', 'SELECT event_id FROM mail_calendar_series_events WHERE tenant_id = ? AND account_id = ?'] as $sql) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$tenant, $account]);
            $out += array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
        } catch (PDOException $e) {
            if (!flow_mail_calendar_write_table_missing($e)) {
                throw $e;
            }
        }
    }
    unset($out['']);

    return $out;
}

/**
 * Gången som den är just nu, läst på nytt före varje anrop. Null när serien inte gick att läsa: då görs inget (listan för fönstret sväljer
 * databasfel, och ett sådant får aldrig tömma kundens kalender). False när gången är avbokad eller borta ur serien.
 *
 * @return array<string, mixed>|false|null
 */
function flow_mail_calendar_series_fresh(FlowPdoStore $store, int $series, string $occ): array|false|null
{
    $repo = flow_booking_series_repo($store->pdo());
    $s = $repo->find($series);
    if ($s === null) {
        return null;
    }
    $hit = ($s['status'] ?? '') === 'active' ? flow_series_dates($s, $occ, $occ) : [];
    if ($hit === []) {
        return false;
    }
    $exc = $repo->exception($series, $occ);

    return ($exc['kind'] ?? '') === 'cancelled' ? false : flow_series_row($s, $exc, $occ, $hit[0][1]);
}

/** Unikt heltal för gången, som boknings-id i Write.php:s anrop (händelse-id hos Google, transactionId hos Microsoft). Kan aldrig vara ett riktigt boknings-id. */
function flow_mail_calendar_series_key(int $series, string $occ, int $ver): int
{
    $day = (int) (new DateTimeImmutable('2000-01-01'))->diff(new DateTimeImmutable($occ))->format('%a');

    return (FLOW_SERIES_ID_BASE + $series * 100000 + $day) * 1000 + $ver % 1000;
}

/**
 * Seriernas del av tickjobbet «kalender_skriv». Anroparen har satt transporternas tidsgräns.
 *
 * @param list<array<string, mixed>> $accounts konton som får skrivas nu (flow_mail_calendar_write_accounts)
 * @return array{count: int, skipped: string}
 */
function flow_mail_calendar_series_tick(int $tenant, PDO $pdo, array $accounts, float $deadline): array
{
    $store = function_exists('flow_store') ? flow_store() : null;
    if (!$store instanceof FlowPdoStore) {
        return ['count' => 0, 'skipped' => ''];
    }
    $repo = new FlowMailCalendarSeries($pdo);
    $from = (new DateTimeImmutable('@' . flow_mail_calendar_write_now()))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
    $to = $from->modify('+' . FLOW_MAIL_CALS_DAYS . ' days');
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $to->format('Y-m-d H:i:s');
    // En gång kan vara flyttad högst 31 dagar från sitt datum i serien.
    $stored = [];
    try {
        foreach ($accounts as $a) {
            $stored[(string) $a['id']] = $repo->rows($tenant, (string) $a['id'], $from->modify('-31 days')->format('Y-m-d'));
        }
    } catch (PDOException $e) {
        if (flow_mail_calendar_write_table_missing($e)) {
            return ['count' => 0, 'skipped' => '']; // tabellen skapas vid deploy
        }
        throw $e;
    }
    $rows = flow_series_rows_for_window($store, $from, $to);
    if (function_exists('flow_calendar_warm_contacts')) {
        flow_calendar_warm_contacts($rows);
    }
    usort($rows, static fn (array $x, array $y): int => strcmp((string) $x['starts_at'], (string) $y['starts_at']));
    // Vad som ska stå hos kontot för gången: signaturen av titel, tid och plats, eller 'del'.
    $plan = static function (array|false $row, string $address) use ($fromSql, $toSql): array {
        $f = $row !== false && (string) $row['starts_at'] >= $fromSql && (string) $row['starts_at'] < $toSql && flow_mail_calendar_write_mine($row, $address)
            ? flow_mail_calendar_write_fields($row) : null;

        return $f === null ? ['del', null] : [substr(hash('sha256', $f['title'] . "\0" . $f['location'] . "\0" . $f['start']->format('c') . "\0" . $f['end']->format('c')), 0, 32), $f];
    };
    $count = 0;
    shuffle($accounts); // ett konto med många gånger får inte alltid gå först
    foreach ($accounts as $a) {
        $id = (string) $a['id'];
        $todo = [];
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['series_id'] . '|' . $row['series_occ'];
            $seen[$key] = true;
            $todo[$key] = $plan($row, (string) $a['address'])[0];
        }
        // Gånger som inte längre finns i serien: bort. Det som redan har varit ligger kvar.
        $gone = [];
        foreach ($stored[$id] as $key => $r) {
            if (!isset($seen[$key]) && (string) $r['starts_at'] >= $fromSql) {
                $gone[$key] = 'del';
            }
        }
        $left = FLOW_MAIL_CALS_PER_TICK;
        foreach ($gone + $todo as $key => $want) {
            $r = $stored[$id][$key] ?? null;
            if ($r === null ? $want === 'del' : (string) $r['sig'] === $want) {
                continue;
            }
            if ($r !== null && (string) $r['want'] === $want && ((int) $r['tries'] >= FLOW_MAIL_CALW_TRIES || (int) $r['next_try'] > flow_mail_calendar_write_now())) {
                continue;
            }
            if ($left-- <= 0) {
                break;
            }
            if ($deadline - microtime(true) < 1.0) {
                return ['count' => $count, 'skipped' => 'tidsgrans'];
            }
            [$sid, $occ] = explode('|', $key);
            $row = flow_mail_calendar_series_fresh($store, (int) $sid, $occ);
            if ($row === null) {
                continue;
            }
            [$now, $f] = $plan($row, (string) $a['address']);
            if ($now !== $want) {
                continue; // ändrades nyss eller lästes ofullständigt: nästa tick räknar om
            }
            $tries = $r !== null && (string) $r['want'] === $want ? (int) $r['tries'] + 1 : 1;
            if (!$repo->claim($tenant, $id, (int) $sid, $occ, $r, $want, $tries, $f !== null ? $f['start']->format('Y-m-d H:i:s') : (string) $r['starts_at'])) {
                continue;
            }
            $eid = null;
            try {
                $eid = flow_mail_calendar_write_call($tenant, $a, [
                    'booking_id' => flow_mail_calendar_series_key((int) $sid, $occ, (int) ($r['ver'] ?? 0)),
                    'event_id' => (string) ($r['event_id'] ?? ''),
                    'want' => $f === null ? 'del' : 'put',
                    'ver' => $f === null ? 0 : (int) hexdec(substr($want, 0, 8)),
                ], $f);
            } catch (Throwable $e) {
                flow_mail_calendar_write_log((string) $a['provider'], $e::class);
            }
            if ($eid === null) {
                if ($tries >= FLOW_MAIL_CALW_TRIES) {
                    flow_mail_calendar_write_log((string) $a['provider'], 'serie: gav upp efter ' . FLOW_MAIL_CALW_TRIES . ' försök');
                }
                break; // kontot svarar inte: resten väntar till nästa tick
            }
            $repo->done($tenant, $id, (int) $sid, $occ, $want, $eid);
            $count++;
        }
    }

    return ['count' => $count, 'skipped' => ''];
}
