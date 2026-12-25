<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/mail_queue/AttachmentRefs.php';
require_once __DIR__ . '/filnamn_utf8.php';
flow_deny_if_direct(__FILE__);

/**
 * Utgående systemmejl via Inkorgen (ersätter Help Scout som skrivväg, 2026-10-15).
 *
 * Det Help Scout gjorde «bakom kulisserna» (bokningsbekräftelser, fullmakter, hämtning,
 * offerter) skickas nu via Microsoft Graph från bolagets kontakt@-adress och sparas
 * som ett ärende i Inkorgen. Som Help Scouts «skapa konversation, status closed»:
 * ärendet stängs direkt och öppnas igen om kunden svarar (samma Graph-konversation).
 *
 * Help Scout skrivs aldrig till härifrån.
 */

/** Graph-bilagor (fileAttachment, base64) från systemmejlets bilageformat. */
function flow_outbound_graph_attachments(array $attachments): array
{
    $out = [];
    foreach ($attachments as $att) {
        if (!is_array($att)) {
            continue;
        }
        $b64 = trim((string) ($att['data'] ?? ''));
        if ($b64 === '' && isset($att['content']) && is_string($att['content']) && $att['content'] !== '') {
            $b64 = base64_encode($att['content']);
        }
        if ($b64 === '') {
            continue;
        }
        $row = [
            '@odata.type' => '#microsoft.graph.fileAttachment',
            'name' => flow_filnamn_utf8((string) ($att['filename'] ?? $att['fileName'] ?? 'bilaga')),
            'contentType' => (string) ($att['content_type'] ?? $att['mimeType'] ?? 'application/octet-stream'),
            'contentBytes' => $b64,
        ];
        if (!empty($att['content_id'])) {
            $row['isInline'] = true;
            $row['contentId'] = (string) $att['content_id'];
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Skickar ett nytt mejl från bolagets kontakt@ via Graph sendMail och slår upp
 * det skickade mejlet i Skickat (conversationId, Message-ID). Oberoende av Inkorgens Skicka-brytare (systemmejl gick
 * alltid förut också).
 *
 * @return array{ok: bool, error?: string, from?: string, graph_id?: string, conversation_id?: string, message_id?: string}
 */
/** Tom sträng = skicka. Annars orsaken. Gäller offert, kort svar och frågan om okänd produkt. */
function flow_outbound_seller_blocked(string $to, array $cc, array $opts): string
{
    if (empty($opts['guard_seller']) || !function_exists('flow_auto_quote_seller_guard')) {
        return '';
    }
    $msg = is_array($opts['seller_msg'] ?? null) ? $opts['seller_msg'] : [];
    $why = flow_auto_quote_seller_guard($msg, $to);
    if ($why !== '') {
        return $why;
    }
    foreach ($cc as $addr) {
        $why = flow_auto_quote_seller_guard($msg, (string) $addr);
        if ($why !== '') {
            return $why;
        }
    }
    return '';
}

function flow_outbound_graph_send(string $company, string $to, string $subject, string $body, bool $html = false, array $attachments = [], array $cc = [], array $opts = []): array
{
    // Spelas en köad rad upp har bilagorna bara referens: bygg om till bytes, annars skickas inget.
    $rebuilt = flow_mail_att_rebuild($attachments);
    if (!$rebuilt['ok']) {
        return ['ok' => false, 'error' => 'bilagan ' . $rebuilt['file'] . ' kunde inte byggas om'];
    }
    $attachments = $rebuilt['atts'];
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail($to, $cc, $opts);
        if (!empty($mail['block_to'])) {
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead'];
        }
        $cc = $mail['cc'];
        $opts = $mail['opts'];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send($to, $cc, 'outbound');
        if ($why !== '') {
            return ['ok' => false, 'error' => $why];
        }
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte'];
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('quote');
        return ['ok' => false, 'error' => 'Offert är avstängd under sammanslagning och import.'];
    }
    $blocked = flow_outbound_seller_blocked($to, $cc, $opts);
    if ($blocked !== '') {
        return ['ok' => false, 'error' => $blocked];
    }
    if (isset($GLOBALS['FLOW_GRAPH_SEND']) && is_callable($GLOBALS['FLOW_GRAPH_SEND'])) {
        return ($GLOBALS['FLOW_GRAPH_SEND'])(compact('company', 'to', 'subject', 'body', 'html', 'attachments', 'cc', 'opts'));
    }
    if (!function_exists('flow_graph_configured') || !flow_graph_configured()) {
        return ['ok' => false, 'error' => 'Microsoft 365 är inte kopplat.'];
    }
    $direct = function_exists('flow_ext_mail_part') ? flow_ext_mail_part('direct_person', $opts, $company) : null;
    $kimSend = is_array($direct); // kundens personbrevlåda är enda vägen (Flow: Kims Filial-ärende)
    if (function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live($company) && !$kimSend
        && !(($opts['guard_mode'] ?? '') === 'manual' && flow_inkorg_company_manual($company))) {
        return ['ok' => false, 'error' => 'Bolaget kan inte skicka automatiskt.'];
    }
    $box = flow_graph_mailboxes()[$company] ?? '';
    if (($box === '' && !$kimSend) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Fel mottagare eller bolag.'];
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $gate = flow_send_guard_gate('email', $to, $body, [
            'template' => (string) ($opts['guard_template'] ?? 'email'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'outbound',
            'job' => flow_mail_att_strip_job('outbound', [
                'company' => $company,
                'to' => $to,
                'subject' => $subject,
                'body' => $body,
                'html' => $html,
                'attachments' => $attachments,
                'cc' => $cc,
                'opts' => $opts,
            ]),
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
        }
    }
    try {
    if (!function_exists('flow_inbox_mail_take')) {
        $gateFile = __DIR__ . '/Inbox/Integration/Transports.php';
        if (is_file($gateFile)) {
            require_once $gateFile;
        }
    }
    if (function_exists('flow_inbox_mail_take')) {
        $taken = flow_inbox_mail_take([
            'channel' => 'graph',
            'op' => 'outbound',
            'company' => $company,
            'to' => $to,
            'subject' => $subject,
            'from' => $box,
        ]);
        if ($taken !== null) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $taken) : $taken;
        }
    }
    // Personavsändare (graph_person_mail): nytt mejl från produktägarens egen brevlåda.
    // answer_only svarar i samma konversation när Graph-id eller Message-ID finns.
    // Kundens direkta personärende (kroken direct_person) går bara från personens brevlåda, aldrig från kontakt@.
    $person = trim((string) ($opts['person_email'] ?? ''));
    if ($kimSend) {
        if ($person === '' || !function_exists('flow_gp_mail_on') || !flow_gp_mail_on()) {
            return ['ok' => false, 'error' => (string) ($direct['error'] ?? 'Personens brevlåda är inte påslagen.')];
        }
        $gpOpts = [
            'strip_cc' => !empty($opts['strip_cc']),
            'guard_seller' => !empty($opts['guard_seller']),
            'seller_msg' => is_array($opts['seller_msg'] ?? null) ? $opts['seller_msg'] : [],
        ];
        if (!empty($opts['answer_only'])) {
            $gpOpts += [
                'reply_to_graph_id' => (string) ($opts['reply_to_graph_id'] ?? ''),
                'in_reply_to' => (string) ($opts['in_reply_to'] ?? ''),
                'keep_subject' => !empty($opts['keep_subject']),
            ];
        }
        $gpSent = flow_gp_send($person, $to, $subject, $html ? $body : nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), $attachments, $cc, $gpOpts);
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $gpSent) : $gpSent;
    }
    if ($person !== '' && function_exists('flow_gp_mail_on') && flow_gp_mail_on()) {
        $gpOpts = [
            'strip_cc' => !empty($opts['strip_cc']),
            'guard_seller' => !empty($opts['guard_seller']),
            'seller_msg' => is_array($opts['seller_msg'] ?? null) ? $opts['seller_msg'] : [],
        ];
        if (!empty($opts['answer_only'])) {
            $gpOpts += [
                'reply_to_graph_id' => (string) ($opts['reply_to_graph_id'] ?? ''),
                'in_reply_to' => (string) ($opts['in_reply_to'] ?? ''),
                'keep_subject' => !empty($opts['keep_subject']),
            ];
        }
        $gpSent = flow_gp_send($person, $to, $subject, $html ? $body : nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')), $attachments, $cc, $gpOpts);
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $gpSent) : $gpSent;
    }
    $msg = [
        'subject' => $subject,
        'body' => ['contentType' => $html ? 'HTML' : 'Text', 'content' => $body],
        'toRecipients' => flow_graph_recips([$to]),
    ];
    if ($cc || !empty($opts['strip_cc'])) {
        // Tom lista när strip_cc: Graph-reply behåller annars trådens Cc.
        $msg['ccRecipients'] = flow_graph_recips($cc);
    }
    $files = flow_outbound_graph_attachments($attachments);
    if ($files) {
        $msg['attachments'] = $files;
    }
    $fromName = trim((string) ($opts['from_name'] ?? ''));
    if ($fromName !== '') {
        // Personens namn på bolagets kontakt@ («Elin, Demo Energi Huvudkontor»).
        $msg['from'] = ['emailAddress' => ['name' => $fromName, 'address' => $box]];
    }
    $ref = bin2hex(random_bytes(8));
    $msg['internetMessageHeaders'] = [flow_ext_ref_header($ref)];
    $replyId = trim((string) ($opts['reply_to_graph_id'] ?? ''));
    $irt = trim((string) ($opts['in_reply_to'] ?? ''), '<> ');
    $r = ['code' => 0];
    $replied = false;
    if ($replyId !== '') {
        // Svar i kundens tråd (Graph reply, Mail.Send räcker). Ämnet sätts av Graph (SV: …) om det inte ska behållas.
        $rm = $msg;
        if (empty($opts['keep_subject'])) {
            unset($rm['subject']);
        }
        $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($replyId) . '/reply', ['message' => $rm]);
        $pause = function_exists('flow_graph_http_pause_fail') ? flow_graph_http_pause_fail($r) : null;
        if ($pause !== null) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $pause) : $pause;
        }
        if ((int) ($r['code'] ?? 0) === 202) {
            $replied = true;
        } elseif (flow_graph_reply_uncertain($r)) {
            $fail = flow_graph_reply_uncertain_fail($r);
            if (function_exists('flow_quote_send_http_uncertain') && flow_quote_send_http_uncertain($r)) {
                $fail['uncertain'] = true;
            }

            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $fail) : $fail;
        }
    }
    if (!$replied) {
        if ($irt !== '') {
            $msg['singleValueExtendedProperties'] = [[
                'id' => 'String 0x1042',
                'value' => '<' . $irt . '>',
            ]];
        }
        $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/sendMail', ['message' => $msg, 'saveToSentItems' => true]);
        $pause = function_exists('flow_graph_http_pause_fail') ? flow_graph_http_pause_fail($r) : null;
        if ($pause !== null) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $pause) : $pause;
        }
        if ((int) ($r['code'] ?? 0) !== 202) {
            $fail = ['ok' => false, 'error' => 'graph ' . $r['code']];
            if (!empty($r['blocked'])) {
                $fail['blocked'] = true;
            }
            if (function_exists('flow_quote_send_http_uncertain') && flow_quote_send_http_uncertain($r)) {
                $fail['uncertain'] = true;
                $fail['transport'] = true;
            }

            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $fail) : $fail;
        }
    }
    $out = ['ok' => true, 'from' => $box, 'graph_id' => '', 'conversation_id' => '', 'message_id' => '', 'ref' => $ref, 'replied' => !empty($replied)];
    if (!empty($opts['skip_sent_poll'])) {
        // E-sign sätter flaggan. Övriga anrop pollar som förut.
        $out['sent_unverified'] = true;

        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    }
    // Hitta det skickade mejlet i Skickat (Mail.Read räcker) för conversationId, så kundens svar
    // hamnar i samma ärende. Saknas det blir svaret ett nytt ärende, inget går förlorat.
    $q = 'users/' . rawurlencode($box) . '/mailFolders/sentitems/messages?$top=15&$orderby=sentDateTime%20desc&$select=id,subject,conversationId,internetMessageId,internetMessageHeaders';
    $rounds = function_exists('flow_quote_drain_confirm_rounds') ? flow_quote_drain_confirm_rounds() : 4;
    for ($i = 0; $i < $rounds; $i++) {
        if ($i > 0) {
            if ((function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) || !empty($GLOBALS['_FLOW_TICK'])) {
                break;
            }
            usleep(1500000);
        }
        if (function_exists('flow_quote_drain_row_over_budget') && flow_quote_drain_row_over_budget()) {
            break;
        }
        $list = flow_graph_api('GET', $q);
        foreach ((array) ($list['body']['value'] ?? []) as $m) {
            foreach ((array) ($m['internetMessageHeaders'] ?? []) as $h) {
                if (flow_ext_ref_header_match([$h], $ref)) {
                    $out['graph_id'] = (string) ($m['id'] ?? '');
                    $out['conversation_id'] = (string) ($m['conversationId'] ?? '');
                    $out['message_id'] = trim((string) ($m['internetMessageId'] ?? ''), '<> ');
                    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
                }
            }
        }
    }
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

/** Help Scout-taggar och jobbtyp → Inkorgens etiketter (bara etiketter som finns). */
function flow_outbound_tag_ids(array $tags, string $job): array
{
    $names = array_map('strval', $tags);
    $map = (array) (flow_inkorg_settings()['product_tags'] ?? []);
    $prod = ['laddbox' => 'elbilsladdare', 'batteri' => 'batteri', 'sol' => 'solceller'][$job] ?? '';
    $ids = flow_inkorg_tag_ids_from_names($names);
    if ($prod !== '' && !empty($map[$prod])) {
        $ids[] = (string) $map[$prod];
    }
    return array_values(array_unique($ids));
}

/**
 * Värden efter @ i ett eget Message-ID och i «Skickat av». Kund 1 behåller app.example.com som förut.
 * Andra kunder får plattformens värd (platform_domain är app.example.com i config och duger inte för dem).
 */
function flow_outbound_message_host(): string
{
    return flow_tenant_param() > 1 ? 'app.example.com' : 'app.example.com';
}

/**
 * Sparar ett skickat systemmejl som ärende i Inkorgen. Status efter: Stängd (som Help Scout).
 * Graph-konversationen kopplas till ärendet, så kundens svar hamnar i samma ärende och öppnar det.
 */
function flow_outbound_record(string $company, array $sent, string $to, string $subject, string $text, array $opts = []): string
{
    $box = (string) ($sent['from'] ?? flow_inkorg_sender($company));
    $mid = (string) ($sent['message_id'] ?? '');
    if ($mid === '') {
        $mid = 'out-' . bin2hex(random_bytes(8)) . '@' . flow_outbound_message_host();
    }
    $tid = (string) ($opts['thread_id'] ?? '');
    if ($tid === '') {
        $conv = (string) ($sent['conversation_id'] ?? '');
        // Samma conversationId hos två kunder får inte dela tråd (inkorg_threads har global PK). Kund 1 oförändrad.
        $tenantScope = $conv !== '' && flow_tenant_param() > 1 ? ':t' . flow_tenant_param() : '';
        $tid = 'o-' . substr(hash('sha256', ($conv !== '' ? $conv . $tenantScope : $mid)), 0, 16);
    }
    $kind = (string) ($opts['kind'] ?? 'systemmejl');
    $cc = $opts['cc'] ?? [];
    $ccText = is_array($cc) ? implode(', ', array_map('strval', $cc)) : (string) $cc;
    $res = flow_inkorg_ingest([
        'message_id' => $mid,
        'from' => $box,
        'from_name' => (string) ($opts['from_name'] ?? flow_system_mail_from_name($company)),
        'to' => $to,
        'cc' => $ccText,
        'subject' => $subject,
        'received_at' => date('c'),
        'body_text' => $text,
        'source' => 'outbound-' . $company,
        'thread_key' => $tid,
        'graph_id' => (string) ($sent['graph_id'] ?? ''),
        'graph_conversation_id' => (string) ($sent['conversation_id'] ?? ''),
        'graph_mailbox' => $box,
        'preset_labels' => ['type' => 'Information', 'action' => 'arkivera', 'priority' => 4, 'confidence' => 100,
            'source' => 'system', 'reason' => 'Skickat av ' . flow_outbound_message_host() . ' (' . $kind . ')', 'add_tags' => [], 'needs_review' => false],
    ]);
    if (!empty($res['ok']) && empty($res['duplicate'])) {
        $tid = (string) ($res['thread_id'] ?? $tid);
        $tags = flow_outbound_tag_ids((array) ($opts['tags'] ?? []), (string) ($opts['job_type'] ?? ''));
        $close = !array_key_exists('status_after', $opts) || $opts['status_after'] === 'closed';
        flow_inkorg_thread_write($tid, function (array $t) use ($tags, $kind, $close, $opts) {
            $t['tags'] = array_values(array_unique(array_merge((array) ($t['tags'] ?? []), $tags)));
            $t['status'] = $close ? 'closed' : (string) ($opts['status_after'] ?? 'open');
            $t['outbound'] = $kind;
            $t['system_tags'] = array_values(array_map('strval', (array) ($opts['tags'] ?? [])));
            $t['updated_at'] = date('c');
            return $t;
        });
        $conv = (string) ($sent['conversation_id'] ?? '');
        if ($conv !== '' && function_exists('flow_graph_state_update')) {
            flow_graph_state_update(function (array &$d) use ($conv, $tid) {
                $d['conv'][$conv] = $tid;
                return true;
            });
        }
    }
    return $tid;
}

/**
 * Systemmejl via Inkorgen: Graph från kontakt@ + ärende (stängt).
 *
 * @return array{ok: bool, path: string, error: ?string, id: string, thread_id?: string, graph_id?: string}
 */
function flow_outbound_system_mail(array $opts, string $text, array $attachments): array
{
    $company = flow_system_mail_company($opts['company'] ?? null);
    $to = (string) $opts['to'];
    $subject = (string) $opts['subject'];
    $graphOpts = [];
    if (!empty($opts['skip_sent_poll'])) {
        $graphOpts['skip_sent_poll'] = true;
    }
    $replyGraph = trim((string) ($opts['reply_graph_id'] ?? ''));
    if ($replyGraph !== '') {
        $graphOpts['reply_to_graph_id'] = $replyGraph;
    }
    $irt = trim((string) ($opts['in_reply_to'] ?? ''));
    if ($irt !== '') {
        $graphOpts['in_reply_to'] = $irt;
    }
    $sent = flow_outbound_graph_send($company, $to, $subject, $text, false, $attachments, [], $graphOpts);
    if (empty($sent['ok'])) {
        $out = ['ok' => false, 'path' => '', 'error' => 'Inkorgen: ' . (string) ($sent['error'] ?? 'kunde inte skicka'), 'id' => ''];
        if (!empty($sent['blocked'])) {
            $out['blocked'] = true;
        }
        // Oklart utfall (Graph kan ha tagit emot mejlet) ska nå kroken, annars släpps nyckeln (fynd 4).
        // Spärrat anrop (blocked) är aldrig oklart: då stannar det i spärren, som förut.
        if (!empty($sent['uncertain']) && empty($sent['blocked'])) {
            $out['uncertain'] = true;
        }
        if (($sent['transport'] ?? null) === true && empty($sent['blocked'])) {
            $out['transport'] = true;
        }

        return $out;
    }
    $tid = trim((string) ($opts['thread_id'] ?? ''));
    try {
        $saved = flow_outbound_record($company, $sent, $to, $subject, $text . ($attachments ? "\n\n[Bilagor: " . implode(', ', array_map(fn($a) => (string) ($a['filename'] ?? 'bilaga'), $attachments)) . ']' : ''), [
            'tags' => (array) ($opts['tags'] ?? []), 'job_type' => (string) ($opts['job_type'] ?? ''),
            'kind' => (string) (($opts['tags'][0] ?? '') ?: 'systemmejl'),
            'thread_id' => trim((string) ($opts['thread_id'] ?? '')),
        ]);
        if ($saved !== '') {
            $tid = $saved;
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'Systemmejl skickat men inte sparat i Inkorgen: ' . $e->getMessage());
        }
    }
    if (function_exists('flow_inbox_sent_record')) {
        $ref = trim((string) ($sent['ref'] ?? $sent['message_id'] ?? $sent['graph_id'] ?? ''));
        $systemExtra = [
            'from' => trim((string) ($sent['from'] ?? '')),
            'idem' => 'system|' . $tid . '|' . $ref,
        ];
        if (function_exists('flow_inbox_sent_mail_snapshot')) {
            $systemExtra['snapshot'] = flow_inbox_sent_mail_snapshot($to, $subject, $text);
        }
        flow_inbox_sent_record($tid, 'auto', 'system', 'system', $systemExtra);
    }
    $out = [
        'ok' => true,
        'path' => 'inkorg',
        'error' => null,
        'id' => $tid,
        'thread_id' => $tid,
        'graph_id' => (string) ($sent['graph_id'] ?? ''),
    ];
    if (!empty($sent['sent_unverified'])) {
        $out['sent_unverified'] = true;
        $out['ref'] = (string) ($sent['ref'] ?? '');
        $out['from'] = (string) ($sent['from'] ?? '');
    }

    return $out;
}
