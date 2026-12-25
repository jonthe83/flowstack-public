<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
if (is_file(__DIR__ . '/bugg_github.php')) { require_once __DIR__ . '/bugg_github.php'; }
require_once __DIR__ . '/rate_file.php';
require_once __DIR__ . '/logg/LogDomain.php';
require_once __DIR__ . '/logg/severity.php';
flow_deny_if_direct(__FILE__);

/**
 * Fellogg steg 2 i tre nivåer (docs/felrattning.md): nya felgrupper (app_error per fingerprint, aktuell kund). Körs från tick.php först i varje kunds varv (flow_tick_fellogg_github_step), före de tunga jobben.
 * - Nivå 3, akut: fel på yta för inloggning, ordrar/offerter, Fortnox, e-signering, utskick eller inkorgsmottagning, eller minst 20
 *   förekomster inom en timme. Ett ärende direkt (etiketter fellogg, från-appen, akut).
 * - Nivå 2: övriga fel och varningar. Inget eget ärende: raden samlas i en global veckolista (log_docs, nyckel fellogg_github.vecka.ÅÅÅÅ-VV)
 *   och blir högst ETT ärende per vecka för alla kunder (etiketter fellogg, från-appen, veckosammanställning), skapat veckan efter.
 * - Nivå 1: info. Bara loggen.
 * Läge i config `fellogg_github_mode`: off (saknas = off) | shadow | live.
 * - shadow: ingen HTTP alls. Räknar vad varje nivå skulle ha gjort och skriver högst en sammanfattningsrad per timme (yta fellogg_github).
 * - live: ärende via transporten i src/bugg_github.php (samma token-fil, https, ingen redirect), markör i kroppen och uppslag före POST,
 *   inom samma tak som buggrapporterna (flow_bug_gh_cap: 10/h, 30/dygn och kund).
 * Ärendet har bara maskade fält (flow_log_mask_strict): yta, meddelande, fil:rad, antal, första/senaste tid, kund-id och fingerprint.
 * Ingen request-kontext, ingen stack, ingen kunddata. Tillståndet ligger i log_docs (SQL, en rad per kund och läge), ingen ny tabell.
 */

const FLOW_FELLOGG_GH_LATE_MIN = 1.5; // sen-gräns = minsta curl-gräns (1 s) + 0,5 s, i stället för fasta 4 s
const FLOW_FELLOGG_GH_LABELS = ['fellogg', 'från-appen'];
const FLOW_FELLOGG_GH_LABELS_AKUT = ['fellogg', 'från-appen', 'akut'];
const FLOW_FELLOGG_GH_LABELS_VECKA = ['fellogg', 'från-appen', 'veckosammanställning'];
const FLOW_FELLOGG_GH_WEEK_PER_VARV = 50; // nivå 2-grupper som samlas per varv och kund
const FLOW_FELLOGG_GH_WEEK_ROWS = 150;   // rader i veckolistan (ärendets kropp ryms under GitHubs 65 536 tecken)
const FLOW_FELLOGG_GH_WEEK_MSG = 100;    // tecken meddelande per rad i veckolistan
const FLOW_FELLOGG_GH_SURFACE = 'fellogg_github';
const FLOW_FELLOGG_GH_PER_VARV = 5;      // nya felgrupper per varv
const FLOW_FELLOGG_GH_VARV_SEC = 600;    // ett varv per 10 min och kund
const FLOW_FELLOGG_GH_SCAN = 200;        // rader per läsning
const FLOW_FELLOGG_GH_PAGES = 10;        // sidor (FLOW_FELLOGG_GH_SCAN rader var) per varv, högst
const FLOW_FELLOGG_GH_SCAN_SEC = 1.0;    // tidsbudget för läsningen, nästa sida läses inte efter den
const FLOW_FELLOGG_GH_FAILS_MAX = 200;   // grupper med räknade misslyckade POST i tillståndet
const FLOW_FELLOGG_GH_SEEN_MAX = 2000;   // sedda fingerprints i tillståndet
const FLOW_FELLOGG_GH_FIRST_SEC = 86400; // första varvet: bara senaste dygnet, inte hela historiken

function flow_fellogg_github_mode(): string
{
    $mode = $GLOBALS['_FLOW_FELLOGG_GITHUB_MODE'] ?? (function_exists('flow_config') ? (flow_config()['fellogg_github_mode'] ?? 'off') : 'off'); // global: endast test

    return in_array($mode, ['shadow', 'live'], true) ? $mode : 'off';
}

function flow_fellogg_gh_now(): int
{
    return function_exists('flow_fellogg_now') ? flow_fellogg_now() : time();
}

/** Sidokanal från flow_fellogg_gh_create till tick: senaste HTTP-kod (0 = inget anrop) och ärendets länk. */
function flow_fellogg_gh_last(?array $set = null): array
{
    static $last = ['http' => 0, 'issue' => ''];
    if ($set !== null) {
        $last = $set + $last;
    }

    return $last;
}

function flow_fellogg_gh_marker(string $fp): string
{
    return '<!-- flowstack-fellogg-fp:' . $fp . ' -->';
}

/** @return array{cursor:int, last_ok:int, last_http:int, since:string, seen:array<string,int>, seen2:array<string,int>, pending:list<string>, pending_t:array{akut:int, vecka:int, logg:int}, fails:array<string,int>} */
function flow_fellogg_gh_state_read(PDO $pdo, string $mode): array
{
    $raw = flow_log_repo($pdo)->docGet(flow_tenant_settings_key('fellogg_github.' . $mode));
    $st = [
        'cursor' => max(0, (int) ($raw['cursor'] ?? 0)),
        'since' => is_string($raw['since'] ?? null) ? $raw['since'] : '',
        'seen' => [],
        'seen2' => [],
        'pending' => [],
        'pending_t' => ['akut' => 0, 'vecka' => 0, 'logg' => 0],
        'fails' => [],
        'last_ok' => max(0, (int) ($raw['last_ok'] ?? 0)),
        'last_http' => max(0, (int) ($raw['last_http'] ?? 0)),
    ];
    foreach (is_array($raw['fails'] ?? null) ? $raw['fails'] : [] as $k => $v) {
        if (preg_match('/\A[0-9a-f]{16}\z/', (string) $k) === 1 && (int) $v > 0) {
            $st['fails'][(string) $k] = (int) $v;
        }
    }
    foreach (['seen', 'seen2'] as $map) {
        foreach (is_array($raw[$map] ?? null) ? $raw[$map] : [] as $k => $v) {
            if (preg_match('/\A[0-9a-f]{16}\z/', (string) $k) === 1) {
                $st[$map][(string) $k] = (int) $v;
            }
        }
    }
    foreach (['akut', 'vecka', 'logg'] as $k) {
        $st['pending_t'][$k] = max(0, (int) ($raw['pending_t'][$k] ?? 0));
    }
    foreach (is_array($raw['pending'] ?? null) ? $raw['pending'] : [] as $v) {
        if (is_string($v) && preg_match('/\A[0-9a-f]{8}\z/', $v) === 1) {
            $st['pending'][] = $v;
        }
    }
    if ($raw === null) {
        $st['since'] = date('Y-m-d H:i:s', flow_fellogg_gh_now() - FLOW_FELLOGG_GH_FIRST_SEC);
    }

    return $st;
}

function flow_fellogg_gh_state_write(PDO $pdo, string $mode, array $st): void
{
    foreach (['seen', 'seen2'] as $map) {
        arsort($st[$map]);
        $st[$map] = array_slice($st[$map], 0, FLOW_FELLOGG_GH_SEEN_MAX, true);
    }
    $st['pending'] = array_slice($st['pending'], 0, 20);
    $st['fails'] = array_slice($st['fails'], -FLOW_FELLOGG_GH_FAILS_MAX, null, true);
    flow_log_repo($pdo)->docPut(flow_tenant_settings_key('fellogg_github.' . $mode), $st);
}

/** Rader som aldrig räknas: stegets egna rader, buggtakets rad och rader utan giltigt fingerprint. Info-rader är nivå 1 och räknas bara. */
function flow_fellogg_gh_skip(array $row, int $tenantId): bool
{
    $fp = strtolower((string) ($row['fingerprint'] ?? ''));

    return preg_match('/\A[0-9a-f]{64}\z/', $fp) !== 1
        || (string) ($row['surface'] ?? '') === FLOW_FELLOGG_GH_SURFACE
        || $fp === hash('sha256', 'bug-github-cap|' . $tenantId);
}

/** Nivå 1 (bara logg): grön enligt flow_log_severity. Röda och gula info-rader (långsamt, timeout) är inte logg. */
function flow_fellogg_gh_is_logg(array $row): bool
{
    return flow_log_severity($row) === 'gron';
}

/** Nivå för en grupp: 3 akut (röd), 2 veckosammanställning (gul), 1 bara logg (grön). Samma indelning som felloggssidan. */
function flow_fellogg_gh_tier(array $g): int
{
    $row = $g['row'];
    $row['count'] = $g['count'];
    $row['first'] = $g['first'];
    $row['last'] = $g['last'];
    unset($row['time'], $row['last_seen']);

    return ['rod' => 3, 'gul' => 2, 'gron' => 1][flow_log_severity($row)];
}

/**
 * Nya felgrupper i ordning (högst $max akuta och $maxWeekly för veckolistan), nivån per grupp, antal info-grupper (nivå 1) och
 * markören som är säker att flytta till (rader efter den läses igen nästa varv). Nivå 2-grupper som redan samlats ($seen2) hoppas över.
 *
 * @param list<array{id:int, row:array<string,mixed>}> $lines
 * @return array{groups:list<array<string,mixed>>, cursor:int, logged:int, full:bool}
 */
function flow_fellogg_gh_groups(array $lines, array $seen, int $cursor, int $max, int $tenantId, array $seen2 = [], int $maxWeekly = FLOW_FELLOGG_GH_WEEK_PER_VARV): array
{
    $all = [];
    $logged = [];
    foreach ($lines as $l) {
        $row = $l['row'];
        if (flow_fellogg_gh_skip($row, $tenantId)) {
            continue;
        }
        $fp = strtolower((string) $row['fingerprint']);
        if (flow_fellogg_gh_is_logg($row)) {
            $logged[$fp] = true;
            continue;
        }
        if (isset($seen[substr($fp, 0, 16)])) {
            continue;
        }
        $time = (string) ($row['time'] ?? '');
        $last = isset($row['last_seen']) && (int) $row['last_seen'] > 0 ? date('Y-m-d H:i:s', (int) $row['last_seen']) : $time;
        if (!isset($all[$fp])) {
            $all[$fp] = ['fp' => $fp, 'first_id' => $l['id'], 'row' => $row, 'count' => 0, 'first' => $time, 'last' => $last];
        }
        $g = &$all[$fp];
        $g['count'] += max(1, (int) ($row['count'] ?? 1));
        if ($time !== '' && ($g['first'] === '' || strcmp($time, $g['first']) < 0)) {
            $g['first'] = $time;
        }
        if (strcmp($last, $g['last']) > 0) {
            $g['last'] = $last;
        }
        unset($g);
    }
    $groups = [];
    $n = [2 => 0, 3 => 0];
    $limit = [2 => $maxWeekly, 3 => $max];
    $stop = null;
    foreach ($all as $fp => $g) {
        $g['tier'] = flow_fellogg_gh_tier($g);
        if ($g['tier'] === 2 && isset($seen2[substr($fp, 0, 16)])) {
            continue;
        }
        if ($n[$g['tier']] >= $limit[$g['tier']]) {
            $stop = $stop === null ? $g['first_id'] : min($stop, $g['first_id']);
            continue;
        }
        $n[$g['tier']]++;
        $groups[] = $g;
    }
    $end = $lines === [] ? $cursor : $lines[count($lines) - 1]['id'];

    return ['groups' => $groups, 'cursor' => $stop !== null ? $stop - 1 : $end, 'logged' => count($logged), 'full' => $stop !== null];
}

/**
 * Läser sidor efter markören tills det finns nog med nya grupper, sidan inte var full, sidtaket nåtts eller tidsbudgeten
 * (egen, och tickens slut minus minsta tid) är slut. Första sidan läses alltid. Samma LIMIT och index som en enskild sida.
 *
 * @return array{groups:list<array<string,mixed>>, cursor:int, logged:int, full:bool}
 */
function flow_fellogg_gh_scan(array $st, int $tenantId, ?float $deadline, float $minLeft, float $budgetSec = FLOW_FELLOGG_GH_SCAN_SEC): array
{
    $stop = microtime(true) + $budgetSec;
    $lines = [];
    $after = $st['cursor'];
    for ($page = 0; $page < FLOW_FELLOGG_GH_PAGES; $page++) {
        $got = flow_log_app_error_after($after, $st['since'], FLOW_FELLOGG_GH_SCAN);
        $lines = array_merge($lines, $got);
        $pick = flow_fellogg_gh_groups($lines, $st['seen'], $st['cursor'], FLOW_FELLOGG_GH_PER_VARV, $tenantId, $st['seen2'] ?? []);
        if (count($got) < FLOW_FELLOGG_GH_SCAN || $pick['full']) {
            break;
        }
        $after = $got[count($got) - 1]['id'];
        $now = microtime(true);
        if ($now >= $stop || ($deadline !== null && ($deadline - $now) < $minLeft)) {
            break;
        }
    }

    return $pick;
}

/** Curl-gräns per GitHub-anrop: högst 5 s och alltid minst 0,5 s under det som är kvar av deadline, så steget slutar före sin egen gräns. */
function flow_fellogg_gh_timeout(?float $deadline): int
{
    return $deadline === null ? 5 : max(1, min(5, (int) floor($deadline - microtime(true) - 0.5)));
}

/** Maskad text på en rad, för titel och inline-fält. */
function flow_fellogg_gh_text(mixed $v, int $max = 300): string
{
    $s = flow_bug_gh_clean(flow_log_mask_strict(is_scalar($v) ? (string) $v : ''));
    $s = (string) preg_replace('~((?:https?://|/)[^\s?#]*)[?#]\S*~i', '$1?…', $s); // URL-parametrar och fragment kan bära kunduppgifter
    $s = trim((string) preg_replace('/\s+/', ' ', $s));

    return mb_strlen($s, 'UTF-8') > $max ? rtrim(mb_substr($s, 0, $max, 'UTF-8')) . '…' : $s;
}

function flow_fellogg_gh_title(array $g): string
{
    $surface = flow_fellogg_gh_text($g['row']['surface'] ?? '', 40);
    $msg = str_replace('@', '', flow_fellogg_gh_text($g['row']['message'] ?? '', 80));

    return 'Fellogg: ' . ($surface !== '' ? $surface : 'okänd') . ($msg !== '' ? ' – ' . $msg : '') . ' [' . substr($g['fp'], 0, 8) . ']';
}

function flow_fellogg_gh_body(array $g, int $tenantId): string
{
    $row = $g['row'];
    $file = flow_fellogg_gh_text($row['file'] ?? '', 200);
    $line = is_numeric($row['line'] ?? null) ? (int) $row['line'] : 0;
    $at = $file !== '' ? flow_bug_gh_inline($file . ($line > 0 ? ':' . $line : '')) : '–';
    $msg = flow_fellogg_gh_text($row['message'] ?? '', 2000);

    return flow_fellogg_gh_marker($g['fp']) . "\n"
        . '**Yta:** ' . flow_bug_gh_inline(flow_fellogg_gh_text($row['surface'] ?? '', 40) ?: 'okänd') . "\n\n"
        . '**Fil:** ' . $at . "\n\n"
        . '**Antal:** ' . (int) $g['count'] . "\n\n"
        . '**Första:** ' . flow_bug_gh_inline(flow_fellogg_gh_text($g['first'], 40)) . "\n\n"
        . '**Senaste:** ' . flow_bug_gh_inline(flow_fellogg_gh_text($g['last'], 40)) . "\n\n"
        . '**Kund:** tenant_id ' . $tenantId . "\n\n"
        . '**Fingerprint:** ' . flow_bug_gh_inline($g['fp']) . "\n\n"
        . "### Meddelande\n\n" . ($msg !== '' ? flow_bug_gh_md($msg) : '–') . "\n";
}

/** Kort rad i felloggen under stegets egen yta (blir aldrig kandidat), högst en per timme och slag. */
function flow_fellogg_gh_log(string $what, int $tenantId, string $message): bool
{
    if (!flow_rate_file_take('fellogg-github-' . $what . '-t' . $tenantId, [3600 => 1])) {
        return false;
    }
    flow_log_app_error(FLOW_FELLOGG_GH_SURFACE, $message, ['skip_request' => true, 'path' => '/tick.php', 'level' => 'info']);

    return true;
}

/**
 * Skapar ärendet för en grupp. @return string created|existing|late|capped|failed|post_failed|permanent
 */
function flow_fellogg_gh_create(array $cfg, array $g, int $tenantId, ?float $deadline, array $labels = FLOW_FELLOGG_GH_LABELS_AKUT): string
{
    flow_fellogg_gh_last(['http' => 0, 'issue' => '']);
    if (flow_bug_gh_late($deadline, FLOW_FELLOGG_GH_LATE_MIN)) {
        return 'late';
    }
    if (!flow_bug_gh_cap($tenantId, false)) {
        return 'capped';
    }
    $found = flow_bug_gh_find_marker($cfg, flow_fellogg_gh_marker($g['fp']), 'flowstack-fellogg-fp:' . $g['fp'], flow_fellogg_gh_timeout($deadline), $deadline, FLOW_FELLOGG_GH_LATE_MIN);
    if (!$found['ok']) {
        flow_fellogg_gh_last(['http' => (int) ($found['status'] ?? 0)]);

        return 'failed'; // okänt om det finns: ingen POST
    }
    if ($found['issue'] !== null) {
        return 'existing';
    }
    if (flow_bug_gh_late($deadline, FLOW_FELLOGG_GH_LATE_MIN)) {
        return 'late';
    }
    if (!flow_bug_gh_cap($tenantId, true)) {
        return 'capped';
    }
    $r = flow_bug_gh_http('POST', 'https://api.github.com/repos/' . $cfg['repo'] . '/issues', [
        'title' => flow_fellogg_gh_title($g),
        'body' => flow_fellogg_gh_body($g, $tenantId),
        'labels' => $labels,
    ], $cfg['token'], flow_fellogg_gh_timeout($deadline));
    $issue = flow_bug_gh_issue_from($r['body'], $cfg['repo']);
    flow_fellogg_gh_last(['http' => $r['status'], 'issue' => $r['status'] === 201 && $issue !== null ? $issue['url'] : '']);
    if ($r['status'] === 201 && $issue !== null) {
        return 'created';
    }

    return in_array($r['status'], FLOW_BUG_GH_PERMANENT_HTTP, true) ? 'permanent' : 'post_failed';
}

// --- Nivå 2: veckolistan. Ett globalt (inte kundbundet) dokument per vecka. Ingen sida, inget API och ingen kund läser den. ---

function flow_fellogg_gh_week_of(int $ts): string
{
    return date('o-W', $ts);
}

function flow_fellogg_gh_week_marker(string $week): string
{
    return '<!-- flowstack-fellogg-vecka:' . $week . ' -->';
}

function flow_fellogg_gh_week_key(string $week): string
{
    return 'fellogg_github.vecka.' . $week;
}

/** @return array{rows:array<string,array<string,mixed>>, dropped:int, issue:int} issue: 0 = inte skapat, 1 = skapat (eller fanns redan), -1 = uppgivet */
function flow_fellogg_gh_week_read(PDO $pdo, string $week): array
{
    $raw = flow_log_repo($pdo)->docGetGlobal(flow_fellogg_gh_week_key($week)) ?? [];
    $rows = [];
    foreach (is_array($raw['rows'] ?? null) ? $raw['rows'] : [] as $k => $r) {
        if (is_array($r) && preg_match('/\A[0-9]{1,9}\|[0-9a-f]{16}\z/', (string) $k) === 1) {
            $rows[(string) $k] = $r;
        }
    }

    return ['rows' => $rows, 'dropped' => max(0, (int) ($raw['dropped'] ?? 0)), 'issue' => (int) ($raw['issue'] ?? 0)];
}

/** Lägger kundens nivå 2-grupper i veckans lista. En grupp som redan finns räknas inte om (ett omförsök ger ingen dubbelräkning). */
function flow_fellogg_gh_week_collect(PDO $pdo, string $week, int $tenantId, array $groups): void
{
    $doc = flow_fellogg_gh_week_read($pdo, $week);
    foreach ($groups as $g) {
        $k = $tenantId . '|' . substr($g['fp'], 0, 16);
        if (isset($doc['rows'][$k])) {
            continue;
        }
        if (count($doc['rows']) >= FLOW_FELLOGG_GH_WEEK_ROWS) {
            $doc['dropped']++;
            continue;
        }
        $row = $g['row'];
        $file = flow_fellogg_gh_text($row['file'] ?? '', 120);
        $line = is_numeric($row['line'] ?? null) ? (int) $row['line'] : 0;
        $doc['rows'][$k] = [
            't' => $tenantId,
            'fp' => $g['fp'],
            'surface' => flow_fellogg_gh_text($row['surface'] ?? '', 40),
            'msg' => flow_fellogg_gh_text($row['message'] ?? '', FLOW_FELLOGG_GH_WEEK_MSG),
            'at' => $file !== '' ? $file . ($line > 0 ? ':' . $line : '') : '',
            'n' => (int) $g['count'],
        ];
    }
    flow_log_repo($pdo)->docPutGlobal(flow_fellogg_gh_week_key($week), $doc);
}

/** Veckor före innevarande (de två senaste) med en lista och inget ärende än. @return array<string, array> */
function flow_fellogg_gh_week_due(PDO $pdo, int $now): array
{
    $due = [];
    $cur = flow_fellogg_gh_week_of($now);
    foreach ([7, 14] as $days) {
        $w = flow_fellogg_gh_week_of($now - $days * 86400);
        $doc = $w !== $cur ? flow_fellogg_gh_week_read($pdo, $w) : null;
        if ($doc !== null && $doc['issue'] === 0 && $doc['rows'] !== []) {
            $due[$w] = $doc;
        }
    }

    return $due;
}

function flow_fellogg_gh_week_body(string $week, array $doc): string
{
    $rows = array_values($doc['rows']);
    usort($rows, static fn ($a, $b) => (int) ($b['n'] ?? 0) <=> (int) ($a['n'] ?? 0));
    $out = flow_fellogg_gh_week_marker($week) . "\n"
        . '**Vecka:** ' . flow_bug_gh_inline($week) . "\n\n"
        . '**Felgrupper:** ' . count($rows) . ($doc['dropped'] > 0 ? ' (och ' . (int) $doc['dropped'] . ' till som inte ryms)' : '') . "\n\n"
        . "### Felgrupper\n\n";
    foreach ($rows as $r) {
        $out .= '- ' . flow_bug_gh_inline((string) ($r['surface'] ?? '') ?: 'okänd')
            . ' ' . flow_bug_gh_inline((string) ($r['at'] ?? '') ?: '–')
            . ' – ' . flow_bug_gh_md((string) ($r['msg'] ?? ''))
            . ' (antal ' . (int) ($r['n'] ?? 0) . ', kund ' . (int) ($r['t'] ?? 0) . ', fingerprint ' . flow_bug_gh_inline((string) ($r['fp'] ?? '')) . ")\n";
    }

    return $out;
}

/** Veckoärendet: markör och uppslag före POST, så två kunders tick aldrig ger två. @return string created|existing|late|capped|failed|post_failed|permanent */
function flow_fellogg_gh_week_create(array $cfg, string $week, array $doc, int $tenantId, ?float $deadline): string
{
    if (flow_bug_gh_late($deadline, FLOW_FELLOGG_GH_LATE_MIN)) {
        return 'late';
    }
    if (!flow_bug_gh_cap($tenantId, false)) {
        return 'capped';
    }
    $found = flow_bug_gh_find_marker($cfg, flow_fellogg_gh_week_marker($week), 'flowstack-fellogg-vecka:' . $week, flow_fellogg_gh_timeout($deadline), $deadline, FLOW_FELLOGG_GH_LATE_MIN);
    if (!$found['ok']) {
        return 'failed';
    }
    if ($found['issue'] !== null) {
        return 'existing';
    }
    if (flow_bug_gh_late($deadline, FLOW_FELLOGG_GH_LATE_MIN) || !flow_bug_gh_cap($tenantId, true)) {
        return flow_bug_gh_late($deadline, FLOW_FELLOGG_GH_LATE_MIN) ? 'late' : 'capped';
    }
    $r = flow_bug_gh_http('POST', 'https://api.github.com/repos/' . $cfg['repo'] . '/issues', [
        'title' => 'Fellogg vecka ' . $week,
        'body' => flow_fellogg_gh_week_body($week, $doc),
        'labels' => FLOW_FELLOGG_GH_LABELS_VECKA,
    ], $cfg['token'], flow_fellogg_gh_timeout($deadline));
    if ($r['status'] === 201 && flow_bug_gh_issue_from($r['body'], $cfg['repo']) !== null) {
        return 'created';
    }

    return in_array($r['status'], FLOW_BUG_GH_PERMANENT_HTTP, true) ? 'permanent' : 'post_failed';
}

/**
 * Ett varv för aktuell kund. Fel är aldrig fatala för ticken.
 * @return array{mode:string, groups:int, created:int, akut?:int, vecka?:int, logg?:int, vecka_ärenden?:int, skipped?:string}
 */
function flow_fellogg_github_tick(?float $deadline = null): array
{
    $res = ['mode' => 'off', 'groups' => 0, 'created' => 0];
    try {
        $mode = flow_fellogg_github_mode();
        $res['mode'] = $mode;
        if ($mode === 'off') {
            return $res;
        }
        $minLeft = function_exists('flow_tick_job_min_seconds') ? (flow_tick_job_min_seconds()['fellogg_github'] ?? 3.0) : 3.0;
        if ($deadline !== null && ($deadline - microtime(true)) < $minLeft) {
            return $res + ['skipped' => 'tidsgrans'];
        }
        $cfg = null;
        if ($mode === 'live') {
            $cfg = flow_bug_github_config();
            if ($cfg === null || (!is_callable($GLOBALS['FLOW_BUG_GITHUB_HTTP'] ?? null) && flow_integration_locked())) {
                return $res + ['skipped' => 'unconfigured'];
            }
        }
        $tenantId = flow_tenant_param();
        if (!flow_rate_file_take('fellogg-github-varv-t' . $tenantId, [FLOW_FELLOGG_GH_VARV_SEC => 1])) {
            return $res + ['skipped' => 'varv']; // före all DB-åtkomst
        }
        $pdo = flow_log_pdo_raw();
        if (!$pdo instanceof PDO || !flow_log_table_exists($pdo, 'log_docs')) {
            return $res + ['skipped' => 'no_sql'];
        }
        $st = flow_fellogg_gh_state_read($pdo, $mode);
        $pick = flow_fellogg_gh_scan($st, $tenantId, $deadline, (float) $minLeft);
        $akut = array_values(array_filter($pick['groups'], static fn ($g) => $g['tier'] === 3));
        $vecka = array_values(array_filter($pick['groups'], static fn ($g) => $g['tier'] === 2));
        $res['groups'] = count($pick['groups']);
        $res['akut'] = count($akut);
        $res['vecka'] = count($vecka);
        $res['logg'] = $pick['logged'];
        $cursor = $pick['cursor'];
        $now = flow_fellogg_gh_now();
        $due = [];

        if ($mode === 'shadow') {
            $pdo = null;
            foreach ($akut as $g) {
                $st['seen'][substr($g['fp'], 0, 16)] = $now;
                $st['pending'][] = substr($g['fp'], 0, 8);
            }
            foreach ($vecka as $g) {
                $st['seen2'][substr($g['fp'], 0, 16)] = $now;
            }
            $st['pending_t']['akut'] += count($akut);
            $st['pending_t']['vecka'] += count($vecka);
            $st['pending_t']['logg'] += $pick['logged'];
            if ($st['pending_t']['akut'] + $st['pending_t']['vecka'] > 0) {
                $t = $st['pending_t'];
                $list = implode(', ', array_slice($st['pending'], 0, 10)) . (count($st['pending']) > 10 ? ', …' : '');
                $msg = 'skugga: nivå 3 akut ' . $t['akut'] . ' ärenden' . ($list !== '' ? ' (fp ' . $list . ')' : '')
                    . ', nivå 2 veckosammanställning ' . $t['vecka'] . ' rader, nivå 1 bara logg ' . $t['logg'];
                if (flow_fellogg_gh_log('skugga', $tenantId, $msg)) {
                    $st['pending'] = [];
                    $st['pending_t'] = ['akut' => 0, 'vecka' => 0, 'logg' => 0];
                }
            }
        } else {
            // Nivå 2 samlas först (bara SQL), och veckor som ska bli ärende läses innan anslutningen släpps.
            $week = flow_fellogg_gh_week_of($now);
            if ($vecka !== []) {
                flow_fellogg_gh_week_collect($pdo, $week, $tenantId, $vecka);
                foreach ($vecka as $g) {
                    $st['seen2'][substr($g['fp'], 0, 16)] = $now;
                }
            }
            $due = flow_fellogg_gh_week_due($pdo, $now);
            $pdo = null;
            if (function_exists('flow_pdo_release_if_idle')) {
                flow_pdo_release_if_idle(); // ingen anslutning under anropen mot GitHub
            }
            $issues = [];
            $hooked = [];
            foreach ($akut as $g) {
                $how = flow_fellogg_gh_create($cfg, $g, $tenantId, $deadline);
                $k16 = substr($g['fp'], 0, 16);
                $last = flow_fellogg_gh_last();
                if ($how === 'created') {
                    $st['last_ok'] = $now;
                }
                if ($last['http'] !== 0) {
                    $st['last_http'] = $last['http'];
                }
                if ($how === 'post_failed') {
                    // Räknas per grupp: efter FLOW_BUG_GH_MAX_ATTEMPTS misslyckade POST ges gruppen upp, så en trasig grupp inte tömmer taket.
                    $st['fails'][$k16] = ($st['fails'][$k16] ?? 0) + 1;
                    if ($st['fails'][$k16] >= FLOW_BUG_GH_MAX_ATTEMPTS) {
                        $how = 'permanent';
                    }
                }
                if (in_array($how, ['created', 'existing', 'permanent'], true)) {
                    $st['seen'][$k16] = $now;
                    unset($st['fails'][$k16]);
                    $res['created'] += $how === 'created' ? 1 : 0;
                    $hooked[] = $g;
                    if ($last['issue'] !== '') {
                        $issues[$g['fp']] = $last['issue'];
                    }
                    if ($how === 'permanent') {
                        error_log('fellogg github permanent fel fp ' . substr($g['fp'], 0, 8));
                    }
                    continue;
                }
                // Inte klart: markören stannar före gruppen, den och resten tas nästa varv.
                $cursor = min($cursor, $g['first_id'] - 1);
                if ($how === 'capped') {
                    flow_fellogg_gh_log('tak', $tenantId, 'GitHub-taket är nått (högst ' . FLOW_BUG_GH_MAX_PER_HOUR . ' per timme och ' . FLOW_BUG_GH_MAX_PER_DAY . ' per dygn). Nya felgrupper väntar.');
                }
                break;
            }
            // Webhooks till rutinerna (src/fellogg_webhook.php): akut för nya och återkommande nivå 3-grupper, daglig för nya nivå 2-grupper. Aldrig fatalt.
            require_once __DIR__ . '/fellogg_webhook.php';
            $byFp = [];
            foreach (array_merge($hooked, flow_fellogg_webhook_recurring($tenantId, $deadline)) as $g) {
                $byFp[$g['fp']] ??= $g; // nya (med ärendelänk) först, sedan återkommande röda; notify avstudsar och tar
            }
            $res['webhook_akut'] = flow_fellogg_webhook_notify('akut', array_values($byFp), $tenantId, $issues, $deadline)['sent'];
            $res['webhook_daglig'] = flow_fellogg_webhook_notify('daglig', $vecka, $tenantId, [], $deadline)['sent'];
            // Veckoärendet för förra veckan (högst ett: uppslag på markören först, och dokumentets flagga).
            $weekDone = [];
            foreach ($due as $w => $doc) {
                $how = flow_fellogg_gh_week_create($cfg, $w, $doc, $tenantId, $deadline);
                $res['vecka_ärenden'] = ($res['vecka_ärenden'] ?? 0) + ($how === 'created' ? 1 : 0);
                if (in_array($how, ['created', 'existing', 'permanent'], true)) {
                    $weekDone[$w] = $how === 'permanent' ? -1 : 1;
                } elseif ($how === 'capped' || $how === 'late') {
                    break;
                }
            }
            if ($weekDone !== []) {
                $pdo = flow_log_pdo_raw();
                if ($pdo instanceof PDO) {
                    foreach ($weekDone as $w => $flag) {
                        $doc = flow_fellogg_gh_week_read($pdo, $w);
                        $doc['issue'] = $flag;
                        flow_log_repo($pdo)->docPutGlobal(flow_fellogg_gh_week_key($w), $doc);
                    }
                }
            }
        }
        $st['cursor'] = max($st['cursor'], $cursor);
        $pdo = flow_log_pdo_raw();
        if ($pdo instanceof PDO) {
            flow_fellogg_gh_state_write($pdo, $mode, $st);
        }
    } catch (Throwable $e) {
        error_log('fellogg github tick ' . $e::class);
    }

    return $res;
}
