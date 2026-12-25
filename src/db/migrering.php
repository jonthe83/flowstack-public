<?php

declare(strict_types=1);

/**
 * Migrering för SQLite och MySQL samt kolumner och listindex för bokningar och påminnelser.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_migrate_sqlite(PDO $pdo): void
{
    $GLOBALS['_FLOW_MIGRATE_RUNS'] = (int) ($GLOBALS['_FLOW_MIGRATE_RUNS'] ?? 0) + 1;
    $sql = require FLOW_ROOT . '/schema/sqlite.php';
    if (!is_string($sql) || trim($sql) === '') {
        throw new RuntimeException('Saknar schema/sqlite.php');
    }
    $pdo->exec($sql);
    require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
    ReminderRepository::ensureDefaultList($pdo, 'sqlite');
    flow_ensure_booking_contact_columns($pdo, 'sqlite');
    flow_ensure_reminder_contact_columns($pdo, 'sqlite');
    flow_ensure_assignees_columns($pdo, 'sqlite');
    flow_ensure_reminder_apple_columns($pdo, 'sqlite');
    flow_ensure_booking_company_column($pdo, 'sqlite');
    flow_ensure_reminder_company_columns($pdo, 'sqlite');
    flow_ensure_reminder_tap_columns($pdo, 'sqlite');
    flow_ensure_reminder_ort_column($pdo, 'sqlite');
    flow_ensure_reminder_postal_column($pdo, 'sqlite');
    flow_ensure_contact_id_columns($pdo, 'sqlite');
    flow_ensure_list_indexes($pdo, 'sqlite');
    flow_ensure_reminder_thread_column($pdo, 'sqlite');
    flow_ensure_json_doc_tables($pdo, 'sqlite');
    flow_ensure_inbox_link_undo_table($pdo, 'sqlite');
    flow_ensure_contacts_merge_undo_table($pdo, 'sqlite');
    flow_ensure_booking_delete_undo($pdo, 'sqlite');
    flow_ensure_contact_email_audit($pdo, 'sqlite');
    flow_ensure_order_owner_audit($pdo, 'sqlite');
    flow_ensure_tenant_config($pdo, 'sqlite');
    flow_ensure_tenant_secrets($pdo, 'sqlite');
    flow_ensure_job_state($pdo, 'sqlite');
    flow_ensure_tenants($pdo, 'sqlite');
    flow_ensure_tenant_domain_login($pdo, 'sqlite');
    flow_ensure_auth_password_login($pdo, 'sqlite');
    flow_ensure_auth_account_invites($pdo, 'sqlite');
    flow_ensure_auth_handoff($pdo, 'sqlite');
    flow_ensure_platform_admin_entries($pdo, 'sqlite');
    flow_ensure_auth_terms_accepted($pdo, 'sqlite');
    flow_ensure_auth_totp($pdo, 'sqlite');
    flow_ensure_order_mobil_audit($pdo, 'sqlite');
    flow_ensure_reminder_admin_audit($pdo, 'sqlite');
    flow_ensure_notis_switches($pdo, 'sqlite');
    flow_ensure_notis_sends($pdo, 'sqlite');
    flow_ensure_notis_history($pdo, 'sqlite');
    flow_ensure_inkorg_tables($pdo, 'sqlite');
    flow_ensure_contacts_tables($pdo, 'sqlite');
    flow_ensure_contact_search_prefix($pdo, 'sqlite');
    flow_ensure_data_jobs($pdo, 'sqlite');
    flow_ensure_fortnox_order_audit($pdo, 'sqlite');
    if (function_exists('flow_outlook_ensure')) {
        flow_outlook_ensure($pdo);
    }
    // 12h: user_responsibility_t skapas och kopieras additivt i migreringssteget (som outlook_sync_state), inte först vid sidvisning.
    if (!class_exists('UserRepository', false) && is_file(dirname(__DIR__) . '/users/UserRepository.php')) {
        require_once dirname(__DIR__) . '/users/UserRepository.php';
    }
    if (class_exists('UserRepository', false)) {
        UserRepository::on($pdo)->ensureSchema('sqlite');
    }
    // Anteckningar: notes_t och notes_state_t (nyckel tenant_id, id) skapas och kopieras additivt här, inte vid sidvisning.
    if (!class_exists('NotesRepository', false) && is_file(dirname(__DIR__) . '/notes/NotesRepository.php')) {
        require_once dirname(__DIR__) . '/notes/NotesRepository.php';
    }
    if (class_exists('NotesRepository', false)) {
        NotesRepository::on($pdo)->ensureSchema('sqlite');
    }
    flow_ensure_inbox_reclassify_audit($pdo, 'sqlite');
    flow_ensure_inbox_klassning_log($pdo, 'sqlite');
    flow_ensure_inbox_misclass($pdo, 'sqlite');
    flow_ensure_inbox_service_skip($pdo, 'sqlite');
    flow_ensure_inbox_sent($pdo, 'sqlite');
    if (function_exists('flow_send_once_install')) {
        flow_send_once_install($pdo);
    }
    flow_ensure_inbox_thread_override($pdo, 'sqlite');
    flow_ensure_branch_hs_cursor($pdo, 'sqlite');
    flow_ensure_graph_hook_queue($pdo, 'sqlite');
    flow_ensure_quote_outbox($pdo, 'sqlite');
    flow_ensure_lm_lookup_queue($pdo, 'sqlite');
    flow_ensure_offert_logg($pdo, 'sqlite');
    flow_ensure_salestack_order($pdo, 'sqlite');
    flow_ensure_ctastack_dismiss($pdo, 'sqlite');
    if (function_exists('flow_ensure_lead_mail_tables')) {
        flow_ensure_lead_mail_tables($pdo, 'sqlite');
    }
    flow_ensure_reminder_list_index($pdo, 'sqlite');
    if (function_exists('flow_send_guard_legacy_claims_backfill')) {
        $prevSchemaDdl = $GLOBALS['_FLOW_SCHEMA_DDL'] ?? null;
        $GLOBALS['_FLOW_SCHEMA_DDL'] = true;
        try {
            flow_send_guard_legacy_claims_backfill($pdo);
        } finally {
            if ($prevSchemaDdl === null) {
                unset($GLOBALS['_FLOW_SCHEMA_DDL']);
            } else {
                $GLOBALS['_FLOW_SCHEMA_DDL'] = $prevSchemaDdl;
            }
        }
    }
    flow_ensure_tenant_columns($pdo, 'sqlite');
    flow_booking_week_query_migrate($pdo, 'sqlite');
    flow_booking_company_canon($pdo, 'sqlite');
}

function flow_migrate_mysql(PDO $pdo): void
{
    $GLOBALS['_FLOW_MIGRATE_RUNS'] = (int) ($GLOBALS['_FLOW_MIGRATE_RUNS'] ?? 0) + 1;
    $tables = $pdo->query("SHOW TABLES LIKE 'reminders'")->fetchAll();
    if (!$tables) {
        $sql = require FLOW_ROOT . '/schema/mysql.php';
        if (!is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('Saknar schema/mysql.php');
        }
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            // Inledande "--"-rader hör inte till satsen. Annars hoppas CREATE över
            // när schemat börjar med en kommentar. Tomrader emellan tas med så
            // nästa kommentar också räknas som inledande.
            $lines = preg_split("/\r\n|\n|\r/", $stmt);
            if (!is_array($lines)) {
                continue;
            }
            while ($lines !== []) {
                $head = ltrim((string) $lines[0]);
                if ($head !== '' && !str_starts_with($head, '--')) {
                    break;
                }
                array_shift($lines);
            }
            $stmt = trim(implode("\n", $lines));
            if ($stmt === '' || str_starts_with($stmt, '--')) {
                continue;
            }
            $pdo->exec($stmt);
        }
        require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
        ReminderRepository::ensureDefaultList($pdo, 'mysql');
    }
    flow_ensure_booking_contact_columns($pdo, 'mysql');
    flow_ensure_reminder_contact_columns($pdo, 'mysql');
    flow_ensure_assignees_columns($pdo, 'mysql');
    flow_ensure_reminder_apple_columns($pdo, 'mysql');
    flow_ensure_booking_company_column($pdo, 'mysql');
    flow_ensure_booking_job_type_width($pdo, 'mysql');
    flow_ensure_reminder_company_columns($pdo, 'mysql');
    flow_ensure_reminder_tap_columns($pdo, 'mysql');
    flow_ensure_reminder_ort_column($pdo, 'mysql');
    flow_ensure_reminder_postal_column($pdo, 'mysql');
    flow_ensure_contact_id_columns($pdo, 'mysql');
    flow_ensure_list_indexes($pdo, 'mysql');
    flow_ensure_reminder_thread_column($pdo, 'mysql');
    flow_ensure_json_doc_tables($pdo, 'mysql');
    flow_ensure_inbox_link_undo_table($pdo, 'mysql');
    flow_ensure_contacts_merge_undo_table($pdo, 'mysql');
    flow_ensure_booking_delete_undo($pdo, 'mysql');
    flow_ensure_contact_email_audit($pdo, 'mysql');
    flow_ensure_order_owner_audit($pdo, 'mysql');
    flow_ensure_tenant_config($pdo, 'mysql');
    flow_ensure_tenant_secrets($pdo, 'mysql');
    flow_ensure_job_state($pdo, 'mysql');
    flow_ensure_tenants($pdo, 'mysql');
    flow_ensure_tenant_domain_login($pdo, 'mysql');
    flow_ensure_auth_password_login($pdo, 'mysql');
    flow_ensure_auth_account_invites($pdo, 'mysql');
    flow_ensure_auth_handoff($pdo, 'mysql');
    flow_ensure_platform_admin_entries($pdo, 'mysql');
    flow_ensure_auth_terms_accepted($pdo, 'mysql');
    flow_ensure_auth_totp($pdo, 'mysql');
    flow_ensure_order_mobil_audit($pdo, 'mysql');
    flow_ensure_reminder_admin_audit($pdo, 'mysql');
    flow_ensure_notis_switches($pdo, 'mysql');
    flow_ensure_notis_sends($pdo, 'mysql');
    flow_ensure_notis_history($pdo, 'mysql');
    flow_ensure_inkorg_tables($pdo, 'mysql');
    flow_ensure_contacts_tables($pdo, 'mysql');
    flow_ensure_contact_search_prefix($pdo, 'mysql');
    flow_ensure_data_jobs($pdo, 'mysql');
    flow_ensure_fortnox_order_audit($pdo, 'mysql');
    if (function_exists('flow_outlook_ensure')) {
        flow_outlook_ensure($pdo);
    }
    // 12h: user_responsibility_t skapas och kopieras additivt i migreringssteget (som outlook_sync_state), inte först vid sidvisning.
    if (!class_exists('UserRepository', false) && is_file(dirname(__DIR__) . '/users/UserRepository.php')) {
        require_once dirname(__DIR__) . '/users/UserRepository.php';
    }
    if (class_exists('UserRepository', false)) {
        UserRepository::on($pdo)->ensureSchema('mysql');
    }
    // Anteckningar: notes_t och notes_state_t (nyckel tenant_id, id) skapas och kopieras additivt här, inte vid sidvisning.
    if (!class_exists('NotesRepository', false) && is_file(dirname(__DIR__) . '/notes/NotesRepository.php')) {
        require_once dirname(__DIR__) . '/notes/NotesRepository.php';
    }
    if (class_exists('NotesRepository', false)) {
        NotesRepository::on($pdo)->ensureSchema('mysql');
    }
    flow_ensure_inbox_reclassify_audit($pdo, 'mysql');
    flow_ensure_inbox_klassning_log($pdo, 'mysql');
    flow_ensure_inbox_misclass($pdo, 'mysql');
    flow_ensure_inbox_service_skip($pdo, 'mysql');
    flow_ensure_inbox_sent($pdo, 'mysql');
    if (function_exists('flow_send_once_install')) {
        flow_send_once_install($pdo);
    }
    flow_ensure_inbox_thread_override($pdo, 'mysql');
    flow_ensure_branch_hs_cursor($pdo, 'mysql');
    flow_ensure_graph_hook_queue($pdo, 'mysql');
    flow_ensure_quote_outbox($pdo, 'mysql');
    flow_ensure_lm_lookup_queue($pdo, 'mysql');
    flow_ensure_offert_logg($pdo, 'mysql');
    flow_ensure_salestack_order($pdo, 'mysql');
    flow_ensure_ctastack_dismiss($pdo, 'mysql');
    if (function_exists('flow_ensure_lead_mail_tables')) {
        flow_ensure_lead_mail_tables($pdo, 'mysql');
    }
    flow_ensure_reminder_list_index($pdo, 'mysql');
    if (function_exists('flow_send_guard_legacy_claims_backfill')) {
        $prevSchemaDdl = $GLOBALS['_FLOW_SCHEMA_DDL'] ?? null;
        $GLOBALS['_FLOW_SCHEMA_DDL'] = true;
        try {
            flow_send_guard_legacy_claims_backfill($pdo);
        } finally {
            if ($prevSchemaDdl === null) {
                unset($GLOBALS['_FLOW_SCHEMA_DDL']);
            } else {
                $GLOBALS['_FLOW_SCHEMA_DDL'] = $prevSchemaDdl;
            }
        }
    }
    flow_sql_ensure_autoincrement($pdo);
    flow_ensure_tenant_columns($pdo, 'mysql');
    flow_booking_week_query_migrate($pdo, 'mysql');
    flow_booking_company_canon($pdo, 'mysql');
}

function flow_ensure_booking_contact_columns(PDO $pdo, string $driver): void
{
    $wanted = [
        'email' => $driver === 'mysql' ? 'VARCHAR(191) DEFAULT NULL' : 'TEXT',
        'phone' => $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT',
        'address' => $driver === 'mysql' ? 'VARCHAR(255) DEFAULT NULL' : 'TEXT',
        'notes' => 'TEXT',
    ];
    flow_booking_repository($pdo)->ensureColumns($wanted, $driver);
}

/** Mötesrubrik: bokningens egen plats för rubriken när ingen kontakt är vald (#1120). Ingen kontaktkopia. */
function flow_ensure_booking_heading_column(PDO $pdo, string $driver): void
{
    flow_booking_repository($pdo)->ensureColumns(['heading' => $driver === 'mysql' ? 'VARCHAR(191) DEFAULT NULL' : 'TEXT'], $driver);
    $seen = flow_pdo_cache('booking_heading');
    unset($seen[$pdo]); // Läs om: kolumnen kan just ha tillkommit.
}

function flow_ensure_reminder_contact_columns(PDO $pdo, string $driver): void
{
    $wanted = [
        'customer_name' => $driver === 'mysql' ? 'VARCHAR(191) DEFAULT NULL' : 'TEXT',
        'email' => $driver === 'mysql' ? 'VARCHAR(191) DEFAULT NULL' : 'TEXT',
        'phone' => $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT',
        'address' => $driver === 'mysql' ? 'VARCHAR(255) DEFAULT NULL' : 'TEXT',
        'assignee' => $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT',
    ];
    flow_ensure_table_columns($pdo, 'reminders', $wanted, $driver);
}

function flow_ensure_assignees_columns(PDO $pdo, string $driver): void
{
    flow_booking_repository($pdo)->ensureColumns(['assignees' => 'TEXT'], $driver);
    flow_ensure_table_columns($pdo, 'reminders', ['assignees' => 'TEXT'], $driver);
}

function flow_ensure_booking_company_column(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'VARCHAR(32) DEFAULT NULL' : 'TEXT';
    flow_booking_repository($pdo)->ensureColumns(['company' => $type], $driver);
}

function flow_ensure_booking_job_type_width(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql') {
        return;
    }
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return;
    }
    $col = flow_booking_repository($pdo)->jobTypeColumn();
    if (!$col['found']) {
        return;
    }
    $type = $col['type'];
    if (preg_match('/varchar\((\d+)\)/', $type, $m) && (int) $m[1] >= 64) {
        return;
    }
    flow_booking_repository($pdo)->widenJobType();
}

function flow_ensure_reminder_company_columns(PDO $pdo, string $driver): void
{
    $company = $driver === 'mysql' ? 'VARCHAR(32) DEFAULT NULL' : 'TEXT';
    $person = $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'reminders', [
        'company' => $company,
        'person' => $person,
    ], $driver);
}

function flow_ensure_reminder_thread_column(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'VARCHAR(64) DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'reminders', ['thread_id' => $type], $driver);
    try {
        $have = flow_existing_index_names($pdo, 'reminders', $driver);
    } catch (Throwable) {
        return;
    }
    if (!in_array('reminders_thread_id', $have, true)) {
        $sql = $driver === 'mysql'
            ? 'CREATE INDEX reminders_thread_id ON reminders (thread_id)'
            : 'CREATE INDEX IF NOT EXISTS reminders_thread_id ON reminders (thread_id)';
        try {
            flow_list_index_create($pdo, $sql);
        } catch (Throwable) {
        }
    }
}

function flow_ensure_contact_id_columns(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'VARCHAR(32) DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'reminders', ['contact_id' => $type], $driver);
    flow_booking_repository($pdo)->ensureColumns(['contact_id' => $type], $driver);
}

/**
 * Index för listor. En flagga i settings (list_indexes_v1) så sidan inte kör
 * SHOW INDEX varje request. Byt nyckel om $wanted ändras.
 * Hoppar över TEXT/BLOB och VARCHAR längre än 191
 * (utf8mb4 ryms under MySQL 5.6:s 767-byte-gräns: 191*4 = 764).
 */
function flow_ensure_list_indexes(PDO $pdo, string $driver): void
{
    static $settled = null;
    $settled ??= new WeakMap();
    if (isset($settled[$pdo])) {
        return;
    }
    $key = 'list_indexes_v2';
    $flag = flow_settings_value($pdo, $driver, $key);
    if ($flag === 'ok' || ($flag !== null && str_starts_with($flag, 'fail:'))) {
        $settled[$pdo] = true;
        return;
    }
    $wanted = [
        'reminders' => [
            'reminders_contact_id' => ['contact_id'],
            'reminders_company' => ['company'],
            'reminders_person' => ['person'],
            'reminders_assignee' => ['assignee'],
            'reminders_completed' => ['completed_at'],
            'reminders_company_due' => ['company', 'due_at'],
        ],
        'bookings' => [
            'bookings_contact_id' => ['contact_id'],
            'bookings_company' => ['company'],
            'bookings_company_starts' => ['company', 'starts_at'],
            'bookings_status_starts' => ['status', 'starts_at'],
            'bookings_job_type' => ['job_type'],
            'bookings_assignee' => ['assignee'],
        ],
    ];
    $failed = [];
    foreach ($wanted as $table => $indexes) {
        $have = flow_existing_index_names($pdo, $table, $driver);
        foreach ($indexes as $name => $columns) {
            if (in_array($name, $have, true)) {
                continue;
            }
            $ok = true;
            foreach ($columns as $column) {
                if (!flow_index_column_ok($pdo, $table, $column, $driver)) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
            $cols = implode(', ', $columns);
            $sql = $driver === 'mysql'
                ? 'CREATE INDEX ' . $name . ' ON ' . $table . ' (' . $cols . ')'
                : 'CREATE INDEX IF NOT EXISTS ' . $name . ' ON ' . $table . ' (' . $cols . ')';
            try {
                flow_list_index_create($pdo, $sql);
            } catch (Throwable $e) {
                $message = $e->getMessage();
                if (stripos($message, 'Duplicate') !== false || stripos($message, 'already exists') !== false) {
                    continue;
                }
                $failed[] = $name . ': ' . $message;
            }
        }
    }
    if ($failed === []) {
        if (flow_settings_put($pdo, $driver, $key, 'ok')) {
            $settled[$pdo] = true;
        }
        return;
    }
    $note = implode('; ', $failed);
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('db', 'CREATE INDEX misslyckades: ' . $note);
    }
    if (flow_settings_put($pdo, $driver, $key, 'fail:' . $note)) {
        $settled[$pdo] = true;
    }
}
