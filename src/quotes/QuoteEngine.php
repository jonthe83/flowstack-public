<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Offertmotorns bygge, skilt från utskicket (Fel 3).
 * phase=done är ett färdigt beslut, även förhandsvisning. Inget mejl lämnar bygget.
 * phase=send är paketet som bara flow_quote_send får skicka.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $set
 * @param array<string, mixed> $lead
 * @param array<string, mixed> $opts
 * @return array<string, mixed>
 */
function flow_quote_build(array $thread, array $msg, array $set, array $lead = [], array $opts = []): array
{
    flow_quote_drain_mark('enter');
    flow_quote_drain_pre_mark('bygge');
    flow_quote_drain_pre_log();
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return ['phase' => 'done', 'result' => ( ['action' => 'hold', 'why' => 'omslag pausar utskick', 'sent' => 0, 'thread' => (string) ($thread['id'] ?? '')])];
    }
    flow_auto_quote_begin_web_budget();
    if (isset($GLOBALS['FLOW_AUTO_QUOTE_WATCH']) && is_callable($GLOBALS['FLOW_AUTO_QUOTE_WATCH'])) {
        ($GLOBALS['FLOW_AUTO_QUOTE_WATCH'])();
    }
    $dryStop = !empty($opts['dry']);
    // Manuellt tryck på Skicka offert: affärsspärrar och rekommendationer ger en bekräftelsefråga (needs_confirm), inte ett hårt nej.
    // Bekräftelsen (manual_override) sätts bara av den inloggade webbposten (action.php); hook.php rensar den. Automatik är orörd.
    $manualPress = !empty($opts['manual_direct']);
    // Bekräftelsen gäller per orsak: bara en spärr vars exakta orsak användaren sett och bekräftat (manual_override_reasons) släpps förbi.
    $manualConfirmed = fn (string $why): bool => $manualPress && !$dryStop && !empty($opts['manual_override'])
        && in_array($why, (array) ($opts['manual_override_reasons'] ?? []), true);
    $manualConfirm = fn (string $why): array => ['phase' => 'done', 'result' => ['action' => 'confirm', 'needs_confirm' => true, 'why' => $why, 'sent' => 0, 'ok' => false]];
    // Tidsgräns först för automatik, så äldre mejl inte får hållning via miss/frozen/no_auto.
    // Manuella beslut (gate_exempt, manual_direct, operator_send) omfattas inte.
    if (flow_auto_quote_is_automatic($opts)
        && !(function_exists('flow_inbox_auto_gate_exempt') && flow_inbox_auto_gate_exempt())
        && empty($opts['manual_direct'])
        && empty($opts['operator_send'])
        && function_exists('flow_inbox_auto_msg_ok')
        && (!flow_inbox_auto_msg_ok($msg) || !flow_inbox_auto_thread_ok($thread))) {
        return ['phase' => 'done', 'result' => ( [
            'action' => 'skip',
            'why' => 'mottaget före automatikens starttid',
            'sent' => 0,
            'before_auto_after' => true,
            'thread' => (string) ($thread['id'] ?? ''),
        ])];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['phase' => 'done', 'result' => ( flow_auto_quote_miss($thread, $msg, 'omklassning skickar inte', is_array($lead) ? $lead : [], $dryStop))];
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('auto_quote');
        return ['phase' => 'done', 'result' => ( flow_auto_quote_miss($thread, $msg, 'sammanslagning eller import', is_array($lead) ? $lead : [], $dryStop))];
    }
    if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
        if ($manualPress && !$manualConfirmed('importerat ärende')) {
            return $manualConfirm('importerat ärende');
        }
        if (!$manualPress) {
            return ['phase' => 'done', 'result' => ( flow_auto_quote_miss($thread, $msg, 'importerat ärende', is_array($lead) ? $lead : [], $dryStop))];
        }
    }
    // no_auto stoppar bara automatik. Manuell offer_send_one (OUTBOX_CTX via manual_send) och knappen
    // Skicka offert / Försök igen (manual_direct) får skicka, även på ett ärende med gammal no_auto.
    if (empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'])
        && empty($opts['manual_direct'])
        && function_exists('flow_hs_import_no_auto')
        && (flow_hs_import_no_auto($msg) || flow_hs_import_no_auto($thread))) {
        return ['phase' => 'done', 'result' => ( flow_auto_quote_miss($thread, $msg, 'ingen automatik', is_array($lead) ? $lead : [], $dryStop))];
    }
    // Brytare och testlista gäller bara automatik (on_message / kö med automatic), inte manuell OUTBOX_CTX.
    if (flow_auto_quote_is_automatic($opts) && empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'])) {
        if (empty($set['quote_enabled'])) {
            return ['phase' => 'done', 'result' => ( flow_auto_hold_case($thread, $msg, is_array($lead) ? $lead : [], 'offertutskick är av', $dryStop))];
        }
        $onlyFrom = array_values(array_filter(array_map('strval', (array) ($set['only_from'] ?? []))));
        if ($onlyFrom !== []) {
            $fromAddr = mb_strtolower(trim((string) ($msg['from'] ?? '')));
            if (!in_array($fromAddr, $onlyFrom, true)) {
                return ['phase' => 'done', 'result' => ( flow_auto_hold_case(
                    $thread,
                    $msg,
                    is_array($lead) ? $lead : [],
                    'avsändaren står inte på listan för automatisk offert',
                    $dryStop
                ))];
            }
        }
        // Kräver manuell åtgärd. Manuell OUTBOX_CTX, manual_direct och operatörens utskick går förbi.
        // operator_send släpper inte Grok. Det hoppar bara över den här hållningen.
        if (empty($opts['manual_direct']) && empty($opts['answer_only']) && empty($opts['operator_send'])) {
            $quoteTid = (string) ($thread['id'] ?? '');
            $manualStop = flow_auto_quote_manual_stop_why($quoteTid, $thread);
            if ($manualStop !== '' && flow_auto_sent_hold_reason_is($manualStop)) {
                $inDrain = isset($GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START']);
                $undo = [];
                $plan = flow_auto_sent_hold_apply($thread, !$dryStop, !$inDrain, $undo);
                if (!$dryStop && $undo !== []) {
                    flow_auto_sent_hold_undo_save($undo);
                }
                if (($plan['action'] ?? '') === 'clear' || ($plan['action'] ?? '') === 'already') {
                    if ($inDrain || $dryStop) {
                        $manualStop = '';
                        $fresh = $quoteTid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($quoteTid) : null;
                        if (is_array($fresh)) {
                            $thread = $fresh;
                        }
                    } else {
                        return ['phase' => 'done', 'result' => ( [
                            'action' => 'queued',
                            'why' => 'köad',
                            'sent' => 0,
                            'queued' => 1,
                            'thread' => $quoteTid,
                        ])];
                    }
                }
            }
            if ($manualStop !== '') {
                return ['phase' => 'done', 'result' => ( [
                    'action' => 'skip',
                    'why' => $manualStop,
                    'sent' => 0,
                    'thread' => $quoteTid,
                ])];
            }
        }
    }
    $salesBlock = flow_inkorg_sales_block_reason($msg);
    if ($salesBlock !== '' && $manualPress) {
        if (!$manualConfirmed($salesBlock)) {
            return $manualConfirm($salesBlock);
        }
    } elseif ($salesBlock !== '') {
        if (!$dryStop) {
            flow_inkorg_sales_skip_log((string) ($thread['id'] ?? ''), (string) (($msg['labels']['type'] ?? '')), $salesBlock, 'quote');
        }
        return ['phase' => 'done', 'result' => ( flow_auto_quote_miss($thread, $msg, $salesBlock, is_array($lead) ? $lead : [], $dryStop))];
    }
    $dry = !empty($opts['dry']);
    if (!empty($opts['automatic']) && function_exists('flow_test_lead_take')) {
        $testHold = flow_test_lead_take($thread, $msg, 'offert', !$dry);
        if ($testHold !== null) {
            return ['phase' => 'done', 'result' => ( $testHold)];
        }
    }
    $tid = (string) $thread['id'];
    $leadText = flow_auto_quote_lead_text($thread);
    if ($leadText !== null) {
        // Kundadressen står i leadmejlet, inte i ett senare mejl från säljarens kontakt.
        $msg = $leadText;
    }
    $l = (array) ($msg['labels'] ?? []);
    $offer = (string) ($l['offer'] ?? '');
    $forcedOffer = (string) ($opts['force_offer'] ?? '');
    if ($forcedOffer === '') {
        $resolved = flow_quote_chain_resolved_offer($thread, $l);
        if ($resolved !== '' && $resolved !== $offer) {
            $offer = $resolved;
            $l['offer'] = $resolved;
            $msg['labels'] = $l;
        }
    }
    if (in_array($forcedOffer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        $offer = $forcedOffer;
        $l['offer'] = $forcedOffer;
        $msg['labels'] = $l;
    }
    $company = flow_inkorg_thread_company($thread);
    $resendOffice = (string) ($GLOBALS['_FLOW_RESEND_OFFICE'] ?? '');
    if (in_array($resendOffice, flow_company_scan_ids(), true)) {
        $company = $resendOffice;
    } elseif (function_exists('flow_auto_quote_company_shift')) {
        // Manuellt tryck: bara en fråga (dry=true, ingen skrivning till utboxen), bekräftat går förbi.
        $shifted = flow_auto_quote_company_shift($tid, $offer, $company, $dry || $manualPress);
        if ($shifted !== null && $manualPress) {
            if (!$manualConfirmed('bolaget ändrades efter förhandsvisningen')) {
                return $manualConfirm('bolaget ändrades efter förhandsvisningen');
            }
            $shifted = null;
        }
        if ($shifted !== null) {
            return ['phase' => 'done', 'result' => ( $shifted)];
        }
    }
    if ($offer === 'sol+batteri' || flow_auto_offer_canonical($offer) === 'sol+batteri') {
        $offer = 'sol+batteri';
    }
    // Offertkön skickar den produkt den köade. Har ärendet klassats om sedan dess skickas inget: en människa tar det.
    $queued = flow_offer_product_family((string) ($opts['queued_product'] ?? ''));
    if ($queued !== '' && flow_offer_product_family($offer) !== $queued) {
        return ['phase' => 'done', 'result' => ( ['action' => 'hold', 'sent' => 0, 'why' => 'köad produkt ' . $queued . ' men ärendet är nu '
            . (flow_offer_product_family($offer) !== '' ? flow_offer_product_family($offer) : 'utan produkt') . ', skicka manuellt'])];
    }
    if (!$dry && $offer !== '' && function_exists('flow_lead_find_reminder') && function_exists('flow_lead_reminder_apply_owner')) {
        $owned = flow_lead_find_reminder($tid, '');
        if (is_array($owned)) {
            flow_lead_reminder_apply_owner($owned, $offer, $company, $tid);
        }
    }
    $templateOffer = flow_auto_offer_mail($offer);
    // Ansvarsmatrisen är enda källan: tom offertägare eller avsändare stoppar automatiken tyst (ingen hållning, ingen kö, inget fel).
    // Manuell offer_send_one (OUTBOX_CTX), knappen (manual_direct) och operatörens utskick rörs inte.
    if (flow_auto_quote_is_automatic($opts) && empty($opts['manual_direct']) && empty($opts['operator_send'])
        && empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']) && function_exists('flow_quote_matrix_gap')) {
        $gapWhy = flow_quote_matrix_gap($templateOffer !== '' ? $templateOffer : $offer, $company);
        if ($gapWhy !== '') {
            flow_quote_matrix_gap_log($tid, $gapWhy);

            return ['phase' => 'done', 'result' => ['action' => 'skip', 'why' => $gapWhy, 'sent' => 0, 'thread' => $tid]];
        }
    }
    $key = $templateOffer . '_' . $company;
    $hold = function (string $why, string $extra = '') use ($thread, $msg, $lead, $dry): array {
        if (!$dry && str_contains($why, 'kundadress') && function_exists('flow_no_email_maybe')) {
            flow_no_email_maybe($thread, $msg, false);
        }
        return flow_auto_hold_case($thread, $msg, is_array($lead) ? $lead : [], $why, $dry, $extra);
    };
    if (flow_lead_is_store_mail($msg)) {
        if ($manualPress && !$manualConfirmed('butiksorder är redan ett köp')) {
            return $manualConfirm('butiksorder är redan ett köp');
        }
        if (!$manualPress) {
            return ['phase' => 'done', 'result' => ( $hold('butiksorder är redan ett köp'))];
        }
    }
    // Bara en rad med manual_send sätter kontexten. Då släpps Grok-osäkerhet, övriga håll står kvar.
    $outboxCtx = !empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']);
    // Ett manuellt tryck (knappen, manual_direct) går förbi klassningens utfall (Grok osäker, behöver granskas).
    // Hooks och API kan inte sätta manual_direct (hook.php).
    $policyOpen = flow_offer_policy_open($opts);
    if (!$policyOpen && $forcedOffer === '' && function_exists('flow_inkorg_case_hold_why')) {
        $caseWhy = flow_inkorg_case_hold_why(flow_inkorg_case_of($msg, $thread));
        if ($caseWhy !== '' && $manualPress && !str_starts_with($caseWhy, 'Grok är osäker') && !$manualConfirmed($caseWhy)) {
            return $manualConfirm($caseWhy);
        }
        if ($caseWhy !== '' && !$manualPress && !($outboxCtx && str_starts_with($caseWhy, 'Grok är osäker'))) {
            return ['phase' => 'done', 'result' => ( $hold($caseWhy))];
        }
    }
    if (!$policyOpen && $forcedOffer === '' && !$outboxCtx && !$manualPress && (int) ($l['confidence'] ?? 0) < $set['min_confidence']) {
        return ['phase' => 'done', 'result' => ( $hold('Grok är osäker'))];
    }
    // Tidigare kontakt med samma avsändare → människa (som i Kundtjänst-flödet).
    $cust = flow_lead_customer($msg);
    $purchased = flow_lead_purchased($msg) || $leadText !== null;
    if (function_exists('flow_lead_send_recipient')) {
        $resolved = flow_lead_send_recipient($msg, $thread);
        if (!empty($resolved['lead'])) {
            $purchased = true;
        }
        if ((string) ($resolved['why'] ?? '') !== '') {
            $whyNow = (string) $resolved['why'];
            $fromNow = (string) ($msg['from'] ?? '');
            if (!str_contains($whyNow, 'kundadress') && !str_contains($whyNow, '@') && (flow_lead_bought_partner($fromNow) || flow_lead_bought_partner((string) ($cust['email'] ?? '')))) {
                $whyNow = 'hittar ingen kundadress i leadtexten';
            }
            return ['phase' => 'done', 'result' => ( $hold($whyNow))];
        }
        if ((string) ($resolved['email'] ?? '') !== '') {
            $cust['email'] = (string) $resolved['email'];
            if (!empty($resolved['lead'])) {
                $cust['email_from'] = 'field';
            }
            if ((string) ($resolved['name'] ?? '') !== '') {
                $cust['name'] = (string) $resolved['name'];
            }
            if ((string) ($resolved['phone'] ?? '') !== '') {
                $cust['phone'] = (string) $resolved['phone'];
            }
        }
        $custEmail = (string) ($cust['email'] ?? '');
        if ($custEmail === '' && empty($resolved['lead'])) {
            $custEmail = mb_strtolower((string) $msg['from']);
        }
    } elseif ($purchased) {
        $picked = flow_lead_purchased_customer_email($msg);
        if ($picked['why'] !== '') {
            return ['phase' => 'done', 'result' => ( $hold($picked['why']))];
        }
        $cust['email'] = $picked['email'];
        $cust['email_from'] = 'field';
        $custEmail = $picked['email'];
    } else {
        $custEmail = $cust['email'] !== '' ? $cust['email'] : mb_strtolower((string) $msg['from']);
    }
    $givenName = trim((string) ($opts['customer_name'] ?? ''));
    if ($givenName !== '' && !flow_auto_company_name($givenName) && !flow_auto_unresolved_name($givenName)) {
        $cust['name'] = $givenName;
    } elseif (flow_auto_company_name((string) ($cust['name'] ?? ''))) {
        $cust['name'] = '';
    }
    $rcpt = (string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '') ?: $custEmail;
    if (flow_lead_bought_partner($rcpt)) {
        return ['phase' => 'done', 'result' => ( $hold('mottagaren ' . $rcpt . ' är en leadplattform, inte kunden'))];
    }
    $sellerGuard = flow_auto_quote_seller_guard($msg, $rcpt);
    if ($sellerGuard !== '') {
        return ['phase' => 'done', 'result' => ( $hold($sellerGuard))];
    }
    $block = flow_auto_quote_block($cust, $rcpt, !flow_auto_quote_is_automatic($opts));
    $testSubmission = $manualPress && str_starts_with($block, 'inlämningen ser ut som ett test');
    if ($testSubmission && !$manualConfirmed($block)) {
        return $manualConfirm($block);
    }
    if ($block !== '' && !$testSubmission) {
        return ['phase' => 'done', 'result' => ( $hold($block))];
    }
    // Förfalskad leadplattform hålls även när kön eller panelen skickar.
    // Manuell offer_send_one (OUTBOX_CTX) och ett rent svar lämnas.
    if (empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']) && empty($opts['answer_only'])) {
        $platformOnly = flow_lead_platform_lead_only(function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? ''));
        if ($platformOnly !== '') {
            $authLines = function_exists('flow_auto_auth_result_lines') ? flow_auto_auth_result_lines($msg) : [];
            // Tomma rader är inte en förfalskning. Panelen och ett vanligt formulär utan
            // Authentication-Results ska gå. En underkänd rad hålls även vid manuellt skick.
            $authWhy = $authLines === [] ? '' : flow_auto_platform_auth_why($msg, $platformOnly);
            if ($authWhy !== '' && $manualPress && !$manualConfirmed($authWhy)) {
                return $manualConfirm($authWhy);
            }
            if ($authWhy !== '' && !$manualPress) {
                return ['phase' => 'done', 'result' => ( $hold($authWhy))];
            }
        }
        // Befintlig granskning, inte en ny procentspärr. Klassningen sätter
        // needs_review när confidence är under review_min_confidence (70), och
        // köpt lead utan känd produkt får reason «Behöver granskas». Då skickas inget.
        // En manuell rättning sätter source=manual och needs_review=false och går vidare,
        // även om den gamla confidence var under 70. Känd produkt vid 70 utan de flaggorna skickas.
        $reviewReason = (string) ($l['reason'] ?? '');
        if ((string) ($l['source'] ?? '') !== 'manual'
            && empty($opts['manual_direct'])
            && (!empty($l['needs_review']) || $reviewReason === 'Behöver granskas' || str_starts_with($reviewReason, 'Behöver granskas'))) {
            return ['phase' => 'done', 'result' => ( $hold('behöver granskas'))];
        }
    }
    if (!flow_offer_policy_open($opts) && flow_auto_quote_is_automatic($opts)) {
        $platformOnly = flow_lead_platform_lead_only(function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? ''));
        if ($platformOnly !== '') {
            $authWhy = flow_auto_platform_auth_why($msg, $platformOnly);
            if ($authWhy !== '') {
                return ['phase' => 'done', 'result' => ( $hold($authWhy))];
            }
        }
        if (empty($opts['answer_only']) && flow_quote_chain_duplicate_block($thread, $msg)) {
            return ['phase' => 'done', 'result' => ( ['action' => 'blocked_duplicate', 'why' => 'blocked_duplicate', 'sent' => 0])];
        }
        $capWhy = flow_auto_send_cap_why($rcpt);
        if ($capWhy !== '') {
            return ['phase' => 'done', 'result' => ( $hold($capWhy))];
        }
    }
    if (empty($opts['answer_only']) && !flow_offer_policy_open($opts)) {
        $phoneBlob = trim((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '') . "\n" . (string) ($cust['name'] ?? ''));
        if (flow_auto_phone_only_kind($phoneBlob) !== '' && $manualPress && !$manualConfirmed('BRF/företag – ring')) {
            return $manualConfirm('BRF/företag – ring');
        }
        if (flow_auto_phone_only_kind($phoneBlob) !== '' && !$manualPress) {
            return ['phase' => 'done', 'result' => ( $hold('BRF/företag – ring', flow_auto_phone_only_reply(flow_auto_greeting_name($msg, $cust))))];
        }
    }
    $kimThread = $company === 'branch' && (!empty($GLOBALS['_FLOW_RESEND_KIM']) || (function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)));
    if (!empty($opts['manual_direct']) && $company === 'branch' && in_array(flow_offer_product_family($offer), ['batteri', 'laddbox'], true)) {
        $kimThread = true;
    }
    $region = (empty($opts['manual_direct']) || $company !== 'branch') ? flow_auto_quote_region_block($thread, $cust, $msg, $offer) : '';
    if ($region !== '' && $manualPress && !$manualConfirmed($region)) {
        return $manualConfirm($region);
    }
    if ($region !== '' && !$manualPress) {
        return ['phase' => 'done', 'result' => ( $hold($region))];
    }
    // Forcerat already_out hoppar över 30-dagarsfönstret. Övriga policy-öppna utskick stannar.
    // Intag sätter _FLOW_OFFER_CHAIN_WINDOW före lead-steget: 0 betyder att ärendet
    // inte redan delade påminnelse med ett annat, och fönstret används inte då.
    // Direkta anrop lämnar flaggan orörd.
    $forceWindowSkip = (!empty($opts['force_already_out']) && trim((string) ($opts['override_reason'] ?? '')) !== '')
        || (function_exists('flow_offer_force_trusted') && flow_offer_force_trusted());
    $intakeWindow = $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] ?? null;
    $allowWindow = $intakeWindow === null || !empty($intakeWindow);
    if (!$forceWindowSkip && $allowWindow && flow_offer_policy_open($opts) && empty($opts['answer_only']) && $offer !== '') {
        $window = flow_auto_offer_window_for($thread, $msg, $set, $offer);
        flow_quote_drain_mark('window');
        $windowWhy = (string) ($window['note'] ?? '') !== '' ? (string) $window['note'] : 'offertfönstret är stängt';
        if (($window['action'] ?? '') === 'blocked' && $manualPress && !$manualConfirmed($windowWhy)) {
            return $manualConfirm($windowWhy);
        }
        if (($window['action'] ?? '') === 'blocked' && !$manualPress) {
            if ($dry) {
                return ['phase' => 'done', 'result' => ( ['action' => 'hold', 'why' => (string) ($window['note'] ?? ''), 'sent' => 0, 'would_send' => false])];
            }

            return ['phase' => 'done', 'result' => ( flow_auto_offer_window_stop($thread, $msg, is_array($lead) ? $lead : [], $window))];
        }
    }
    // Samma adress-tak som när policyn är stängd. Produktfönstret ovan vinner om det träffar.
    if (flow_auto_quote_is_automatic($opts) && empty($opts['answer_only']) && $rcpt !== '') {
        $capWhyOpen = flow_auto_send_cap_why($rcpt);
        if ($capWhyOpen !== '') {
            return ['phase' => 'done', 'result' => ( $hold($capWhyOpen))];
        }
    }
    $offerEarly = flow_auto_offer_is($offer) ? $offer : flow_lead_offer($l, (array) ($thread['tags'] ?? []));
    if (empty($opts['manual_direct']) && empty($opts['answer_only']) && !flow_offer_policy_open($opts) && flow_auto_offer_is($offerEarly)) {
        $ignoreReminder = !empty($lead['reminder_created']) ? (int) ($lead['reminder'] ?? 0) : 0;
        $again = flow_inkorg_resubmitted_form($thread, $msg, $cust, $offerEarly, $dry, $ignoreReminder);
        if (is_array($again)) {
            if (($again['action'] ?? '') === 'hold') {
                return ['phase' => 'done', 'result' => ( $hold((string) ($again['why'] ?? '')))];
            }
            return ['phase' => 'done', 'result' => ( $again)];
        }
    }
    if (empty($opts['manual_direct']) && empty($opts['answer_only']) && !flow_offer_policy_open($opts) && flow_quote_chain_duplicate_block($thread, $msg)) {
        return ['phase' => 'done', 'result' => ( ['action' => 'blocked_duplicate', 'why' => 'blocked_duplicate', 'sent' => 0])];
    }
    if (!flow_offer_policy_open($opts) && flow_auto_quote_is_automatic($opts) && empty($opts['answer_only'])) {
        if (($offer === 'sol' || $offer === 'sol+batteri') && $company !== 'branch') {
            $mallWhy = flow_auto_sol_mall_why($msg);
            if ($mallWhy !== '') {
                return ['phase' => 'done', 'result' => ( $hold($mallWhy))];
            }
        }
        if ($rcpt !== '') {
            $priorMail = flow_auto_outgoing_recent($rcpt, 30);
            $formSure = function_exists('flow_inkorg_form_offer_sure') && flow_inkorg_form_offer_sure($msg, $l) !== '';
            if (!empty($priorMail['hit']) || (empty($priorMail['ok']) && !$formSure)) {
                return ['phase' => 'done', 'result' => ( [
                    'action' => empty($priorMail['ok']) ? 'history_unread' : 'redan_mailad',
                    'why' => empty($priorMail['ok'])
                        ? (string) ($priorMail['why'] ?? 'utgående historik kunde inte läsas')
                        : 'redan mailad',
                    'sent' => 0,
                    'mailed_at' => (string) ($priorMail['at'] ?? ''),
                    'mailed_thread' => (string) ($priorMail['thread_id'] ?? ''),
                    'masked' => (string) ($priorMail['masked'] ?? ''),
                ])];
            }
        }
    }
    if (empty($opts['manual_direct']) && !flow_offer_policy_open($opts)) {
        foreach (empty($GLOBALS['_FLOW_AUTO_SELFTEST']) ? flow_inkorg_threads() : [] as $t) {
            if ($t['id'] !== $tid && empty($t['deleted']) && $cust['platform'] === '' && mb_strtolower((string) ($t['first']['from'] ?? '')) === $custEmail) {
                return ['phase' => 'done', 'result' => ( $hold('kunden har ett tidigare ärende'))];
            }
        }
    }
    $offerLabels = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri', 'sol+batteri' => 'Sol+batteri'];
    if (!isset($offerLabels[$offer])) {
        return ['phase' => 'done', 'result' => ( $hold('okänd produkt'))];
    }
    $label = $offerLabels[$offer];
    $first = flow_auto_greeting_name($msg, $cust);
    $hello = $first !== '' ? 'Hej ' . $first . ',' : 'Hej';
    if (!empty($opts['answer_only'])) {
        $noteHold = function (string $why) use ($tid, $dry): array {
            if (!$dry) {
                flow_auto_note($tid, 'Offert skickades inte automatiskt: ' . $why . '. Ärendet lämnas till er.');
            }
            return ['action' => 'hold', 'why' => $why];
        };
        return ['phase' => 'done', 'result' => ( flow_auto_answer_only($thread, $msg, $set, $opts, $noteHold, [
            'hello' => $hello,
            'offer' => $offer,
            'label' => $label,
            'key' => $key,
            'company' => $company,
            'rcpt' => $rcpt,
            'cust' => $cust,
            'dry' => $dry,
            'tid' => $tid,
            'purchased' => $purchased,
        ]))];
    }
    $raw = trim((string) ($set['templates'][$key] ?? ''));
    $solHtml = '';
    $variant = '';
    $notisMaterial = null;
    if (in_array($templateOffer, ['sol', 'batteri'], true) && function_exists('flow_notiser_quote_material')) {
        $leadVariant = $templateOffer === 'sol' && in_array($company, ['hq', 'branch'], true) ? flow_auto_sol_variant($msg) : '';
        $notisMaterial = flow_notiser_quote_material($templateOffer, $company, $leadVariant);
        if (empty($notisMaterial['ok']) && $notisMaterial['body'] !== '' && str_starts_with((string) ($notisMaterial['error'] ?? ''), 'notis-PDF')) {
            // Fynd 29: mallen har egna bilagor med PDF (standard-PDF:en dold eller utbytt). Då räcker de.
            if (!function_exists('flow_offert_mall_id')) {
                require_once __DIR__ . '/offert_mall_redigera.php';
            }
            $egenMall = flow_offert_mall_amne_bilagor(flow_offert_mall_id($key, $leadVariant), '', '', '');
            if ($egenMall['bilagor'] !== null && $egenMall['pdf']) {
                $notisMaterial['ok'] = true;
            }
        }
        if (empty($notisMaterial['ok'])) {
            $why = (string) ($notisMaterial['error'] ?? 'notisen saknas');
            error_log('send_quote ' . $why);
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('offert', $why);
            }

            return ['phase' => 'done', 'result' => ( $hold($why))];
        }
        $variant = (string) ($notisMaterial['variant'] ?? '');
    }
    $plainId = 'offert-' . $offer . '-' . $company;
    $plainCustom = function_exists('flow_notiser_active_body') ? flow_notiser_active_body($plainId) : '';
    $solA = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-kopt') : '';
    $solB = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-eget') : '';
    if ($key === 'sol_hq' && flow_auto_sol_hq_placeholder($raw) && $plainCustom === '' && $solA === '' && $solB === '') {
        return ['phase' => 'done', 'result' => ( $hold('solmallen för Huvudkontor är inte ifylld än'))];
    }
    $useSolMall = $key === 'sol_hq' && (
        flow_auto_sol_hq_uses_sent_mall($raw)
        || ($solA !== '' || $solB !== '')
    );
    if (is_array($notisMaterial)) {
        $tplText = (string) $notisMaterial['body'];
        $subject = $templateOffer === 'batteri' ? 'Offert batteri' : 'Solceller med batteri';
    } elseif ($useSolMall && $plainCustom === '') {
        // Mall A köpt lead, mall B egen lead. Sparad text på Notiser vinner över HTML-mallen.
        $variant = flow_auto_sol_variant($msg);
        $custom = $variant === 'kopt' ? $solA : $solB;
        if ($custom !== '') {
            $tplText = $custom;
        } else {
            $solHtml = flow_offert_mall_body($variant, $hello);
            $tplText = trim(html_entity_decode(strip_tags(preg_replace('/<\/div>/i', "\n", $solHtml) ?? ''), ENT_QUOTES, 'UTF-8'));
        }
        $subject = 'Solceller med batteri';
    } else {
        $tplText = $plainCustom !== '' ? $plainCustom : trim((string) ($set['templates'][$key] ?? ''));
        if ($offer === 'batteri') {
            // Alla batterileads (formulär och plattform, även vanligt mejl): nytt mejl, exakt detta ämne.
            $subject = 'Offert batteri';
        } else {
            $subject = preg_match('/^(re|sv)\s*:/i', (string) $msg['subject']) ? (string) $msg['subject'] : 'Re: ' . (string) $msg['subject'];
        }
    }
    if ($tplText === '') {
        return ['phase' => 'done', 'result' => ( $hold('ingen offertmall för ' . $label . ' (' . ($company === 'branch' ? 'Filial' : 'Huvudkontor') . ')'))];
    }
    // Fynd 29: mallens ämne och egna bilagor (samma funktion som förhandsvisningen). Utan anpassning oförändrat.
    if (!function_exists('flow_offert_mall_id')) {
        require_once __DIR__ . '/offert_mall_redigera.php';
    }
    $mallId = flow_offert_mall_id($key, $variant);
    $mall = $mallId !== '' ? flow_offert_mall_amne_bilagor($mallId, $subject, $hello, $first) : null;
    if ($mall !== null) {
        $subject = $mall['subject'];
    }
    $tplText = flow_auto_text_fix($tplText);
    if (!is_array($notisMaterial) && ($key === 'batteri_branch' || $key === 'batteri_hq') && function_exists('flow_offer_branch_batteri_with_gt')) {
        $tplText = flow_offer_branch_batteri_with_gt($tplText);
    }
    $tplBody = (string) preg_replace('/^(\{\{HELLO\}\}|Hej[^\n]*)\n+/u', '', $tplText, 1);
    if (!function_exists('flow_auto_quote_tokens')) {
        require_once __DIR__ . '/offert_mall_redigera.php';
    }
    $tplBody = flow_auto_quote_tokens($tplBody, $hello, $first);
    // Automatiken skickar bara hälsning och standardmall. Inget AI-svar, ingen reservrad.
    // En prisfråga eller saknade svarsregler håller inte offerten. Ett manuellt svar står efter hälsningen.
    $manualAnswer = trim((string) ($opts['answer'] ?? ''));
    $answer = $manualAnswer;
    $aiNotice = '';
    if ($answer !== '' && mb_strlen($answer) > 500) {
        $answer = rtrim(mb_substr($answer, 0, 500));
    }
    $text = $hello . "\n\n" . ($answer !== '' ? $answer . "\n\n" : '') . $tplBody;
    // CLA-128: en automatisk offert hålls när kunden har frågor. Manuell Skicka offert, operatörens utskick,
    // Försök igen/omsändning (OUTBOX_CTX) och rena svar går förbi och skickar som förut.
    if (flow_auto_quote_is_automatic($opts) && empty($opts['manual_direct']) && empty($opts['operator_send'])
        && empty($opts['answer_only']) && empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']) && function_exists('flow_auto_lead_questions')) {
        // Direktoffert-grinden har redan kontrollerat frågor när den släppte igenom leadet (labels.gate.pass), Grok inte
        // fyllde i någon fråga (labels.question tom) och offerten är den som grinden kontrollerade (gate.offer === offer). Finns labels.gate används samma frågeregler som grinden
        // (flow_auto_lead_questions_checked); utan labels.gate exakt som förut.
        $gateLabels = (array) ($l['gate'] ?? []);
        if ($gateLabels === []) {
            $asked = flow_auto_lead_questions($msg, $thread);
        } elseif (!empty($gateLabels['pass']) && trim((string) ($l['question'] ?? '')) === ''
            && (string) ($gateLabels['offer'] ?? '') === $offer) {
            $asked = ['has' => false, 'items' => [], 'why' => 'grinden har kontrollerat frågor'];
        } else {
            $asked = function_exists('flow_auto_lead_questions_checked')
                ? flow_auto_lead_questions_checked($msg, $thread, $offer)
                : flow_auto_lead_questions($msg, $thread);
            // Ett formulärlead som grinden stoppade och Grok bara kunde kalla åtgärd (labels.gate.kept) skickas aldrig automatiskt.
            if (empty($asked['has']) && !empty($gateLabels['kept'])) {
                $keptQuestions = array_values(array_filter(array_map('strval', (array) ($gateLabels['questions'] ?? [])), static fn (string $q): bool => $q !== ''));
                if ($keptQuestions !== []) {
                    $asked = ['has' => true, 'items' => $keptQuestions, 'why' => 'fråga i kundens text'];
                } else {
                    return ['phase' => 'done', 'result' => ( $hold('grinden stoppade automatisk offert: ' . (string) ($gateLabels['why'] ?? '')))];
                }
            }
        }
        if (!empty($asked['has'])) {
            // Markören «(fler frågor i mejlet)» är ingen kundfråga: den blir en vanlig rad, inte ett «Besvara».
            $placeholders = implode("\n", array_map(static fn(string $s): string => $s === '(fler frågor i mejlet)' ? '[Fler frågor finns i kundens mejl]' : '[Besvara: «' . $s . '»]', (array) $asked['items']));
            $draft = $hello . "\n\n" . $placeholders . "\n\n" . $tplBody;

            return ['phase' => 'done', 'result' => flow_auto_hold_questions($thread, $msg, is_array($lead) ? $lead : [], $asked, $offer, $company, $dry, $draft, $rcpt,
                // Säljarbrevlådan som den riktiga offertvägen hade använt (samma anrop som utskicket längre ned, inkl. Kim-tråd).
                function_exists('flow_quote_send_mailbox') ? flow_quote_send_mailbox($templateOffer, $company, $kimThread) : '')];
        }
    }
    flow_quote_drain_running_step('pdf');
    $pdfStarted = hrtime(true);
    $pdfName = '';
    if (is_array($notisMaterial)) {
        $pdfBytes = (string) $notisMaterial['pdf_bytes'];
        $pdfName = (string) $notisMaterial['pdf_name'];
    } else {
        $pdfBytes = function_exists('flow_notiser_quote_pdf_bytes') ? flow_notiser_quote_pdf_bytes($key) : null;
        $pdf = flow_auto_quote_pdf_file($key);
        if (!is_string($pdfBytes)) {
            $pdfBytes = is_file($pdf) ? (string) file_get_contents($pdf) : '';
        }
        $pdfName = flow_auto_pdf_name($key);
    }
    if (function_exists('flow_resend_profile_add')) {
        flow_resend_profile_add('pdf', (int) round((hrtime(true) - $pdfStarted) / 1e6));
    }
    $pdfRef = is_array($notisMaterial) ? ['kind' => 'notis_pdf', 'key' => (string) $notisMaterial['pdf_key']] : ['kind' => 'quote_pdf', 'key' => $key];
    $atts = $pdfBytes !== '' && $pdfName !== '' ? [['filename' => $pdfName, 'content_type' => 'application/pdf', 'content' => $pdfBytes, 'ref' => $pdfRef]] : [];
    $egnaBilagor = $mall !== null && $mall['bilagor'] !== null;
    if ($egnaBilagor) {
        // Exakt de aktiva mallbilagorna (teambilden ingår om den inte dolts).
        $atts = $mall['pdf'] ? $mall['bilagor'] : [];
    }
    if (!$atts) {
        if (!empty($opts['manual_direct'])) {
            return ['phase' => 'done', 'result' => ( $hold('Offertmall saknas för ' . (function_exists('flow_company_label_for_ui') && flow_company_label_for_ui($company) !== '' ? flow_company_label_for_ui($company) : $label) . '.'))];
        }
        return ['phase' => 'done', 'result' => ( $hold('offert-PDF saknas för ' . $label))];
    }
    $team = flow_auto_team_image_path($company);
    // Filial har ingen teambild. Övriga bolag bara när filen finns och har innehåll.
    flow_quote_drain_running_step('render');
    $withImage = $solHtml === '' && !(is_array($notisMaterial) && $templateOffer === 'sol') && $company !== 'branch' && flow_auto_team_image_ok($company);
    $teamCid = $key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team';
    $teamFinns = false;
    foreach ($atts as $a) {
        $teamFinns = $teamFinns || (string) ($a['content_id'] ?? '') === $teamCid;
    }
    if ($egnaBilagor) {
        $withImage = $withImage && $teamFinns;
    }
    if ($solHtml !== '') {
        if ($manualAnswer !== '') {
            $open = '<div style="font-family:inherit; font-size:inherit; color:inherit; background-color:transparent">';
            $inner = str_replace("\n", '<br>', htmlspecialchars($answer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $helloDiv = $open . htmlspecialchars($hello, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>' . $open . '<br></div>';
            $block = $open . $inner . '</div>' . $open . '<br></div>';
            if (str_starts_with($solHtml, $helloDiv)) {
                $solHtml = $helloDiv . $block . substr($solHtml, strlen($helloDiv));
            }
        }
        $html = $solHtml;
    } else {
        $html = flow_auto_quote_html($text, $company, $msg, $withImage, ['hs_batteri' => $key === 'batteri_hq']);
    }
    if ($key === 'sol_hq' || $key === 'sol_branch') {
        [$html, $atts] = flow_auto_sol_photos($html, $atts, $company === 'branch' ? 'branch' : 'hq');
    }
    if ($withImage && !($egnaBilagor && $teamFinns)) {
        $imgName = $key === 'batteri_hq' ? 'team-hq-energi.jpg' : 'team.jpg';
        $atts[] = ['filename' => $imgName, 'content_type' => 'image/jpeg', 'content' => (string) file_get_contents($team), 'content_id' => $imgName === 'team.jpg' ? 'team' : $imgName, 'ref' => ['kind' => 'team_image', 'company' => $company]];
    }
    if (function_exists('flow_offer_customer_finish')) {
        [$text, $html] = flow_offer_customer_finish($text, $html, [
            'thread' => $thread,
            'offer' => $templateOffer !== '' ? $templateOffer : $offer,
            'company' => $company,
            'key' => $key,
            'email' => $rcpt,
        ]);
    }
    if ($offer !== 'batteri' && $cust['platform'] !== '' && $subject === 'Re: ' . (string) $msg['subject']) {
        $subject = 'Offert ' . $label . ' – ' . (flow_company_name($company));
    }
    $manualKim = !empty($opts['manual_direct'])
        && $company === 'branch'
        && in_array(flow_offer_product_family($offer), ['batteri', 'laddbox'], true);
    // En uppslagning: flow_quote_send_mailbox → flow_gp_owner_email → flow_quote_sender_for (ansvarstabellens sender).
    $person = function_exists('flow_quote_send_mailbox')
        ? flow_quote_send_mailbox($templateOffer, $company, $kimThread, $manualKim)
        : '';
    // Spärr: brevlådan ska vara produktens säljare. Gäller kön, gamla kön och knappen. Kims Help Scout-ärenden har egen regel.
    if (!$kimThread && $person !== '' && function_exists('flow_quote_sender_mismatch')) {
        $notSeller = flow_quote_sender_mismatch($person, $templateOffer, $company);
        if ($notSeller !== '') {
            return ['phase' => 'done', 'result' => ( $hold($notSeller))];
        }
    }
    $mockSend = (isset($GLOBALS['FLOW_GRAPH_SEND']) && is_callable($GLOBALS['FLOW_GRAPH_SEND']))
        || (isset($GLOBALS['FLOW_SYSTEM_MAIL']) && is_callable($GLOBALS['FLOW_SYSTEM_MAIL']));
    $kimOffer = $kimThread && in_array($offer, ['batteri', 'laddbox'], true);
    if (!$kimOffer && in_array($company, ['hq', 'branch'], true) && $person === '') {
        return ['phase' => 'done', 'result' => ( $hold('ingen personbrevlåda för ' . $label))];
    }
    if (!$kimOffer && in_array($company, ['hq', 'branch'], true) && !$mockSend && !flow_gp_mail_on()) {
        return ['phase' => 'done', 'result' => ( $hold('personens brevlåda ' . $person . ' är inte påslagen, så inget skickas från kontakt@'))];
    }
    // Kim-trådens kontakt@-ersättning gäller bara en människas utskick, aldrig automatik.
    if ($kimOffer && $person === '' && !flow_auto_quote_is_automatic($opts)) {
        $person = function_exists('flow_branch_hs_sender') ? flow_branch_hs_sender() : flow_company_sender_email('branch');
    }
    $offerIdemKeys = [];
    if (!$dry && empty($opts['answer_only']) && function_exists('flow_offer_idem_keys')) {
        $offerRemId = 0;
        // Intag utan befintlig kedja spärrar bara samma tråd. Kundnyckeln och
        // en påminnelse som bara matchar e-post skulle annars stoppa nästa ärende.
        $intakeWindow = $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] ?? null;
        $chainLinked = $intakeWindow === null || !empty($intakeWindow);
        if ($chainLinked && function_exists('flow_lead_find_reminder')) {
            $offerPrior = flow_lead_find_reminder($tid, $rcpt);
            if (is_array($offerPrior)) {
                $offerRemId = (int) ($offerPrior['id'] ?? 0);
            }
        }
        $offerIdemKeys = flow_offer_idem_keys($tid, $rcpt, $templateOffer, $offerRemId, $chainLinked);
        $bookAlready = static function (?array $prior) use ($tid, $person, $company, $offer, $offerIdemKeys, $rcpt, $opts, $cust, $thread): void {
            $from = trim((string) (is_array($prior) ? ($prior['from'] ?? '') : ''));
            if ($from === '') {
                $from = $person !== '' ? $person : flow_inkorg_sender($company);
            }
            $autoSend = flow_auto_quote_is_automatic($opts);
            $idem = $offerIdemKeys[0] ?? hash('sha256', "offert\n" . $tid . "\n" . mb_strtolower($rcpt) . "\n" . $offer);
            if (function_exists('flow_quote_send_commit')) {
                $party = function_exists('flow_snapshots_quote_party') ? flow_snapshots_quote_party($thread, $rcpt, $cust) : [];
                flow_quote_send_commit($tid, $from, $autoSend ? 'auto' : 'manual', $autoSend ? 'system' : flow_inbox_sent_actor('manual'), $offer, $idem, 'offert', $party);
            }
        };
        if (function_exists('flow_send_once_peek')) {
            $prior = flow_send_once_peek('offert', $offerIdemKeys, 600);
            if (empty($opts['manual_direct']) && flow_auto_quote_once_is_uncertain($prior)) {
                return ['phase' => 'done', 'result' => ( flow_auto_quote_uncertain_hold())];
            }
            if (empty($opts['manual_direct']) && $prior !== null) {
                $repeat = flow_offer_policy_repeat($thread, $msg, is_array($lead) ? $lead : [], $opts, $tid, $rcpt, $templateOffer);
                if ($repeat !== null) {
                    return ['phase' => 'done', 'result' => ( $repeat)];
                }
                $bookAlready($prior);
                return ['phase' => 'done', 'result' => ( flow_offer_already_sent_result())];
            }
        }
    }
    $forceAlreadyOut = !empty($opts['force_already_out']) && trim((string) ($opts['override_reason'] ?? '')) !== '';
    if ($forceAlreadyOut && !empty($opts['guard_sent']) && function_exists('flow_offer_force_log')) {
        flow_offer_force_log($tid, $templateOffer !== '' ? $templateOffer : $offer, (string) $opts['override_reason']);
    }
    // Offertloggen är dubblettkollen för köns rader. Övriga (knappen, förhandsvisning) läser databasens källor, aldrig Graph.
    if (!empty($opts['guard_sent']) && !$forceAlreadyOut && empty($GLOBALS['_FLOW_OFFERT_LOGG_RAD'])) {
        $already = flow_auto_quote_already_sent($thread, $rcpt, $templateOffer);
        flow_quote_drain_mark('sent');
        $pause = flow_auto_quote_pause_token($already);
        if ($pause !== '') {
            return ['phase' => 'done', 'result' => ( flow_auto_quote_pause_result($thread, $msg, is_array($lead) ? $lead : [], $dry, $hold, $pause))];
        }
        if ($already !== '') {
            // Utanför offertloggen finns ingen dubblettspärr: träff och läsfel håller offerten, även för automatiskt intag.
            return ['phase' => 'done', 'result' => ( $hold($already))];
        }
    }
    if ($person === '') {
        return ['phase' => 'done', 'result' => ['action' => 'skip', 'why' => 'ingen offert-avsändare i ansvarsmatrisen', 'sent' => 0, 'thread' => $tid]];
    }
    $fromAddr = $person;
    $template = match ($variant) {
        'kopt' => 'A',
        'eget' => 'B',
        default => $label,
    };
    $attNames = [];
    foreach ($atts as $att) {
        $name = trim((string) ($att['filename'] ?? ''));
        if ($name !== '') {
            $attNames[] = $name;
        }
    }
    $notisId = function_exists('flow_notiser_quote_notice_id')
        ? flow_notiser_quote_notice_id($templateOffer, $company, $variant, $useSolMall && $plainCustom === '')
        : 'offert-' . $templateOffer . '-' . $company;
    if ($dry) {
        $preview = [
            'action' => 'dry',
            'offer' => $offer,
            'key' => $key,
            'template' => $template,
            'sender' => $fromAddr,
            'recipient' => $rcpt,
            'subject' => $subject,
            'attachments' => $attNames,
            'body' => $html,
        ];
        if ($variant === 'kopt' || $variant === 'eget') {
            $preview['mall'] = $template;
        }
        if (is_array($notisMaterial)) {
            $preview['notice'] = (string) ($notisMaterial['id'] ?? '');
            $preview['source'] = 'notiser';
            $preview['lead'] = $variant !== '' ? $variant : flow_auto_sol_variant($msg);
            $preview['text'] = $text;
        }
        if ($aiNotice !== '') {
            $preview['ai_notice'] = $aiNotice;
        }
        return ['phase' => 'done', 'result' => ( $preview)];
    }
    
    return ['phase' => 'send', 'state' => get_defined_vars()];
}

/**
 * Utskicket. Anropas bara med paketet från flow_quote_build.
 * Spärr, dubblettspärr och transport är desamma som före flytten.
 *
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function flow_quote_send(array $state): array
{
    extract($state, EXTR_SKIP);
    $quoteGuard = null;
    if ($offer !== '' && !str_contains($tid, '@') && function_exists('flow_quote_outbox_idem')) {
        $guardProduct = $offer;
        $guardIdem = '';
        $open = $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] ?? [];
        if (is_array($open)) {
            foreach ($open as $openIdem => $meta) {
                if (!is_array($meta) || (string) ($meta['thread_id'] ?? '') !== $tid) {
                    continue;
                }
                $guardIdem = trim((string) $openIdem);
                $metaProduct = trim((string) ($meta['product'] ?? ''));
                if ($metaProduct !== '') {
                    $guardProduct = $metaProduct;
                }
                break;
            }
        }
        if ($guardIdem === '') {
            $guardIdem = flow_quote_outbox_idem($tid, $guardProduct);
        }
        $autoNow = flow_auto_quote_is_automatic($opts);
        $partyNow = function_exists('flow_snapshots_quote_party') ? flow_snapshots_quote_party($thread, $rcpt, $cust) : [];
        $quoteGuard = [
            'thread_id' => $tid,
            'product' => $guardProduct,
            'quote_idem' => $guardIdem,
            'offer_idem' => (string) ($offerIdemKeys[0] ?? ''),
            'from' => $fromAddr,
            'via' => $autoNow ? 'auto' : 'manual',
            'actor' => $autoNow ? 'system' : (function_exists('flow_inbox_sent_actor') ? flow_inbox_sent_actor('manual') : 'hook'),
            'kind' => 'offert',
            'offer' => $offer,
            'idem_keys' => $offerIdemKeys,
            'party' => is_array($partyNow) ? $partyNow : [],
        ];
    }
    $quoteCc = [];
    $manualQuote = !empty($opts['manual_direct']);
    $dispatchQuote = static function () use ($kimThread, $rcpt, $subject, &$text, &$html, $templateOffer, $company, $person, $atts, $purchased, $key, $cust, $msg, $quoteGuard, $manualQuote, $tid, $offer): array {
        if (function_exists('flow_auto_link_contact_before_close')) {
            flow_auto_link_contact_before_close($tid);
        }
        $fresh = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
        if (is_array($fresh) && function_exists('flow_offer_customer_finish')) {
            [$text, $html] = flow_offer_customer_finish($text, $html, [
                'thread' => $fresh,
                'offer' => $templateOffer !== '' ? $templateOffer : $offer,
                'company' => $company,
                'key' => $key,
                'email' => $rcpt,
            ]);
        }
        if ($kimThread && function_exists('flow_system_mail_send')) {
            $mailOpts = [
                'to' => $rcpt,
                'subject' => $subject,
                'text' => $text,
                'html' => $html,
                'company' => 'branch',
                'from_email' => $person !== '' ? $person : flow_company_sender_email('branch'),
                'from_name' => flow_auto_from_name($templateOffer, $company),
                'job_type' => $templateOffer,
                'tags' => ['offert'],
                'attachments' => $atts,
                'branch_hs_kim' => true,
                'quote_guard' => $quoteGuard,
            ];
            if ($manualQuote) {
                $mailOpts['from_email'] = flow_company_sender_email('branch');
                $mailOpts['guard_mode'] = 'manual'; // manuellt tryck: inte köat av 5-minutersspärren (auto)
            }
            $sent = flow_system_mail_send($mailOpts);
            if (!empty($sent['ok']) && trim((string) ($sent['from'] ?? '')) === '') {
                $sent['from'] = $manualQuote ? flow_company_sender_email('branch') : ($person !== '' ? $person : flow_company_sender_email('branch'));
            }
            return $sent;
        }
        $replyGraph = (!$purchased && $templateOffer !== 'batteri' && $key !== 'sol_hq' && $cust['platform'] === '')
            ? (string) ($msg['graph_id'] ?? '')
            : '';
        return flow_outbound_graph_send($company, $rcpt, $subject, $html, true, $atts, [], [
            'from_name' => flow_auto_from_name($templateOffer, $company),
            'person_email' => $person,
            'branch_hs_kim' => $kimThread,
            // Batteri, solceller Huvudkontor, köpt lead och formulär: nytt mejl till kunden.
            // Köpt lead svarar inte i tråden: Graph-reply behåller annars mottagarna, inklusive Cc.
            'reply_to_graph_id' => $replyGraph,
            'strip_cc' => $purchased,
            'guard_seller' => true,
            'seller_msg' => $msg,
            'quote_guard' => $quoteGuard,
        ] + ($manualQuote ? ['guard_mode' => 'manual'] : []));
    };
    $dispatchLive = static function () use ($notisId, $dispatchQuote, $opts): array {
        $sent = function_exists('flow_notiser_send')
            ? flow_notiser_send($notisId, $dispatchQuote)
            : $dispatchQuote();
        if (!empty($sent['skipped']) && ($sent['reason'] ?? '') === 'notis-av') {
            if (flow_auto_quote_is_automatic($opts)) {
                $sent['__hold'] = 'notisen är avstängd';
                return $sent;
            }
            $sent = $dispatchQuote();
            if (function_exists('flow_notiser_record_send') && empty($sent['queued'])) {
                $sentOk = !empty($sent['ok']);
                flow_notiser_record_send($notisId, $sentOk, false, $sentOk ? '' : (string) ($sent['error'] ?? ''));
            }
        }
        return is_array($sent) ? $sent : ['ok' => false, 'error' => ''];
    };
    $drainDeadline = flow_quote_drain_tick_deadline();
    flow_quote_drain_mark('gate');
    if ($drainDeadline !== null && ($drainDeadline - microtime(true)) < 1) {
        return ['action' => 'retry', 'why' => 'tidsgrans', 'sent' => 0, 'ok' => false];
    }
    flow_quote_drain_running_step('graph_send');
    // Offertloggen prövar dubblettspärren (adress + ämne, 30 dagar) och märker raden skickar här, precis före utskicket.
    // Nej betyder dubblett, oläst spärr, eller att en annan körning hann före.
    if (isset($GLOBALS['_FLOW_OFFERT_LOGG_FORE_UTSKICK']) && is_callable($GLOBALS['_FLOW_OFFERT_LOGG_FORE_UTSKICK'])
        && !($GLOBALS['_FLOW_OFFERT_LOGG_FORE_UTSKICK'])($subject)) {
        return ['action' => 'hold', 'why' => 'offertloggen: redan skickad eller tagen', 'sent' => 0, 'ok' => false];
    }
    $clickKey = '';
    if ($manualQuote) {
        $clickKey = strtolower((string) preg_replace('/[^a-f0-9]/', '', (string) ($opts['send_key'] ?? '')));
        if (strlen($clickKey) > 64) {
            $clickKey = substr($clickKey, 0, 64);
        }
    }
    $sendOnceUsed = false;
    if ($manualQuote && $clickKey !== '' && function_exists('flow_send_once')) {
        $sendOnceUsed = true;
        $sentBox = null;
        if ($offerIdemKeys !== [] && function_exists('flow_send_once_peek')) {
            $clickPrior = flow_send_once_peek('offert-knapp', [$clickKey], 86400);
            if (!is_array($clickPrior) && flow_auto_quote_once_is_uncertain(flow_send_once_peek('offert', $offerIdemKeys, 600))) {
                return flow_auto_quote_uncertain_hold();
            }
        }
        $once = flow_send_once('offert-knapp', [$clickKey], 86400, static function () use (&$sentBox, $dispatchLive, $rcpt, $clickKey, $offerIdemKeys, $thread, $person, $offer): array {
            if (flow_auto_quote_uncertain_seen($offerIdemKeys)) {
                $alreadyOut = flow_quote_drain_fresh_sent_verdict($thread, $rcpt, $offer);
                if ($alreadyOut !== false) {
                    $sentBox = $alreadyOut === true
                        ? ['ok' => false, 'error' => 'redan skickad, se Skickat', '__sent_seen' => 1]
                        : ['ok' => false, 'error' => 'kunde inte läsa Skickat, försök igen', '__sent_unread' => 1];
                    throw new FlowSendOnceMiss();
                }
            }
            $sentBox = $dispatchLive();
            if (is_array($sentBox) && flow_auto_quote_send_fault_kind($sentBox) === 'uncertain') {
                flow_auto_quote_uncertain_once('offert-knapp', [$clickKey]);
                flow_auto_quote_uncertain_once('offert', $offerIdemKeys);
                flow_auto_quote_uncertain_seen_mark($offerIdemKeys);
                throw new FlowSendOnceHold();
            }
            if (!empty($sentBox['__hold']) || empty($sentBox['ok']) || !empty($sentBox['queued'])) {
                throw new FlowSendOnceMiss();
            }

            return ['ok' => true, 'from' => (string) ($sentBox['from'] ?? ''), 'to' => $rcpt];
        });
        if (!empty($once['duplicate'])) {
            $prior = is_array($once['result'] ?? null) ? $once['result'] : [];
            if (flow_auto_quote_once_is_uncertain($prior)) {
                return flow_auto_quote_uncertain_hold();
            }

            return [
                'action' => 'quoted',
                'duplicate_click' => true,
                'sent' => 0,
                'from' => (string) ($prior['from'] ?? ''),
                'to' => (string) ($prior['to'] ?? $rcpt),
                'key' => $key,
            ];
        }
        if (!empty($sentBox['__sent_seen']) || !empty($sentBox['__sent_unread'])) {
            return [
                'ok' => false,
                'sent' => 0,
                'action' => 'hold',
                'why' => !empty($sentBox['__sent_unread'])
                    ? 'kunde inte läsa Skickat, försök igen'
                    : 'redan skickad, se Skickat',
            ];
        }
        if (!empty($once['held'])) {
            return flow_auto_quote_uncertain_hold();
        }
        $sent = is_array($sentBox) ? $sentBox : ['ok' => false, 'error' => ''];
    } elseif (!$manualQuote && $offerIdemKeys !== [] && function_exists('flow_send_once')) {
        $sendOnceUsed = true;
        $sentBox = null;
        $once = flow_send_once('offert', $offerIdemKeys, 600, static function () use (&$sentBox, $dispatchLive, $thread, $person, $rcpt, $offer, $offerIdemKeys): array {
            // Färsk Skickat-läsning bara efter en osäker POST. Ett vanligt utskick
            // återanvänder tiominuterscachen och får inte ta Graph inne i send_once.
            if (flow_auto_quote_uncertain_seen($offerIdemKeys)) {
                $alreadyOut = flow_quote_drain_fresh_sent_verdict($thread, $rcpt, $offer);
                if ($alreadyOut === true) {
                    $sentBox = ['ok' => true, 'already_sent' => true, 'from' => $person];

                    return $sentBox;
                }
                if ($alreadyOut !== false) {
                    $sentBox = ['ok' => false, 'error' => 'kunde inte läsa Skickat, försök igen', '__sent_unread' => 1];
                    throw new FlowSendOnceMiss();
                }
            }
            $sentBox = $dispatchLive();
            $decision = flow_quote_send_uncertain_decision(
                is_array($sentBox) ? $sentBox : [],
                static function () use ($thread, $person, $rcpt, $offer): ?bool {
                    return flow_quote_drain_fresh_sent_verdict($thread, $rcpt, $offer);
                }
            );
            if ($decision === 'sent') {
                if (!is_array($sentBox)) {
                    $sentBox = [];
                }
                $sentBox['ok'] = true;
                $sentBox['already_sent'] = true;

                return ['ok' => true, 'already_sent' => true, 'from' => (string) ($sentBox['from'] ?? '')];
            }
            if ($decision === 'hold' || (is_array($sentBox) && flow_auto_quote_send_fault_kind($sentBox) === 'uncertain')) {
                flow_auto_quote_uncertain_once('offert', $offerIdemKeys);
                flow_auto_quote_uncertain_seen_mark($offerIdemKeys);
                throw new FlowSendOnceHold();
            }
            if (!empty($sentBox['__hold']) || empty($sentBox['ok']) || !empty($sentBox['queued'])) {
                throw new FlowSendOnceMiss();
            }
            return ['ok' => true, 'already_sent' => true, 'from' => (string) ($sentBox['from'] ?? '')];
        });
        if (!empty($once['held'])) {
            return flow_auto_quote_uncertain_hold();
        }
        if (!empty($once['duplicate'])) {
            $prior = is_array($once['result'] ?? null) ? $once['result'] : [];
            if (flow_auto_quote_once_is_uncertain($prior)) {
                return flow_auto_quote_uncertain_hold();
            }
            if (!empty($GLOBALS['_FLOW_QUOTE_SETTLE_DEFER'])) {
                return [
                    'action' => 'quoted',
                    'already_sent' => true,
                    'settle_only' => 1,
                    'sent' => 0,
                    'from' => (string) ($prior['from'] ?? $person),
                    'to' => $rcpt,
                    'offer' => $offer,
                    'company' => $company,
                    'label' => $label,
                    'name' => (string) ($cust['name'] ?? ''),
                    'email' => (string) ($cust['email'] ?? $rcpt),
                    'phone' => (string) ($cust['phone'] ?? ''),
                    'address' => (string) ($cust['address'] ?? ''),
                    'key' => $key,
                ];
            }
            $repeat = flow_offer_policy_repeat($thread, $msg, is_array($lead) ? $lead : [], $opts, $tid, $rcpt, $templateOffer);
            if ($repeat !== null) {
                return $repeat;
            }
            if (isset($bookAlready)) {
                $bookAlready($prior);
            }
            return flow_offer_already_sent_result();
        }
        $sent = is_array($sentBox) ? $sentBox : ['ok' => false, 'error' => ''];
    } else {
        $sent = $dispatchLive();
    }
    if (!empty($sent['__sent_unread'])) {
        return [
            'ok' => false,
            'sent' => 0,
            'action' => 'hold',
            'why' => 'kunde inte läsa Skickat, försök igen',
        ];
    }
    if (!empty($sent['__hold'])) {
        return $hold((string) $sent['__hold']);
    }
    if (!empty($sent['queued'])) {
        $jobId = (int) ($sent['id'] ?? $sent['queue_id'] ?? 0);
        $guardProduct = is_array($quoteGuard) ? (string) ($quoteGuard['product'] ?? $offer) : $offer;
        $guardIdem = is_array($quoteGuard) ? (string) ($quoteGuard['quote_idem'] ?? '') : '';
        if (function_exists('flow_quote_outbox_mark_guard_waiting')) {
            flow_quote_outbox_mark_guard_waiting($tid, $guardProduct, $guardIdem, $jobId);
        }

        return [
            'ok' => true,
            'queued' => true,
            'action' => 'waiting',
            'sent' => 0,
            'would_send' => false,
            'send_queue_id' => $jobId,
            'why' => 'send_guard_queued',
            'key' => $key,
        ];
    }
    if (empty($sent['ok'])) {
        $pause = flow_auto_quote_send_pause($sent);
        if ($pause !== '') {
            return flow_auto_quote_pause_result($thread, $msg, is_array($lead) ? $lead : [], $dry, $hold, $pause);
        }
        $failWhy = 'utskicket misslyckades (' . (string) ($sent['error'] ?? '') . ')';
        $fault = flow_auto_quote_send_fault_kind($sent);
        // Connect-fel startade aldrig POST och får vanlig retry, utan manuell spärr.
        if ($fault === 'never') {
            return [
                'action' => 'retry',
                'why' => $failWhy,
                'sent' => 0,
                'ok' => false,
                'thread' => (string) ($thread['id'] ?? ''),
            ];
        }
        // Timeout efter att POST startat kan redan vara levererat.
        // Kön gör om uncertain_hold till 600 s. Utan send_once finns ingen sådan rad,
        // och då gäller samma manuella spärr som tidigare.
        if ($fault === 'uncertain') {
            if (!$sendOnceUsed) {
                return $hold($failWhy);
            }

            return flow_auto_quote_uncertain_hold();
        }
        return $hold($failWhy);
    }
    flow_auto_quote_manual_clear($tid);
    $fromAddr = trim((string) ($sent['from'] ?? ''));
    if ($fromAddr === '') {
        $fromAddr = $person !== '' ? $person : flow_inkorg_sender($company);
    }
    // flow_quote_deliver_settle skriver sent efter påminnelsen, i samma transaktion.
    // Den rullas tillbaka om efterarbetet kraschar. Raden måste bli sent här, innan det långsamma.
    $commitProduct = $offer;
    if (is_array($quoteGuard) && trim((string) ($quoteGuard['product'] ?? '')) !== '') {
        $commitProduct = trim((string) $quoteGuard['product']);
    }
    if (function_exists('flow_quote_outbox_commit_sent')) {
        try {
            flow_quote_outbox_commit_sent($tid, $commitProduct, $fromAddr);
        } catch (Throwable $commitError) {
            error_log('quote_outbox commit_sent: ' . $commitError->getMessage());
            if (function_exists('flow_quote_outbox_commit_sent_rescue')) {
                try {
                    flow_quote_outbox_commit_sent_rescue($tid, $commitProduct, $fromAddr, $commitError);
                } catch (Throwable $rescueError) {
                    error_log('quote_outbox commit_sent rescue: ' . $rescueError->getMessage());
                }
            }
        }
    }
    if (isset($GLOBALS['_FLOW_QUOTE_AFTER_TRANSPORT']) && is_callable($GLOBALS['_FLOW_QUOTE_AFTER_TRANSPORT'])) {
        ($GLOBALS['_FLOW_QUOTE_AFTER_TRANSPORT'])($tid, $commitProduct, $fromAddr);
    }
    $deferSettle = !empty($GLOBALS['_FLOW_QUOTE_SETTLE_DEFER']);
    $autoSend = flow_auto_quote_is_automatic($opts);
    $sentHow = flow_auto_quote_sent_how($opts);
    $idem = $offerIdemKeys[0] ?? hash('sha256', "offert\n" . $tid . "\n" . mb_strtolower($rcpt) . "\n" . $offer);
    if ($manualQuote && $clickKey !== '') {
        $idem = hash('sha256', "offert\nmanual\n" . $tid . "\n" . $clickKey);
    }
    if (!$deferSettle && function_exists('flow_quote_send_commit')) {
        $party = function_exists('flow_snapshots_quote_party') ? flow_snapshots_quote_party($thread, $rcpt, $cust) : [];
        flow_quote_send_commit($tid, $fromAddr, $autoSend ? 'auto' : 'manual', $autoSend ? 'system' : flow_inbox_sent_actor('manual'), $offer, $idem, 'offert', $party);
    }
    if ($manualQuote && function_exists('flow_mail_queue_log_sent')) {
        flow_mail_queue_log_sent($rcpt, $fromAddr, $subject, $tid, $company, $offer);
    }
    if ($autoSend) {
        flow_auto_send_cap_record($rcpt);
    }
    if ($forcedOffer !== '') {
        $actor = trim((string) ($opts['force_actor'] ?? ''));
        if ($actor === '' || str_contains($actor, '@')) {
            $actor = 'hook';
        }
        flow_auto_note($tid, 'Produkten sattes manuellt till ' . $label . ' av ' . $actor . '.');
    }
    if ($manualAnswer === '' && $answer !== '') {
        flow_auto_note($tid, 'Kort svar: ' . $answer);
    }
    if ($answer !== '' && function_exists('flow_notiser_record_send')) {
        flow_notiser_record_send('svarsregler', true, false, '');
    }
    if (function_exists('flow_auto_link_contact_before_close')) {
        flow_auto_link_contact_before_close($tid);
    }
    flow_offer_close_unlock(static function () use ($company, $sent, $rcpt, $subject, $text, $key, $tid, $templateOffer, $purchased, $quoteCc): void {
        flow_outbound_record($company, $sent, $rcpt, $subject, $text . "\n\n[Bilaga: " . flow_auto_pdf_name($key) . ']', ['thread_id' => $tid, 'kind' => 'offert', 'status_after' => 'closed', 'from_name' => flow_auto_from_name($templateOffer, $company), 'cc' => $purchased ? [] : $quoteCc]);
    });
    // Påminnelse med kort länk «mail» till ärendet.
    $rem = flow_lead_find_reminder($tid, $cust['email']);
    if (is_array($rem) && function_exists('flow_send_once_remember') && function_exists('flow_offer_idem_keys')) {
        flow_send_once_remember('offert', flow_offer_idem_keys($tid, $rcpt, $templateOffer, (int) ($rem['id'] ?? 0)), 600, ['ok' => true, 'already_sent' => true, 'from' => $fromAddr]);
    }
    $createdNow = !empty($lead['reminder_created']);
    if ($deferSettle) {
        $rem = null;
    }
    try {
        if ($deferSettle) {
            throw new RuntimeException('skip');
        }
        if ($rem) {
            $rem = flow_auto_reminder_ensure_mail($rem, $tid);
            if (function_exists('flow_inkorg_lead_contact_from_reminder')) {
                flow_inkorg_lead_contact_from_reminder($tid, (int) ($rem['id'] ?? 0));
            }
            if (function_exists('flow_lead_reminder_apply_owner')) {
                $rem = flow_lead_reminder_apply_owner($rem, $offer, $company, $tid);
            }
            $given = trim((string) ($opts['customer_name'] ?? ''));
            if ($given !== '' && !flow_auto_company_name($given)) {
                $current = trim((string) ($rem['customer_name'] ?? ''));
                if ($current === '' || str_contains($current, '@') || flow_auto_company_name($current)) {
                    $rem = flow_update_reminder(flow_store(), (int) $rem['id'], ['customer' => $given]);
                }
            }
            throw new RuntimeException('skip');
        }
        // Påminnelseägaren ur samma uppslag som brevlådan (roll owner), annars avsändaren. Inga hårdkodade namn.
        $owner = function_exists('flow_quote_sender_for') ? flow_quote_sender_for($templateOffer, $company) : [];
        $who = (string) ($owner['reminder_owner_name'] ?? '');
        if ($who === '') {
            $who = (string) ($owner['name'] ?? '');
        }
        $fromShown = trim((string) ($msg['from_name'] ?? ''));
        if ($fromShown === '' || flow_auto_company_name($fromShown) || flow_auto_unresolved_name($fromShown)) {
            $fromShown = '';
        }
        $name = $cust['name'] !== '' ? $cust['name'] : ($cust['platform'] !== '' ? $custEmail : ($fromShown !== '' ? $fromShown : $custEmail));
        $url = flow_tenant_public_url('index.php?p=inkorg&id=') . rawurlencode($tid);
        $rem = flow_create_reminder(flow_store(), $name . ' – ' . $label, flow_today_start(), null, null, [
            'customer' => $name, 'email' => $custEmail, 'company' => $company, 'who' => $who,
            'phone' => flow_inkorg_auto_reminder_phone((string) ($cust['phone'] ?? '')),
            'address' => (string) ($cust['address'] ?? ''),
            'thread_id' => $tid,
            'require_postal' => true,
            'note' => (function_exists('flow_inkorg_reminder_seed_note') ? flow_inkorg_reminder_seed_note($msg, $thread, 'mail: ' . $url) : ('mail: ' . $url)),
        ]);
        $createdNow = is_array($rem) && empty($rem['reused']);
    } catch (Throwable $e) {
        if ($e->getMessage() !== 'skip') {
            flow_auto_note($tid, 'Påminnelsen kunde inte skapas: ' . $e->getMessage());
            $rem = null;
        }
    }
    if (is_array($rem) && function_exists('flow_kontakt_attach_reminder')) {
        flow_kontakt_attach_reminder(flow_store(), $rem, [
            'name' => (string) ($cust['name'] ?? ''),
            'email' => $custEmail,
            'phone' => (string) ($cust['phone'] ?? ''),
            'address' => (string) ($cust['address'] ?? ''),
            'require_postal' => true,
        ]);
    }
    if (is_array($rem) && function_exists('flow_inkorg_lead_contact_from_reminder')) {
        flow_inkorg_lead_contact_from_reminder($tid, (int) ($rem['id'] ?? 0));
    }
    if ($createdNow && is_array($rem) && (int) ($rem['id'] ?? 0) > 0 && empty($lead['reminder_created']) && function_exists('flow_inkorg_auto_reminder_after_quote')) {
        // Leadsteget skapar ingen påminnelse före offerten: knyt tråden och stäng syskon här i stället.
        flow_inkorg_auto_reminder_after_quote($tid, (int) $rem['id']);
    }
    if (!$deferSettle && function_exists('flow_auto_link_contact_before_close')) {
        flow_auto_link_contact_before_close($tid);
    }
    if (!$deferSettle) {
        flow_offer_close_unlock(static function () use ($tid): void {
            flow_inkorg_thread_set($tid, 'closed', null);
        });
    }
    $remOk = is_array($rem) && (int) ($rem['id'] ?? 0) > 0;
    $remText = $deferSettle ? 'Påminnelse skapad. ' : (!$remOk ? '' : ($createdNow ? 'Påminnelse skapad. ' : 'Påminnelse fanns redan. '));
    $phoneSkipped = trim((string) ($lead['phone_skipped'] ?? ''));
    if ($aiNotice !== '') {
        $sentNote = 'Offert (' . $label . ') skickad ' . $sentHow . ' från ' . $fromAddr . ' till ' . $rcpt . '. ' . $aiNotice;
    } elseif ($manualAnswer !== '') {
        $sentNote = 'Offert (' . $label . ') skickad ' . $sentHow . ' – med kort svar från ' . $fromAddr . ' till ' . $rcpt . '.';
    } else {
        $sentNote = 'Offert (' . $label . ') skickad ' . $sentHow . ' från ' . $fromAddr . ' till ' . $rcpt . '.';
    }
    flow_auto_note($tid, $sentNote . ' ' . $remText . ($phoneSkipped !== '' ? 'Telefonen sparades inte. ' : '') . 'Ärendet stängt.');
    if (!$deferSettle) {
        flow_auto_quote_sent_remember($tid, 'note', ['hit' => true, 'date' => flow_auto_sent_stamp(date('c'))], $offer);
    }
    if ($deferSettle) {
        $deferred = [
            'action' => 'quoted',
            'sent' => 1,
            'ok' => true,
            'from' => $fromAddr,
            'to' => $rcpt,
            'offer' => $offer,
            'company' => $company,
            'label' => $label,
            'key' => $key,
            'name' => (string) ($cust['name'] ?? ''),
            'email' => (string) ($cust['email'] ?? $rcpt),
            'phone' => (string) ($cust['phone'] ?? ''),
            'address' => (string) ($cust['address'] ?? ''),
            'subject' => $subject,
        ];
        if ($aiNotice !== '') {
            $deferred['ai_notice'] = $aiNotice;
        }
        if ($variant === 'kopt' || $variant === 'eget') {
            $deferred['mall'] = $variant === 'kopt' ? 'A' : 'B';
        }

        return $deferred;
    }
    $out = ['action' => 'quoted', 'key' => $key, 'reminder' => $remOk ? (int) $rem['id'] : 0, 'from' => $fromAddr, 'to' => $rcpt, 'sent' => 1, 'subject' => $subject];
    if ($aiNotice !== '') {
        $out['ai_notice'] = $aiNotice;
    }
    if ($variant === 'kopt' || $variant === 'eget') {
        $out['mall'] = $variant === 'kopt' ? 'A' : 'B';
    }
    return $out;

}
