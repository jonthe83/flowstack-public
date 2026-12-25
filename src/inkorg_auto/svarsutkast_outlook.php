<?php

declare(strict_types=1);

/**
 * Svarsutkast i säljarens Utkast i Outlook när en lead har frågor (Jonathan 8 dec 2026).
 *
 * Skapar bara ett UTKAST via Graph (createReply + PATCH, annars nytt utkast). Inget skickas, inget skrivs till
 * quote_outbox, offert_logg eller skickat-räkning. Alla Graph-anrop går genom flow_svarsutkast_api som bara
 * släpper igenom fyra former (skapa utkast, createReply, PATCH av utkast, sökning på internetMessageId).
 * Bara aktuell tenants Graph (flow_graph_api) och personer. Testet svarsutkast_outlook_test.php spärrar källtexten.
 */

/**
 * Mail.ReadWrite i appens token (claim roles). Skriver aldrig ut token eller claims.
 * $cachedOnly: bara cachad token (ingen nätuppslagning); saknas den blir ok null.
 *
 * @return array{ok: bool|null, why: string, error?: true} error: ingen token alls (till skillnad från en token som saknar rollen)
 */
function flow_svarsutkast_roles_ok(bool $cachedOnly = false): array
{
    $roles = $GLOBALS['_FLOW_SVARSUTKAST_ROLES'] ?? null; // testkrok: lista med roller
    if (!is_array($roles)) {
        static $memo = [];
        $t = $cachedOnly ? (function_exists('flow_graph_token_cached') ? flow_graph_token_cached() : null) : (function_exists('flow_graph_token') ? flow_graph_token() : null);
        if ($t === null && $cachedOnly) {
            return ['ok' => null, 'why' => 'ingen cachad token'];
        }
        if ($t === null) {
            return ['ok' => false, 'why' => 'ingen token (tillfälligt fel)', 'error' => true]; // stänger, memoiseras inte; grinden ger why error
        } else {
            // Per tenant och token: en ny token eller annan tenant får aldrig någon annans svar.
            $key = (function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1) . '|' . hash('sha256', $t);
            $memo[$key] ??= flow_svarsutkast_token_roles($t);
            $roles = $memo[$key];
        }
    }

    return in_array('Mail.ReadWrite', $roles, true)
        ? ['ok' => true, 'why' => '']
        : ['ok' => false, 'why' => 'token saknar Mail.ReadWrite'];
}

/** Roller ur JWT-payload (base64url, ingen verifiering). Trasig eller saknad token ger tom lista (stänger). @return list<string> */
function flow_svarsutkast_token_roles(?string $token): array
{
    $seg = is_string($token) ? explode('.', $token) : [];
    if (count($seg) !== 3 || $seg[1] === '') {
        return [];
    }
    $b64 = strtr($seg[1], '-_', '+/');
    $json = base64_decode($b64 . str_repeat('=', (4 - strlen($b64) % 4) % 4), true);
    $claims = is_string($json) ? json_decode($json, true) : null;

    return is_array($claims) && is_array($claims['roles'] ?? null) ? array_values(array_filter($claims['roles'], 'is_string')) : [];
}

/**
 * Enda vägen till Graph för svarsutkast. Släpper bara igenom: skapa utkast (POST messages), createReply,
 * PATCH av ett utkast och sökning (GET messages?$filter=…). Allt annat avvisas utan anrop.
 *
 * @param array<string, mixed>|null $body
 * @return array{code: int, body: array<string, mixed>}
 */
function flow_svarsutkast_api(string $method, string $path, ?array $body = null): array
{
    $m = strtoupper($method);
    $ok = ($m === 'POST' && preg_match('~^users/[\w%=.\-]+/messages(/[\w%=.\-]+/createReply)?\z~', $path) === 1)
        || ($m === 'PATCH' && preg_match('~^users/[\w%=.\-]+/messages/[\w%=.\-]+\z~', $path) === 1)
        || ($m === 'GET' && preg_match('~^users/[\w%=.\-]+/messages\?\$filter=~', $path) === 1);
    // Inga ../.-segment (inte heller URL-kodade): sökvägen får inte kunna lämna de tillåtna formerna.
    if (!$ok || preg_match('~(^|/)\.\.?(/|\?|\z)~', rawurldecode($path)) === 1) {
        return ['code' => 0, 'body' => ['error' => ['message' => 'avvisad av svarsutkast']]];
    }

    return flow_graph_api($m, $path, $body);
}

/** Trådanteckning (testkrok $GLOBALS['_FLOW_SVARSUTKAST_NOTE'] ersätter flow_auto_note). */
function flow_svarsutkast_note(string $tid, string $text): void
{
    $h = $GLOBALS['_FLOW_SVARSUTKAST_NOTE'] ?? null;
    is_callable($h) ? $h($tid, $text) : flow_auto_note($tid, $text);
}

/** Brödtext (ren text) till HTML för utkastet. */
function flow_svarsutkast_html(string $text): string
{
    return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
}

/** Vår text före citatet; är citatet ett HTML-dokument läggs texten direkt efter <body…>. */
function flow_svarsutkast_join(string $html, string $quoted): string
{
    if ($quoted === '') {
        return $html;
    }
    if (preg_match('~<body[^>]*>~i', $quoted, $m, PREG_OFFSET_CAPTURE) === 1) {
        $at = $m[0][1] + strlen($m[0][0]);

        return substr($quoted, 0, $at) . $html . '<br><br>' . substr($quoted, $at);
    }

    return $html . '<br><br>' . $quoted;
}

/** Originalets id i säljarens brevlåda, eller '' när det inte finns där. */
function flow_svarsutkast_original_id(array $msg, string $mailbox): string
{
    $gid = trim((string) ($msg['graph_id'] ?? ''));
    if ($gid !== '' && mb_strtolower(trim((string) ($msg['graph_mailbox'] ?? ''))) === $mailbox) {
        return $gid;
    }
    $imid = trim((string) ($msg['internet_message_id'] ?? $msg['message_id'] ?? ''));
    if ($imid === '') {
        return '';
    }
    if ($imid[0] !== '<') {
        $imid = '<' . $imid . '>';
    }
    $q = 'users/' . rawurlencode($mailbox) . '/messages?$filter=' . rawurlencode("internetMessageId eq '" . str_replace("'", "''", $imid) . "'") . '&$select=id';
    $r = flow_svarsutkast_api('GET', $q);

    return (int) $r['code'] === 200 ? (string) ($r['body']['value'][0]['id'] ?? '') : '';
}

/** Kan ett skrivanrop ha skapat ett utkast? 2xx, 5xx eller transportfel/timeout efter skickad begäran (inte spärrat, inte «ej konfigurerat»). */
function flow_svarsutkast_maybe_written(array $r): bool
{
    $c = (int) ($r['code'] ?? 0);
    if ($c === 0) {
        // Spärrat, uppskjutet (drain/budget), isoleringens avslag och anslutningsfel (errno 6/7) har inte skickat något.
        $paused = function_exists('flow_graph_http_pause') && flow_graph_http_pause($r) !== '';
        if (!empty($r['blocked']) || !empty($r['deferred']) || $paused || !empty($r['refused']) || in_array((int) ($r['curl_errno'] ?? 0), [6, 7], true)) {
            return false;
        }

        return !empty($r['transport']) || (int) ($r['curl_errno'] ?? 0) > 0;
    }

    return ($c >= 200 && $c < 300) || $c >= 500;
}

/**
 * Kund ≥ 2: är grinden öppen för exakt denna brevlåda? Grindens enda anropsställe (tenanten är alltid den aktuella kontexten, aldrig från anroparen).
 * Kund 1 når aldrig grinden (false).
 */
function flow_svarsutkast_gate_open(string $mailbox): bool
{
    $tenant = flow_tenant_config_tenant();
    if ($tenant <= 1) {
        return false;
    }
    require_once dirname(__DIR__) . '/mail_accounts/DraftsGate.php';

    return flow_mail_drafts_gate($tenant, $mailbox)['ok'];
}

/**
 * @param array<string, mixed> $msg inkorgsmeddelandet (graph_id, graph_mailbox, internet_message_id)
 * Kund ≥ 2: create prövar själv flow_svarsutkast_gate_open för brevlådan; öppen grind ersätter person- och roles-kontrollen (delade brevlådor finns inte bland personerna),
 * stängd grind ger fel utan Graph-anrop. En anropare kan inte påstå att grinden är öppen. Kund 1: person- och roles-kontrollen som förut.
 * @return array{ok: bool, id?: string, via?: string, error?: string, wrote?: bool}
 *   wrote = ett Graph-skrivanrop har gjorts (ett utkast kan finnas), även om det misslyckades
 */
function flow_svarsutkast_create(array $msg, string $mailbox, string $body, string $to, string $subject, bool &$writeStarted = false): array
{
    $gated = flow_tenant_config_tenant() > 1;
    $mailbox = $gated ? strtolower(trim($mailbox)) : (function_exists('mb_strtolower') ? mb_strtolower(trim($mailbox)) : strtolower(trim($mailbox)));
    if ($mailbox === '') {
        return ['ok' => false, 'error' => 'säljare saknas'];
    }
    if ($gated && !flow_svarsutkast_gate_open($mailbox)) {
        return ['ok' => false, 'error' => 'grinden för svarsutkast är stängd för brevlådan'];
    }
    $to = trim($to);
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'kundens adress saknas'];
    }
    // Brevlådan måste vara en person i aktuell tenant (flow_people är per tenant): aldrig en annan kunds brevlåda.
    if (!$gated && !isset(flow_gp_staff_emails()[$mailbox])) {
        return ['ok' => false, 'error' => 'brevlådan finns inte bland kundens personer'];
    }
    if (!$gated) { // kund ≥ 2: grinden har prövat rollen (och RBAC-konton är stängda där)
        $roles = flow_svarsutkast_roles_ok();
        if (!$roles['ok']) {
            return ['ok' => false, 'error' => $roles['why']];
        }
    }
    $html = flow_svarsutkast_html($body);
    $mbx = 'users/' . rawurlencode($mailbox) . '/messages';
    $orig = flow_svarsutkast_original_id($msg, $mailbox);
    if ($orig !== '') {
        // Mottagaren sätts redan i createReply så att inget utkast någonsin ligger adresserat till originalets avsändare.
        $writeStarted = true;
        $r = flow_svarsutkast_api('POST', $mbx . '/' . rawurlencode($orig) . '/createReply', [
            'message' => ['toRecipients' => flow_graph_recips([$to]), 'ccRecipients' => [], 'bccRecipients' => []],
            'comment' => '',
        ]);
        $nid = (string) ($r['body']['id'] ?? '');
        if ((int) $r['code'] === 201 && $nid !== '') {
            $quoted = (string) ($r['body']['body']['content'] ?? '');
            $p = flow_svarsutkast_api('PATCH', $mbx . '/' . rawurlencode($nid), [
                'body' => ['contentType' => 'HTML', 'content' => flow_svarsutkast_join($html, $quoted)],
                'toRecipients' => flow_graph_recips([$to]),
                'ccRecipients' => [],
                'bccRecipients' => [],
            ]);
            if ((int) $p['code'] === 200) {
                return ['ok' => true, 'id' => $nid, 'via' => 'reply'];
            }

            // Inget raderas. Mottagaren är redan kunden, men texten kan saknas.
            return ['ok' => false, 'wrote' => true, 'error' => 'graph ' . (int) $p['code'] . ' vid ifyllning: utkastet i Utkast är ofullständigt (mottagaren är kunden, inget skickas)'];
        }
        $c = (int) $r['code'];
        // 2xx utan id, 5xx och transportfel efter skickad begäran: ett utkast kan finnas, inget andra POST.
        if (flow_svarsutkast_maybe_written($r)) {
            return ['ok' => false, 'wrote' => true, 'error' => 'graph ' . $c . ' vid createReply (ett utkast kan ligga i Utkast)'];
        }
        // 403/404 (originalet finns inte eller får inte läsas) har inte skrivit något: gå vidare till nytt utkast.
        if ($c >= 400 && $c !== 403 && $c !== 404) {
            return ['ok' => false, 'wrote' => false, 'error' => 'graph ' . $c . ' vid createReply'];
        }
    }
    $writeStarted = true;
    $d = flow_svarsutkast_api('POST', $mbx, flow_gp_message($to, $subject, $html, []));
    $id = (string) ($d['body']['id'] ?? '');

    return (int) $d['code'] === 201 && $id !== ''
        ? ['ok' => true, 'id' => $id, 'via' => 'new']
        : ['ok' => false, 'wrote' => flow_svarsutkast_maybe_written($d), 'error' => 'graph ' . (int) $d['code']];
}

/**
 * Anropas från flow_auto_hold_questions. Lägger utkastet i säljarens Outlook och skriver trådanteckningen.
 * Idempotent per tenant + tråd + meddelande (trådfältet svarsutkast, "påbörjat" sätts före Graph-anropet).
 * Känd begränsning: ingen radlåsning. Två samtidiga tick kan i värsta fall ge ett dubblettutkast
 * (alltid adresserat till kunden, inget skickas).
 * Ett NYTT mejl från samma kund med en ny fråga ger ett nytt utkast (nytt meddelande-id): det är avsett.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param string $mailbox säljarens brevlåda från QuoteEngine (samma som utskicket, inkl. Kim-tråd)
 */
function flow_svarsutkast_for_hold(array $thread, array $msg, string $body, string $to, string $mailbox, array $lead = [], bool $dry = false): void
{
    // Får aldrig kasta: ett fel här får inte stoppa frågehållningen.
    try {
        flow_svarsutkast_for_hold_run($thread, $msg, $body, $to, $mailbox, $lead, $dry);
    } catch (Throwable) {
    }
}

/** @see flow_svarsutkast_for_hold */
function flow_svarsutkast_for_hold_run(array $thread, array $msg, string $body, string $to, string $mailbox, array $lead, bool $dry): void
{
    $tid = (string) ($thread['id'] ?? '');
    $mid = (string) ($msg['id'] ?? '');
    if ($dry || $tid === '' || $mid === '' || trim($body) === '') {
        return;
    }
    // Ingen automatik under omklassning (som flow_graph_reply).
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return;
    }
    // Ej live-transport: tyst avbrott. Graph ej kopplat för tenanten: en anteckning (dubblettskyddad), ingen logg per lead.
    if (function_exists('flow_inbox_transport_mode') && flow_inbox_transport_mode() !== 'live') {
        return;
    }
    if (function_exists('flow_graph_configured') && !flow_graph_configured() && !isset($GLOBALS['_FLOW_GRAPH_HTTP'])) {
        // Anteckningen är flows (kund 1). Kund ≥ 2 utan koppling får ingen anteckning: ingen flow-text i andras trådar.
        flow_tenant_config_tenant() === 1 && flow_svarsutkast_note($tid, 'Graph är inte kopplat – svara manuellt.');

        return;
    }
    // Kund ≥ 2: bara när grinden är öppen (kopplad brevlåda, utkast på, Mail.ReadWrite). Efter transportläge, omklassning och Graph-konfiguration (grinden kan ge HTTP), före testleadkollen. Tyst retur. Kund 1 oförändrad.
    if (flow_tenant_config_tenant() > 1) {
        $mailbox = strtolower(trim($mailbox)); // samma normalisering som create (och grinden)
        if (!flow_svarsutkast_gate_open($mailbox)) {
            return; // tyst: ingen markering i tråden när grinden är stängd (create prövar grinden en gång till)
        }
    }
    // Testlead: som flow_graph_reply, aldrig ett utkast till en adress som ett testlead inte får nå.
    if (function_exists('flow_test_lead_take_mail') && !empty(flow_test_lead_take_mail($to, [], ['lead' => $lead, 'email' => (string) ($lead['email'] ?? $to)])['block_to'])) {
        return;
    }
    $fail = static function (string $why) use ($tid): void {
        try {
            $why = flow_log_mask_text($why);
            flow_log_app_error('svarsutkast', $why, ['level' => 'warning', 'ref' => $tid, 'skip_request' => true]);
            flow_svarsutkast_note($tid, 'Svarsutkast kunde inte läggas i Outlook: ' . $why . '. Svara manuellt.');
        } catch (Throwable) {
            // for_hold får aldrig kasta.
        }
    };
    $saved = false;
    $claimed = false;
    $writeStarted = false;
    try {
        // Färsk tråd och markering före Graph-anropet: två anrop ger aldrig två utkast.
        flow_inkorg_thread_write($tid, static function (array $t) use ($mid, &$claimed): array {
            if (!isset($t['svarsutkast'][$mid])) {
                $t['svarsutkast'][$mid] = ['started' => date('c')];
                $claimed = true;
            }

            return $t;
        });
        if (!$claimed) {
            $have = (array) (flow_inkorg_thread_meta($tid)['svarsutkast'][$mid] ?? []);
            if (empty($have['id']) && empty($have['noted'])) {
                $marked = false;
                flow_inkorg_thread_write($tid, static function (array $t) use ($mid, &$marked): array {
                    if (isset($t['svarsutkast'][$mid])) {
                        $t['svarsutkast'][$mid]['noted'] = true;
                        $marked = true;
                    }

                    return $t;
                });
                $marked && flow_svarsutkast_note($tid, 'Svarsutkast: ett tidigare försök är påbörjat utan bekräftat utkast. Kontrollera Utkast i Outlook. Inget nytt utkast skapas.');
            }

            return;
        }
        $subject = (string) ($msg['subject'] ?? '');
        $res = flow_svarsutkast_create($msg, $mailbox, $body, $to, preg_match('/^(re|sv):/i', $subject) === 1 ? $subject : 'Re: ' . $subject, $writeStarted);
        $save = static function (array $entry) use ($tid, $mid): void {
            flow_inkorg_thread_write($tid, static function (array $t) use ($mid, $entry): array {
                if ($entry === []) {
                    unset($t['svarsutkast'][$mid]);
                    if (($t['svarsutkast'] ?? null) === []) {
                        unset($t['svarsutkast']);
                    }
                } else {
                    $t['svarsutkast'][$mid] = $entry;
                }

                return $t;
            });
        };
        if (empty($res['ok'])) {
            // Inget skrivanrop gjordes: släpp markeringen. Annars ligger den kvar så att inget nytt utkast skapas.
            $save(empty($res['wrote']) ? [] : ['started' => date('c'), 'error' => 'graph']);
            $fail((string) ($res['error'] ?? 'okänt fel'));

            return;
        }
        $save(['id' => (string) $res['id'], 'via' => (string) $res['via'], 'at' => date('c')]);
        $saved = true;
        flow_svarsutkast_note($tid, 'Svarsutkast lagt i säljarens Utkast i Outlook');
    } catch (Throwable $e) {
        if ($saved) {
            return; // utkastet och id är sparade: anteckningen som kastade ger varken felanteckning eller släppt markering
        }
        // Undantag före något skrivanrop: släpp markeringen så att ett nytt försök är möjligt.
        if (!$writeStarted && !empty($claimed)) {
            try {
                flow_inkorg_thread_write($tid, static function (array $t) use ($mid): array {
                    unset($t['svarsutkast'][$mid]);
                    if (($t['svarsutkast'] ?? null) === []) {
                        unset($t['svarsutkast']);
                    }

                    return $t;
                });
            } catch (Throwable) {
            }
        }
        $fail('fel ' . get_class($e));
    }
}
