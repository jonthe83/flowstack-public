<?php

declare(strict_types=1);

/**
 * Tenant-spärren: tabellista, testläge, träffar, saknad tenant_id och index-specar.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

class FlowTenantGuardException extends RuntimeException
{
}

/** @return list<string> Gemener. Tester får byta listan med $GLOBALS['_FLOW_TENANT_TABLES_TEST'] när testförspelet är aktivt. */
function flow_tenant_tables(): array
{
    $list = FLOW_TENANT_TABLES;
    if (isset($GLOBALS['_FLOW_TENANT_TABLES_TEST']) && is_array($GLOBALS['_FLOW_TENANT_TABLES_TEST']) && flow_tenant_guard_test_env()) {
        $list = $GLOBALS['_FLOW_TENANT_TABLES_TEST'];
    }

    return array_values(array_map(static fn ($t): string => strtolower((string) $t), $list));
}

function flow_tenant_guard_test_env(): bool
{
    if (!empty($GLOBALS['FLOW_TEST']) || getenv('FLOW_TEST') === '1' || function_exists('flow_store_pdo_override')) {
        return true;
    }
    // Ett testskript som körs direkt (php tests/x_test.php) utan testförspelet.
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['argv'][0] ?? ''));
    $real = $script === '' ? false : realpath($script); // `cd tests && php x_test.php` ger en relativ sökväg
    $script = str_replace('\\', '/', $real === false ? $script : $real);

    return PHP_SAPI === 'cli' && preg_match('#(^|/)tests/[^/]+\.php$#', $script) === 1;
}

/** Test och CI: spärren kastar. _FLOW_TENANT_GUARD_AS_PROD låter ett test prova produktionsläget. */
function flow_tenant_guard_is_test(): bool
{
    return flow_tenant_guard_test_env() && empty($GLOBALS['_FLOW_TENANT_GUARD_AS_PROD']);
}

/** 'log' (standard) eller 'block'. Config tenant_guard. */
function flow_tenant_guard_mode(): string
{
    $mode = function_exists('flow_config') ? flow_config()['tenant_guard'] ?? 'log' : 'log';

    return strtolower(trim((string) $mode)) === 'block' ? 'block' : 'log';
}

/** Antal spärrträffar i den här testprocessen. Ett test som väntar träffar nollar dem med flow_tenant_guard_hits_reset(). */
function flow_tenant_guard_hits(): int
{
    return (int) ($GLOBALS['_FLOW_TENANT_GUARD_HITS'] ?? 0);
}

function flow_tenant_guard_hits_reset(): void
{
    $GLOBALS['_FLOW_TENANT_GUARD_HITS'] = 0;
}

/**
 * En träff i test räknas, även när ett catch (Throwable) sväljer undantaget. Testprocessen avslutas med
 * status 1 och raden «tenant_guard: N spärrträffar» på STDERR, och run_php_tests.py faller på den raden.
 */
function flow_tenant_guard_note_hit(): void
{
    static $registered = false;
    $GLOBALS['_FLOW_TENANT_GUARD_HITS'] = flow_tenant_guard_hits() + 1;
    if ($registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(static function (): void {
        $n = flow_tenant_guard_hits();
        if ($n > 0) {
            fwrite(STDERR, 'tenant_guard: ' . $n . " spärrträffar\n");
            exit(1);
        }
    });
}

/**
 * En fråga som nämner en tenant-tabell utan eget villkor `tenant_id = ?` (se src/tenants/TenantSqlGuard.php).
 * Kastar i test och CI. I produktion loggas den (en rad per tabell och request, bara tabellnamnet, aldrig SQL eller
 * värden), och den kastar när tenant_guard = 'block'. Resultatet cachas per hash av SQL-strängen, med tak på antal
 * och på storlek.
 */
function flow_tenant_guard(string $sql): void
{
    // Serverbackupen (src/schema_backup.php) läser hela databasen, alla kunders rader, med flera nivåers skydd runt sig
    // (token i deploy-PHP, filer 0600 utanför webroot). Flaggan sätts bara runt dumpens egna SELECT och nollas efteråt.
    if (!empty($GLOBALS['_FLOW_SCHEMA_BACKUP'])) {
        return;
    }
    $tables = flow_tenant_tables();
    if ($tables === []) {
        return;
    }
    static $cache = [];
    static $bytes = 0;
    static $signature = '';
    static $logged = [];
    $sig = implode('|', $tables);
    if ($sig !== $signature || count($cache) >= 2000 || $bytes > 262144) {
        $cache = [];
        $bytes = 0;
        $signature = $sig;
    }
    $key = md5($sql);
    if (!isset($cache[$key])) {
        if (!is_file(dirname(__DIR__) . '/tenants/TenantSqlGuard.php')) {
            return; // brytaren: en installation utan src/tenants/ ska inte få fatal (tenant_brytare_test)
        }
        require_once dirname(__DIR__) . '/tenants/TenantSqlGuard.php';
        $bad = FlowTenantSqlGuard::violation($sql, $tables);
        $cache[$key] = [$bad, $bad === '' ? '' : FlowTenantSqlGuard::insertMissingTenant($sql, $tables)];
        $bytes += 64 + strlen($bad);
    }
    [$table, $write] = $cache[$key];
    if ($table === '') {
        return;
    }
    $test = flow_tenant_guard_is_test();
    if ($test) {
        flow_tenant_guard_note_hit();
    } elseif (!isset($logged[$table])) {
        $logged[$table] = true;
        error_log('tenant_guard: fråga mot ' . $table . ' utan tenant_id');
    }
    if ($test) {
        throw new FlowTenantGuardException('Fråga mot ' . $table . ' saknar tenant_id.');
    }
    if ($write !== '') {
        // tenant_id har ingen default: en rad utan kund-id vägras alltid, även i läget log, och anmäls.
        flow_tenant_missing_report_queue($write, 'guard:insert_utan_tenant_id');
        throw new FlowTenantGuardException('Skrivning till ' . $write . ' saknar tenant_id.');
    }
    if (flow_tenant_guard_mode() === 'block') {
        throw new FlowTenantGuardException('Fråga mot ' . $table . ' saknar tenant_id.');
    }
}

/** Lägger en felanmälan om en vägrad skrivning utan kund-id (src/tenants/tenant_missing_report.php). Kastar aldrig. */
function flow_tenant_missing_report_queue(string $table, string $signature): void
{
    try {
        if (!function_exists('flow_tenant_missing_report')) {
            if (!is_file(dirname(__DIR__) . '/tenants/tenant_missing_report.php')) {
                return;
            }
            require_once dirname(__DIR__) . '/tenants/tenant_missing_report.php';
        }
        flow_tenant_missing_report($table, $signature);
    } catch (Throwable) {
    }
}

/**
 * Databasen vägrade en rad utan tenant_id (ingen default): `Field 'tenant_id' doesn't have a default value` (MySQL)
 * eller `NOT NULL constraint failed: t.tenant_id` (SQLite). Anmäls; anroparen kastar felet vidare.
 */
function flow_tenant_missing_db_error(PDOException $e, string $sql): void
{
    $msg = $e->getMessage();
    if (preg_match('/NOT NULL constraint failed: (?:(\w+)\.)?tenant_id\b/', $msg, $m) === 1) {
        $table = strtolower((string) ($m[1] ?? ''));
    } elseif (preg_match('/Field \'tenant_id\' does(?:n\'t| not) have a default value|Column \'tenant_id\' cannot be null/', $msg) === 1) {
        $table = preg_match('/^\s*(?:insert|replace)\b(?:\s+(?:or\s+\w+|ignore|low_priority|delayed|high_priority))*\s+(?:into\s+)?[`"]?(?:\w+[`"]?\.[`"]?)?(\w+)/i', $sql, $t) === 1 ? strtolower($t[1]) : '';
    } else {
        return;
    }
    flow_tenant_missing_report_queue($table, 'db:tenant_id_saknas');
}

/**
 * tenant_id som heltal för en INSERT. Konvention för tenant-tabeller: tenant_id står först i kolumnlistan och värdet
 * skrivs som tal i SQL-texten (`VALUES (' . flow_tenant_sql_id() . ', ?, ...)`), inte som `?`. Då kan fönstret före
 * migreringen (flow_tenant_sql_legacy) ta bort kolumnen utan att parametrarna förskjuts.
 */
function flow_tenant_sql_id(): string
{
    return (string) flow_tenant_param();
}

/** Tenant för parametrar (`tenant_id = ?`). Med tenant_mode på laddas valet om det inte redan är laddat (aldrig tyst 1). */
function flow_tenant_param(): int
{
    if (isset($GLOBALS['_FLOW_TABLE_COUNT_TENANT'])) {
        return (int) $GLOBALS['_FLOW_TABLE_COUNT_TENANT'];
    }
    if (!function_exists('flow_tenant_id') && function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once dirname(__DIR__) . '/tenant.php';
    }

    return function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
}

/**
 * Index med tenant_id först, ett per tenant-tabell. Namn => [tabell, kolumner]. Index är prestanda: ett misslyckat
 * index loggas men stoppar inte migreringen (kolumnen gör det).
 *
 * @return array<string, array{0:string, 1:string}>
 */
function flow_tenant_index_specs(): array
{
    return [
        'contacts_tenant' => ['contacts', 'tenant_id, sort_key'],
        'contact_email_audit_tenant' => ['contact_email_audit', 'tenant_id, created_at'],
        'contacts_merge_undo_tenant' => ['contacts_merge_undo', 'tenant_id, undo_id'],
        'contact_conflict_undo_tenant' => ['contact_conflict_undo', 'tenant_id, batch_id'],
        'contact_notes_tenant' => ['contact_notes', 'tenant_id, contact_id, created_at, id'],
        'contacts_deleted_tenant' => ['contacts_deleted', 'tenant_id, deleted_at'],
        'contacts_sole_undo_tenant' => ['contacts_sole_undo', 'tenant_id, batch_id'],
        'customers_tenant' => ['customers', 'tenant_id, id'],
        'contact_omsattning_tenant' => ['contact_omsattning', 'tenant_id, contact_id'],
        'contact_omsattning_invoice_tenant' => ['contact_omsattning_invoice', 'tenant_id, company, document_number'],
        'contact_omsattning_customer_tenant' => ['contact_omsattning_customer', 'tenant_id, company, customer_number'],
        'contact_omsattning_state_tenant' => ['contact_omsattning_state', 'tenant_id, company'],
        'contacts_write_snapshot_tenant' => ['contacts_write_snapshot', 'tenant_id, snapshot_id'],
        'contacts_write_snapshot_meta_tenant' => ['contacts_write_snapshot_meta', 'tenant_id, created_at'],
        'kontakter_backfill_addr_tenant' => ['kontakter_backfill_addr', 'tenant_id, key_hash'],
        'kontakter_backfill_journal_tenant' => ['kontakter_backfill_journal', 'tenant_id, run_id'],
        'kontakter_backfill_cursor_tenant' => ['kontakter_backfill_cursor', 'tenant_id, source, company'],
        'kontakter_backfill_applied_tenant' => ['kontakter_backfill_applied', 'tenant_id, source, source_ref'],
        'kontakter_backfill_postnr_tenant' => ['kontakter_backfill_postnr', 'tenant_id, postal'],
        'reminders_tenant' => ['reminders', 'tenant_id, list_id'],
        'reminder_lists_tenant' => ['reminder_lists', 'tenant_id, id'],
        'reminder_admin_audit_tenant' => ['reminder_admin_audit', 'tenant_id, reminder_id'],
        'reminder_dedupe_log_tenant' => ['reminder_dedupe_log', 'tenant_id, batch_id'],
        'reminder_restore_log_tenant' => ['reminder_restore_log', 'tenant_id, batch_id'],
        'notes_tenant' => ['notes', 'tenant_id, id'],
        'notes_state_tenant' => ['notes_state', 'tenant_id, id'],
        'purchased_reclassify_undo_tenant' => ['purchased_reclassify_undo', 'tenant_id, batch_id'],
        'bookings_tenant' => ['bookings', 'tenant_id, starts_at'],
        'booking_series_tenant' => ['booking_series', 'tenant_id, status, anchor_date'],
        'deals_tenant' => ['deals', 'tenant_id, status, step, updated_at'],
        'deals_tenant_contact' => ['deals', 'tenant_id, contact_id'],
        'deal_events_tenant' => ['deal_events', 'tenant_id, deal_id, id'],
        'deal_links_tenant' => ['deal_links', 'tenant_id, deal_id'],
        'attgora_tasks_tenant' => ['attgora_tasks', 'tenant_id, user_id, done_at'],
        'inkorg_paminnelser_tenant' => ['inkorg_paminnelser', 'tenant_id, status, due_date'],
        'ai_settings_tenant' => ['ai_settings', 'tenant_id'],
        'ai_app_settings_tenant' => ['ai_app_settings', 'tenant_id, app'],
        'ai_permissions_tenant' => ['ai_permissions', 'tenant_id, perm_key'],
        'ai_usage_tenant' => ['ai_usage', 'tenant_id, app, period'],
        'ai_log_tenant' => ['ai_log', 'tenant_id, created_at'],
        'ai_drafts_tenant' => ['ai_drafts', 'tenant_id, status, id'],
        'booking_outlook_events_tenant' => ['booking_outlook_events', 'tenant_id, booking_id'],
        'outlook_sync_state_tenant' => ['outlook_sync_state', 'tenant_id, email'],
        'user_responsibility_tenant' => ['user_responsibility', 'tenant_id, person_id'],
        'booking_resource_audit_tenant' => ['booking_resource_audit', 'tenant_id, booking_id'],
        'booking_company_audit_tenant' => ['booking_company_audit', 'tenant_id, booking_id'],
        'booking_delete_undo_tenant' => ['booking_delete_undo', 'tenant_id, undo_id'],
        'booking_order_link_log_tenant' => ['booking_order_link_log', 'tenant_id, undo_id'],
        'booking_move_queue_tenant' => ['booking_move_queue', 'tenant_id, updated_at'],
        'booking_move_sent_tenant' => ['booking_move_sent', 'tenant_id, booking_id, starts_at'],
        'log_graph_events_tenant' => ['log_graph_events', 'tenant_id, email, booking_id'],
        'log_graph_week_tenant' => ['log_graph_week', 'tenant_id, cache_key'],
        'purchases_tenant' => ['purchases', 'tenant_id, reminder_id'],
        'order_delete_audit_tenant' => ['order_delete_audit', 'tenant_id, reminder_id'],
        'order_delete_undo_tenant' => ['order_delete_undo', 'tenant_id, reminder_id'],
        'order_notes_tenant' => ['order_notes', 'tenant_id, order_id, deleted_at'],
        'order_note_images_tenant' => ['order_note_images', 'tenant_id, note_id'],
        'flow_swish_payouts_tenant' => ['flow_swish_payouts', 'tenant_id, status, created_at'],
        'order_mobil_audit_tenant' => ['order_mobil_audit', 'tenant_id, reminder_id'],
        'order_owner_audit_tenant' => ['order_owner_audit', 'tenant_id, reminder_id'],
        'order_restore_log_tenant' => ['order_restore_log', 'tenant_id, undo_id'],
        'order_state_restore_log_tenant' => ['order_state_restore_log', 'tenant_id, undo_id'],
        'fortnox_order_audit_tenant' => ['fortnox_order_audit', 'tenant_id, reminder_id'],
        'fastighet_refresh_log_tenant' => ['fastighet_refresh_log', 'tenant_id, batch_id'],
        'fastighet_undo_tenant' => ['fastighet_undo', 'tenant_id, batch_id'],
        'pp_job_tenant_status' => ['pp_job', 'tenant_id, status, created_at'], // pp_*: samma indexnamn som kundkodens CREATE INDEX
        'pp_job_line_tenant_job' => ['pp_job_line', 'tenant_id, job_id, sort_order'],
        'pp_resource_tenant_type' => ['pp_resource', 'tenant_id, res_type, active'],
        'pp_job_resource_tenant_res' => ['pp_job_resource', 'tenant_id, resource_id, start_at'],
        'pp_resource_login_tenant_email' => ['pp_resource_login', 'tenant_id, login_email, resource_id'],
        'pp_time_entry_tenant_job' => ['pp_time_entry', 'tenant_id, job_id, resource_id'],
        'pp_job_checklist_tenant_job' => ['pp_job_checklist', 'tenant_id, job_id, sort_order'],
        'pp_fortnox_outbox_tenant_status' => ['pp_fortnox_outbox', 'tenant_id, status, created_at'],
        'pp_fortnox_outbox_event_tenant_job' => ['pp_fortnox_outbox_event', 'tenant_id, job_id, at'],
        'pp_fortnox_outbox_event_tenant_outbox' => ['pp_fortnox_outbox_event', 'tenant_id, outbox_id, id'],
        'pp_fortnox_outbox_rut_party' => ['pp_fortnox_outbox_rut', 'tenant_id, outbox_id, party_id'],
        'pp_fortnox_kontroll_tenant' => ['pp_fortnox_kontroll', 'tenant_id'],
        'pp_fortnox_kontroll_logg_tenant_at' => ['pp_fortnox_kontroll_logg', 'tenant_id, at'],
        'pp_ics_token_tenant_res' => ['pp_ics_token', 'tenant_id, resource_id, revoked_at'],
        'pp_quote_tenant_job' => ['pp_quote', 'tenant_id, job_id, version'],
        'pp_quote_line_tenant_quote' => ['pp_quote_line', 'tenant_id, quote_id, sort_order'],
        'pp_subcontractor_tenant_active' => ['pp_subcontractor', 'tenant_id, active, name'],
        'pp_subcontract_offer_tenant_job' => ['pp_subcontract_offer', 'tenant_id, job_id, status'],
        'pp_job_part_tenant_job_role' => ['pp_job_part', 'tenant_id, job_id, role'],
        'pp_ue_event_tenant_offer' => ['pp_ue_event', 'tenant_id, offer_id, created_at'],
        'pp_quote_link_tenant_quote' => ['pp_quote_link', 'tenant_id, quote_id, kind, status'],
        'pp_tax_party_tenant_quote' => ['pp_tax_party', 'tenant_id, quote_id, active'],
        'pp_inquiry_tenant_status' => ['pp_inquiry', 'tenant_id, status, created_at'],
        'pp_inquiry_key_tenant_hash' => ['pp_inquiry_key', 'tenant_id, key_sha256, revoked_at'],
        'pp_ue_time_tenant_job' => ['pp_ue_time', 'tenant_id, job_id, offer_id'],
        'pp_time_attest_log_tenant_entry' => ['pp_time_attest_log', 'tenant_id, kind, entry_id'],
        'pp_invoice_basis_tenant_status' => ['pp_invoice_basis', 'tenant_id, status, issued_at'],
        'pp_tax_claim_tenant_status' => ['pp_tax_claim', 'tenant_id, status, created_at'],
        'pp_import_batch_tenant_status' => ['pp_import_batch', 'tenant_id, status, created_at'],
        'pp_import_ref_tenant_batch' => ['pp_import_ref', 'tenant_id, import_batch, kind'],
        'pp_import_ref_uq' => ['pp_import_ref', 'tenant_id, kind, external_id, live'],
        'address_extract_audit_tenant' => ['address_extract_audit', 'tenant_id, created_at'],
        'record_delete_audit_tenant' => ['record_delete_audit', 'tenant_id, created_at'],
        'esign_events_tenant' => ['esign_events', 'tenant_id, doc_token, id'],
        'esign_fields_tenant' => ['esign_fields', 'tenant_id, doc_token'],
        'esign_links_tenant' => ['esign_links', 'tenant_id, doc_token'],
        'esign_links_tenant_contact' => ['esign_links', 'tenant_id, contact_id'],
        'esign_links_tenant_deal' => ['esign_links', 'tenant_id, deal_id'],
        'esign_meta_tenant' => ['esign_meta', 'tenant_id, doc_token'],
        'esign_nonce_tenant' => ['esign_nonce', 'tenant_id, nonce'],
        'esign_once_tenant' => ['esign_once', 'tenant_id, token'],
        'esign_otp_tenant' => ['esign_otp', 'tenant_id, signer_id'],
        'esign_rate_tenant' => ['esign_rate', 'tenant_id, bucket'],
        'esign_reminders_tenant' => ['esign_reminders', 'tenant_id, signer_id, reminder_no'],
        'esign_sent_check_tenant' => ['esign_sent_check', 'tenant_id, status, created_at'],
        'esign_signers_tenant' => ['esign_signers', 'tenant_id, doc_token'],
        'esign_template_fields_tenant' => ['esign_template_fields', 'tenant_id, template_id'],
        'esign_template_signers_tenant' => ['esign_template_signers', 'tenant_id, template_id'],
        'esign_templates_tenant' => ['esign_templates', 'tenant_id, id'],
        'fullmakt_docs_tenant' => ['fullmakt_docs', 'tenant_id, status'],
        'send_queue_tenant' => ['send_queue', 'tenant_id, status'],
        'send_guard_state_tenant' => ['send_guard_state', 'tenant_id'],
        'send_once_tenant' => ['send_once', 'tenant_id, expires_at'],
        'quote_outbox_tenant' => ['quote_outbox', 'tenant_id, status, next_attempt_at'],
        'quote_outbox_event_tenant' => ['quote_outbox_event', 'tenant_id, thread_id'],
        'quote_outbox_manual_undo_tenant' => ['quote_outbox_manual_undo', 'tenant_id, undo_id'],
        'mail_queue_tenant' => ['mail_queue', 'tenant_id, status'],
        'mail_queue_state_tenant' => ['mail_queue_state', 'tenant_id'],
        'external_queue_jobs_tenant' => ['external_queue_jobs', 'tenant_id, kind'],
        'external_queue_jobs_t_tenant' => ['external_queue_jobs_t', 'tenant_id, kind'],
        'log_docs_tenant' => ['log_docs', 'tenant_id'],
        'log_lines_tenant' => ['log_lines', 'tenant_id, kind'],
        'log_who_picks_tenant' => ['log_who_picks', 'tenant_id'],
        'log_webshop_orders_tenant' => ['log_webshop_orders', 'tenant_id, updated_at'],
        'app_error_webhook_tenant' => ['app_error_webhook', 'tenant_id'],
        'data_jobs_tenant' => ['data_jobs', 'tenant_id, job_type'],
        'data_job_locks_tenant' => ['data_job_locks', 'tenant_id'],
        'json_docs_tenant' => ['json_docs', 'tenant_id'],
        'json_docs_t_tenant' => ['json_docs_t', 'tenant_id'],
        'login_throttle_tenant' => ['login_throttle', 'tenant_id'],
        'job_state_tenant' => ['job_state', 'tenant_id, job'],
        'inkorg_list_tenant' => ['inkorg_list', 'tenant_id, company, list_status, list_at'],
        'inkorg_threads_tenant' => ['inkorg_threads', 'tenant_id, updated_at'],
        'inkorg_messages_tenant' => ['inkorg_messages', 'tenant_id, thread_id, received_at'],
        'inkorg_contacts_tenant' => ['inkorg_contacts', 'tenant_id, email'],
        'inkorg_views_tenant' => ['inkorg_views', 'tenant_id, view_id'],
        'inkorg_count_cache_tenant' => ['inkorg_count_cache', 'tenant_id, cache_key'],
        'inkorg_import_cache_tenant' => ['inkorg_import_cache', 'tenant_id, cache_key'],
        'inkorg_corrections_tenant' => ['inkorg_corrections', 'tenant_id, line_hash'],
        'inkorg_assignee_undo_tenant' => ['inkorg_assignee_undo', 'tenant_id, batch'],
        'inkorg_learn_queue_tenant' => ['inkorg_learn_queue', 'tenant_id, qid'],
        'inkorg_resend_jobs_tenant' => ['inkorg_resend_jobs', 'tenant_id, status'],
        'inkorg_side_correction_tenant' => ['inkorg_side_correction', 'tenant_id, id'],
        'inkorg_side_doc_tenant' => ['inkorg_side_doc', 'tenant_id, name'],
        'inkorg_side_flag_tenant' => ['inkorg_side_flag', 'tenant_id, name'],
        'inbox_sent_tenant' => ['inbox_sent', 'tenant_id, thread_id'],
        'inbox_sent_new_tenant' => ['inbox_sent_new', 'tenant_id, send_key'],
        'inbox_klassning_log_tenant' => ['inbox_klassning_log', 'tenant_id, batch'],
        'inbox_misclass_tenant' => ['inbox_misclass', 'tenant_id, id'],
        'inbox_reclassify_audit_tenant' => ['inbox_reclassify_audit', 'tenant_id, id'],
        'inbox_service_skip_tenant' => ['inbox_service_skip', 'tenant_id, thread_id'],
        'inbox_thread_override_tenant' => ['inbox_thread_override', 'tenant_id, thread_id'],
        'inbox_close_retry_tenant' => ['inbox_close_retry', 'tenant_id, thread_id'],
        'inbox_lead_party_tenant' => ['inbox_lead_party', 'tenant_id, thread_id'],
        'inbox_no_email_sms_tenant' => ['inbox_no_email_sms', 'tenant_id, thread_id'],
        'inbox_rebook_pending_tenant' => ['inbox_rebook_pending', 'tenant_id, msg_id'],
        'inbox_link_contacts_undo_tenant' => ['inbox_link_contacts_undo', 'tenant_id, undo_id'],
        'inbox_wix_reclassify_tenant' => ['inbox_wix_reclassify', 'tenant_id, batch'],
        'flow_hs_import_conv_tenant' => ['flow_hs_import_conv', 'tenant_id, id'],
        'flow_hs_import_index_tenant' => ['flow_hs_import_index', 'tenant_id, id'],
        'flow_hs_import_state_tenant' => ['flow_hs_import_state', 'tenant_id'],
        'hs_internal_idem_tenant' => ['hs_internal_idem', 'tenant_id, idem_key'],
        'branch_hs_cursor_tenant' => ['branch_hs_cursor', 'tenant_id'],
        'graph_hook_queue_tenant' => ['graph_hook_queue', 'tenant_id, queued_at'],
        'wix_spam_seen_tenant' => ['wix_spam_seen', 'tenant_id, seen_at'],
        'sent_hold_undo_tenant' => ['sent_hold_undo', 'tenant_id, undo_id'],
        'offert_logg_tenant' => ['offert_logg', 'tenant_id, adress, produkt'],
        'salestack_order_tenant' => ['salestack_order', 'tenant_id, step, id'],
        // 12d (#458): globalt sök och listor sorterar kundens ordrar och trådar efter id respektive list_at utan steg/bolag.
        'salestack_order_tenant_id' => ['salestack_order', 'tenant_id, id'],
        'inkorg_list_tenant_at' => ['inkorg_list', 'tenant_id, list_at, id'],
        'offert_mall_dolj_tenant' => ['offert_mall_dolj', 'tenant_id, mall_id, fil_key'],
        'offert_mall_fil_tenant' => ['offert_mall_fil', 'tenant_id, mall_id, active'],
        'offert_mall_text_tenant' => ['offert_mall_text', 'tenant_id, mall_id'],
        'omtago_leads_tenant' => ['omtago_leads', 'tenant_id, received_at'],
        'omtago_rate_tenant' => ['omtago_rate', 'tenant_id, ip_hash'],
        'lead_resend_log_tenant' => ['lead_resend_log', 'tenant_id, created_at'],
        'lead_send_block_tenant' => ['lead_send_block', 'tenant_id, created_at'],
        'quote_watchdog_tenant' => ['quote_watchdog', 'tenant_id, day'],
        'newsletter_blocks_tenant' => ['newsletter_blocks', 'tenant_id, campaign_id'],
        'newsletter_campaigns_tenant' => ['newsletter_campaigns', 'tenant_id, status'],
        'newsletter_templates_tenant' => ['newsletter_templates', 'tenant_id, archived'],
        'newsletter_segments_tenant' => ['newsletter_segments', 'tenant_id, archived'],
        'newsletter_recipients_contact' => ['newsletter_recipients', 'tenant_id, contact_id, sent_at'],
        'newsletter_recipients_tenant' => ['newsletter_recipients', 'tenant_id, campaign_id, status'],
        'notis_history_tenant' => ['notis_history', 'tenant_id, sent_at'],
        'notis_sends_tenant' => ['notis_sends', 'tenant_id, notis_id, sent_at'],
        'notiser_items_tenant' => ['notiser_items', 'tenant_id, slot'],
        'mail_events_tenant' => ['mail_events', 'tenant_id, campaign_id'],
        'mail_system_sends_tenant' => ['mail_system_sends', 'tenant_id, created_at'],
        'solkampanj_recipients_tenant' => ['solkampanj_recipients', 'tenant_id, status'],
        'utskick_audit_tenant' => ['utskick_audit', 'tenant_id, campaign_id'],
        'sms_sent_tenant' => ['sms_sent', 'tenant_id, booking_id'],
        'sms_sent_state_tenant' => ['sms_sent_state', 'tenant_id'],
    ];
}

function flow_tenant_table_exists(PDO $pdo, string $driver, string $table): bool
{
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    }
    $stmt->execute([$table]);

    return (int) $stmt->fetchColumn() > 0;
}

/** @return list<string> */
function flow_tenant_table_column_names(PDO $pdo, string $driver, string $table): array
{
    $names = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $names[] = strtolower((string) $name);
        }

        return $names;
    }
    $tenantSql = 'PRAGMA table_info(' . $table . ')';
    $stmt = $pdo->query($tenantSql);
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
        $names[] = strtolower((string) ($col['name'] ?? ''));
    }

    return $names;
}

/**
 * Tabeller som har tenant_id men inte står i FLOW_TENANT_TABLES (egen ensure, egen spärr). Bara defaulten tas bort.
 */
const FLOW_TENANT_DEFAULT_EXTRA_TABLES = ['auth_users', 'auth_users_meta', 'companies', 'people', 'tenant_secrets', 'tenant_settings'];
