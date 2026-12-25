<?php

declare(strict_types=1);

/**
 * Klassning av inkommande mejl: produkter, typ, tjänste- och köpsignaler.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_products(): array
{
    return ['solceller', 'batteri', 'elbilsladdare', 'support'];
}

/** Grok svarar med etikettnamn; bara etiketter som finns blir kvar. */
function flow_inkorg_tag_ids_from_names(array $names): array
{
    $out = [];
    foreach (flow_inkorg_tags() as $id => $t) {
        foreach ($names as $n) {
            if (is_string($n) && (mb_strtolower(trim($n)) === mb_strtolower((string) $t['name']) || strtolower(trim($n)) === strtolower((string) $id))) {
                $out[] = (string) $id;
            }
        }
    }
    return array_values(array_unique($out));
}

function flow_inkorg_classify(array $msg): array
{
    // Fast regel före xAI och före den obetalda butiksetiketten.
    if (function_exists('flow_form_order_labels')) {
        $formOrder = flow_form_order_labels($msg);
        if (is_array($formOrder)) {
            return flow_inkorg_finish_labels($formOrder, $msg);
        }
    }
    if (function_exists('flow_webshop_mail_labels')) {
        $shop = flow_webshop_mail_labels($msg);
        if (is_array($shop)) {
            return flow_inkorg_finish_labels($shop, $msg);
        }
    }
    $extraTags = [];
    $refineRule = null;
    foreach (flow_inkorg_rules_ordered() as $rule) {
        if ((string) ($rule['id'] ?? '') === 'builtin-webshop-order') {
            continue;
        }
        if (flow_inkorg_rule_matches($rule, $msg)) {
            if (!empty($rule['continue'])) {
                // «Bara etikett, fortsätt»: lägger till etiketter och prövar nästa regel.
                $extraTags = array_merge($extraTags, (array) ($rule['add_tags'] ?? []));
                if ((string) ($rule['type'] ?? '') === '') {
                    continue;
                }
            }
            // Förenklad hantering: en avsändarregel som ger Information passerar också Groks kontroll av om återkoppling
            // förväntas (needs_human), när Grok är ansluten. Utan Grok gäller regeln som förut.
            $refineKind = (string) ($rule['refine'] ?? '');
            if ($refineKind === '' && empty($rule['continue']) && flow_inkorg_type_new((string) ($rule['type'] ?? '')) === 'Information'
                && function_exists('flow_inkorg_auto_minimal') && flow_inkorg_auto_minimal()
                && function_exists('flow_inkorg_llm_config') && flow_inkorg_llm_config() !== null) {
                $refineKind = 'information';
            }
            if ($refineKind !== '') {
                // Avsändarregeln väljer kategori; Grok förfinar den. Mejlet går vidare som ett omatchat mejl.
                $extraTags = array_merge($extraTags, (array) ($rule['add_tags'] ?? []));
                $refineRule = ['kind' => $refineKind, 'rule_id' => (string) ($rule['id'] ?? ''), 'name' => (string) ($rule['name'] ?? '')];
                break;
            }
            $labels = [
                'type' => flow_inkorg_type_new((string) $rule['type']), 'action' => flow_inkorg_derived_action(flow_inkorg_type_new((string) $rule['type'])),
                'priority' => flow_inkorg_default_priority(flow_inkorg_type_new((string) $rule['type'])), 'confidence' => (int) $rule['confidence'],
                'source' => 'rule', 'rule_id' => (string) $rule['id'], 'reason' => 'Regel: ' . (string) ($rule['name'] ?? ''),
            ];
            if (!empty($rule['lead_sender'])) {
                $labels['lead_sender'] = true;
                $labels['lead'] = 'kopt';
            } elseif ((string) ($rule['lead'] ?? '') === 'eget' || (string) ($rule['lead'] ?? '') === 'kopt') {
                $labels['lead'] = (string) $rule['lead'];
            }
            $labels['add_tags'] = array_values(array_unique(array_merge($extraTags, (array) ($rule['add_tags'] ?? []))));
            // Regeln får säga eget eller köpt. Produkt och säljare kommer från Grok.
            unset($labels['assign'], $labels['offer'], $labels['product']);
            return flow_inkorg_finish_labels($labels, $msg);
        }
    }
    // Direktoffert-grind (src/inkorg/direktgrind.php) före Grok, före kodregeln för Wix och före spamkontrollen.
    // Testlead stannar i grinden (why=test) och går vidare som förut. Refine, historiska och redan klassade mejl prövas inte.
    $gate = null;
    $gateSkip = $refineRule !== null || !empty($msg['backfilled']) || flow_inkorg_already_classified($msg);
    if (!$gateSkip && function_exists('flow_inkorg_direct_quote_gate')) {
        $gate = flow_inkorg_direct_quote_gate($msg);
        // Ett mejl utan någon formulär-, URL-, val- eller köpsignal är inget lead: grinden har inget att säga och labels rörs inte.
        if ((string) $gate['why'] === 'ingen grind' || (empty($gate['pass']) && empty($gate['lead_source']) && (array) $gate['signals'] === [])) {
            $gate = null;
        } elseif (!empty($gate['pass'])) {
            return flow_inkorg_finish_labels(array_merge(
                flow_inkorg_wix_product_labels(['add_tags' => $extraTags], (string) $gate['offer']),
                ['source' => 'rule', 'reason' => 'Direktoffert-grind', 'confidence' => 100, 'gate' => flow_inkorg_gate_labels($gate)]
            ), $msg);
        }
    }
    $labels = flow_inkorg_classify_tail($msg, $extraTags, $refineRule, $gate);
    if ($gate !== null && !isset($labels['gate'])) {
        $labels['gate'] = flow_inkorg_gate_labels($gate);
    }

    return $labels;
}

/** Grindens utfall som sparas i labels['gate'] (pass 0 eller 1, orsak, leadkälla, frågor, enda produkt). */
function flow_inkorg_gate_labels(array $gate): array
{
    return [
        'pass' => !empty($gate['pass']) ? 1 : 0,
        'why' => (string) ($gate['why'] ?? ''),
        'lead_source' => !empty($gate['lead_source']) ? 1 : 0,
        'questions' => array_values(array_map('strval', (array) ($gate['questions'] ?? []))),
        'offer' => (string) ($gate['offer'] ?? ''),
        'checked_questions' => !empty($gate['pass']) ? 1 : 0,
    ];
}

/**
 * Resten av klassningen efter regler och grind: kodregler, testspärr, dmarc, spamkontroll, egna webbformulär och Grok.
 * $gate är grindens utfall när den sa nej (annars null). Köpta och formulärleads (lead_source) hoppar över spamkontrollen
 * och går i stället till Grok, som avgör spam och om något kräver åtgärd.
 */
function flow_inkorg_classify_tail(array $msg, array $extraTags, ?array $refineRule, ?array $gate): array
{
    if (function_exists('flow_lead_classify_before_model')) {
        $coded = flow_lead_classify_before_model($msg, $extraTags);
        if (is_array($coded)) {
            if ($refineRule !== null) {
                $coded['rule_id'] = $refineRule['rule_id'];
                $coded['refine'] = $refineRule['kind'];
            }
            return flow_inkorg_finish_labels($coded, $msg);
        }
    }
    $phpTest = function_exists('flow_test_lead_fields') ? flow_test_lead_fields($msg) : ['test' => false];
    $skipTest = function_exists('flow_lead_classify_skip_test') && flow_lead_classify_skip_test($msg);
    // Modell finns: example.test i tester ska köas som misslyckad klassning, inte låsas till Test.
    // Utan modell gäller den gamla spärren, så ett testlead inte blir en produkt.
    // En testkrok utan nyckel är inte en modell. example.org ska stanna på Test.
    // Konfigfil eller tick-dränering betyder att klassningen ska köas, inte låsas.
    $llmHasKey = flow_xai_key_current() !== null;
    // En riktig nyckel, tick-dränering, eller en testkrok når modellen.
    // «test i mejl» och en mejldomän som inte är bolagets (example.org) låses till Test även när kroken finns.
    // testflagga med krok ska klassas. Utan krok gäller spärren, så ett testlead inte blir en produkt.
    $callableModel = isset($GLOBALS['_FLOW_INKORG_LLM']) && is_callable($GLOBALS['_FLOW_INKORG_LLM']);
    $testReason = (string) ($phpTest['reason'] ?? '');
    $hardTest = false;
    if (!empty($phpTest['test'])) {
        if ($testReason === 'test i mejl') {
            $hardTest = true;
        } elseif ($testReason === 'mejldomän' && function_exists('flow_test_lead_domain_match')) {
            $testEmail = strtolower(trim((string) ($phpTest['email'] ?? '')));
            $at = strrpos($testEmail, '@');
            $testDomain = $at === false ? '' : substr($testEmail, $at + 1);
            $hardTest = $testDomain === '' || !flow_test_lead_domain_match($testDomain);
        }
    }
    $classifyModel = !empty($GLOBALS['_FLOW_CLASSIFY_DRAIN']) || $llmHasKey || ($callableModel && !$hardTest);
    // Utan krok låses varje testlead, så formulär inte blir en produkt. Med krok
    // låses bara «test i mejl» och en domän som inte är bolagets.
    $lockTest = !empty($phpTest['test']) && !$classifyModel && ($hardTest || !$callableModel);
    if (!$skipTest && $lockTest) {
        if (function_exists('flow_test_lead_log')) {
            flow_test_lead_log('offert', (string) ($phpTest['reason'] ?? 'test'), (string) ($phpTest['email'] ?? ''), (string) ($phpTest['phone'] ?? ''));
        }
        $labels = [
            'type' => 'Oklassad',
            'action' => 'svara',
            'priority' => 3,
            'confidence' => 100,
            'source' => 'test',
            'reason' => 'Test',
            'is_test' => true,
            'test_reason' => (string) ($phpTest['reason'] ?? 'test'),
            'add_tags' => array_values(array_unique(array_merge($extraTags, ['test']))),
        ];
        $done = flow_inkorg_finish_labels($labels, $msg);
        // «Ladbox lead» matchar inte produktformulären. Rubriken sätter ingen
        // produkt, så raden ska granskas. Kända produktlead lämnas.
        $wixTitle = function_exists('flow_inkorg_wix_form_title') ? flow_inkorg_wix_form_title($msg) : '';
        $leadSummary = function_exists('flow_inkorg_klassning_wix_lead_summary') && flow_inkorg_klassning_wix_lead_summary($msg);
        $wixKnown = function_exists('flow_inkorg_wix_known_product_offer') ? flow_inkorg_wix_known_product_offer($msg) : '';
        $wixSupport = (function_exists('flow_inkorg_wix_support_form') && flow_inkorg_wix_support_form($msg))
            || (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg));
        if ($wixTitle !== '' && !$leadSummary && $wixKnown === '' && !$wixSupport) {
            $done['needs_review'] = true;
            $done['offer'] = '';
        }

        return $done;
    }
    if (function_exists('flow_lead_purchased_dmarc_fail') && flow_lead_purchased_dmarc_fail($msg)
        && function_exists('flow_lead_parse_nordsolen') && flow_lead_parse_nordsolen($msg) !== null) {
        return flow_inkorg_finish_labels([
            'type' => 'Oklassad',
            'action' => 'svara',
            'priority' => 3,
            'confidence' => 0,
            'source' => 'none',
            'reason' => 'dmarc=fail',
            'add_tags' => array_values(array_unique($extraTags)),
        ], $msg);
    }
    // Deterministisk spamkontroll (KOM-113) före modellen. Hoppar över refine, historiska och redan klassade mejl.
    $spamSkip = $refineRule !== null || !empty($msg['backfilled']) || (function_exists('flow_inkorg_already_classified') && flow_inkorg_already_classified($msg));
    $leadSourceGate = $gate !== null && !empty($gate['lead_source']);
    if (!$spamSkip && !$leadSourceGate && function_exists('flow_inkorg_spam_precheck')) {
        $spam = flow_inkorg_spam_precheck($msg);
        if (is_array($spam)) {
            $spam['add_tags'] = array_values(array_unique($extraTags));
            return flow_inkorg_finish_labels($spam, $msg);
        }
    }
    // Egna webbformulär (KOM-121) är Ny lead före modellen. Ett formulärlead som grinden stoppade (lead_source) går i stället till
    // Grok, som får se frågan; regeln gäller då bara som reserv när Grok inte är ansluten.
    $ownFallback = null;
    if (!$spamSkip) {
        $own = flow_inkorg_own_webform_lead($msg);
        if (is_array($own)) {
            $own['add_tags'] = array_values(array_unique($extraTags));
            if (!$leadSourceGate) {
                return flow_inkorg_finish_labels($own, $msg);
            }
            $ownFallback = $own;
        }
    }
    $llm = null;
    // Bara intag utan krok eller tick lämnar xAI. Ett direkt anrop kör modellen.
    $defer = !empty($GLOBALS['_FLOW_CLASSIFY_INGEST'])
        && empty($GLOBALS['_FLOW_CLASSIFY_DRAIN'])
        && !(isset($GLOBALS['_FLOW_INKORG_LLM']) && is_callable($GLOBALS['_FLOW_INKORG_LLM']));
    $autoPath = !empty($GLOBALS['_FLOW_CLASSIFY_INGEST']) || !empty($GLOBALS['_FLOW_CLASSIFY_DRAIN']);
    if ($autoPath && (!empty($msg['backfilled']) || flow_inkorg_already_classified($msg))) {
        // Historiskt (backfilled) eller redan klassat: aldrig xAI i intag eller tick. En direkt, manuell åtgärd får fortfarande klassa.
        unset($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
        if (flow_inkorg_already_classified($msg)) {
            return (array) $msg['labels'];
        }

        return flow_inkorg_finish_labels([
            'type' => 'Oklassad', 'action' => 'svara', 'priority' => 3, 'confidence' => 0, 'source' => 'none',
            'reason' => 'Historiskt mejl, klassas inte automatiskt.', 'add_tags' => array_values(array_unique($extraTags)),
        ], $msg);
    }
    if ($defer && flow_inkorg_llm_config() !== null) {
        $GLOBALS['_FLOW_CLASSIFY_HANDOFF'] = true;
    } else {
        // Ett tidigare intag i samma process får inte göra om ett riktigt anrop till handoff.
        unset($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
        try {
            $llm = flow_inkorg_llm_classify($msg, $refineRule);
        } catch (Throwable $e) {
            $llm = null;
        }
    }
    if ($llm === null) {
        $configured = flow_inkorg_llm_config() !== null;
        if ($ownFallback !== null && !$configured) {
            return flow_inkorg_finish_labels($ownFallback + ['gate' => flow_inkorg_gate_labels((array) $gate)], $msg);
        }
        $labels = ['type' => 'Oklassad', 'action' => 'svara', 'priority' => 3, 'confidence' => 0, 'source' => 'none',
            'reason' => $configured ? 'Modellen svarade inte.' : 'Grok ej ansluten', 'add_tags' => array_values(array_unique($extraTags))];
        if ($configured) {
            $prev = (array) ($msg['labels'] ?? []);
            $handoff = !empty($GLOBALS['_FLOW_CLASSIFY_HANDOFF']);
            $budgetSkip = !empty($GLOBALS['_FLOW_CLASSIFY_BUDGET_SKIP']);
            unset($GLOBALS['_FLOW_CLASSIFY_BUDGET_SKIP']);
            $timeoutNow = !$handoff && !$budgetSkip && flow_inkorg_llm_transport_timeout();
            $labels['classify_error'] = flow_inkorg_llm_fail_reason();
            $labels['classify_timeout_count'] = (int) ($prev['classify_timeout_count'] ?? 0);
            if ($handoff || $budgetSkip) {
                $kept = trim((string) ($prev['classify_error'] ?? ''));
                $labels['classify_error'] = $kept !== '' ? $kept : 'xAI svarade inte';
                $prevMark = $prev['classify_timeout'] ?? null;
                if ($kept !== '' && ($prevMark === 1 || $prevMark === '1' || $prevMark === true)) {
                    $labels['classify_timeout'] = 1;
                    $labels['classify_timeout_at'] = (string) ($prev['classify_timeout_at'] ?? '');
                }
            } elseif ($timeoutNow) {
                $since = function_exists('flow_auto_classify_timeout_since') ? flow_auto_classify_timeout_since(true) : 0;
                $markedAt = function_exists('flow_auto_classify_clock') ? flow_auto_classify_clock() : time();
                if ($since > 0 && $markedAt < $since) {
                    $markedAt = $since;
                }
                $labels['classify_timeout'] = 1;
                $labels['classify_timeout_at'] = date('c', $markedAt);
                $labels['classify_timeout_count'] = (int) ($prev['classify_timeout_count'] ?? 0) + 1;
                flow_inkorg_classify_fellogg('classify_timeout');
                $giveUp = function_exists('flow_auto_classify_timeout_give_up') ? flow_auto_classify_timeout_give_up() : 2;
                if ($labels['classify_timeout_count'] >= $giveUp) {
                    $labels['type'] = 'Oklassad';
                    $labels['unclassified'] = true;
                    $labels['source'] = 'none';
                }
            }
            // En timeout är ett försök (xAI tar betalt även när svaret uteblir). Bara handoff och tidsbudget är inget anrop.
            $labels['classify_attempts'] = (int) ($prev['classify_attempts'] ?? 0) + (($handoff || $budgetSkip) ? 0 : 1);
            $realTry = !$handoff && !$budgetSkip && !empty($GLOBALS['_FLOW_CLASSIFY_DRAIN']);
            $labels['classify_real_attempts'] = (int) ($prev['classify_real_attempts'] ?? 0) + ($realTry ? 1 : 0);
            $labels['unclassified'] = true;
            $stamp = trim((string) ($prev['classify_error_at'] ?? ''));
            if ($stamp === '') {
                $clock = function_exists('flow_auto_classify_clock') ? flow_auto_classify_clock() : time();
                $stamp = date('c', $clock);
            }
            $labels['classify_error_at'] = $stamp;
        }
        return flow_inkorg_finish_labels($labels, $msg);
    }
    $llm['add_tags'] = array_values(array_unique(array_merge($extraTags, (array) ($llm['add_tags'] ?? []))));
    if ($gate !== null) {
        $llm['gate'] = flow_inkorg_gate_labels($gate);
    }
    return flow_inkorg_finish_labels($llm, $msg);
}

/** Osäker eller tyst modell. Då får varken källa eller formulärrubrik sätta en produkt. */
function flow_inkorg_model_missed(array $labels): bool
{
    $src = (string) ($labels['source'] ?? '');
    if ($src === 'none') {
        return true;
    }

    return $src === 'llm' && ((int) ($labels['confidence'] ?? 0) < flow_inkorg_review_min_confidence() || !empty($labels['needs_review']));
}

/**
 * KOM-113: spamkontrollen (precheck) har avgjort Skräp. Då får inga senare regler skriva över typen,
 * även om texten innehåller serviceord («sungrow») eller formulärfraser. Gäller bara source precheck;
 * Skräp från andra källor (regel, modell, personal) följer vanliga regler.
 */
function flow_inkorg_spam_label_kept(array $labels): bool
{
    return (string) ($labels['source'] ?? '') === 'precheck';
}

function flow_inkorg_finish_labels(array $labels, array $msg): array
{
    // Butiksregeln har redan valt Order eller Information. Senare lager får inte
    // göra om en betald order till lead eller åtgärd.
    if ((string) ($labels['rule_id'] ?? '') === 'builtin-webshop-order') {
        $shopType = flow_inkorg_type_new((string) ($labels['type'] ?? ''));
        if ($shopType === 'Order' || $shopType === 'Information') {
            $labels['type'] = $shopType;
            $labels['needs_review'] = (int) ($labels['confidence'] ?? 0) < flow_inkorg_review_min_confidence();

            return $labels;
        }
    }
    // KOM-113: precheck-Skräp returneras orört (typ, källa, orsak, confidence 95, needs_review false).
    // Ingen efterföljande apply-funktion får ändra typen.
    if (flow_inkorg_spam_label_kept($labels)) {
        return $labels;
    }
    if (flow_inkorg_form_is_existing_support($msg) && !flow_inkorg_classify_pending($labels)) {
        $labels['type'] = 'Kräver åtgärd från oss';
        $labels['action'] = flow_inkorg_derived_action('Kräver åtgärd från oss');
        $labels['priority'] = flow_inkorg_default_priority('Kräver åtgärd från oss');
        $labels['intent'] = 'annat';
        unset($labels['lead']);
        $labels['offer'] = '';
        $labels['reason'] = 'Formulär: Support till befintlig kund';
    }
    if ((string) ($labels['type'] ?? '') === 'Information') {
        $labels['product'] = '';
        $drop = ['sol', 'batteri', 'elbilsladdare', 'servicejobb'];
        $labels['add_tags'] = array_values(array_filter(
            array_map('strval', (array) ($labels['add_tags'] ?? [])),
            static fn(string $id): bool => !in_array($id, $drop, true)
        ));
    }
    if (function_exists('flow_inkorg_purchase_apply') && (string) ($labels['source'] ?? '') === 'rule' && (int) ($labels['confidence'] ?? 0) >= flow_inkorg_review_min_confidence() && empty($labels['needs_review'])) {
        $labels = flow_inkorg_purchase_apply($labels, $msg);
    }
    if (flow_inkorg_is_customer_type((string) $labels['type'])) {
        $labels['priority'] = flow_inkorg_default_priority((string) $labels['type']);
    }
    // Etikett per produkt (synlig mappning på Regler och inställningar).
    $map = (array) (flow_inkorg_settings()['product_tags'] ?? []);
    foreach (array_filter(array_map('trim', explode(',', (string) ($labels['product'] ?? '')))) as $prod) {
        if (!empty($map[$prod])) {
            $labels['add_tags'] = array_values(array_unique(array_merge((array) ($labels['add_tags'] ?? []), [(string) $map[$prod]])));
        }
    }
    $labels['needs_review'] = (int) ($labels['confidence'] ?? 0) < flow_inkorg_review_min_confidence();
    $modelMiss = flow_inkorg_model_missed($labels);
    if ($modelMiss) {
        $labels['offer'] = '';
        $labels['product'] = '';
        $labels['needs_review'] = true;
        $reason = (string) ($labels['reason'] ?? '');
        if (!str_starts_with($reason, 'Regel:') && !str_starts_with($reason, 'Formulär:') && $reason !== 'Grok ej ansluten') {
            $labels['reason'] = 'Behöver granskas';
        }
    }
    if (function_exists('flow_lead_message_is_own') && flow_lead_message_is_own($msg)) {
        if ((string) ($labels['type'] ?? '') === 'Ny lead' || array_key_exists('lead', $labels)) {
            $labels['lead'] = 'eget';
        }
    }
    if (function_exists('flow_lead_seller_learn_from_labels')) {
        flow_lead_seller_learn_from_labels($msg, $labels);
    }
    $labels = flow_inkorg_service_labels($labels, $msg);
    if (function_exists('flow_test_lead_stamp_labels')) {
        $labels = flow_test_lead_stamp_labels($labels, $msg);
    }
    if (function_exists('flow_inkorg_wix_support_apply')) {
        $labels = flow_inkorg_wix_support_apply($labels, $msg);
    }
    if (function_exists('flow_inkorg_form_answer_apply')) {
        $labels = flow_inkorg_form_answer_apply($labels, $msg);
    }
    if (function_exists('flow_inkorg_wix_known_product_apply')) {
        $labels = flow_inkorg_wix_known_product_apply($labels, $msg);
    }
    if (function_exists('flow_inkorg_calculator_form_apply')) {
        $labels = flow_inkorg_calculator_form_apply($labels, $msg);
    }
    $labels = flow_inkorg_purchased_lead_type_apply($labels, $msg);
    if (function_exists('flow_lead_classify_finish')) {
        $labels = flow_lead_classify_finish($labels, $msg);
    }

    return flow_inkorg_manual_action_apply($labels, $msg);
}

/**
 * En befintlig kund med fel, service, reklamation eller fakturafråga och utan köpintresse är Service eller Support, inte Ny lead.
 * Ödrift, långsam laddning och fjärrfelsökning av en anläggning som redan finns ingår.
 */
function flow_inkorg_service_prompt_line(): string
{
    $line = 'En befintlig kund med fel, service, reklamation eller fakturafråga och utan köpintresse är type Service eller Support, inte Ny lead.';
    $extra = flow_inkorg_prompt_part('service_extra');

    return $extra === '' ? $line : $line . ' ' . $extra;
}

function flow_inkorg_message_blob(array $msg): string
{
    return mb_strtolower(trim((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '')));
}

/** Text som är service på en befintlig anläggning, inte en förfrågan om att köpa. */
function flow_inkorg_service_keywords(string $text): bool
{
    return preg_match('/ö\s*-?\s*drift|odrift|laddhastighet|sungrow|felsök|felsok|reklamation|befintlig(?:a)?\s+(?:anläggning|anlaggning|installation)|laddningen\s+är\s+långsam|långsam(?:t)?\s+ladd/iu', $text) === 1;
}

/** Uttalat köp. «installerade» i dåtid räknas inte. */
function flow_inkorg_explicit_purchase(string $text): bool
{
    return preg_match('/\boffert\b|\bpris\b|vad\s+kostar|vill\s+(?:köpa|kopa|ha)|beställ|bestall/iu', $text) === 1;
}

function flow_inkorg_sales_class_name(string $type): string
{
    $raw = trim($type);
    $blocked = ['Service', 'Support', 'Reklamation', 'Fel', 'Oklassad', 'Kräver åtgärd från oss'];
    if (in_array($raw, $blocked, true)) {
        return $raw;
    }
    $mapped = flow_inkorg_type_new($raw);
    if (in_array($mapped, $blocked, true)) {
        return $mapped;
    }
    return '';
}

/**
 * Köpintresse: Ny lead som vill köpa, eller ett uttalat offert- eller prisönskemål.
 * Serviceord utan sådant önskemål är inte köpintresse, även om klassningen säger kop.
 */
function flow_inkorg_purchase_interest(array $msg): bool
{
    $text = flow_inkorg_message_blob($msg);
    if (flow_inkorg_service_keywords($text) && !flow_inkorg_explicit_purchase($text)) {
        return false;
    }
    $labels = (array) ($msg['labels'] ?? []);
    if ((string) ($labels['intent'] ?? '') === 'kop') {
        return true;
    }
    $offer = (string) ($labels['offer'] ?? '');
    if (in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        return true;
    }
    if (function_exists('flow_inkorg_form_quote_offer')) {
        $form = flow_inkorg_form_quote_offer($msg);
        if (in_array($form, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            return true;
        }
    }
    return flow_inkorg_explicit_purchase($text);
}

/** «klassen är X» när meddelandets klass aldrig får ge offert eller påminnelse, annars ''. Delas av skyddet och knapparna. */
function flow_inkorg_sales_class_block(array $msg): string
{
    $class = flow_inkorg_sales_class_name((string) (((array) ($msg['labels'] ?? []))['type'] ?? ''));

    return $class !== '' ? 'klassen är ' . $class : '';
}

/**
 * Klassorsaken som stoppar «Skicka offert» på tråden, annars ''. Samma meddelande och samma beslut som skyddet i
 * flow_quote_build (flow_auto_quote_lead_message + flow_inkorg_sales_class_block), så knappen och nekningen inte glider isär.
 */
function flow_inkorg_quote_class_block(array $thread): string
{
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : (array) ($thread['first'] ?? []);

    return flow_inkorg_sales_class_block($msg);
}

/**
 * Tom sträng när påminnelse och offert får skapas.
 * Roten till Vallentuna 18/10: Grok satte Ny lead på ett serviceärende (ödrift, långsam
 * laddning, Sungrow på distans). flow_auto_on_message skapade då påminnelse via
 * flow_lead_process så snart typen var Ny lead, utan krav på köpintresse.
 * purchase_blocked stoppar bara omklassning till lead. HS-import är fryst och
 * Kontakter skapar ingen påminnelse. Graph-synken anropar flow_auto_on_message.
 */
function flow_inkorg_sales_block_reason(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $classWhy = flow_inkorg_sales_class_block($msg);
    if ($classWhy !== '') {
        return $classWhy;
    }
    $type = flow_inkorg_type_new(trim((string) ($labels['type'] ?? '')));
    $text = flow_inkorg_message_blob($msg);
    if (function_exists('flow_inkorg_wix_battery_extension') && flow_inkorg_wix_battery_extension($text)) {
        return 'utökning av batteri';
    }
    $service = flow_inkorg_service_keywords($text) && !flow_inkorg_explicit_purchase($text);
    $leadish = $type === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || (string) ($labels['lead'] ?? '') === 'kopt';
    if ($leadish && ($service || !flow_inkorg_purchase_interest($msg))) {
        return $service ? 'service utan köpintresse' : 'lead utan köpintresse';
    }
    if ($service) {
        return 'service utan köpintresse';
    }
    return '';
}

/** Service i inkorgen när texten är fel eller service utan köpintresse. */
function flow_inkorg_service_labels(array $labels, array $msg): array
{
    // KOM-113: spamkontrollen (precheck) har redan avgjort Skräp. Serviceord i texten, t.ex. «sungrow»
    // i ett nyhetsbrev, får inte skriva över precheck-Skräp. Tidig return före nyckelorden.
    if (flow_inkorg_spam_label_kept($labels)) {
        return $labels;
    }
    if ((string) ($labels['rule_id'] ?? '') === 'builtin-webshop-order') {
        return $labels;
    }
    if (flow_inkorg_classify_pending($labels)) {
        return $labels;
    }
    if (function_exists('flow_lead_purchased_material') && flow_lead_purchased_material($msg)) {
        return $labels;
    }
    // finish_labels har redan gjort Service till åtgärd. Ett andra anrop vid intag får inte skriva tillbaka Service.
    if (!empty($labels['manual_action'])) {
        return $labels;
    }
    if (function_exists('flow_inkorg_wix_rule_locked') && flow_inkorg_wix_rule_locked($labels)) {
        return $labels;
    }
    $text = flow_inkorg_message_blob($msg);
    if (!flow_inkorg_service_keywords($text) || flow_inkorg_explicit_purchase($text)) {
        return $labels;
    }
    $labels['type'] = 'Kräver åtgärd från oss';
    $labels['action'] = flow_inkorg_derived_action('Kräver åtgärd från oss');
    $labels['priority'] = flow_inkorg_default_priority('Kräver åtgärd från oss');
    $labels['intent'] = 'annat';
    $labels['offer'] = '';
    unset($labels['lead']);
    $labels['reason'] = 'Befintlig kund utan köpintresse';

    return $labels;
}

/**
 * Redan klassat: en riktig typ från modell, regel, personal eller panel. Tickens klassning och intaget
 * anropar aldrig xAI igen för ett sådant mejl. Oklassad, tom eller väntande (classify_error) är inte klassat.
 */
function flow_inkorg_already_classified(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    if (flow_inkorg_classify_pending($labels) || trim((string) ($labels['classify_error'] ?? '')) !== '') {
        return false;
    }
    if (trim((string) ($labels['panel_choice'] ?? '')) !== '') {
        return true;
    }
    $type = flow_inkorg_type_new((string) ($labels['type'] ?? ''));
    if ($type === '' || $type === 'Oklassad') {
        return false;
    }

    return in_array((string) ($labels['source'] ?? ''), ['llm', 'rule', 'manual', 'panel'], true);
}

/** xAI svarade inte. Tråden ska stanna Oklassad och prövas om, inte låsas till en typ. */
function flow_inkorg_classify_pending(array $labels): bool
{
    if (!empty($labels['unclassified'])) {
        return true;
    }

    return (string) ($labels['source'] ?? '') === 'none' && flow_inkorg_type_new((string) ($labels['type'] ?? '')) === 'Oklassad';
}

function flow_inkorg_message_text(array $msg): string
{
    return trim((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? ''));
}

/** Växelriktare, DC-laddare, snabbladdare och reservdelar är inte en offertprodukt. */
function flow_inkorg_other_hardware(string $text): bool
{
    return preg_match('/växelriktare|\binverters?\b|dc[-\s]?laddare|snabbladd|\bccs\b|reservdel/iu', $text) === 1;
}

/**
 * Tydligt huvudönskemål om Elbilsladdare, sol eller batteri.
 * Orden växelriktare, DC-laddare, snabbladdare, CCS och reservdel räknas inte som det.
 */
function flow_inkorg_clear_core_wish(string $text): bool
{
    $stripped = preg_replace('/växelriktare|\binverters?\b|dc[-\s]?laddare|snabbladd\p{L}*|\bccs\b|reservdel\p{L}*/iu', ' ', $text) ?? $text;
    $core = 'laddbox|ladbox|elbilsladd\p{L}*|laddstolpe|hemmaladdare|solcell\p{L}*|solpanel\p{L}*|batter\p{L}*';
    if (preg_match('/(?:offert|pris(?:et|er)?|vad\s+kostar|vill\s+(?:köpa|kopa|ha)|beställ|bestall|intresserad\s+av|mailoffert).{0,80}(?:' . $core . ')/iu', $stripped) === 1) {
        return true;
    }
    if (preg_match('/(?:' . $core . ').{0,50}(?:offert|pris)/iu', $stripped) === 1) {
        return true;
    }
    if (preg_match('/(?:^|\n)\s*(?:produkt|product|intresse|önskemål|onskemal|tjänst|tjanst)\s*[:：]\s*[^\n]{0,60}(?:' . $core . ')/iu', $stripped) === 1) {
        return true;
    }

    return preg_match('/offert på\s+(?:' . $core . ')/iu', $stripped) === 1;
}

/** @param array<string, mixed> $labels @return array<string, mixed> */
function flow_inkorg_manual_action_labels(array $labels, string $reason): array
{
    $labels['type'] = 'Kräver åtgärd från oss';
    $labels['action'] = flow_inkorg_derived_action('Kräver åtgärd från oss');
    $labels['priority'] = flow_inkorg_default_priority('Kräver åtgärd från oss');
    $labels['intent'] = 'annat';
    $labels['offer'] = '';
    $labels['product'] = '';
    unset($labels['lead']);
    $drop = ['sol', 'batteri', 'elbilsladdare', 'support'];
    $labels['add_tags'] = array_values(array_filter(
        array_map('strval', (array) ($labels['add_tags'] ?? [])),
        static fn (string $id): bool => !in_array($id, $drop, true)
    ));
    if ($reason !== '') {
        $labels['reason'] = mb_substr($reason, 0, 200);
    }
    $labels['manual_action'] = true;

    return $labels;
}

/** Ingen lämplig klassning: Oklassad med fast orsak, granskas av människa. Ingen offert eller påminnelse skapas. */
function flow_inkorg_no_fit_labels(array $labels): array
{
    $labels['type'] = 'Oklassad';
    $labels['action'] = flow_inkorg_derived_action('Oklassad');
    $labels['priority'] = flow_inkorg_default_priority('Oklassad');
    $labels['intent'] = 'annat';
    $labels['offer'] = '';
    $labels['product'] = '';
    unset($labels['lead']);
    $drop = ['sol', 'batteri', 'elbilsladdare', 'support'];
    $labels['add_tags'] = array_values(array_filter(
        array_map('strval', (array) ($labels['add_tags'] ?? [])),
        static fn (string $id): bool => !in_array($id, $drop, true)
    ));
    $labels['reason'] = FLOW_INKORG_LLM_NO_FIT;
    $labels['needs_review'] = true;

    return $labels;
}

/**
 * Köpt leadunderlag är alltid Ny lead. Osäker produkt töms till Behöver granskas,
 * typen stannar. En manuell typ, Oklassad och Skräp rörs inte.
 *
 * @param array<string, mixed> $labels
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_purchased_lead_type_apply(array $labels, array $msg): array
{
    if ((string) ($labels['source'] ?? '') === 'manual') {
        return $labels;
    }
    if (flow_inkorg_classify_pending($labels)) {
        return $labels;
    }
    if (!function_exists('flow_lead_purchased_material') || !flow_lead_purchased_material($msg)) {
        return $labels;
    }
    if (flow_inkorg_type_new((string) ($labels['type'] ?? '')) === 'Skräp') {
        return $labels;
    }
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['lead'] = 'kopt';
    $labels['action'] = flow_inkorg_derived_action('Ny lead');
    $labels['priority'] = flow_inkorg_default_priority('Ny lead');
    unset($labels['manual_action']);
    $floor = flow_inkorg_review_min_confidence();
    $conf = (int) ($labels['confidence'] ?? 0);
    $offer = (string) ($labels['offer'] ?? '');
    $known = function_exists('flow_auto_offer_is')
        ? flow_auto_offer_is($offer)
        : in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true);
    if (!$known) {
        $product = mb_strtolower((string) ($labels['product'] ?? ''));
        $known = preg_match('/solcell|batteri|elbilsladdare|laddbox/u', $product) === 1;
    }
    if ($conf >= $floor && $known) {
        return $labels;
    }
    $labels['needs_review'] = true;
    $labels['reason'] = 'Behöver granskas';
    $labels['offer'] = '';
    $labels['product'] = '';
    $drop = ['sol', 'batteri', 'elbilsladdare', 'support'];
    $labels['add_tags'] = array_values(array_filter(
        array_map('strval', (array) ($labels['add_tags'] ?? [])),
        static fn (string $id): bool => !in_array($id, $drop, true)
    ));

    return $labels;
}

/**
 * Direktoffert-grinden sa nej till ett lead från formulär eller köpt källa (labels['gate'], pass 0, lead_source 1) och Grok
 * klassade det som Kräver åtgärd från oss. Skräp från Grok gäller. Ett formulärlead är ändå en lead: typen blir Ny lead (intent kop,
 * offer = grindens enda produkt om det fanns en) så att påminnelse skapas. Offerten hålls i QuoteEngine (gate.kept=1).
 * Svar, test, support, befintlig kund och manuella val rörs inte. null = ingen ändring.
 *
 * @param array<string, mixed> $labels
 * @param array<string, mixed> $msg
 * @return array<string, mixed>|null
 */
function flow_inkorg_gate_keep_lead(array $labels, array $msg): ?array
{
    $gate = $labels['gate'] ?? null;
    if (!is_array($gate) || !empty($gate['pass']) || empty($gate['lead_source'])) {
        return null;
    }
    if (in_array((string) ($gate['why'] ?? ''), ['svar', 'test', 'ingen grind'], true)) {
        return null;
    }
    if ((string) ($labels['source'] ?? '') !== 'llm' || !empty($labels['manual_action']) || flow_inkorg_classify_pending($labels)) {
        return null;
    }
    $type = flow_inkorg_type_new((string) ($labels['type'] ?? ''));
    // Grok avgör spam: Skräp gäller. Bara Kräver åtgärd från oss blir Ny lead.
    if ($type !== 'Kräver åtgärd från oss') {
        return null;
    }
    if (in_array((string) ($labels['reason'] ?? ''), ['Befintlig kund utan köpintresse', 'Formulär: Support till befintlig kund'], true)
        || (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg))) {
        return null;
    }
    $offer = (string) ($gate['offer'] ?? '');
    if (!in_array($offer, ['laddbox', 'batteri'], true)) {
        $offer = '';
    }
    $map = function_exists('flow_inkorg_wix_product_map') ? flow_inkorg_wix_product_map($offer) : ['product' => '', 'tag' => '', 'primary' => ''];
    $drop = ['sol', 'batteri', 'elbilsladdare', 'support'];
    $tags = array_values(array_filter(array_map('strval', (array) ($labels['add_tags'] ?? [])), static fn (string $id): bool => !in_array($id, $drop, true)));
    if ($map['tag'] !== '') {
        $tags[] = $map['tag'];
    }
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['offer'] = $offer;
    $labels['product'] = $map['product'];
    $labels['lead'] = (string) ($labels['lead'] ?? '') === 'kopt' ? 'kopt' : 'eget';
    $labels['action'] = flow_inkorg_derived_action('Ny lead');
    $labels['priority'] = flow_inkorg_default_priority('Ny lead');
    $labels['add_tags'] = array_values(array_unique($tags));
    $labels['reason'] = 'Lead från formulär behålls (grinden: ' . (string) ($gate['why'] ?? '') . ')';
    $labels['needs_review'] = (int) ($labels['confidence'] ?? 0) < flow_inkorg_review_min_confidence();
    $labels['gate']['kept'] = 1;
    unset($labels['manual_action']);

    return $labels;
}

/**
 * PHP-spärr, oberoende av vad xAI valde.
 * Timeout och ogiltigt svar (Oklassad) rörs inte. En manuell typ rörs inte.
 *
 * @param array<string, mixed> $labels
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_manual_action_apply(array $labels, array $msg): array
{
    if ((string) ($labels['source'] ?? '') === 'manual') {
        return $labels;
    }
    if (flow_inkorg_classify_pending($labels)) {
        return $labels;
    }
    if (function_exists('flow_lead_purchased_material') && flow_lead_purchased_material($msg)) {
        return flow_inkorg_purchased_lead_type_apply($labels, $msg);
    }
    $kept = flow_inkorg_gate_keep_lead($labels, $msg);
    if ($kept !== null) {
        return $kept;
    }
    $text = flow_inkorg_message_text($msg);
    if (flow_inkorg_other_hardware($text) && !flow_inkorg_clear_core_wish($text)) {
        $kept = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
        // Växelriktare i en restnoterad leverantörsorder ska inte skriva över ärende-motorns typ.
        if (!in_array($kept, ['Kräver åtgärd från oss', 'Information', 'Order', 'Service', 'Support', 'Skräp'], true)) {
            return flow_inkorg_no_fit_labels($labels);
        }
    }
    $type = flow_inkorg_type_new((string) ($labels['type'] ?? ''));
    if ($type === 'Oklassad' && (string) ($labels['reason'] ?? '') === FLOW_INKORG_LLM_NO_FIT) {
        return $labels;
    }
    if ((string) ($labels['source'] ?? '') !== 'llm') {
        return $labels;
    }
    $floor = flow_inkorg_review_min_confidence();
    if ((int) ($labels['confidence'] ?? 0) < $floor) {
        return flow_inkorg_manual_action_labels($labels, 'Behöver granskas');
    }
    $offer = (string) ($labels['offer'] ?? '');
    $known = function_exists('flow_auto_offer_is')
        ? flow_auto_offer_is($offer)
        : in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true);
    if ($type === 'Ny lead' && !$known && !flow_inkorg_clear_core_wish($text)) {
        return flow_inkorg_no_fit_labels($labels);
    }

    return $labels;
}

// ---------- intag ----------
