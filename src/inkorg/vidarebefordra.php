<?php

declare(strict_types=1);

/**
 * Vidarebefordra ett mejl i ett ärende (Inkorg, grundapparnas kö punkt 6).
 *
 * Skickas bara när användaren trycker Vidarebefordra (POST inkorg.forward). Ingen kö, ingen automatik. All sändning går
 * genom flow_inkorg_send_in_thread, samma väg som Svara (flow_send_once, historiklås, send_guard i transportfunktionerna).
 * Citatet (Från, Datum, Ämne, Till, brödtext) och bilagorna tas alltid ur det lagrade mejlet i ärendet, aldrig ur POST.
 * Bilagor hämtas on demand (Graph, SES/S3, äldre lokala) och ligger bara i minnet. Inget sparas.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Ämnet: «VB: » + rubriken, utan dubbelt «VB:»/«Fwd:»/«FW:»-prefix. */
function flow_inkorg_forward_subject(array $msg): string
{
    $s = trim((string) ($msg['subject'] ?? ''));
    $s = trim((string) preg_replace('/^((vb|fwd?|fw)\s*:\s*)+/iu', '', $s));

    return flow_inkorg_custom_subject_clean('VB: ' . ($s !== '' ? $s : '(inget ämne)'));
}

/**
 * Mejlet som ska vidarebefordras: måste ligga i just det här ärendet (läst tenant-scopat), inte vara en anteckning.
 *
 * @param array<string, mixed> $thread
 * @return array<string, mixed>
 */
function flow_inkorg_forward_message(array $thread, string $msgId): array
{
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (is_array($m) && (string) ($m['id'] ?? '') === $msgId && (string) ($m['thread_id'] ?? $thread['id'] ?? '') === (string) ($thread['id'] ?? '')) {
            if (function_exists('flow_inkorg_row_is_note') && flow_inkorg_row_is_note($m)) {
                throw new InvalidArgumentException('Anteckningar kan inte vidarebefordras.');
            }

            return $m;
        }
    }
    throw new InvalidArgumentException('Mejlet finns inte i ärendet.');
}

/** Egen text överst, därefter det citerade mejlet. Allt ur lagrad rad. */
function flow_inkorg_forward_body(array $msg, string $own): string
{
    $shown = flow_inkorg_open_message_text_safe($msg, false, [], 'lätt');
    $text = flow_inkorg_attachment_strip_listing($msg, (string) $shown['raw']);
    $text = mb_substr(trim($text), 0, 20000);
    $name = trim((string) ($msg['from_name'] ?? ''));
    $from = (string) ($msg['from'] ?? '');
    $ts = strtotime((string) ($msg['received_at'] ?? ''));
    $quote = "---------- Vidarebefordrat mejl ----------\n"
        . 'Från: ' . ($name !== '' ? $name . ' <' . $from . '>' : $from) . "\n"
        . 'Datum: ' . ($ts !== false ? date('Y-m-d H:i', $ts) : '') . "\n"
        . 'Ämne: ' . trim((string) ($msg['subject'] ?? '')) . "\n"
        . 'Till: ' . trim((string) ($msg['to'] ?? '')) . "\n\n"
        . $text;
    $own = trim($own);

    return ($own !== '' ? $own . "\n\n" : '') . $quote;
}

/**
 * Bilagorna på mejlet som filer för utskick (högst fem, 8 MB/st, 12 MB tot: flow_inkorg_files_from_list). Går någon
 * bilaga inte att hämta skickas ingenting. Inline-bilder utan öppningsbar fil hoppas över.
 *
 * @param array<string, mixed> $msg
 * @return list<array{filename:string,content:string,content_type:string}>
 */
function flow_inkorg_forward_attachments(array $msg): array
{
    if (!flow_inkorg_may_fetch_attachment($msg)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if ((int) ($msg['attachments_listed'] ?? 0) !== 1 && trim((string) ($msg['graph_id'] ?? '')) !== '') {
        $msg = flow_inkorg_message_attachments_pull($msg);
    }
    $max = flow_inkorg_attachment_max_bytes();
    $items = [];
    foreach ((array) ($msg['attachments'] ?? []) as $att) {
        if (!is_array($att)) {
            continue;
        }
        $name = (string) ($att['name'] ?? $att['filename'] ?? 'bilaga');
        $mime = (string) ($att['mime'] ?? $att['content_type'] ?? $att['contentType'] ?? 'application/octet-stream');
        if (array_key_exists('openable', $att) && empty($att['openable'])) {
            if (!empty($att['is_inline']) || !empty($att['isInline'])) {
                continue;
            }
            throw new InvalidArgumentException('Bilagan ' . $name . ' kunde inte hämtas. Inget skickades.');
        }
        $s3 = flow_inkorg_s3_read($att);
        $bytes = null;
        if ($s3['state'] === 'ok') {
            $bytes = $s3['bytes'];
        } elseif (isset($att['ses_part']) && (string) ($msg['source'] ?? '') === 'ses') {
            require_once __DIR__ . '/ses_bilaga.php';
            $bytes = flow_inkorg_attachment_ses_bytes($msg, $att);
        } else {
            $local = flow_inkorg_attachment_local_file((string) ($att['path'] ?? ($att['file'] ?? '')));
            if ($local !== null && (int) filesize($local) <= $max) {
                $bytes = (string) file_get_contents($local);
            } else {
                $bytes = flow_inkorg_attachment_legacy_bytes($att);
            }
            if ($bytes === null) {
                $gid = trim((string) ($att['graph_attachment_id'] ?? ''));
                $box = trim((string) ($att['mailbox'] ?? $att['graph_mailbox'] ?? $msg['graph_mailbox'] ?? ''));
                $mid = trim((string) ($att['graph_message_id'] ?? $msg['graph_id'] ?? ''));
                if ($gid !== '' && $box !== '' && $mid !== '') {
                    $got = flow_inkorg_attachment_external(static fn (): array => flow_inkorg_graph_attachment_fetch($box, $mid, $gid, $max));
                    $bytes = !empty($got['ok']) && is_string($got['bytes'] ?? null) ? $got['bytes'] : null;
                }
            }
        }
        if ($bytes === null || $bytes === '') {
            throw new InvalidArgumentException('Bilagan ' . $name . ' kunde inte hämtas. Inget skickades.');
        }
        $items[] = ['filename' => $name, 'content' => $bytes, 'content_type' => $mime];
    }

    return flow_inkorg_files_from_list($items);
}

/**
 * Vidarebefordra. Fält: thread, message (mejl-id i ärendet), to, cc, subject, body (egen text), send_key.
 * Tenant-id kommer aldrig från $p. Returnerar den sparade sända raden (som Svara).
 *
 * @param array<string, mixed> $p
 * @return array<string, mixed>
 */
function flow_inkorg_forward_send(array $p, string $author): array
{
    $tid = trim((string) ($p['thread'] ?? ''));
    $msgId = trim((string) ($p['message'] ?? ''));
    if ($tid === '' || $msgId === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    $thread = flow_inkorg_thread_one($tid); // aktuell tenant; ett annat kundföretags ärende hittas aldrig
    if (!is_array($thread) || !flow_inkorg_thread_row_allowed($thread)) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    flow_inkorg_require_thread_company($tid);
    $msg = flow_inkorg_forward_message($thread, $msgId);
    $to = trim((string) ($p['to'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Ange en giltig mottagare.');
    }
    $ccRaw = trim((string) ($p['cc'] ?? ''));
    $cc = flow_inkorg_parse_cc($ccRaw);
    if (flow_inkorg_reply_blocked($to) || array_filter($cc, 'flow_inkorg_reply_blocked') !== []) {
        throw new InvalidArgumentException('Mottagaren kan inte få vidarebefordrade mejl härifrån.');
    }
    $subject = flow_inkorg_custom_subject_clean((string) ($p['subject'] ?? ''));
    if ($subject === '') {
        $subject = flow_inkorg_forward_subject($msg);
    }
    $body = flow_inkorg_forward_body($msg, (string) ($p['body'] ?? ''));
    $files = flow_inkorg_forward_attachments($msg);

    return flow_inkorg_send_in_thread($tid, [
        'body' => $body, 'cc' => $ccRaw, 'status_after' => '', 'send_key' => (string) ($p['send_key'] ?? ''),
        'attachments' => $files, 'forward_to' => $to, 'forward_subject' => $subject, 'forward_message' => $msgId,
    ], $author);
}
