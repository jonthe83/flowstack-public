<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skräppost: mejl från brevlådans skräppostmapp (Outlook junkemail, Gmail SPAM) och trådar som en person flyttat dit.
 *
 * Tråden har status 'spam' OCH är dold (deleted_at). Därför hoppar varje arbetslista, räknare, påminnelse och automatik
 * redan över den, utan egna undantag. Papperskorgens vyer (Klart, Skräp, Historik) utesluter den med samma villkor.
 * Mejl från mappen märks dessutom junk=1: de skapar ingen kontakt, inget lead och matchas aldrig på avsändaradress.
 * Skilj från vyn «Skräp», som är Flowstacks egen klassning av vanliga mejl.
 */

/** Mejl som hämtats ur skräppostmappen och inte släppts till Inkorgen. */
function flow_inkorg_junk_message(array $msg): bool
{
    return !empty($msg['junk']);
}

/** @param array<string, mixed> $t */
function flow_inkorg_junk_meta(array $t, string $by): array
{
    $t['status'] = 'spam';
    $t['deleted_at'] = date('c');
    $t['deleted_by'] = $by;
    $t['updated_at'] = date('c');
    unset($t['park_until'], $t['waiting_until']);

    return $t;
}

/**
 * Lagrar ett mejl ur skräppostmappen tyst. Anropas av flow_inkorg_ingest med det färdigbyggda mejlet.
 * Trådens status skrivs före mejlet: avbryts det däremellan finns aldrig ett skräppostmejl i en öppen tråd.
 *
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_junk_store(array $msg, string $tid, string $company): array
{
    $msg['junk'] = 1;
    $msg['no_auto'] = true;
    $msg['thread_id'] = $tid;
    $msg['labels'] = ['type' => 'Skräp', 'intent' => 'skrap', 'priority' => 3, 'action' => '', 'offer' => '', 'reason' => 'Låg i brevlådans skräppostmapp', 'source' => 'skrappost'];
    flow_inkorg_thread_write($tid, static function (array $t) use ($company, $msg): array {
        $t['created_at'] = $t['created_at'] ?? date('c');
        $t['no_auto'] = true;
        $t['tags'] = (array) ($t['tags'] ?? []);
        if (in_array($company, flow_company_scan_ids(), true)) {
            $t['company'] = $company;
        }
        $t = flow_inkorg_junk_meta($t, 'skrappost');
        $t['updated_at'] = (string) $msg['received_at'];

        return $t;
    });
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        $store->upsertMessage((string) $msg['id'], $msg);
    } else {
        flow_inkorg_locked('messages', static function (?array $d) use ($msg): array {
            $d = $d ?? ['messages' => []];
            $d['messages'][] = $msg;

            return [true, $d];
        });
    }

    return ['ok' => true, 'duplicate' => false, 'junk' => true, 'id' => $msg['id'], 'thread_id' => $tid, 'labels' => $msg['labels']];
}

/** Nytt Graph-id efter flytt mellan mappar (Outlook byter id), så att bilagor och nästa flytt hittar mejlet. */
function flow_inkorg_junk_graph_ref(string $msgId, string $graphId): void
{
    if ($msgId === '' || $graphId === '') {
        return;
    }
    flow_inkorg_update($msgId, static function (array $m) use ($graphId): array {
        $m['graph_id'] = $graphId;
        foreach ((array) ($m['attachments'] ?? []) as $i => $a) {
            if (is_array($a) && isset($a['graph_message_id'])) {
                $m['attachments'][$i]['graph_message_id'] = $graphId;
            }
        }

        return $m;
    });
}

/**
 * Tråden till Inkorgen. Automatiken är kvar avstängd (no_auto): ett mejl ur skräpposten ger aldrig auto-offert eller utkast.
 *
 * @param list<array<string, mixed>> $msgs trådens mejl
 */
function flow_inkorg_junk_release(string $tid, array $msgs): void
{
    $fresh = [];
    foreach ($msgs as $m) {
        if (!is_array($m) || !flow_inkorg_junk_message($m)) {
            continue;
        }
        $row = flow_inkorg_update((string) $m['id'], static function (array $x): array {
            unset($x['junk']);
            $x['source'] = str_replace('graph-skrappost-', 'graph-', (string) ($x['source'] ?? '')); // vanlig källa från och med nu
            $x['labels'] = ['type' => 'Oklassad', 'offer' => '', 'reason' => 'Flyttat från Skräppost']; // tom typ räknas som Skräp i listan

            return $x;
        });
        if (is_array($row)) {
            $fresh[] = $row;
        }
    }
    flow_inkorg_thread_write($tid, static function (array $t): array {
        $t['status'] = 'open';
        $t['reopened_at'] = $t['updated_at'] = date('c');
        unset($t['deleted_at'], $t['deleted_by']);

        return $t;
    });
    foreach ($fresh as $row) {
        // Nu är det ett vanligt mejl: kund och kontakt sätts som vid ett vanligt intag.
        flow_inkorg_thread_on_message($row);
        try {
            flow_inkorg_contact_from_message($row);
        } catch (Throwable) {
            // Kontakten är en bonus; tråden är redan flyttad.
        }
        $conv = trim((string) ($row['graph_conversation_id'] ?? ''));
        if ($conv !== '' && function_exists('flow_graph_state_update')) {
            flow_graph_state_update(static function (array &$d) use ($conv, $tid): bool {
                if (trim((string) ($d['conv'][$conv] ?? '')) === '') {
                    $d['conv'][$conv] = $tid; // kundens nästa svar hamnar i samma ärende
                }

                return true;
            });
        }
    }
}

/**
 * Knapparna «Inte skräppost» och «Flytta till Skräppost». Flowstack ändras först; Outlook följer med om det går.
 *
 * @return string 'moved', 'skipped' (ingen Outlook-koppling för mejlet) eller 'failed'
 */
function flow_inkorg_junk_set(string $tid, bool $junk, string $by): string
{
    if ($tid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    flow_inkorg_require_thread_company($tid);
    flow_inkorg_history_locked($tid);
    $open = flow_inkorg_thread_one($tid);
    if (!is_array($open) || (string) ($open['id'] ?? '') !== $tid) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    if (flow_inkorg_is_junk($open) === $junk) {
        throw new InvalidArgumentException($junk ? 'Ärendet ligger redan i Skräppost.' : 'Ärendet ligger inte i Skräppost.');
    }
    $msgs = array_values(array_filter((array) ($open['messages'] ?? []), 'is_array'));
    if ($junk) {
        flow_inkorg_thread_write($tid, static fn (array $t): array => flow_inkorg_junk_meta($t, $by));
    } else {
        flow_inkorg_junk_release($tid, $msgs);
    }
    try {
        return flow_inkorg_junk_graph_move($msgs, $junk ? 'junkemail' : 'inbox');
    } catch (Throwable $e) {
        flow_inkorg_junk_log('flytt i Outlook ' . $e::class);

        return 'failed';
    }
}

/**
 * Bäst möjliga flytt i Outlook. Bara inkommande mejl i kundens egna brevlådor. Aldrig i isolering eller den öppna demon.
 * Gmail: Flowstacks Google-åtkomst får inte ändra etiketter (src/mail_google/dwd.php), så där ändras bara Flowstack.
 * shortcut: högst 5 mejl per tråd och stopp vid första felet; kör i ett tickjobb om långa trådar ska flyttas helt.
 *
 * @param list<array<string, mixed>> $msgs
 */
function flow_inkorg_junk_graph_move(array $msgs, string $folder): string
{
    $fake = isset($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!function_exists('flow_graph_api') || !flow_graph_configured()
        || (!$fake && function_exists('flow_isolation_active') && flow_isolation_active())
        || (function_exists('flow_demo_open_active') && flow_demo_open_active())) {
        return 'skipped';
    }
    $boxes = array_map(static fn ($b): string => mb_strtolower((string) $b), flow_graph_poll_mailboxes());
    $todo = [];
    foreach (array_reverse($msgs) as $m) {
        $box = mb_strtolower(trim((string) ($m['graph_mailbox'] ?? '')));
        if (trim((string) ($m['graph_id'] ?? '')) !== '' && $box !== '' && in_array($box, $boxes, true)
            && !str_starts_with((string) ($m['source'] ?? ''), 'outbound')) {
            $todo[] = [(string) $m['id'], $box, (string) $m['graph_id']];
        }
    }
    if ($todo === []) {
        return 'skipped';
    }

    return flow_inkorg_attachment_external(static function () use ($todo, $folder): string {
        foreach (array_slice($todo, 0, 5) as [$id, $box, $graphId]) {
            $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($graphId) . '/move', ['destinationId' => $folder]);
            if (!in_array((int) ($r['code'] ?? 0), [200, 201], true)) {
                flow_inkorg_junk_log('flytt i Outlook http ' . (int) ($r['code'] ?? 0));

                return 'failed';
            }
            flow_inkorg_junk_graph_ref($id, trim((string) ($r['body']['id'] ?? '')));
        }

        return 'moved';
    });
}

/** Bara teknisk text, aldrig adress eller ämne. */
function flow_inkorg_junk_log(string $line): void
{
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'Skräppost: ' . $line, ['level' => 'info', 'no_webhook' => true, 'dedupe_seconds' => 3600]);
    }
}

/**
 * Läsvyn för ett ärende i Skräppost: ren text, hela avsändaradressen, inga klickbara länkar, inga bilder och inga bilagor.
 * Inget svarsfält, ingen offert och inget kundkort. Enda åtgärden är att flytta till Inkorgen.
 *
 * @param array<string, mixed> $open
 * @param string $post formulärets adress, redan escapad
 * @param string $fields csrf och vy, färdig HTML
 */
function flow_inkorg_junk_html(array $open, string $post, string $fields, string $back, string $flash): string
{
    $tid = (string) $open['id'];
    $msgs = array_values(array_filter((array) ($open['messages'] ?? []), static fn ($m): bool => is_array($m) && empty($m['internal_note'])));
    $last = $msgs === [] ? [] : $msgs[array_key_last($msgs)];
    $subject = trim((string) ($last['subject'] ?? '')) ?: '(ingen rubrik)';
    $h = '<div class="ix-cmain ix-junk" data-ix-junk="' . e($tid) . '">'
        . '<a class="ix-back ordrar-back" href="' . $back . '">← Tillbaka</a>'
        . ($flash !== '' ? '<div class="ix-flash">' . $flash . '</div>' : '')
        . '<section class="ix-junk-warn" role="note" aria-label="Varning för skräppost">'
        . '<svg class="ix-junk-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 2.5 20h19z"/><path d="M12 10v4M12 17h.01"/></svg>'
        . '<div class="ix-junk-warnt"><strong>Det här mejlet ligger i Skräppost</strong>'
        . '<p>Klicka inte på länkar och lämna inte ut uppgifter om du inte känner avsändaren. Länkar, bilder och bilagor är avstängda här.</p></div>'
        . '<form method="post" action="' . $post . '" class="ix-junk-form" onsubmit="if (this.getAttribute(\'data-busy\')===\'1\') { return false; } this.setAttribute(\'data-busy\',\'1\'); return true;">' . $fields
        . '<input type="hidden" name="action" value="inkorg.not_junk"><input type="hidden" name="thread" value="' . e($tid) . '">'
        . '<button class="chip chip-primary ix-junk-btn" type="submit">Inte skräppost (flytta till Inkorgen)</button></form>'
        . '</section>'
        . '<h1 class="ix-junk-h">' . e($subject) . '</h1>';
    foreach (array_reverse($msgs) as $m) {
        $from = trim((string) ($m['from'] ?? ''));
        $name = trim((string) ($m['from_name'] ?? ''));
        $text = trim(flow_inkorg_open_message_text_safe($m, true)['raw']);
        $h .= '<article class="ix-junk-msg"><header class="ix-junk-head"><span class="ix-junk-who"><strong>' . e($name !== '' ? $name : $from) . '</strong>'
            . '<span class="ix-junk-addr">' . e($from) . '</span></span>'
            . '<time class="ix-junk-time" datetime="' . e((string) ($m['received_at'] ?? '')) . '">' . e(date('Y-m-d H:i', strtotime((string) ($m['received_at'] ?? '')) ?: time())) . '</time></header>'
            . '<div class="ix-junk-body">' . ($text !== '' ? e($text) : '<span class="ix-junk-none">Mejlet har ingen text.</span>') . '</div></article>';
    }

    return $h . '</div>';
}
