<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Minimal MIME-tolkning för mejl som kommer in via SES (repot har ingen annan). Inga anrop utåt, ingen körning av innehåll.
 * Gränser: djup 8, högst 60 delar. Vid parsning läses bilagor inte ut, bara namn, typ och uppskattad storlek (+ offset i råmejlet).
 * flow_ses_mime_attachment() avkodar en enda bilaga on demand (nedladdning i inkorgen). Inget sparas.
 */

/**
 * Teckennamn som mbstring inte känner under det namnet (BIG5, GB2312 med flera) -> namn mbstring känner. GB2312 avkodas med GB18030
 * (övermängd). GBK och X-GBK avkodas med CP936, Windows-varianten, så att € (0x80) blir € och inte «?». Big5 avkodas med CP950.
 * Namn som redan fungerar står inte här. CP936 fanns redan och ändras inte.
 */
const FLOW_SES_MIME_CHARSET_ALIAS = [
    'BIG5' => 'CP950', 'CN-BIG5' => 'CP950',
    'GB2312' => 'GB18030', 'EUC-CN' => 'GB18030', 'GBK' => 'CP936', 'X-GBK' => 'CP936',
    'LATIN1' => 'ISO-8859-1',
];

/** Teckenuppsättning -> UTF-8. Okänd eller trasig ger bytes som UTF-8 med ersättningstecken, aldrig ett fel. */
function flow_ses_mime_utf8(string $s, string $charset): string
{
    $cs = strtoupper(trim($charset, " \t\"'"));
    if ($cs === '' || $cs === 'UTF-8' || $cs === 'UTF8' || $cs === 'US-ASCII' || $cs === 'ASCII') {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
    // Ett namn som inte är i alias-tabellen går som förut. Utan alias ger BIG5 och GB2312 «?» för varje icke-ASCII-tecken.
    $cs = FLOW_SES_MIME_CHARSET_ALIAS[$cs] ?? $cs;
    if (!in_array($cs, array_map('strtoupper', mb_list_encodings()), true) && !in_array($cs, ['ISO-8859-1', 'WINDOWS-1252'], true)) {
        return mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
    try {
        $out = mb_convert_encoding($s, 'UTF-8', $cs);
    } catch (ValueError) {
        $out = false; // mbstring känner inte namnet: samma reserv som vid ett trasigt svar
    }

    return is_string($out) ? $out : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
}

/** RFC 2047-ord (=?cs?B|Q?...?=) i en rubrik. Mellanrum mellan två intilliggande ord tas bort. */
function flow_ses_mime_decode_words(string $v): string
{
    $v = preg_replace('/(\?=)\s+(?==\?)/', '$1', $v) ?? $v;
    $out = preg_replace_callback('/=\?([^?\s]+)\?([bBqQ])\?([^?]*)\?=/', static function (array $m): string {
        $cs = explode('*', $m[1])[0];
        if (strtoupper($m[2]) === 'B') {
            $bytes = base64_decode($m[3], true);
        } else {
            $bytes = quoted_printable_decode(str_replace('_', ' ', $m[3]));
        }

        return is_string($bytes) ? flow_ses_mime_utf8($bytes, $cs) : $m[0];
    }, $v);

    return is_string($out) ? $out : $v;
}

/**
 * Rubriker som namn (gemener) => lista med värden (avvikade, inte avkodade).
 *
 * @return array<string, list<string>>
 */
function flow_ses_mime_headers(string $block): array
{
    $block = preg_replace("/\r?\n[ \t]+/", ' ', $block) ?? $block;
    $out = [];
    foreach (preg_split("/\r?\n/", $block) ?: [] as $line) {
        $pos = strpos($line, ':');
        if ($pos === false || $pos === 0) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        if (preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
            continue;
        }
        $out[$name][] = trim(substr($line, $pos + 1));
    }

    return $out;
}

/** Parameter ur en Content-Type/-Disposition, till exempel boundary, charset, filename (även RFC 2231 filename*=). */
function flow_ses_mime_param(string $header, string $param): string
{
    $param = preg_quote($param, '/');
    if (preg_match('/;\s*' . $param . '\*=([^\']*)\'[^\']*\'([^;]*)/i', $header, $m) === 1) {
        return flow_ses_mime_utf8(rawurldecode($m[2]), $m[1]);
    }
    if (preg_match('/;\s*' . $param . '\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/i', $header, $m) === 1) {
        return flow_ses_mime_decode_words(stripslashes($m[1]));
    }
    if (preg_match('/;\s*' . $param . '\s*=\s*([^;\s]+)/i', $header, $m) === 1) {
        return flow_ses_mime_decode_words($m[1]);
    }

    return '';
}

function flow_ses_mime_body_decode(string $body, string $cte): string
{
    $cte = strtolower(trim($cte));
    if ($cte === 'base64') {
        $bytes = base64_decode(preg_replace('/\s+/', '', $body) ?? '', false);

        return is_string($bytes) ? $bytes : '';
    }
    if ($cte === 'quoted-printable') {
        return quoted_printable_decode($body);
    }

    return $body;
}

/**
 * Delar rubrikblock och kropp i intervallet [$start, $end) av $raw utan att kopiera kroppen.
 *
 * @return array{0:string, 1:int} rubrikblocket och kroppens startoffset (= $end om kropp saknas)
 */
function flow_ses_mime_split(string $raw, int $start, int $end): array
{
    if (preg_match("/\r?\n\r?\n/", $raw, $m, PREG_OFFSET_CAPTURE, $start) === 1 && $m[0][1] < $end) {
        return [substr($raw, $start, $m[0][1] - $start), min($end, $m[0][1] + strlen($m[0][0]))];
    }

    return [substr($raw, $start, $end - $start), $end];
}

/**
 * Går igenom delarna. Fyller $acc med text, html och bilagenamn.
 * Arbetar mot en enda sträng ($raw) med offset [$start, $end), så minnet växer inte med nästlingsdjupet:
 * bara rubriker och en lövdels kropp kopieras. Tak: djup 8 och högst 60 delar. När taket nås hoppas delen
 * över tyst (inget fel, innehållet läses inte).
 *
 * attachments = namn, att_meta = namn/typ/storlek och att_at = [cte, kroppens start, slut] i $raw, samma index (bilagans «walk-index»).
 *
 * @param array{text:string, html:string, attachments:list<string>, att_meta:list<array{name:string,type:string,size:int}>, att_at:list<array{0:string,1:int,2:int}>, parts:int} $acc
 */
function flow_ses_mime_walk(string $raw, array &$acc, int $depth, int $start = 0, ?int $end = null): void
{
    $end ??= strlen($raw);
    if ($depth > 8 || $acc['parts'] >= 60) {
        return;
    }
    $acc['parts']++;
    [$hdr, $bodyStart] = flow_ses_mime_split($raw, $start, $end);
    $h = flow_ses_mime_headers($hdr);
    $ctype = (string) ($h['content-type'][0] ?? 'text/plain');
    $type = strtolower(trim(explode(';', $ctype)[0]));
    $disp = (string) ($h['content-disposition'][0] ?? '');
    $dispKind = strtolower(trim(explode(';', $disp)[0]));
    if (str_starts_with($type, 'multipart/')) {
        $boundary = flow_ses_mime_param($ctype, 'boundary');
        if ($boundary === '') {
            return;
        }
        $delim = '--' . $boundary;
        $dl = strlen($delim);
        $pos = strpos($raw, $delim, $bodyStart);
        while ($pos !== false && $pos + $dl <= $end) { // förspelet före första gränsen hoppas över
            $ps = $pos + $dl;
            $next = strpos($raw, $delim, $ps);
            $pe = ($next !== false && $next + $dl <= $end) ? $next : $end;
            if ($ps + 1 < $end && $raw[$ps] === '-' && $raw[$ps + 1] === '-') {
                break; // slutgräns
            }
            while ($ps < $pe && ($raw[$ps] === "\r" || $raw[$ps] === "\n")) {
                $ps++;
            }
            flow_ses_mime_walk($raw, $acc, $depth + 1, $ps, $pe);
            $pos = $pe === $end ? false : $next;
        }

        return;
    }
    $name = flow_ses_mime_param($disp, 'filename');
    if ($name === '') {
        $name = flow_ses_mime_param($ctype, 'name');
    }
    if ($type === 'message/rfc822' || $dispKind === 'attachment' || ($name !== '' && $dispKind !== 'inline') || (!str_starts_with($type, 'text/') && $name !== '')) {
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', ' ', $name));
        $name = mb_substr($name !== '' ? $name : 'bilaga', 0, 120);
        $cte = strtolower(trim((string) ($h['content-transfer-encoding'][0] ?? '')));
        $len = max(0, $end - $bodyStart);
        $size = match ($cte) { // uppskattning utan avkodning: base64 ger 3/4 (radbrytningar räknas bort ungefär)
            'base64' => (int) floor($len * 3 / 4 * 76 / 78),
            default => $len,
        };
        $acc['attachments'][] = $name;
        $acc['att_meta'][] = ['name' => $name, 'type' => $type, 'size' => $size];
        $acc['att_at'][] = [$cte, $bodyStart, $end];

        return;
    }
    if ($type !== 'text/plain' && $type !== 'text/html') {
        return;
    }
    $body = substr($raw, $bodyStart, $end - $bodyStart);
    $text = flow_ses_mime_utf8(
        flow_ses_mime_body_decode($body, (string) ($h['content-transfer-encoding'][0] ?? '')),
        flow_ses_mime_param($ctype, 'charset')
    );
    $key = $type === 'text/html' ? 'html' : 'text';
    if ($acc[$key] === '') { // första delen av varje slag, alternativen efter den är samma innehåll
        $acc[$key] = $text;
    }
}

/**
 * Rått mejl -> fält som flow_inkorg_ingest() tar. Allt som kommer från rubriker är avkodat till UTF-8.
 *
 * @return array{from:string, from_count:int, to:string, cc:string, subject:string, date:string, message_id:string, in_reply_to:string, references:string, text:string, html:string, attachments:list<string>, attachment_meta:list<array{name:string,type:string,size:int}>, headers:array<string,string>}
 */
function flow_ses_mime_parse(string $raw): array
{
    $h = flow_ses_mime_headers(flow_ses_mime_split($raw, 0, strlen($raw))[0]);
    $get = static function (string $name) use ($h): string {
        $v = flow_ses_mime_decode_words((string) ($h[$name][0] ?? ''));
        if (!mb_check_encoding($v, 'UTF-8')) {
            $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252'); // råa 8-bitarstecken i rubriken
        }

        return trim((string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]+/', ' ', $v));
    };
    $acc = ['text' => '', 'html' => '', 'attachments' => [], 'att_meta' => [], 'att_at' => [], 'parts' => 0];
    flow_ses_mime_walk($raw, $acc, 0);
    $headers = [];
    foreach (['From', 'To', 'Cc', 'Subject', 'Date', 'Message-ID', 'In-Reply-To', 'References', 'List-Unsubscribe', 'List-Unsubscribe-Post'] as $name) {
        $v = $get(strtolower($name));
        if ($v !== '') {
            $headers[$name] = $v;
        }
    }

    return [
        'from' => $get('from'),
        'from_count' => count($h['from'] ?? []),
        'to' => $get('to'),
        'cc' => $get('cc'),
        'subject' => $get('subject'),
        'date' => $get('date'),
        'message_id' => trim($get('message-id'), '<> '),
        'in_reply_to' => $get('in-reply-to'),
        'references' => $get('references'),
        'text' => $acc['text'],
        'html' => $acc['html'],
        'attachments' => $acc['attachments'],
        'attachment_meta' => $acc['att_meta'],
        'headers' => $headers,
    ];
}

/**
 * Bilaga nummer $n (samma index som `attachments`) ur råmejlet. Samma walk och samma tak som parsningen. Bara den delen avkodas.
 * message/rfc822 ges som råa bytes. Null vid ogiltigt index.
 *
 * @return array{name:string, type:string, bytes:string}|null
 */
function flow_ses_mime_attachment(string $raw, int $n): ?array
{
    $acc = ['text' => '', 'html' => '', 'attachments' => [], 'att_meta' => [], 'att_at' => [], 'parts' => 0];
    flow_ses_mime_walk($raw, $acc, 0);
    if ($n < 0 || !isset($acc['att_at'][$n])) {
        return null;
    }
    [$cte, $from, $to] = $acc['att_at'][$n];
    $meta = $acc['att_meta'][$n];
    // Kroppens slut inkluderar CRLF som hör till avgränsaren: exakt en radbrytning bort.
    if ($to > $from && $raw[$to - 1] === "\n") {
        $to -= ($to - 1 > $from && $raw[$to - 2] === "\r") ? 2 : 1;
    }
    $body = substr($raw, $from, $to - $from);
    $bytes = flow_ses_mime_body_decode($body, $cte);

    return ['name' => $meta['name'], 'type' => $meta['type'], 'bytes' => $bytes];
}
