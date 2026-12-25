<?php

declare(strict_types=1);

/**
 * Åtgärder i Inkorgen (flow_inkorg_action), efteråtgärder och omklassning.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_action(string $action): string
{
    if (!function_exists('flow_inbox_case_owns')) {
        require_once dirname(__DIR__) . '/Inbox/Domain/InboxCase.php';
    }
    if (flow_inbox_case_owns($action)) {
        return flow_inbox_case_action($action);
    }
    $p = $_POST;
    switch ($action) {
        case 'inkorg.relabel':
            unset($GLOBALS['_FLOW_INKORG_LEARN']);
            $row = flow_inkorg_relabel((string) ($p['id'] ?? ''), ['type' => $p['type'] ?? '', 'action' => $p['label_action'] ?? '', 'priority' => $p['priority'] ?? 3], flow_inkorg_me());
            $learn = flow_inkorg_learn_take();
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $row['id'], 'labels' => $row['labels']];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $row['id']];
            if ($learn !== null) {
                $token = flow_inkorg_learn_remember($learn);
                $GLOBALS['_FLOW_LAST_ROW']['learn'] = true;
                $GLOBALS['_FLOW_LAST_ROW']['undo'] = $token;
                return flow_copy('Sparat – Grok lär sig av detta', 'Sparat. Automatiken lär sig av detta.');
            }
            return 'Etiketter sparade.';
        case 'inkorg.sender_rules_import':
            flow_inkorg_require_admin();
            $dry = (string) ($p['dry'] ?? '1') !== '0';
            $imp = flow_inkorg_sender_rules_import($dry);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            if ($dry) {
                return 'Förhandsvisning: ' . count($imp['add']) . ' nya, ' . count($imp['skip']) . ' finns redan.';
            }
            return count($imp['add']) . ' regler inlagda, ' . count($imp['skip']) . ' fanns redan.';
        case 'inkorg.rule_save':
            flow_inkorg_require_admin();
            $conds = [];
            foreach ((array) ($p['c_field'] ?? []) as $i => $fld) {
                $conds[] = ['field' => (string) $fld, 'header' => (string) (($p['c_header'] ?? [])[$i] ?? ''), 'op' => (string) (($p['c_op'] ?? [])[$i] ?? ''), 'value' => (string) (($p['c_value'] ?? [])[$i] ?? '')];
            }
            $typeIn = (string) ($p['type'] ?? '');
            $r = flow_inkorg_rule_save(['id' => $p['id'] ?? '', 'name' => $p['name'] ?? '', 'match' => $p['match'] ?? 'all', 'conditions' => $conds,
                'refine' => str_starts_with($typeIn, 'refine:') ? substr($typeIn, 7) : '',
                'type' => $typeIn, 'action' => $p['label_action'] ?? '', 'priority' => $p['priority'] ?? '', 'confidence' => $p['confidence'] ?? 100, 'product' => !empty($p['product']), 'add_tags' => (array) ($p['add_tags'] ?? []), 'continue' => !empty($p['continue']), 'assign' => (string) ($p['assign'] ?? '')]);
            $GLOBALS['_FLOW_LAST_ROW'] = $r;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Regeln sparad.';
        case 'inkorg.send_quote':
            $tid = (string) ($p['thread'] ?? '');
            $dry = (string) ($p['dry'] ?? '1') !== '0';
            $manualNow = (string) ($p['manual_now'] ?? '') === '1';
            $req = ['thread_id' => $tid, 'dry' => $dry ? '1' : '0'];
            if ($manualNow && !$dry) {
                $req['manual_now'] = '1';
                $sendKey = strtolower((string) preg_replace('/[^a-f0-9]/', '', (string) ($p['send_key'] ?? '')));
                if (strlen($sendKey) > 64) {
                    $sendKey = substr($sendKey, 0, 64);
                }
                if ($sendKey !== '') {
                    $req['send_key'] = $sendKey;
                }
            }
            if ((string) ($p['template_only'] ?? '') === '1') {
                $forced = function_exists('flow_inkorg_force_offer') ? flow_inkorg_force_offer((string) ($p['product'] ?? '')) : '';
                if ($forced === '') {
                    throw new InvalidArgumentException('Offerten skickas bara för Solceller, Batteri eller Elbilsladdare.');
                }
                $req['template_only'] = '1';
                $req['force_product'] = '1';
            }
            if (array_key_exists('product', $p)) {
                $req['product'] = (string) $p['product'];
            }
            if (array_key_exists('force_product', $p)) {
                $req['force_product'] = $p['force_product'];
            }
            unset($req['force_already_out'], $req['override_reason']);
            if (!$dry && (string) ($p['confirm_risk'] ?? '') === '1') {
                $req['confirm_risk'] = '1'; // dialogen visade varningen och användaren bekräftade
            }
            if ($manualNow && !$dry && (string) ($p['confirm_override'] ?? '') === '1') {
                $req['confirm_override'] = '1'; // användaren såg affärsvarningen och valde Skicka ändå
                $req['confirm_reason'] = mb_substr((string) ($p['confirm_reason'] ?? ''), 0, 2000); // exakt de orsaker som visats och bekräftats
            }
            $landedProduct = function_exists('flow_inkorg_force_offer') ? flow_inkorg_force_offer((string) ($p['product'] ?? '')) : '';
            if ($landedProduct === '' && function_exists('flow_auto_quote_offer_key')) {
                $landedProduct = flow_auto_quote_offer_key((string) ($p['product'] ?? ''));
            }
            if ($landedProduct !== '' && function_exists('flow_quote_outbox_send_landed') && flow_quote_outbox_send_landed($tid, $landedProduct)) {
                throw new FlowAlreadySentException(flow_quote_outbox_probable_sent_text());
            }
            // Manuell Skicka väntar på Graph i samma anrop. Taket gör att knappen får ett svar i stället för en hängande request.
            $manualLive = $manualNow && !$dry;
            $capSet = array_key_exists('_FLOW_GRAPH_HTTP_TIMEOUT', $GLOBALS);
            $capWas = $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? null;
            $budgetSet = array_key_exists('_FLOW_GRAPH_BUDGET_CAP', $GLOBALS);
            $budgetWas = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] ?? null;
            $started = microtime(true);
            if ($manualLive) {
                $capNow = (int) $capWas;
                $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $capNow > 0 ? min($capNow, 20) : 20;
                unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']); // fast tak för manuell sändning
                @set_time_limit(50);
            }
            try {
                $res = flow_auto_send_quote($req);
            } catch (Throwable $sendFail) {
                if ($manualLive && !$sendFail instanceof FlowAlreadySentException && microtime(true) - $started >= 19) {
                    throw new InvalidArgumentException('Utskicket tog för lång tid. Inget nytt försök görs automatiskt. Kontrollera Skickat innan du försöker igen.');
                }
                throw $sendFail;
            } finally {
                if ($manualLive) {
                    if ($budgetSet) {
                        $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = $budgetWas;
                    } else {
                        unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']);
                    }
                    if ($capSet) {
                        $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $capWas;
                    } else {
                        unset($GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT']);
                    }
                }
            }
            $why = (string) ($res['why'] ?? '');
            if (($res['action'] ?? '') === 'confirm' || !empty($res['needs_confirm'])) {
                // Affärsspärr eller rekommendation på manuell Skicka: inget skickat, frågan går tillbaka till knappen.
                if (!function_exists('flow_wants_json') || !flow_wants_json()) {
                    throw new InvalidArgumentException('Offerten bör inte skickas: ' . $why . '. Bekräfta utskicket för att skicka ändå.');
                }
                $GLOBALS['_FLOW_QUOTE_NEEDS_CONFIRM'] = ['reason' => $why, 'message' => 'Offerten bör inte skickas: ' . $why . '. Vill du skicka den ändå?'];

                return 'Offerten bör inte skickas: ' . $why . '.';
            }
            if ($manualLive && empty($res['ok']) && preg_match('/^(notis-text saknas för|offert-PDF saknas för|ingen offertmall för|Offertmall saknas för)/', $why) === 1) {
                $coName = function_exists('flow_inkorg_thread_company_of') ? flow_company_label_for_ui(flow_inkorg_thread_company_of($tid)) : '';
                throw new InvalidArgumentException('Offertmall saknas för ' . ($coName !== '' ? $coName : 'bolaget') . '. Inget skickades.');
            }
            if ($manualLive && empty($res['ok']) && microtime(true) - $started >= 19 && empty($res['already_sent']) && !str_contains($why, 'redan skickad')) {
                throw new InvalidArgumentException('Utskicket tog för lång tid. Inget nytt försök görs automatiskt. Kontrollera Skickat innan du försöker igen.');
            }
            if (!empty($res['already_sent']) || str_contains($why, 'redan skickad')) {
                throw new FlowAlreadySentException('Offerten är redan skickad');
            }
            $queueStatus = (string) ($res['status'] ?? '');
            if ($queueStatus === 'köad' || $queueStatus === 'redan köad') {
                $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];

                return $queueStatus === 'redan köad' ? 'Offerten ligger redan i kön.' : 'Offerten är köad.';
            }
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            $notice = trim((string) ($res['ai_notice'] ?? ''));
            $tail = $notice !== '' ? ' ' . $notice : '';
            if ($dry && !empty($res['ok'])) {
                flow_inkorg_quote_preview_save($tid, (string) ($res['body'] ?? ''));
                return 'Förhandsvisning klar. Inget skickat.' . $tail;
            }
            if (($res['action'] ?? '') === 'hold' || ($res['action'] ?? '') === 'skip') {
                if ($dry && trim((string) ($res['suggested'] ?? '')) !== '') {
                    flow_inkorg_quote_preview_save($tid, (string) $res['suggested']);
                    throw new InvalidArgumentException('Offerten skickades inte: ' . $why . '. Förslag finns nedan. Inget skickat.');
                }
                throw new InvalidArgumentException('Offerten skickades inte: ' . $why);
            }
            if (!empty($res['queued']) || ($res['action'] ?? '') === 'waiting') {
                return 'Offerten väntar i kön och är inte skickad.';
            }
            if (!empty($res['ok'])) {
                if (!$dry) {
                    $GLOBALS['_FLOW_INKORG_NEXT'] = $manualNow
                        ? ['id' => $tid, 'view' => (string) ($p['view'] ?? '')]
                        : ['view' => (string) ($p['view'] ?? '')];
                    if (($res['action'] ?? '') === 'quoted' && empty($res['duplicate_click']) && function_exists('flow_inkorg_close_open_after_sent_quote')) {
                        flow_inkorg_close_open_after_sent_quote($tid);
                    }
                }
                if ($manualNow) {
                    $to = trim((string) ($res['to'] ?? ''));

                    return $to !== '' ? 'Offert skickad till ' . $to . '.' : 'Offerten skickad.';
                }
                return 'Offerten skickad.' . $tail;
            }
            return 'Offerten skickades inte.';
        case 'inkorg.rule_test':
            $conds = [];
            foreach ((array) ($p['c_field'] ?? []) as $i => $fld) {
                $conds[] = ['field' => (string) $fld, 'header' => (string) (($p['c_header'] ?? [])[$i] ?? ''), 'op' => (string) (($p['c_op'] ?? [])[$i] ?? ''), 'value' => (string) (($p['c_value'] ?? [])[$i] ?? '')];
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_rule_test(['match' => $p['match'] ?? 'all', 'conditions' => $conds]);
            return 'Testad. Inget ändrat.';
        case 'inkorg.contact_save':
            $c = flow_inkorg_contact_save($p);
            $GLOBALS['_FLOW_LAST_ROW'] = ['id' => $c['id']];
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['kontakt' => $c['id']];
            return 'Kontakten sparad.';
        case 'inkorg.contact_delete':
            flow_inkorg_contact_delete((string) ($p['id'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['kontakt' => '-'];
            return 'Kontakten dold. Den kan återställas.';
        case 'inkorg.contact_restore':
            flow_inkorg_contact_restore((string) ($p['id'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['kontakt' => (string) ($p['id'] ?? '')];
            return 'Kontakten återställd.';
        case 'inkorg.contacts_backfill':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = ['messages' => flow_inkorg_contacts_backfill(), 'contacts' => count(flow_inkorg_contacts())];
            return 'Kontakter fyllda.';
        case 'inkorg.flag':
            $tid = (string) ($p['thread'] ?? '');
            flow_inkorg_flag($tid, (string) ($p['label'] ?? ''), flow_inkorg_me());
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return ($p['label'] ?? '') === 'skrap' ? 'Markerat som skräp och sparat som exempel.' : 'Markerat som inte skräp och sparat som exempel.';
        case 'inkorg.settings_save':
            flow_inkorg_require_admin();
            flow_inkorg_settings_save((string) ($p['intent'] ?? ''), (array) ($p['product_tags'] ?? []));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Instruktionen sparad.';
        case 'inkorg.spam_english_save':
            flow_inkorg_require_admin();
            flow_inkorg_spam_english_save($p);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Engelsk-regeln sparad.';
        case 'inkorg.rebook_save':
            flow_inkorg_require_admin();
            flow_rebook_settings_save($p);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Ombokning sparad.';
        case 'inkorg.auto_save':
            flow_inkorg_require_admin();
            flow_auto_settings_save($p);
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Automatik sparad.';
        case 'inkorg.rebook_run':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = flow_rebook_on_message((string) ($p['message'] ?? ''), !empty($p['force']));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Ombokning prövad.';
        case 'inkorg.example_delete':
            flow_inkorg_require_admin();
            flow_inkorg_example_delete((string) ($p['id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Exemplet borttaget.';
        case 'inkorg.rules_grok_only':
            flow_inkorg_require_admin();
            if (!flow_wants_json()) {
                throw new InvalidArgumentException(flow_copy('Bara JSON.', 'Ogiltig förfrågan.'));
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_rules_grok_only();
            return 'Klar.';
        case 'inkorg.learn_undo':
            $snap = flow_inkorg_learn_pull((string) ($p['token'] ?? ''));
            if ($snap === null) {
                throw new InvalidArgumentException('Inget att ångra.');
            }
            $res = flow_inkorg_learn_undo_apply($snap);
            $GLOBALS['_FLOW_LAST_ROW'] = $res;
            $tid = (string) ($snap['thread'] ?? $p['thread'] ?? '');
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['id' => $tid, 'view' => (string) ($p['view'] ?? '')];
            return 'Ångrat.';
        case 'inkorg.tag_save':
            flow_inkorg_require_admin();
            flow_inkorg_tag_save((string) ($p['tag_id'] ?? ''), (string) ($p['tag_name'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['vyer' => 1];
            return 'Etiketten sparad.';
        case 'inkorg.tag_delete':
            flow_inkorg_require_admin();
            flow_inkorg_tag_delete((string) ($p['tag_id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['vyer' => 1];
            return 'Etiketten borttagen.';
        case 'inkorg.svar_save':
            flow_inkorg_svar_save((string) ($p['id'] ?? ''), (string) ($p['name'] ?? ''), (string) ($p['text'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['svar' => 1];
            return 'Svaret sparat.';
        case 'inkorg.svar_delete':
            flow_inkorg_svar_delete((string) ($p['id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['svar' => 1];
            return 'Svaret borttaget.';
        case 'inkorg.view_save':
            $saveId = trim((string) ($p['id'] ?? ''));
            $saveExisting = null;
            foreach (flow_inkorg_views() as $v) {
                if ($saveId !== '' && is_array($v) && (string) ($v['id'] ?? '') === $saveId) {
                    $saveExisting = $v;
                    break;
                }
            }
            $p = flow_inkorg_view_save_params($p, $saveExisting, flow_inkorg_is_admin(), flow_inkorg_me_id());
            $savedView = ($p['view_form'] ?? '') === 'show' ? flow_inkorg_view_save_simple($p) : flow_inkorg_view_save($p);
            // Aldrig «Vyn sparad.» om vyn inte går att läsa tillbaka där sidan och menyn läser (#1110).
            $savedId = (string) ($savedView['id'] ?? '');
            $seen = false;
            foreach (flow_inkorg_views() as $v) {
                if (is_array($v) && (string) ($v['id'] ?? '') === $savedId) {
                    $seen = true;
                    break;
                }
            }
            if ($savedId === '' || !$seen) {
                flow_log_app_error('inkorg', 'Vyn sparades men går inte att läsa tillbaka (inkorg.view_save).');
                throw new InvalidArgumentException('Vyn kunde inte sparas. Försök igen eller kontakta support.');
            }
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['vyer' => 1];
            return 'Vyn sparad.';
        case 'inkorg.view_delete':
            $delView = null;
            foreach (flow_inkorg_views() as $v) {
                if (is_array($v) && (string) ($v['id'] ?? '') === (string) ($p['id'] ?? '')) {
                    $delView = $v;
                    break;
                }
            }
            if (!flow_inkorg_view_may_delete((array) $delView, flow_inkorg_is_admin(), flow_inkorg_me_id())) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            flow_inkorg_view_delete((string) ($p['id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['vyer' => 1];
            return 'Vyn borttagen.';
        case 'inkorg.list_save':
            flow_inkorg_require_admin();
            flow_inkorg_list_save((string) ($p['list_id'] ?? ''), (string) ($p['list_name'] ?? ''), (string) ($p['entries'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Listan sparad.';
        case 'inkorg.list_delete':
            flow_inkorg_require_admin();
            flow_inkorg_list_delete((string) ($p['list_id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Listan borttagen.';
        case 'inkorg.rule_toggle':
            flow_inkorg_require_admin();
            $r = flow_inkorg_rule_toggle((string) ($p['id'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = $r;
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return !empty($r['enabled']) ? 'Regeln är på.' : 'Regeln är av.';
        case 'inkorg.rule_delete':
            flow_inkorg_require_admin();
            flow_inkorg_rule_delete((string) ($p['id'] ?? ''));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Regeln borttagen.';
        case 'inkorg.rule_move':
            flow_inkorg_require_admin();
            flow_inkorg_rule_move((string) ($p['id'] ?? ''), (int) ($p['dir'] ?? 1));
            $GLOBALS['_FLOW_INKORG_NEXT'] = ['regler' => 1];
            return 'Ordningen sparad.';
        case 'inkorg.unlinked_logins':
            flow_inkorg_require_admin();
            if (!flow_wants_json()) {
                throw new InvalidArgumentException(flow_copy('Bara JSON.', 'Ogiltig förfrågan.'));
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_unlinked_login_counts();
            return 'Klar.';
        case 'inkorg.token':
            flow_inkorg_require_admin();
            if (!flow_wants_json()) {
                throw new InvalidArgumentException(flow_copy('Bara JSON.', 'Ogiltig förfrågan.'));
            }
            $GLOBALS['_FLOW_LAST_ROW'] = ['token' => flow_inkorg_token_ensure()];
            return flow_copy('Token klar.', 'Nyckeln är sparad.');
        case 'inkorg.reclassify':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = ['changed' => flow_inkorg_reclassify((string) ($p['source'] ?? ''), !empty($p['only_unclassified']), max(0, min(50, (int) ($p['limit'] ?? 0))), max(0, (int) ($p['offset'] ?? 0)))];
            $GLOBALS['_FLOW_INKORG_NEXT'] = [];
            return flow_copy('Klassat om.', 'Sorterat om.');
        case 'inkorg.llm_key':
            // Sparar kundens Grok-nyckel krypterat i SQL (tenant_secrets, namn xai). Bara admin, bara JSON-POST. Värdet ekas aldrig.
            if (!flow_inkorg_can_approve() || !flow_wants_json()) {
                throw new InvalidArgumentException('Inte behörig.');
            }
            flow_inkorg_llm_key_save((string) ($p['key'] ?? ''), (string) ($p['model'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = ['llm' => flow_inkorg_llm_config() !== null];
            return 'Nyckeln sparad.';
        case 'inkorg.stats':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_stats((string) ($p['source'] ?? ''), !empty($p['rows']));
            return 'Klar.';
        case 'inkorg.fortnox_kundlista':
            flow_inkorg_require_admin();
            if (function_exists('set_time_limit')) {
                @set_time_limit(600);
            }
            require_once dirname(__DIR__) . '/fortnox.php';
            $acc = (string) ($p['account'] ?? '') === 'Branch' ? 'Branch' : 'Hq';
            $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['from'] ?? '')) ? (string) $p['from'] : date('Y-m-d', strtotime('-7 years'));
            $GLOBALS['_FLOW_LAST_ROW'] = flow_fortnox_customer_totals($acc, $from, date('Y-m-d'));
            return 'Klar.';
        case 'inkorg.dedup_scan':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = flow_inkorg_dedup_scan(!empty($p['apply']));
            return 'Klar.';
        case 'inkorg.merge_duplicate':
            flow_inkorg_require_admin();
            $dup = (string) ($p['thread'] ?? '');
            $keep = (string) ($p['keep'] ?? '');
            if ($dup === '' || $keep === '' || $dup === $keep) {
                throw new InvalidArgumentException('thread och keep krävs.');
            }
            $GLOBALS['_FLOW_LAST_ROW'] = ['merged' => flow_inkorg_merge_duplicate($dup, $keep, 'dubblett:' . flow_inkorg_me()), 'keep' => $keep];
            return 'Dubbletten flyttad till papperskorgen.';
        case 'inkorg.graph_cutover':
            flow_inkorg_require_admin();
            if (!flow_wants_json()) {
                throw new InvalidArgumentException(flow_copy('Bara JSON.', 'Ogiltig förfrågan.'));
            }
            $GLOBALS['_FLOW_LAST_ROW'] = flow_graph_cutover_cleanup((string) ($p['cutover'] ?? ''), ($p['dry'] ?? '1') !== '0' && ($p['dry'] ?? true) !== false);
            return 'Klar.';
        case 'inkorg.graph_status':
            flow_inkorg_require_admin();
            $GLOBALS['_FLOW_LAST_ROW'] = flow_graph_status();
            return 'Klar.';
        case 'inkorg.graph_catchup':
            flow_inkorg_require_admin();
            if (!flow_wants_json()) {
                throw new InvalidArgumentException(flow_copy('Bara JSON.', 'Ogiltig förfrågan.'));
            }
            $dry = ($p['dry'] ?? '1') !== '0' && ($p['dry'] ?? true) !== false;
            $GLOBALS['_FLOW_LAST_ROW'] = flow_graph_catchup((string) ($p['company'] ?? ''), (string) ($p['since'] ?? ''), $dry);
            return 'Klar.';
        case 'inkorg.clear_source':
            flow_inkorg_require_admin();
            $n = flow_inkorg_delete_source((string) ($p['source'] ?? ''));
            $GLOBALS['_FLOW_LAST_ROW'] = ['deleted' => $n];
            $GLOBALS['_FLOW_INKORG_NEXT'] = [];
            return $n . ' testmejl borttagna.';
    }
    throw new InvalidArgumentException('Okänd åtgärd.');
}

function flow_inkorg_after_action(string $action, string $flash): string
{
    $n = (array) ($GLOBALS['_FLOW_INKORG_NEXT'] ?? []);
    if (!empty($n['svar'])) {
        return flow_url('index.php?' . http_build_query(['p' => 'inkorg-svar', 'flash' => $flash]));
    }
    if (!empty($n['vyer'])) {
        return flow_url('index.php?' . http_build_query(['p' => 'inkorg-vyer', 'flash' => $flash]));
    }
    if (!empty($n['kontakt'])) {
        $id = $n['kontakt'] !== '-' ? (string) $n['kontakt'] : '';
        if (function_exists('flow_inkorg_contacts_url')) {
            $href = flow_inkorg_contacts_url($id);
            return $flash !== '' ? $href . (str_contains($href, '?') ? '&' : '?') . http_build_query(['flash' => $flash]) : $href;
        }
        return flow_url('index.php?' . http_build_query(array_filter([
            'p' => 'kontakter',
            'id' => $id !== '' ? $id : null,
            'flash' => $flash,
        ])));
    }
    if (!empty($n['regler'])) {
        return flow_url('index.php?' . http_build_query(['p' => 'inkorg-regler', 'flash' => $flash]));
    }
    $q = ['p' => 'inkorg', 'flash' => $flash];
    if (!empty($n['id'])) {
        $q['id'] = $n['id'];
    }
    if (!empty($n['forslag'])) {
        $q['forslag'] = 1;
    }
    if (!empty($n['view'])) {
        $q['view'] = $n['view'];
    }
    return flow_url('index.php?' . http_build_query($q));
}

/** Klassar om testmejl i en källa (manuella etiketter lämnas). */
function flow_inkorg_reclassify(string $source, bool $onlyUnclassified = false, int $limit = 0, int $offset = 0): int
{
    if (!preg_match('/^(test)/', $source)) {
        throw new InvalidArgumentException('Bara testkällor.');
    }
    $GLOBALS['_FLOW_INKORG_REPROCESS'] = true;
    try {
    $n = 0;
    foreach (flow_inkorg_messages() as $m) {
        if (($m['source'] ?? '') !== $source || (($m['labels']['source'] ?? '') === 'manual')) {
            continue;
        }
        if ($onlyUnclassified && ($m['labels']['type'] ?? '') !== 'Oklassad') {
            continue;
        }
        if ($offset-- > 0) {
            continue;
        }
        if ($limit > 0 && $n >= $limit) {
            break;
        }
        $labels = flow_inkorg_classify($m);
        flow_inkorg_update($m['id'], function (array $row) use ($labels) {
            $row['labels'] = $labels;
            return $row;
        });
        $n++;
    }
    // Ärendenas etiketter och tilldelning byggs om från reglerna (bara testkällan).
    $by = [];
    foreach (flow_inkorg_messages() as $m) {
        if (($m['source'] ?? '') === $source) {
            $tid = (string) ($m['thread_id'] ?? $m['id']);
            $by[$tid]['tags'] = array_merge($by[$tid]['tags'] ?? [], (array) ($m['labels']['add_tags'] ?? []));
            $by[$tid]['assign'] = (string) ($m['labels']['assign'] ?? '') ?: ($by[$tid]['assign'] ?? '');
        }
    }
    foreach ($by as $tid => $x) {
        flow_inkorg_thread_write((string) $tid, function (array $t) use ($x) {
            $t['tags'] = array_values(array_unique($x['tags']));
            $t['assignee'] = $x['assign'];
            $t['status'] = $t['status'] ?? 'open';
            return $t;
        });
    }
    return $n;
    } finally {
        unset($GLOBALS['_FLOW_INKORG_REPROCESS']);
    }
}

// ---------- ärenden (trådar), status, etiketter, vyer ----------
