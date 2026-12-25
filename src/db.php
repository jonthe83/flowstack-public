<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/bookings/repository.php';
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/contacts/ContactRepository.php';
require_once __DIR__ . '/db/collation_log.php'; // #1486: SQL och anropare för «Illegal mix of collations»
require_once __DIR__ . '/db/trace.php'; // uppdelning

/**
 * Tenant-tabeller (fas 4 i docs/multitenant-plan.md lägger till tabeller här, en per rad). Spärren i FlowTracePdo och
 * .github/scripts/tenant_rules_grep.py gäller dem. CI-skriptet läser listan härifrån. Varje tabell har
 * `tenant_id NOT NULL` utan default (flow_ensure_tenant_columns) och ett index i flow_tenant_index_specs().
 */
const FLOW_TENANT_TABLES = [
    'contacts',
    'contact_emails',
    'contact_email_audit',
    'contacts_merge_undo',
    'contact_conflict_undo',
    'contacts_deleted',
    'contacts_sole_undo',
    'contact_dedupe_dismissed',
    'contact_notes',
    'booking_series',
    'booking_series_exceptions',
    'deals',
    'deal_events',
    'deal_links',
    'inkorg_paminnelser',
    'attgora_tasks',
    'notes_sections',
    'notes_history',
    'ai_settings',
    'ai_app_settings',
    'ai_permissions',
    'ai_usage',
    'ai_log',
    'ai_drafts',
    'customers',
    'contact_omsattning',
    'contact_omsattning_t',
    'contact_omsattning_invoice_t',
    'contact_omsattning_customer_t',
    'contact_omsattning_state_t',
    'customers_t',
    'search_doc',
    'contact_omsattning_invoice',
    'contact_omsattning_customer',
    'contact_omsattning_state',
    'contacts_write_snapshot',
    'contacts_write_snapshot_meta',
    'kontakter_backfill_addr',
    'kontakter_backfill_journal',
    'kontakter_backfill_cursor',
    'kontakter_backfill_applied',
    'kontakter_backfill_postnr',
    'reminders',
    'reminder_lists',
    'reminder_admin_audit',
    'reminder_dedupe_log',
    'reminder_restore_log',
    'user_responsibility',
    'user_responsibility_t',
    'notes',
    'notes_state',
    'notes_t',
    'notes_state_t',
    'purchased_reclassify_undo',
    'bookings',
    'booking_outlook_events',
    'booking_resource_audit',
    'booking_company_audit',
    'booking_delete_undo',
    'booking_order_link_log',
    'booking_move_queue',
    'booking_move_sent',
    'outlook_sync_state',
    'outlook_sync_state_t',
    'log_graph_events',
    'log_graph_week',
    'purchases',
    'order_delete_audit',
    'order_delete_undo',
    'order_notes',
    'order_note_images',
    'flow_swish_payouts',
    'flow_swish_order_exceptions',
    'flow_swish_totp_replay',
    'order_mobil_audit',
    'order_owner_audit',
    'order_restore_log',
    'order_state_restore_log',
    'fortnox_order_audit',
    'fastighet_refresh_log',
    'fastighet_undo',
    'inkop_mallar',
    'address_extract_audit',
    'address_extract_quota',
    'lm_lookup_cache',
    'record_delete_audit',
    'esign_events',
    'esign_fields',
    'esign_links',
    'esign_meta',
    'esign_nonce',
    'esign_once',
    'esign_otp',
    'esign_rate',
    'esign_rate_t',
    'login_throttle_t',
    'inkorg_views_t',
    'log_who_picks_t',
    'external_queue_jobs_t',
    'inkorg_corrections_t',
    'app_error_webhook_t',
    'mail_system_sends_t',
    'quote_watchdog_t',
    'json_docs_t',
    'kontakter_backfill_addr_t',
    'kontakter_backfill_postnr_t',
    'kontakter_backfill_cursor_t',
    'kontakter_backfill_applied_t',
    'esign_reminders',
    'esign_sent_check',
    'esign_signers',
    'esign_template_fields',
    'esign_template_signers',
    'esign_templates',
    'fullmakt_docs',
    'send_queue',
    'send_guard_state',
    'send_once',
    'quote_outbox',
    'quote_outbox_event',
    'quote_outbox_manual_undo',
    'mail_queue',
    'mail_queue_state',
    'external_queue_jobs',
    'log_docs',
    'log_lines',
    'log_who_picks',
    'log_webshop_orders',
    'app_error_webhook',
    'data_jobs',
    'data_job_locks',
    'json_docs',
    'login_throttle',
    'job_state',
    'inkorg_list',
    'inkorg_threads',
    'inkorg_messages',
    'inkorg_contacts',
    'inkorg_views',
    'inkorg_count_cache',
    'inkorg_import_cache',
    'inkorg_corrections',
    'inkorg_assignee_undo',
    'inkorg_learn_queue',
    'inkorg_resend_jobs',
    'inkorg_side_correction',
    'inkorg_side_doc',
    'inkorg_side_flag',
    'inbox_sent',
    'inbox_sent_new',
    'inbox_klassning_log',
    'inbox_misclass',
    'inbox_reclassify_audit',
    'inbox_service_skip',
    'inbox_thread_override',
    'inbox_close_retry',
    'inbox_lead_party',
    'inbox_no_email_sms',
    'inbox_rebook_pending',
    'inbox_link_contacts_undo',
    'inbox_wix_reclassify',
    'flow_hs_import_conv',
    'flow_hs_import_index',
    'flow_hs_import_state',
    'hs_internal_idem',
    'branch_hs_cursor',
    'graph_hook_queue',
    'wix_spam_seen',
    'sent_hold_undo',
    'offert_logg',
    'salestack_order',
    'ctastack_dismiss',
    'offert_mall_dolj',
    'offert_mall_fil',
    'offert_mall_text',
    'omtago_leads',
    'omtago_rate',
    'lead_resend_log',
    'lead_send_block',
    'quote_watchdog',
    'newsletter_blocks',
    'newsletter_campaigns',
    'newsletter_templates',
    'newsletter_segments',
    'newsletter_recipients',
    'notis_history',
    'notis_sends',
    'notis_switches',
    'notiser_items',
    'mail_events',
    'mail_pref',
    'mail_suppression',
    'mail_system_sends',
    'solkampanj_recipients',
    'utskick_audit',
    'sms_sent',
    'sms_sent_state',
    'pp_job', // pp_*: kundkodens tabeller, skapas bara när kundmappen är registrerad
    'pp_job_line',
    'pp_resource',
    'pp_job_resource',
    'pp_fortnox_outbox',
    'pp_fortnox_outbox_event',
    'pp_fortnox_outbox_rut',
    'pp_fortnox_kontroll',
    'pp_fortnox_kontroll_logg',
    'pp_ics_token',
    'pp_resource_login',
    'pp_time_entry',
    'pp_job_checklist',
    'pp_quote',
    'pp_quote_line',
    'pp_subcontractor',
    'pp_subcontract_offer',
    'pp_job_part',
    'pp_ue_event',
    'pp_quote_link',
    'pp_tax_party',
    'pp_inquiry',
    'pp_inquiry_key',
    'pp_ue_time',
    'pp_time_attest_log',
    'pp_invoice_basis',
    'pp_tax_claim',
    'pp_import_batch',
    'pp_import_ref',
];

require_once __DIR__ . '/db/tenant_guard.php'; // uppdelning
require_once __DIR__ . '/db/tenant_kolumner.php'; // uppdelning

/**
 * Ren plan för ett PK-byte. `$current` är tabellens nuvarande primärnyckelkolumner i ordning. Svar: ALTER-satsen när nyckeln
 * är exakt den gamla globala; null när den redan har tenant_id först (inget att göra) eller är något oväntat (rörs inte).
 *
 * @param list<string> $current
 * @param list<string> $spec
 */
function flow_tenant_pk_plan(string $table, array $current, array $spec): ?string
{
    if ($current !== $spec || !flow_sql_ident_ok($table)) {
        return null;
    }
    foreach ($spec as $col) {
        if (!flow_sql_ident_ok($col)) {
            return null;
        }
    }

    return 'ALTER TABLE ' . $table . ' DROP PRIMARY KEY, ADD PRIMARY KEY (tenant_id, ' . implode(', ', $spec) . ')';
}

/**
 * MySQL: `ALTER TABLE t MODIFY tenant_id <samma COLUMN_TYPE> [NOT] NULL`, alltså samma typ och nullbarhet men ingen
 * default. Inget annat ändras. Bara när kolumnen har en default (idempotent). SQLite kan inte ta bort en default utan
 * att bygga om tabellen, och det görs inte: där har bara nya CREATE ingen default.
 */
function flow_tenant_drop_default(PDO $pdo, string $driver, string $table): void
{
    if ($driver !== 'mysql' || !flow_sql_ident_ok($table)) {
        return;
    }
    $col = flow_tenant_column_info($pdo, $driver, $table);
    if (!$col['exists'] || !$col['has_default']) {
        return;
    }
    if (preg_match('/^(?:tiny|small|medium|big)?int(?:\(\d+\))?(?: unsigned)?$/i', $col['type']) !== 1) {
        throw new RuntimeException('tenant_id på ' . $table . ' har en oväntad typ.');
    }
    $tenantSql = 'ALTER TABLE ' . $table . ' MODIFY tenant_id ' . $col['type'] . ($col['nullable'] ? ' NULL' : ' NOT NULL');
    $pdo->exec($tenantSql);
    if (flow_tenant_column_info($pdo, $driver, $table)['has_default']) {
        throw new RuntimeException('tenant_id på ' . $table . ' har kvar sin default.');
    }
}

require_once __DIR__ . '/db/tenant_fragor.php'; // uppdelning

class FlowTracePdo extends PDO
{
    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
    {
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FlowTraceStatement::class]);
    }

    public function commit(): bool
    {
        $ok = false;
        try {
            $ok = parent::commit();

            return $ok;
        } finally {
            if (function_exists('flow_inkorg_rev_after_close')) {
                flow_inkorg_rev_after_close($this, $ok);
            }
        }
    }

    public function rollBack(): bool
    {
        try {
            return parent::rollBack();
        } finally {
            if (function_exists('flow_inkorg_rev_after_close')) {
                flow_inkorg_rev_after_close($this, false);
            }
        }
    }

    public function exec(string $statement): int|false
    {
        $statement = flow_tenant_sql_prepare($this, $statement);
        if (flow_schema_ddl_hold($statement, $this)) {
            return 0;
        }
        try {
            return $this->execTraced($statement);
        } catch (PDOException $e) {
            if (flow_schema_ddl_missing($e, $statement)) {
                return 0;
            }
            flow_tenant_missing_db_error($e, $statement);
            flow_collation_note($e, $statement);
            throw $e;
        }
    }

    private function execTraced(string $statement): int|false
    {
        if (!empty($GLOBALS['_FLOW_PDO_GONE_BREAK'])) {
            return parent::exec($statement);
        }

        return flow_pdo_gone_retry($this, 'exec', function () use ($statement): int|false {
            flow_pdo_fail_once_throw();

            return flow_pdo_call(function () use ($statement): int|false {
                $t = microtime(true);
                try {
                    return parent::exec($statement);
                } finally {
                    flow_sql_hit(microtime(true) - $t, $statement);
                }
            });
        }, function (PDO $fresh) use ($statement): int|false {
            return $fresh->exec($statement);
        }, $statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $query = flow_tenant_sql_prepare($this, $query);
        if (flow_schema_ddl_hold($query, $this)) {
            return $this->schemaDdlNoop();
        }
        try {
            return $this->queryTraced($query, $fetchMode, $fetchModeArgs);
        } catch (PDOException $e) {
            if (flow_schema_ddl_missing($e, $query)) {
                return $this->schemaDdlNoop();
            }
            flow_tenant_missing_db_error($e, $query);
            flow_collation_note($e, $query);
            throw $e;
        }
    }

    /** @param list<mixed> $fetchModeArgs */
    private function queryTraced(string $query, ?int $fetchMode, array $fetchModeArgs): PDOStatement|false
    {
        return flow_pdo_gone_retry($this, 'query', function () use ($query, $fetchMode, $fetchModeArgs): PDOStatement|false {
            flow_pdo_fail_once_throw();

            return flow_pdo_call(function () use ($query, $fetchMode, $fetchModeArgs): PDOStatement|false {
                $t = microtime(true);
                try {
                    if ($fetchMode === null) {
                        $stmt = parent::query($query);
                    } else {
                        $stmt = parent::query($query, $fetchMode, ...$fetchModeArgs);
                    }

                    return flow_pdo_bind_stmt($this, $stmt);
                } finally {
                    flow_sql_hit(microtime(true) - $t, $query);
                }
            });
        }, function (PDO $fresh) use ($query, $fetchMode, $fetchModeArgs): PDOStatement|false {
            if ($fetchMode === null) {
                return $fresh->query($query);
            }

            return $fresh->query($query, $fetchMode, ...$fetchModeArgs);
        }, $query);
    }

    private function schemaDdlNoop(): PDOStatement|false
    {
        return parent::query('SELECT 0 WHERE 0');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = flow_tenant_sql_prepare($this, $query);
        if (flow_schema_ddl_hold($query, $this)) {
            return parent::prepare('SELECT 0 WHERE 0');
        }
        try {
            return $this->prepareTraced($query, $options);
        } catch (PDOException $e) {
            if (flow_schema_ddl_missing($e, $query)) {
                return parent::prepare('SELECT 0 WHERE 0');
            }
            flow_collation_note($e, $query);
            throw $e;
        }
    }

    /** @param array<int|string, mixed> $options */
    private function prepareTraced(string $query, array $options): PDOStatement|false
    {
        return flow_pdo_gone_retry($this, 'prepare', function () use ($query, $options): PDOStatement|false {
            flow_pdo_fail_once_throw();

            return flow_pdo_call(function () use ($query, $options): PDOStatement|false {
                return flow_pdo_bind_stmt($this, parent::prepare($query, $options));
            });
        }, function (PDO $fresh) use ($query, $options): PDOStatement|false {
            return $fresh->prepare($query, $options);
        }, $query);
    }
}

class FlowDbBusyException extends RuntimeException
{
}

/**
 * COMMIT skickades eller kan ha nått servern. Enheten får inte köras om.
 * Meddelandet är bara felkod och commit, ingen SQL och ingen kundtext.
 */
class FlowPdoCommitUnknownException extends RuntimeException
{
}

require_once __DIR__ . '/db/pdo_anslutningar.php'; // uppdelning
require_once __DIR__ . '/db/pdo_ateranslutning.php'; // uppdelning
require_once __DIR__ . '/db/pdo_oppna.php'; // uppdelning
require_once __DIR__ . '/db/slots.php'; // uppdelning

/**
 * sha256 av schema/sqlite.php + "\n" + schema/mysql.php.
 * När filerna ändras ska den här pin:en räknas om. Schema-id innehåller pin:en,
 * så nästa anslutning kör migrationen en gång.
 * inbox_link_contacts_undo, contacts_merge_undo, booking_delete_undo, quote_outbox.manual_send,
 * quote_outbox.guard_job och quote_outbox_manual_undo ingår i de filerna.
 *
 * Pin = hash(sha256, schema/sqlite.php . "\n" . schema/mysql.php).
 */
function flow_pdo_schema_migration_pin(): string
{
    return 'f47447252509ca71a2a8ba56a513271915def73d5b707775d0a2542d0ce18430';
}

/** Bumpas när schemat ändras så nästa anslutning kör migrationen en gång. */
function flow_pdo_schema_id(string $driver): string
{
    return '20261023a-' . substr(flow_pdo_schema_migration_pin(), 0, 12) . '-' . ($driver === 'mysql' ? 'mysql' : 'sqlite');
}

require_once __DIR__ . '/db/anslut.php'; // uppdelning
require_once __DIR__ . '/db/sql_id.php'; // uppdelning

/**
 * Sant när en INSERT utan id får ett nytt id.
 * MySQL: kolumnen id har AUTO_INCREMENT.
 * SQLite: bara INTEGER PRIMARY KEY (INT PRIMARY KEY gör det inte).
 */
function flow_sql_id_generates(PDO $pdo, string $table): bool
{
    if (!flow_sql_ident_ok($table)) {
        return false;
    }
    $map = flow_sql_id_generates_map();
    if (isset($map[$pdo]) && is_array($map[$pdo]) && array_key_exists($table, $map[$pdo])) {
        return (bool) $map[$pdo][$table];
    }
    $generates = false;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . "` LIKE 'id'");
            $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            $extra = is_array($col) ? strtolower((string) ($col['Extra'] ?? '')) : '';
            $generates = str_contains($extra, 'auto_increment');
        } else {
            $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
                if (!is_array($col) || (string) ($col['name'] ?? '') !== 'id') {
                    continue;
                }
                $type = strtoupper(trim((string) ($col['type'] ?? '')));
                $generates = (int) ($col['pk'] ?? 0) > 0 && str_starts_with($type, 'INTEGER');
                break;
            }
        }
    } catch (Throwable) {
        $generates = false;
    }
    flow_sql_id_generates_cache_set($pdo, $table, $generates);

    return $generates;
}

/**
 * ALTER-satser som lägger AUTO_INCREMENT utan att röra befintliga id.
 * $next ska vara MAX(id)+1 (minst 1).
 *
 * @return array{modify:string,seed:string}
 */
function flow_sql_autoincrement_sql(string $table, string $type, string $nullSql, int $next): array
{
    if (!flow_sql_ident_ok($table) || !preg_match('/^[a-z0-9() ]+$/i', $type)) {
        throw new InvalidArgumentException('Ogiltig kolumntyp för AUTO_INCREMENT.');
    }
    if ($nullSql !== 'NULL' && $nullSql !== 'NOT NULL') {
        throw new InvalidArgumentException('Ogiltig null-regel för AUTO_INCREMENT.');
    }
    if ($next < 1) {
        $next = 1;
    }

    return [
        'modify' => 'ALTER TABLE `' . $table . '` MODIFY `id` ' . $type . ' ' . $nullSql . ' AUTO_INCREMENT',
        'seed' => 'ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . $next,
    ];
}

function flow_sql_ensure_autoincrement_table(PDO $pdo, string $table): bool
{
    if (flow_sql_autoincrement_gave_up($table)) {
        return false;
    }
    if (flow_sql_id_generates($pdo, $table)) {
        try {
            $max = flow_sql_max_id($pdo, $table);
            $next = $max < 0 ? 1 : $max + 1;
            if ($next < 1) {
                $next = 1;
            }
            $current = flow_sql_mysql_autoincrement($pdo, $table);
            // Sänk inte räknaren. MAX(id)+1 återanvänder ett raderat högsta id.
            if ($current !== null && $current < $next) {
                $pdo->exec('ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . $next);
            }
        } catch (Throwable $e) {
            error_log('autoincrement seed ' . $table . ' ' . $e::class);
        }

        return true;
    }
    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . "` LIKE 'id'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($col)) {
            return false;
        }
        $type = strtolower(trim((string) ($col['Type'] ?? '')));
        $nullSql = strtoupper((string) ($col['Null'] ?? 'NO')) === 'YES' ? 'NULL' : 'NOT NULL';
        $max = flow_sql_max_id($pdo, $table);
        $next = $max < 0 ? 1 : $max + 1;
        $sql = flow_sql_autoincrement_sql($table, $type, $nullSql, $next);
        $pdo->exec($sql['modify']);
        flow_sql_id_generates_cache_set($pdo, $table, true);
        try {
            $pdo->exec($sql['seed']);
        } catch (Throwable $e) {
            error_log('autoincrement seed ' . $table . ' ' . $e::class);
        }

        return true;
    } catch (Throwable $e) {
        error_log('autoincrement ' . $table . ' ' . $e::class);
        flow_sql_id_generates_cache_set($pdo, $table, false);
        flow_sql_autoincrement_gave_up($table, true);

        return false;
    }
}

/** Sant när kolumnen finns. Ett ja cachas per anslutning. Ett nej läses om. */
function flow_sql_has_column(PDO $pdo, string $table, string $column): bool
{
    if (!flow_sql_ident_ok($table) || !flow_sql_ident_ok($column)) {
        return false;
    }
    $yes = flow_pdo_cache('sql_has_column');
    $key = $table . "\0" . $column;
    if (isset($yes[$pdo][$key])) {
        return true;
    }
    $found = false;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
            foreach ($stmt->fetchAll() as $col) {
                if (is_array($col) && (string) ($col['Field'] ?? '') === $column) {
                    $found = true;
                    break;
                }
            }
        } else {
            foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $col) {
                if (is_array($col) && (string) ($col['name'] ?? '') === $column) {
                    $found = true;
                    break;
                }
            }
        }
    } catch (Throwable) {
        return false;
    }
    if ($found) {
        $bag = $yes[$pdo] ?? [];
        $bag[$key] = true;
        $yes[$pdo] = $bag;
    }

    return $found;
}

/**
 * Publik markör: tabell => tid. solkampanj_recipients ingår inte. En gammal post
 * för den tabellen får ligga kvar i settings och stör inte kontrollen.
 *
 * @return array<string, string>
 */
function flow_copy_columns_marker(PDO $pdo): array
{
    $dropped = flow_pdo_cache('copy_dropped');
    if (isset($dropped[$pdo]) && is_array($dropped[$pdo])) {
        return $dropped[$pdo];
    }
    $out = [];
    try {
        $col = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : 'key';
        $stmt = $pdo->prepare('SELECT value FROM settings WHERE ' . $col . ' = ?');
        $stmt->execute([flow_copy_columns_marker_key()]);
        $raw = $stmt->fetchColumn();
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            foreach ($decoded as $table => $at) {
                if (!is_string($table) || $table === 'solkampanj_recipients' || flow_copy_columns($table) === []) {
                    continue;
                }
                $out[$table] = (string) $at;
            }
        }
    } catch (Throwable) {
        $out = [];
    }
    $dropped[$pdo] = $out;

    return $out;
}

/** Finns kopiekolumnen kvar? Andra kolumner svarar alltid ja. Cachas per anslutning, både ja och nej. */
function flow_copy_column_present(PDO $pdo, string $table, string $column): bool
{
    if (!in_array($column, flow_copy_columns($table), true)) {
        return true;
    }
    $key = $table . "\0" . $column;
    $store = flow_pdo_cache('copy_cols');
    $cache = is_array($store[$pdo] ?? null) ? $store[$pdo] : [];
    if (array_key_exists($key, $cache)) {
        return (bool) $cache[$key];
    }
    $found = false;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $rows = $driver === 'mysql'
            ? $pdo->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC)
            : $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
        foreach (is_array($rows) ? $rows : [] as $col) {
            $name = is_array($col) ? (string) ($col['Field'] ?? $col['name'] ?? '') : '';
            $cache[$table . "\0" . $name] = true;
            if ($name === $column) {
                $found = true;
            }
        }
    } catch (Throwable) {
        return false;
    }
    foreach (flow_copy_columns($table) as $one) {
        $k = $table . "\0" . $one;
        if (!array_key_exists($k, $cache)) {
            $cache[$k] = false;
        }
    }
    $store[$pdo] = $cache;

    return $found;
}

require_once __DIR__ . '/db/migrering.php'; // uppdelning
require_once __DIR__ . '/db/schema_ddl.php'; // uppdelning
require_once __DIR__ . '/db/installningar_bokningar.php'; // uppdelning

/**
 * @return array{ok:bool,busy:bool,value:?string}
 */
function flow_settings_read(PDO $pdo, string $driver, string $key): array
{
    if (!empty($GLOBALS['_FLOW_SETTINGS_BUSY'])) {
        return ['ok' => false, 'busy' => true, 'value' => null];
    }
    $ck = flow_settings_cache_key($driver, $key);
    $bag = flow_settings_request_cache()[$pdo] ?? [];
    if (array_key_exists($ck, $bag)) {
        return $bag[$ck];
    }
    try {
        $col = $driver === 'mysql' ? '`key`' : '"key"';
        $stmt = $pdo->prepare('SELECT value FROM settings WHERE ' . $col . ' = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if ($value === false || $value === null) {
            $read = ['ok' => true, 'busy' => false, 'value' => null];
        } else {
            $read = ['ok' => true, 'busy' => false, 'value' => (string) $value];
        }
        flow_settings_cache_store($pdo, $driver, $key, $read['value']);

        return $read;
    } catch (Throwable $e) {
        return [
            'ok' => false,
            'busy' => flow_settings_error_is_busy($e),
            'value' => null,
        ];
    }
}

require_once __DIR__ . '/db/las_index.php'; // uppdelning
require_once __DIR__ . '/db/lm_lookup_cache.php'; // cache för Lantmäteriet-adressuppslag, tenant_id först i nyckeln

/** Icke-blockerande. MySQL: GET_LOCK(namn, 0). SQLite: flock så tester kan köra två processer. */
function flow_db_get_lock(PDO $pdo, string $name): bool
{
    $name = flow_db_lock_name($name);
    $locks = flow_pdo_cache('db_locks');
    $bag = $locks[$pdo] ?? [];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        try {
            $stmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($name) . ', 0)');
            $got = $stmt ? (int) $stmt->fetchColumn() : 0;
        } catch (Throwable) {
            return false;
        }
        if ($got !== 1) {
            return false;
        }
        $bag[$name] = true;
        $locks[$pdo] = $bag;

        return true;
    }
    $fh = @fopen(flow_db_lock_file($pdo, $name), 'c');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);

        return false;
    }
    $bag[$name] = $fh;
    $locks[$pdo] = $bag;

    return true;
}

function flow_db_release_lock(PDO $pdo, string $name): void
{
    $name = flow_db_lock_name($name);
    $locks = flow_pdo_cache('db_locks');
    $bag = $locks[$pdo] ?? [];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        if (!empty($bag[$name])) {
            try {
                $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($name) . ')');
            } catch (Throwable) {
            }
        }
        unset($bag[$name]);
        $locks[$pdo] = $bag;

        return;
    }
    $fh = $bag[$name] ?? null;
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    unset($bag[$name]);
    $locks[$pdo] = $bag;
}

function flow_existing_index_names(PDO $pdo, string $table, string $driver): array
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return [];
    }
    $names = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->query('SHOW INDEX FROM ' . $table);
        foreach ($stmt ? $stmt->fetchAll() : [] as $row) {
            $names[] = (string) ($row['Key_name'] ?? '');
        }
    } else {
        $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = " . $pdo->quote($table));
        foreach ($stmt ? $stmt->fetchAll() : [] as $row) {
            $names[] = (string) ($row['name'] ?? '');
        }
    }
    return $names;
}

function flow_index_column_ok(PDO $pdo, string $table, string $column, string $driver): bool
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return true;
    }
    if ($driver !== 'mysql') {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        foreach ($stmt ? $stmt->fetchAll() : [] as $col) {
            if ((string) ($col['name'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }
    $stmt = $pdo->query('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $pdo->quote($column));
    $col = $stmt ? $stmt->fetch() : false;
    if (!$col) {
        return false;
    }
    $type = strtolower((string) ($col['Type'] ?? ''));
    if (preg_match('/varchar\((\d+)\)/', $type, $m) === 1) {
        return (int) $m[1] <= 191;
    }
    if (preg_match('/char\((\d+)\)/', $type, $m) === 1) {
        return (int) $m[1] <= 191;
    }
    return preg_match('/^(datetime|timestamp|date|int|bigint|tinyint|smallint|mediumint)/', $type) === 1;
}

require_once __DIR__ . '/db/tabeller_a.php'; // uppdelning

function flow_ensure_table_columns(PDO $pdo, string $table, array $wanted, string $driver, bool $force = false): void
{
    foreach (flow_copy_columns($table) as $copyCol) {
        if (array_key_exists($copyCol, $wanted) && flow_copy_columns_dropped($pdo, $table)) {
            unset($wanted[$copyCol]);
        }
    }
    if ($wanted === []) {
        return;
    }
    if (!$force && function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return;
    }
    if (flow_pdo_tx_busy($pdo)) {
        return;
    }
    $existing = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->query('SHOW COLUMNS FROM ' . $table);
        foreach ($stmt->fetchAll() as $col) {
            $existing[] = (string) $col['Field'];
        }
    } else {
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $col) {
            $existing[] = (string) $col['name'];
        }
    }
    foreach ($wanted as $name => $type) {
        if (!in_array($name, $existing, true)) {
            $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $name . ' ' . $type);
        }
    }
}

require_once __DIR__ . '/db/tabeller_b.php'; // uppdelning

/** Lägger till spärrens kolumner på en inbox_sent som skapades tidigare. */
function flow_inbox_sent_add_columns(PDO $pdo, string $driver): void
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return;
    }
    $wanted = $driver === 'mysql'
        ? [
            'outcome' => 'VARCHAR(32) NOT NULL DEFAULT \'\'',
            'channel' => 'VARCHAR(16) NOT NULL DEFAULT \'\'',
            'body_hash' => 'CHAR(64) NOT NULL DEFAULT \'\'',
            'rcpt_hash' => 'CHAR(64) NOT NULL DEFAULT \'\'',
            'from_addr' => 'VARCHAR(191) NOT NULL DEFAULT \'\'',
            'snapshot_json' => 'LONGTEXT NULL',
        ]
        : [
            'outcome' => 'TEXT NOT NULL DEFAULT \'\'',
            'channel' => 'TEXT NOT NULL DEFAULT \'\'',
            'body_hash' => 'TEXT NOT NULL DEFAULT \'\'',
            'rcpt_hash' => 'TEXT NOT NULL DEFAULT \'\'',
            'from_addr' => 'TEXT NOT NULL DEFAULT \'\'',
            'snapshot_json' => 'TEXT NOT NULL DEFAULT \'\'',
        ];
    $have = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->query('SHOW COLUMNS FROM inbox_sent');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
            if (is_array($col)) {
                $have[strtolower((string) ($col['Field'] ?? ''))] = true;
            }
        }
    } else {
        $stmt = $pdo->query('PRAGMA table_info(inbox_sent)');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
            if (is_array($col)) {
                $have[strtolower((string) ($col['name'] ?? ''))] = true;
            }
        }
    }
    foreach ($wanted as $name => $ddl) {
        if (empty($have[$name])) {
            $pdo->exec('ALTER TABLE inbox_sent ADD COLUMN ' . $name . ' ' . $ddl);
        }
    }
}

require_once __DIR__ . '/db/inkorg_kolumner.php'; // uppdelning
require_once __DIR__ . '/db/inkorg_plan_kolumner.php'; // uppdelning (vyplanens kolumner)
require_once __DIR__ . '/db/inkorg_label_kolumn.php'; // uppdelning (labels_type på inkorg_messages)
require_once __DIR__ . '/db/hs_import_antalsindex.php'; // täckande index för historikräkningen (flow_hs_import_index)

/** MySQL/MariaDB: try INPLACE without copying the table. Fall back if the clause is unknown. */
function flow_mysql_exec_inplace(PDO $pdo, string $sql): void
{
    $suffixes = [', ALGORITHM=INPLACE, LOCK=NONE', ', ALGORITHM=NOCOPY, LOCK=NONE', ''];
    $last = null;
    foreach ($suffixes as $sfx) {
        try {
            $pdo->exec($sql . $sfx);

            return;
        } catch (Throwable $e) {
            $last = $e;
            $message = $e->getMessage();
            if (stripos($message, 'Duplicate') !== false || stripos($message, 'already exists') !== false) {
                return;
            }
            if ($sfx === '' || (stripos($message, 'ALGORITHM') === false && stripos($message, 'LOCK') === false && stripos($message, 'NOCOPY') === false)) {
                // Next suffix only when the engine rejected the online clause.
                if ($sfx !== '' && (stripos($message, 'ALGORITHM') !== false || stripos($message, 'LOCK') !== false || stripos($message, 'NOCOPY') !== false || stripos($message, 'syntax') !== false || stripos($message, '1064') !== false)) {
                    continue;
                }
                throw $e;
            }
        }
    }
    if ($last instanceof Throwable) {
        throw $last;
    }
}

require_once __DIR__ . '/db/inkorg_sok.php'; // uppdelning

/** Tar bort search_text. Flaggan släpps så kolumnen kan skapas igen. */
function flow_inkorg_search_text_drop(PDO $pdo, ?string $driver = null): void
{
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    $settled = flow_inkorg_search_text_settled();
    unset($settled[$pdo]);
    if (!flow_inkorg_list_search_text_present($pdo, $driver)) {
        flow_inkorg_list_search_text_forget($pdo);

        return;
    }
    try {
        $drop = 'ALTER TABLE inkorg_list DROP COLUMN ' . FLOW_INKORG_SEARCH_TEXT_COL;
        if ($driver === 'mysql' && function_exists('flow_mysql_exec_inplace')) {
            flow_mysql_exec_inplace($pdo, $drop);
        } else {
            $pdo->exec($drop);
        }
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (stripos($message, 'no such column') === false && stripos($message, 'check that column/key exists') === false && stripos($message, "Can't DROP") === false && stripos($message, 'doesn\'t exist') === false) {
            throw $e;
        }
    }
    if (function_exists('flow_settings_put')) {
        flow_settings_put($pdo, $driver, FLOW_INKORG_SEARCH_TEXT_FLAG, 'off');
    }
    flow_inkorg_list_search_text_forget($pdo);
}

/** GENERATED ALWAYS AS-uttrycket för search_text. Tomt när kolumnen saknas. */
function flow_inkorg_search_text_generation_expr(PDO $pdo, string $driver): string
{
    try {
        if ($driver === 'mysql') {
            $listTable = 'inkorg_' . 'list';
            $stmt = $pdo->query(
                'SELECT GENERATION_EXPRESSION FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote($listTable)
                . " AND COLUMN_NAME = 'search_text'"
            );
            $expr = $stmt ? $stmt->fetchColumn() : false;

            return is_string($expr) ? $expr : '';
        }
        $listTable = 'inkorg_' . 'list';
        $stmt = $pdo->query('SELECT sql FROM sqlite_master WHERE type = ' . "'table' AND name = " . $pdo->quote($listTable));
        $sql = $stmt ? (string) $stmt->fetchColumn() : '';
        if ($sql === '' || preg_match('/\bsearch_text\b[^,]*GENERATED ALWAYS AS\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return '';
        }
        $start = (int) $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        $len = strlen($sql);
        for ($i = $start; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($sql, $start, $i - $start);
                }
            }
        }
    } catch (Throwable) {
        return '';
    }

    return '';
}

require_once __DIR__ . '/db/inkorg_tabeller.php'; // uppdelning
require_once __DIR__ . '/db/kontakter_tabeller.php'; // uppdelning
require_once __DIR__ . '/db/bokning_serier_tabeller.php'; // återkommande bokningar (kö punkt 8)
require_once __DIR__ . '/db/affarer_tabeller.php'; // affärer som egen post (Sälj & drift)
require_once __DIR__ . '/db/inkorg_paminnelse_tabell.php'; // Inkorg: påminn om inget svar
require_once __DIR__ . '/db/ai_tabeller.php'; // AI-medarbetaren (bakom flaggan flow_ai_enabled)
require_once __DIR__ . '/db/api_tabeller.php'; // REST-API /api/v1: flow_api_keys och flow_api_audit

/**
 * Ångerlogg för contacts.merge_duplicates och contacts.normalize_addresses.
 * En rad per ändring. kind är link, contact_update, contact_delete eller address_normalize.
 * status är pending tills ändringen är gjord, sedan done. Idempotent.
 */
function flow_ensure_contacts_merge_undo_table(PDO $pdo, string $driver): void
{
    if ($driver !== 'mysql' && $driver !== 'sqlite') {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts_merge_undo (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                undo_id VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                kind VARCHAR(32) NOT NULL,
                tbl VARCHAR(64) NOT NULL,
                row_key VARCHAR(191) NOT NULL DEFAULT \'\',
                col VARCHAR(64) NOT NULL DEFAULT \'\',
                old_value LONGTEXT NULL,
                new_value LONGTEXT NULL,
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                undone_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                KEY contacts_merge_undo_undo_id (undo_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $meta = $pdo->query("SHOW COLUMNS FROM contacts_merge_undo LIKE 'new_value'")->fetch(PDO::FETCH_ASSOC);
        $type = is_array($meta) ? strtolower((string) ($meta['Type'] ?? '')) : '';
        if ($type !== '' && !str_contains($type, 'longtext')) {
            $pdo->exec('ALTER TABLE contacts_merge_undo MODIFY new_value LONGTEXT NULL');
        }

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS contacts_merge_undo (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            undo_id TEXT NOT NULL,
            created_at TEXT NOT NULL,
            kind TEXT NOT NULL,
            tbl TEXT NOT NULL,
            row_key TEXT NOT NULL DEFAULT \'\',
            col TEXT NOT NULL DEFAULT \'\',
            old_value TEXT,
            new_value TEXT,
            status TEXT NOT NULL DEFAULT \'pending\',
            undone_at TEXT
        )'
    );
    flow_list_index_create($pdo, 'CREATE INDEX IF NOT EXISTS contacts_merge_undo_undo_id ON contacts_merge_undo (undo_id)');
}

require_once __DIR__ . '/db/json_doc_kop.php'; // uppdelning
require_once __DIR__ . '/db/utskick_tabeller.php'; // uppdelning

function flow_utskick_add_campaign_columns(PDO $pdo, string $driver): void
{
    $wanted = $driver === 'mysql'
        ? [
            'preheader' => "VARCHAR(180) NOT NULL DEFAULT ''",
            'audience' => 'TEXT NULL',
            'template' => "VARCHAR(40) NOT NULL DEFAULT ''",
            'confirmed' => 'TINYINT NOT NULL DEFAULT 0',
            'confirmed_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
            'confirmed_at' => 'DATETIME NULL',
            'cap' => 'INT NOT NULL DEFAULT 0',
            'links_json' => 'TEXT NULL',
            'enq_offset' => 'INT NOT NULL DEFAULT 0',
            'enq_done' => 'TINYINT NOT NULL DEFAULT 0',
            'mail_category' => 'TINYINT NOT NULL DEFAULT 2',
            'from_email' => "VARCHAR(191) NOT NULL DEFAULT ''",
            'editor' => "VARCHAR(10) NOT NULL DEFAULT 'block'",
            'design_json' => 'MEDIUMTEXT NULL',
            'design_html' => 'MEDIUMTEXT NULL',
        ]
        : [
            'preheader' => "TEXT NOT NULL DEFAULT ''",
            'audience' => 'TEXT',
            'template' => "TEXT NOT NULL DEFAULT ''",
            'confirmed' => 'INTEGER NOT NULL DEFAULT 0',
            'confirmed_by' => "TEXT NOT NULL DEFAULT ''",
            'confirmed_at' => 'TEXT',
            'cap' => 'INTEGER NOT NULL DEFAULT 0',
            'links_json' => 'TEXT',
            'enq_offset' => 'INTEGER NOT NULL DEFAULT 0',
            'enq_done' => 'INTEGER NOT NULL DEFAULT 0',
            'mail_category' => 'INTEGER NOT NULL DEFAULT 2',
            'from_email' => "TEXT NOT NULL DEFAULT ''",
            'editor' => "TEXT NOT NULL DEFAULT 'block'",
            'design_json' => 'TEXT',
            'design_html' => 'TEXT',
        ];
    $existing = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->query('SHOW COLUMNS FROM newsletter_campaigns');
        foreach ($stmt ? $stmt->fetchAll() : [] as $col) {
            if (is_array($col)) {
                $existing[] = (string) ($col['Field'] ?? '');
            }
        }
    } else {
        $stmt = $pdo->query('PRAGMA table_info(newsletter_campaigns)');
        foreach ($stmt ? $stmt->fetchAll() : [] as $col) {
            if (is_array($col)) {
                $existing[] = (string) ($col['name'] ?? '');
            }
        }
    }
    foreach ($wanted as $name => $type) {
        if (!in_array($name, $existing, true)) {
            $pdo->exec('ALTER TABLE newsletter_campaigns ADD COLUMN ' . $name . ' ' . $type);
        }
    }
    flow_newsletter_campaign_existing_columns($pdo, true);
}
