<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, offertfönster och hanteringen när ett meddelande kommer in.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_offer_window_day(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $ts = strtotime($raw);
    if ($ts === false || $ts <= 0) {
        return '';
    }
    try {
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d');
    } catch (Throwable) {
        return '';
    }
}

/**
 * Fönstret för «kunden har redan fått offert»: 7 dagar (Jonathan 23/11: har kunden inte fått en offert senaste veckan
 * ska den skickas). Gäller produktfönstret och taket per adress för automatiska offerter. Före: 30 dagar.
 */
function flow_auto_offer_window_days(): int
{
    return 7;
}

function flow_auto_offer_window_recent(string $raw, ?int $days = null): bool
{
    $raw = trim($raw);
    if ($raw === '') {
        return true;
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return true;
    }

    return $ts >= time() - (($days ?? flow_auto_offer_window_days()) * 86400);
}

/**
 * quote_off, blocked (samma produkt senaste 7 dagarna, flow_auto_offer_window_days) eller send.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{action:string,date:string,note:string,would_send:bool,sent:int}
 */
function flow_auto_offer_window_decision(bool $quoteEnabled, array $rows): array
{
    if (!$quoteEnabled) {
        return [
            'action' => 'quote_off',
            'date' => '',
            'note' => 'automatisk offert avstängd',
            'would_send' => false,
            'sent' => 0,
        ];
    }
    $bestTs = 0;
    $bestDay = '';
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['hit'])) {
            continue;
        }
        $raw = trim((string) ($row['date'] ?? ''));
        if (!flow_auto_offer_window_recent($raw)) {
            continue;
        }
        $ts = $raw === '' ? time() : (strtotime($raw) ?: time());
        if ($bestDay !== '' && $ts < $bestTs) {
            continue;
        }
        $day = flow_auto_offer_window_day($raw !== '' ? $raw : date('c', $ts));
        if ($day === '') {
            $day = date('Y-m-d');
        }
        $bestTs = $ts;
        $bestDay = $day;
    }
    if ($bestDay !== '') {
        return [
            'action' => 'blocked',
            'date' => $bestDay,
            'note' => 'skickande av offert har stoppats pga. att offert på samma produkt skickats ut datum ' . $bestDay,
            'would_send' => false,
            'sent' => 0,
        ];
    }

    return [
        'action' => 'send',
        'date' => '',
        'note' => '',
        'would_send' => true,
        'sent' => 0,
    ];
}

/**
 * Ärenden som produktfönstret ska gå igenom. I offertkön och i intagstick (#1327): bara ärenden där något mejl nämner kundens adress (en SQL-fråga)
 * och de som listan har på kunden, i stället för hela inkorgen med alla mejl. Kontrollen per ärende är densamma som förut.
 * En adress med andra tecken än de vanliga (kan vara kodad i JSON), eller fler än 100 träffar, ger hela listan.
 *
 * @return list<array<string, mixed>>
 */
function flow_auto_offer_window_candidates(string $email): array
{
    $full = static function (): array {
        $GLOBALS['_FLOW_OFFER_WINDOW_FULL'] = (int) ($GLOBALS['_FLOW_OFFER_WINDOW_FULL'] ?? 0) + 1;
        if (function_exists('flow_timing_count')) {
            flow_timing_count('offer_full');
        }

        return flow_inkorg_threads();
    };
    if ((flow_quote_drain_tick_deadline() === null && empty($GLOBALS['_FLOW_TICK'])) || preg_match('/^[a-z0-9._+@-]+$/', $email) !== 1
        || !function_exists('flow_inkorg_sql_store_live') || !function_exists('flow_inkorg_thread_row')) {
        return $full();
    }
    try {
        $store = flow_inkorg_sql_store_live();
        if (!$store instanceof FlowPdoInkorgStore) {
            return $full();
        }
        if (!function_exists('flow_inbox_messages')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
        }
        $ids = flow_inbox_messages($store->pdo())->threadIdsMentioning($email, 100);
        foreach ($store->listForCustomer($email, 100) as $row) {
            $ids[] = (string) ($row['id'] ?? '');
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
        if (count($ids) > 100) {
            return $full();
        }
        if ($ids === []) {
            return [];
        }
        // En fråga för mejlen och en för ärendena, samma rad som flow_inkorg_sql_open_row bygger.
        $msgs = $store->messagesForThreads($ids);
        $metas = $store->threadsByIds($ids);
        $out = [];
        foreach ($ids as $id) {
            if (!empty($msgs[$id]) || isset($metas[$id])) {
                $out[] = flow_inkorg_thread_row($id, $msgs[$id] ?? [], (array) ($metas[$id] ?? []));
            }
        }

        return $out;
    } catch (Throwable) {
        return $full();
    }
}

/**
 * Träff via flow_quote_chain_thread_quoted (samma e-post) och lokala utskick.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return list<array<string, mixed>>
 */
function flow_auto_offer_window_rows(array $thread, array $msg, string $offer): array
{
    $family = flow_offer_product_family($offer);
    $offer = $family !== '' ? $family : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer));
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = function_exists('flow_auto_customer_email')
        ? flow_auto_customer_email($msg)
        : mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $tid = (string) ($thread['id'] ?? '');
    $rows = [];
    if ($offer !== '' && $email !== '' && function_exists('flow_inkorg_threads') && function_exists('flow_quote_chain_thread_quoted')) {
        foreach (flow_auto_offer_window_candidates($email) as $other) {
            if (!is_array($other)) {
                continue;
            }
            $oid = (string) ($other['id'] ?? '');
            if ($oid === '' || $oid === $tid || !empty($other['deleted'])) {
                continue;
            }
            // Skickad offert och lead kan få samma sekund. Då blir utgående mejl
            // «first» och kundadressen syns bara på det inkommande mejlet.
            $oldEmail = '';
            $pool = is_array($other['messages'] ?? null) ? $other['messages'] : [];
            if ($pool === [] && is_array($other['first'] ?? null)) {
                $pool = [$other['first']];
            }
            foreach ($pool as $cand) {
                if (!is_array($cand) || !function_exists('flow_lead_customer')) {
                    continue;
                }
                $try = mb_strtolower(trim((string) (flow_lead_customer($cand)['email'] ?? '')));
                if ($try !== '' && $try === $email) {
                    $oldEmail = $try;
                    break;
                }
            }
            if ($oldEmail === '' && is_array($other['first'] ?? null) && function_exists('flow_lead_customer')) {
                $oldEmail = mb_strtolower(trim((string) (flow_lead_customer($other['first'])['email'] ?? '')));
            }
            if ($oldEmail === '' || $email !== $oldEmail || !flow_quote_chain_thread_quoted($oid, $offer)) {
                continue;
            }
            $mark = is_array($other['quote_sent'] ?? null) ? $other['quote_sent'] : [];
            $rows[] = [
                'hit' => true,
                'date' => (string) ($mark['date'] ?? $mark['at'] ?? ''),
            ];
        }
    }
    if (flow_auto_offer_window_decision(true, $rows)['action'] === 'blocked') {
        return $rows;
    }
    // Bara lokala träffar. Graph och Help Scout live släpper PDO, och en andra
    // sqlite-anslutning låser skrivningar som fortfarande håller den första.
    if ($email !== '' && $offer !== '') {
        foreach ([
            function_exists('flow_auto_quote_sent_note') ? flow_auto_quote_sent_note($thread, $offer) : null,
            function_exists('flow_auto_quote_sent_marker') ? flow_auto_quote_sent_marker($thread, $offer) : null,
            function_exists('flow_auto_quote_sent_inbox') ? flow_auto_quote_sent_inbox($email, $offer) : null,
            function_exists('flow_auto_quote_sent_hs_local') ? flow_auto_quote_sent_hs_local($email) : null,
        ] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
    }

    return $rows;
}

/**
 * Andra ärenden som redan delar påminnelse via tråd-id, mail-rad eller reminder_id.
 * E-post används inte, så ett nytt ärende med samma kund räknas inte.
 *
 * @param array<string, mixed> $thread
 * @return list<string>
 */
function flow_auto_offer_chain_siblings(array $thread): array
{
    $tid = trim((string) ($thread['id'] ?? ''));
    $rid = 0;
    if ($tid !== '' && function_exists('flow_lead_find_reminder')) {
        $rem = flow_lead_find_reminder($tid, '');
        if (is_array($rem)) {
            $rid = (int) ($rem['id'] ?? 0);
        }
    }
    if ($rid < 1) {
        $rid = (int) ($thread['reminder_id'] ?? 0);
    }
    if ($rid < 1 && $tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        $rid = is_array($meta) ? (int) ($meta['reminder_id'] ?? 0) : 0;
    }
    if ($rid < 1 || !function_exists('flow_quote_chain_threads_for_reminder')) {
        return [];
    }
    $ids = [];
    foreach (flow_quote_chain_threads_for_reminder($rid) as $id) {
        $id = trim((string) $id);
        if ($id !== '' && $id !== $tid) {
            $ids[] = $id;
        }
    }

    return array_values(array_unique($ids));
}

/** Automatik och offer_send_one. Övriga policy-spärrar gäller inte där. */
function flow_offer_policy_open(array $opts = []): bool
{
    return !empty($opts['automatic'])
        || !empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'])
        || !empty($GLOBALS['_FLOW_OFFER_ONE_RULE']);
}

function flow_auto_offer_window_for(array $thread, array $msg, array $set, string $offer): array
{
    unset($set);
    $family = flow_offer_product_family($offer);
    if ($family !== '') {
        $offer = $family;
    }
    if (!in_array($offer, ['sol', 'laddbox', 'batteri'], true)) {
        return flow_auto_offer_window_decision(true, []);
    }

    return flow_auto_offer_window_decision(true, flow_auto_offer_window_rows($thread, $msg, $offer));
}

/** @param array<string, mixed> $thread @param array<string, mixed> $msg @param array<string, mixed> $lead @param array<string, mixed> $decision */
function flow_auto_offer_window_remind(array $thread, array $msg, array $lead, array $decision): void
{
    $note = trim((string) ($decision['note'] ?? ''));
    if ($note === '') {
        return;
    }
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '') {
        flow_auto_note($tid, $note);
    }
    flow_auto_hold_reminder($thread, $msg, $lead, $note);
}

/** @param array<string, mixed> $thread @param array<string, mixed> $msg @param array<string, mixed> $lead @param array<string, mixed> $decision @return array<string, mixed> */
function flow_auto_offer_window_stop(array $thread, array $msg, array $lead, array $decision): array
{
    flow_auto_offer_window_remind($thread, $msg, $lead, $decision);
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '' && function_exists('flow_inkorg_klassning_kop_historik') && flow_inkorg_auto_thread_has_reminder($tid)) {
        flow_inkorg_klassning_kop_historik($tid, 'kop-samma-produkt');
    }

    return [
        'action' => 'hold',
        'why' => (string) ($decision['note'] ?? ''),
        'sent' => 0,
        'would_send' => false,
        'lead' => $lead,
        'historik' => 1,
        'date' => (string) ($decision['date'] ?? ''),
    ];
}

/**
 * Intagets automatik. Ett ärende som inte skickas eller köas får alltid en sparad orsak
 * (auto_skip) som inkorgens rad läser, annars står det bara «Ingen offert skickad».
 * Själva grenarna ligger i flow_auto_on_message_run. Här fångas varje tyst utgång.
 *
 * @return array<string, mixed>
 */
function flow_auto_on_message(string $msgId, bool $force = false): array
{
    // Automatik: Help Scout-bolag (Filial) är skrivskyddade här som på main (flow_inkorg_history_locked).
    $prevAuto = $GLOBALS['_FLOW_INKORG_AUTO'] ?? null;
    $GLOBALS['_FLOW_INKORG_AUTO'] = true;
    $autoT0 = microtime(true);
    // Minne för flow_lead_customer under just det här meddelandet (stängs nedan). En yttre ägare (test, bänk) rörs inte.
    $ownMemo = !isset($GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO']);
    if ($ownMemo) {
        $GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO'] = [];
    }
    try {
        $res = flow_auto_on_message_run($msgId, $force);
    } finally {
        if ($ownMemo) {
            unset($GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO']);
        }
        // Synlig tid för adress-, kontakt- och uppslagsarbetet i varvet (spans=auto_msg:ms), skilt från xAI-anropet.
        if (function_exists('flow_timing_add')) {
            flow_timing_add('auto_msg', microtime(true) - $autoT0);
        }
        if ($prevAuto === null) {
            unset($GLOBALS['_FLOW_INKORG_AUTO']);
        } else {
            $GLOBALS['_FLOW_INKORG_AUTO'] = $prevAuto;
        }
    }
    $action = (string) ($res['action'] ?? '');
    if (!empty($res['before_auto_after'])) {
        // Mejl före tidsgränsen: tyst, ingen auto_skip, ingen kö, ingen hållning.
        return $res;
    }
    if ($action !== 'skip' && $action !== 'none') {
        flow_auto_form_lead_ensure_queue($msgId, $res);

        return $res;
    }
    $why = trim((string) ($res['why'] ?? ''));
    if ($why === '') {
        $why = 'ingen offert skickades vid intaget (orsak saknades)';
        $res['why'] = $why;
    }
    if (flow_auto_form_lead_ensure_queue($msgId, $res) !== '') {
        return $res;
    }
    try {
        $msg = flow_inkorg_get($msgId);
        if (is_array($msg)) {
            $tid = (string) ($msg['thread_id'] ?? $msg['id'] ?? '');
            $thread = $tid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
            $first = is_array($thread) && count((array) ($thread['messages'] ?? [])) <= 1;
            if (is_array($thread) && (!empty($res['record']) || ($first && flow_auto_incoming_lead($msg, $thread)))) {
                $known = flow_auto_skip_reason_of($thread);
                if (empty($known['recorded'])) {
                    flow_auto_skip_remember_incoming($tid, $why);
                }
            }
        }
    } catch (Throwable) {
    }

    return $res;
}

/** Mäter ett delsteg i intaget som spann (spans=namn:ms/n). Bara mätning, samma resultat och undantag som $fn. */
function flow_auto_span(string $name, callable $fn): mixed
{
    $t0 = microtime(true);
    try {
        return $fn();
    } finally {
        if (function_exists('flow_timing_count')) {
            flow_timing_add($name, microtime(true) - $t0);
            flow_timing_count($name);
        }
    }
}

/** Tyst eller generisk orsak, eller att kundens adress saknas: får fortfarande leda till kö. */
function flow_auto_skip_why_generic(string $why): bool
{
    $why = mb_strtolower(trim($why));

    return $why === ''
        || str_contains($why, 'orsak saknades')
        || str_contains($why, 'adress hittades inte');
}

/** Ett formklassat lead (kalkylator eller CTA) utan sparad orsak och utan offertkö. */
function flow_auto_form_lead_msg(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if ((string) ($labels['type'] ?? '') !== 'Ny lead') {
        return false;
    }

    return (string) ($labels['source'] ?? '') === 'form'
        || mb_strtolower(trim((string) ($labels['reason'] ?? ''))) === 'kalkylatorformulär';
}

/**
 * Formlead som intaget inte köade: påminnelse och en rad i offertkön, samma väg som övrig auto-offert.
 * Idempotent. Skickar inget. En rad som redan finns, en hållning eller en sparad orsak rörs inte.
 *
 * @param array<string, mixed> $res
 */
function flow_auto_form_lead_ensure_queue(string $msgId, array $res = []): string
{
    if (in_array((string) ($res['action'] ?? ''), ['quoted', 'queued', 'hold', 'historik'], true) || (int) ($res['sent'] ?? 0) > 0) {
        return '';
    }
    $action = (string) ($res['action'] ?? '');
    if (($action === 'skip' || $action === 'none') && !flow_auto_skip_why_generic((string) ($res['why'] ?? ''))) {
        return '';
    }
    try {
        $msg = flow_inkorg_get($msgId);
        if (!is_array($msg) || !flow_auto_form_lead_msg($msg)) {
            return '';
        }
        $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
        if (empty($set['quote_enabled'])) {
            return '';
        }
        $tid = (string) ($msg['thread_id'] ?? $msg['id'] ?? '');
        $thread = $tid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
        if (!is_array($thread)) {
            return '';
        }
        $known = flow_auto_skip_reason_of($thread);
        if (!empty($known['recorded']) && !flow_auto_skip_why_generic((string) ($known['reason'] ?? ''))) {
            return '';
        }
        $product = flow_auto_quote_admit_product($thread);

        return $product === '' ? '' : flow_auto_classify_tick_enqueue_quote($tid, $product);
    } catch (Throwable) {
        return '';
    }
}

function flow_auto_on_message_run(string $msgId, bool $force = false): array
{
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        $heldMsg = flow_inkorg_get($msgId);
        if (!is_array($heldMsg)) {
            return ['action' => 'skip', 'why' => 'omklassning'];
        }
        if (function_exists('flow_form_order_match') && flow_form_order_match($heldMsg)) {
            return flow_form_order_act($heldMsg);
        }
        $heldThread = flow_auto_message_thread($heldMsg);
        if (!flow_auto_first_contact($heldThread)) {
            return ['action' => 'skip', 'why' => 'omklassning', 'sent' => 0];
        }

        return flow_auto_quote_miss($heldThread, $heldMsg, 'omklassning');
    }
    $msg = flow_inkorg_get($msgId);
    if ($msg === null) {
        return ['action' => 'skip', 'why' => 'meddelandet hittades inte', 'sent' => 0];
    }
    // Inlästa i efterhand (backfilled) skickar aldrig automatiskt. Säljaren hanterar dem för hand.
    if (!$force && (int) ($msg['backfilled'] ?? 0) === 1) {
        return ['action' => 'skip', 'why' => 'backfilled', 'sent' => 0];
    }
    // Nytt ärende (source=manual-case) är personalens eget första inlägg: tyst skip, annars stänger «egen avsändare» ärendet.
    if ((string) ($msg['source'] ?? '') === 'manual-case') {
        return ['action' => 'skip', 'why' => 'Nytt ärende', 'sent' => 0, 'before_auto_after' => true];
    }
    // Tidsgräns (KOM-118): bara mejl mottagna efter automatikens starttid automatiseras. Tyst skip, inget skrivs.
    if (!flow_inbox_auto_gate_exempt() && !flow_inbox_auto_msg_ok($msg)) {
        return ['action' => 'skip', 'why' => 'mottaget före automatikens starttid', 'sent' => 0, 'before_auto_after' => true];
    }
    // Obetald butiksorder med nummer tas här, före den betalda vägen längre ner.
    if (function_exists('flow_form_order_match') && flow_form_order_match($msg)) {
        return flow_form_order_act($msg);
    }
    flow_inkorg_support_link_contact($msg);
    // Alla icke-spam-ärenden ger en kontakt på kundens adress. Får aldrig stoppa intaget.
    try {
        flow_inkorg_kontakt_intag(['id' => (string) ($msg['thread_id'] ?? $msg['id'] ?? '')], $msg);
    } catch (\Throwable) {
    }
    $testEarly = flow_auto_test_lead_early($msg);
    if (is_array($testEarly)) {
        return $testEarly;
    }
    // Egen avsändare på kontakt@ ska till Historik. Hoppas den över blir den kvar i Inkorgen.
    $fromOwn = function_exists('flow_inkorg_klassning_own') && flow_inkorg_klassning_own($msg);
    if (flow_inkorg_mailbox_address((string) $msg['from']) && !$fromOwn) {
        return ['action' => 'skip', 'why' => 'avsändaren är vår egen brevlåda och kundens adress hittades inte', 'sent' => 0, 'record' => true];
    }
    // Ett ensamt internt mejl lämnar här, före kvitton och stängning av offertärenden.
    // I en längre tråd hoppas kontakt@ över. Personal går den vanliga vägen utan kvitto.
    $skipFollow = false;
    if (function_exists('flow_inkorg_klassning_route')) {
        $internalRoute = flow_inkorg_klassning_route($msg);
        $internalTid = (string) ($msg['thread_id'] ?? $msg['id'] ?? '');
        $knownWix = function_exists('flow_inkorg_wix_known_product_offer') && flow_inkorg_wix_known_product_offer($msg) !== '';
        $ownLabels = (array) ($msg['labels'] ?? []);
        $classifyOpen = flow_auto_classify_failed($ownLabels) || !empty($ownLabels['unclassified']);
        // Självtestet ska skicka den begärda offerten även när formulärets kundadress ser ut som test.
        $staffSelftest = !empty($GLOBALS['_FLOW_AUTO_SELFTEST'])
            && flow_test_recipient_allowed((string) ($GLOBALS['_FLOW_AUTO_SELFTEST_FROM'] ?? ''));
        if ($internalRoute === 'egen' && !$knownWix && !$classifyOpen && (empty($GLOBALS['_FLOW_AUTO_SELFTEST']) || $staffSelftest)) {
            $ownThread = $internalTid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($internalTid) : null;
            $ownMessages = is_array($ownThread) ? count((array) ($ownThread['messages'] ?? [])) : 0;
            if ($ownMessages === 1) {
                flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Oklassad', '', '');
                flow_inkorg_klassning_close($internalTid, 'egen');

                return ['action' => 'historik', 'why' => 'egen', 'sent' => 0];
            }
            if (flow_inkorg_mailbox_address((string) $msg['from'])) {
                return ['action' => 'skip', 'why' => 'egen brevlåda i en längre tråd', 'sent' => 0, 'record' => true];
            }
            $skipFollow = true;
        }
        if ($internalRoute === 'information' && function_exists('flow_inkorg_klassning_supplier_quiet') && flow_inkorg_klassning_supplier_quiet($msg)) {
            flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Information', 'information', '');

            return ['action' => 'information', 'why' => 'leverantör', 'sent' => 0];
        }
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($msg)) {
        $frozenThread = flow_auto_message_thread($msg);
        if (!flow_auto_first_contact($frozenThread)) {
            return ['action' => 'skip', 'why' => 'importerat ärende'];
        }

        return flow_auto_quote_miss($frozenThread, $msg, 'importerat ärende');
    }
    if (function_exists('flow_hs_import_no_auto') && flow_hs_import_no_auto($msg)) {
        $quietThread = flow_auto_message_thread($msg);
        if (!flow_auto_first_contact($quietThread)) {
            return ['action' => 'skip', 'why' => 'ingen automatik'];
        }

        return flow_auto_quote_miss($quietThread, $msg, 'ingen automatik');
    }
    $set = flow_auto_settings();
    $l = (array) ($msg['labels'] ?? []);
    $tid = (string) ($msg['thread_id'] ?? $msg['id']);
    $intent = (string) ($l['intent'] ?? '');
    $conf = (int) ($l['confidence'] ?? 0);
    // En tråd på id (#1327): SQL-rad när listan inte är varm, annars som listan.
    $thread = flow_inkorg_thread_one($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        return ['action' => 'skip', 'why' => 'inte ett nytt ärende'];
    }
    $storedThread = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : $thread;
    $quoteSent = is_array($storedThread['quote_sent'] ?? null) ? $storedThread['quote_sent'] : [];
    if ((string) ($storedThread['status'] ?? $thread['status'] ?? '') === 'closed'
        && trim((string) ($quoteSent['date'] ?? '')) !== ''
        && !flow_inkorg_msg_is_test_lead($msg, is_array($storedThread) ? $storedThread : $thread)) {
        return ['action' => 'historik', 'why' => 'offerten är redan skickad', 'sent' => 1, 'historik' => 1];
    }
    if (function_exists('flow_auto_stamp_selftest_branch_kim') && flow_auto_stamp_selftest_branch_kim($thread, $msg)) {
        foreach (flow_inkorg_threads() as $t) {
            if ($t['id'] === $tid) {
                $thread = $t;
            }
        }
    }
    $kopOffer = function_exists('flow_inkorg_klassning_kop_offer') ? flow_inkorg_klassning_kop_offer($msg) : '';
    $blockFollow = count((array) ($thread['messages'] ?? [])) === 1
        && $kopOffer !== ''
        && function_exists('flow_inkorg_klassning_recent_quote')
        && flow_auto_span('follow', static fn () => flow_inkorg_klassning_recent_quote($thread, $msg, $kopOffer));
    if (function_exists('flow_follow_try') && !$blockFollow && !$skipFollow) {
        $followed = flow_auto_span('follow', static fn () => flow_follow_try($thread, $msg));
        if (is_array($followed)) {
            return $followed;
        }
    }
    if (count($thread['messages']) !== 1) {
        $followJunk = (string) ($l['type'] ?? '') === 'Skräp' || $intent === 'skrap';
        $followFrozen = function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread);
        $followLocked = function_exists('flow_hs_import_no_auto') && flow_hs_import_no_auto($thread);
        if ($followJunk && $set['trash_spam'] && $conf >= $set['min_confidence'] && empty($l['needs_review']) && !$followFrozen && !$followLocked && !flow_lead_trash_protected($thread)) {
            if (function_exists('flow_inkorg_spam_finish')) {
                flow_inkorg_spam_finish($tid, 'skrap');
            } else {
                flow_inkorg_klassning_close($tid, 'skrap');
            }

            return ['action' => 'historik', 'why' => 'skräp', 'sent' => 0];
        }
        flow_inkorg_close_quoted_try($tid);
        return ['action' => 'skip', 'why' => 'inte ett nytt ärende'];
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread)) {
        return flow_auto_quote_miss($thread, $msg, 'importerat ärende');
    }
    if (function_exists('flow_hs_import_no_auto') && flow_hs_import_no_auto($thread)) {
        return flow_auto_quote_miss($thread, $msg, 'ingen automatik');
    }
    $junk = (string) ($l['type'] ?? '') === 'Skräp';
    if (($intent === 'skrap' || $junk) && $set['trash_spam'] && $conf >= $set['min_confidence'] && empty($l['needs_review'])) {
        if (flow_lead_trash_protected($thread)) {
            $msg = flow_auto_protect_product_lead($thread, $msg);
            $l = (array) ($msg['labels'] ?? []);
            $intent = (string) ($l['intent'] ?? '');
            foreach (flow_inkorg_threads() as $t) {
                if ($t['id'] === $tid) {
                    $thread = $t;
                }
            }
        } else {
            if (function_exists('flow_inkorg_spam_finish')) {
                flow_inkorg_spam_finish($tid, 'skrap');
            } else {
                flow_inkorg_klassning_close($tid, 'skrap');
            }
            return ['action' => 'historik', 'why' => 'skräp', 'sent' => 0];
        }
    }
    if (flow_inkorg_is_fortnox_system($msg)) {
        $info = flow_inkorg_information_act($thread, $msg);
        if (is_array($info)) {
            return $info;
        }
    }
    // Butiksorder är redan ett köp. Betald order blir en vunnen påminnelse här.
    // Obetald order med nummer tas av formulärregeln ovan, under samma orderlås.
    if (flow_lead_is_store_mail($msg)) {
        if (function_exists('flow_webshop_mail_is_paid') && flow_webshop_mail_is_paid($msg) && function_exists('flow_webshop_inbox_apply')) {
            $paidRun = static function () use ($msg, $tid): array {
                if (function_exists('flow_webshop_inbox_already')) {
                    $done = flow_webshop_inbox_already($msg);
                    if (is_array($done)) {
                        return ['action' => 'already_done', 'webshop' => $done];
                    }
                }
                try {
                    $done = flow_webshop_inbox_apply(flow_store(), $msg, false);
                } catch (Throwable $e) {
                    unset($e);
                    flow_auto_note($tid, 'Webshoporder kunde inte sparas.');
                    return ['action' => 'skip', 'why' => 'webshoporder'];
                }

                return ['action' => 'webshop_order', 'webshop' => $done];
            };
            $paidText = function_exists('flow_webshop_mail_text') ? flow_webshop_mail_text($msg) : '';
            $paidNumber = function_exists('flow_webshop_mail_number') ? flow_webshop_mail_number($paidText) : '';
            if ($paidNumber !== '' && function_exists('flow_form_order_guard')) {
                $guarded = flow_form_order_guard($paidNumber, $paidRun);

                return is_array($guarded) ? $guarded : $paidRun();
            }

            return $paidRun();
        }
        $info = flow_inkorg_information_act($thread, $msg);
        if (is_array($info)) {
            return $info;
        }
        return ['action' => 'skip', 'why' => 'butiksorder är redan ett köp'];
    }
    if (flow_inkorg_form_is_existing_support($msg)) {
        return flow_inkorg_support_act($thread, $msg);
    }
    if (function_exists('flow_inkorg_klassning_newsletter') && flow_inkorg_klassning_newsletter($msg)) {
        flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Skräp', 'skrap', '');
        flow_inkorg_klassning_close($tid, 'skrap');

        return ['action' => 'historik', 'why' => 'nyhetsbrev', 'sent' => 0];
    }
    [$msg, $thread] = flow_auto_normalize_platform_lead($msg, $thread);
    [$msg, $thread] = flow_auto_apply_recognised_lead($msg, $thread);
    $l = (array) ($msg['labels'] ?? []);
    $intent = (string) ($l['intent'] ?? '');
    $kopOffer = function_exists('flow_inkorg_klassning_kop_offer') ? flow_inkorg_klassning_kop_offer($msg) : $kopOffer;
    $salesBlock = flow_inkorg_sales_block_reason($msg);
    if ($salesBlock !== '') {
        flow_inkorg_sales_skip_log($tid, (string) ($l['type'] ?? ''), $salesBlock, 'auto');
        if ((string) ($l['type'] ?? '') === 'Ny lead') {
            $held = flow_auto_quote_miss($thread, $msg, $salesBlock);
            $held['intent'] = $intent;

            return $held;
        }
    }
    if (function_exists('flow_inkorg_klassning_backorder') && flow_inkorg_klassning_backorder($msg)) {
        flow_inkorg_klassning_ensure_tag($tid, 'restnoterad');

        return ['action' => 'none', 'why' => 'restnoterad', 'sent' => 0, 'intent' => $intent];
    }
    $partnerLead = (string) ($l['type'] ?? '') !== 'Skräp'
        && (flow_auto_offer_is((string) ($l['offer'] ?? '')) || flow_auto_offer_canonical((string) ($l['offer'] ?? '')) === 'sol+batteri')
        && flow_lead_partner_signal($msg);
    if (function_exists('flow_inkorg_klassning_route') && flow_inkorg_klassning_route($msg) === 'information' && !$partnerLead) {
        $info = flow_inkorg_information_act($thread, $msg);
        if (is_array($info)) {
            return $info;
        }
        flow_inkorg_klassning_stamp((string) ($msg['id'] ?? ''), 'Information', 'information', '');

        return ['action' => 'information', 'why' => 'information', 'sent' => 0];
    }
    if (function_exists('flow_inkorg_weply_branch_prepare')) {
        $prepared = flow_inkorg_weply_branch_prepare($thread, $msg);
        $thread = $prepared['thread'];
        $msg = $prepared['msg'];
        $l = (array) ($msg['labels'] ?? []);
        $intent = (string) ($l['intent'] ?? '');
    }
    $classifyStop = flow_auto_classify_stop($thread, $msg);
    if (is_array($classifyStop)) {
        return $classifyStop;
    }
    // Offert och påminnelse styrs av typetiketten. Ett köpt lead med känd produkt räknas även när typen inte är Ny lead.
    if ((string) ($l['type'] ?? '') !== 'Ny lead' && !$partnerLead) {
        flow_inkorg_close_quoted_try($tid);
        return ['action' => 'none', 'why' => 'etiketten är inte Ny lead', 'intent' => $intent, 'sent' => 0];
    }
    if (function_exists('flow_test_lead_take')) {
        $testHold = flow_test_lead_take($thread, $msg, 'offert', true);
        if ($testHold !== null) {
            flow_auto_reopen_closed_thread($tid);
            $testHold['sent'] = 0;

            return $testHold;
        }
    }
    // Redan skickat mejl till kunden stoppar offert och påminnelse innan lead-steget.
    // Med offertloggen är loggen dubblettkollen. Den här kontrollen avbröt tyst, utan offert, påminnelse eller anteckning,
    // när utgående historik inte gick att läsa.
    $mailed = function_exists('flow_offert_logg_pa') && flow_offert_logg_pa() ? null : flow_auto_recent_mail_gate($msg, $set);
    if (is_array($mailed)) {
        return $mailed;
    }
    // Leads: tilldelning + påminnelse även när offertutskick är av.
    // Kedjan läses före lead-steget. Det steget länkar en dubblett i efterhand,
    // och den länken ska inte själv slå på 30-dagarsstoppet.
    $chainWindow = flow_auto_offer_chain_siblings($thread) !== [];
    $lead = null;
    try {
        $lead = flow_auto_span('lead', static fn () => flow_lead_process($thread, true));
    } catch (Throwable $e) {
        flow_auto_note($tid, 'Leadhantering misslyckades: ' . $e->getMessage());
    }
    $offerNow = (string) ($l['offer'] ?? '');
    if (!flow_auto_offer_is($offerNow)) {
        $offerNow = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    }
    if (!flow_auto_offer_is($offerNow) && is_array($lead) && flow_auto_offer_is((string) ($lead['offer'] ?? ''))) {
        $offerNow = (string) $lead['offer'];
    }
    $window = flow_auto_span('offer_window', static fn () => flow_auto_offer_window_for($thread, $msg, $set, $offerNow));
    if (($window['action'] ?? '') === 'blocked') {
        return flow_auto_offer_window_stop($thread, $msg, is_array($lead) ? $lead : [], $window);
    }
    if (function_exists('flow_no_email_maybe')) {
        flow_no_email_maybe($thread, $msg, false);
    }
    if (!empty($lead['lead']) && (string) ($l['offer'] ?? '') === '' && (string) ($lead['offer'] ?? '') !== '') {
        $l['offer'] = $lead['offer'];
        $msg['labels'] = $l;
    }
    $closeAfter = static function (array $res) use ($tid, $kopOffer, $msg, $thread): array {
        $action = (string) ($res['action'] ?? '');
        $why = (string) ($res['why'] ?? '');
        $testLead = flow_inkorg_msg_is_test_lead($msg, $thread);
        if ($action === 'quoted' && function_exists('flow_inkorg_klassning_kop_historik')) {
            flow_inkorg_klassning_kop_historik($tid, 'kop-skickad');
            $res['historik'] = 1;

            return $res;
        }
        $held = $kopOffer !== '' && $action === 'hold' && in_array($why, [
            'offertutskick är av',
            'avsändaren står inte på listan för automatisk offert',
        ], true);
        // Utan påminnelse (ingen offert skickad) ligger ärendet kvar öppet som ärende.
        if ($held && !$testLead && function_exists('flow_inkorg_klassning_kop_historik') && flow_inkorg_auto_thread_has_reminder($tid)) {
            flow_inkorg_klassning_kop_historik($tid, 'kop-hallen');
            $res['historik'] = 1;
            $res['sent'] = 0;

            return $res;
        }
        if ($action === 'hold' || $action === 'none') {
            $known = str_starts_with($why, 'offerten är redan skickad') ? 'hit' : null;
            flow_inkorg_close_quoted_try($tid, $known);
            // Påminnelsen stänger inte längre ett lead som väntar på offert.
            // Ett avslutat automatiskt försök som hölls ska ändå till Historik,
            // samma utfall som när påminnelsen själv stängde ärendet.
            // CLA-128: kundens frågor ska besvaras av en människa, så ärendet ligger kvar öppet i Att göra.
            if ($why !== 'kunden har frågor' && $kopOffer !== '' && function_exists('flow_inkorg_thread_meta') && function_exists('flow_inkorg_mark_hook_closed') && function_exists('flow_lead_find_reminder')) {
                $metaNow = flow_inkorg_thread_meta($tid);
                $stillOpen = !is_array($metaNow) || (string) ($metaNow['status'] ?? 'open') !== 'closed';
                if ($stillOpen) {
                    $linked = flow_lead_find_reminder($tid, '');
                    if (is_array($linked) && (int) ($linked['id'] ?? 0) > 0) {
                        try {
                            flow_inkorg_mark_hook_closed($tid, 'reminder');
                        } catch (Throwable $e) {
                            unset($e);
                        }
                    }
                }
            }
        }
        if ($testLead) {
            flow_auto_reopen_closed_thread($tid);
            $res['sent'] = 0;
        }

        return $res;
    };
    if (flow_inkorg_is_empty_product_form($thread, $msg)) {
        $fromEmpty = mb_strtolower((string) $msg['from']);
        $askOn = $set['quote_enabled'] && (!$set['only_from'] || in_array($fromEmpty, $set['only_from'], true));
        if ($askOn && flow_inkorg_company_live(flow_inkorg_thread_company($thread))) {
            return flow_inkorg_ask_unknown_product($thread, $msg);
        }
    }
    if ((string) ($l['type'] ?? '') === 'Ny lead' && !flow_auto_offer_is((string) ($l['offer'] ?? ''))) {
        $inferred = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
        if (flow_auto_offer_is($inferred)) {
            $l['offer'] = $inferred;
            $msg['labels'] = $l;
        }
    }
    if (((string) ($l['type'] ?? '') !== 'Ny lead' && !$partnerLead) || (string) ($l['offer'] ?? '') === '') {
        // Klassat Ny lead utan känd offertprodukt får inte stanna tyst.
        // Påminnelsen till rätt säljare räcker. Saknas den blir det granskning.
        if ((string) ($l['type'] ?? '') === 'Ny lead') {
            $remId = (int) (is_array($lead) ? ($lead['reminder'] ?? 0) : 0);
            if ($remId > 0) {
                return $closeAfter(flow_auto_hold_case($thread, $msg, is_array($lead) ? $lead : [], 'ingen känd offertprodukt', false));
            }
            flow_auto_mark_needs_review((string) ($msg['id'] ?? ''));

            return $closeAfter(['action' => 'review', 'intent' => $intent, 'lead' => $lead, 'why' => 'Behöver granskas', 'sent' => 0]);
        }
        return $closeAfter(['action' => 'none', 'intent' => $intent, 'lead' => $lead, 'why' => 'etiketten är inte Ny lead', 'sent' => 0]);
    }
    $manualStop = function_exists('flow_auto_quote_manual_stop_why') ? flow_auto_quote_manual_stop_why($tid, $thread) : '';
    if ($manualStop !== '' && function_exists('flow_auto_sent_hold_reason_is') && flow_auto_sent_hold_reason_is($manualStop)) {
        $undo = [];
        $plan = function_exists('flow_auto_sent_hold_apply') ? flow_auto_sent_hold_apply($thread, true, true, $undo) : [];
        if ($undo !== [] && function_exists('flow_auto_sent_hold_undo_save')) {
            flow_auto_sent_hold_undo_save($undo);
        }
        if (($plan['action'] ?? '') === 'clear' || ($plan['action'] ?? '') === 'already') {
            return ['action' => 'queued', 'why' => 'köad', 'sent' => 0, 'queued' => 1, 'intent' => $intent, 'lead' => $lead];
        }
    }
    if ($manualStop !== '') {
        return ['action' => 'skip', 'why' => $manualStop, 'sent' => 0];
    }
    // Ansvarsmatrisen är enda källan: tom offertägare eller avsändare = ingen auto-offert, ingen kö, ingen hållning.
    // Påminnelsen skapades redan i lead_process (på matrisens owner) och förblir öppen.
    $matrixGap = flow_auto_quote_matrix_gap_for($thread, $msg, (string) ($l['offer'] ?? ''));
    if ($matrixGap !== '') {
        flow_quote_matrix_gap_log($tid, $matrixGap);

        return ['action' => 'skip', 'why' => $matrixGap, 'sent' => 0, 'lead' => $lead];
    }

    $runQuoteInner = static function () use ($closeAfter, $thread, $msg, $set, $lead, $chainWindow): array {
        $hadChainFlag = array_key_exists('_FLOW_OFFER_CHAIN_WINDOW', $GLOBALS);
        $prevChainFlag = $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] ?? null;
        $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] = $chainWindow ? 1 : 0;
        try {
            $tidNow = (string) ($thread['id'] ?? '');
            if ($tidNow !== '' && function_exists('flow_quote_deliver')) {
                return $closeAfter(flow_quote_deliver([
                    'thread_id' => $tidNow,
                    'dry' => '0',
                    'automatic' => 1,
                    'deliver_now' => 1,
                    'via' => 'intake',
                ]));
            }

            return $closeAfter(flow_auto_quote($thread, $msg, $set, is_array($lead) ? $lead : [], ['automatic' => true]));
        } finally {
            if ($hadChainFlag) {
                $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] = $prevChainFlag;
            } else {
                unset($GLOBALS['_FLOW_OFFER_CHAIN_WINDOW']);
            }
        }
    };
    $runQuote = static fn (): array => flow_auto_span('quote', $runQuoteInner);
    $product = function_exists('flow_offer_product_family') ? flow_offer_product_family((string) ($l['offer'] ?? '')) : '';
    // Med offertloggen köas varje automatisk offert, också direkt vid intaget. Inget skickas förbi kön.
    $deferQuote = (flow_auto_classify_tick_quote_deferred() || (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()))
        && $product !== ''
        && !flow_auto_classify_failed($l);
    if ($deferQuote) {
        $idem = flow_auto_classify_tick_enqueue_quote($tid, $product);
        if ($idem !== '') {
            return $closeAfter([
                'action' => 'queued',
                'why' => 'köad',
                'sent' => 0,
                'queued' => 1,
                'intent' => $intent,
                'lead' => $lead,
            ]);
        }
        $prevQuoteDeadline = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
        $tickDeadline = flow_auto_classify_tick_deadline();
        if ($tickDeadline !== null) {
            $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $tickDeadline;
        }
        try {
            return $runQuote();
        } finally {
            if ($prevQuoteDeadline === null) {
                unset($GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE']);
            } else {
                $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $prevQuoteDeadline;
            }
            flow_auto_classify_tick_release_sending($tid);
        }
    }

    return $runQuote();
}

/** Synlig hållning: anteckning och påminnelse till produktägaren. Inget utkast, inget utskick. */
function flow_auto_hold_case(array $thread, array $msg, array $lead, string $why, bool $dry, string $extra = ''): array
{
    if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
        return flow_auto_quote_miss($thread, $msg, 'importerat ärende', is_array($lead) ? $lead : [], $dry);
    }
    $extra = trim($extra);
    if ($dry) {
        $out = ['action' => 'hold', 'why' => $why];
        if ($extra !== '') {
            $out['suggested'] = $extra;
        }
        return $out;
    }
    $tid = (string) ($thread['id'] ?? '');
    $sentence = 'Offert skickades inte automatiskt: ' . $why . '. Ärendet lämnas till er.';
    $noteBody = $extra !== '' ? $sentence . "\n" . $extra : $sentence;
    $seen = false;
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (is_array($d) && ($d['kind'] ?? '') === 'note' && str_contains((string) ($d['body'] ?? ''), $sentence)) {
            $seen = true;
        }
    }
    if (!$seen && $tid !== '') {
        flow_auto_note($tid, $noteBody);
    }
    if ($tid !== '' && function_exists('flow_inkorg_thread_write')) {
        try {
            flow_inkorg_thread_write($tid, static function (array $t) use ($why): array {
                $t['auto_skip'] = flow_auto_sent_hold_with_source(['why' => $why, 'at' => date('c')], $why);
                $t['auto_quote_manual'] = flow_auto_sent_hold_with_source([
                    'why' => $why,
                    'line' => flow_auto_quote_manual_phrase($why),
                    'at' => date('c'),
                ], $why);
                $t['updated_at'] = date('c');

                return $t;
            });
        } catch (Throwable) {
            flow_auto_quote_manual_remember($tid, $why);
        }
    } elseif ($tid !== '') {
        flow_auto_quote_manual_remember($tid, $why);
    }
    flow_auto_hold_reminder($thread, $msg, $lead, $noteBody, true);
    $out = ['action' => 'hold', 'why' => $why, 'lead' => $lead];
    if ($extra !== '') {
        $out['suggested'] = $extra;
    }
    return $out;
}

function flow_auto_hold_reminder(array $thread, array $msg, array $lead, string $sentence, bool $despiteBlock = false, bool $manual = false): void
{
    $tid = (string) ($thread['id'] ?? '');
    if ($tid === '') {
        return;
    }
    $salesBlock = flow_inkorg_sales_block_reason($msg);
    if ($salesBlock !== '' && !$despiteBlock) {
        flow_inkorg_sales_skip_log($tid, (string) (($msg['labels']['type'] ?? '')), $salesBlock, 'hold');
        return;
    }
    $cust = flow_lead_customer($msg);
    $email = $cust['email'] !== '' ? $cust['email'] : mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $offer = (string) (($msg['labels']['offer'] ?? '') ?: ($lead['offer'] ?? ''));
    if ($offer === '') {
        $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    }
    if (flow_auto_offer_canonical($offer) === 'sol+batteri') {
        $offer = 'sol+batteri';
    } elseif (!flow_auto_offer_is($offer)) {
        $token = function_exists('flow_inkorg_product_token') ? flow_inkorg_product_token($offer) : '';
        if (!flow_auto_offer_is($token)) {
            $token = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
        }
        $offer = flow_auto_offer_is($token) ? $token : '';
    }
    if (function_exists('flow_inkorg_form_quote_offer')) {
        $formOffer = flow_inkorg_form_quote_offer($msg);
        if (flow_auto_offer_is($formOffer)) {
            $offer = $formOffer;
        }
    }
    $company = flow_inkorg_thread_company($thread);
    $address = (string) ($cust['address'] ?? '');
    $placeText = function_exists('flow_inkorg_lead_place_text')
        ? flow_inkorg_lead_place_text($thread, $msg)
        : $address;
    $meabSol = flow_inkorg_branch_sol($company, $offer, $placeText);
    $human = function_exists('flow_inkorg_reminder_keep_text') ? flow_inkorg_reminder_keep_text($sentence) : '';
    $rem = flow_lead_find_reminder($tid, $email);
    if (is_array($rem) && !$meabSol) {
        flow_lead_reminder_append($rem, $tid, $human);
        if (function_exists('flow_inkorg_lead_contact_from_reminder')) {
            flow_inkorg_lead_contact_from_reminder($tid, (int) ($rem['id'] ?? 0));
        }
        return;
    }
    if (is_array($rem) && $meabSol) {
        if (function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread(flow_store(), (int) $rem['id'], $tid);
        }
        return;
    }
    // Ny påminnelse bara efter skickad offert; en befintlig (ovan) uppdateras som förut.
    if (!$manual && !flow_inkorg_auto_reminder_gate($tid, $thread)) {
        return;
    }
    if (!flow_auto_offer_is($offer)) {
        if (str_contains($sentence, 'ingen känd offertprodukt')
            || flow_inkorg_productless_form_skips_reminder($msg)
            || $company !== 'hq') {
            return;
        }
        [, $who] = flow_inkorg_unknown_lead_owner();
        $label = 'okänd produkt';
    } else {
        // Påminnelseägaren är matrisens owner-roll för bolagets region (inte offertnamnet).
        $who = flow_lead_reminder_owner($offer, $meabSol ? 'branch' : $company)[1];
        $label = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri', 'sol+batteri' => 'Sol+batteri'][$offer] ?? $offer;
    }
    if ($meabSol) {
        $company = 'branch';
    }
    if ($who === '' && $company === 'hq') {
        [, $who] = flow_inkorg_unknown_lead_owner();
    }
    if ($who === '') {
        return;
    }
    if (function_exists('flow_lead_platform') && $email !== '' && flow_lead_platform($email) !== '') {
        return;
    }
    $name = $cust['name'] !== '' ? $cust['name'] : ($email !== '' ? $email : 'Kund');
    $phone = '';
    if ((string) ($cust['phone'] ?? '') !== '') {
        $phone = (string) (flow_reminder_phone_from_text($cust['phone']) ?? '');
        // Auto-extraktion tar bara mobil ur mejltext. Riktnummer hoppas över här, inte i formulär.
        if (preg_match('/^\+467\d{8}$/', $phone) !== 1) {
            $phone = '';
        }
    }
    $place = flow_inkorg_reminder_place_fields($address);
    $storedAddress = $meabSol && (string) ($place['address'] ?? '') !== '' ? (string) $place['address'] : $address;
    $storedEmail = $meabSol ? flow_inkorg_reminder_customer_email($msg) : $email;
    if ($storedEmail === '' && flow_inkorg_reminder_email_ok($email)) {
        $storedEmail = mb_strtolower($email);
    }
    $note = function_exists('flow_inkorg_reminder_seed_note') ? flow_inkorg_reminder_seed_note($msg, $thread, $human) : $human;
    if (!$meabSol) {
        $mailLine = 'mail: ' . flow_lead_mail_url($tid);
        $note = $note === '' ? $mailLine : $note . "\n" . $mailLine;
    }
    try {
        $r = flow_create_reminder(flow_store(), $name . ' – ' . $label, flow_today_start(), null, null, [
            'customer' => $name,
            'email' => $storedEmail,
            'phone' => $phone,
            'address' => $storedAddress,
            'company' => $company,
            'who' => $who,
            'note' => $note,
            'thread_id' => $tid,
            'require_postal' => true,
            'postal' => (string) ($place['postal'] ?? ''),
            'ort' => (string) ($place['ort'] ?? ''),
        ]);
        if (is_array($r) && flow_inkorg_msg_is_test_lead($msg, $thread)) {
            $marked = flow_inkorg_reminder_mark_test($r);
            if (is_array($marked)) {
                $r = $marked;
            }
        }
        if (is_array($r) && (int) ($r['id'] ?? 0) > 0 && $meabSol) {
            $extra = ['thread_id' => $tid];
            if ((string) ($place['ort'] ?? '') !== '') {
                $extra['ort'] = $place['ort'];
            }
            if ((string) ($place['postal'] ?? '') !== '') {
                $extra['postal'] = $place['postal'];
            }
            $r = flow_store()->saveReminder((int) $r['id'], $extra);
        }
        if (is_array($r) && function_exists('flow_kontakt_attach_reminder')) {
            flow_kontakt_attach_reminder(flow_store(), $r, [
                'name' => (string) ($cust['name'] ?? ''),
                'email' => $email,
                'phone' => (string) ($cust['phone'] ?? ''),
                'require_postal' => true,
                'postal_code' => (string) ($place['postal'] ?? ''),
                'city' => (string) ($place['ort'] ?? ''),
                'address' => (string) ($cust['address'] ?? ''),
            ]);
        }
        if (is_array($r) && function_exists('flow_inkorg_lead_contact_from_reminder')) {
            flow_inkorg_lead_contact_from_reminder($tid, (int) ($r['id'] ?? 0));
        }
    } catch (Throwable $e) {
        flow_auto_note($tid, 'Påminnelsen kunde inte skapas: ' . $e->getMessage());
    }
}

/** Skräpklassat lead med produkt stannar i inkorgen. Typetiketten rörs inte. */
function flow_auto_protect_product_lead(array $thread, array $msg): array
{
    $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    $id = (string) ($msg['id'] ?? '');
    if ($id !== '') {
        $saved = flow_inkorg_update($id, function (array $m) use ($offer) {
            $l = (array) ($m['labels'] ?? []);
            if ((string) ($l['offer'] ?? '') === '' && $offer !== '') {
                $l['offer'] = $offer;
            }
            $m['labels'] = $l;
            return $m;
        });
        if (is_array($saved)) {
            $msg = $saved;
        }
    }
    flow_auto_note((string) ($thread['id'] ?? ''), 'Automatiken flyttade inte ärendet till papperskorgen. Det är ett lead med produkt.');
    return $msg;
}

/** Förnamn i hälsningen. Formulär: bara fältet Namn, aldrig avsändarens visningsnamn. */
function flow_auto_greeting_name(array $msg, array $cust): string
{
    // Gemener och HELA VERSALER får stor begynnelsebokstav (åke → Åke, ÖRJAN → Örjan, anna-lena → Anna-Lena).
    // Blandat skiftläge (McDonald, DeLuca) lämnas. Gäller formulär, From, signatur och local-del.
    $present = static function (string $word): string {
        $fix = static function (string $part): string {
            if ($part === '') {
                return '';
            }
            $lower = mb_strtolower($part, 'UTF-8');
            if ($part !== $lower && $part !== mb_strtoupper($part, 'UTF-8')) {
                return $part;
            }
            return mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($lower, 1, null, 'UTF-8');
        };
        $out = [];
        foreach (explode('-', $word) as $part) {
            $out[] = $fix($part);
        }
        return implode('-', $out);
    };
    $n = trim((string) ($cust['name'] ?? ''));
    if (($cust['platform'] ?? '') !== '') {
        if ($n === '' || flow_auto_unresolved_name($n)) {
            return '';
        }
        return $present((string) (preg_split('/\s+/u', $n)[0] ?? ''));
    }
    if ($n !== '' && !str_contains($n, '@') && !flow_auto_unresolved_name($n)) {
        return $present((string) (preg_split('/\s+/u', $n)[0] ?? ''));
    }
    return $present(flow_auto_first_name($msg));
}

/** Visningsnamn som hör till en avisering, inte till en kund. */
function flow_auto_unresolved_name(string $name): bool
{
    $n = mb_strtolower(trim($name));
    if ($n === '' || str_contains($n, '@')) {
        return true;
    }
    $first = (string) (preg_split('/\s+/u', $n)[0] ?? '');
    return in_array($first, ['formulär', 'formular', 'form', 'wix', 'notification', 'notifications', 'noreply', 'no-reply', 'info'], true)
        || flow_auto_company_name($name);
}

/** Avsändarnamn som är vårt eget bolag. Det får aldrig bli kundens namn. */
function flow_auto_company_name(string $name): bool
{
    $n = mb_strtolower(trim($name));
    $n = preg_replace('/\s+/u', ' ', $n) ?? $n;
    if ($n === '') {
        return false;
    }
    $fold = strtr($n, ['ä' => 'a', 'å' => 'a', 'ö' => 'o', 'é' => 'e']);
    $fold = preg_replace('/[^a-z0-9 ]+/u', ' ', $fold) ?? $fold;
    $fold = trim(preg_replace('/\s+/u', ' ', $fold) ?? $fold);
    $compact = str_replace(' ', '', $fold);
    // Kundens egna bolagsnamn (kundregel own_company_name, etapp 11b). Kund utan regeln har inga.
    return (bool) flow_inkorg_kundregler('own_company_name', $fold, $compact);
}
