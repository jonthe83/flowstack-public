<?php

declare(strict_types=1);

/**
 * Skicka svar och nya mejl: bilagor, dubblettskydd och SES.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Bilagor från formuläret. Tester kan lägga färdiga rader i FLOW_INKORG_FILE_TEST.
 *
 * @return list<array{filename:string,content:string,content_type:string}>
 */
function flow_inkorg_posted_files(string $field = 'files'): array
{
    if (isset($GLOBALS['FLOW_INKORG_FILE_TEST']) && is_array($GLOBALS['FLOW_INKORG_FILE_TEST'])) {
        return flow_inkorg_files_from_list($GLOBALS['FLOW_INKORG_FILE_TEST']);
    }
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) {
        return [];
    }
    $bag = $_FILES[$field];
    $names = $bag['name'] ?? null;
    if (!is_array($names)) {
        $bag = [
            'name' => [$names],
            'tmp_name' => [$bag['tmp_name'] ?? ''],
            'size' => [$bag['size'] ?? 0],
            'error' => [$bag['error'] ?? UPLOAD_ERR_NO_FILE],
            'type' => [$bag['type'] ?? ''],
        ];
        $names = $bag['name'];
    }
    $items = [];
    foreach ($names as $i => $name) {
        $err = (int) ($bag['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Bilagan kunde inte läsas.');
        }
        $items[] = [
            'filename' => (string) $name,
            'tmp' => (string) ($bag['tmp_name'][$i] ?? ''),
            'content_type' => (string) ($bag['type'][$i] ?? ''),
            'uploaded' => true,
        ];
    }

    return flow_inkorg_files_from_list($items);
}

/** @param list<array<string,mixed>> $items
 *  @return list<array{filename:string,content:string,content_type:string}>
 */
function flow_inkorg_files_from_list(array $items): array
{
    $maxEach = 8 * 1024 * 1024;
    $maxTotal = 12 * 1024 * 1024;
    $out = [];
    $total = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (count($out) >= 5) {
            throw new InvalidArgumentException('Högst fem bilagor.');
        }
        $name = str_replace("\0", '', trim((string) ($item['filename'] ?? 'bilaga')));
        $name = basename(str_replace('\\', '/', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'bilaga';
        }
        $name = mb_substr($name, 0, 180);
        $raw = '';
        if (isset($item['content']) && is_string($item['content'])) {
            $raw = $item['content'];
        } elseif (!empty($item['uploaded'])) {
            $tmp = (string) ($item['tmp'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                throw new InvalidArgumentException('Bilagan kunde inte läsas.');
            }
            $raw = (string) file_get_contents($tmp);
        } else {
            continue;
        }
        $size = strlen($raw);
        if ($size < 1) {
            continue;
        }
        if ($size > $maxEach) {
            throw new InvalidArgumentException('En bilaga får vara högst 8 MB.');
        }
        $total += $size;
        if ($total > $maxTotal) {
            throw new InvalidArgumentException('Bilagorna får tillsammans vara högst 12 MB.');
        }
        $type = trim((string) ($item['content_type'] ?? ''));
        if ($type === '') {
            $type = 'application/octet-stream';
        }
        $out[] = ['filename' => $name, 'content' => $raw, 'content_type' => $type];
    }

    return $out;
}

function flow_inkorg_parse_cc(string $raw): array
{
    $cc = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $raw) ?: []), fn($x) => $x !== ''));
    foreach ($cc as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Ogiltig CC-adress.');
        }
    }
    return $cc;
}

/** Stabil nyckel för ett manuellt svar. Samma nyckel får aldrig skickas två gånger. */
function flow_inkorg_send_dedupe(string $tid, array $in, string $body, string $to): string
{
    $key = strtolower((string) preg_replace('/[^a-f0-9]/', '', (string) ($in['send_key'] ?? '')));
    if ($key !== '') {
        return substr('k:' . $key, 0, 32);
    }

    return substr('h:' . hash('sha256', $tid . "\n" . mb_strtolower($to) . "\n" . $body), 0, 32);
}

function flow_inkorg_send_seen(string $tid, string $dedupe): bool
{
    if ($tid === '' || $dedupe === '' || !function_exists('flow_store') || !function_exists('flow_ensure_inbox_sent')) {
        return false;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return false;
    }
    if (!$store instanceof FlowPdoStore) {
        return false;
    }
    $pdo = $store->pdo();
    if (!flow_pdo_tx_busy($pdo)) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_inbox_sent($pdo, $driver);
    }
    return InboxRestRepository::manualSentExists($pdo, mb_substr($tid, 0, 191), $dedupe, 'sent');
}

/** Skriver dedupe-nyckeln i en egen committad transaktion, innan ärendet stängs. */
function flow_inkorg_send_mark(string $tid, string $dedupe, string $actor): void
{
    if ($tid === '' || $dedupe === '' || !function_exists('flow_store') || !function_exists('flow_ensure_inbox_sent')) {
        return;
    }
    $store = flow_store();
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    $pdo = $store->pdo();
    if (!flow_pdo_tx_busy($pdo)) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_inbox_sent($pdo, $driver);
    }
    $write = static function () use ($pdo, $tid, $dedupe, $actor): void {
        InboxRestRepository::insertManualSent(
            $pdo,
            date('c'),
            mb_substr($tid, 0, 191),
            mb_substr($actor, 0, 191),
            $dedupe
        );
    };
    if (flow_pdo_tx_busy($pdo)) {
        $write();

        return;
    }
    flow_pdo_transaction($pdo, static function () use ($write): void {
        $write();
    });
    $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = null;
}

/**
 * Mottagaren som svarsrutan visar och som ett manuellt svar skulle gå till.
 * Tom sträng betyder att det inte finns någon kundadress.
 *
 * @param array<string, mixed> $t
 */
function flow_inkorg_reply_recipient(array $t): string
{
    $to = '';
    $manual = flow_inkorg_manual_meta($t);
    foreach (array_reverse((array) ($t['messages'] ?? [])) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        if ($to === '' && !flow_inkorg_manual_own_post($m, $manual) && function_exists('flow_inkorg_mailbox_address') && !flow_inkorg_mailbox_address($from) && filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $to = $from;
        }
    }
    if ($to === '') {
        $to = flow_inkorg_manual_to($t); // Nytt ärende: mottagaren som sattes när ärendet skapades
    }
    if (function_exists('flow_lead_send_recipient') && function_exists('flow_inkorg_thread_form_message')) {
        $resolved = flow_lead_send_recipient(flow_inkorg_thread_form_message($t), $t);
        if (is_array($resolved) && !empty($resolved['lead'])) {
            $cust = (string) ($resolved['email'] ?? '');
            if ($cust === '' || (string) ($resolved['why'] ?? '') !== '') {
                return '';
            }
            $to = $cust;
        }
    } elseif (function_exists('flow_lead_platform') && flow_lead_platform($to) !== '' && function_exists('flow_inkorg_resolve_thread_customer')) {
        $resolved = flow_inkorg_resolve_thread_customer($t);
        $cust = is_array($resolved) ? (string) ($resolved['email'] ?? '') : '';
        if ($cust !== '' && !(function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($cust))) {
            $to = $cust;
        }
    }
    if ($to !== '' && function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($to)) {
        return '';
    }
    if (function_exists('flow_inkorg_reply_blocked') && flow_inkorg_reply_blocked($to)) {
        return '';
    }

    return $to;
}

/**
 * Texten svarsrutan visar efter ett lyckat skick.
 * Redan skickad text (dedupe) skickas inte igen.
 */
function flow_inkorg_reply_sent_notice(array $row): string
{
    if (!empty($row['already_sent']) || (string) ($row['via'] ?? '') === 'duplicate') {
        return 'Redan skickat';
    }
    $to = trim((string) ($row['to'] ?? ''));
    $msg = 'Skickat till ' . ($to !== '' ? $to : 'mottagaren');
    if (!empty($row['was_closed'])) {
        $msg .= '. Ärendet var stängt';
    }

    return $msg;
}

/**
 * Skicka ett svar i ett ärende. Bara när en användare trycker Skicka.
 * Graph reply på senaste Graph-mejlet i bolagets mejlbox (trådas rätt), annars sendMail med «Re: ämne».
 * Status efter: standard Stängd (som Help Scouts «Send and close»).
 */
function flow_inkorg_send_in_thread(string $tid, array $in, string $author): array
{
    require_once dirname(__DIR__) . '/ses_outbound.php'; // laddas först när SES-svar används (inte vid varje include)
    flow_inkorg_require_thread_company($tid);
    if (empty($in['_idem_inner']) && function_exists('flow_send_once')) {
        $idemKey = hash('sha256', $tid . "\nsend\n" . trim((string) ($in['body'] ?? '')) . (trim((string) ($in['forward_to'] ?? '')) !== '' ? "\nfwd\n" . mb_strtolower(trim((string) $in['forward_to'])) : ''));
        $once = flow_send_once('inkorg-send', $idemKey, 30, static function () use ($tid, $in, $author): array {
            $in['_idem_inner'] = '1';
            return flow_inkorg_send_in_thread($tid, $in, $author);
        });
        if (is_array($once['result'] ?? null) && ($once['result'] !== [] || !empty($once['duplicate']))) {
            $result = $once['result'];
            if (!empty($once['duplicate'])) {
                $result['already_sent'] = true;
                $result['notice'] = 'Redan skickat';
            }

            return $result;
        }
        throw new RuntimeException('Kunde inte skicka.');
    }
    unset($in['_idem_inner']);
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        throw new RuntimeException('omklassning skickar inget mejl');
    }
    flow_inkorg_history_locked($tid);
    if (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid)) {
        throw new InvalidArgumentException('Importerade ärenden skickas inte.');
    }
    if (!flow_inkorg_send_enabled()) {
        throw new InvalidArgumentException('Skicka är avstängt.');
    }
    $body = trim((string) ($in['body'] ?? ''));
    if ($body === '') {
        throw new InvalidArgumentException('Skriv ett svar.');
    }
    $statusAfter = (string) ($in['status_after'] ?? 'closed');
    if ($statusAfter !== '' && !isset(flow_inkorg_statuses()[$statusAfter])) {
        throw new InvalidArgumentException('Okänd status.');
    }
    $cc = flow_inkorg_parse_cc((string) ($in['cc'] ?? ''));
    $t = null;
    foreach (flow_inkorg_threads() as $x) {
        if ($x['id'] === $tid) {
            $t = $x;
        }
    }
    if ($t === null) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $wasClosed = flow_inkorg_case_is_closed($t);
    $key = (string) preg_replace('/[^a-f0-9]/', '', (string) ($in['send_key'] ?? ''));
    if ($key !== '') {
        foreach ($t['drafts'] as $d) {
            if (($d['send_key'] ?? '') === $key && ($d['state'] ?? '') === 'sent') {
                $d['already_sent'] = true;
                $d['notice'] = 'Redan skickat';

                return $d;
            }
        }
    }
    $company = flow_inkorg_thread_company($t);
    $box = flow_graph_mailboxes()[$company] ?? '';
    // Kund ≥ 2 med kopplad M365-brevlåda: svar går från kontot som mejlet kom in på (kontoraden, aldrig POST). Annars tom: oförändrat.
    $acct = function_exists('flow_m365_thread_account') ? flow_m365_thread_account($t) : null;
    // Tråd som klassats om till ett annat bolag än kontots: kontot används inte, den gamla vägen gäller.
    if ($acct !== null && ($acct['key'] ?? '') !== $company) {
        $acct = null;
    }
    $acctOpts = $acct !== null ? ['from_account' => $acct['id']] : [];
    $box = $acct['address'] ?? $box;
    $to = '';
    $subject = '';
    $graphId = '';
    $manual = flow_inkorg_manual_meta($t);
    foreach (array_reverse((array) $t['messages']) as $m) {
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        // Nytt ärende: våra egna poster (första posten, utgående, SES-adresser) är aldrig mottagaren, även när avsändaren är en SES-adress.
        if ($to === '' && !flow_inkorg_manual_own_post($m, $manual) && !flow_inkorg_mailbox_address($from) && filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $to = $from;
        }
        if ($subject === '' && trim((string) ($m['subject'] ?? '')) !== '') {
            $subject = trim((string) $m['subject']);
        }
        if ($graphId === '' && (string) ($m['graph_id'] ?? '') !== '' && strcasecmp((string) ($m['graph_mailbox'] ?? ''), $box) === 0) {
            $graphId = (string) $m['graph_id'];
        }
    }
    if ($to === '') {
        $to = $manual['to']; // Nytt ärende: mottagaren som sattes när ärendet skapades
    }
    // Vidarebefordran (bara från inkorg.forward): mottagaren och ämnet är de användaren valde, nytt mejl och inget svar i konversationen.
    $forwardTo = trim((string) ($in['forward_to'] ?? ''));
    if ($forwardTo !== '') {
        if (!filter_var($forwardTo, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Ange en giltig mottagare.');
        }
        $to = $forwardTo;
        $graphId = '';
        $subject = trim((string) ($in['forward_subject'] ?? '')) !== '' ? trim((string) $in['forward_subject']) : 'VB: ' . $subject;
    }
    // Nytt ärende: första sändningen är ärendets första mejl (ämnet utan «Re: »). Vald SES-adress gäller alla sändningar i ärendet, kontrollerad igen mot tenanten.
    $manualFirst = $manual['first'] && $forwardTo === ''; // vidarebefordran är aldrig ärendets första utskick
    $noRe = $manualFirst || $forwardTo !== ''; // ämnet skickas som det är, utan «Re: »
    $manualFrom = '';
    if ($manual['from'] !== '') {
        $manualFrom = $manual['from'];
        $map = flow_ses_outbound_tenant_sender_map();
        if (!isset($map[$manualFrom]) || ($map[$manualFrom] !== '' && !in_array($map[$manualFrom], flow_inkorg_compose_companies(), true))) {
            throw new InvalidArgumentException('Du kan bara skicka från ditt bolags adresser.');
        }
    }
    // Leadkälla: mottagaren är kunden i leadtexten. Saknas den skickas inget.
    if ($forwardTo !== '') {
        // Vidarebefordran: kund-/leadlogiken får aldrig skriva över den valda mottagaren.
    } elseif (function_exists('flow_lead_send_recipient')) {
        $resolved = flow_lead_send_recipient(flow_inkorg_thread_form_message($t), $t);
        if (!empty($resolved['lead'])) {
            $cust = (string) ($resolved['email'] ?? '');
            if ($cust === '' || (string) ($resolved['why'] ?? '') !== '') {
                if (function_exists('flow_lead_block_log')) {
                    flow_lead_block_log('manual', (string) ($resolved['source'] ?? ''));
                }
                throw new InvalidArgumentException('Hittar ingen mottagare i ärendet.');
            }
            $to = $cust;
            $graphId = '';
        }
    } elseif (function_exists('flow_lead_platform') && flow_lead_platform($to) !== '' && function_exists('flow_inkorg_resolve_thread_customer')) {
        $resolved = flow_inkorg_resolve_thread_customer($t);
        $cust = (string) ($resolved['email'] ?? '');
        if ($cust !== '' && !(function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($cust))) {
            $to = $cust;
            $graphId = '';
        }
    }
    if (function_exists('flow_lead_source_blocked') && (flow_lead_source_blocked($to) || array_filter($cc, 'flow_lead_source_blocked'))) {
        if (function_exists('flow_lead_block_log')) {
            flow_lead_block_log('manual', flow_lead_source_id($to));
        }
        throw new InvalidArgumentException('Hittar ingen mottagare i ärendet.');
    }
    if (flow_inkorg_reply_blocked($to) || ($manual['to'] !== '' && flow_inkorg_manual_own_recipient($to))) {
        throw new InvalidArgumentException('Hittar ingen mottagare i ärendet.');
    }
    $files = [];
    foreach ((array) ($in['attachments'] ?? []) as $file) {
        if (is_array($file) && isset($file['content']) && is_string($file['content']) && $file['content'] !== '') {
            $files[] = $file;
        }
    }
    $fileNames = array_map(static fn(array $file): string => (string) ($file['filename'] ?? 'bilaga'), $files);
    $dedupe = flow_inkorg_send_dedupe($tid, $in, $body, $to);
    $already = flow_inkorg_send_seen($tid, $dedupe);
    $res = ['ok' => false, 'error' => 'ej försökt'];
    $sentSubject = $subject;
    $sentAfter = gmdate('c', time() - 5); // Nytt ärende: bara mejl i Skickat från och med nu kan vara det nyss skickade
    if ($already) {
        $res = ['ok' => true, 'via' => 'duplicate', 'from' => $box];
    } elseif ($manualFrom !== '' || !flow_graph_configured()) {
        // Kund utan Graph (eller vald SES-adress i Nytt ärende): utgående via SES med plattformens nycklar. Graph-kunder går oförändrat nedan.
        $sentSubject = $noRe || preg_match('/^(re|sv)\s*:/i', $subject) ? $subject : 'Re: ' . ($subject !== '' ? $subject : '(inget ämne)');
        [$preferred, $inReplyTo] = flow_ses_outbound_thread_refs($t);
        $res = flow_ses_outbound_send($to, $cc, $sentSubject, $body, $files, $preferred, $noRe ? '' : $inReplyTo, [
            'guard_mode' => 'manual',
            'guard_template' => 'svar',
            'guard_via' => 'manual',
            'guard_actor' => flow_inbox_sent_actor('manual', $author),
        ] + ($manualFrom !== '' ? ['from_exact' => $manualFrom] : []));
        $box = (string) ($res['from'] ?? $box); // sparad rad och Sent visar SES-adressen
    } else {
        $GLOBALS['_FLOW_GRAPH_ATTACHMENTS'] = $files;
        try {
        $kimOpts = flow_inkorg_kim_sender_opts($tid, $company);
        if ($graphId !== '' && $kimOpts === []) {
            $res = flow_graph_reply($company, $graphId, $to, $cc, $body, [
                // Kompositörens kopia är hela listan. Tom lista tar bort trådens gamla Cc.
                'strip_cc' => true,
                'guard_mode' => 'manual',
                'guard_template' => 'svar',
                'guard_via' => 'manual',
                'guard_actor' => flow_inbox_sent_actor('manual', $author),
            ] + $acctOpts);
        }
        if (empty($res['ok']) && empty($res['transport'])) {
            $sentSubject = $noRe || preg_match('/^(re|sv)\s*:/i', $subject) ? $subject : 'Re: ' . ($subject !== '' ? $subject : '(inget ämne)');
            $res = flow_graph_send($company, $to, $sentSubject, $body, $cc, [
                'guard_mode' => 'manual',
                'guard_template' => 'svar',
                'guard_via' => 'manual',
                'guard_actor' => flow_inbox_sent_actor('manual', $author),
            ] + $kimOpts + $acctOpts);
        }
        } finally {
            unset($GLOBALS['_FLOW_GRAPH_ATTACHMENTS']);
        }
    }
    if (empty($res['ok']) && function_exists('flow_demo_open_cap_refused') && flow_demo_open_cap_refused((string) ($res['error'] ?? ''))) {
        throw new InvalidArgumentException((string) $res['error']); // demons mejltak: meningen visas, inte 500
    }
    if (empty($res['ok'])) {
        throw new RuntimeException('Kunde inte skicka: ' . (string) ($res['error'] ?? 'okänt fel'));
    }
    $loggedFrom = trim((string) ($res['from'] ?? ''));
    if (function_exists('flow_inbox_sent_record')) {
        $sentExtra = [
            'from' => $loggedFrom !== '' ? $loggedFrom : $box,
            'idem' => $dedupe,
        ];
        if (function_exists('flow_inbox_sent_mail_snapshot')) {
            $sentExtra['snapshot'] = flow_inbox_sent_mail_snapshot($to, $sentSubject, $body);
        }
        flow_inbox_sent_record($tid, 'manual', flow_inbox_sent_actor('manual', $author), $forwardTo !== '' ? 'vidarebefordran' : 'svar', $sentExtra);
    }
    if (!$already) {
        flow_inkorg_send_mark($tid, $dedupe, flow_inbox_sent_actor('manual', $author));
        $afterSend = $GLOBALS['_FLOW_INKORG_AFTER_SEND'] ?? null;
        if ($afterSend instanceof Closure) {
            $afterSend();
        }
    }
    $entry = [
        'id' => 'd-' . bin2hex(random_bytes(6)), 'kind' => 'reply', 'body' => mb_substr($body, 0, 20000), 'cc' => $cc,
        'status_after' => $statusAfter, 'author' => $author, 'source' => 'manual', 'state' => 'sent', 'sent' => true,
        'to' => $to, 'from' => $box, 'via' => (string) ($res['via'] ?? 'graph'), 'send_key' => $key,
        'created_at' => date('c'), 'sent_at' => date('c'), 'for_message' => '', 'files' => $fileNames,
    ];
    if ($forwardTo !== '') {
        $entry += ['forward' => true, 'fwd_message' => (string) ($in['forward_message'] ?? ''), 'subject' => $sentSubject];
    }
    $replace = (string) ($in['replace'] ?? '');
    $parkUntil = array_key_exists('park_until', $in) ? trim((string) $in['park_until']) : null;
    // Nytt ärende: kundens svar ska hamna i samma ärende. Graph-konversationen bindas till tråden (som flow_outbound_record).
    $conv = $manualFirst && !$already && (string) ($res['via'] ?? '') === 'graph' ? flow_inkorg_sent_conversation_safe($box, $sentSubject, $to, $sentAfter) : '';
    if ($conv !== '' && function_exists('flow_graph_state_update')) {
        flow_graph_state_update(function (array &$d) use ($conv, $tid) {
            if (isset($d['conv'][$conv])) {
                return false; // en befintlig bindning skrivs aldrig över
            }
            $d['conv'][$conv] = $tid;
            return true;
        });
    }
    if ($manualFirst && !$already && (string) ($res['via'] ?? '') === 'ses') {
        flow_inkorg_manual_record_sent($tid, $company, $res, $to, $sentSubject, $body); // före trådskrivningen: statusen nedan gäller sist
    }
    flow_inkorg_thread_write($tid, function (array $x) use ($entry, $statusAfter, $replace, $parkUntil, $manualFirst, $already) {
        if ($manualFirst && !$already) {
            unset($x['manual_first']);
        }
        $drafts = array_values(array_filter((array) ($x['drafts'] ?? []), fn($d) => $replace === '' || ($d['id'] ?? '') !== $replace || in_array($d['state'] ?? '', ['sent', 'approved'], true)));
        $known = false;
        $mark = (string) ($entry['send_key'] ?? '');
        if ($mark !== '') {
            foreach ($drafts as $d) {
                if (($d['send_key'] ?? '') === $mark && ($d['state'] ?? '') === 'sent') {
                    $known = true;
                    $entry = $d;
                }
            }
        }
        if (!$known) {
            $drafts[] = $entry;
        }
        $x['drafts'] = $drafts;
        if ($statusAfter !== '') {
            $x['status'] = $statusAfter;
        }
        if ($statusAfter === 'waiting_supplier' && $parkUntil !== null && $parkUntil !== '') {
            $x['park_until'] = $parkUntil;
        } elseif (in_array($statusAfter, ['open', 'closed'], true)) {
            unset($x['park_until'], $x['waiting_until']);
        }
        $x['updated_at'] = date('c');
        return $x;
    });
    if (!$already && $files !== []) {
        flow_inkorg_s3_save_sent($tid, (string) $entry['id'], $files); // mejlet är skickat och raden sparad: kastar aldrig, skickar aldrig om
    }
    $entry['was_closed'] = $wasClosed;
    $entry['already_sent'] = $already;
    $entry['notice'] = flow_inkorg_reply_sent_notice($entry);

    return $entry;
}
