<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/bookings/repository.php';
flow_deny_if_direct(__FILE__);

/**
 * Översikten (dashboard): siffrorna per modul. Bara läsning, en aggregerad SELECT per modul.
 * Varje fråga har `tenant_id = ?` som villkor och går via aktuell kund (flow_tenant_param()).
 * Ett fel eller en tabell som saknas ger null för modulen (kortet visas utan siffror), aldrig ett fel i sidan.
 * Definitionerna står i PR-texten och i kommentarerna nedan. Inga nya tabeller eller index.
 */

function dashboard_pdo(): ?PDO
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if ($store instanceof FlowPdoStore) {
            return $store->pdo();
        }
    } catch (Throwable) {
    }

    return null;
}

/** Kör en SELECT som ger en rad. Parametrarna är redan i ordning (tenant ligger där satsen har tenant_id = ?). @return array<string,int>|null */
function dashboard_row(PDO $pdo, string $sql, array $params): ?array
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($params));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return array_map(static fn (mixed $v): int => (int) $v, $row);
}

/**
 * Inkorg: öppna ärenden = rader i inkorg_list som inte är stängda, borttagna eller väntande (samma definition som
 * ThreadRepository::flowStatusRows, «open»). Dina = öppna där ansvarig (person-id i row_json.assignee) är den inloggade.
 *
 * @return array{open:int,mine:int}|null
 */
function dashboard_stats_inkorg(PDO $pdo, string $meId): ?array
{
    require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';

    return flow_inbox_threads($pdo)->dashboardOpenCounts($meId);
}

/**
 * Påminnelser (id > 0 utesluter papperskorgen):
 * - pågående = inte avklarade, även de som väntar (framtida datum) eller har admin-tagg.
 * - idag = pågående med förfallodag idag (samtal och uppgifter som ska göras idag).
 * - försenade = pågående med förfallodag före idag.
 * - dina = pågående där personen, ansvarig eller ansvariga (assignee/assignees) är den inloggade (flow_reminder_assignee_sql).
 *
 * @return array{ongoing:int,today:int,late:int,mine:int}|null
 */
function dashboard_stats_reminders(PDO $pdo, string $todayStart, string $tomorrowStart, ?string $meName): ?array
{
    $row = flow_reminder_repository($pdo)->dashboardCounts($todayStart, $tomorrowStart, $meName);

    return $row === null ? null : ['ongoing' => $row['n_ongoing'], 'today' => $row['n_today'], 'late' => $row['n_late'], 'mine' => $row['n_mine']];
}

/**
 * Kalender: bokningar med status «booked» (bokningar i appen, inte rena kalender-sync-möten) per vecka (måndag till söndag).
 * Veckorna är hela veckor: denna vecka räknar även dagar som redan varit. Framåt = från i morgon och framåt.
 *
 * @param list<string> $weekStarts fyra måndagar: denna vecka, nästa, veckan därpå och veckan efter den (slutgräns)
 * @return array{week0:int,week1:int,week2:int,ahead:int}|null
 */
function dashboard_stats_bookings(PDO $pdo, array $weekStarts, string $tomorrowStart): ?array
{
    if (count($weekStarts) !== 4) {
        return null;
    }
    $row = flow_booking_repository($pdo)->dashboardWeekCounts($weekStarts, $tomorrowStart);

    return $row === null ? null : ['week0' => $row['n_week0'], 'week1' => $row['n_week1'], 'week2' => $row['n_week2'], 'ahead' => $row['n_ahead']];
}

/**
 * Ordrar: kärnan har ingen orderdata. Kundens egen orderräkning kommer via kroken dashboard_orders (callable(PDO): array|null).
 * Svaret valideras: tre heltal ≥ 0, annars null (kortet visas utan siffror). Ett fel i kundkoden fäller aldrig sidan.
 *
 * @return array{total:int,first:int,unbilled:int}|null
 */
function dashboard_stats_orders(PDO $pdo): ?array
{
    try {
        $r = flow_ext('dashboard_orders', $pdo);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($r)) {
        return null;
    }
    $out = [];
    foreach (['total', 'first', 'unbilled'] as $k) {
        if (!isset($r[$k]) || !is_numeric($r[$k])) {
            return null;
        }
        $out[$k] = max(0, (int) $r[$k]);
    }

    return $out;
}

/**
 * E-signering (fullmakt_docs, dokumentets status). Testdokument (payload.test sant, som fullmakt_doc_is_test) räknas aldrig.
 * - utestående = skickade dokument som väntar på signering (pending, opened, partial) och inte har gått ut.
 *   Utgånget följer fullmakt_is_expired: expires_at passerat, eller utan expires_at created_at + FULLMAKT_LINK_DAYS (30) passerat.
 *   Kolumnen expires_at kan saknas i äldre tabeller: då räknas bara created_at-regeln.
 * - signerade senaste veckan = status «signed» med signed_at (i dokumentets payload) inom sju dygn.
 * - gamla = utestående (alltså inte utgångna) som skapades för mer än sju dygn sedan (kolumnen created_at).
 * Payload läses bara för rader med rätt status och bara om den är giltig JSON (JSON_VALID), annars räknas raden som vanlig.
 *
 * @return array{outstanding:int,signed:int,old:int}|null
 */
function dashboard_stats_esign(PDO $pdo, string $weekAgoLocal, string $weekAgoIso, ?string $nowLocal = null, ?string $expiryCutoff = null): ?array
{
    require_once __DIR__ . '/fullmakt/FullmaktRepository.php';

    return FullmaktRepository::on($pdo)->dashboardCounts($weekAgoLocal, $weekAgoIso, $nowLocal, $expiryCutoff);
}

/**
 * Alla kort för aktuell kund. En modul som är av ger ingen nyckel och ingen fråga körs för den.
 *
 * @param array<string,bool> $on modul => på (inkorg, reminders, bookings, ordrar, fullmakter)
 * @return array<string, array<string,int>|null>
 */
function dashboard_collect(array $on, string $meId, ?string $meName, ?DateTimeImmutable $now = null): array
{
    $pdo = dashboard_pdo();
    $now = $now ?? (function_exists('flow_clock_now') ? flow_clock_now() : new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())));
    $today = $now->setTime(0, 0, 0);
    $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
    $fmt = 'Y-m-d H:i:s';
    $out = [];
    if (!$pdo instanceof PDO) {
        foreach (['inkorg', 'reminders', 'bookings', 'ordrar', 'fullmakter'] as $key) {
            if (!empty($on[$key])) {
                $out[$key] = null;
            }
        }

        return $out;
    }
    if (!empty($on['inkorg'])) {
        $out['inkorg'] = dashboard_stats_inkorg($pdo, $meId);
    }
    if (!empty($on['reminders'])) {
        $out['reminders'] = dashboard_stats_reminders($pdo, $today->format($fmt), $today->modify('+1 day')->format($fmt), $meName);
    }
    if (!empty($on['bookings'])) {
        $weeks = [];
        foreach ([0, 7, 14, 21] as $d) {
            $weeks[] = $monday->modify('+' . $d . ' days')->format($fmt);
        }
        $out['bookings'] = dashboard_stats_bookings($pdo, $weeks, $today->modify('+1 day')->format($fmt));
    }
    if (!empty($on['ordrar'])) {
        $out['ordrar'] = dashboard_stats_orders($pdo);
    }
    if (!empty($on['fullmakter'])) {
        $weekAgo = $now->modify('-7 days');
        $out['fullmakter'] = dashboard_stats_esign($pdo, $weekAgo->format($fmt), $weekAgo->format('Y-m-d\TH:i:s'), $now->format($fmt), $now->modify('-30 days')->format($fmt));
    }

    return $out;
}
