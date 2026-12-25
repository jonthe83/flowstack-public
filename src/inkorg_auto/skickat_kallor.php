<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, källor för redan skickade mejl: anteckning, märke, inkorgen och importerad historik. Bara databasen.
 * Graph-Skickat läses inte (Jonathan 7/12 2026); dubblettspärren för automatiska utskick är flow_quote_duplicate_subject_block.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_quote_sent_source_label(string $name): string
{
    return match ($name) {
        'note' => 'anteckning',
        'inbox' => 'inkorgen',
        'helpscout_local' => 'Help Scout',
        'mail_queue' => 'mail_queue',
        'hs_import' => 'hs_import',
        default => 'källa',
    };
}

/** Sparar träffen på ärendet. Ingen adress och ingen brödtext. Produkt läggs till, äldre produkter blir kvar. */
function flow_auto_quote_sent_remember(string $tid, string $name, array $row, string $offer = '', bool $cached = false): void
{
    if (!empty($GLOBALS['_FLOW_QUOTE_DIAG_READONLY'])) {
        return;
    }
    if ($tid === '' || empty($row['hit']) || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $source = flow_auto_quote_sent_source_label($name);
    $date = (string) ($row['date'] ?? '');
    $offer = flow_auto_quote_offer_key($offer);
    $classified = '';
    if ($offer !== '' && !$cached) {
        $full = flow_auto_thread_by_id($tid);
        if (is_array($full)) {
            $classified = flow_auto_thread_classified_offer($full);
        }
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($source, $date, $offer, $classified, $cached): array {
        $prev = is_array($t['quote_sent'] ?? null) ? $t['quote_sent'] : [];
        $products = [];
        foreach ((array) ($prev['products'] ?? []) as $p) {
            $key = flow_auto_quote_offer_key((string) $p);
            if ($key !== '') {
                $products[$key] = $key;
            }
        }
        $old = flow_auto_quote_offer_key((string) ($prev['product'] ?? ''));
        if ($old !== '') {
            $products[$old] = $old;
        }
        $hadMark = trim((string) ($prev['source'] ?? '')) !== '' || trim((string) ($prev['date'] ?? '')) !== '';
        $real = $hadMark && empty($prev['cached']);
        if ($real && $products === [] && $classified !== '') {
            $products[$classified] = $classified;
        }
        if ($offer !== '' && !$cached) {
            $products[$offer] = $offer;
        }
        $next = [
            'source' => $source,
            'date' => $date,
            'at' => date('c'),
        ];
        if ($products !== []) {
            $next['products'] = array_values($products);
            $next['product'] = $offer !== '' ? $offer : (string) array_key_last($products);
        }
        if ($cached && !$real) {
            $next['cached'] = true;
        }
        $t['quote_sent'] = $next;
        return $t;
    });
}

/**
 * stop=true avbryter vid en träff. Utan träff håller läsfelet.
 *
 * @return array<string, array{status:string,scanned:int,hit:bool,date:string,why:string}>
 */
function flow_auto_quote_sent_sources(array $thread, string $rcpt, bool $stop, bool $remember = false, string $offer = ''): array
{
    $rcpt = mb_strtolower(trim($rcpt));
    $offer = flow_auto_quote_offer_key($offer);
    $out = [];
    $noted = false;
    $keep = static function (string $name, array $row) use (&$out, &$noted, $stop, $remember, $thread, $offer): bool {
        $out[$name] = $row;
        if ($remember && !$noted && !empty($row['hit'])) {
            flow_auto_quote_sent_remember((string) ($thread['id'] ?? ''), $name, $row, $offer, true);
            $noted = true;
        }
        return $stop && (string) ($row['why'] ?? '') !== '';
    };
    $note = flow_auto_quote_sent_note($thread, $offer);
    if ($keep('note', $note)) {
        return $out;
    }
    if ($offer !== '') {
        $mark = flow_auto_quote_sent_marker($thread, $offer);
        if ($keep('mark', $mark)) {
            return $out;
        }
    }
    $blank = flow_auto_sent_result('ok', 0, false, '', '');
    if (!filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
        foreach (['inbox', 'helpscout_local'] as $name) {
            $out[$name] = $blank;
        }
        return $out;
    }
    try {
        $inbox = flow_auto_quote_sent_inbox($rcpt, $offer);
    } catch (Throwable $e) {
        $inbox = flow_auto_sent_result('0', 0, false, '', 'kunde inte läsa lokala utskick');
    }
    if ($keep('inbox', $inbox)) {
        return $out;
    }
    try {
        $localHs = flow_auto_quote_sent_hs_local($rcpt);
    } catch (Throwable $e) {
        $localHs = flow_auto_sent_result('0', 0, false, '', 'kunde inte läsa lokal Help Scout');
    }
    $keep('helpscout_local', $localHs);

    return $out;
}

/** Tidpunkt i Europe/Stockholm, eller tomt om den inte går att läsa. */
function flow_auto_sent_stamp(string $when): string
{
    $when = trim($when);
    if ($when === '') {
        return '';
    }
    if (preg_match('/^\d{10,}$/', $when) === 1) {
        $ts = (int) $when;
    } else {
        $ts = strtotime($when);
    }
    if ($ts === false || $ts <= 0) {
        return '';
    }
    try {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d H:i');
    } catch (Throwable $e) {
        return '';
    }
}

function flow_auto_sent_hold(string $rcpt, string $source, string $when): string
{
    $stamp = flow_auto_sent_stamp($when);
    return 'offerten är redan skickad till ' . $rcpt . ' (' . $source . ($stamp !== '' ? ' ' . $stamp : '') . ')';
}

/** True om tidpunkten ligger inom 180 dagar, eller om den inte går att läsa. */
function flow_auto_sent_recent(string $when): bool
{
    $when = trim($when);
    if ($when === '') {
        return true;
    }
    $ts = strtotime($when);
    if ($ts === false) {
        return true;
    }
    return $ts >= time() - 180 * 86400;
}

/** @return list<string> */
function flow_auto_emails_in(string $raw): array
{
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $raw, $m) < 1) {
        return [];
    }
    $out = [];
    foreach ($m[0] as $e) {
        $out[] = mb_strtolower($e);
    }
    return $out;
}

/** @return array{status:string,scanned:int,hit:bool,date:string,why:string} */
function flow_auto_quote_sent_note(array $thread, string $offer = ''): array
{
    $offer = flow_auto_quote_offer_key($offer);
    $classified = $offer !== '' ? flow_auto_thread_classified_offer($thread) : '';
    $scanned = 0;
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (!is_array($d) || ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        $scanned++;
        $body = (string) ($d['body'] ?? '');
        if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)/u', $body, $m) !== 1) {
            continue;
        }
        if ($offer !== '') {
            $got = flow_offer_product_family($m[1]);
            if ($got === '') {
                $got = flow_auto_quote_offer_key($m[1]);
            }
            if ($got === '') {
                $got = $classified;
            }
            $offerFamily = flow_offer_product_family($offer);
            $gotFamily = flow_offer_product_family($got);
            $same = $got === $offer || ($offerFamily !== '' && $offerFamily === $gotFamily);
            if (!$same) {
                continue;
            }
        }
        $when = (string) ($d['created_at'] ?? '');
        $stamp = flow_auto_sent_stamp($when);
        $why = 'offerten är redan skickad (anteckning på ärendet' . ($stamp !== '' ? ' ' . $stamp : '') . ')';
        return flow_auto_sent_result('ok', $scanned, true, $stamp, $why);
    }
    return flow_auto_sent_result('ok', $scanned, false, '', '');
}

/**
 * quote_sent på ärendet. Produkt i markören gäller den produkten.
 * En gammal markör utan produkt gäller den produkt ärendet är klassat som.
 *
 * @return array{status:string,scanned:int,hit:bool,date:string,why:string}
 */
function flow_auto_quote_sent_marker(array $thread, string $offer): array
{
    $offer = flow_auto_quote_offer_key($offer);
    $mark = is_array($thread['quote_sent'] ?? null) ? $thread['quote_sent'] : [];
    $source = trim((string) ($mark['source'] ?? ''));
    $date = trim((string) ($mark['date'] ?? ''));
    if ($offer === '' || ($source === '' && $date === '') || !empty($mark['cached'])) {
        return flow_auto_sent_result('ok', 0, false, '', '');
    }
    $products = [];
    foreach ((array) ($mark['products'] ?? []) as $p) {
        $key = flow_offer_product_family((string) $p);
        if ($key === '') {
            $key = flow_auto_quote_offer_key((string) $p);
        }
        if ($key !== '') {
            $products[$key] = true;
        }
    }
    $one = flow_offer_product_family((string) ($mark['product'] ?? ''));
    if ($one === '') {
        $one = flow_auto_quote_offer_key((string) ($mark['product'] ?? ''));
    }
    if ($one !== '') {
        $products[$one] = true;
    }
    if ($products === []) {
        $classified = flow_auto_thread_classified_offer($thread);
        if ($classified !== '') {
            $products[$classified] = true;
        }
    }
    if (!isset($products[$offer])) {
        return flow_auto_sent_result('ok', 1, false, '', '');
    }
    $stamp = flow_auto_sent_stamp($date !== '' ? $date : (string) ($mark['at'] ?? ''));
    $label = $source !== '' ? $source : 'anteckning';
    $why = 'offerten är redan skickad (' . $label . ($stamp !== '' ? ' ' . $stamp : '') . ')';
    return flow_auto_sent_result('ok', 1, true, $stamp, $why);
}

/** Produkt i ett utgående mejl, ur ämne, bilagenamn eller anteckningens parentes. */
function flow_auto_quote_message_offer(array $m): string
{
    $names = [];
    foreach ((array) ($m['attachments'] ?? []) as $att) {
        if (!is_array($att)) {
            continue;
        }
        $names[] = (string) ($att['filename'] ?? $att['name'] ?? '');
    }
    $body = (string) ($m['body'] ?? $m['body_text'] ?? '');
    $extra = '';
    if (preg_match('/\[Bilaga:\s*([^\]]+)\]/u', $body, $hit) === 1) {
        $extra .= ' ' . $hit[1];
    }
    if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)/u', $body, $hit) === 1) {
        $extra .= ' ' . $hit[1];
    }
    return flow_auto_quote_offer_key(trim((string) ($m['subject'] ?? '') . ' ' . implode(' ', $names) . $extra));
}

/**
 * En mängd per request, nycklad på e-post. Listan och att öppna ett ärende
 * läser inkorgen och lokal Help Scout en gång, inte en gång per tråd.
 *
 * @param list<string> $emails
 */
function flow_auto_quote_sent_prime(array $emails): void
{
    $inboxMissing = [];
    $hsMissing = [];
    foreach ($emails as $email) {
        $email = mb_strtolower(trim((string) $email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        if (!isset($GLOBALS['_FLOW_QUOTE_INBOX_SET'][$email])) {
            $inboxMissing[$email] = $email;
        }
        if (!isset($GLOBALS['_FLOW_QUOTE_HS_SET'][$email])) {
            $hsMissing[$email] = $email;
        }
    }
    if ($inboxMissing !== []) {
        flow_auto_quote_sent_inbox_fill(array_values($inboxMissing));
    }
    if ($hsMissing !== []) {
        flow_auto_quote_sent_hs_fill(array_values($hsMissing));
    }
}

/**
 * @param list<string> $emails
 */
function flow_auto_quote_sent_inbox_fill(array $emails): void
{
    if (!isset($GLOBALS['_FLOW_QUOTE_INBOX_SET']) || !is_array($GLOBALS['_FLOW_QUOTE_INBOX_SET'])) {
        $GLOBALS['_FLOW_QUOTE_INBOX_SET'] = [];
    }
    $since = date('Y-m-d H:i:s', time() - 180 * 86400);
    $rows = [];
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        try {
            $rows = $store->quoteSentTouches($emails, $since);
        } catch (Throwable) {
            $rows = [];
        }
    } elseif (function_exists('flow_inkorg_messages')) {
        $want = [];
        foreach ($emails as $email) {
            $email = mb_strtolower(trim((string) $email));
            if ($email !== '') {
                $want[$email] = true;
            }
        }
        foreach (flow_inkorg_messages() as $m) {
            if (!is_array($m) || !empty($m['internal_note'])) {
                continue;
            }
            $src = (string) ($m['source'] ?? '');
            $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
            $outgoing = str_starts_with($src, 'outbound-') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from));
            if (!$outgoing) {
                continue;
            }
            foreach (flow_auto_emails_in((string) ($m['to'] ?? '')) as $to) {
                if (!isset($want[$to])) {
                    continue;
                }
                $rows[] = [
                    'email' => $to,
                    'msg_source' => $src,
                    'from_addr' => $from,
                    'msg_to' => (string) ($m['to'] ?? ''),
                    'received_at' => (string) ($m['received_at'] ?? $m['date'] ?? ''),
                    'msg_kind' => (string) ($m['kind'] ?? ''),
                ];
            }
        }
    }
    $hit = [];
    foreach ($rows as $row) {
        $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
        if ($email === '') {
            continue;
        }
        $src = (string) ($row['msg_source'] ?? '');
        $from = mb_strtolower(trim((string) ($row['from_addr'] ?? '')));
        $outgoing = str_starts_with($src, 'outbound-') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from));
        if (!$outgoing) {
            continue;
        }
        $to = (string) ($row['msg_to'] ?? '');
        if ($to !== '' && !in_array($email, flow_auto_emails_in($to), true)) {
            continue;
        }
        $when = (string) ($row['received_at'] ?? '');
        if (!flow_auto_sent_recent($when)) {
            continue;
        }
        $kind = mb_strtolower(trim((string) ($row['msg_kind'] ?? ''), " \t\n\r\0\x0B\""));
        $strong = in_array($kind, ['offert', 'offer', 'quote'], true);
        if (!isset($hit[$email])) {
            $hit[$email] = flow_auto_sent_result('ok', 1, true, flow_auto_sent_stamp($when), flow_auto_sent_hold($email, 'inkorgen', $when));
            $hit[$email]['strong'] = $strong;
        } elseif ($strong) {
            $hit[$email]['strong'] = true;
        }
    }
    $miss = flow_auto_sent_result('ok', 0, false, '', '');
    foreach ($emails as $email) {
        $email = mb_strtolower(trim((string) $email));
        $GLOBALS['_FLOW_QUOTE_INBOX_SET'][$email] = $hit[$email] ?? $miss;
    }
}

/**
 * @param list<string> $emails
 */
function flow_auto_quote_sent_hs_fill(array $emails): void
{
    if (!isset($GLOBALS['_FLOW_QUOTE_HS_SET']) || !is_array($GLOBALS['_FLOW_QUOTE_HS_SET'])) {
        $GLOBALS['_FLOW_QUOTE_HS_SET'] = [];
    }
    $skip = flow_auto_sent_result('skip', 0, false, '', '');
    if (!function_exists('flow_hs_import_index') || !function_exists('flow_hs_import_read_conv')) {
        foreach ($emails as $email) {
            $GLOBALS['_FLOW_QUOTE_HS_SET'][mb_strtolower(trim((string) $email))] = $skip;
        }
        return;
    }
    $grouped = function_exists('flow_hs_import_index_for_emails') ? flow_hs_import_index_for_emails($emails) : [];
    $miss = flow_auto_sent_result('ok', 0, false, '', '');
    foreach ($emails as $email) {
        $email = mb_strtolower(trim((string) $email));
        $result = $miss;
        foreach ($grouped[$email] ?? [] as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $customer = mb_strtolower(trim((string) ($row['from'] ?? '')));
            $snippet = mb_strtolower((string) ($row['snippet'] ?? ''));
            if ($customer !== $email && !str_contains($snippet, $email)) {
                continue;
            }
            $tid = (string) ($row['id'] ?? $id);
            $conv = flow_hs_import_read_conv($tid);
            if ($conv === null) {
                $result = flow_auto_sent_result('missing', 0, false, '', 'kunde inte läsa lokal Help Scout');
                break;
            }
            $scanned = 0;
            foreach ((array) ($conv['messages'] ?? []) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $scanned++;
                $when = (string) ($m['received_at'] ?? '');
                if (!flow_auto_sent_recent($when)) {
                    continue;
                }
                $type = (string) ($m['hs_thread_type'] ?? '');
                if ($type === 'reply' || $type === 'message') {
                    $result = flow_auto_sent_result('ok', $scanned, true, flow_auto_sent_stamp($when), flow_auto_sent_hold($email, 'Help Scout', $when));
                    break 2;
                }
                $note = !empty($m['internal_note']) || $type === 'note';
                if (!$note) {
                    continue;
                }
                $body = (string) ($m['body'] ?? '');
                $about = $customer === $email || in_array($email, flow_auto_emails_in($body), true);
                if (!$about) {
                    continue;
                }
                if (preg_match('/Offert \([^)\n]+\) skickad/u', $body) === 1 || (mb_stripos($body, 'offert') !== false && mb_stripos($body, 'skickad') !== false)) {
                    $result = flow_auto_sent_result('ok', $scanned, true, flow_auto_sent_stamp($when), flow_auto_sent_hold($email, 'Help Scout', $when));
                    break 2;
                }
            }
        }
        $GLOBALS['_FLOW_QUOTE_HS_SET'][$email] = $result;
    }
}

/** @return array{status:string,scanned:int,hit:bool,date:string,why:string} */
function flow_auto_quote_sent_inbox(string $rcpt, string $offer = ''): array
{
    $offer = flow_auto_quote_offer_key($offer);
    $rcpt = mb_strtolower(trim($rcpt));
    if ($offer === '' && $rcpt !== '') {
        if (!isset($GLOBALS['_FLOW_QUOTE_INBOX_SET'][$rcpt])) {
            flow_auto_quote_sent_prime([$rcpt]);
        }
        $cached = $GLOBALS['_FLOW_QUOTE_INBOX_SET'][$rcpt] ?? null;
        if (is_array($cached)) {
            return $cached;
        }
    }
    $rows = [];
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if ($store instanceof FlowPdoInkorgStore && $rcpt !== '') {
        $rows = $store->findQuoteCandidates($rcpt, date('Y-m-d H:i:s', time() - 180 * 86400));
    } elseif ($rcpt !== '' && function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $m) {
            if (is_array($m)) {
                $rows[] = $m;
            }
        }
    }
    $scanned = 0;
    foreach ($rows as $m) {
        if (!is_array($m) || !empty($m['internal_note'])) {
            continue;
        }
        $scanned++;
        $src = (string) ($m['source'] ?? '');
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        $outgoing = str_starts_with($src, 'outbound-') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from));
        if (!$outgoing || !in_array($rcpt, flow_auto_emails_in((string) ($m['to'] ?? '')), true)) {
            continue;
        }
        $when = (string) ($m['received_at'] ?? $m['date'] ?? '');
        if (!flow_auto_sent_recent($when)) {
            continue;
        }
        if ($offer !== '') {
            $seen = flow_auto_quote_message_offer($m);
            $body = (string) ($m['body'] ?? '') . "\n" . (string) ($m['body_text'] ?? '');
            $kind = mb_strtolower(trim((string) ($m['kind'] ?? '')));
            $quoteShaped = in_array($kind, ['offert', 'offer', 'quote'], true) || str_contains($body, '[Bilaga:');
            $seenFamily = flow_offer_product_family($seen);
            $offerFamily = flow_offer_product_family($offer);
            // Ett vanligt svar utan produkt är inte en offert på den efterfrågade familjen.
            $same = ($seen !== '' && ($seen === $offer || ($seenFamily !== '' && $seenFamily === $offerFamily)))
                || ($seen === '' && $quoteShaped);
            if (!$same) {
                continue;
            }
        }
        $kind = mb_strtolower(trim((string) ($m['kind'] ?? ''), " \t\n\r\0\x0B\""));
        $row = flow_auto_sent_result('ok', $scanned, true, flow_auto_sent_stamp($when), flow_auto_sent_hold($rcpt, 'inkorgen', $when));
        $row['strong'] = in_array($kind, ['offert', 'offer', 'quote'], true);

        return $row;
    }
    return flow_auto_sent_result('ok', $scanned, false, '', '');
}

/** Lokal Help Scout-import: utgående reply/message och anteckning om skickad offert. */
function flow_auto_quote_sent_hs_local(string $rcpt): array
{
    $rcpt = mb_strtolower(trim($rcpt));
    if ($rcpt !== '') {
        if (!isset($GLOBALS['_FLOW_QUOTE_HS_SET'][$rcpt])) {
            flow_auto_quote_sent_prime([$rcpt]);
        }
        $cached = $GLOBALS['_FLOW_QUOTE_HS_SET'][$rcpt] ?? null;
        if (is_array($cached)) {
            return $cached;
        }
    }
    return flow_auto_sent_result('ok', 0, false, '', '');
}
