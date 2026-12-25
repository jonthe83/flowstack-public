<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/mail_accounts/MailAccountsRepository.php';

/**
 * Läslager för upptaget-tider ur kopplade mejlkonton (Mejlkonton PR10, vilande tills en växel slås på).
 * Bara start, slut och free/busy: aldrig deltagare eller innehåll, och aldrig skrivning mot kundens kalender. Titlar läses bara ur den
 * inloggades eget konto (flow_mail_calendar_own_account) och ligger i en egen krypterad cachepost för det kontot.
 * Händelser som Flowstack själv lagt i kalendern (Write.php, Series.php) hoppas över.
 * Blocken blir aldrig bokningar och skrivs aldrig till bokningstabeller; de visas bara som grå «Upptaget (extern kalender)».
 * Tenanten kommer från anroparen och måste vara aktuell kontext; kund 1 ger alltid tom lista. Fel ger tom lista (konto för konto) och loggas utan innehåll.
 * Laddas lat (bara kund > 1): kalendersidan får inte ladda fler tunga filer (calendar_wave_gate_test).
 */

const FLOW_MAIL_CAL_TTL = 900; // 15 min, gäller även fel (negativ cache: ett trasigt konto ger inte nätanrop vid varje sidvisning)
const FLOW_MAIL_CAL_BUDGET = 3.0; // sekunder totalt för alla konton och sidor i en sidvisning
const FLOW_MAIL_CAL_MAX_INTERVALS = 20; // intervall i cacheposten per kund och kontomängd; äldre kastas vid skrivning
const FLOW_MAIL_CAL_MAX_SPAN = 62 * 86400; // högst två månader per anrop (månadsvyn)
const FLOW_MAIL_CAL_LABEL = 'Upptaget (extern kalender)';

/** Testkrok för klockan, bara CLI. */
function flow_mail_calendar_now(): int
{
    return PHP_SAPI === 'cli' && isset($GLOBALS['_FLOW_MCAL_NOW']) ? (int) $GLOBALS['_FLOW_MCAL_NOW'] : time();
}

/** Slår av eller på «Visa upptaget från kalendern» för en av kundens kopplade brevlådor hos $provider (m365 eller google; annan leverantör = nej). Av som standard. */
function flow_mail_calendar_set_busy(int $tenant, string $id, bool $on, string $provider, ?PDO $pdo = null): bool
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if ($tenant <= 1 || !$pdo instanceof PDO || flow_tenant_config_tenant() !== $tenant) {
        return false;
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $a = $repo->find($tenant, $id);

    $ok = $a !== null && $a['provider'] === $provider && in_array($provider, ['m365', 'google'], true) && $a['hidden_at'] === null && $repo->setCalendarBusy($tenant, $id, $on);
    if ($ok && !$on) {
        flow_mail_calendar_forget_titles($tenant, $id);
    }

    return $ok;
}

/** Tömmer titelcachen för kontot: titlar ur en personlig kalender ligger inte kvar när visningen stängs av eller kontot döljs. */
function flow_mail_calendar_forget_titles(int $tenant, string $id): void
{
    $name = flow_mail_calendar_cache_name($tenant, [['id' => $id]], true);
    if ((flow_secret_get($name) ?? []) !== []) { // skapar ingen tom post för konton som aldrig visat titlar
        flow_secret_put($name, []);
    }
}

/** Graph-tid («2026-12-10T08:00:00.0000000», UTC) eller Google-tid (RFC 3339 eller helt datum) till «Y-m-d\TH:i:s\Z». */
function flow_mail_calendar_utc(mixed $v): ?string
{
    if (!is_string($v) || $v === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable($v, new DateTimeZone('UTC')); // en tid utan zon tolkas som UTC (Graph svarar UTC via Prefer)
    } catch (Throwable) {
        return null;
    }

    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/**
 * Sidans tidsgräns: sekunder kvar av budgeten (heltal ≥ 1, 0 = slut). Sätter samtidigt anropstaket för Graph och Google
 * (samma globaler som resten av koden: _FLOW_GRAPH_HTTP_TIMEOUT och _FLOW_GOOGLE_HTTP_TIMEOUT) så att inget enskilt anrop drar över.
 */
function flow_mail_calendar_cap(): int
{
    $left = (float) ($GLOBALS['_FLOW_MCAL_DEADLINE'] ?? 0) - microtime(true);
    if ($left <= 0) {
        return 0;
    }
    $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $GLOBALS['_FLOW_GOOGLE_HTTP_TIMEOUT'] = max(1, (int) ceil($left));

    return (int) $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'];
}

/** Sidvisningens budget i sekunder. Testkrok, bara CLI. */
function flow_mail_calendar_budget(): float
{
    return PHP_SAPI === 'cli' && isset($GLOBALS['_FLOW_MCAL_BUDGET']) ? (float) $GLOBALS['_FLOW_MCAL_BUDGET'] : FLOW_MAIL_CAL_BUDGET;
}

function flow_mail_calendar_log(string $provider, string $why): void
{
    error_log('mejlkonto kalender ' . $provider . ' ' . $why); // aldrig adress, titel eller svarskropp
}

/**
 * M365: GET users/{adress}/calendarView med $select=id,start,end,showAs,isAllDay, via kundens egen koppling (flow_graph_api).
 *
 * @param array<string, true> $skip händelse-id som inte ska med
 * @param bool $titles med titel, och även lediga poster (bara den inloggades eget konto)
 * @return list<array{start: string, end: string, all_day?: true, title?: string, elsewhere?: true}>|null null vid fel
 */
function flow_mail_calendar_busy_m365(string $address, string $from, string $to, array $skip = [], bool $titles = false): ?array
{
    require_once dirname(__DIR__) . '/mail_accounts/M365Mailboxes.php';
    if (!function_exists('flow_graph_api')) {
        require_once dirname(__DIR__) . '/inkorg_graph.php';
    }
    if (!flow_m365_connection()['connected']) {
        return null;
    }
    $path = 'users/' . rawurlencode($address) . '/calendarView?startDateTime=' . rawurlencode($from) . '&endDateTime=' . rawurlencode($to) . '&$select=id,start,end,showAs,isAllDay' . ($titles ? ',subject' : '') . '&$top=100';
    $out = [];
    for ($page = 0; $page < 5 && $path !== ''; $page++) { // shortcut: högst 500 poster per brevlåda och intervall; bläddra vidare när någon har fler
        if (flow_mail_calendar_cap() === 0) {
            flow_mail_calendar_log('m365', 'tidsgräns');

            return null;
        }
        $r = flow_graph_api('GET', $path, null, ['Prefer: outlook.timezone="UTC"']);
        if ((int) ($r['code'] ?? 0) !== 200 || !is_array($r['body'] ?? null)) {
            flow_mail_calendar_log('m365', 'status=' . (int) ($r['code'] ?? 0));

            return null;
        }
        foreach ((array) ($r['body']['value'] ?? []) as $ev) {
            $s = flow_mail_calendar_utc($ev['start']['dateTime'] ?? null);
            $e = flow_mail_calendar_utc($ev['end']['dateTime'] ?? null);
            if ($s !== null && $e !== null && $e > $s && ($titles || ($ev['showAs'] ?? 'busy') !== 'free') && !isset($skip[(string) ($ev['id'] ?? '')])) {
                // «Arbetar på annan plats» visas i kalendern men räknas inte i Hitta tid.
                $out[] = ['start' => $s, 'end' => $e] + (strtolower((string) ($ev['showAs'] ?? '')) === 'workingelsewhere' ? ['elsewhere' => true] : [])
                    + flow_mail_calendar_extra(!empty($ev['isAllDay']), $titles ? (string) ($ev['subject'] ?? '') : null);
            }
        }
        $next = $r['body']['@odata.nextLink'] ?? '';
        // nextLink följs bara inom Graph (token följer med): annars stopp
        $path = is_string($next) && str_starts_with($next, 'https://graph.microsoft.com/v1.0/') ? $next : '';
    }

    return $out;
}

/**
 * Google: Calendar API events.list (singleEvents, timeMin/timeMax, fields=items(id,start,end,transparency)) via flow_google_api (omfånget calendar.events,
 * bara GET). Brevlådans primära kalender. Händelser med transparency=transparent (ledig) hoppas över.
 *
 * @param array<string, true> $skip händelse-id som inte ska med
 * @param bool $titles med titel, och även lediga poster (bara den inloggades eget konto)
 * @return list<array{start: string, end: string, all_day?: true, title?: string}>|null null vid fel
 */
function flow_mail_calendar_busy_google(int $tenant, string $address, string $from, string $to, array $skip = [], bool $titles = false): ?array
{
    require_once dirname(__DIR__) . '/mail_google/dwd.php';
    if (!flow_google_dwd_enabled()) {
        return null;
    }
    $url = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($address) . '/events?singleEvents=true&maxResults=250'
        . '&timeMin=' . rawurlencode($from) . '&timeMax=' . rawurlencode($to) . '&fields=' . rawurlencode('items(id,start,end,transparency' . ($titles ? ',summary' : '') . ')');
    if (flow_mail_calendar_cap() === 0) {
        flow_mail_calendar_log('google', 'tidsgräns');

        return null;
    }
    $r = flow_google_api($tenant, $address, 'GET', $url); // shortcut: en sida (250 poster), ingen sidbläddring
    if (empty($r['ok']) || (int) $r['code'] !== 200) {
        flow_mail_calendar_log('google', 'status=' . (int) $r['code'] . ' ' . preg_replace('/[^a-z_]/', '', (string) ($r['error'] ?? '')));

        return null;
    }
    $out = [];
    foreach ((array) ($r['body']['items'] ?? []) as $ev) {
        $s = flow_mail_calendar_utc($ev['start']['dateTime'] ?? $ev['start']['date'] ?? null);
        $e = flow_mail_calendar_utc($ev['end']['dateTime'] ?? $ev['end']['date'] ?? null);
        if ($s !== null && $e !== null && $e > $s && ($titles || ($ev['transparency'] ?? 'opaque') !== 'transparent') && !isset($skip[(string) ($ev['id'] ?? '')])) {
            $out[] = ['start' => $s, 'end' => $e] + flow_mail_calendar_extra(isset($ev['start']['date']), $titles ? (string) ($ev['summary'] ?? '') : null);
        }
    }

    return $out;
}

/** Heldag och titel, bara när de finns. @return array{all_day?: true, title?: string} */
function flow_mail_calendar_extra(bool $allDay, ?string $title): array
{
    return ($allDay ? ['all_day' => true] : [])
        + ($title === null ? [] : ['title' => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $title)), 0, 200) ?: 'Utan titel']);
}

/** Cachepostens namn: en för tiderna per kontomängd, en egen för titlarna ur ett konto. @param list<array<string, mixed>> $accounts */
function flow_mail_calendar_cache_name(int $tenant, array $accounts, bool $titles = false): string
{
    return ($titles ? 'mcalown_' : 'mcalbusy_') . substr(hash('sha256', $tenant . "\0" . implode(',', array_column($accounts, 'id'))), 0, 32);
}

/**
 * Hämtar alla kontona inom sidans tidsbudget. Ett konto som felar (eller som budgeten inte räcker till) hoppas över; de andras block behålls.
 *
 * @param list<array<string, mixed>> $accounts
 * @param list<string>|null $failed id för konton som inte kunde läsas
 * @return list<array{start: string, end: string, account: string, elsewhere?: true}>
 */
function flow_mail_calendar_fetch(int $tenant, array $accounts, string $from, string $to, ?array &$failed = null, ?PDO $pdo = null, bool $titles = false, ?float $budget = null): array
{
    // Läses före anropen: de kan släppa databasanslutningen.
    require_once __DIR__ . '/Series.php';
    $skip = [];
    foreach ($pdo instanceof PDO ? $accounts : [] as $a) {
        $skip[(string) $a['id']] = flow_mail_calendar_written_ids($pdo, $tenant, (string) $a['id']);
    }
    $budget ??= flow_mail_calendar_budget();
    $keys = ['_FLOW_MCAL_DEADLINE', '_FLOW_GRAPH_HTTP_TIMEOUT', '_FLOW_GOOGLE_HTTP_TIMEOUT'];
    $prev = [];
    foreach ($keys as $k) {
        $prev[$k] = array_key_exists($k, $GLOBALS) ? [$GLOBALS[$k]] : null;
    }
    $GLOBALS['_FLOW_MCAL_DEADLINE'] = microtime(true) + $budget;
    $rows = [];
    $failed = [];
    try {
        foreach ($accounts as $a) {
            $mine = $skip[(string) $a['id']] ?? [];
            $got = $a['provider'] === 'm365'
                ? flow_mail_calendar_busy_m365((string) $a['address'], $from, $to, $mine, $titles)
                : flow_mail_calendar_busy_google($tenant, (string) $a['address'], $from, $to, $mine, $titles);
            if ($got === null) {
                $failed[] = (string) $a['id'];
            }
            foreach ($got ?? [] as $b) {
                $rows[] = $b + ['account' => (string) $a['id']];
            }
        }
    } finally {
        foreach ($keys as $k) {
            if ($prev[$k] === null) {
                unset($GLOBALS[$k]);
            } else {
                $GLOBALS[$k] = $prev[$k][0];
            }
        }
    }
    usort($rows, static fn (array $x, array $y): int => [$x['start'], $x['end']] <=> [$y['start'], $y['end']]);

    return $rows;
}

/**
 * Upptaget-tider för kundens kopplade konton med «Visa upptaget» på (feat_calendar = 1, status ok, connected_at satt, ej dolda).
 * Svaret är bara tider och kontots id (inte adressen). Cache 15 minuter, även för fel (en krypterad tenantpost per kund och kontomängd, högst 20 intervall, bara tider). Hela anropet har en budget på 3 s.
 *
 * @param list<string>|null $failed id för konton som inte kunde läsas ('' = okänt vilket)
 * @param string|null $titlesFor id för den inloggades eget konto: bara det läses, med titlar (flow_mail_calendar_own_account avgör vems det är)
 * @param float|null $budget sekunder för läsningen när sidan redan använt en del (null = hela budgeten)
 * @return list<array{start: string, end: string, account: string, elsewhere?: true}>
 */
function flow_mail_calendar_busy(int $tenant, string $fromIso, string $toIso, ?PDO $pdo = null, ?array &$failed = null, ?string $titlesFor = null, ?float $budget = null): array
{
    $failed = [];
    try {
        $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        if ($tenant <= 1 || !$pdo instanceof PDO || flow_tenant_config_tenant() !== $tenant) {
            return [];
        }
        $from = flow_mail_calendar_utc($fromIso);
        $to = flow_mail_calendar_utc($toIso);
        if ($from === null || $to === null || $to <= $from || strtotime($to) - strtotime($from) > FLOW_MAIL_CAL_MAX_SPAN) {
            return [];
        }
        $accounts = array_values(array_filter(
            (new FlowMailAccountsRepository($pdo))->listForTenant($tenant),
            static fn (array $a): bool => ($titlesFor === null || $a['id'] === $titlesFor) && (int) $a['feat_calendar'] === 1 && $a['status'] === 'ok' && trim((string) $a['connected_at']) !== '' && $a['hidden_at'] === null
                && in_array($a['provider'], ['m365', 'google'], true) && filter_var($a['address'], FILTER_VALIDATE_EMAIL) !== false
        ));
        if ($accounts === []) {
            return [];
        }
        // En post per kund och kontomängd med en karta intervall → {at, rows}: skrivs över, växer aldrig utöver FLOW_MAIL_CAL_MAX_INTERVALS.
        $name = flow_mail_calendar_cache_name($tenant, $accounts, $titlesFor !== null);
        $key = $from . '/' . $to;
        $now = flow_mail_calendar_now();
        $hit = flow_secret_get($name);
        $map = is_array($hit) && is_array($hit['iv'] ?? null) ? $hit['iv'] : [];
        if (is_array($map[$key] ?? null) && is_array($map[$key]['rows'] ?? null) && $now - (int) ($map[$key]['at'] ?? 0) < FLOW_MAIL_CAL_TTL) {
            $failed = (array) ($map[$key]['failed'] ?? []);

            return $map[$key]['rows'];
        }
        $rows = flow_mail_calendar_fetch($tenant, $accounts, $from, $to, $failed, $pdo, $titlesFor !== null, $budget);
        // Fel och tidsgräns cachas som vanligt svar (de konton som lyckades behålls): nästa försök först efter TTL.
        $map = array_filter($map, static fn ($e): bool => is_array($e) && $now - (int) ($e['at'] ?? 0) < FLOW_MAIL_CAL_TTL);
        $map[$key] = ['at' => $now, 'rows' => $rows, 'failed' => $failed];
        uasort($map, static fn (array $x, array $y): int => (int) $y['at'] <=> (int) $x['at']);
        flow_secret_reopen_pdo(); // Graph-läsningen kan ha släppt anslutningen (flow_pdo_release_if_idle): utan detta skrivs cachen aldrig
        flow_secret_put($name, ['iv' => array_slice($map, 0, FLOW_MAIL_CAL_MAX_INTERVALS, true)]);

        return $rows;
    } catch (Throwable $e) {
        flow_mail_calendar_log('lager', $e::class);
        $failed = isset($accounts) ? [''] : []; // utan kontolista finns inget kopplat att varna för

        return [];
    }
}

/**
 * Externa händelser i kalenderns Outlook-form (grå, skrivskyddade): bara visning, aldrig bokningar. Den inloggades egen kalender visas med titel,
 * under personens namn och bara när personfiltret släpper igenom den. Alla andra konton visas som «Upptaget (extern kalender)» utan person.
 * Kund 1 och växel av ger [].
 *
 * @return list<array{who: string, title: string, event_id: string, all_day: bool, starts_at: string, ends_at: string}>
 */
function flow_mail_calendar_busy_events(DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
    require_once __DIR__ . '/Own.php';
    $own = $tenant > 1 ? flow_mail_calendar_own_account() : null;
    $me = $own !== null ? (string) (flow_person_by_email((string) $own['address'], flow_selected_company())['name'] ?? '') : ''; // före läsningen, som öppnar om databasen: då läses personallistan tom
    $stop = microtime(true) + flow_mail_calendar_budget(); // båda läsningarna delar budgeten
    $rows = flow_mail_calendar_busy($tenant, $from->format('c'), $to->format('c'));
    if ($own !== null && (int) $own['feat_calendar'] === 1) {
        $who = flow_booking_who_filter();
        $shown = $who === null || in_array($me, array_map('trim', explode(',', $who)), true);
        $left = $stop - microtime(true);
        $lost = ['']; // under en sekund kvar: titlarna läses vid nästa sidvisning, då tiderna ligger i cachen
        $titled = $shown && $left >= 1.0 ? flow_mail_calendar_busy($tenant, $from->format('c'), $to->format('c'), null, $lost, (string) $own['id'], $left) : [];
        if (!$shown || $lost === []) { // gick titlarna inte att läsa står blocken kvar som «Upptaget»
            $rows = array_merge(array_filter($rows, static fn (array $b): bool => $b['account'] !== $own['id']), $titled);
        }
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $local = static fn (string $utc, bool $allDay): string => $allDay ? substr($utc, 0, 10) . ' 00:00:00' : (new DateTimeImmutable($utc))->setTimezone($tz)->format('Y-m-d H:i:s');
    $out = [];
    foreach (array_values($rows) as $i => $b) {
        $allDay = !empty($b['all_day']); // heldag är ett datum, inte en tid i UTC
        $out[] = [
            'who' => isset($b['title']) ? $me : '', 'title' => $b['title'] ?? FLOW_MAIL_CAL_LABEL, 'event_id' => 'extbusy' . $i, 'all_day' => $allDay,
            'starts_at' => $local($b['start'], $allDay),
            'ends_at' => $local($b['end'], $allDay),
        ];
    }

    return $out;
}
