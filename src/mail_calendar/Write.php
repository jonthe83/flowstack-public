<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';

/**
 * Bokning → händelse i kundens egen kalender (Mejlkonton PR12, enkelriktat, vilande tills en växel slås på).
 * Kund > 1, och bara för ett kopplat konto med växeln «Lägg bokningar i kalendern» på (av som standard). Hör en bokning (ansvarig person eller kontoadress) till kontot
 * skapas, ändras eller tas en händelse bort i kontots kalender: M365 users/{adress}/events via flow_graph_api (kundens egen koppling), Google calendars/{adress}/events via flow_google_api.
 * Ingenting läses tillbaka till bokningar. Händelsen har bara titel, tid och plats; attendees är alltid tom, så ingen inbjudan eller mejl skickas och ingen send_guard-väg används.
 * Kopplingen bokning ↔ händelse ligger i mail_calendar_events (en rad per kund, bokning och konto: högst en händelse). Ett fel stoppar aldrig bokningen: det loggas
 * utan innehåll och försöks igen i tick (högst FLOW_MAIL_CALW_TRIES gånger, med väntetid). Tenanten kommer ur flow_tenant_config_tenant(), aldrig ur request.
 * Bokningsflödet köar bara (kroken gör aldrig HTTP); tick gör anropen, med tidsgräns och högst en rad per konto och tick.
 * Laddas lat (bara kund > 1): kalendersidan och bokningsflödet för kund 1 laddar inget nytt (calendar_wave_gate_test).
 */

const FLOW_MAIL_CALW_TRIES = 5; // försök per bokning och konto, sedan state 'dead' (loggas en gång)
const FLOW_MAIL_CALW_BACKOFF = [60, 300, 900, 3600]; // sekunder efter misslyckat försök 1..4
const FLOW_MAIL_CALW_CLAIM = 120; // sekunder ett pågående försök håller raden (tick och bokning kör inte samma rad samtidigt)

/** Testkrok för klockan, bara CLI. */
function flow_mail_calendar_write_now(): int
{
    return PHP_SAPI === 'cli' && isset($GLOBALS['_FLOW_MCALW_NOW']) ? (int) $GLOBALS['_FLOW_MCALW_NOW'] : time();
}

/** Växeln per konto (mail_calendar_write) och kopplingen bokning ↔ händelse (mail_calendar_events). Alla frågor har tenant_id i WHERE. */
final class FlowMailCalendarWrite
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_write (
                tenant_id INT NOT NULL,
                account_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                enabled INT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, account_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_events (
                tenant_id INT NOT NULL,
                booking_id INT NOT NULL,
                account_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                event_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
                want VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'put\',
                state VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'todo\',
                tries INT NOT NULL DEFAULT 0,
                next_try BIGINT NOT NULL DEFAULT 0,
                ver INT NOT NULL DEFAULT 1,
                updated_at BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, booking_id, account_id),
                KEY mail_calendar_events_due (tenant_id, state, next_try)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');

            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_write (
            tenant_id INTEGER NOT NULL,
            account_id TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (tenant_id, account_id)
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS mail_calendar_events (
            tenant_id INTEGER NOT NULL,
            booking_id INTEGER NOT NULL,
            account_id TEXT NOT NULL,
            event_id TEXT NOT NULL DEFAULT \'\',
            want TEXT NOT NULL DEFAULT \'put\',
            state TEXT NOT NULL DEFAULT \'todo\',
            tries INTEGER NOT NULL DEFAULT 0,
            next_try INTEGER NOT NULL DEFAULT 0,
            ver INTEGER NOT NULL DEFAULT 1,
            updated_at INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (tenant_id, booking_id, account_id)
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_calendar_events_due ON mail_calendar_events (tenant_id, state, next_try)');
    }

    /** Slår växeln på eller av för kontot hos kunden. Anroparen har kontrollerat att kontot är kundens och synligt. */
    public function setEnabled(int $tenant, string $account, bool $on): bool
    {
        $now = flow_mail_calendar_write_now();
        $up = $this->pdo->prepare('UPDATE mail_calendar_write SET enabled = ?, updated_at = ? WHERE tenant_id = ? AND account_id = ?');
        $up->execute([$on ? 1 : 0, $now, $tenant, $account]);
        if ($up->rowCount() === 1) {
            return true;
        }
        try {
            $this->pdo->prepare('INSERT INTO mail_calendar_write (tenant_id, account_id, enabled, updated_at) VALUES (?, ?, ?, ?)')->execute([$tenant, $account, $on ? 1 : 0, $now]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') { // raden fanns redan med samma värde (MySQL rowCount räknar bara ändrade rader)
                throw $e;
            }
        }

        return true;
    }

    /** @return list<string> kontoid med växeln på hos kunden */
    public function enabledIds(int $tenant): array
    {
        $st = $this->pdo->prepare('SELECT account_id FROM mail_calendar_write WHERE tenant_id = ? AND enabled = 1');
        $st->execute([$tenant]);

        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function isEnabled(int $tenant, string $account): bool
    {
        $st = $this->pdo->prepare('SELECT enabled FROM mail_calendar_write WHERE tenant_id = ? AND account_id = ?');
        $st->execute([$tenant, $account]);

        return (int) $st->fetchColumn() === 1;
    }

    /** @return array<string, mixed>|null */
    public function link(int $tenant, int $booking, string $account): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mail_calendar_events WHERE tenant_id = ? AND booking_id = ? AND account_id = ?');
        $st->execute([$tenant, $booking, $account]);
        $r = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($r) ? $r : null;
    }

    /** Lägger en ny önskan (put eller del) på raden och gör den förfallen nu. Händelse-id behålls. */
    public function queue(int $tenant, int $booking, string $account, string $want): void
    {
        $now = flow_mail_calendar_write_now();
        $up = $this->pdo->prepare("UPDATE mail_calendar_events SET want = ?, state = 'todo', tries = 0, next_try = 0, ver = ver + 1, updated_at = ? WHERE tenant_id = ? AND booking_id = ? AND account_id = ?");
        $up->execute([$want, $now, $tenant, $booking, $account]);
        if ($up->rowCount() === 1) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO mail_calendar_events (tenant_id, booking_id, account_id, want, updated_at) VALUES (?, ?, ?, ?, ?)')->execute([$tenant, $booking, $account, $want, $now]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /**
     * Köar om kontots redan kända rader när växeln slås på: kommande bokningar, och avbokade eller borttagna oavsett datum (de kan ha ändrats medan växeln
     * var av). Allt köas som put; tick gör om till del när bokningen inte längre hör till kontot. Passerade bokningar rörs inte.
     */
    public function requeue(int $tenant, string $account): void
    {
        $now = flow_mail_calendar_write_now();
        $st = $this->pdo->prepare("SELECT booking_id FROM mail_calendar_events WHERE tenant_id = ? AND account_id = ? AND NOT (want = 'del' AND state = 'done')");
        $st->execute([$tenant, $account]);
        foreach (array_chunk(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), 500) as $ids) {
            $ids = array_values(array_diff($ids, flow_booking_repository($this->pdo)->passedIds($ids, date('Y-m-d H:i:s', $now))));
            if ($ids === []) {
                continue;
            }
            $this->pdo->prepare("UPDATE mail_calendar_events SET want = 'put', state = 'todo', tries = 0, next_try = 0, ver = ver + 1, updated_at = ? WHERE tenant_id = ? AND account_id = ? AND booking_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute([$now, $tenant, $account, ...$ids]);
        }
    }

    /** Tar raden för ett försök (optimistiskt: bara om next_try och ver är de vi läste). Annars har tick eller en annan begäran den. */
    public function claim(array $r): bool
    {
        $st = $this->pdo->prepare("UPDATE mail_calendar_events SET next_try = ? WHERE tenant_id = ? AND booking_id = ? AND account_id = ? AND state = 'todo' AND next_try = ? AND ver = ?");
        $st->execute([flow_mail_calendar_write_now() + FLOW_MAIL_CALW_CLAIM, $r['tenant_id'], $r['booking_id'], $r['account_id'], $r['next_try'], $r['ver']]);

        return $st->rowCount() === 1;
    }

    /** Lyckat försök: raden är klar (om ingen ny önskan lagts på under tiden, ver). Händelse-id sparas ändå när det är tomt (utan villkor på ver): en avbokning under skapandet ska hitta händelsen och ta bort den. */
    public function done(array $r, string $eventId): void
    {
        if ($eventId !== '') {
            $this->pdo->prepare("UPDATE mail_calendar_events SET event_id = ? WHERE tenant_id = ? AND booking_id = ? AND account_id = ? AND event_id = ''")
                ->execute([$eventId, $r['tenant_id'], $r['booking_id'], $r['account_id']]);
        }
        $this->pdo->prepare("UPDATE mail_calendar_events SET state = 'done', event_id = ?, tries = 0, next_try = 0, updated_at = ? WHERE tenant_id = ? AND booking_id = ? AND account_id = ? AND ver = ?")
            ->execute([$eventId, flow_mail_calendar_write_now(), $r['tenant_id'], $r['booking_id'], $r['account_id'], $r['ver']]);
    }

    /** Misslyckat försök: räkna upp, vänta längre, efter sista försöket 'dead'. @return bool true när raden gavs upp */
    public function failed(array $r): bool
    {
        $tries = (int) $r['tries'] + 1;
        $dead = $tries >= FLOW_MAIL_CALW_TRIES;
        $wait = FLOW_MAIL_CALW_BACKOFF[min($tries, count(FLOW_MAIL_CALW_BACKOFF)) - 1];
        $this->pdo->prepare('UPDATE mail_calendar_events SET state = ?, tries = ?, next_try = ?, updated_at = ? WHERE tenant_id = ? AND booking_id = ? AND account_id = ? AND ver = ?')
            ->execute([$dead ? 'dead' : 'todo', $tries, flow_mail_calendar_write_now() + $wait, flow_mail_calendar_write_now(), $r['tenant_id'], $r['booking_id'], $r['account_id'], $r['ver']]);

        return $dead;
    }

    /** Förfallna rader hos kunden vars konto fortfarande har växeln på. $account begränsar till ett konto (tick tar en rad per konto, så ett dolt kontos rader aldrig fyller platserna). Senast ändrad först: en ny ändring, även efter ett misslyckat försök, väntar inte bakom kön från påslagningen. @return list<array<string, mixed>> */
    public function due(int $tenant, int $limit, string $account = ''): array
    {
        $st = $this->pdo->prepare("SELECT e.* FROM mail_calendar_events e JOIN mail_calendar_write w ON w.tenant_id = e.tenant_id AND w.account_id = e.account_id AND w.enabled = 1
            WHERE e.tenant_id = ? AND e.state = 'todo' AND e.next_try <= ? AND (? = '' OR e.account_id = ?) ORDER BY e.updated_at DESC, e.next_try, e.booking_id LIMIT ?");
        $st->bindValue(1, $tenant, PDO::PARAM_INT);
        $st->bindValue(2, flow_mail_calendar_write_now(), PDO::PARAM_INT);
        $st->bindValue(3, $account);
        $st->bindValue(4, $account);
        $st->bindValue(5, max(1, min(50, $limit)), PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_calendar_write och mail_calendar_events. */
function flow_ensure_mail_calendar_write(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowMailCalendarWrite($pdo))->ensure();
}

function flow_mail_calendar_write_log(string $provider, string $why): void
{
    error_log('mejlkonto kalender skriv ' . $provider . ' ' . $why); // aldrig adress, titel eller svarskropp
}

/** Sant när kunden (> 1) är kopplad via den delade M365-appen. Då gäller växeln per konto och den gamla, villkorslösa Outlook-vägen i flow_calendar_sync_outlook hoppas över. Kund 1 och kund 2 (egen app): falskt. */
function flow_mail_calendar_write_shared_app(): bool
{
    if (!function_exists('flow_tenant_config_tenant') || flow_tenant_config_tenant() <= 1) {
        return false;
    }
    if (PHP_SAPI === 'cli' && !empty($GLOBALS['_FLOW_MCALW_SHARED_THROW'])) { // testkrok: ett fel i kontrollen
        throw new RuntimeException('test');
    }
    require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';

    return flow_m365_connection()['connected'];
}

/**
 * Slår växeln «Lägg bokningar i kalendern» av eller på för en av kundens synliga brevlådor hos $provider (m365 eller google). Av som standard.
 * Bara kundens egen kontext (flow_tenant_config_tenant), kund > 1, och raden måste vara kundens (tenant i WHERE i find).
 * På: kontots alla kommande bokningar köas, liksom det som ändrats medan växeln var av och det som gavs upp. Tick gör anropen.
 */
function flow_mail_calendar_write_set(int $tenant, string $id, bool $on, string $provider, ?PDO $pdo = null, ?FlowStore $store = null): bool
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if ($tenant <= 1 || !$pdo instanceof PDO || flow_tenant_config_tenant() !== $tenant) {
        return false;
    }
    $a = (new FlowMailAccountsRepository($pdo))->find($tenant, $id);
    if ($a === null || $a['provider'] !== $provider || !in_array($provider, ['m365', 'google'], true) || $a['hidden_at'] !== null) {
        return false;
    }

    $repo = new FlowMailCalendarWrite($pdo);
    $repo->setEnabled($tenant, $id, $on);
    if ($on) {
        require_once __DIR__ . '/Series.php';
        $repo->requeue($tenant, $id);
        (new FlowMailCalendarSeries($pdo))->retry($tenant, $id);
        // Inget slutdatum: en bokning längre fram köas aldrig senare om ingen ändrar den.
        foreach (flow_bookings_between($store ?? flow_store(), flow_clock_now()->format('Y-m-d H:i:s'), '2100-01-01 00:00:00') as $row) {
            if (flow_mail_calendar_write_mine($row, (string) $a['address']) && !(function_exists('flow_calendar_test_lead') && flow_calendar_test_lead($row))) {
                $repo->queue($tenant, (int) $row['id'], $id, 'put');
            }
        }
    }

    return true;
}

/** Per-konto-läge för kortet: true när växeln är på. Ingen tabell ger false. */
function flow_mail_calendar_write_on(int $tenant, string $id): bool
{
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    try {
        return $tenant > 1 && $pdo instanceof PDO && flow_tenant_config_tenant() === $tenant && (new FlowMailCalendarWrite($pdo))->isEnabled($tenant, $id);
    } catch (PDOException) {
        return false;
    }
}

/** Kontona som får skrivas till nu: växeln på, synliga, status ok, ansluten, giltig adress. @return list<array<string, mixed>> */
function flow_mail_calendar_write_accounts(int $tenant, PDO $pdo): array
{
    $on = (new FlowMailCalendarWrite($pdo))->enabledIds($tenant);
    if ($on === []) {
        return [];
    }

    $accounts = array_values(array_filter(
        (new FlowMailAccountsRepository($pdo))->listForTenant($tenant),
        static fn (array $a): bool => in_array($a['id'], $on, true) && $a['status'] === 'ok' && trim((string) $a['connected_at']) !== '' && $a['hidden_at'] === null
            && in_array($a['provider'], ['m365', 'google'], true) && filter_var($a['address'], FILTER_VALIDATE_EMAIL) !== false
    ));
    if (array_filter($accounts, static fn (array $a): bool => $a['provider'] === 'm365') !== []) {
        require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';
        if (!flow_m365_connection()['connected']) { // kundens egen app (kund 2) eller frånkopplad: M365 skrivs inte
            $accounts = array_values(array_filter($accounts, static fn (array $a): bool => $a['provider'] !== 'm365'));
        }
    }

    return $accounts;
}

/** Gemena e-postadresser för bokningens ansvariga personer (personens adress i kundens katalog). @return list<string> */
function flow_mail_calendar_write_emails(array $row): array
{
    $company = function_exists('flow_booking_company') ? flow_booking_company($row) : null;
    $out = [];
    foreach (function_exists('flow_assignees_from_row') && function_exists('flow_person_by_name') ? flow_assignees_from_row($row) : [] as $name) {
        $p = flow_person_by_name(trim((string) $name), $company) ?: flow_person_by_name(trim((string) $name), null);
        $e = strtolower(trim(is_array($p) ? (string) ($p['email'] ?? '') : ''));
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false) {
            $out[$e] = $e;
        }
    }

    return array_values($out);
}

/** Händelsens titel, tid och plats ur bokningen. Aldrig deltagare (attendees tom), beskrivning eller kontaktuppgifter. Null när tiden saknas eller är ogiltig. @return array{title: string, location: string, start: DateTimeImmutable, end: DateTimeImmutable}|null */
function flow_mail_calendar_write_fields(array $row): ?array
{
    try {
        $tz = new DateTimeZone(date_default_timezone_get());
        $s = new DateTimeImmutable((string) ($row['starts_at'] ?? ''), $tz);
        $e = new DateTimeImmutable((string) ($row['ends_at'] ?? ''), $tz);
    } catch (Throwable) {
        return null;
    }
    if ($e <= $s) {
        return null;
    }
    $clean = static fn (string $t, int $max): string => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $t)), 0, $max);
    $title = function_exists('flow_booking_title') ? flow_booking_title($row) : 'Bokning';

    return ['title' => $clean($title, 200) ?: 'Bokning', 'location' => $clean((string) ($row['address'] ?? ''), 200), 'start' => $s, 'end' => $e];
}

/** Graph-kroppen. transactionId (bara vid skapande) gör ett omförsök idempotent hos Microsoft och ger attendees = [] (ingen inbjudan). En PATCH-kropp (null) har ingen attendees-nyckel alls: Graph har ingen sendUpdates=none, och en tom lista skulle ta bort deltagare kunden lagt dit. @return array<string, mixed> */
function flow_mail_calendar_write_body_m365(array $f, ?string $transactionId): array
{
    $utc = new DateTimeZone('UTC');
    $b = [
        'subject' => $f['title'],
        'start' => ['dateTime' => $f['start']->setTimezone($utc)->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
        'end' => ['dateTime' => $f['end']->setTimezone($utc)->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
        'location' => ['displayName' => $f['location']],
        'isReminderOn' => false,
        'showAs' => 'busy',
    ];
    if ($transactionId !== null) {
        $b['attendees'] = [];
        $b['transactionId'] = $transactionId;
    }

    return $b;
}

/** Google-kroppen. attendees = [] bara vid skapande (id satt); en PATCH-kropp (null) har ingen attendees-nyckel, så deltagare kunden lagt dit rörs inte. @return array<string, mixed> */
function flow_mail_calendar_write_body_google(array $f, ?string $id): array
{
    $utc = new DateTimeZone('UTC');
    $b = [
        'summary' => $f['title'],
        'location' => $f['location'],
        'start' => ['dateTime' => $f['start']->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')],
        'end' => ['dateTime' => $f['end']->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')],
        'reminders' => ['useDefault' => false],
        'transparency' => 'opaque',
        'status' => 'confirmed', // en tidigare borttagen händelse (cancelled) återupplivas av patch
    ];
    if ($id !== null) {
        $b['attendees'] = [];
        $b['id'] = $id;
    }

    return $b;
}

/** Händelse-id vi väljer själva hos Google (hex är giltigt base32hex): ett omförsök ger 409 i stället för en dubblett. */
function flow_mail_calendar_write_google_id(int $tenant, int $booking, string $account): string
{
    return 'f' . substr(hash('sha256', $tenant . "\0" . $booking . "\0" . $account), 0, 32);
}

/** Graph-anrop mot users/{adress}/events. Transportens skrivspärr gäller inte i live-läge, så attendees nekas här: en kropp med deltagare ger code 0 utan anrop. */
function flow_mail_calendar_write_graph(string $method, string $path, ?array $body = null): array
{
    if (!empty($body['attendees'])) {
        return ['code' => 0, 'body' => []];
    }

    return flow_graph_api($method, $path, $body);
}

/**
 * Ett försök mot kundens kalender för en rad (put eller del). Svaret är nytt händelse-id vid lyckat put, '' vid lyckat del, null vid fel.
 * M365: bara när kundens delade koppling finns (kund 2:s egen app rörs inte). Fel loggas utan innehåll.
 *
 * @param array<string, mixed> $a kontoraden
 * @param array<string, mixed> $r länkraden
 * @param array{title: string, location: string, start: DateTimeImmutable, end: DateTimeImmutable}|null $f
 */
function flow_mail_calendar_write_call(int $tenant, array $a, array $r, ?array $f): ?string
{
    $addr = (string) $a['address'];
    $eid = (string) $r['event_id'];
    $booking = (int) $r['booking_id'];
    if ($a['provider'] === 'm365') {
        require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';
        if (!function_exists('flow_graph_api')) {
            require_once dirname(__DIR__) . '/inkorg_graph.php';
        }
        if (!flow_m365_connection()['connected']) {
            return null;
        }
        $base = 'users/' . rawurlencode($addr) . '/events';
        $ok = static fn (array $x): bool => (int) ($x['code'] ?? 0) >= 200 && (int) ($x['code'] ?? 0) < 300;
        // Graph har ingen sendUpdates=none: PATCH av tiden och DELETE på en händelse med deltagare mejlar dem (kunden kan ha lagt dit någon). Därför läses deltagarna först; finns det några rörs händelsen aldrig.
        $gone = false;
        if ($eid !== '' && ($r['want'] === 'del' || $f !== null)) {
            $g = flow_mail_calendar_write_graph('GET', $base . '/' . rawurlencode($eid) . '?$select=attendees');
            $gone = (int) ($g['code'] ?? 0) === 404;
            if (!$gone && !$ok($g)) {
                return flow_mail_calendar_write_fail('m365', (int) ($g['code'] ?? 0));
            }
            if (!$gone && !empty($g['body']['attendees'])) {
                flow_mail_calendar_write_log('m365', 'har_deltagare'); // ingen skrivning; raden blir klar, innehållet loggas aldrig

                return $eid; // händelsen ligger kvar hos kunden, så id:t sparas även vid avbokning
            }
        }
        if ($r['want'] === 'del') {
            if ($eid === '' || $gone) {
                return ''; // ingen händelse finns hos kunden: inget att ta bort
            }
            $x = flow_mail_calendar_write_graph('DELETE', $base . '/' . rawurlencode($eid));

            return $ok($x) || (int) ($x['code'] ?? 0) === 404 ? '' : flow_mail_calendar_write_fail('m365', (int) ($x['code'] ?? 0));
        }
        if ($f === null) {
            return null;
        }
        if ($eid !== '' && !$gone) {
            $x = flow_mail_calendar_write_graph('PATCH', $base . '/' . rawurlencode($eid), flow_mail_calendar_write_body_m365($f, null));
            if ($ok($x)) {
                return $eid;
            }
            if ((int) ($x['code'] ?? 0) !== 404) { // 404: händelsen finns inte längre hos kunden, skapa den på nytt
                return flow_mail_calendar_write_fail('m365', (int) ($x['code'] ?? 0));
            }
        }
        // Nytt skapande efter 404 (eid fanns): ver i hashen, annars kan Microsoft svara med den borttagna händelsen. Första skapandet och dess omförsök: samma id.
        $tx = substr(hash('sha256', $tenant . "\0" . $booking . "\0" . $a['id'] . ($eid !== '' ? "\0" . (int) $r['ver'] : '')), 0, 32);
        $x = flow_mail_calendar_write_graph('POST', $base, flow_mail_calendar_write_body_m365($f, $tx));
        $new = (string) ($x['body']['id'] ?? '');

        return $ok($x) && $new !== '' ? $new : flow_mail_calendar_write_fail('m365', (int) ($x['code'] ?? 0));
    }
    $gid = flow_mail_calendar_write_google_id($tenant, $booking, (string) $a['id']);
    $base = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($addr) . '/events';
    $q = '?sendUpdates=none'; // Googles dokumentation: none = inga notiser alls (även vid DELETE och PATCH), så ingen förkontroll av deltagare som hos Graph
    if ($r['want'] === 'del') {
        $x = flow_google_api($tenant, $addr, 'DELETE', $base . '/' . rawurlencode($eid !== '' ? $eid : $gid) . $q); // utan sparat id kan ett avbrutet skapande ha hunnit (id är vårt eget)

        return $x['ok'] || in_array($x['code'], [404, 410], true) ? '' : flow_mail_calendar_write_fail('google', $x['code']);
    }
    if ($f === null) {
        return null;
    }
    if ($eid !== '') {
        $x = flow_google_api($tenant, $addr, 'PATCH', $base . '/' . rawurlencode($eid) . $q, flow_mail_calendar_write_body_google($f, null));
        if ($x['ok']) {
            return $eid;
        }
        if ($x['code'] !== 404) {
            return flow_mail_calendar_write_fail('google', $x['code']);
        }
    }
    $x = flow_google_api($tenant, $addr, 'POST', $base . $q, flow_mail_calendar_write_body_google($f, $gid));
    if ($x['code'] === 409) { // finns redan (ett tidigare försök hann skapa den): ändra den i stället
        $x = flow_google_api($tenant, $addr, 'PATCH', $base . '/' . rawurlencode($gid) . $q, flow_mail_calendar_write_body_google($f, null));
    }

    return $x['ok'] ? $gid : flow_mail_calendar_write_fail('google', $x['code']);
}

function flow_mail_calendar_write_fail(string $provider, int $code): ?string
{
    flow_mail_calendar_write_log($provider, 'status=' . $code);

    return null;
}

/**
 * Kör en länkrad: tar raden, gör anropet, markerar klar eller räknar upp felet. Aldrig undantag utåt. @return bool true när raden blev klar
 *
 * @param array<string, mixed> $a kontoraden
 * @param array<string, mixed> $r länkraden
 * @param array<string, mixed>|null $row bokningen (put)
 */
function flow_mail_calendar_write_run(int $tenant, PDO $pdo, array $a, array $r, ?array $row): bool
{
    $repo = new FlowMailCalendarWrite($pdo);
    try {
        if (!$repo->claim($r)) {
            return false;
        }
        $eid = flow_mail_calendar_write_call($tenant, $a, $r, $r['want'] === 'put' && $row !== null ? flow_mail_calendar_write_fields($row) : null);
        if ($eid !== null) {
            $repo->done($r, $eid);

            return true;
        }
        if ($repo->failed($r)) {
            flow_mail_calendar_write_log((string) $a['provider'], 'gav upp efter ' . FLOW_MAIL_CALW_TRIES . ' försök');
        }
    } catch (Throwable $e) {
        flow_mail_calendar_write_log((string) ($a['provider'] ?? '?'), $e::class);
        try {
            $repo->failed($r);
        } catch (Throwable) {
            // raden står kvar som todo och tas av tick när claim gått ut
        }
    }

    return false;
}

/** Sant när bokningen hör till kontot: inte avbokad och en ansvarig persons adress är kontots. $emails kan skickas in för att slippa räkna om. @param list<string>|null $emails */
function flow_mail_calendar_write_mine(array $row, string $address, ?array $emails = null): bool
{
    return ($row['status'] ?? '') !== 'cancelled' && in_array(strtolower($address), $emails ?? flow_mail_calendar_write_emails($row), true);
}

/**
 * Kroken från bokningsflödet (flow_calendar_sync_outlook): bokningen skapad, ändrad eller avbokad. Bara kund > 1 i egen kontext. Kroken KÖAR bara (en rad i
 * mail_calendar_events) och gör aldrig HTTP, så sparandet av bokningen aldrig väntar på Microsoft eller Google: tick tar raden (flow_mail_calendar_write_tick).
 * Hör bokningen till ett konto med växeln på köas skapa/ändra; avbokad bokning, eller ett konto som inte längre hör till bokningen, köar borttagning. Växeln av: ingenting.
 * Fel stoppar aldrig bokningen (allt fångas här).
 *
 * @param array<string, mixed> $row bokningen efter sparandet
 */
function flow_mail_calendar_write_booking(array $row): void
{
    try {
        $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
        $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        $id = (int) ($row['id'] ?? 0);
        if ($tenant <= 1 || !$pdo instanceof PDO || $id <= 0) {
            return;
        }
        $accounts = flow_mail_calendar_write_accounts($tenant, $pdo);
        if ($accounts === []) {
            return;
        }
        $repo = new FlowMailCalendarWrite($pdo);
        $emails = flow_mail_calendar_write_emails($row);
        foreach ($accounts as $a) {
            $mine = flow_mail_calendar_write_mine($row, (string) $a['address'], $emails);
            $link = $repo->link($tenant, $id, (string) $a['id']);
            if (!$mine && ($link === null || ($link['want'] === 'del' && $link['state'] === 'done'))) {
                continue; // inget att ta bort (ingen händelse finns eller den är redan borttagen)
            }
            $repo->queue($tenant, $id, (string) $a['id'], $mine ? 'put' : 'del');
        }
    } catch (Throwable $e) {
        flow_mail_calendar_write_log('lager', $e::class);
    }
}

/** Tabellen saknas (schemat skapas vid deploy): SQLSTATE 42S02 (MySQL) eller «no such table» (SQLite). */
function flow_mail_calendar_write_table_missing(PDOException $e): bool
{
    return (string) $e->getCode() === '42S02' || stripos($e->getMessage(), 'no such table') !== false;
}

/**
 * Tickjobbet «kalender_skriv» (kund > 1, egen kontext): här görs allt HTTP. Tar förfallna rader (nyligen köade eller misslyckade) och försöker, högst FLOW_MAIL_CALW_TRIES
 * gånger per rad. Högst en rad per konto och tick. Tidsgräns: _FLOW_QUOTE_DRAIN_DEADLINE = min(deadline, nu + jobbets budget) kortar transporternas tak (som key_probe),
 * och återställs efteråt. En put-rad räknas om mot bokningen som den är nu (avbokad eller annan ansvarig: borttagning i stället), så en gammal önskan aldrig skapar något.
 *
 * @return array{count: int, skipped?: string, error?: string}
 */
function flow_mail_calendar_write_tick(float $deadline): array
{
    $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if ($tenant <= 1 || !$pdo instanceof PDO) {
        return ['count' => 0, 'skipped' => 'av'];
    }
    $count = 0;
    $skipped = '';
    $prev = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
    $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $deadline = min($deadline, microtime(true) + (function_exists('flow_tick_job_budgets') ? (flow_tick_job_budgets()['kalender_skriv'] ?? 3.0) : 3.0));
    try {
        $repo = new FlowMailCalendarWrite($pdo);
        // En rad per konto och tick, och bara konton som får skrivas nu: ett dolt eller frånkopplat kontos rader fyller aldrig de andras platser.
        $byId = [];
        $rows = [];
        $accounts = flow_mail_calendar_write_accounts($tenant, $pdo);
        foreach ($accounts as $a) {
            $byId[(string) $a['id']] = $a;
            array_push($rows, ...$repo->due($tenant, 1, (string) $a['id']));
        }
        if ($accounts === []) {
            return ['count' => 0, 'skipped' => 'av'];
        }
        foreach ($rows as $r) {
            if ($deadline - microtime(true) < 1.0) {
                $skipped = 'tidsgrans';
                break;
            }
            $a = $byId[(string) $r['account_id']] ?? null;
            if ($a === null) {
                continue;
            }
            $row = null;
            if ($r['want'] === 'put') {
                $row = function_exists('flow_store') ? flow_store()->getBooking((int) $r['booking_id']) : null;
                if (!is_array($row) || !flow_mail_calendar_write_mine($row, (string) $a['address'])) { // gammal önskan: raderad eller avbokad bokning, eller kontot hör inte längre till den: borttagning i stället
                    $repo->queue($tenant, (int) $r['booking_id'], (string) $r['account_id'], 'del');
                    $r = $repo->link($tenant, (int) $r['booking_id'], (string) $r['account_id']);
                    $row = null;
                    if ($r === null) {
                        continue;
                    }
                }
            }
            if (flow_mail_calendar_write_run($tenant, $pdo, $a, $r, $row)) {
                $count++;
            }
        }
        // Återkommande bokningar får tiden som är kvar.
        require_once __DIR__ . '/Series.php';
        $series = flow_mail_calendar_series_tick($tenant, $pdo, $accounts, $deadline);
        $count += $series['count'];
        $skipped = $skipped !== '' ? $skipped : $series['skipped'];
        if ($rows === [] && $count === 0 && $skipped === '') {
            $skipped = 'av';
        }
    } catch (PDOException $e) {
        if (flow_mail_calendar_write_table_missing($e)) {
            return ['count' => $count, 'skipped' => 'av']; // tabellen finns inte än: tyst, inget fel i tickloggen varje minut
        }
        flow_mail_calendar_write_log('tick', $e::class); // deadlock, tappad anslutning m.m.: ett riktigt fel

        return ['count' => $count, 'error' => 'fel'];
    } catch (Throwable $e) {
        flow_mail_calendar_write_log('tick', $e::class);

        return ['count' => $count, 'error' => 'fel'];
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE']);
        } else {
            $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $prev;
        }
    }

    return ['count' => $count] + ($skipped !== '' ? ['skipped' => $skipped] : []);
}
