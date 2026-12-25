<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Inkorgens offert-API. Samma svar som tidigare. Ingen egen SQL.
 */


/**
 * Räknar rader som ligger kvar i den gamla cutover-dokumentet och i quote-queue.json.
 * Bara antal, totalt och per bolag. Ingen kundtext och ingen skrivning.
 *
 * @return array{ok:bool,read_only:bool,sent:int,would_send:bool,total:int,companies:array{hq:int,branch:int,other:int},json:array{total:int,companies:array{hq:int,branch:int,other:int}},cutover:array{total:int,companies:array{hq:int,branch:int,other:int}}}
 */
function flow_inbox_quote_queue_legacy_count(): array
{
    $json = flow_quote_queue_legacy_counts(flow_quote_queue_legacy_json_map());
    $cutover = flow_quote_queue_legacy_counts(flow_quote_queue_legacy_cutover_map());
    $companies = ['hq' => 0, 'branch' => 0, 'other' => 0];
    foreach (array_keys($companies) as $key) {
        $companies[$key] = $json['companies'][$key] + $cutover['companies'][$key];
    }

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'total' => $json['total'] + $cutover['total'],
        'companies' => $companies,
        'json' => $json,
        'cutover' => $cutover,
    ];
}


/**
 * inbox.outbox_status. Bara läsning. Antal per status, och en tråds rad när thread_id finns.
 * Ingen kundtext.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_outbox_status(array $in): array
{
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? ''));
    $asked = trim((string) ($in['product'] ?? ''));
    if ($asked !== '' && function_exists('flow_inkorg_force_offer')) {
        $forced = flow_inkorg_force_offer($asked);
        if ($forced !== '') {
            $asked = $forced;
        }
    }
    $out = [
        'ok' => true,
        'read_only' => true,
        'dry' => 1,
        'sent' => 0,
        'would_send' => false,
        'counts' => flow_quote_outbox_counts(),
        'dead' => flow_quote_outbox_dead_sending(),
        'stuck' => flow_quote_outbox_stuck_rows(),
    ];
    if ($tid === '') {
        return $out;
    }
    if (str_contains($tid, '@')) {
        $out['ok'] = false;
        $out['error'] = 'thread_id saknas';

        return $out;
    }
    $row = flow_quote_outbox_lookup($tid, $asked);
    $out['thread_id'] = $tid;
    $out['product'] = $asked !== '' ? $asked : (string) ($row['product'] ?? '');
    $out['state'] = flow_quote_outbox_state($tid, $asked);
    $out['attempts'] = (int) ($row['attempts'] ?? 0);
    $out['next_attempt_at'] = (int) ($row['next_attempt_at'] ?? 0);
    $out['reason'] = flow_quote_outbox_reason((string) ($row['reason'] ?? ''));
    $out['events'] = flow_quote_outbox_events($tid);

    return $out;
}


/**
 * inbox.offer_send_one. dry är standard. Skriver bara med dry=0 och confirm=send.
 * Vägrar ett riktigt utskick i samma ärende. Samma e-post och produktfamilj på 30 dagar stoppar.
 * Live köar raden. Utskicket gör cron, utom när _FLOW_OFFER_SEND_ONE_SYNC är satt.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_offer_send_one(array $in): array
{
    $dry = true;
    if (array_key_exists('dry', $in) && ($in['dry'] === 0 || $in['dry'] === '0' || $in['dry'] === false)) {
        $dry = false;
    }
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? ''));
    $asked = trim((string) ($in['product'] ?? ''));
    if ($asked !== '' && function_exists('flow_inkorg_force_offer')) {
        $forced = flow_inkorg_force_offer($asked);
        if ($forced !== '') {
            $asked = $forced;
        }
    }
    $base = [
        'ok' => false,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'read_only' => true,
        'thread_id' => '',
        'product' => '',
        'template' => '',
        'seller' => '',
        'sender' => '',
        'outbox' => 'absent',
        'already_out' => false,
        'blockers' => [],
        'reason' => '',
        'locked' => 0,
    ];
    if ($tid === '' || str_contains($tid, '@')) {
        $base['reason'] = 'thread_id saknas';
        $base['blockers'] = ['thread_id'];

        return $base;
    }
    $base['thread_id'] = $tid;
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread) || !empty($thread['deleted'])) {
        $base['reason'] = 'not_found';
        $base['blockers'] = ['not_found'];

        return $base;
    }
    $msg = function_exists('flow_quote_chain_thread_message') ? flow_quote_chain_thread_message($thread) : [];
    $msg = is_array($msg) ? $msg : [];
    $identity = function_exists('flow_quote_chain_send_identity')
        ? flow_quote_chain_send_identity($thread, $msg)
        : ['offer' => '', 'seller' => '', 'template' => ''];
    $identityOffer = (string) ($identity['offer'] ?? '');
    $product = $asked !== '' ? $asked : $identityOffer;
    $askedFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($asked) : '';
    $identityFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($identityOffer) : '';
    $sameProduct = $asked === '' || $asked === $identityOffer || ($askedFamily !== '' && $askedFamily === $identityFamily);
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : 'hq';
    $sender = (string) ($identity['seller'] ?? '');
    if ($asked !== '' && !$sameProduct) {
        $sender = '';
    }
    if ($sender === '' || !str_contains($sender, '@')) {
        $mailOffer = function_exists('flow_auto_offer_mail') ? flow_auto_offer_mail($product) : $product;
        $sender = flow_quote_sender_email($mailOffer, $company, str_contains($sender, '@') ? $sender : '');
    }
    $seller = '';
    if (function_exists('flow_inbox_queue_seller_name')) {
        $seller = flow_inbox_queue_seller_name($sender);
    }
    if ($seller === '' && function_exists('flow_lead_quote_owner_name')) {
        $seller = flow_lead_quote_owner_name($product, $company);
    }
    if (str_contains($seller, '@')) {
        $seller = '';
    }
    $template = $sameProduct ? (string) ($identity['template'] ?? '') : '';
    if ($template === '' && $product !== '' && function_exists('flow_notiser_quote_notice_id')) {
        $mailOffer = function_exists('flow_auto_offer_mail') ? flow_auto_offer_mail($product) : $product;
        $template = flow_notiser_quote_notice_id($mailOffer, $company, '', false);
    }
    if ($template !== '' && preg_match('/^offert-[a-z0-9+]+-(?:hq|branch)(?:-[a-z]+)?$/', $template) !== 1) {
        $template = '';
    }
    if ($product !== '') {
        $exact = flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $product));
        $outbox = is_array($exact) ? (string) ($exact['status'] ?? 'absent') : 'absent';
    } else {
        $outbox = flow_quote_outbox_state($tid, '');
    }
    $already = flow_quote_offer_already_out($tid, $product);
    // Offertloggen: bara skickat och det som kan ha gått spärrar (manuell/gammal_ko och stoppade rader räknas inte). Texten säger varför.
    $risk = '';
    if (!$already && $product !== '' && function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
        $risk = flow_offert_logg_spar_arende($tid, $product);
        $already = $risk !== '';
    }
    // Det som bara kan ha gått (osäker offertmarkering, manuell/osaker, manuell/sparr) är en varning som användaren bekräftar, ingen spärr.
    $warning = '';
    if (!$already && $product !== '') {
        if (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
            $warning = flow_offert_logg_spar_arende($tid, $product, true);
        }
        if ($warning === '' && function_exists('flow_quote_offer_maybe_out') && flow_quote_offer_maybe_out($tid)) {
            $warning = 'ett tidigare utskick kan ha gått (osäker offertmarkering) – kontrollera Skickat';
        }
    }
    $riskConfirmed = flow_inkorg_flag_on($in['confirm_risk'] ?? null);
    $senderInfo = ($product !== '' && function_exists('flow_quote_sender_for')) ? flow_quote_sender_for($product, $company) : [];
    $blockers = [];
    $window = ['action' => 'send', 'note' => '', 'date' => ''];
    if ($product !== '' && function_exists('flow_auto_offer_window_for') && function_exists('flow_auto_settings')) {
        $window = flow_auto_offer_window_for($thread, $msg, flow_auto_settings(), $product);
        if (($window['action'] ?? '') === 'blocked') {
            $blockers[] = 'same_family';
        }
    }
    if ($product === '' || (function_exists('flow_auto_offer_is') && !flow_auto_offer_is($product))) {
        $blockers[] = 'product';
    }
    if ($sender === '') {
        $blockers[] = 'sender';
    }
    if ($product !== '' && function_exists('flow_auto_quote_region_block') && function_exists('flow_lead_customer')) {
        $region = flow_auto_quote_region_block($thread, flow_lead_customer($msg), $msg, $product);
        if ($region !== '') {
            $blockers[] = $region;
        }
    }
    if ($already) {
        $blockers[] = 'already_out';
    }
    $blockers = array_values(array_unique($blockers));
    $confirm = (string) ($in['confirm'] ?? '');
    $forceAsked = flow_offer_send_one_force_asked($in);
    $overrideReason = flow_offer_send_one_override_reason($in);
    $force = false;
    if ($forceAsked) {
        if ($confirm !== 'send' || $overrideReason === '') {
            $view = $base;
            $view['ok'] = false;
            $view['error'] = $confirm !== 'send' ? 'confirm' : 'override_reason';
            $view['sent'] = 0;
            $view['would_send'] = false;
            $view['product'] = $product;
            $view['template'] = $template;
            $view['seller'] = $seller;
            $view['sender'] = $sender;
            $view['outbox'] = $outbox;
            $view['already_out'] = $already;
            $view['blockers'] = $blockers;
            $view['already_out_overridden'] = 0;
            $view['reason'] = flow_quote_outbox_reason($view['error']);

            return $view;
        }
        $force = true;
        $blockers = array_values(array_filter(
            $blockers,
            static fn (string $name): bool => $name !== 'already_out' && $name !== 'same_family'
        ));
        if (function_exists('flow_offer_send_one_mail_queue_blocks') && flow_offer_send_one_mail_queue_blocks($tid, $product)) {
            $blockers[] = 'mail_queue';
        }
        $blockers = array_values(array_unique($blockers));
    }
    $known = $product !== '' && (!function_exists('flow_auto_offer_is') || flow_auto_offer_is($product));
    $would = $blockers === [] && (!$already || $force) && $sender !== '' && $known;
    $view = $base;
    $view['ok'] = true;
    $view['would_send'] = $would;
    $view['product'] = $product;
    $view['template'] = $template;
    $view['seller'] = $seller;
    $view['sender'] = $sender;
    // Namn och brevlåda som i utskicket (ansvarsmatrisens sender), så att bekräftelsen visar samma avsändare.
    $view['sender_name'] = ($sender !== '' && strcasecmp((string) ($senderInfo['mailbox'] ?? ''), $sender) === 0) ? (string) ($senderInfo['name'] ?? '') : '';
    $view['risk'] = $risk;
    $view['warning'] = $warning;
    $view['needs_confirm'] = $warning !== '' && !$force && !$riskConfirmed ? 1 : 0;
    $view['outbox'] = $outbox;
    $view['already_out'] = $already;
    $view['blockers'] = $blockers;
    $view['already_out_overridden'] = ($force && $already) ? 1 : 0;
    if ($force && $already && $would) {
        $view['override_reason'] = $overrideReason;
        $view['reason'] = flow_quote_outbox_reason('already_out överskrids: ' . $overrideReason);
    } else {
        $view['reason'] = (string) ($window['note'] ?? '') !== '' && in_array('same_family', $blockers, true)
            ? (string) $window['note']
            : flow_quote_outbox_reason($would ? 'första kontakt' : (string) ($blockers[0] ?? ''));
        if ($risk !== '' && ($blockers[0] ?? '') === 'already_out') {
            $view['reason'] = flow_quote_outbox_reason(ucfirst($risk));
        }
        if ($force && $overrideReason !== '') {
            $view['override_reason'] = $overrideReason;
        }
    }
    if ($dry || $confirm !== 'send') {
        return $view;
    }
    if (!empty($view['needs_confirm']) && $would) {
        $view['ok'] = false;
        $view['error'] = 'confirm_risk';
        $view['sent'] = 0;
        $view['would_send'] = false;
        $view['reason'] = flow_quote_outbox_reason(ucfirst($warning) . '. Bekräfta för att skicka ändå.');

        return $view;
    }
    if (flow_quote_outbox_send_landed($tid, $product)) {
        $view['ok'] = false;
        $view['error'] = 'already_out';
        $view['sent'] = 0;
        $view['would_send'] = false;
        $view['already_out'] = true;
        $view['reason'] = flow_quote_outbox_reason(flow_quote_outbox_probable_sent_text());

        return $view;
    }
    if ($force && $already) {
        flow_quote_outbox_log($tid, $product, 'override', 'override_reason: ' . $overrideReason, 0);
    }
    if (in_array('same_family', $blockers, true) && !$already && function_exists('flow_auto_offer_window_stop')) {
        flow_auto_offer_window_stop($thread, $msg, [], $window);
        $view['ok'] = false;
        $view['error'] = 'same_family';
        $view['reason'] = (string) ($window['note'] ?? '');
        $view['sent'] = 0;
        $view['would_send'] = false;

        return $view;
    }
    if ((!$force && $already) || $blockers !== []) {
        // Utgånget sending som redan gått ut avslutas. Färskt lease och sent rörs inte.
        if (!$force && $already && flow_quote_outbox_stale_close($tid, $product)) {
            $view['outbox'] = 'sent';
            $view['read_only'] = false;
            $view['already_out'] = true;
        }
        $view['ok'] = false;
        $view['error'] = (!$force && $already) ? 'already_out' : (string) ($blockers[0] ?? 'blocked');
        $view['sent'] = 0;
        $view['would_send'] = false;
        if (!$force && $already && flow_quote_outbox_send_landed($tid, $product)) {
            $view['reason'] = flow_quote_outbox_reason(flow_quote_outbox_probable_sent_text());
        } elseif (!$force && $risk !== '') {
            $view['reason'] = flow_quote_outbox_reason(ucfirst($risk));
        }

        return $view;
    }
    if (!empty($in['manual_direct'])) {
        // Manuell knapp (webben): skickar direkt genom send_guard i samma anrop. Varken kön eller offertloggen som väntar på tick.
        if ($warning !== '' && !$force) {
            flow_quote_outbox_log($tid, $product, 'override', 'override_reason: bekräftat tryck trots möjligt tidigare utskick', 0);
        }

        return flow_offer_send_one_direct($view, $tid, $product, $force || ($warning !== '' && $riskConfirmed));
    }
    if (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
        // Offertloggen är kön: raden hamnar inte i gamla quote_outbox (som ingen längre tömmer). Jobbet skickar den genom send_guard.
        if ($warning !== '' && !$force) {
            flow_quote_outbox_log($tid, $product, 'override', 'override_reason: bekräftat tryck trots möjligt tidigare utskick', 0);
        }

        return flow_offer_send_one_logg($view, $tid, $product, $force || ($warning !== '' && $riskConfirmed));
    }
    $idem = flow_quote_outbox_enqueue_one($tid, $product, true);
    flow_quote_outbox_set_force($idem, $force, $force ? $overrideReason : '');
    if ($idem === '') {
        $view['ok'] = false;
        $view['error'] = 'claim';
        $view['sent'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = 'absent';
        $view['already_out'] = flow_quote_offer_already_out($tid, $product);

        return $view;
    }
    $ready = flow_quote_outbox_manual_ready($idem);
    if (!$ready['ready']) {
        $view['ok'] = false;
        $view['error'] = in_array($ready['status'], ['sending', 'skipped', 'sent'], true) ? $ready['status'] : 'not_queued';
        $view['sent'] = 0;
        $view['queued'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = $ready['status'];
        $view['already_out'] = $ready['status'] === 'sent';

        return $view;
    }
    if (!flow_offer_send_one_sync()) {
        return flow_offer_send_one_queued($view, $idem);
    }
    if (!flow_quote_outbox_claim($idem)) {
        $exact = flow_quote_outbox_idem_row($idem);
        $state = is_array($exact) ? (string) ($exact['status'] ?? 'absent') : 'absent';
        $view['ok'] = false;
        $view['error'] = $state === 'sent' ? 'already_out' : 'claim';
        $view['sent'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = $state;
        $view['already_out'] = $state === 'sent' || flow_quote_offer_already_out($tid, $product);

        return $view;
    }
    flow_quote_outbox_inflight_add($idem, $tid, $product);
    $view['read_only'] = false;
    $hadTick = array_key_exists('_FLOW_TICK', $GLOBALS);
    $prevTick = $GLOBALS['_FLOW_TICK'] ?? null;
    $res = [];
    $failed = false;
    $closed = false;
    try {
        try {
            $GLOBALS['_FLOW_TICK'] = true;
            flow_quote_outbox_ctx_begin();
            if (flow_quote_outbox_reclaim_done($tid, $product, $idem, flow_quote_outbox_claim_prev())) {
                $closed = true;
            } else {
                $blocked = flow_quote_outbox_product_blocked($tid, $product);
                if ($blocked !== '') {
                    $res = ['ok' => false, 'sent' => 0, 'action' => 'skip', 'why' => $blocked];
                } elseif (flow_quote_outbox_send_landed($tid, $product)) {
                    $closed = true;
                    flow_quote_outbox_close_landed($tid, $product, $idem);
                } elseif (isset($GLOBALS['_FLOW_QUOTE_DRAIN_SEND']) && is_callable($GLOBALS['_FLOW_QUOTE_DRAIN_SEND'])) {
                    $res = ($GLOBALS['_FLOW_QUOTE_DRAIN_SEND'])($tid, $product);
                } elseif (function_exists('flow_quote_transport_halt') && flow_quote_transport_halt()) {
                    flow_quote_transport()->send(flow_quote_outbox_send_input($tid, $product));
                    $res = ['ok' => false, 'sent' => 0, 'action' => 'retry', 'why' => 'av'];
                } elseif (function_exists('flow_auto_send_quote')) {
                    $res = flow_auto_send_quote(flow_quote_outbox_send_input($tid, $product));
                } else {
                    $res = ['ok' => false, 'error' => 'not_found'];
                }
            }
        } catch (Throwable) {
            $failed = true;
            $res = ['action' => 'retry', 'why' => 'throw'];
        } finally {
            flow_quote_outbox_ctx_end();
            if ($hadTick) {
                $GLOBALS['_FLOW_TICK'] = $prevTick;
            } else {
                unset($GLOBALS['_FLOW_TICK']);
            }
        }
        if ($closed) {
            $view['ok'] = false;
            $view['error'] = 'already_out';
            $view['sent'] = 0;
            $view['would_send'] = false;
            $view['outbox'] = 'sent';
            $view['already_out'] = true;
            $view['reason'] = flow_quote_outbox_reason(
                flow_quote_outbox_send_landed($tid, $product) || flow_quote_outbox_transport_landed($idem)
                    ? flow_quote_outbox_probable_sent_text()
                    : 'already_out'
            );

            return $view;
        }
        if (!is_array($res)) {
            $res = ['action' => 'retry', 'why' => 'empty'];
        }
        if ($failed) {
            flow_quote_outbox_after_send($tid, $product, $idem, $res, true);
        } else {
            $attempts = flow_quote_outbox_attempts($idem);
            $class = flow_quote_drain_class($res, $attempts > 0 ? $attempts - 1 : 0);
            flow_quote_outbox_after_send($tid, $product, $idem, $res, false, $class);
        }
        $sent = !$failed && (!empty($res['sent']) || (($res['action'] ?? '') === 'quoted'));
        $why = $sent ? 'sent' : (string) ($res['why'] ?? $res['error'] ?? '');
        $view['ok'] = $sent;
        $view['sent'] = $sent ? 1 : 0;
        $view['would_send'] = false;
        $view['outbox'] = flow_quote_outbox_state($tid, $product);
        $view['already_out'] = flow_quote_offer_already_out($tid, $product);
        $view['reason'] = flow_quote_outbox_reason($why);
        if (!$sent) {
            $view['error'] = $view['reason'] !== '' ? $view['reason'] : 'not_sent';
        }

        return $view;
    } finally {
        flow_quote_outbox_inflight_abort();
    }
}


/**
 * Knappen köar offerten i offertloggen (lage koad, vag manuell, vem = den som tryckte). Jobbet offertko skickar den, en offert
 * per körning och med samma takt genom send_guard som automatiska. Dubbeltryck ger samma rad.
 *
 * @param array<string, mixed> $view
 * @return array<string, mixed>
 */
function flow_offer_send_one_logg(array $view, string $tid, string $product, bool $tvang = false): array
{
    $vem = function_exists('flow_inbox_sent_actor') ? (string) flow_inbox_sent_actor('manual') : '';
    $id = flow_offert_logg_koa_knapp($tid, $product, $vem, $tvang && (!empty($view['already_out']) || ($view['warning'] ?? '') !== ''));
    if ($id < 1) {
        $view['ok'] = false;
        $view['error'] = 'claim';
        $view['sent'] = 0;
        $view['queued'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = 'absent';
        $view['reason'] = 'Offerten kunde inte köas: kundens adress eller produkten saknas.';

        return $view;
    }
    $view['ok'] = true;
    $view['read_only'] = false;
    $view['sent'] = 0;
    $view['queued'] = 1;
    $view['would_send'] = false;
    $view['outbox'] = 'offert_logg';
    $view['logg_id'] = $id;
    $view['reason'] = 'Köad i offertloggen, skickas inom 5–10 minuter.';

    return $view;
}


/**
 * Synkront manuellt utskick för flow_inbox_offer_send_one (manual_direct). Samma väg som knappen i kundkortet:
 * flow_auto_send_quote med manual_now (send_guard, sändlås och sent-logg som vanligt). Ingen automatisk omsändning.
 *
 * @param array<string, mixed> $view
 * @return array<string, mixed>
 */
function flow_offer_send_one_direct(array $view, string $tid, string $product, bool $override): array
{
    $view['read_only'] = false;
    $view['would_send'] = false;
    if (!function_exists('flow_auto_send_quote')) {
        $view['ok'] = false;
        $view['error'] = 'not_found';
        $view['sent'] = 0;

        return $view;
    }
    $res = flow_auto_send_quote([
        'thread_id' => $tid,
        'product' => $product,
        'dry' => '0',
        'manual_now' => '1',
        'template_only' => '1',
        'force_product' => '1',
        'confirm_risk' => $override ? '1' : '0',
    ]);
    $sent = !empty($res['ok']) && empty($res['queued']) && ($res['action'] ?? '') !== 'waiting'
        && (!empty($res['sent']) || ($res['action'] ?? '') === 'quoted');
    $view['ok'] = $sent;
    $view['sent'] = $sent ? 1 : 0;
    $view['queued'] = 0;
    $view['outbox'] = 'direkt';
    if ($sent) {
        $view['reason'] = 'Skickad direkt.';
    } else {
        $view['error'] = !empty($res['already_sent']) ? 'already_out' : 'blocked';
        $view['reason'] = (string) ($res['why'] ?? $res['error'] ?? 'Offerten skickades inte.');
    }

    return $view;
}

/**
 * inbox.outbox_manual_mark. dry är standard. dry=0 kräver confirm=mark.
 * manual_send i indata läses inte. Bara pending/retry med eventet offer_send_one markeras.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_outbox_manual_mark(array $in): array
{
    $dry = true;
    if (array_key_exists('dry', $in) && ($in['dry'] === 0 || $in['dry'] === '0' || $in['dry'] === false)) {
        $dry = false;
    }
    $out = flow_quote_outbox_manual_blank($dry);
    $since = flow_quote_outbox_window_bound($in['since'] ?? null);
    $until = flow_quote_outbox_window_bound($in['until'] ?? null);
    if ($since === null || $until === null || $until < $since) {
        $out['error'] = 'window';

        return $out;
    }
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'mark') {
        $out['error'] = 'confirm';

        return $out;
    }
    $plan = [];
    foreach (flow_quote_outbox_manual_candidates($since, $until) as $row) {
        $tid = (string) ($row['thread_id'] ?? '');
        $idem = (string) ($row['idem'] ?? '');
        if ($tid === '' || $idem === '' || str_contains($tid, '@') || str_contains($idem, '@')) {
            continue;
        }
        if ((int) ($row['manual_send'] ?? 0) === 1) {
            $plan[] = ['thread_id' => $tid, 'idem' => $idem, 'result' => 'already', 'prev' => 1, 'product' => ''];
            $out['already']++;
            continue;
        }
        if (!flow_quote_outbox_manual_evidence($tid, (string) ($row['product'] ?? ''), $since, $until)) {
            $plan[] = ['thread_id' => $tid, 'idem' => $idem, 'result' => 'no_evidence', 'prev' => 0, 'product' => ''];
            $out['no_evidence']++;
            continue;
        }
        $plan[] = [
            'thread_id' => $tid,
            'idem' => $idem,
            'result' => $dry ? 'would_mark' : 'marked',
            'prev' => (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0,
            'product' => (string) ($row['product'] ?? ''),
        ];
        if ($dry) {
            $out['would_mark']++;
        } else {
            $out['marked']++;
        }
    }
    $public = [];
    foreach ($plan as $row) {
        $public[] = [
            'thread_id' => $row['thread_id'],
            'idem' => $row['idem'],
            'result' => $row['result'],
        ];
    }
    $out['rows'] = flow_quote_outbox_manual_public($public);
    if ($dry) {
        $out['ok'] = true;

        return $out;
    }
    $todo = [];
    foreach ($plan as $row) {
        if ($row['result'] === 'marked') {
            $todo[] = $row;
        }
    }
    if ($todo === []) {
        $out['ok'] = true;

        return $out;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        $out['ok'] = false;
        $out['error'] = 'sql';
        $out['marked'] = 0;

        return $out;
    }
    $undoId = bin2hex(random_bytes(8));
    try {
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($todo, $undoId): void {
            $repo = flow_quote_repo($pdo);
            $now = flow_quote_outbox_now();
            foreach ($todo as $row) {
                $repo->insertManualUndo($undoId, $now, $row['idem'], $row['thread_id'], (int) $row['prev']);
                $repo->markManual($row['idem'], $now);
            }
        });
    } catch (Throwable) {
        $out['ok'] = false;
        $out['error'] = 'sql';
        $out['marked'] = 0;
        $out['undo_id'] = '';

        return $out;
    }
    if (flow_quote_queue_backend() !== 'sql' && function_exists('flow_inbox_quote_queue_update')) {
        $flags = [];
        foreach ($todo as $row) {
            $flags[$row['thread_id']] = 1;
        }
        flow_inbox_quote_queue_update(static function (array $all) use ($flags): ?array {
            $changed = false;
            foreach ($flags as $tid => $_flag) {
                if (!isset($all[$tid]) || !is_array($all[$tid])) {
                    continue;
                }
                $status = (string) ($all[$tid]['status'] ?? 'pending');
                if ($status !== '' && !in_array($status, ['pending', 'retry'], true)) {
                    continue;
                }
                $all[$tid]['manual_send'] = 1;
                $changed = true;
            }

            return $changed ? $all : null;
        });
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $out['ok'] = true;
    $out['read_only'] = false;
    $out['undo_id'] = $undoId;

    return $out;
}


/**
 * inbox.outbox_manual_mark_undo. dry är standard. dry=0 kräver confirm=undo.
 * Återställer manual_send från raden som skrevs före ändringen.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_outbox_manual_mark_undo(array $in): array
{
    $dry = true;
    if (array_key_exists('dry', $in) && ($in['dry'] === 0 || $in['dry'] === '0' || $in['dry'] === false)) {
        $dry = false;
    }
    $out = [
        'ok' => false,
        'dry' => $dry ? 1 : 0,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'error' => '',
        'restored' => 0,
        'would_restore' => 0,
        'rows' => [],
        'undo_id' => '',
    ];
    $undoId = trim((string) ($in['undo_id'] ?? $in['batch'] ?? ''));
    if ($undoId === '' || str_contains($undoId, '@') || strlen($undoId) > 32) {
        $out['error'] = 'undo_id';

        return $out;
    }
    $out['undo_id'] = $undoId;
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'undo') {
        $out['error'] = 'confirm';

        return $out;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        $out['error'] = 'sql';

        return $out;
    }
    try {
        $fetched = flow_quote_repo($pdo)->selectUndoRows($undoId);
    } catch (Throwable) {
        $out['error'] = 'sql';

        return $out;
    }
    $rows = [];
    foreach ($fetched as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        $idem = (string) ($row['idem_key'] ?? '');
        if ($tid === '' || $idem === '' || str_contains($tid, '@') || str_contains($idem, '@')) {
            continue;
        }
        $rows[] = [
            'id' => (int) ($row['id'] ?? 0),
            'thread_id' => $tid,
            'idem' => $idem,
            'manual_send' => (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0,
        ];
    }
    $public = [];
    foreach ($rows as $row) {
        $public[] = [
            'thread_id' => $row['thread_id'],
            'idem' => $row['idem'],
            'result' => $dry ? 'would_restore' : 'restored',
        ];
    }
    $out['rows'] = flow_quote_outbox_manual_public($public);
    if ($dry) {
        $out['ok'] = true;
        $out['would_restore'] = count($out['rows']);

        return $out;
    }
    if ($rows === []) {
        $out['ok'] = true;

        return $out;
    }
    $changed = [];
    try {
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($rows, &$changed): void {
            $repo = flow_quote_repo($pdo);
            $now = flow_quote_outbox_now();
            foreach ($rows as $row) {
                if ($repo->restoreManual((int) $row['manual_send'], $now, $row['idem']) < 1) {
                    continue;
                }
                $repo->markUndoDone($now, (int) $row['id']);
                $changed[(int) $row['id']] = $row;
            }
        });
    } catch (Throwable) {
        $out['error'] = 'sql';
        $out['restored'] = 0;

        return $out;
    }
    $jsonOnly = [];
    foreach (flow_quote_outbox_undo_json($rows) as $id => $row) {
        if (isset($changed[$id])) {
            continue;
        }
        $changed[$id] = $row;
        $jsonOnly[] = (int) $id;
    }
    if ($jsonOnly !== []) {
        try {
            flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($jsonOnly): void {
                $repo = flow_quote_repo($pdo);
                $now = flow_quote_outbox_now();
                foreach ($jsonOnly as $id) {
                    $repo->markUndoDone($now, $id);
                }
            });
        } catch (Throwable) {
            $out['error'] = 'sql';
            $out['restored'] = 0;

            return $out;
        }
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $public = [];
    foreach ($rows as $row) {
        if (!isset($changed[(int) $row['id']])) {
            continue;
        }
        $public[] = [
            'thread_id' => $row['thread_id'],
            'idem' => $row['idem'],
            'result' => 'restored',
        ];
    }
    $out['rows'] = flow_quote_outbox_manual_public($public);
    $out['ok'] = true;
    $out['read_only'] = false;
    $out['restored'] = count($changed);

    return $out;
}

