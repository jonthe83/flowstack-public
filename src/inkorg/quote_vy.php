<?php

declare(strict_types=1);

/**
 * Utskickens status i listan och trådvyn.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Typ, produkt och kö ovanpå mappfiltret. Tomma fält släpper igenom. */
function flow_inkorg_match_type_offer_queue(array $t, array $f): bool
{
    if (!empty($f['type'])) {
        $typeNow = trim((string) (($t['labels']['type'] ?? '') !== '' ? $t['labels']['type'] : ($t['list_type'] ?? '')));
        if ($typeNow !== (string) $f['type']) {
            return false;
        }
    }
    if (function_exists('flow_inkorg_offer_ok') && !flow_inkorg_offer_ok($t, (string) ($f['offer'] ?? ''))) {
        return false;
    }
    if (function_exists('flow_inkorg_queue_ok') && !flow_inkorg_queue_ok($t, (string) ($f['queue'] ?? ''))) {
        return false;
    }

    return true;
}

/**
 * Produktnycklar i en quote_sent-markör. Tom lista betyder att produkten saknas.
 *
 * @param array<string, mixed> $mark
 * @return array<string, true>
 */
function flow_quote_mark_product_set(array $mark): array
{
    $products = [];
    $add = static function (string $raw) use (&$products): void {
        $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($raw) : '';
        $key = $family !== ''
            ? $family
            : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($raw) : trim($raw));
        if ($key !== '') {
            $products[$key] = true;
        }
    };
    foreach ((array) ($mark['products'] ?? []) as $p) {
        $add((string) $p);
    }
    $oneRaw = (string) ($mark['product'] ?? '');
    $one = function_exists('flow_offer_product_family') ? flow_offer_product_family($oneRaw) : '';
    if ($one === '') {
        $one = function_exists('flow_auto_quote_offer_key')
            ? flow_auto_quote_offer_key($oneRaw)
            : trim($oneRaw);
    }
    if ($one !== '') {
        $products[$one] = true;
    }

    return $products;
}

/**
 * Markören gäller $want. En cachad diagnos räknas inte.
 * Saknas produkt gäller $classified. Saknas även den räknas markören,
 * så en okänd produkt inte släpper ett andra utskick.
 *
 * @param array<string, mixed> $mark
 */
function flow_quote_mark_matches_offer(array $mark, string $want, string $classified = ''): bool
{
    if ($mark === [] || !empty($mark['cached'])) {
        return false;
    }
    $has = trim((string) ($mark['source'] ?? '')) !== ''
        || trim((string) ($mark['date'] ?? '')) !== ''
        || trim((string) ($mark['at'] ?? '')) !== '';
    if (!$has) {
        return false;
    }
    $wantFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($want) : '';
    $classFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($classified) : '';
    $want = $wantFamily !== '' ? $wantFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($want) : trim($want));
    $classified = $classFamily !== '' ? $classFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($classified) : trim($classified));
    if ($want === '') {
        return true;
    }
    $products = flow_quote_mark_product_set($mark);
    if ($products === []) {
        return $classified === '' || $classified === $want;
    }

    return isset($products[$want]);
}

/** «skickades» och «skickades inte» är inte ett utskick. Tom produkt gäller $classified. */
function flow_quote_note_matches_offer(string $note, string $want, string $classified = ''): bool
{
    $wantFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($want) : '';
    $classFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($classified) : '';
    $want = $wantFamily !== '' ? $wantFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($want) : trim($want));
    $classified = $classFamily !== '' ? $classFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($classified) : trim($classified));
    if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)|(?<!\p{L})Offert skickad(?!es)/u', $note, $m) !== 1) {
        return false;
    }
    $named = '';
    if (isset($m[1]) && trim((string) $m[1]) !== '') {
        $named = function_exists('flow_offer_product_family') ? flow_offer_product_family((string) $m[1]) : '';
        if ($named === '' && function_exists('flow_auto_quote_offer_key')) {
            $named = flow_auto_quote_offer_key((string) $m[1]);
        }
    }
    if ($named === '') {
        $named = $classified;
    }
    if ($want === '' || $named === '') {
        return true;
    }

    return $named === $want;
}

/**
 * Offert i själva ärendet: anteckningen «Offert (Produkt) skickad» med produkt,
 * utgående mejl med kind offert, en verifierad quote_sent, en skickad mail_queue-rad
 * för trådens id, eller sent-logg med kind offert.
 * «[Bilaga:» utan kind offert räknas inte. Ett cachat eller produktlöst märke räknas inte.
 * Ett vanligt svar och ett produktord i ett inkommande mejl räknas inte.
 * «skickades» och «skickades inte» räknas inte. $offer tomt räknar varje produkt.
 */
function flow_inkorg_quote_sent_in_thread(array $t, string $offer = ''): bool
{
    $wantFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : '';
    $want = $wantFamily !== '' ? $wantFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer));
    $classified = $want !== '' && function_exists('flow_auto_thread_classified_offer')
        ? flow_auto_thread_classified_offer($t)
        : '';
    foreach ((array) ($t['drafts'] ?? []) as $d) {
        if (!is_array($d) || ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        $named = flow_inkorg_quote_note_product((string) ($d['body'] ?? ''));
        if ($named === '') {
            continue;
        }
        if ($want === '' || $named === $want) {
            return true;
        }
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        if (!str_starts_with($src, 'outbound')) {
            continue;
        }
        if ((string) ($m['kind'] ?? '') !== 'offert') {
            continue;
        }
        if ($want === '') {
            return true;
        }
        $got = function_exists('flow_auto_quote_message_offer') ? flow_auto_quote_message_offer($m) : '';
        if ($got === '') {
            $got = $classified;
        }
        if ($got === '' || $got === $want) {
            return true;
        }
    }
    $mark = flow_inkorg_quote_mark_of($t);
    if (flow_inkorg_quote_mark_tier($mark) === 'yes') {
        if ($want === '') {
            return true;
        }
        if (flow_quote_mark_matches_offer($mark, $want, $classified)) {
            return true;
        }
    }
    $tid = trim((string) ($t['id'] ?? ''));
    $queued = flow_inkorg_quote_queue_product($tid);
    if ($queued !== '' && ($want === '' || $queued === $want)) {
        return true;
    }

    return flow_inkorg_quote_sent_log_matches($tid, $want, $classified);
}
function flow_inkorg_quote_was_sent(array $t): bool
{
    return flow_inkorg_quote_sent_in_thread($t) || flow_inkorg_quote_sent_elsewhere($t);
}

/**
 * Listan frågar mail_queue, inbox_sent och quote_outbox en gång för sidan.
 * Trådvyn lämnas som den är.
 *
 * @param list<array<string, mixed>> $threads
 */
function flow_inkorg_list_quote_prefetch(array $threads): void
{
    $ids = [];
    foreach ($threads as $t) {
        if (!is_array($t)) {
            continue;
        }
        $id = trim((string) ($t['id'] ?? ''));
        if ($id !== '') {
            $ids[$id] = true;
        }
    }
    $idList = array_keys($ids);
    $mailSent = [];
    $mailPending = [];
    $sentLog = [];
    $outbox = [];
    $outboxSent = [];
    foreach ($idList as $id) {
        $mailSent[$id] = null;
        $mailPending[$id] = null;
        $sentLog[$id] = null;
        $outbox[$id] = null;
        $outboxSent[$id] = null;
    }
    if ($idList !== []) {
        try {
            if (function_exists('flow_mail_queue_pdo')) {
                $pdo = flow_mail_queue_pdo();
                if ($pdo instanceof PDO) {
                    require_once dirname(__DIR__) . '/mail_queue/MailQueueRepository.php';
                    $bestSent = [];
                    $bestPending = [];
                    foreach (flow_mail_queue_repo($pdo)->offerRowsForThreads($idList) as $row) {
                        $tid = (string) ($row['thread_id'] ?? '');
                        if ($tid === '' || !isset($ids[$tid])) {
                            continue;
                        }
                        $rowId = (int) ($row['id'] ?? 0);
                        $status = (string) ($row['status'] ?? '');
                        if ($status === 'sent' && ($bestSent[$tid] ?? -1) < $rowId) {
                            $bestSent[$tid] = $rowId;
                            $mailSent[$tid] = [
                                'sent_at' => (string) ($row['sent_at'] ?? ''),
                                'sender' => (string) ($row['sender'] ?? ''),
                                'subject' => (string) ($row['subject'] ?? ''),
                                'product' => (string) ($row['product'] ?? ''),
                            ];
                        }
                        if (in_array($status, ['waiting', 'pending', 'sending'], true) && ($bestPending[$tid] ?? -1) < $rowId) {
                            $bestPending[$tid] = $rowId;
                            $mailPending[$tid] = [
                                'created_at' => (string) ($row['created_at'] ?? ''),
                                'sender' => (string) ($row['sender'] ?? ''),
                                'subject' => (string) ($row['subject'] ?? ''),
                                'product' => (string) ($row['product'] ?? ''),
                                'status' => $status,
                            ];
                        }
                    }
                }
            }
        } catch (Throwable) {
        }
        try {
            $store = function_exists('flow_store') ? flow_store() : null;
            if ($store instanceof FlowPdoStore) {
                require_once dirname(__DIR__) . '/inbox_sent/InboxSentRepository.php';
                $best = [];
                foreach (flow_inbox_sent_repo($store->pdo())->offerRowsForThreads($idList) as $row) {
                    $tid = (string) ($row['thread_id'] ?? '');
                    $rowId = (int) ($row['id'] ?? 0);
                    if ($tid === '' || !isset($ids[$tid]) || ($best[$tid] ?? -1) >= $rowId) {
                        continue;
                    }
                    $best[$tid] = $rowId;
                    $sentLog[$tid] = [
                        'created_at' => (string) ($row['created_at'] ?? ''),
                        'from_addr' => (string) ($row['from_addr'] ?? ''),
                    ];
                }
            }
        } catch (Throwable) {
        }
        try {
            if (function_exists('flow_quote_outbox_pdo') && function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql') {
                $pdo = flow_quote_outbox_pdo();
                if ($pdo instanceof PDO) {
                    require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
                    $rankOf = static function (string $status): int {
                        return match ($status) {
                            'waiting', 'sending' => 0,
                            'pending' => 1,
                            'retry' => 2,
                            'sent' => 3,
                            'skipped' => 4,
                            default => 5,
                        };
                    };
                    $bestRank = [];
                    $bestQueued = [];
                    $bestUpdated = [];
                    foreach (flow_quote_repo($pdo)->selectRowsForThreads($idList) as $row) {
                        $tid = (string) ($row['thread_id'] ?? '');
                        if ($tid === '' || !isset($ids[$tid])) {
                            continue;
                        }
                        $rank = $rankOf((string) ($row['status'] ?? ''));
                        $queued = (int) ($row['queued_at'] ?? 0);
                        $prevRank = $bestRank[$tid] ?? 99;
                        $prevQueued = $bestQueued[$tid] ?? -1;
                        if ($rank < $prevRank || ($rank === $prevRank && $queued >= $prevQueued)) {
                            $bestRank[$tid] = $rank;
                            $bestQueued[$tid] = $queued;
                            $outbox[$tid] = function_exists('flow_quote_outbox_row_from')
                                ? flow_quote_outbox_row_from($row)
                                : $row;
                        }
                        if ((string) ($row['status'] ?? '') === 'sent') {
                            $updated = (string) ($row['updated_at'] ?? '');
                            if (!isset($bestUpdated[$tid]) || strcmp($updated, $bestUpdated[$tid]) >= 0) {
                                $bestUpdated[$tid] = $updated;
                                $outboxSent[$tid] = [
                                    'product' => (string) ($row['product'] ?? ''),
                                    'updated_at' => $updated,
                                ];
                            }
                        }
                    }
                }
            }
        } catch (Throwable) {
        }
    }
    $GLOBALS['_FLOW_LIST_QUOTE_PREFETCH'] = [
        'ids' => $ids,
        'mail_sent' => $mailSent,
        'mail_pending' => $mailPending,
        'sent_log' => $sentLog,
        'outbox' => $outbox,
        'outbox_sent' => $outboxSent,
    ];
}

/** @return array{hit:bool,row:array<string,mixed>|null} */
function flow_inkorg_list_quote_cached(string $tid, string $key): array
{
    $pre = $GLOBALS['_FLOW_LIST_QUOTE_PREFETCH'] ?? null;
    if (!is_array($pre) || !isset($pre['ids'][$tid]) || !isset($pre[$key]) || !is_array($pre[$key])) {
        return ['hit' => false, 'row' => null];
    }
    $row = $pre[$key][$tid] ?? null;

    return ['hit' => true, 'row' => is_array($row) ? $row : null];
}

/**
 * En rad under ärenderubriken: om offerten är skickad, och i så fall när, produkt, mall och avsändare.
 * Bara det öppna ärendet. En indexerad rad i mail_queue (utan job, där bilagan kan ligga).
 * inbox_sent och quote_outbox läses bara när kön inte redan räcker. Graph anropas inte.
 *
 * @return array{state:string,line:string,subject:string,text:string}
 */
function flow_inkorg_case_quote_view(array $t): array
{
    $blank = ['state' => 'hide', 'line' => '', 'subject' => '', 'text' => ''];
    $tid = trim((string) ($t['id'] ?? ''));
    $queue = $tid !== '' ? flow_inkorg_case_quote_queue_row($tid) : null;
    if (!is_array($queue)) {
        $queue = [];
    }
    $pendingMail = $tid !== '' ? flow_inkorg_case_quote_mail_pending_row($tid) : null;
    if (!is_array($pendingMail)) {
        $pendingMail = [];
    }
    $local = flow_inkorg_case_quote_local($t, trim((string) ($queue['subject'] ?? ($pendingMail['subject'] ?? ''))));
    $sent = $queue !== [] || !empty($local['sent']);
    $log = [];
    if (!$sent || ($queue === [] && (string) $local['from'] === '')) {
        $row = $tid !== '' ? flow_inkorg_case_quote_sent_row($tid) : null;
        if (is_array($row)) {
            $log = $row;
            $sent = true;
        }
    }
    $outbox = [];
    $outboxLive = [];
    if ($tid !== '') {
        $live = flow_inkorg_case_quote_outbox_live($tid);
        if (is_array($live)) {
            $outboxLive = $live;
            $liveStatus = (string) ($live['status'] ?? '');
            if (in_array($liveStatus, ['sent', 'reminder_created', 'done'], true)) {
                $outbox = $live;
                $sent = true;
            }
        }
        if (!$sent) {
            $row = flow_inkorg_case_quote_outbox_row($tid);
            if (is_array($row)) {
                $outbox = $row;
                $sent = true;
            }
        }
    }
    $offer = flow_inkorg_case_quote_offer_pick([
        (string) ($queue['product'] ?? ''),
        (string) ($pendingMail['product'] ?? ''),
        (string) $local['offer'],
        (string) ($outbox['product'] ?? ''),
        (string) ($outboxLive['product'] ?? ''),
        flow_inkorg_case_quote_offer_of($t),
    ]);
    if (!$sent) {
        $manual = flow_inkorg_quote_manual_text($t);
        if ($manual !== '') {
            return ['state' => 'manual', 'line' => $manual, 'subject' => '', 'text' => ''];
        }
    }
    if (!$sent && $offer === '') {
        return $blank;
    }
    if ($sent) {
        $when = flow_inkorg_case_quote_when((string) ($queue['sent_at'] ?? ''));
        if ($when === '') {
            $when = flow_inkorg_case_quote_when((string) $local['when']);
        }
        if ($when === '') {
            $when = flow_inkorg_case_quote_when((string) ($log['created_at'] ?? ''));
        }
        if ($when === '') {
            $when = flow_inkorg_case_quote_when((string) ($outbox['updated_at'] ?? ''));
        }
        $from = flow_inkorg_case_quote_email((string) ($queue['sender'] ?? ''));
        if ($from === '') {
            $from = flow_inkorg_case_quote_email((string) $local['from']);
        }
        if ($from === '') {
            $from = flow_inkorg_case_quote_email((string) ($log['from_addr'] ?? ''));
        }
        $line = 'Offert skickad' . ($when !== '' ? ' ' . $when : '');
        if ($from !== '') {
            $line .= ' av ' . $from;
        }
        $subject = trim((string) $local['subject']);
        if ($subject === '') {
            $subject = trim((string) ($queue['subject'] ?? ''));
        }

        return [
            'state' => 'sent',
            'line' => $line,
            'subject' => $subject,
            'text' => (string) $local['text'],
        ];
    }
    $liveStatus = (string) ($outboxLive['status'] ?? '');
    $loggPa = function_exists('flow_offert_logg_pa') && flow_offert_logg_pa();
    $loggRad = $loggPa && function_exists('flow_offert_logg_senaste_for_arende') ? flow_offert_logg_senaste_for_arende($tid) : null;
    $loggAktiv = is_array($loggRad) && in_array((string) ($loggRad['lage'] ?? ''), ['koad', 'skickar'], true);
    $gammalOppen = in_array($liveStatus, ['pending', 'retry', 'sending', 'waiting'], true);
    if ($loggPa && !$loggAktiv && $pendingMail === [] && $gammalOppen && function_exists('flow_quote_outbox_manual_now')
        && function_exists('flow_quote_outbox_idem') && flow_quote_outbox_manual_now(flow_quote_outbox_idem($tid, (string) ($outboxLive['product'] ?? ''))) === 1) {
        // Knappens rad i gamla kön: offertloggen är kön nu och tömmer inte den. Bara visning, inget flyttas eller skrivs.
        return ['state' => 'failed', 'line' => 'Låg kvar i gamla kön – skicka igen med Skicka offert', 'subject' => '', 'text' => ''];
    }
    if ($pendingMail !== [] || $gammalOppen || $loggAktiv) {
        return [
            'state' => 'queued',
            'line' => 'I kö – skickas inom 5 minuter',
            'subject' => '',
            'text' => '',
        ];
    }
    if ($liveStatus === 'skipped' || $liveStatus === 'held') {
        $why = trim((string) ($outboxLive['reason'] ?? ''));
        if ($liveStatus === 'skipped'
            && function_exists('flow_quote_outbox_manual_hold_reason')
            && flow_quote_outbox_manual_hold_reason($why)) {
            $line = flow_inkorg_quote_manual_text($t);
            if ($line === '') {
                $line = 'Offert ej skickad automatiskt – kräver manuell åtgärd';
            }

            return ['state' => 'manual', 'line' => $line, 'subject' => '', 'text' => ''];
        }
        if ($liveStatus === 'skipped' && $why === 'offert_logg') {
            // Raden låg kvar i gamla offertkön när offertloggen tog över. Inget mejl gick: en människa skickar om.
            $line = 'Låg kvar i gamla offertkön och skickades inte – skicka igen med Skicka offert';
            $logg = function_exists('flow_offert_logg_senaste_for_arende') ? flow_offert_logg_senaste_for_arende($tid) : null;
            if (is_array($logg) && (string) ($logg['orsak'] ?? '') !== 'gammal_ko') {
                $text = flow_offert_logg_klartext((string) $logg['lage'], (string) $logg['orsak']);
                $line .= $text !== '' ? ' (offertloggen: ' . $text . ')' : '';
            }

            return ['state' => 'failed', 'line' => $line, 'subject' => '', 'text' => ''];
        }
        if ($why === '') {
            $why = $liveStatus === 'held' ? 'hållen' : 'okänd orsak';
        }

        return [
            'state' => 'failed',
            'line' => 'Utskick misslyckades – ' . $why,
            'subject' => '',
            'text' => '',
        ];
    }

    return ['state' => 'none', 'line' => 'Ingen offert skickad', 'subject' => '', 'text' => ''];
}

/**
 * Klartext i den samlade rutan. Tid och orsak följer med, inte köloggens långa rad.
 *
 * @param array{state?:string,line?:string} $view
 */
function flow_inkorg_case_quote_status_text(array $view): string
{
    $state = (string) ($view['state'] ?? '');
    $line = trim((string) ($view['line'] ?? ''));
    if ($state === 'none') {
        return 'Ingen offert skickad';
    }
    if ($state === 'queued') {
        return 'I kö – skickas inom några minuter';
    }
    if ($state === 'sent') {
        if (preg_match('/^Offert skickad\s+(.+?)(?:\s+av\s+\S+)?$/u', $line, $m) === 1 && trim($m[1]) !== '') {
            return 'Offert skickad ' . trim($m[1]);
        }

        return 'Offert skickad';
    }
    if ($state === 'manual') {
        return 'Kräver manuell åtgärd';
    }
    if ($state === 'failed') {
        $why = trim((string) preg_replace('/^Utskick misslyckades\s*[–-]\s*/u', '', $line));

        return $why === '' ? 'Utskick misslyckades' : 'Utskick misslyckades – ' . $why;
    }

    return '';
}

/** send, retry, mail eller tom sträng. Knappen i den samlade rutan. */
function flow_inkorg_case_quote_action(string $state): string
{
    return match ($state) {
        'none' => 'send',
        'failed', 'manual' => 'retry',
        'sent' => 'mail',
        default => '',
    };
}

/** Kort etikett för listan (Ny lead). */
function flow_inkorg_list_quote_status_label(array $t): string
{
    $type = '';
    if (function_exists('flow_inkorg_thread_type')) {
        $type = (string) flow_inkorg_thread_type($t);
    } else {
        $type = (string) ($t['labels']['type'] ?? $t['type'] ?? '');
    }
    if ($type !== 'Ny lead') {
        return '';
    }
    $view = flow_inkorg_case_quote_view($t);
    $state = (string) ($view['state'] ?? 'hide');
    if ($state === 'hide' || $state === 'manual') {
        return '';
    }

    return trim((string) ($view['line'] ?? ''));
}

/** @param list<string> $raws */
function flow_inkorg_case_quote_offer_pick(array $raws): string
{
    foreach ($raws as $raw) {
        $key = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($raw) : '';
        if ($key !== '') {
            return $key;
        }
    }

    return '';
}

function flow_inkorg_case_quote_offer_of(array $t): string
{
    $raws = [];
    if (function_exists('flow_inkorg_stored_offer')) {
        $raws[] = flow_inkorg_stored_offer($t);
    }
    foreach ((array) ($t['tags'] ?? []) as $tag) {
        $raws[] = (string) $tag;
    }
    foreach (['first', 'last'] as $slot) {
        $msg = is_array($t[$slot] ?? null) ? $t[$slot] : [];
        $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
        $raws[] = (string) ($labels['offer'] ?? '');
        $raws[] = (string) ($labels['product'] ?? '');
    }

    return flow_inkorg_case_quote_offer_pick($raws);
}

function flow_inkorg_case_quote_when(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    try {
        $tz = new DateTimeZone('Europe/Stockholm');
        // Kön och sent-loggen skriver klockslag utan zon, i svensk tid.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $raw) === 1) {
            $dt = new DateTimeImmutable(str_replace('T', ' ', $raw), $tz);
        } else {
            $ts = strtotime($raw);
            if ($ts === false || $ts <= 0) {
                return '';
            }
            $dt = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
        }
        $now = new DateTimeImmutable('now', $tz);
    } catch (Throwable) {
        return '';
    }
    $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'][(int) $dt->format('n') - 1];
    $out = (int) $dt->format('j') . ' ' . $mon;
    if ($dt->format('Y') !== $now->format('Y')) {
        $out .= ' ' . $dt->format('Y');
    }

    return $out . ' ' . $dt->format('H:i');
}

function flow_inkorg_case_quote_email(string $raw): string
{
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $raw, $m) !== 1) {
        return '';
    }
    $email = strtolower($m[0]);

    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function flow_inkorg_case_quote_plain(string $body): string
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $body = (string) preg_replace('/\n*\[Bilaga:[^\]]*\]\s*/u', "\n", $body);
    $body = trim((string) preg_replace("/\n{3,}/", "\n\n", $body));
    if (mb_strlen($body) > 12000) {
        $body = rtrim(mb_substr($body, 0, 12000)) . '…';
    }

    return $body;
}

/**
 * Anteckning, quote_sent och utgående offertmejl som redan ligger på ärendet.
 * Brödtexten är den sparade texten, utan bilagefilen.
 *
 * @return array{sent:bool,offer:string,when:string,from:string,subject:string,text:string}
 */
function flow_inkorg_case_quote_local(array $t, string $queueSubject = ''): array
{
    $out = ['sent' => false, 'offer' => '', 'when' => '', 'from' => '', 'subject' => '', 'text' => ''];
    foreach ((array) ($t['drafts'] ?? []) as $d) {
        if (!is_array($d) || (string) ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        $body = (string) ($d['body'] ?? '');
        if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)/u', $body, $m) !== 1) {
            continue;
        }
        $out['sent'] = true;
        if ($out['offer'] === '') {
            $out['offer'] = trim((string) $m[1]);
        }
        if ($out['when'] === '') {
            $out['when'] = (string) ($d['created_at'] ?? '');
        }
        if ($out['from'] === '') {
            $out['from'] = flow_inkorg_case_quote_email($body);
        }
    }
    $mark = is_array($t['quote_sent'] ?? null) ? $t['quote_sent'] : [];
    if (empty($mark['cached']) && (trim((string) ($mark['source'] ?? '')) !== '' || trim((string) ($mark['date'] ?? '')) !== '')) {
        $out['sent'] = true;
        if ($out['offer'] === '') {
            $out['offer'] = trim((string) ($mark['product'] ?? ''));
        }
        if ($out['when'] === '') {
            $out['when'] = trim((string) ($mark['date'] ?? '')) !== '' ? (string) $mark['date'] : (string) ($mark['at'] ?? '');
        }
    }
    $bestAt = '';
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        $from = (string) ($m['from'] ?? '');
        $own = str_starts_with($src, 'outbound') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from));
        if (!$own) {
            continue;
        }
        $body = (string) ($m['body'] ?? $m['body_text'] ?? '');
        $subject = trim((string) ($m['subject'] ?? ''));
        $marked = str_contains($body, '[Bilaga:');
        $sameSubject = $queueSubject !== '' && strcasecmp($subject, $queueSubject) === 0;
        if (!$marked && !$sameSubject) {
            continue;
        }
        $out['sent'] = true;
        $at = (string) ($m['received_at'] ?? '');
        if ($bestAt !== '' && strcmp($at, $bestAt) < 0) {
            continue;
        }
        $bestAt = $at;
        $plain = flow_inkorg_case_quote_plain($body);
        if ($plain !== '') {
            $out['text'] = $plain;
        }
        if ($subject !== '') {
            $out['subject'] = $subject;
        }
        if ($out['from'] === '') {
            $out['from'] = $from;
        }
        if ($out['when'] === '') {
            $out['when'] = $at;
        }
        if ($out['offer'] === '' && function_exists('flow_auto_quote_message_offer')) {
            $out['offer'] = flow_auto_quote_message_offer($m);
        }
    }

    return $out;
}

/** Senaste skickade offerten i kön. Bilagekolumnen läses inte. @return array<string,mixed>|null */
function flow_inkorg_case_quote_queue_row(string $tid): ?array
{
    $cached = flow_inkorg_list_quote_cached($tid, 'mail_sent');
    if ($cached['hit']) {
        return $cached['row'];
    }
    if ($tid === '' || !function_exists('flow_mail_queue_pdo')) {
        return null;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $row = flow_mail_queue_latest_offer($pdo, $tid, 'sent');
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/** Väntande/pågående offert i mejlkö. */
function flow_inkorg_case_quote_mail_pending_row(string $tid): ?array
{
    $cached = flow_inkorg_list_quote_cached($tid, 'mail_pending');
    if ($cached['hit']) {
        return $cached['row'];
    }
    if ($tid === '' || !function_exists('flow_mail_queue_pdo')) {
        return null;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $row = flow_mail_queue_latest_offer($pdo, $tid, 'pending');
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/** Senaste offertkön-rad oavsett status. */
function flow_inkorg_case_quote_outbox_live(string $tid): ?array
{
    $cached = flow_inkorg_list_quote_cached($tid, 'outbox');
    if ($cached['hit']) {
        $row = $cached['row'];
        if (is_array($row) && (string) ($row['status'] ?? '') !== '') {
            return $row;
        }

        return null;
    }
    if ($tid === '') {
        return null;
    }
    if (function_exists('flow_quote_outbox_lookup')) {
        $row = flow_quote_outbox_lookup($tid, '');
        if (is_array($row) && (string) ($row['status'] ?? '') !== '') {
            return $row;
        }
    }

    return null;
}

/** @return array<string,mixed>|null */
function flow_inkorg_case_quote_sent_row(string $tid): ?array
{
    $cached = flow_inkorg_list_quote_cached($tid, 'sent_log');
    if ($cached['hit']) {
        return $cached['row'];
    }
    if ($tid === '') {
        return null;
    }
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable) {
        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    require_once dirname(__DIR__) . '/inbox_sent/InboxSentRepository.php';
    try {
        $row = flow_inbox_sent_latest_offer($store->pdo(), $tid);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/** @return array<string,mixed>|null */
function flow_inkorg_case_quote_outbox_row(string $tid): ?array
{
    $cached = flow_inkorg_list_quote_cached($tid, 'outbox_sent');
    if ($cached['hit']) {
        return $cached['row'];
    }
    if ($tid === '' || !function_exists('flow_data_pdo')) {
        return null;
    }
    try {
        $pdo = flow_data_pdo();
    } catch (Throwable) {
        return null;
    }
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        if (!function_exists('flow_quote_repo')) {
            require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
        }
        $row = flow_quote_repo($pdo)->selectLatestSent($tid);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? $row : null;
}

/** quote_sent som send_quote eller diagnosen skrivit. Källa, datum och produkt. Ingen adress. */
function flow_inkorg_quote_sent_public(array $mark): array
{
    $source = trim((string) ($mark['source'] ?? ''));
    $date = trim((string) ($mark['date'] ?? ''));
    if ($source === '' && $date === '') {
        return [];
    }
    $out = [
        'source' => $source,
        'date' => $date,
        'at' => (string) ($mark['at'] ?? ''),
    ];
    $product = trim((string) ($mark['product'] ?? ''));
    if ($product !== '') {
        $out['product'] = $product;
    }
    if (!empty($mark['cached'])) {
        $out['cached'] = true;
    }
    $products = [];
    foreach ((array) ($mark['products'] ?? []) as $p) {
        $p = trim((string) $p);
        if ($p !== '') {
            $products[] = $p;
        }
    }
    if ($products !== []) {
        $out['products'] = $products;
    }
    return $out;
}

/** Visningsnamn. Produktnyckeln laddbox sägs Elbilsladdare. */
function flow_inkorg_product_ui(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $key = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($raw) : '';
    if ($key === 'laddbox') {
        return 'Elbilsladdare';
    }
    if ($key === 'batteri') {
        return 'Batteri';
    }
    if ($key === 'sol') {
        return 'Solceller';
    }
    $shown = (string) preg_replace('/\bladdboxen\b/iu', 'elbilsladdaren', $raw);
    $shown = (string) preg_replace('/\b[Ll]addbox(ar)?\b/u', 'Elbilsladdare', $shown);
    return $shown;
}

function flow_inkorg_quote_sent_mark(array $t): bool
{
    if (array_key_exists('quote_sent', $t)) {
        $mark = $t['quote_sent'];
    } else {
        $mark = flow_inkorg_thread_meta((string) ($t['id'] ?? ''))['quote_sent'] ?? null;
    }
    return flow_inkorg_quote_sent_public(is_array($mark) ? $mark : []) !== [];
}

/**
 * Samma lokala spärr som offerten: utgående i inkorgen och lokal Help Scout.
 * Graph och Help Scout live anropas inte här.
 */
function flow_inkorg_quote_sent_elsewhere(array $t): bool
{
    if (!function_exists('flow_auto_quote_lead_message') || !function_exists('flow_auto_quote_sent_inbox')) {
        return false;
    }
    $msg = flow_auto_quote_lead_message($t);
    $email = '';
    if (function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    }
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $slot = $GLOBALS['_FLOW_QUOTE_LOCAL_SENT'] ?? null;
    if (!is_array($slot) || !is_array($slot['hit'] ?? null)) {
        $slot = ['hit' => []];
    }
    if (array_key_exists($email, $slot['hit'])) {
        $GLOBALS['_FLOW_QUOTE_LOCAL_SENT'] = $slot;
        return (bool) $slot['hit'][$email];
    }
    $hit = false;
    try {
        $inbox = flow_auto_quote_sent_inbox($email);
        $hit = !empty($inbox['hit']);
    } catch (Throwable $e) {
        $hit = false;
    }
    if (!$hit && function_exists('flow_auto_quote_sent_hs_local')) {
        try {
            $local = flow_auto_quote_sent_hs_local($email);
            $hit = !empty($local['hit']);
        } catch (Throwable $e) {
            $hit = false;
        }
    }
    $slot['hit'][$email] = $hit;
    $GLOBALS['_FLOW_QUOTE_LOCAL_SENT'] = $slot;
    return $hit;
}

/** Öppet lead med produkt, ingen offert skickad. Hållna ingår. Importerade Help Scout-ärenden ingår inte. */
function flow_inkorg_awaiting_quote(array $t): bool
{
    if (!empty($t['deleted']) || (string) ($t['status'] ?? '') !== 'open') {
        return false;
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
        return false;
    }
    $msg = (array) ($t['first'] ?? []);
    if ($msg === [] || (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg))) {
        return false;
    }
    if (!function_exists('flow_lead_is_lead') || !function_exists('flow_lead_infer_offer')) {
        return false;
    }
    $type = (string) (($msg['labels']['type'] ?? ''));
    if (in_array($type, ['Support', 'Information', 'Skräp'], true)) {
        return false;
    }
    if (flow_inkorg_form_is_existing_support($msg)) {
        return false;
    }
    $offer = flow_lead_infer_offer($msg, (array) ($t['tags'] ?? []));
    if ($offer === '' && function_exists('flow_inkorg_product_from_text')) {
        $blob = (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
        $offer = flow_inkorg_product_from_text($blob);
    }
    if ($offer === '' || !flow_lead_is_lead($t, $msg)) {
        return false;
    }
    $mark = flow_inkorg_quote_mark_of($t);
    $markSource = trim((string) ($mark['source'] ?? ''));
    if ($markSource === 'Skickat' || ($markSource !== '' && $markSource !== 'hs_import' && empty($mark['cached']))) {
        return false;
    }
    return !flow_inkorg_quote_was_sent($t);
}

/** Formuläralternativet «Support till befintlig kund», även när produktgissningen är batteri. */
function flow_inkorg_form_is_existing_support(array $msg): bool
{
    $body = (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
    return preg_match('/support\s+till\s+befintlig\p{L}*\s+kund/iu', $body) === 1;
}

/**
 * Eget webbformulär (KOM-121): deterministisk Ny lead före Grok. Svar hoppas över. Inget mejl skickas.
 *
 * @return array<string,mixed>|null
 */
function flow_inkorg_own_webform_lead(array $msg): ?array
{
    $subject = (string) ($msg['subject'] ?? '');
    if (preg_match('/^\s*(re|sv|aw|fwd|fw|vb|wg)\s*:/iu', $subject) === 1) {
        return null;
    }
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return null;
    }
    $body = (string) ($msg['body_text'] ?? '') . "\n" . (string) ($msg['body'] ?? '');
    $all = $subject . "\n" . $body;
    $hit = preg_match('/kontakt\s?formulär/iu', $all) === 1 && preg_match('/offert/iu', $all) === 1;
    if (!$hit) {
        $hit = preg_match('/ladd?box\s+form\b/iu', $subject) === 1;
    }
    if (!$hit) {
        $hit = preg_match('/\bladd?box\b/iu', $body) === 1
            && preg_match('/(?<!\p{L})form(?!\p{L})/iu', $body) === 1
            && preg_match('/hjälp\s+att\s+välja|laddare\s+för/iu', $body) === 1;
    }
    if (!$hit) {
        return null;
    }

    return [
        'type' => 'Ny lead',
        'action' => 'svara',
        'priority' => 1,
        'confidence' => 95,
        'source' => 'rule',
        'reason' => 'Eget webbformulär',
        'needs_review' => false,
    ];
}

/**
 * inbox.delete_test. dry=1 är standard och raderar inget.
 * dry=0 tar bort trådar vars id börjar med autotest-.
 *
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function flow_inkorg_delete_test_hook(array $input): array
{
    try {
        return flow_inkorg_delete_test_body($input);
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'SQL saknas') {
            throw $e;
        }
        $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : true;

        return ['ok' => false, 'error' => 'SQL saknas', 'dry' => $dry ? 1 : 0, 'threads' => [], 'deleted' => 0];
    }
}
