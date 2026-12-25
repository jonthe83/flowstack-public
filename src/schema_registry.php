<?php

declare(strict_types=1);

/**
 * Schemaregistret: alla funktioner som skapar eller utökar tabeller, samlade på ett ställe.
 * Migreringskörarens (src/schema_runner.php) enda källa. Delad databas: tabellerna är gemensamma för alla kunder
 * (tenant_id i raderna), så körningen är densamma för alla.
 *
 * Varje post är en funktion med signaturen (PDO $pdo, string $driver). Ny flow_ensure_*-funktion som saknas här
 * fäller tests/schema_registry_test.php. Kundkod listar sina egna i kunder/<mapp>/schema_registry.php
 * (mappen kommer från kunder/registry.php), så kärnan nämner ingen kund.
 * Bara additiv DDL: docs/sql-regler.md, avsnitt «Additivt schema».
 */

/**
 * Poster som inte hör hemma i registret, med skäl. Testet kräver att varje flow_ensure_* står här eller i registret.
 *
 * @return array<string, string>
 */
function flow_schema_registry_skipped(): array
{
    return [
        'flow_ensure_incoming_token' => 'skapar en webhooknyckel, inte schema',
        'flow_ensure_table_columns' => 'hjälpfunktion som anropas med tabell och kolumner av de andra',
        'flow_ensure_offert_mall_fil_bytes' => 'körs av flow_ensure_offert_mall (i migreringen), lägger bara till kolumnen bytes',
        'flow_ensure_tenant_pk' => 'körs av flow_ensure_tenant_columns (i migreringen), kräver tabellista',
        'flow_ensure_tenant_indexes' => 'körs av flow_ensure_tenant_columns (i migreringen), kräver tabellista',
    ];
}

/**
 * Kärnans poster i den ordning migreringen kör dem, sedan de som annars skapas lat vid första användning.
 *
 * @return list<string>
 */
function flow_schema_registry_core(): array
{
    return [
        'flow_ensure_booking_contact_columns',
        'flow_ensure_booking_heading_column',
        'flow_ensure_reminder_contact_columns',
        'flow_ensure_assignees_columns',
        'flow_ensure_reminder_apple_columns',
        'flow_ensure_booking_company_column',
        'flow_ensure_booking_job_type_width',
        'flow_ensure_reminder_company_columns',
        'flow_ensure_reminder_tap_columns',
        'flow_ensure_reminder_ort_column',
        'flow_ensure_reminder_postal_column',
        'flow_ensure_contact_id_columns',
        'flow_ensure_list_indexes',
        'flow_ensure_reminder_thread_column',
        'flow_ensure_json_doc_tables',
        'flow_ensure_inbox_link_undo_table',
        'flow_ensure_contacts_merge_undo_table',
        'flow_ensure_contact_dedupe_dismissed_table',
        'flow_ensure_contact_notes_table',
        'flow_ensure_booking_series_tables',
        'flow_ensure_deal_tables',
        'flow_ensure_inkorg_paminnelse_table',
        'flow_ensure_ai_tables',
        'flow_ensure_api_tables',
        'flow_ensure_oauth_tables',
        'flow_ensure_booking_delete_undo',
        'flow_ensure_contact_email_audit',
        'flow_ensure_order_owner_audit',
        'flow_ensure_tenant_config',
        'flow_ensure_tenant_secrets',
        'flow_ensure_job_state',
        'flow_ensure_tenants',
        'flow_ensure_platform_status',
        'flow_ensure_klicktest',
        'flow_ensure_remain_doc',
        'flow_ensure_tenant_domain_login',
        'flow_ensure_users',
        'flow_ensure_auth_password_login',
        'flow_ensure_auth_account_invites',
        'flow_ensure_auth_handoff',
        'flow_ensure_platform_admin_entries',
        'flow_ensure_auth_terms_accepted',
        'flow_ensure_auth_totp',
        'flow_ensure_order_mobil_audit',
        'flow_ensure_reminder_admin_audit',
        'flow_ensure_notis_switches',
        'flow_ensure_notis_sends',
        'flow_ensure_notis_history',
        'flow_ensure_inkorg_tables',
        'flow_ensure_inkorg_list_gen_cols',
        'flow_ensure_inkorg_list_plan_cols',
        'flow_ensure_inkorg_list_plan_offer_cols',
        'flow_ensure_inkorg_offer_cols',
        'flow_ensure_inkorg_classify_err_cols',
        'flow_ensure_inkorg_label_col',
        'flow_ensure_hs_import_count_index',
        'flow_ensure_contacts_tables',
        'flow_ensure_contact_search_prefix',
        'flow_ensure_data_jobs',
        'flow_ensure_fortnox_order_audit',
        'flow_ensure_inbox_reclassify_audit',
        'flow_ensure_inbox_klassning_log',
        'flow_ensure_inbox_misclass',
        'flow_ensure_inbox_service_skip',
        'flow_ensure_inbox_sent',
        'flow_ensure_inbox_thread_override',
        'flow_ensure_branch_hs_cursor',
        'flow_ensure_graph_hook_queue',
        'flow_ensure_quote_outbox',
        'flow_ensure_lm_lookup_queue',
        'flow_ensure_offert_logg',
        'flow_ensure_offert_logg_amne',
        'flow_ensure_salestack_order',
        'flow_ensure_ctastack_dismiss',
        'flow_ensure_lead_mail_tables',
        'flow_ensure_reminder_list_index',
        'flow_ensure_tenant_columns',
        'flow_ensure_contact_omsattning_t',
        'flow_ensure_omsattning_import_journal',
        'flow_ensure_customers_t',
        'flow_ensure_search_doc',
        // Skapas annars lat vid första användning.
        'flow_ensure_booking_company_status_index',
        'flow_ensure_reminder_list_open_index',
        'flow_ensure_reminder_done_page_index',
        'flow_ensure_reminder_tally_index',
        'flow_ensure_order_delete_audit',
        'flow_ensure_ses_inbound_tables',
        'flow_ensure_quote_watchdog',
        'flow_ensure_sent_hold_undo',
        'flow_ensure_offert_mall',
        'flow_ensure_esign_once',
        'flow_ensure_esign_templates_archived',
        'flow_ensure_esign_template_signers_email',
        'flow_ensure_esign_template_signers_name',
        'flow_ensure_esign_rate_t',
        'flow_ensure_esign_links',
        'flow_ensure_mail_domain_setup',
        'flow_ensure_contact_secondary_columns',
        'flow_ensure_contact_emails',
        'flow_ensure_contact_conflict_undo',
        'flow_ensure_contacts_deleted',
        'flow_ensure_contacts_sole_undo',
        'flow_ensure_fastighet_undo',
        'flow_ensure_inbox_link_undo_columns',
        'flow_ensure_newsletter_tables',
        'flow_ensure_utskick_tables',
        'flow_ensure_booking_company_audit',
        'flow_ensure_inkorg_views_columns',
        'flow_ensure_kundnyckel_medel_t',
        'flow_ensure_kundnyckel_rest_t',
        'flow_ensure_json_docs_t',
        'flow_ensure_inbox_undo_store',
        'flow_ensure_lm_lookup_cache',
    ];
}

/**
 * Kärnans poster som bor i moduler bootstrap inte alltid har laddat: namn => fil relativt src/.
 * Körningen laddar filen först. Tabellerna skapas annars lat vid första användning, vilket schema_ddl av stoppar.
 *
 * @return array<string, string>
 */
function flow_schema_registry_core_files(): array
{
    return [
        'flow_mail_queue_ensure' => 'mail_queue/MailQueueDomain.php',
        'flow_inkorg_side_ensure' => 'inkorg_side/SideDomain.php',
        'flow_ensure_inkorg_thread_presence' => '../schema/inkorg_presence.php',
        'flow_send_guard_ensure' => 'send_guard_brake.php',
        'flow_ensure_address_extract' => 'address/AddressRepository.php',
        'flow_ensure_fortnox_links' => 'fortnox_links/FortnoxLinkRepository.php',
        'flow_ensure_spiris_links' => 'spiris_links/SpirisLinkRepository.php',
        'flow_ensure_crm_relation' => 'db/crm_tabeller.php',
        'flow_ensure_attgora_tasks' => 'db/attgora_tabeller.php',
        'flow_ensure_notes_team' => 'db/anteckningar_tabeller.php',
        'flow_ensure_case_tables' => 'db/arenden_tabeller.php',
        'flow_ensure_mail_accounts' => 'mail_accounts/MailAccountsRepository.php',
        'flow_ensure_mail_provider_claims' => 'mail_accounts/MailAccountsRepository.php',
        'flow_ensure_mail_consent_states' => 'mail_accounts/M365ConsentStates.php',
        'flow_ensure_mail_rate' => 'mail_accounts/MailRate.php',
        'flow_ensure_mail_calendar_write' => 'mail_calendar/Write.php',
        'flow_ensure_mail_calendar_series' => 'mail_calendar/Series.php',
        'flow_ensure_nav_prefs' => 'nav_prefs.php',
        'flow_whatsapp_ensure_tables' => 'whatsapp/WhatsappDomain.php',
    ];
}

/**
 * Kundkodens poster: kunder/<mapp>/schema_registry.php returnerar list<array{fn: string, file: string}>
 * (file relativt kundmappen). Mapparna kommer från kunder/registry.php.
 *
 * @return list<array{fn: string, file: string, dir: string}>
 */
function flow_schema_registry_customer(): array
{
    $reg = FLOW_ROOT . '/kunder/registry.php';
    $dirs = is_file($reg) ? require $reg : [];
    $out = [];
    foreach (array_values(array_unique(array_map('strval', is_array($dirs) ? $dirs : []))) as $dir) {
        if (preg_match('/^[a-z0-9_-]+$/', $dir) !== 1) {
            continue;
        }
        $file = FLOW_ROOT . '/kunder/' . $dir . '/schema_registry.php';
        if (!is_file($file)) {
            continue;
        }
        $rows = require $file;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['fn'], $row['file']) && preg_match('/^[A-Za-z0-9_.\/-]+\.php$/', (string) $row['file']) === 1
                && !str_contains((string) $row['file'], '..')) {
                $out[] = ['fn' => (string) $row['fn'], 'file' => (string) $row['file'], 'dir' => $dir];
            }
        }
    }

    return $out;
}

/**
 * Hela registret: namn => fil som ska laddas först ('' = redan laddad av bootstrap).
 *
 * @return array<string, string>
 */
function flow_schema_registry(): array
{
    $all = [];
    foreach (flow_schema_registry_core() as $fn) {
        $all[$fn] = '';
    }
    foreach (flow_schema_registry_core_files() as $fn => $file) {
        $all[$fn] = __DIR__ . '/' . $file;
    }
    foreach (flow_schema_registry_customer() as $row) {
        $all[$row['fn']] = FLOW_ROOT . '/kunder/' . $row['dir'] . '/' . $row['file'];
    }

    return $all;
}
