<?php

declare(strict_types=1);

/**
 * Inkorgens hook (inbox.*), källor, statistik och behörighet.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_hook(array $input): array
{
    $action = (string) ($input['action'] ?? '');
    if (function_exists('flow_lead_classify_dispatch')) {
        $dispatched = flow_lead_classify_dispatch($action, $input);
        if (is_array($dispatched)) {
            return $dispatched;
        }
    }
    switch ($action) {
        case 'inbox.ingest':
            $message = is_array($input['message'] ?? null) ? $input['message'] : $input;
            $dry = flow_inkorg_ingest_wants_dry($input) || (is_array($message) && flow_inkorg_ingest_wants_dry($message));

            return flow_inkorg_ingest($message, $dry);
        case 'inbox.pending_p1':
            return ['ok' => true, 'items' => flow_inkorg_pending_threads(true)];
        case 'inbox.pending_batch':
            return ['ok' => true, 'items' => flow_inkorg_pending_threads(false, max(1, min(50, (int) ($input['limit'] ?? 25))))];
        case 'inbox.save_draft':
            return flow_inkorg_save_draft_hook($input);
        case 'inbox.spam_precheck':
        case 'inkorg.spam_precheck':
            return flow_inkorg_spam_precheck_hook($input);
        case 'inbox.status':
            $rebook = flow_rebook_settings();
            return ['ok' => true, 'count' => count(flow_inkorg_messages()), 'llm' => flow_inkorg_llm_config() !== null, 'rules' => count(flow_inkorg_rules()), 'rebook_email_only' => !empty($rebook['email_only']), 'rebook_enabled' => !empty($rebook['enabled'])];
        case 'inbox.diag':
            $dir = flow_inkorg_dir();
            $skip = [];
            if (defined('FLOW_INKORG_MESSAGES_FILE')) {
                $skip[FLOW_INKORG_MESSAGES_FILE] = true;
            }
            if (defined('FLOW_INKORG_THREADS_FILE')) {
                $skip[FLOW_INKORG_THREADS_FILE] = true;
            }
            $files = [];
            foreach (glob($dir . '/*') ?: [] as $f) {
                $name = basename($f);
                if (isset($skip[$name])) {
                    continue;
                }
                $files[] = ['name' => $name, 'bytes' => is_file($f) ? (int) filesize($f) : -1, 'mtime' => date('c', (int) filemtime($f))];
            }
            $store = flow_inkorg_sql_store_live();
            if (!$store instanceof FlowPdoInkorgStore) {
                flow_inkorg_sql_fail();
            }
            $src = [];
            foreach ($store->listMessages() as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $k = (string) ($m['source'] ?? '');
                $src[$k] = ($src[$k] ?? 0) + 1;
            }

            return [
                'ok' => true,
                'files' => $files,
                'sql_messages' => $store->countMessages(false) + $store->countMessages(true),
                'sql_threads' => $store->countThreads(),
                'by_source' => $src,
            ];
        case 'inbox.reminder_get':
            return function_exists('flow_inbox_reminder_get') ? flow_inbox_reminder_get($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.reminder_restore':
            return function_exists('flow_inbox_reminder_restore') ? flow_inbox_reminder_restore($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.reminder_close':
            return function_exists('flow_inbox_reminder_close') ? flow_inbox_reminder_close($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.reminder_clean':
            return function_exists('flow_inbox_reminder_clean') ? flow_inbox_reminder_clean($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.contact_set_email':
            return function_exists('flow_inbox_contact_set_email') ? flow_inbox_contact_set_email($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.contact_mismatch_scan':
        case 'inkorg.contact_mismatch_scan':
            return flow_inkorg_contact_mismatch_scan($input);
        case 'inbox.graph_secret':
            // Sparar M365-appens nycklar i data/.private/secrets/m365.json. Värdet ekas aldrig.
            return flow_graph_secret_save($input);
        case 'inbox.graph_status':
            return ['ok' => true] + flow_graph_status();
        case 'inbox.graph_catchup':
            // Missade Graph-mejl. dry=1 som standard. dry=0 tar in utan auto-offert och utan utskick.
            $dryIn = $input['dry'] ?? '1';
            $dry = !($dryIn === '0' || $dryIn === 0 || $dryIn === false);

            return flow_graph_catchup((string) ($input['company'] ?? ''), (string) ($input['since'] ?? ''), $dry);
        case 'inbox.gp_probe':
            return flow_gp_probe();
        case 'inbox.rekontakt':
        case 'inkorg.rekontakt':
            return flow_inkorg_rekontakt($input);
        case 'inbox.clean_preview':
        case 'inkorg.clean_preview':
            return flow_inkorg_clean_preview($input);
        case 'inbox.spam_close':
        case 'inkorg.spam_close':
            return flow_inkorg_spam_close_hook($input);
        case 'inbox.asset_hash':
            return flow_auto_asset_hash($input);
        case 'inbox.gp_sent':
            return flow_gp_sent($input);
        case 'inbox.gp_flags':
            return ['ok' => true] + flow_gp_flags_save($input);
        case 'inbox.quote_enabled':
            return flow_auto_quote_enabled_hook($input);
        case 'inbox.settings_restore':
            return function_exists('flow_inkorg_settings_restore')
                ? flow_inkorg_settings_restore($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.signatures_check':
            return function_exists('flow_follow_signatures_check') ? flow_follow_signatures_check() : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.gp_send_lead_draft':
            return flow_gp_send_lead_draft((string) ($input['thread'] ?? ''), (string) ($input['draft'] ?? ''), 'Cody (hook)');
        case 'inbox.graph_sync':
            return ['ok' => true] + flow_graph_sync();
        case 'inbox.taxonomy_migrate':
            return flow_inkorg_taxonomy_migrate(!empty($input['dry']));
        case 'inbox.views_migrate':
            return flow_inkorg_views_migrate($input);
        case 'inbox.sql_migrate':
            return flow_inkorg_sql_migrate_hook($input);
        case 'inbox.sql_verify':
            return flow_inkorg_sql_verify($input);
        case 'inbox.sql_cutover':
            return flow_inkorg_sql_cutover($input);
        case 'inbox.auto_selftest':
            return flow_auto_selftest($input);
        case 'inbox.send_quote':
        case 'inkorg.send_quote':
            // manual_now, send_key och confirm_risk hör till den inloggade knappen. Hooken får inte bära dem.
            // confirm_override och manual_override (bekräftelse av affärsvarning) sätts bara av den inloggade webbposten.
            unset($input['force_already_out'], $input['override_reason'], $input['manual_now'], $input['send_key'], $input['confirm_risk'], $input['manual_direct'], $input['confirm_override'], $input['confirm_reason'], $input['manual_override'], $input['manual_override_reasons']);

            return flow_auto_send_quote($input);
        case 'offer.send_branch':
            return function_exists('flow_offer_send_branch') ? flow_offer_send_branch($input) : ['ok' => false, 'error' => 'Okänd åtgärd.'];
        case 'inbox.leadseller_sends_audit':
            return flow_lead_seller_sends_audit();
        case 'inbox.lead_recipients':
            return function_exists('flow_lead_recipients_hook') ? flow_lead_recipients_hook($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.sent_log':
            return function_exists('flow_inbox_sent_log') ? flow_inbox_sent_log($input) : ['ok' => false, 'error' => 'not_found'];
        case 'offer.resend':
            return function_exists('flow_offer_resend') ? flow_offer_resend($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.quote_sent_diag':
            return flow_auto_quote_sent_diag($input);
        case 'inbox.outbox_status':
            return function_exists('flow_inbox_outbox_status')
                ? flow_inbox_outbox_status($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'dry' => 1, 'counts' => []];
        case 'inbox.offer_send_one':
            unset($input['manual_direct'], $input['confirm_override'], $input['confirm_reason'], $input['manual_override'], $input['manual_override_reasons']); // synkront utskick hör till den inloggade knappen, hooken bär det aldrig
            return function_exists('flow_inbox_offer_send_one')
                ? flow_inbox_offer_send_one($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'dry' => 1];
        case 'inbox.outbox_manual_mark':
            return function_exists('flow_inbox_outbox_manual_mark')
                ? flow_inbox_outbox_manual_mark($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'dry' => 1, 'rows' => []];
        case 'inbox.outbox_manual_mark_undo':
            return function_exists('flow_inbox_outbox_manual_mark_undo')
                ? flow_inbox_outbox_manual_mark_undo($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'dry' => 1, 'rows' => []];
        case 'inbox.queue_quote':
            return flow_inbox_queue_quote($input);
        case 'inbox.relabel_offer_preview':
            return function_exists('flow_inkorg_relabel_offer_preview')
                ? flow_inkorg_relabel_offer_preview($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'read_only' => true, 'quote' => 0, 'template' => '', 'seller' => '', 'reason' => ''];
        case 'inbox.relabel_offer_queue':
            return function_exists('flow_inkorg_relabel_offer_queue')
                ? flow_inkorg_relabel_offer_queue($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'queued' => 0, 'dry' => 1, 'quote' => 0];
        case 'inbox.learn_stats':
        case 'inkorg.learn_stats':
            return flow_inkorg_learn_stats($input);
        case 'inbox.thread_send_log':
            return function_exists('flow_inkorg_thread_send_log')
                ? flow_inkorg_thread_send_log($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'read_only' => true, 'rows' => []];
        case 'inbox.queue_list':
            return flow_inbox_queue_list($input);
        case 'inbox.quote_queue_legacy_count':
            return function_exists('flow_inbox_quote_queue_legacy_count')
                ? flow_inbox_quote_queue_legacy_count()
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'total' => 0, 'companies' => ['hq' => 0, 'branch' => 0, 'other' => 0]];
        case 'inbox.queue_remove':
            return flow_inbox_queue_remove($input);
        case 'inbox.quote_marker_revert':
            return flow_inkorg_quote_marker_revert($input);
        case 'inbox.quote_pdf':
            return flow_auto_pdf_save($input);
        case 'inbox.auto_migrate':
            flow_auto_intent_migrate();
            return ['ok' => true];
        case 'inbox.rebook_selftest':
            return flow_rebook_selftest($input);
        case 'rebook.pending':
            return flow_rebook_pending_hook($input);
        case 'inbox.leads':
            return flow_lead_hook($input);
        case 'inbox.lead_backfill':
            return flow_inkorg_lead_backfill($input);
        case 'inbox.aggregate_explain':
            require_once __DIR__ . '/aggregate_explain.php';
            return flow_inkorg_aggregate_explain_hook($input);
        case 'lead.contact_missing_status':
            return flow_lead_contact_missing_hook($input, false);
        case 'lead.contact_repair':
            return flow_lead_contact_missing_hook($input, true);
        case 'inbox.stuck_leads':
            return flow_inkorg_stuck_leads($input);
        case 'inbox.missing_offer':
        case 'inkorg.missing_offer':
            return flow_inkorg_missing_offer($input);
        case 'inbox.sent_hold_recheck':
        case 'inkorg.sent_hold_recheck':
            return function_exists('flow_inkorg_sent_hold_recheck')
                ? flow_inkorg_sent_hold_recheck($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.history_export':
        case 'inkorg.history_export':
            if (!function_exists('flow_inkorg_history_export')) {
                require_once dirname(__DIR__) . '/inkorg_history_export.php';
            }

            return function_exists('flow_inkorg_history_export')
                ? flow_inkorg_history_export($input)
                : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.autooffer_diag':
        case 'inkorg.autooffer_diag':
            return function_exists('flow_autooffer_diag') ? flow_autooffer_diag($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.auto_skip_reason':
        case 'inkorg.auto_skip_reason':
            return function_exists('flow_inbox_auto_skip_reason') ? flow_inbox_auto_skip_reason($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'read_only' => true, 'reason' => ''];
        case 'inbox.classify_retry':
        case 'inkorg.classify_retry':
            return function_exists('flow_inbox_classify_retry') ? flow_inbox_classify_retry($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'read_only' => true, 'dry' => 1, 'items' => []];
        case 'inbox.classify_status':
        case 'inkorg.classify_status':
            return function_exists('flow_inbox_classify_status') ? flow_inbox_classify_status($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'read_only' => true];
        case 'inbox.flow_status':
        case 'inkorg.flow_status':
            return function_exists('flow_inbox_flow_status') ? flow_inbox_flow_status($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'read_only' => true];
        case 'inbox.xai_probe':
        case 'inkorg.xai_probe':
            return function_exists('flow_inbox_xai_probe') ? flow_inbox_xai_probe($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'read_only' => true];
        case 'inbox.xai_status':
        case 'inkorg.xai_status':
            return function_exists('flow_inbox_xai_status') ? flow_inbox_xai_status($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'read_only' => true];
        case 'inbox.resend_missed':
        case 'inkorg.resend_missed':
            return flow_inkorg_resend_missed($input);
        case 'inbox.resend_status':
        case 'inkorg.resend_status':
            return function_exists('flow_inkorg_resend_status') ? flow_inkorg_resend_status($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.resend_retry':
        case 'inkorg.resend_retry':
            return function_exists('flow_inkorg_resend_retry') ? flow_inkorg_resend_retry($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.set_assignee':
        case 'inkorg.set_assignee':
            return function_exists('flow_inkorg_set_assignee') ? flow_inkorg_set_assignee($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.add_note':
            return function_exists('flow_inbox_add_note')
                ? flow_inbox_add_note($input)
                : ['ok' => false, 'error' => 'not_found', 'dry' => 1, 'changed' => false, 'sent' => 0, 'would_send' => false];
        case 'inbox.review_list':
            return flow_inkorg_review_list($input);
        case 'inbox.lead_reminder_backfill':
            return flow_inkorg_lead_reminder_backfill($input);
        case 'inbox.reminder_epost':
        case 'inkorg.reminder_epost':
        case 'inbox.reminder_notes':
        case 'inkorg.reminder_notes':
            return flow_inkorg_reminder_epost_hook($input);
        case 'inbox.sol_skane_list':
            return function_exists('flow_sol_skane_list_hook') ? flow_sol_skane_list_hook($input) : ['ok' => false, 'error' => 'Okänd åtgärd.'];
        case 'inbox.sol_skane_close':
            return function_exists('flow_sol_skane_close_hook') ? flow_sol_skane_close_hook($input) : ['ok' => false, 'error' => 'Okänd åtgärd.'];
        case 'inbox.branch_sol_history':
        case 'inkorg.branch_sol_history':
            return function_exists('flow_inkorg_branch_sol_history_hook') ? flow_inkorg_branch_sol_history_hook($input) : ['ok' => false, 'error' => 'Okänd åtgärd.'];
        case 'inbox.mail_links':
        case 'inkorg.mail_links':
            return flow_inkorg_mail_links_hook($input);
        case 'inbox.mail_links_dedupe':
        case 'inkorg.mail_links_dedupe':
            return flow_inkorg_mail_links_dedupe($input);
        case 'inbox.trash_leads':
        case 'inkorg.trash_leads':
            return flow_inkorg_trash_leads_hook($input);
        case 'inbox.waiting_recheck':
            return flow_inkorg_waiting_recheck($input);
        case 'inbox.close_quoted':
        case 'inkorg.close_quoted':
            return flow_inkorg_close_quoted($input);
        case 'inbox.close_quoted_sweep_status':
        case 'inkorg.close_quoted_sweep_status':
            if (!function_exists('flow_inkorg_close_quoted_sweep_status')) {
                require_once dirname(__DIR__) . '/tick.php';
            }
            return function_exists('flow_inkorg_close_quoted_sweep_status')
                ? flow_inkorg_close_quoted_sweep_status($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false, 'dry' => 1];
        case 'inbox.close':
        case 'inbox.handled':
        case 'inkorg.close':
        case 'inkorg.handled':
            return flow_inkorg_close_one($input);
        case 'inbox.reopen':
        case 'inkorg.reopen':
            return flow_inkorg_reopen_one($input);
        case 'inbox.threads':
        case 'inkorg.threads':
            return flow_inkorg_threads_list_hook($input);
        case 'inbox.thread':
        case 'inkorg.thread':
        case 'inbox.read':
        case 'inkorg.read':
            return flow_inkorg_thread_read_hook($input);
        case 'inbox.body':
        case 'inkorg.body':
            return flow_inkorg_body_hook($input);
        case 'inbox.counts':
        case 'inkorg.counts':
            return function_exists('flow_inkorg_counts_hook') ? flow_inkorg_counts_hook($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.link_reminder':
        case 'inkorg.link_reminder':
            return flow_inkorg_link_reminder_hook($input);
        case 'inbox.link_contact':
        case 'inkorg.link_contact':
            return function_exists('flow_inkorg_link_contact')
                ? flow_inkorg_link_contact($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false, 'dry' => 1];
        case 'inbox.relink_missing':
        case 'inkorg.relink_missing':
            return function_exists('flow_inkorg_relink_missing')
                ? flow_inkorg_relink_missing($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.open_with_reminder':
        case 'inkorg.open_with_reminder':
            return function_exists('flow_inkorg_open_with_reminder') ? flow_inkorg_open_with_reminder($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.close_with_reminder':
        case 'inkorg.close_with_reminder':
            return function_exists('flow_inkorg_close_with_reminder') ? flow_inkorg_close_with_reminder($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.park_cleanup':
        case 'inkorg.park_cleanup':
            return flow_inkorg_park_cleanup($input);
        case 'inbox.reminder_labels':
        case 'inkorg.reminder_labels':
            return flow_inkorg_reminder_label_backfill($input);
        case 'inbox.send_status':
            return ['ok' => true] + flow_inkorg_send_status();
        case 'inbox.delete_source':
            try {
                return ['ok' => true, 'deleted' => flow_inkorg_delete_source((string) ($input['source'] ?? ''))];
            } catch (RuntimeException $e) {
                if ($e->getMessage() !== 'SQL saknas') {
                    throw $e;
                }

                return ['ok' => false, 'error' => 'SQL saknas', 'deleted' => 0];
            }
        case 'inbox.unlinked_logins':
            return flow_inkorg_unlinked_login_counts();
        case 'inbox.no_email_scan':
            return function_exists('flow_no_email_scan') ? flow_no_email_scan($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.service_reminders_scan':
        case 'inkorg.service_reminders_scan':
            return function_exists('flow_inkorg_service_reminders_scan') ? flow_inkorg_service_reminders_scan($input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.webshop_orders':
            return function_exists('flow_webshop_inbox_hook') ? flow_webshop_inbox_hook(flow_store(), $input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.form_orders':
            return function_exists('flow_form_order_hook') ? flow_form_order_hook(flow_store(), $input) : ['ok' => false, 'error' => 'not_found'];
        case 'inbox.delete_test':
            return flow_inkorg_delete_test_hook($input);
        case 'inbox.mark_test':
        case 'inkorg.mark_test':
            return function_exists('flow_inbox_mark_test') ? flow_inbox_mark_test($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'deleted' => 0];
        case 'inbox.classify_eval':
            return flow_inkorg_classify_eval($input);
        case 'inbox.facit_eval':
            return function_exists('flow_inkorg_facit_eval')
                ? flow_inkorg_facit_eval($input)
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false];
        case 'inbox.facit_relabel':
            return function_exists('flow_inkorg_facit_relabel')
                ? flow_inkorg_facit_relabel($input)
                : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.facit_status':
            return function_exists('flow_inkorg_facit_status')
                ? flow_inkorg_facit_status()
                : ['ok' => false, 'error' => 'not_found', 'read_only' => true, 'sent' => 0, 'would_send' => false];
        case 'inbox.reclassify_leads':
            return flow_inkorg_reclassify_leads($input);
        case 'leads.product_recheck':
            return function_exists('flow_lead_product_recheck') ? flow_lead_product_recheck($input) : ['ok' => false, 'error' => 'not_found'];
        case 'leads.reparse_place':
            return function_exists('flow_lead_reparse_place') ? flow_lead_reparse_place($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.file_missed':
        case 'inkorg.file_missed':
            return function_exists('flow_inkorg_file_missed') ? flow_inkorg_file_missed($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.enable_auto_quote':
        case 'inkorg.enable_auto_quote':
            return function_exists('flow_inkorg_enable_auto_quote') ? flow_inkorg_enable_auto_quote($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.quote_backfill':
        case 'inkorg.quote_backfill':
            return function_exists('flow_inkorg_quote_backfill') ? flow_inkorg_quote_backfill($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.quote_test':
        case 'inkorg.quote_test':
            return function_exists('flow_inkorg_quote_test') ? flow_inkorg_quote_test($input) : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
        case 'inbox.reclassify':
        case 'inkorg.reclassify':
            return flow_inkorg_klassning_reclassify($input);
        case 'inbox.reclassify_undo':
        case 'inkorg.reclassify_undo':
            return flow_inkorg_klassning_reclassify_undo($input);
        case 'inbox.set_offer':
            return flow_inkorg_set_offer($input);
    }
    return ['ok' => false, 'error' => 'not_found'];
}

/** Tar bort en hel testbatch (källa som börjar med «test»). */
function flow_inkorg_delete_source(string $source): int
{
    $source = trim($source);
    if ($source === '' || !preg_match('/^(test)/', $source)) {
        throw new InvalidArgumentException('Bara testkällor kan rensas.');
    }
    flow_inkorg_contacts_delete_source($source);
    return flow_inkorg_locked('messages', function (?array $d) use ($source) {
        $d = $d ?? ['messages' => []];
        $n = count($d['messages']);
        $d['messages'] = array_values(array_filter($d['messages'], fn($m) => (string) ($m['source'] ?? '') !== $source));
        return [$n - count($d['messages']), $d];
    });
}

/** Kortare tak när en tråd öppnas, så ett hängt anrop inte tar över 30 s. */
function flow_inkorg_external_timeout(int $normal): int
{
    $normal = max(1, $normal);
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() === 'thread') {
        return min($normal, 4);
    }

    return $normal;
}

/** Bara fördelning, inget innehåll. */
function flow_inkorg_stats(string $source = '', bool $withRows = false): array
{
    $s = ['total' => 0, 'type' => [], 'action' => [], 'priority' => [], 'under80' => 0, 'by' => [], 'rule' => [], 'english' => 0, 'product' => [], 'tags' => []];
    // Rader bara för testkällor (granskning av klassningen).
    $withRows = $withRows && (bool) preg_match('/^(test)/', $source);
    $engCond = null;
    foreach (flow_inkorg_rules_ordered() as $r) {
        if (($r['id'] ?? '') === 'r-en') {
            $engCond = (array) ($r['conditions'][0] ?? []);
        }
    }
    foreach (flow_inkorg_messages() as $m) {
        if ($source !== '' && ($m['source'] ?? '') !== $source) {
            continue;
        }
        $l = (array) ($m['labels'] ?? []);
        $s['total']++;
        foreach (['type', 'action', 'priority'] as $k) {
            $v = (string) ($l[$k] ?? '');
            $s[$k][$v] = ($s[$k][$v] ?? 0) + 1;
        }
        if (!empty($l['needs_review'])) {
            $s['under80']++;
        }
        $rid = (string) ($l['rule_id'] ?? '');
        if ($rid !== '') {
            $s['rule'][$rid] = ($s['rule'][$rid] ?? 0) + 1;
        }
        if ($engCond !== null && flow_inkorg_cond_matches($engCond, $m)) {
            $s['english'] = ($s['english'] ?? 0) + 1;
        }
        $by = (string) ($l['source'] ?? 'none');
        $s['by'][$by] = ($s['by'][$by] ?? 0) + 1;
        foreach (array_filter(array_map('trim', explode(',', (string) ($l['product'] ?? '')))) as $pr) {
            $s['product'][$pr] = ($s['product'][$pr] ?? 0) + 1;
        }
        foreach ((array) ($l['add_tags'] ?? []) as $tg) {
            $s['tags'][(string) $tg] = ($s['tags'][(string) $tg] ?? 0) + 1;
        }
        if ($withRows) {
            $s['rows'][] = ['id' => (string) $m['id'], 'from' => (string) ($m['from'] ?? ''), 'subject' => (string) ($m['subject'] ?? ''), 'type' => (string) ($l['type'] ?? ''), 'product' => (string) ($l['product'] ?? ''), 'tags' => (array) ($l['add_tags'] ?? []), 'confidence' => (int) ($l['confidence'] ?? 0), 'reason' => (string) ($l['reason'] ?? ''), 'snippet' => flow_inkorg_snippet((string) ($m['body'] ?? ''), 400)];
        }
    }
    return $s;
}

// ---------- UI-åtgärder (inloggad personal, CSRF via index.php) ----------

function flow_inkorg_me(): string
{
    $person = function_exists('flow_login_identity') ? (flow_login_identity()['person'] ?? null) : null;
    if (!is_array($person) && function_exists('flow_who_me_person')) {
        $person = flow_who_me_person();
    }
    $name = is_array($person) ? trim((string) ($person['name'] ?? '')) : '';

    return $name !== '' ? $name : 'personal';
}

/** Personen som koden eller e-posten faktiskt är kopplad till. Ett eget val i listan räknas inte. */
function flow_inkorg_linked_person(): ?array
{
    $me = function_exists('flow_auth_user_person') ? flow_auth_user_person() : null;
    if (!is_array($me) || trim((string) ($me['id'] ?? '')) === '') {
        return null;
    }
    return $me;
}

/**
 * Admin: flow_is_admin(). Kund 1 före första roll-sparningen kräver dessutom en person i de gamla admin-id:na (flow_admin_person_ids, Flow: JonathanL och JonathanW).
 * Ett personobjekt med ett annat id räcker inte, och Jonathan W är admin enbart via sitt person-id i adminlistan.
 */
function flow_inkorg_admin_allowed(?array $person): bool
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return false;
    }
    if (function_exists('flow_admin_roles_unified') && flow_admin_roles_unified()) {
        return true; // enhetlig roll: kontots adress i shared_login_emails räcker, ingen personkoppling krävs
    }
    if (!is_array($person)) {
        return false;
    }
    $id = (string) ($person['id'] ?? '');
    foreach (function_exists('flow_admin_person_ids') ? flow_admin_person_ids() : [] as $adminId) {
        if ($id !== '' && strcasecmp($id, $adminId) === 0) {
            return true;
        }
    }
    return false;
}

function flow_inkorg_is_admin(): bool
{
    return function_exists('flow_is_admin') && flow_is_admin();
}

function flow_inkorg_require_admin(): void
{
    if (!flow_inkorg_is_admin()) {
        throw new InvalidArgumentException('Inte behörig.');
    }
}

/**
 * Bolaget på ett ärende. Inloggad personal har båda kontoren i flow_actor_companies(),
 * så stäng, tilldela, svara och släng går igenom oavsett valt kontor.
 * Utan inloggning (cron) släpps ärendet igenom.
 * Läsa ärendet (flow_inkorg_thread_row_allowed) är vidare för en inloggad utan person.
 * Stäng, tilldela, svara och släng går fortfarande den här vägen och nekas då.
 */
function flow_inkorg_require_thread_company(string $tid): void
{
    if ($tid === '' || !function_exists('flow_actor_companies') || flow_actor_companies() === null) {
        return;
    }
    $company = flow_inkorg_thread_company_of($tid);
    if ($company === '' || flow_company_allowed($company)) {
        return;
    }
    // Nytt ärende i kund >= 2: en inloggad utan person (t.ex. demo) har inga actor-bolag men fick skapa ärendet via
    // flow_inkorg_compose_companies, så hen får också skicka i det. Bara ärenden med manual_to (skrivs bara av case_create)
    // och bara bolag i compose-listan; tråden läses ur aktuell tenants lager. Kund 1 och vanliga trådar nekas som förut.
    // Medvetet för alla åtgärder som går hit på Nytt ärende-trådar (skicka, tilldela, läst/oläst, släng/återställ): hen har
    // samma behörighet som ägaren att läsa tråden, släng är en dold markering och läst/oläst vore annars en blindgata.
    if (flow_tenant_param() > 1 && function_exists('flow_inkorg_manual_to') && function_exists('flow_inkorg_compose_companies')
        && flow_inkorg_manual_to(['id' => $tid]) !== '' && in_array($company, flow_inkorg_compose_companies(), true)) {
        return;
    }
    throw new InvalidArgumentException('Inte behörig.');
}

function flow_inkorg_thread_row_allowed(?array $thread): bool
{
    if (!is_array($thread)) {
        return false;
    }
    if (!function_exists('flow_actor_companies')) {
        return true;
    }
    $actor = flow_actor_companies();
    if ($actor === null) {
        return true;
    }
    $stored = function_exists('flow_normalize_company') ? flow_normalize_company($thread['company'] ?? null) : null;
    $company = $stored ?? flow_inkorg_thread_company($thread);
    if ($company === '' || flow_company_allowed($company)) {
        return true;
    }
    // Inloggad utan person, eller med person vars bolag inte är en känd box: actor-listan är tom.
    // Listan visar ändå kundens bolag. Kund 1 behåller spärren. Ett okänt slug (inte tomt) släpps inte.
    $rawCompany = trim((string) ($thread['company'] ?? ''));
    if ($actor === [] && flow_tenant_param() > 1) {
        $catalog = flow_app_company_catalog();
        if ($stored !== null && array_key_exists($stored, $catalog)) {
            return true;
        }
        if ($rawCompany === '' && $company !== '' && array_key_exists($company, $catalog)) {
            return true;
        }
    }

    return false;
}

/** Bolag den inloggade personen får skicka och läsa bilagor för. Admin och den delade agentkoden: båda. */
function flow_inkorg_person_companies(?array $person = null): array
{
    $passed = $person;
    $person = $person ?? flow_inkorg_linked_person();
    if (flow_inkorg_is_admin()) {
        // Flow: samma ordning som bolagslistan (scan). Andra kunder: de kända inkorgsbolagen.
        $scan = function_exists('flow_ext_inkorg_place') && flow_ext_inkorg_place('admin_uses_scan_ids') === true;

        return $scan && function_exists('flow_company_scan_ids') ? flow_company_scan_ids() : flow_inkorg_known_boxes();
    }
    if ($passed === null && !is_array($person) && function_exists('flow_is_shared_login_email') && function_exists('flow_shared_identity_companies')) {
        $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
        if (flow_is_shared_login_email($email)) {
            return flow_shared_identity_companies();
        }
    }
    if (!is_array($person)) {
        return [];
    }
    $co = (string) ($person['company'] ?? '');
    return in_array($co, flow_inkorg_known_boxes(), true) ? [$co] : [];
}

/**
 * Bolag att skicka Nytt mejl från. Som person_companies, men en inloggad utan kopplad person
 * i kund ≥ 2 får kundens kända inkorgsbolag. Kund 1 och bilagor rörs inte.
 */
function flow_inkorg_compose_companies(): array
{
    $own = flow_inkorg_person_companies();
    if ($own !== [] || flow_tenant_param() <= 1) {
        return $own;
    }
    if (!flow_auth_ok()) {
        return [];
    }

    return is_array(flow_inkorg_linked_person()) ? [] : flow_inkorg_known_boxes();
}

function flow_inkorg_message_company(array $msg): string
{
    $c = (string) ($msg['company'] ?? $msg['brand'] ?? '');
    if (in_array($c, flow_company_scan_ids(), true)) {
        return $c;
    }
    $src = (string) ($msg['source'] ?? '');
    $blob = mb_strtolower($src . ' ' . (string) ($msg['graph_mailbox'] ?? '') . ' ' . (string) ($msg['to'] ?? ''));
    if (in_array('branch', flow_company_scan_ids(), true) && ($src === 'graph-branch' || str_contains($blob, 'branch-demo') || str_contains($blob, 'branch'))) {
        return 'branch';
    }
    if (in_array('hq', flow_company_scan_ids(), true) && ($src === 'graph-hq' || str_contains($blob, 'hq-demo') || str_contains($blob, 'hq'))) {
        return 'hq';
    }
    return '';
}

/**
 * Bolag för ett omärkt mejl: bolaget på listans egen rad för mejlets ärende (alla trådens mejl,
 * trådmeta, märke och låsning), så bilagan följer samma bolag som raden. Tenant-scopad uppslagning.
 * Kan raden inte laddas blir svaret '' (nekad som på main), aldrig ett öppnare val.
 */
function flow_inkorg_unstamped_message_company(array $msg): string
{
    if (!function_exists('flow_inkorg_thread_one')) {
        return '';
    }
    // Som listans COALESCE(NULLIF(thread_id,''), id): tomt thread_id följer id.
    $tid = trim((string) ($msg['thread_id'] ?? '')) ?: trim((string) ($msg['id'] ?? ''));
    try {
        $row = flow_inkorg_thread_one($tid);
    } catch (Throwable) {
        return '';
    }

    return is_array($row) ? trim((string) ($row['company'] ?? '')) : '';
}

/**
 * Bilaga. Den som har ett hemmabolag får bara det bolagets bilagor, även om
 * actor-listan visar båda kontoren. Utan person (tom actor-lista) gäller samma
 * bolagsregel som att öppna ärendet.
 * Meddelandet är redan läst i den här tenanten.
 */
function flow_inkorg_may_fetch_attachment(array $msg): bool
{
    $stored = trim((string) ($msg['company'] ?? ''));
    $company = $stored !== '' ? $stored : flow_inkorg_message_company($msg);
    if ($company === '') {
        $company = flow_inkorg_unstamped_message_company($msg);
    }
    $person = flow_inkorg_person_companies();
    if ($person !== []) {
        return in_array($company, $person, true);
    }
    if (!function_exists('flow_actor_companies') || flow_actor_companies() === null) {
        return false;
    }

    return flow_inkorg_thread_row_allowed([
        'id' => trim((string) ($msg['thread_id'] ?? '')) ?: trim((string) ($msg['id'] ?? '')),
        'company' => $company,
        'messages' => [$msg],
    ]);
}

/**
 * Räkning utan personuppgifter: inloggningar som inte går att koppla till en person,
 * och senaste sidladdningar (3 dygn) där ingen kopplad person fanns.
 *
 * @return array{ok:bool,logins_total:int,logins_without_person:int,recent_sessions_without_person:int,recent_days:int}
 */
function flow_inkorg_unlinked_login_counts(): array
{
    $total = 0;
    $unlinked = 0;
    $entries = function_exists('flow_auth_entries') ? flow_auth_entries() : [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $total++;
        if (!flow_inkorg_login_entry_linked($entry)) {
            $unlinked++;
        }
    }
    $days = 3;
    $sessions = [];
    $path = function_exists('flow_who_diag_path') ? flow_who_diag_path() : '';
    if ($path !== '' && is_file($path)) {
        $cut = date('Y-m-d H:i:s', time() - $days * 86400);
        $lines = (array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach (array_slice($lines, -3000) as $line) {
            $row = json_decode((string) $line, true);
            if (!is_array($row) || (string) ($row['at'] ?? '') < $cut) {
                continue;
            }
            $src = (string) ($row['me_src'] ?? '');
            $linked = ($row['me'] ?? null) !== null && $row['me'] !== '' && !in_array($src, ['none', 'pick', 'pick-none'], true);
            if ($linked) {
                continue;
            }
            $id = '';
            $fp = strtolower(trim((string) ($row['fp'] ?? '')));
            $key = trim((string) ($row['key'] ?? ''));
            if ($fp !== '' && strlen($fp) === 16 && ctype_xdigit($fp)) {
                $id = 'fp:' . $fp;
            } elseif ($key !== '') {
                $id = $key;
            }
            if ($id !== '') {
                $sessions[$id] = true;
            }
        }
    }
    return [
        'ok' => true,
        'logins_total' => $total,
        'logins_without_person' => $unlinked,
        'recent_sessions_without_person' => count($sessions),
        'recent_days' => $days,
    ];
}

function flow_inkorg_login_entry_linked(array $entry): bool
{
    $email = trim((string) ($entry['email'] ?? ''));

    return $email !== '' && function_exists('flow_person_by_email') && flow_person_by_email($email) !== null;
}
