<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, klassning av inkommande ärenden: försök, tidsgränser, köning och paus.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_classify_clock(): int
{
    if (isset($GLOBALS['_FLOW_NOW']) && is_numeric($GLOBALS['_FLOW_NOW'])) {
        return (int) $GLOBALS['_FLOW_NOW'];
    }

    return time();
}

function flow_auto_classify_attempt_max(): int
{
    // Högst två försök totalt, timeout inräknad (xAI-kostnad). Därefter lämnas ärendet.
    return 2;
}

/** Efter så här många curl-timeout lämnas ärendet Oklassad och kön går vidare. */
function flow_auto_classify_timeout_give_up(): int
{
    return 2;
}

/** Pausen efter taket. Därefter köas ärendet om och räknaren nollställs. */
const FLOW_CLASSIFY_TIMEOUT_PAUSE_SEC = 3600;

/**
 * Klassningsjobbet (inte ticken) börjar ingen ny rad med mindre än så här många sekunder kvar: xAI-anrop (högst ca 8 s)
 * plus intaget (flow_auto_on_message) hann i larmet 9 dec 01:20 ta 22 s. Raden ligger kvar i kön och tas nästa körning.
 */
const FLOW_KLASSNING_DRAIN_MIN_LEFT_SEC = 12.0;

/** Högst så här många förfallna rader granskas per körning (varje granskning läser meddelande, ärende och märken). Resten väntar. */
const FLOW_KLASSNING_DRAIN_MAX_ROWS = 25;

/** Absolut tak på förfallna rader som tittas på per körning (köns kapacitet), så loopen alltid är begränsad. Gäller även rader som bara väntar på offertrum. */
const FLOW_KLASSNING_DRAIN_SCAN_CAP = 200;

/** Taket är en paus: gäller tills senaste timeouten är 60 min gammal. */
function flow_auto_classify_timeout_capped(array $labels): bool
{
    if ((int) ($labels['classify_timeout_count'] ?? 0) < flow_auto_classify_timeout_give_up()) {
        return false;
    }
    $at = flow_auto_classify_time_of($labels['classify_timeout_at'] ?? '');

    return $at > 0 && flow_auto_classify_clock() - $at < FLOW_CLASSIFY_TIMEOUT_PAUSE_SEC;
}

/** Sekunder att vänta efter så här många misslyckade försök: 2 min, 10 min, 30 min, 2 h, 6 h. */
function flow_auto_classify_backoff_seconds(int $attemptsAlreadyFailed): int
{
    $steps = [120, 600, 1800, 7200, 21600];
    $i = max(0, $attemptsAlreadyFailed - 1);
    if ($i >= count($steps)) {
        return $steps[count($steps) - 1];
    }

    return $steps[$i];
}

function flow_auto_classify_failed(array $labels): bool
{
    return trim((string) ($labels['classify_error'] ?? '')) !== '';
}

/**
 * Misslyckad klassning ska stanna Oklassad. Formulär och leadplattform får inte
 * låsa typen till Ny lead innan omförsöket.
 *
 * @param array<string, mixed> $labels
 * @return array<string, mixed>
 */
function flow_auto_classify_mark_unclassified(array $labels): array
{
    if (function_exists('flow_inkorg_wix_rule_locked') && flow_inkorg_wix_rule_locked($labels)) {
        return $labels;
    }
    $labels['type'] = 'Oklassad';
    $labels['source'] = 'none';
    $labels['unclassified'] = true;
    $labels['needs_review'] = true;
    $labels['offer'] = '';
    $labels['product'] = '';
    $labels['intent'] = '';
    $reason = trim((string) ($labels['reason'] ?? ''));
    if ($reason === '' || $reason === 'Kalkylatorformulär' || $reason === 'Wix-formulär med känd produkt') {
        $labels['reason'] = 'Behöver granskas';
    }

    return $labels;
}

/** Deadline som tickens klassning satte. Utan den skickas offerten som vanligt. */
function flow_auto_classify_tick_deadline(): ?float
{
    $raw = $GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE'] ?? null;
    if (is_int($raw) || is_float($raw)) {
        return (float) $raw;
    }

    return null;
}

/** I tickens klassning köas offerten. quote_drain skickar den, med samma automatik. */
function flow_auto_classify_tick_quote_deferred(): bool
{
    return !empty($GLOBALS['_FLOW_CLASSIFY_DRAIN']) && flow_auto_classify_tick_deadline() !== null;
}

/**
 * Väntande rad i offertkön. Reason klassning gör att tömningen skickar automatiskt.
 * En rad som redan finns rörs inte och blir inte sending här.
 */
/**
 * Matrisspärren för en tråd: orsaken när quote eller sender saknas för produkt och trådens region, annars tomt.
 * Bolaget ur tråden. Skåne-sol i ett Huvudkontor-ärende slås upp mot Skåne (samma avgörande som påminnelsen).
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_auto_quote_matrix_gap_for(array $thread, array $msg, string $offer): string
{
    if (!function_exists('flow_quote_matrix_gap')) {
        return '';
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    $place = function_exists('flow_inkorg_lead_place_text') ? flow_inkorg_lead_place_text($thread, $msg) : '';
    if (function_exists('flow_inkorg_branch_sol') && flow_inkorg_branch_sol($company, $offer, $place)) {
        $company = 'branch';
    }

    return $company === '' ? '' : flow_quote_matrix_gap($offer, $company);
}

function flow_auto_classify_tick_enqueue_quote(string $tid, string $product): string
{
    if (!function_exists('flow_quote_outbox_enqueue_one')) {
        return '';
    }
    // Tom offertägare eller avsändare i matrisen: ingen rad, inget fel.
    $gapThread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($gapThread)) {
        $gapMsg = is_array($gapThread['first'] ?? null) ? $gapThread['first'] : (is_array($gapThread['messages'][0] ?? null) ? $gapThread['messages'][0] : []);
        $gap = flow_auto_quote_matrix_gap_for($gapThread, $gapMsg, $product);
        if ($gap !== '') {
            flow_quote_matrix_gap_log($tid, $gap);

            return '';
        }
    }
    // Redan hållt ärende ska inte få en ny automatisk rad. En rad som redan ligger lämnas till drain.
    if (flow_auto_quote_manual_stop_why($tid) !== '') {
        return '';
    }
    // Mejl före tidsgränsen köas aldrig automatiskt.
    if (!flow_inbox_auto_gate_exempt() && !flow_inbox_auto_tid_ok($tid)) {
        return '';
    }
    $idem = flow_quote_outbox_enqueue_one($tid, $product);
    if ($idem === '' || !function_exists('flow_quote_outbox_idem_row')) {
        return $idem;
    }
    $row = flow_quote_outbox_idem_row($idem);
    if (!is_array($row)) {
        return $idem;
    }
    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, ['pending', 'retry', 'sent', 'sending', 'waiting', 'skipped'], true)) {
        return '';
    }
    if ($status === 'pending' && trim((string) ($row['reason'] ?? '')) === '' && function_exists('flow_quote_outbox_mark')) {
        flow_quote_outbox_mark($idem, 'pending', (int) ($row['attempts'] ?? 0), (int) ($row['next_attempt_at'] ?? 0), 'klassning');
    }

    return $idem;
}

/**
 * Produktfamilj för ett öppet Huvudkontor-lead som har påminnelse och ingen offertkö.
 * Tom sträng lämnas. Tom offertägare/avsändare i matrisen, antecknad hållning och en rad som redan finns rörs inte.
 * hold_case sätter auto_quote_manual även för en tillfällig orsak (tidsbudget, offertutskick av).
 * admit_missing plockar inte upp det ärendet igen. Det kräver manuell åtgärd.
 *
 * @param array<string, mixed> $thread
 */
function flow_auto_quote_admit_product(array $thread): string
{
    return flow_auto_quote_admit_eligible($thread, true);
}

/**
 * Samma prövning som admit_product. Utan $effects bara läsning (offertvakten): ingen påminnelse skapas,
 * inget hållt ärende plockas upp och ingen hållning släpps.
 *
 * @param array<string, mixed> $thread
 */
function flow_auto_quote_admit_eligible(array $thread, bool $effects = false): string
{
    if (!empty($thread['deleted']) || (string) ($thread['status'] ?? 'open') !== 'open') {
        return '';
    }
    if (count((array) ($thread['messages'] ?? [])) !== 1) {
        return '';
    }
    if (!flow_inbox_auto_gate_exempt() && !flow_inbox_auto_thread_ok($thread)) {
        return '';
    }
    $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    if ($msg === [] && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
        $msg = $thread['messages'][0];
    }
    if ($msg === [] || (int) ($msg['backfilled'] ?? 0) === 1) {
        return '';
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread)) {
        return '';
    }
    if (function_exists('flow_hs_import_no_auto') && flow_hs_import_no_auto($thread)) {
        return '';
    }
    if (function_exists('flow_inkorg_msg_is_test_lead') && flow_inkorg_msg_is_test_lead($msg, $thread)) {
        return '';
    }
    $labels = (array) ($msg['labels'] ?? []);
    if ((string) ($labels['type'] ?? '') !== 'Ny lead' || !empty($labels['needs_review'])) {
        return '';
    }
    if (flow_auto_classify_failed($labels)) {
        return '';
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if ($company !== 'hq') {
        return '';
    }
    if (function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live($company)) {
        return '';
    }
    $offer = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';
    if (!in_array($offer, ['sol', 'batteri', 'laddbox'], true)) {
        $raw = (string) ($labels['offer'] ?? '');
        $offer = function_exists('flow_offer_product_family') ? flow_offer_product_family($raw) : '';
    }
    if (!in_array($offer, ['sol', 'batteri', 'laddbox'], true)) {
        return '';
    }
    $tid = (string) ($thread['id'] ?? '');
    if ($tid === '' || !function_exists('flow_lead_find_reminder')) {
        return '';
    }
    // Avgjord i offertloggen (stoppad, manuell, skickad): köas inte om och tar ingen plats i jobbets gräns.
    // Bara när offertloggen är på (annars ingen läsning av tabellen). Fel ger '' (fail-closed: ingen köning).
    if (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
        try {
            if (flow_offert_logg_avgjord($tid, $offer)) {
                return '';
            }
        } catch (Throwable) {
            return '';
        }
    }
    $leadRan = [];
    $rem = flow_lead_find_reminder($tid, '');
    if ($effects && (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) && flow_auto_form_lead_msg($msg) && function_exists('flow_lead_process')) {
        // Formklassat lead utan påminnelse (intaget hoppade över det): samma väg som intaget.
        // Påminnelsen skapas bara efter skickad offert: vakten släpper igenom om leadsteget gav en påminnelse eller hoppade över den just för att offert saknas. Annan orsak till uteblivet lead stoppar.
        try {
            $leadRan = flow_lead_process($thread, true);
        } catch (Throwable) {
            $leadRan = [];
        }
        $rem = flow_lead_find_reminder($tid, '');
    }
    if ($effects && (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) && (int) ($leadRan['reminder'] ?? 0) < 1 && ($leadRan['reminder_skipped'] ?? '') !== 'ingen offert skickad') { // vakten kräver påminnelse, eller att leadsteget hoppade över den för att ingen offert är skickad
        return '';
    }
    // Samma matrisspärr som övriga auto-vägar. Påminnelsen finns redan (eller skapades ovan), ingen kö och ingen hållning.
    $gap = flow_auto_quote_matrix_gap_for($thread, $msg, $offer);
    if ($gap !== '') {
        flow_quote_matrix_gap_log($tid, $gap);

        return '';
    }
    if (function_exists('flow_inkorg_quote_mark_tier') && function_exists('flow_inkorg_quote_mark_of')
        && flow_inkorg_quote_mark_tier(flow_inkorg_quote_mark_of($thread)) !== 'no') {
        return '';
    }
    if (function_exists('flow_inkorg_lead_backfill_quoted') && flow_inkorg_lead_backfill_quoted($thread)) {
        return '';
    }
    if (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread)) {
        return '';
    }
    if ($effects ? flow_auto_sent_hold_pickup($tid, $thread) : flow_auto_sent_hold_relevant($tid, $thread)) {
        return '';
    }
    if (function_exists('flow_quote_outbox_state') && flow_quote_outbox_state($tid) !== 'absent') {
        return '';
    }
    if (function_exists('flow_auto_skip_reason_of')) {
        $skip = flow_auto_skip_reason_of($thread);
        if (!empty($skip['recorded']) || trim((string) ($skip['reason'] ?? '')) !== '') {
            return '';
        }
    }
    if (flow_auto_quote_manual_stop_why($tid, $thread, $effects) !== '') {
        return '';
    }

    return $offer;
}

/** Köar öppna Huvudkontor-leads som redan har påminnelse och saknar offertkö. Skickar inget. */
function flow_auto_quote_admit_missing(int $limit = 2): int
{
    $limit = max(0, $limit);
    if ($limit < 1 || !function_exists('flow_inkorg_threads')) {
        return 0;
    }
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    if (empty($set['quote_enabled'])) {
        return 0;
    }
    $n = 0;
    $admit = static function (array $thread) use ($limit, &$n): void {
        if ($n >= $limit || $thread === []) {
            return;
        }
        $product = flow_auto_quote_admit_product($thread);
        if ($product === '') {
            return;
        }
        $idem = flow_auto_classify_tick_enqueue_quote((string) ($thread['id'] ?? ''), $product);
        if ($idem !== '') {
            $n++;
        }
    };
    $usedSql = false;
    if (function_exists('flow_inkorg_sql_store_live')) {
        try {
            $store = flow_inkorg_sql_store_live();
            if ($store instanceof FlowPdoInkorgStore) {
                $usedSql = true;
                if (!function_exists('flow_inbox_messages')) {
                    require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
                }
                // Inte hela inkorgen. De 200 nyaste Ny lead efter updated_at (jobbet antas högst $limit).
                // En äldre lead utanför fönstret tas upp när en nyare lämnar typen eller uppdateras.
                $ids = flow_inbox_messages($store->pdo())->nyLeadThreadIds(max(200, $limit * 20));
                foreach ($ids as $tid) {
                    if ($n >= $limit) {
                        break;
                    }
                    $thread = function_exists('flow_inkorg_thread_one') ? flow_inkorg_thread_one((string) $tid) : null;
                    if (is_array($thread)) {
                        $admit($thread);
                    }
                }
            }
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
                flow_log_app_error('inkorg', 'admit_missing ' . $e::class . ($code > 0 ? ' ' . $code : ''), [
                    'level' => 'error',
                    'dedupe_seconds' => 3600,
                    'skip_request' => true,
                ]);
            }

            return 0;
        }
    }
    if (!$usedSql) {
        foreach (flow_inkorg_threads() as $thread) {
            if ($n >= $limit) {
                break;
            }
            if (is_array($thread)) {
                $admit($thread);
            }
        }
    }

    return $n;
}

/** Om en kort offert ändå claimade en rad får den inte bli kvar i sending. */
function flow_auto_classify_tick_release_sending(string $tid): void
{
    if ($tid === '' || !function_exists('flow_quote_outbox_sending_open') || !function_exists('flow_quote_outbox_release_unfinished')) {
        return;
    }
    foreach (flow_quote_outbox_sending_open() as $row) {
        if ((string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        flow_quote_outbox_release_unfinished(
            (string) ($row['idem'] ?? ''),
            $tid,
            (string) ($row['product'] ?? ''),
            'tidsgrans'
        );
    }
}

function flow_auto_classify_timeout(array $labels): bool
{
    $mark = $labels['classify_timeout'] ?? null;
    if ($mark !== 1 && $mark !== '1' && $mark !== true) {
        return false;
    }
    $since = flow_auto_classify_timeout_since(false);
    if ($since <= 0) {
        return false;
    }
    $at = flow_auto_classify_time_of($labels['classify_timeout_at'] ?? '');

    return $at >= $since;
}

function flow_auto_classify_exhausted(array $labels): bool
{
    return flow_auto_classify_failed($labels)
        && (int) ($labels['classify_attempts'] ?? 0) >= flow_auto_classify_attempt_max();
}

/** Redan ett lead. Styr offert och påminnelse, inte om mejlet får klassas. */
function flow_auto_classify_worth(array $msg, array $thread = []): bool
{
    unset($thread);
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');
    if ($type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || (string) ($labels['lead'] ?? '') === 'kopt') {
        return true;
    }
    // Platshållaren Service/Support med misslyckad klassning ska tillbaka i kön. Vanlig Oklassad med ett riktigt försök ska inte det.
    if (in_array($type, ['Service', 'Support'], true) && flow_auto_classify_failed($labels)) {
        return true;
    }
    if (function_exists('flow_lead_partner_signal') && flow_lead_partner_signal($msg)) {
        return true;
    }
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    return function_exists('flow_lead_platform') && flow_lead_platform($from) !== '';
}

/** Intagets platshållare: fel finns, men xAI har inte anropats på riktigt. */
function flow_auto_classify_placeholder(array $labels): bool
{
    if (!flow_auto_classify_failed($labels)) {
        return false;
    }

    return (int) ($labels['classify_real_attempts'] ?? 0) < 1;
}

/** Sparad import med typ Information. Den ska inte klassas om. */
function flow_auto_classify_imported_information(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new')
        ? flow_inkorg_type_new((string) ($labels['type'] ?? ''))
        : trim((string) ($labels['type'] ?? ''));
    if ($type !== 'Information') {
        return false;
    }
    if ((string) ($labels['source'] ?? '') === 'import') {
        return true;
    }
    $src = (string) ($msg['source'] ?? '');

    return $src === 'import' || $src === 'helpscout_import';
}

/**
 * Klassningskön. Platshållarfel, xAI-timeout och noll riktiga försök går in även när
 * mejlet inte redan är ett lead. Worth gäller bara offert och påminnelse.
 */
function flow_auto_classify_queueable(array $msg, array $thread = []): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if (!flow_auto_classify_failed($labels) || flow_auto_classify_imported_information($msg)) {
        return false;
    }
    if (flow_auto_classify_placeholder($labels) || flow_auto_classify_timeout($labels)) {
        return true;
    }

    return flow_auto_classify_worth($msg, $thread);
}

/**
 * Klassningskön bor bara i SQL (tabellen classify_pending, ett dokument med items). Filen
 * data/inkorg/classify-pending.json läses högst en gång när raden saknas och skrivs aldrig.
 * Utan SQL är kön tom och tillägg ger false.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_auto_classify_pending_read(): array
{
    if (!function_exists('flow_remain_doc_seed')) {
        return [];
    }
    $d = flow_remain_doc_seed('classify_pending');

    return is_array($d) && is_array($d['items'] ?? null) ? $d['items'] : [];
}

function flow_auto_classify_pending_remember(string $msgId, string $threadId, string $why, int $attempts = 1, bool $dueNow = false): bool
{
    $msgId = trim($msgId);
    if ($msgId === '' || !function_exists('flow_remain_doc_update')) {
        return false;
    }
    $clock = flow_auto_classify_clock();
    $nextAt = $dueNow ? $clock : $clock + flow_auto_classify_backoff_seconds(max(1, $attempts));

    return flow_remain_doc_update('classify_pending', static function (array $d) use ($msgId, $threadId, $why, $attempts, $dueNow, $nextAt): ?array {
        $items = is_array($d['items'] ?? null) ? $d['items'] : [];
        if ($dueNow && is_array($items[$msgId] ?? null)) {
            return null;
        }
        // Ett omförsök läggs sist, så ett ärende vars anrop tog timeout inte står först för alltid.
        unset($items[$msgId]);
        $items[$msgId] = [
            'thread' => $threadId,
            'why' => mb_substr($why, 0, 200),
            'at' => date('c'),
            'attempts' => max(1, $attempts),
            'next_at' => $nextAt,
        ];
        if (count($items) > 200) {
            $items = array_slice($items, -200, null, true);
        }
        $d['items'] = $items;

        return $d;
    });
}

function flow_auto_classify_pending_forget(string $msgId): bool
{
    $msgId = trim($msgId);
    if ($msgId === '' || !function_exists('flow_remain_doc_update')) {
        return false;
    }

    return flow_remain_doc_update('classify_pending', static function (array $d) use ($msgId): ?array {
        $items = is_array($d['items'] ?? null) ? $d['items'] : [];
        if (!array_key_exists($msgId, $items)) {
            return null;
        }
        unset($items[$msgId]);
        $d['items'] = $items;

        return $d;
    });
}

/**
 * Första körningen efter deploy skriver FLOW_CLASSIFY_RETRY_SINCE om nyckeln saknas.
 * Ett fel i samma sekund räknas med. Äldre fel gör det inte.
 */
function flow_auto_classify_retry_since(bool $persist = true): int
{
    if (!$persist && isset($GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']['retry'])) {
        return (int) $GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']['retry'];
    }
    $key = 'FLOW_CLASSIFY_RETRY_SINCE';
    $fallback = $persist ? flow_auto_classify_clock() : 0;
    if (!function_exists('flow_inkorg_locked')) {
        return $fallback;
    }
    try {
        $got = flow_inkorg_locked('settings.json', static function (?array $d) use ($key, $fallback, $persist): array {
            $d = is_array($d) ? $d : [];
            $raw = $d[$key] ?? '';
            $ts = is_numeric($raw) ? (int) $raw : (strtotime((string) $raw) ?: 0);
            if ($ts > 0) {
                return [$ts, null];
            }
            if (!$persist) {
                return [0, null];
            }
            $d[$key] = $fallback;

            return [$fallback, $d];
        });
    } catch (Throwable) {
        return $fallback;
    }

    return is_numeric($got) && (int) $got > 0 ? (int) $got : $fallback;
}

/**
 * Timeout-omförsök räknas bara från FLOW_CLASSIFY_TIMEOUT_SINCE.
 * Samma läsning som retry-gränsen. false skriver inte nyckeln.
 */
function flow_auto_classify_timeout_since(bool $persist = true): int
{
    if (!$persist && isset($GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']['timeout'])) {
        return (int) $GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']['timeout'];
    }
    $key = 'FLOW_CLASSIFY_TIMEOUT_SINCE';
    $fallback = $persist ? flow_auto_classify_clock() : 0;
    if (!function_exists('flow_inkorg_locked')) {
        return $fallback;
    }
    try {
        $got = flow_inkorg_locked('settings.json', static function (?array $d) use ($key, $fallback, $persist): array {
            $d = is_array($d) ? $d : [];
            $raw = $d[$key] ?? '';
            $ts = is_numeric($raw) ? (int) $raw : (strtotime((string) $raw) ?: 0);
            if ($ts > 0) {
                return [$ts, null];
            }
            if (!$persist) {
                return [0, null];
            }
            $d[$key] = $fallback;

            return [$fallback, $d];
        });
    } catch (Throwable) {
        return $fallback;
    }

    return is_numeric($got) && (int) $got > 0 ? (int) $got : $fallback;
}

function flow_auto_classify_retry_day(): string
{
    return date('Y-m-d', flow_auto_classify_clock());
}

function flow_auto_classify_time_of(mixed $raw): int
{
    if (is_int($raw) || (is_string($raw) && is_numeric(trim($raw)))) {
        $n = (int) $raw;

        return $n > 0 ? $n : 0;
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return 0;
    }
    $ts = strtotime($text);

    return $ts === false || $ts <= 0 ? 0 : $ts;
}

function flow_auto_classify_error_time(array $labels): int
{
    return flow_auto_classify_time_of($labels['classify_error_at'] ?? '');
}

function flow_auto_classify_message_time(array $msg): int
{
    foreach (['received_at', 'date', 'created_at'] as $key) {
        $ts = flow_auto_classify_time_of($msg[$key] ?? '');
        if ($ts > 0) {
            return $ts;
        }
    }

    return 0;
}

/**
 * Första felet vid eller efter FLOW_CLASSIFY_RETRY_SINCE, och mejlet yngre än 48 timmar.
 * Saknas datum räknas tråden som gammal. Taket 3 före den tiden väcks inte.
 * Kön som redan finns får tömmas även när det nya taket 8 är nått. Där krävs inte att
 * felet ligger efter gränsen förrän försöken nått det gamla taket 3.
 * Ett markerat xAI-timeout efter FLOW_CLASSIFY_TIMEOUT_SINCE använder 14-dygnsfönstret,
 * samma som ett ärende utan riktigt svar. Ett äldre timeout gör det inte.
 */
function flow_auto_classify_retry_in_window(array $msg, bool $alreadyQueued = false): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if (!flow_auto_classify_failed($labels)) {
        return false;
    }
    $since = flow_auto_classify_retry_since(false);
    $errAt = flow_auto_classify_error_time($labels);
    $msgAt = flow_auto_classify_message_time($msg);
    $attempts = (int) ($labels['classify_attempts'] ?? 0);
    if ($errAt <= 0 || $msgAt <= 0) {
        return false;
    }
    if ($since > 0 && $attempts >= 3 && $errAt < $since && !flow_auto_classify_timeout($labels)) {
        return false;
    }
    $real = (int) ($labels['classify_real_attempts'] ?? 0);
    if (flow_auto_classify_timeout($labels) || $real < 1) {
        if (!$alreadyQueued && $since > 0 && $errAt < $since) {
            return false;
        }

        // Ingen omkörning av gamla trådar i bakgrunden: samma 48 timmar som övriga omförsök.
        return $msgAt > flow_auto_classify_clock() - 48 * 3600;
    }
    if (!$alreadyQueued && $since > 0 && $errAt < $since) {
        return false;
    }
    if ($msgAt <= flow_auto_classify_clock() - 48 * 3600) {
        return false;
    }

    return true;
}

function flow_auto_classify_retry_eligible(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if (flow_auto_classify_exhausted($labels) || flow_auto_classify_hand_sorted($msg)) {
        return false;
    }

    return flow_auto_classify_retry_in_window($msg);
}

/** @return array{day: string, count: int} */
function flow_auto_classify_retry_quotes_state(): array
{
    $day = flow_auto_classify_retry_day();
    $blocked = ['day' => $day, 'count' => 10];
    if (!function_exists('flow_inkorg_locked')) {
        return $blocked;
    }
    try {
        $got = flow_inkorg_locked('settings.json', static function (?array $d) use ($day): array {
            $d = is_array($d) ? $d : [];
            $box = is_array($d['classify_retry_quotes'] ?? null) ? $d['classify_retry_quotes'] : [];
            $count = (string) ($box['day'] ?? '') === $day ? (int) ($box['count'] ?? 0) : 0;

            return [['day' => $day, 'count' => max(0, $count)], null];
        });
    } catch (Throwable) {
        return $blocked;
    }

    return is_array($got) ? $got : $blocked;
}

function flow_auto_classify_retry_quote_room(): int
{
    $tick = (int) ($GLOBALS['_FLOW_CLASSIFY_RETRY_TICK_QUOTES'] ?? 0);
    $day = (int) (flow_auto_classify_retry_quotes_state()['count'] ?? 10);

    return max(0, min(2 - $tick, 10 - $day));
}

function flow_auto_classify_retry_quote_record(): void
{
    $GLOBALS['_FLOW_CLASSIFY_RETRY_TICK_QUOTES'] = (int) ($GLOBALS['_FLOW_CLASSIFY_RETRY_TICK_QUOTES'] ?? 0) + 1;
    if (!function_exists('flow_inkorg_locked')) {
        return;
    }
    $day = flow_auto_classify_retry_day();
    try {
        flow_inkorg_locked('settings.json', static function (?array $d) use ($day): array {
            $d = is_array($d) ? $d : [];
            $box = is_array($d['classify_retry_quotes'] ?? null) ? $d['classify_retry_quotes'] : [];
            $count = (string) ($box['day'] ?? '') === $day ? (int) ($box['count'] ?? 0) : 0;
            $d['classify_retry_quotes'] = ['day' => $day, 'count' => $count + 1];

            return [true, $d];
        });
    } catch (Throwable) {
    }
}

/**
 * Trådar som redan fått classify_error och glömts ur kön läggs tillbaka så nästa drain kan klassa.
 * Platshållarfel, xAI-timeout och noll riktiga xAI-försök köas även när mejlet inte redan är ett lead.
 * Ett riktigt misslyckat försök köas bara när worth säger lead. Importerad Information lämnas.
 * Bara fel efter FLOW_CLASSIFY_RETRY_SINCE, yngre än 48 timmar (14 dygn utan riktigt försök,
 * eller vid ett markerat timeout efter FLOW_CLASSIFY_TIMEOUT_SINCE),
 * som inte redan nått taket 3 före den tiden. Ett sådant timeout räknas inte mot taket 8.
 * Ett äldre timeout med åtta försök lämnas.
 * Skriver inte om schemat och skickar inget.
 */
function flow_auto_classify_requeue_failed(int $limit = 20): int
{
    $limit = max(1, min(50, $limit));
    flow_auto_classify_retry_since();
    flow_auto_classify_timeout_since();
    $scan = 400;
    $ids = [];
    $usedSql = false;
    if (function_exists('flow_inkorg_sql_store_live')) {
        try {
            $store = flow_inkorg_sql_store_live();
            if ($store instanceof FlowPdoInkorgStore) {
                $usedSql = true;
                if (!function_exists('flow_inbox_messages')) {
                    require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
                }
                $ids = flow_inbox_messages($store->pdo())->idsLikeClassifyError($scan);
            }
        } catch (Throwable) {
            return 0;
        }
    }
    if (!$usedSql && function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $message) {
            if (!is_array($message)) {
                continue;
            }
            $labels = (array) ($message['labels'] ?? []);
            if (trim((string) ($labels['classify_error'] ?? '')) === '') {
                continue;
            }
            $ids[] = (string) ($message['id'] ?? '');
            if (count($ids) >= $scan) {
                break;
            }
        }
    }
    $queued = flow_auto_classify_pending_read();
    $n = 0;
    foreach ($ids as $id) {
        if ($n >= $limit) {
            break;
        }
        $msgId = trim((string) $id);
        if ($msgId === '' || isset($queued[$msgId])) {
            continue;
        }
        $msg = function_exists('flow_inkorg_get') ? flow_inkorg_get($msgId) : null;
        if (!is_array($msg)) {
            continue;
        }
        $labels = (array) ($msg['labels'] ?? []);
        if (flow_auto_classify_timeout_capped($labels)) {
            continue;
        }
        $paused = (int) ($labels['classify_timeout_count'] ?? 0) >= flow_auto_classify_timeout_give_up();
        $templateRetry = function_exists('flow_lead_classify_timeout_retry') && flow_lead_classify_timeout_retry($msg);
        if (!$templateRetry && !flow_auto_classify_retry_eligible($msg)) {
            continue;
        }
        $thread = flow_auto_message_thread($msg);
        if (!$templateRetry && !flow_auto_classify_queueable($msg, $thread)) {
            continue;
        }
        if ($paused && function_exists('flow_inkorg_update')) {
            flow_inkorg_update($msgId, static function (array $stored): array {
                $stored['labels']['classify_timeout_count'] = 0;

                return $stored;
            });
        }
        flow_auto_classify_pending_remember(
            $msgId,
            (string) ($msg['thread_id'] ?? $thread['id'] ?? ''),
            (string) ($labels['classify_error'] ?? ''),
            max(1, (int) ($labels['classify_attempts'] ?? 1)),
            true
        );
        $queued[$msgId] = true;
        $n++;
    }

    return $n;
}

/** Personal har redan valt typ eller produkt. Omförsöket får inte skriva över det. */
function flow_auto_classify_hand_sorted(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if ((string) ($labels['source'] ?? '') === 'manual') {
        return true;
    }
    if (trim((string) ($labels['panel_choice'] ?? '')) !== '') {
        return true;
    }
    if (!empty($labels['offer_manual'])) {
        return true;
    }
    $tid = trim((string) ($msg['thread_id'] ?? ''));
    if ($tid === '') {
        return false;
    }
    // Statushooken har läst trådarnas val i en batch.
    $memo = $GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']['hand'] ?? null;
    if (is_array($memo) && array_key_exists($tid, $memo)) {
        return (bool) $memo[$tid];
    }
    if (function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        if (is_array($meta)) {
            if (trim((string) ($meta['panel_choice'] ?? '')) !== '') {
                return true;
            }
            if (!empty($meta['offer_manual'])) {
                return true;
            }
        }
    }
    if (function_exists('flow_inkorg_thread_override_get')) {
        $row = flow_inkorg_thread_override_get($tid);
        if (is_array($row) && (int) ($row['manual'] ?? 0) === 1) {
            return true;
        }
    }

    return false;
}

/** Offert som redan lämnat ärendet. Omförsöket får klassa, men inte skicka igen. */
function flow_auto_classify_quote_landed(string $threadId): bool
{
    $threadId = trim($threadId);
    if ($threadId === '') {
        return false;
    }
    if (function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($threadId);
        if (is_array($meta)) {
            $mark = is_array($meta['quote_sent'] ?? null) ? $meta['quote_sent'] : [];
            $marked = trim((string) ($mark['date'] ?? '')) !== '' || trim((string) ($mark['source'] ?? '')) !== '';
            if ($marked && empty($mark['cached'])) {
                return true;
            }
            foreach ((array) ($meta['drafts'] ?? []) as $draft) {
                if (is_array($draft) && preg_match('/Offert \([^)\n]+\) skickad(?!es)/u', (string) ($draft['body'] ?? '')) === 1) {
                    return true;
                }
            }
        }
    }
    if (!function_exists('flow_auto_thread_by_id') || !function_exists('flow_inkorg_quote_sent_in_thread')) {
        return false;
    }
    $thread = flow_auto_thread_by_id($threadId);

    return is_array($thread) && flow_inkorg_quote_sent_in_thread($thread);
}

/** Tick prövar klassningen igen. Skickar inget själv när offerten redan gått, och rör inte en manuell klassning. Högst $limit åt gången. Rader som väntar på backoff räknas inte. Utskicken från omförsöket, offert och frågan om okänd produkt, är högst 2 per tick och 10 per dygn. */
function flow_auto_classify_pending_drain(int $limit = 20): int
{
    $n = 0;
    $grokCalls = 0;
    $clock = flow_auto_classify_clock();
    $reviewed = 0;
    $scanned = 0;
    foreach (flow_auto_classify_pending_read() as $id => $row) {
        if ($n >= $limit) {
            break;
        }
        $nextAt = is_array($row) ? (int) ($row['next_at'] ?? 0) : 0;
        if ($nextAt > $clock) {
            continue;
        }
        $classifyDeadline = $GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE'] ?? null;
        // Bara jobbet: knapp tid kvar. Golvet ligger först i loopen, före alla läsningar och före väntar-continue, så en kö av offertrums-väntare inte läses med lite tid kvar. Raden lämnas orörd i kön (ingen forget), dräneringen slutar.
        if (!empty($GLOBALS['_FLOW_CLASSIFY_JOB'])
            && (is_float($classifyDeadline) || is_int($classifyDeadline))
            && function_exists('flow_tick_classify_left')
            && flow_tick_classify_left((float) $classifyDeadline) < FLOW_KLASSNING_DRAIN_MIN_LEFT_SEC) {
            if (function_exists('flow_timing_count')) {
                flow_timing_count('klass_lowtime');
            }
            if (function_exists('flow_inkorg_classify_fellogg')) {
                flow_inkorg_classify_fellogg('classify_skipped');
            }
            break;
        }
        // Radbudget (jobbet och ticken, samma tak): raderna som hoppas över räknas inte i $n men kostar läsningar. Resten ligger kvar till nästa körning.
        // Rader som bara väntar på offertrum räknas inte mot budgeten (de ger inget arbete) men mot det absoluta taket.
        if (++$reviewed > FLOW_KLASSNING_DRAIN_MAX_ROWS || ++$scanned > FLOW_KLASSNING_DRAIN_SCAN_CAP) {
            if (function_exists('flow_timing_count')) {
                flow_timing_count('klass_rowcap');
            }
            break;
        }
        $msgId = (string) $id;
        $msg = function_exists('flow_inkorg_get') ? flow_inkorg_get($msgId) : null;
        if (!is_array($msg)) {
            flow_auto_classify_pending_forget($msgId);
            continue;
        }
        $templateRetry = function_exists('flow_lead_classify_timeout_retry') && flow_lead_classify_timeout_retry($msg);
        if (flow_auto_classify_timeout_capped((array) ($msg['labels'] ?? []))
            || flow_auto_classify_imported_information($msg) || flow_auto_classify_hand_sorted($msg)
            || (!$templateRetry && !flow_auto_classify_retry_in_window($msg, true))) {
            flow_auto_classify_pending_forget($msgId);
            continue;
        }
        if (!function_exists('flow_inkorg_classify') || !function_exists('flow_inkorg_update')) {
            continue;
        }
        // Redan klassat eller redan två försök: inget nytt xAI-anrop, raden lämnar kön.
        if (flow_inkorg_already_classified($msg) || flow_auto_classify_exhausted((array) ($msg['labels'] ?? []))) {
            flow_auto_classify_pending_forget($msgId);
            continue;
        }
        $threadId = (string) ($msg['thread_id'] ?? '');
        $quoted = flow_auto_classify_quote_landed($threadId);
        if (!$quoted && flow_auto_classify_retry_quote_room() < 1) {
            --$reviewed; // väntar bara på offertrum: räknas inte mot radbudgeten
            continue;
        }
        // $classifyDeadline sätts överst i loopen (tidsgolvet).
        if ((is_float($classifyDeadline) || is_int($classifyDeadline))
            && function_exists('flow_tick_classify_xai_ok')
            && !flow_tick_classify_xai_ok((float) $classifyDeadline)) {
            if (function_exists('flow_inkorg_classify_fellogg')) {
                flow_inkorg_classify_fellogg('classify_skipped');
            }
            break;
        }
        if ((is_float($classifyDeadline) || is_int($classifyDeadline))
            && function_exists('flow_tick_classify_calls_allowed')
            && $grokCalls >= flow_tick_classify_calls_allowed((float) $classifyDeadline)) {
            break;
        }
        $n++;
        $labels = flow_inkorg_classify($msg);
        $grokCalls++;
        $kept = false;
        flow_inkorg_update($msgId, static function (array $stored) use ($labels, &$kept): array {
            if (flow_auto_classify_hand_sorted($stored)) {
                $kept = true;

                return $stored;
            }
            $stored['labels'] = $labels;

            return $stored;
        });
        if ($kept) {
            flow_auto_classify_pending_forget($msgId);
            continue;
        }
        if (!empty($labels['needs_human']) && function_exists('flow_inkorg_needs_human_note')) {
            flow_inkorg_needs_human_note((string) ($msg['thread_id'] ?? $threadId), $labels);
        }
        $quoted = $quoted || flow_auto_classify_quote_landed($threadId);
        if (!$quoted && function_exists('flow_auto_on_message')) {
            $sent = flow_auto_on_message($msgId);
            $sentCount = is_array($sent) ? (int) ($sent['sent'] ?? 0) : 0;
            $sentAction = is_array($sent) ? (string) ($sent['action'] ?? '') : '';
            if ($sentCount > 0 || $sentAction === 'quoted' || $sentAction === 'queued') {
                flow_auto_classify_retry_quote_record();
            }
        } elseif ($quoted) {
            $held = flow_inkorg_get($msgId);
            $heldLabels = is_array($held) ? (array) ($held['labels'] ?? []) : [];
            if (flow_auto_classify_failed($heldLabels) && !flow_auto_classify_exhausted($heldLabels)) {
                flow_auto_classify_stop(flow_auto_message_thread(is_array($held) ? $held : $msg), is_array($held) ? $held : $msg);
            }
        }
        $fresh = flow_inkorg_get($msgId);
        $freshLabels = is_array($fresh) ? (array) ($fresh['labels'] ?? []) : [];
        if (flow_auto_classify_timeout_capped($freshLabels)) {
            flow_auto_classify_pending_forget($msgId);
        } elseif (!flow_auto_classify_failed($freshLabels) || flow_auto_classify_exhausted($freshLabels)) {
            flow_auto_classify_pending_forget($msgId);
        } elseif ((int) ($freshLabels['classify_timeout_count'] ?? 0) >= 1) {
            flow_auto_classify_pending_remember(
                $msgId,
                (string) ($msg['thread_id'] ?? ''),
                (string) ($freshLabels['classify_error'] ?? ''),
                max(1, (int) ($freshLabels['classify_attempts'] ?? 1)),
                false
            );
        }
    }

    return $n;
}

function flow_auto_message_thread(array $msg): array
{
    $tid = (string) ($msg['thread_id'] ?? $msg['id'] ?? '');
    $thread = $tid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread)) {
        return $thread;
    }

    return [
        'id' => $tid,
        'messages' => [$msg],
        'first' => $msg,
        'tags' => [],
        'status' => 'open',
        'drafts' => [],
    ];
}

function flow_auto_first_contact(array $thread): bool
{
    return count((array) ($thread['messages'] ?? [])) <= 1;
}

/** Inkommande lead som skulle ha kunnat få en automatisk offert. */
function flow_auto_incoming_lead(array $msg, array $thread): bool
{
    if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)) {
        return false;
    }
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return false;
    }
    if (function_exists('flow_test_lead_fields')) {
        $hold = flow_test_lead_fields($msg, $thread);
        if (!empty($hold['test'])) {
            return false;
        }
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');
    if (in_array($type, ['Support', 'Service', 'Information', 'Skräp', 'Order', 'Reklamation', 'Fel'], true) && !flow_auto_classify_failed($labels)) {
        return false;
    }
    if ($type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || (string) ($labels['lead'] ?? '') === 'kopt') {
        return true;
    }

    return flow_auto_classify_worth($msg, $thread);
}

/** quote drain och quote budget är tidsbudget, inte ett Skickat-fel. */
function flow_auto_quote_pause_token(string $why): string
{
    $why = trim($why);
    if ($why === '') {
        return '';
    }
    $flat = function_exists('mb_strtolower') ? mb_strtolower($why) : strtolower($why);
    if ($flat === 'drain' || $flat === 'quote drain' || str_contains($flat, 'quote drain')) {
        return 'drain';
    }
    if ($flat === 'budget' || $flat === 'quote budget' || str_contains($flat, 'quote budget')) {
        return 'budget';
    }

    return '';
}

/** @param array<string, mixed> $sent */
function flow_auto_quote_send_pause(array $sent): string
{
    $status = (string) ($sent['status'] ?? '');
    if ($status === 'drain' || $status === 'budget') {
        return $status;
    }
    foreach (['error', 'curl_error', 'why'] as $key) {
        $token = flow_auto_quote_pause_token((string) ($sent[$key] ?? ''));
        if ($token !== '') {
            return $token;
        }
    }

    return '';
}

function flow_auto_quote_pause_inflight(string $tid): bool
{
    $open = $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] ?? [];
    if ($tid === '' || !is_array($open)) {
        return false;
    }
    foreach ($open as $meta) {
        if (is_array($meta) && (string) ($meta['thread_id'] ?? '') === $tid) {
            return true;
        }
    }

    return false;
}

/** @return array{0:string,1:string} */
function flow_auto_quote_pause_slot(string $tid, string $offer): array
{
    $product = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : '';
    if ($product === '') {
        $product = trim($offer);
    }
    $idem = '';
    $open = $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] ?? [];
    if (is_array($open)) {
        foreach ($open as $openIdem => $meta) {
            if (!is_array($meta) || (string) ($meta['thread_id'] ?? '') !== $tid) {
                continue;
            }
            $idem = trim((string) $openIdem);
            $metaProduct = trim((string) ($meta['product'] ?? ''));
            if ($metaProduct !== '') {
                $product = $metaProduct;
            }
            break;
        }
    }
    if ($idem === '' && $tid !== '' && $product !== '' && function_exists('flow_quote_outbox_idem')) {
        $idem = flow_quote_outbox_idem($tid, $product);
    }

    return [$idem, $product];
}

/**
 * Tidsbudget under Skickat-läsning eller utskick. Köad, inget försök.
 * Efter sex pauser eller 30 minuter blir det en vanlig hållning.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $lead
 * @param callable(string, string=): array<string, mixed> $hold
 * @return array<string, mixed>
 */
function flow_auto_quote_pause_result(array $thread, array $msg, array $lead, bool $dry, callable $hold, string $pause): array
{
    $pause = $pause === 'budget' ? 'budget' : 'drain';
    $why = $pause === 'budget' ? 'quote budget' : 'quote drain';
    $deferred = [
        'action' => 'defer',
        'why' => $why,
        'sent' => 0,
        'ok' => false,
        'deferred' => 1,
        'status' => $pause,
    ];
    if ($dry) {
        return $deferred;
    }
    $tid = (string) ($thread['id'] ?? '');
    $offer = (string) (($msg['labels']['offer'] ?? '') ?: ($lead['offer'] ?? ''));
    [$idem, $product] = flow_auto_quote_pause_slot($tid, $offer);
    $inflight = flow_auto_quote_pause_inflight($tid);
    $giveUp = $idem !== '' && function_exists('flow_quote_outbox_defer_should_hold') && flow_quote_outbox_defer_should_hold($idem);
    if ($giveUp) {
        if (!$inflight && function_exists('flow_quote_outbox_defer_giveup')) {
            flow_quote_outbox_defer_giveup($idem, $tid, $product);
        }
        $out = $hold('tidsbudgeten tog slut');
        if (!is_array($out)) {
            $out = ['action' => 'hold', 'why' => 'tidsbudgeten tog slut', 'sent' => 0];
        }
        $out['budget_hold'] = 1;

        return $out;
    }
    if (!$inflight && $tid !== '' && $product !== '') {
        if (function_exists('flow_quote_outbox_enqueue_one')) {
            $queued = flow_quote_outbox_enqueue_one($tid, $product);
            if ($idem === '' && $queued !== '') {
                $idem = $queued;
            }
        }
        if ($idem !== '' && function_exists('flow_quote_outbox_defer_apply')) {
            $applied = flow_quote_outbox_defer_apply($idem, $tid, $product, $pause);
            if ($applied === 'hold') {
                $out = $hold('tidsbudgeten tog slut');
                if (!is_array($out)) {
                    $out = ['action' => 'hold', 'why' => 'tidsbudgeten tog slut', 'sent' => 0];
                }
                $out['budget_hold'] = 1;

                return $out;
            }
        }
    }

    return $deferred;
}

/** Synlig rad när automatiken lämnar offerten. Orsaken följer med. */
function flow_auto_quote_manual_phrase(string $why): string
{
    $why = trim($why);
    if ($why === 'kunden har frågor') {
        return 'Ligger kvar eftersom kunden har frågor som behöver svar.';
    }
    $line = 'Offert ej skickad automatiskt – kräver manuell åtgärd';
    if ($why !== '') {
        $line .= ': ' . $why;
    }

    return $line;
}

/** Sparar markeringen på ärendet. Listan och Grok-raden läser den. Skriver inget mejl. */
function flow_auto_quote_manual_remember(string $tid, string $why): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $why = trim($why);
    if ($why === '') {
        $why = 'okänd orsak';
    }
    $line = flow_auto_quote_manual_phrase($why);
    try {
        flow_inkorg_thread_write($tid, static function (array $t) use ($why, $line): array {
            $t['auto_quote_manual'] = flow_auto_sent_hold_with_source([
                'why' => $why,
                'line' => $line,
                'at' => date('c'),
            ], $why);
            $t['updated_at'] = date('c');

            return $t;
        });
    } catch (Throwable) {
    }
}

/** Tar bort markeringen när offerten ändå gått ut. */
function flow_auto_quote_manual_clear(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_meta') || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $meta = flow_inkorg_thread_meta($tid);
    if (!is_array($meta) || !isset($meta['auto_quote_manual'])) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t): array {
            if (!isset($t['auto_quote_manual'])) {
                return $t;
            }
            unset($t['auto_quote_manual']);
            $t['updated_at'] = date('c');

            return $t;
        });
    } catch (Throwable) {
    }
}

/**
 * Lead utan automatisk offert. Anteckning och påminnelse. Inget utskick.
 *
 * @param array<string, mixed> $lead
 * @return array<string, mixed>
 */
function flow_auto_quote_miss(array $thread, array $msg, string $why, array $lead = [], bool $dry = false): array
{
    $why = trim($why);
    if ($why === '') {
        $why = 'okänd orsak';
    }
    $missLabels = (array) ($msg['labels'] ?? []);
    $missType = (string) ($missLabels['type'] ?? '');
    $missLead = $missType === 'Ny lead'
        || (string) ($missLabels['intent'] ?? '') === 'kop'
        || (string) ($missLabels['lead'] ?? '') === 'kopt';
    // Testadresser (example.test) gör incoming_lead falsk. De tysta stoppen ska
    // ändå antecknas. Ett Ny-lead utan köpintresse antecknas och lämnar en
    // påminnelse. «klassen är Service» är ett manuellt stopp och lämnar ingen
    // påminnelse: samma telefon skulle annars räknas som en annan kunds offert.
    // Support utan automatik är inget lead och lämnar varken anteckning eller påminnelse.
    $salesWhy = function_exists('flow_inkorg_sales_block_reason') ? flow_inkorg_sales_block_reason($msg) : '';
    $salesNote = $salesWhy !== '' && $why === $salesWhy && !str_starts_with($salesWhy, 'klassen är ');
    $quietStop = in_array($why, ['omklassning', 'sammanslagning eller import', 'importerat ärende'], true)
        || ($why === 'ingen automatik' && $missLead);
    if ($dry || (!flow_auto_incoming_lead($msg, $thread) && !$quietStop && !$salesNote)) {
        return ['action' => 'skip', 'why' => $why, 'sent' => 0];
    }
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '' && function_exists('flow_inkorg_thread_write')) {
        try {
            flow_inkorg_thread_write($tid, static function (array $t) use ($why): array {
                $t['auto_skip'] = ['why' => $why, 'at' => date('c')];
                $t['auto_quote_manual'] = [
                    'why' => $why,
                    'line' => flow_auto_quote_manual_phrase($why),
                    'at' => date('c'),
                ];
                $t['updated_at'] = date('c');

                return $t;
            });
        } catch (Throwable) {
        }
    } elseif ($tid !== '') {
        flow_auto_quote_manual_remember($tid, $why);
    }
    $sentence = 'Offert skickades inte automatiskt: ' . $why . '. Ärendet lämnas till er.';
    if ($tid !== '') {
        flow_auto_note($tid, $sentence);
    }
    $holdMsg = $msg;
    if ($why === 'ingen automatik' && function_exists('flow_inkorg_no_auto_reminder_message')) {
        $holdMsg = flow_inkorg_no_auto_reminder_message($thread, $msg);
    }
    flow_auto_hold_reminder($thread, $holdMsg, $lead, $sentence, true);

    return ['action' => 'skip', 'why' => $why, 'sent' => 0, 'noted' => 1, 'lead' => $lead];
}

/**
 * Öppet i inkorgen, utan ägare. Ingen påminnelse och ingen stängning.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_auto_classify_keep_open(array $thread, array $msg): array
{
    $labels = (array) ($msg['labels'] ?? []);
    if (flow_auto_classify_failed($labels) && !flow_auto_classify_hand_sorted(['labels' => $labels])) {
        $labels = flow_auto_classify_mark_unclassified($labels);
    }
    $msg['labels'] = $labels;
    $mid = (string) ($msg['id'] ?? '');
    if ($mid !== '' && function_exists('flow_inkorg_update')) {
        flow_inkorg_update($mid, static function (array $stored) use ($labels): array {
            if (flow_auto_classify_hand_sorted($stored)) {
                return $stored;
            }
            $stored['labels'] = $labels;

            return $stored;
        });
    }
    $tid = (string) ($thread['id'] ?? $msg['thread_id'] ?? '');
    if ($tid !== '' && function_exists('flow_inkorg_thread_write')) {
        try {
            flow_inkorg_thread_write($tid, static function (array $t): array {
                $quote = is_array($t['quote_sent'] ?? null) ? $t['quote_sent'] : [];
                if (trim((string) ($quote['date'] ?? '')) !== '') {
                    return $t;
                }
                $t['status'] = 'open';
                $t['assignee'] = '';
                unset($t['deleted_at'], $t['deleted_by'], $t['hook_closed']);
                $t['updated_at'] = date('c');

                return $t;
            });
        } catch (Throwable) {
        }
    }

    return $msg;
}

/** @return array<string, mixed>|null */
function flow_auto_classify_stop(array $thread, array $msg): ?array
{
    $labels = (array) ($msg['labels'] ?? []);
    if (!flow_auto_classify_queueable($msg, $thread)) {
        return null;
    }
    $msg = flow_auto_classify_keep_open($thread, $msg);
    $labels = (array) ($msg['labels'] ?? []);
    $mid = (string) ($msg['id'] ?? '');
    if (!flow_auto_classify_exhausted($labels)) {
        $dueNow = !empty($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
        unset($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
        flow_auto_classify_pending_remember($mid, (string) ($thread['id'] ?? ''), (string) ($labels['classify_error'] ?? ''), max(1, (int) ($labels['classify_attempts'] ?? 1)), $dueNow);

        return ['action' => 'retry', 'why' => 'klassningen misslyckades', 'sent' => 0, 'open' => 1];
    }
    unset($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
    flow_auto_classify_pending_forget($mid);

    return ['action' => 'retry', 'why' => 'klassningen misslyckades', 'sent' => 0, 'open' => 1];
}

/**
 * Sparad anteckning eller auto_skip, annars härlett läge. Skriver inget.
 *
 * @return array{reason: string, recorded: bool}
 */
function flow_auto_skip_reason_of(array $thread): array
{
    $recorded = '';
    $bags = [$thread];
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        if (is_array($meta)) {
            $bags[] = $meta;
        }
    }
    foreach ($bags as $bag) {
        if ($recorded === '' && is_array($bag['auto_skip'] ?? null)) {
            $recorded = trim((string) ($bag['auto_skip']['why'] ?? ''));
        }
        foreach ((array) ($bag['drafts'] ?? []) as $draft) {
            if (!is_array($draft)) {
                continue;
            }
            $body = (string) ($draft['body'] ?? '');
            if (preg_match('/Offert skickades inte automatiskt:\s*(.+?)\.\s*Ärendet lämnas till er/u', $body, $m) === 1) {
                $recorded = trim((string) $m[1]);
            }
        }
    }
    if ($recorded !== '') {
        return ['reason' => $recorded, 'recorded' => true];
    }
    $msg = [];
    foreach ((array) ($thread['messages'] ?? []) as $one) {
        if (is_array($one)) {
            $msg = $one;
            break;
        }
    }
    if ($msg === [] && is_array($thread['first'] ?? null)) {
        $msg = $thread['first'];
    }
    $why = '';
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        $why = 'omklassning';
    } elseif (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        $why = 'sammanslagning eller import';
    } elseif (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
        $why = 'importerat ärende';
    } elseif (function_exists('flow_hs_import_no_auto') && (flow_hs_import_no_auto($msg) || flow_hs_import_no_auto($thread))) {
        $why = 'ingen automatik';
    } elseif (flow_auto_classify_failed((array) ($msg['labels'] ?? []))) {
        $why = 'klassningen misslyckades (' . trim((string) ($msg['labels']['classify_error'] ?? '')) . ')';
    } elseif ($msg !== [] && function_exists('flow_inkorg_sales_block_reason')) {
        $why = flow_inkorg_sales_block_reason($msg);
    }

    return ['reason' => $why, 'recorded' => false];
}

/** inbox.auto_skip_reason. Bara läsning. */
function flow_inbox_auto_skip_reason(array $in): array
{
    $tid = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    $base = ['sent' => 0, 'would_send' => false, 'read_only' => true, 'dry' => 1];
    if ($tid === '') {
        return $base + ['ok' => false, 'error' => 'thread krävs', 'reason' => '', 'recorded' => 0];
    }
    $thread = function_exists('flow_inkorg_thread_resolve') ? flow_inkorg_thread_resolve($tid) : null;
    if (!is_array($thread) && function_exists('flow_auto_thread_by_id')) {
        $thread = flow_auto_thread_by_id($tid);
    }
    if (!is_array($thread)) {
        return $base + ['ok' => false, 'error' => 'not_found', 'thread' => $tid, 'reason' => '', 'recorded' => 0];
    }
    $found = flow_auto_skip_reason_of($thread);

    return $base + [
        'ok' => true,
        'thread' => (string) ($thread['id'] ?? $tid),
        'reason' => $found['reason'],
        'recorded' => $found['recorded'] ? 1 : 0,
    ];
}

/**
 * inbox.classify_retry. dry=1 (standard) läser läget. dry=0 köar om utan att anropa xAI och utan utskick.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_classify_retry(array $in): array
{
    $dry = !array_key_exists('dry', $in) || (string) $in['dry'] !== '0';
    $raw = $in['ids'] ?? $in['threads'] ?? $in['thread'] ?? $in['id'] ?? [];
    if (is_string($raw)) {
        $raw = preg_split('/[\s,]+/', $raw) ?: [];
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    $queued = function_exists('flow_auto_classify_pending_read') ? flow_auto_classify_pending_read() : [];
    $items = [];
    foreach ($raw as $one) {
        $tid = trim((string) $one);
        if ($tid === '') {
            continue;
        }
        $thread = function_exists('flow_inkorg_thread_resolve') ? flow_inkorg_thread_resolve($tid) : null;
        if (!is_array($thread) && function_exists('flow_auto_thread_by_id')) {
            $thread = flow_auto_thread_by_id($tid);
        }
        if (!is_array($thread)) {
            $items[] = [
                'thread' => $tid,
                'ok' => false,
                'error' => 'not_found',
                'next' => 'idle',
                'queued' => 0,
                'sent' => 0,
                'would_send' => false,
            ];
            continue;
        }
        $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
        $labels = (array) ($msg['labels'] ?? []);
        $msgId = (string) ($msg['id'] ?? '');
        $failed = function_exists('flow_auto_classify_failed') && flow_auto_classify_failed($labels);
        $exhausted = function_exists('flow_auto_classify_exhausted') && flow_auto_classify_exhausted($labels);
        $capped = flow_auto_classify_timeout_capped($labels);
        $timeoutNow = function_exists('flow_auto_classify_timeout') && flow_auto_classify_timeout($labels);
        $err = function_exists('mb_strtolower')
            ? mb_strtolower((string) ($labels['classify_error'] ?? ''))
            : strtolower((string) ($labels['classify_error'] ?? ''));
        // Timeout före FLOW_CLASSIFY_TIMEOUT_SINCE räknas som på main (uttömt) men köas inte
        // och får ingen påminnelse. Ärendet lämnas öppet.
        $historicTimeout = $failed && $exhausted && !$timeoutNow && str_contains($err, 'timeout');
        $isQueued = $msgId !== '' && isset($queued[$msgId]);
        $next = 'idle';
        if ($historicTimeout || $capped) {
            $next = 'open';
        } elseif ($failed && !$exhausted) {
            $next = 'retry';
        } elseif ($failed && $exhausted) {
            $next = 'reminder';
        }
        if (!$dry && $failed && !$exhausted && !$capped && !$historicTimeout && $msgId !== '' && !$isQueued && function_exists('flow_auto_classify_pending_remember')) {
            flow_auto_classify_pending_remember(
                $msgId,
                (string) ($thread['id'] ?? $tid),
                (string) ($labels['classify_error'] ?? ''),
                max(1, (int) ($labels['classify_attempts'] ?? 1)),
                true
            );
            $isQueued = true;
        }
        $items[] = [
            'ok' => true,
            'thread' => (string) ($thread['id'] ?? $tid),
            'type' => (string) ($labels['type'] ?? ''),
            'source' => (string) ($labels['source'] ?? ''),
            'offer' => (string) ($labels['offer'] ?? ''),
            'product' => (string) ($labels['product'] ?? ''),
            'priority' => (int) ($labels['priority'] ?? 0),
            'classify_error' => (string) ($labels['classify_error'] ?? ''),
            'classify_attempts' => (int) ($labels['classify_attempts'] ?? 0),
            'queued' => $isQueued ? 1 : 0,
            'next' => $next,
            'sent' => 0,
            'would_send' => false,
        ];
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'read_only' => $dry,
        'sent' => 0,
        'would_send' => false,
        'items' => $items,
    ];
}
