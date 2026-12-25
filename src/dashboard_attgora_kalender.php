<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_attgora_egna.php';

/**
 * Att göra: Kalender som källa (kommande möten som rader) och «Fångat från kalendern» (möten som saknar uppföljning, som förslag).
 * Bokningar läses bara (flow_store()->bookingsBetween(), butiken för aktuell tenant): inga bokningsrader, Graph- eller Outlook-anrop och inga utskick.
 * Eget tillstånd per användare i json_docs_t, nyckel attgora.kal.<uid>: {v:1, done:{<bokningsid>:tid}, hidden:{<bokningsid>:tid}}, rensas efter 30 dygn.
 * Modulnyckel: bookings (flow_app_module_on('bookings'), länk flow_tab_url('bookings')). Bokningens assignees är en lista med personnamn
 * (flow_assignees_from_row); «min» = mitt namn eller mitt person-id finns där (skiftlägesokänsligt). Okänd identitet: inga rader, inga förslag, inga skrivningar.
 *
 * Rad (källa kalender): src=kalender, key=kalender:<id>, group today|upcoming (pågående flerdygnsbokning räknas på idag), title «<rubrik|jobbtyp> hos <kund>»,
 * sub «10:00–11:00 · adress», when/at/day som övriga källor, actions: toggle {action: attgora.kal_done, id: <bokningsid>, done: 1} och
 * link {href: kalendern, label: «Öppna i Kalender»}. Rader = bokningar som inte är avbokade, inte avbockade och inte slut (ends_at >= nu) inom 8 dygn från idag.
 *
 * Kriteriet «saknar uppföljning»: en bokning är ett förslag om alla fem stämmer: (1) den är min, (2) status inte avbokad, (3) den är inte heldag
 * (flow_booking_is_all_day), (4) ends_at < nu och ends_at >= nu - 7 dygn, (5) ingen egen uppgift (öppen eller klar) har from_booking == id
 * och id finns inte i hidden. Förslag: {id, title «Följ upp mötet med <kund>», sub, when, ends, add {action: attgora.kal_add, id},
 * hide {action: attgora.kal_hide, id}}, senast avslutade först, högst 5.
 * Skrivningar kräver att id:t är en av mina nuvarande rader (kal_done) eller förslag (kal_add, kal_hide); annars false utan skrivning.
 */

const DASHBOARD_ATTGORA_KAL_ROWS_DAYS = 8;
const DASHBOARD_ATTGORA_KAL_SUGGEST_DAYS = 7;
const DASHBOARD_ATTGORA_KAL_SUGGEST_MAX = 5;
const DASHBOARD_ATTGORA_KAL_KEEP_DAYS = 30;

function dashboard_attgora_kalender_key(): string
{
    $me = dashboard_attgora_kalender_me();

    return $me === [] ? '' : dashboard_attgora_egna_doc_key('attgora.kal.', $me['id']);
}

/** @return array{id:string,name:string}|array{} */
function dashboard_attgora_kalender_me(): array
{
    $p = function_exists('flow_egna_person') ? flow_egna_person() : null;
    $id = is_array($p) ? trim((string) ($p['id'] ?? '')) : '';

    return $id === '' ? [] : ['id' => $id, 'name' => trim((string) ($p['name'] ?? ''))];
}

/** @return array{done:array<string,string>,hidden:array<string,string>} */
function dashboard_attgora_kalender_state(PDO $pdo, string $key): array
{
    $doc = $key === '' ? [] : (flow_sql_doc_get($pdo, $key) ?? []);
    $out = ['done' => [], 'hidden' => []];
    foreach (array_keys($out) as $k) {
        foreach ((array) ($doc[$k] ?? []) as $id => $ts) {
            if (preg_match('/^\d{1,12}$/', (string) $id) === 1 && is_string($ts)) {
                $out[$k][(string) $id] = $ts;
            }
        }
    }

    return $out;
}

/** @param array{done:array<string,string>,hidden:array<string,string>} $state */
function dashboard_attgora_kalender_state_save(PDO $pdo, string $key, array $state): void
{
    $cut = date('Y-m-d H:i:s', time() - DASHBOARD_ATTGORA_KAL_KEEP_DAYS * 86400);
    foreach (['done', 'hidden'] as $k) {
        $state[$k] = array_filter($state[$k], static fn (string $ts): bool => $ts >= $cut);
    }
    flow_sql_doc_put($pdo, $key, ['v' => 1, 'done' => (object) $state['done'], 'hidden' => (object) $state['hidden']]);
}

/** Är bokningen min: mitt namn eller person-id bland assignees. */
function dashboard_attgora_kalender_mine(array $booking, array $me): bool
{
    $want = array_filter([mb_strtolower($me['id'] ?? ''), mb_strtolower($me['name'] ?? '')], static fn (string $s): bool => $s !== '');
    foreach ((array) ($booking['assignees'] ?? []) as $a) {
        if (in_array(mb_strtolower(trim((string) $a)), $want, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Mina bokningar uppdelade i rader och förslagskandidater (se filhuvudet). Läser bara. Tomt utan identitet, butik eller databas.
 *
 * @param array<string,mixed> $ctx från dashboard_attgora_ctx()
 * @return array{rows:list<array<string,mixed>>, suggestions:list<array<string,mixed>>}
 */
function dashboard_attgora_kalender_load(array $ctx): array
{
    $out = ['rows' => [], 'suggestions' => []];
    $store = $ctx['store'] ?? null;
    $pdo = $ctx['pdo'] ?? null;
    $me = dashboard_attgora_kalender_me();
    $key = dashboard_attgora_kalender_key();
    if (!flow_app_module_on('bookings') || !$store instanceof FlowPdoStore || !$pdo instanceof PDO || $me === [] || $key === '') {
        return $out;
    }
    $now = $ctx['now'];
    $nowS = $now->format('Y-m-d H:i:s');
    $today = $now->format('Y-m-d');
    $state = dashboard_attgora_kalender_state($pdo, $key);
    $used = [];
    foreach (dashboard_attgora_egna_load($pdo) as $t) {
        if (isset($t['from_booking'])) {
            $used[(string) $t['from_booking']] = true;
        }
    }
    $company = trim((string) ($ctx['company'] ?? ''));
    $from = $now->modify('-' . DASHBOARD_ATTGORA_KAL_SUGGEST_DAYS . ' days')->format('Y-m-d H:i:s');
    $to = $now->modify($today . ' 00:00:00')->modify('+' . DASHBOARD_ATTGORA_KAL_ROWS_DAYS . ' days')->format('Y-m-d H:i:s');
    foreach ($store->bookingsBetween($from, $to, $company !== '' ? $company : null) as $b) {
        $id = (string) ($b['id'] ?? '');
        $starts = (string) ($b['starts_at'] ?? '');
        $ends = (string) ($b['ends_at'] ?? '') !== '' ? (string) $b['ends_at'] : $starts;
        if ($id === '' || $starts === '' || in_array((string) ($b['status'] ?? ''), ['cancelled', 'deleted'], true) || !dashboard_attgora_kalender_mine($b, $me)) {
            continue;
        }
        $b['ends_at'] = $ends;
        if ($ends >= $nowS) {
            if (!isset($state['done'][$id])) {
                $out['rows'][] = $b;
            }
        } elseif ($ends >= $from && !flow_booking_is_all_day($starts, $ends) && !isset($used[$id]) && !isset($state['hidden'][$id])) {
            $out['suggestions'][] = $b;
        }
    }
    usort($out['suggestions'], static fn (array $a, array $b): int => strcmp((string) $b['ends_at'], (string) $a['ends_at']));
    $out['suggestions'] = array_slice($out['suggestions'], 0, DASHBOARD_ATTGORA_KAL_SUGGEST_MAX);

    return $out;
}

function dashboard_attgora_kalender_name(array $b): string
{
    return trim((string) ($b['customer_name'] ?? ''));
}

/** Källa «kalender» i registret: mina kommande bokningar som rader. @return array{items:list<array<string,mixed>>, more:bool, more_url:string} */
function dashboard_attgora_from_kalender(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => flow_tab_url('bookings')];
    $now = $ctx['now'];
    $today = $now->format('Y-m-d');
    foreach (dashboard_attgora_kalender_load($ctx)['rows'] as $b) {
        $starts = (string) $b['starts_at'];
        $ends = (string) $b['ends_at'];
        $allDay = flow_booking_is_all_day($starts, $ends);
        $startDay = substr($starts, 0, 10);
        $day = $startDay < $today ? $today : $startDay;
        $clock = $startDay === $day && !$allDay;
        $at = $day . ' ' . ($clock ? substr($starts, 11, 5) . ':00' : '00:00:00');
        $what = trim((string) ($b['heading'] ?? '')) ?: (trim((string) ($b['job_type'] ?? '')) ?: 'Bokning');
        $cust = dashboard_attgora_kalender_name($b);
        $range = $allDay ? 'Heldag' : substr($starts, 11, 5) . '–' . (substr($ends, 0, 10) === $startDay ? substr($ends, 11, 5) : substr($ends, 8, 2) . '/' . substr($ends, 5, 2) . ' ' . substr($ends, 11, 5));
        $out['items'][] = [
            'key' => 'kalender:' . $b['id'],
            'kund' => $cust,
            'contact_id' => trim((string) ($b['contact_id'] ?? '')),
            'src' => 'kalender',
            'src_label' => 'Kalender',
            'group' => $day === $today ? 'today' : 'upcoming',
            'title' => $cust !== '' ? $what . ' hos ' . $cust : $what,
            'sub' => implode(' · ', array_filter([$range, trim((string) ($b['address'] ?? ''))], static fn (string $s): bool => $s !== '')),
            'when' => $day > $today ? dashboard_attgora_day_label($day) : dashboard_attgora_when($at, $now, $clock),
            'at' => $at,
            'day' => $day,
            'actions' => [
                ['kind' => 'toggle', 'action' => 'attgora.kal_done', 'id' => (string) $b['id'], 'done' => 1],
                ['kind' => 'link', 'href' => flow_tab_url('bookings'), 'label' => 'Öppna i Kalender'],
            ],
        ];
    }

    return $out;
}

/**
 * Förslagen till rutan «Fångat från kalendern».
 *
 * @param array<string,mixed> $ctx
 * @return list<array{id:string,title:string,sub:string,when:string,customer:string,add:array<string,string>,hide:array<string,string>}>
 */
function dashboard_attgora_kalender_suggestions(array $ctx): array
{
    $now = $ctx['now'];
    $out = [];
    foreach (dashboard_attgora_kalender_load($ctx)['suggestions'] as $b) {
        $cust = dashboard_attgora_kalender_name($b);
        $what = trim((string) ($b['heading'] ?? '')) ?: (trim((string) ($b['job_type'] ?? '')) ?: 'Mötet');
        $ends = (string) $b['ends_at'];
        $id = (string) $b['id'];
        $out[] = [
            'id' => $id,
            'title' => 'Följ upp mötet med ' . ($cust !== '' ? $cust : $what),
            'sub' => 'Mötet «' . $what . '» var ' . dashboard_attgora_when(dashboard_attgora_at($ends), $now, false) . ' ' . substr((string) $b['starts_at'], 11, 5) . '–' . substr($ends, 11, 5) . ' och har ingen uppföljning',
            'when' => dashboard_attgora_when(dashboard_attgora_at($ends), $now, false),
            'customer' => $cust,
            'add' => ['action' => 'attgora.kal_add', 'id' => $id],
            'hide' => ['action' => 'attgora.kal_hide', 'id' => $id],
        ];
    }

    return $out;
}

/** Bokningen $id om den är i mängden $set ('rows' eller 'suggestions') nu, annars null. */
function dashboard_attgora_kalender_find(string $id, string $set, ?DateTimeImmutable $now = null): ?array
{
    if (preg_match('/^\d{1,12}$/', $id) !== 1) {
        return null;
    }
    foreach (dashboard_attgora_kalender_load(dashboard_attgora_ctx($now))[$set] as $b) {
        if ((string) $b['id'] === $id) {
            return $b;
        }
    }

    return null;
}

/** Bockar av ($done) eller öppnar igen en av mina kalenderrader. Ändrar bara mitt eget tillstånd, aldrig bokningen. Falskt om id inte är en rad. */
function dashboard_attgora_kalender_done(string $id, bool $done = true, ?DateTimeImmutable $now = null): bool
{
    $pdo = dashboard_pdo();
    $key = dashboard_attgora_kalender_key();
    if (!$pdo instanceof PDO || $key === '') {
        return false;
    }
    $state = dashboard_attgora_kalender_state($pdo, $key);
    if ($done) {
        if (dashboard_attgora_kalender_find($id, 'rows', $now) === null) {
            return false;
        }
        $state['done'][$id] = date('Y-m-d H:i:s');
    } elseif (isset($state['done'][$id])) { // Ångra: id:t finns i mitt eget tillstånd
        unset($state['done'][$id]);
    } else {
        return false;
    }
    dashboard_attgora_kalender_state_save($pdo, $key, $state);

    return true;
}

/** «Inte nu»: döljer ett förslag. Falskt om id inte är ett förslag nu. */
function dashboard_attgora_kalender_hide(string $id, ?DateTimeImmutable $now = null): bool
{
    $pdo = dashboard_pdo();
    $key = dashboard_attgora_kalender_key();
    if (!$pdo instanceof PDO || $key === '' || dashboard_attgora_kalender_find($id, 'suggestions', $now) === null) {
        return false;
    }
    $state = dashboard_attgora_kalender_state($pdo, $key);
    $state['hidden'][$id] = date('Y-m-d H:i:s');
    dashboard_attgora_kalender_state_save($pdo, $key, $state);

    return true;
}

/** «Lägg till»: skapar en egen uppgift «Följ upp mötet med <kund>» med förfallodatum idag och from_booking. Id:t till uppgiften, eller null om id inte är ett förslag. */
function dashboard_attgora_kalender_add(string $id, ?DateTimeImmutable $now = null): ?string
{
    $b = dashboard_attgora_kalender_find($id, 'suggestions', $now);
    if ($b === null) {
        return null;
    }
    $cust = dashboard_attgora_kalender_name($b);
    $title = mb_substr('Följ upp mötet med ' . ($cust !== '' ? $cust : (trim((string) ($b['heading'] ?? '')) ?: 'kunden')), 0, DASHBOARD_ATTGORA_EGNA_TITLE_MAX);

    return dashboard_attgora_egna_add($title, date('Y-m-d'), null, null, (int) $b['id']);
}
