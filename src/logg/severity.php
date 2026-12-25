<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Allvarlighetsnivå för en felloggsrad: 'rod' (funktion eller data påverkas), 'gul' (bör åtgärdas), 'gron' (bara logg).
 * En enda källa: felloggsidan (src/pages/fel.php) och felrättarens GitHub-steg (src/fellogg_github.php, docs/felrattning.md)
 * använder samma indelning. Röd = akut ärende, gul = veckoärendet, grön = bara logg. Ren funktion, ingen I/O.
 */

const FLOW_LOG_SLOW_RED_MS = 10000;   // långsamt från och med detta är rött
const FLOW_LOG_SLOW_RED_BG_MS = 20000; // bakgrundsjobb: röd först nära Loopias vägg (25 s), under det är gult
const FLOW_LOG_SLOW_YELLOW_MS = 1500; // långsamt från och med detta är gult, under är grönt
const FLOW_LOG_HOT_COUNT = 20;        // så många förekomster av samma grupp inom FLOW_LOG_HOT_SEC gör en gul grupp röd
const FLOW_LOG_HOT_SEC = 3600;
/** Ytor där ett fel är akut: inloggning, ordrar/offerter, Fortnox, e-signering, utskick/sändning, inkorgsmottagning, samt fatala fel. */
const FLOW_FELLOGG_GH_AKUT_SURFACE = '/\A(?:auth|login|inlogg\w*|orders?|ordrar|offert\w*|quote\w*|fortnox|fullmakt\w*|esign\w*|signer\w*|foranmalan\w*|sms|email|mail\w*|utskick|send\w*|ses_inbound|inbox_(?:mottag\w*|receive\w*)|fatal|php_fatal)(?:[._\-\s]|\z)/';

/** @param array<string,mixed> $row surface, message, level, count, first/time, last/last_seen (alla valfria) */
function flow_log_severity(array $row): string
{
    $level = strtolower(trim((string) ($row['level'] ?? '')));
    $surface = strtolower(trim((string) ($row['surface'] ?? '')));
    $msg = (string) ($row['message'] ?? '');

    // Kundisolering: ett läckage mellan kunder är alltid rött.
    if (preg_match('/FlowTenantGuardException|tenant_id finns inte|annan kund|cross-tenant/i', $msg) === 1
        || (preg_match('/\A(?:tenant|isolering)/', $surface) === 1 && !in_array($level, ['info', 'debug'], true))) {
        return 'rod';
    }
    // Användarorsakat valideringsfel (flow_log_level_for_throwable): gult, utan hot-regeln och utan undantagsregeln.
    if ($level === 'validation') {
        return 'gul';
    }
    // Undantag och fatala fel.
    if (preg_match('/Uncaught|Exception|PDOException|TypeError|Fatalfel|Fatal error/i', $msg) === 1
        || in_array($level, ['critical', 'fatal', 'emergency', 'alert'], true)) {
        return 'rod';
    }
    // En schemaändring som inte kördes. Fel (saknad tabell eller kolumn) är rött. Info (objektet finns, avstängt med flit) är grönt.
    if (stripos($msg, 'schema_ddl är av') !== false && !in_array($level, ['info', 'debug'], true)) {
        return 'rod';
    }
    // Klick i bakgrundsflik (fart, skalet flaggar bg=1): användaren väntade inte, tiden är ingen väntan, alltid grönt.
    // Ett vanligt långsamt klick i samma flik är «långsamt klick» och följer tiden nedan.
    if ($surface === 'fart' && str_starts_with($msg, 'klick i bakgrundsflik')) {
        return 'gron';
    }
    // Långsamt: nivån följer tiden. Typen (kind) ur meddelandet: bara «långsam request» är total (20 s-gränsen för bakgrundssidor).
    if ((str_contains(strtolower($msg), 'långsam') || $surface === 'fart') && preg_match('/(\d+) ms/', $msg, $m) === 1) {
        $ms = (int) $m[1];
        // Sidan ur «p=<sida>». Bara request-, klick- och frågeraderna når hit, bakgrundsflik hanteras ovan.
        $page = preg_match('/\bp=([a-z0-9_-]{1,32})\b/', $msg, $pm) === 1 ? $pm[1] : '';
        $kind = str_starts_with($msg, 'långsam request') ? 'total' : (str_starts_with($msg, 'långsamt klick') ? 'click' : 'query');

        return flow_log_slow_level($page, $ms, $kind);
    }
    $isErr = in_array($level, ['', 'error'], true); // rader utan level räknas som error (flow_log_app_error)
    if ($isErr && preg_match(FLOW_FELLOGG_GH_AKUT_SURFACE, $surface) === 1) {
        return 'rod';
    }
    // Lantmäteriets tidsbudget som info (#1201) är en förväntad utgång: grönt. Timeout och curl 28 förblir gula.
    // Timtak nått (info, högst en rad per timme) är samma förväntade utgång.
    if (in_array($level, ['info', 'debug'], true) && (stripos($msg, 'tidsbudget slut') !== false || stripos($msg, 'timtak nått') !== false)
        && preg_match('/timeout|timed out/i', $msg) !== 1 && (string) ($row['curl_errno'] ?? '') !== '28') {
        return 'gron';
    }
    // «tidsbudget graph» är reserverad för budget_cut-loggen i inkorg_graph.php och används inte i andra meddelanden. Ingen ytbegränsning: graph_person loggar på annan yta.
    // Budgetkapad Graph-GET (tidsbudget graph): förväntad utgång, grönt oavsett nivå. Full timeout har «timed out»/curl 28 och förblir gul.
    if (stripos($msg, 'tidsbudget graph') !== false && preg_match('/timeout|timed out/i', $msg) !== 1
        && (string) ($row['curl_errno'] ?? '') !== '28') {
        return 'gron';
    }
    // Undantag från mejlregeln (KOM-180) är en avsiktlig utgång: grönt.
    if (stripos($msg, 'Hopslagning ej gjord (undantag)') !== false && stripos($msg, 'Hopslagning hoppades över') === false) {
        return 'gron';
    }
    // Externa tjänster som inte svarar i tid, och hopslagning som hoppades över: gult, aldrig hot-regeln.
    if (preg_match('/timeout|timed out|tidsbudget slut/i', $msg) === 1
        || (string) ($row['curl_errno'] ?? '') === '28'
        || (str_contains($surface, 'lantm') && preg_match('/uppslag/i', $msg) === 1)
        || stripos($msg, 'Hopslagning hoppades över') !== false) {
        return 'gul';
    }
    if (in_array($level, ['info', 'debug'], true)) {
        return 'gron';
    }
    // Övriga fel och varningar: gult, men minst FLOW_LOG_HOT_COUNT inom en timme är akut.
    $first = (string) ($row['first'] ?? $row['time'] ?? '');
    $lastTs = isset($row['last_seen']) && (int) $row['last_seen'] > 0 ? (int) $row['last_seen'] : (int) strtotime((string) ($row['last'] ?? $row['time'] ?? ''));
    $span = max(0, $lastTs - (int) strtotime($first));

    return max(1, (int) ($row['count'] ?? 1)) >= FLOW_LOG_HOT_COUNT && $span <= FLOW_LOG_HOT_SEC ? 'rod' : 'gul';
}

/**
 * Bakgrundsjobb som ingen användare väntar på. Deras tid får gälla längre innan den blir röd.
 * Ren funktion, ingen I/O.
 *
 * @return list<string>
 */
function flow_log_slow_background_pages(): array
{
    return [
        'tick', 'sms-cron', 'sms-tick', 'klassning', 'offertko', 'sparrko', 'mejlko', 'kalender_sms',
        'orderreparation', 'graph_prenumeration', 'natt_backup', 'natt_index', 'natt_gallring',
        'hook', // webhook: maskinanrop, Fortnox-läsning sida för sida är avsiktligt seriell
        'deploy', // engångsskript vid deploy (deploy-*.php), Graph-anrop kan vara långsamma
    ];
}

/**
 * Nivå för en långsam rad på en viss sida: 'rod', 'gul' eller 'gron'. Ren funktion, ingen I/O.
 * $kind: 'total' (sidans request), 'click', 'query' eller 'session'. 20 s-gränsen för bakgrundsjobb gäller bara total på en bakgrundssida.
 */
function flow_log_slow_level(string $page, int $ms, string $kind = 'total'): string
{
    // Deployens engångsskript: långsam request är aldrig röd, högst gul (undantag och fel följer andra regler).
    if ($page === 'deploy' && $kind === 'total') {
        return $ms >= FLOW_LOG_SLOW_YELLOW_MS ? 'gul' : 'gron';
    }
    $bg = $kind === 'total' && in_array($page, flow_log_slow_background_pages(), true);
    $redMs = $bg ? FLOW_LOG_SLOW_RED_BG_MS : FLOW_LOG_SLOW_RED_MS;

    return $ms >= $redMs ? 'rod' : ($ms >= FLOW_LOG_SLOW_YELLOW_MS ? 'gul' : 'gron');
}

/** Nivå -> text och rangordning, för sidan. */
const FLOW_LOG_SEVERITY_LABELS = ['rod' => 'Röd', 'gul' => 'Gul', 'gron' => 'Grön'];
