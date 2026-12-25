<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * contacts.sole_audit. Bara SELECT.
 * Per bolag (hq, branch) och per lager: antal rader, tom contact_id,
 * contact_id som saknar kontakt, och rader där kopian skiljer sig från kontakten.
 * Trådens bolag är $.company eller $.brand. Saknas båda används listradens
 * company-kolumn och dess JSON, samma ställe som inkorgens lista sparar
 * bolaget som sidan visar. contact_id på tråden är row_json, det fält
 * threadsMap läser.
 * Skillnad räknas bara när båda sidor har ett värde (samma regel som paint för
 * telefon, e-post och namn). Adress: kopian är ifylld och gata eller postnummer
 * i kopian inte träffar kontakten. Inga värden lämnar svaret, bara antal.
 * En tråd med kopplad kontakt jämför inte trådens namn- och mejlkopia.
 * Telefon och adress jämförs. differ.thread_ids är id för de trådar som skiljer sig.
 * Tom contact_id på påminnelser, köp och ordrar är fel. Bokningar får sakna contact_id (kalenderkort utan kontakt).
 * Ordrar är köpraderna. Inkorg (lista, tråd, ärende) utan contact_id är info,
 * utom när en påminnelse pekar på raden: då är det fel.
 * Solkampanj är en egen lista utanför kontakter. Den räknas inte i täckning
 * eller kvarvarande kopior.
 */

/** @return list<string> */
function flow_contacts_sole_audit_companies(): array
{
    return flow_company_ids();
}

/**
 * @return array{total:int,empty_contact_id:int,missing_contact:int,differ:array{phone:int,email:int,name:int,address:int},failed:int}
 */
function flow_contacts_sole_audit_empty_store(): array
{
    return [
        'total' => 0,
        'empty_contact_id' => 0,
        'missing_contact' => 0,
        'differ' => ['phone' => 0, 'email' => 0, 'name' => 0, 'address' => 0],
        'failed' => 0,
    ];
}

function flow_contacts_sole_audit_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function flow_contacts_sole_audit_table(PDO $pdo, string $table): bool
{
    if (preg_match('/^[a-z_]+$/', $table) !== 1) {
        return false;
    }
    if (flow_contacts_sole_audit_mysql($pdo)) {
        $stmt = flow_contacts_maint_repo($pdo)->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);

        return (bool) $stmt->fetchColumn();
    }
    $stmt = flow_contacts_maint_repo($pdo)->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
    $stmt->execute([$table]);

    return (bool) $stmt->fetchColumn();
}

/** @return array<string, true> */
function flow_contacts_sole_audit_columns(PDO $pdo, string $table): array
{
    if (!flow_contacts_sole_audit_table($pdo, $table)) {
        return [];
    }
    $have = [];
    if (flow_contacts_sole_audit_mysql($pdo)) {
        $stmt = flow_contacts_maint_repo($pdo)->query('SHOW COLUMNS FROM ' . $table);
        $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['Field'])) {
                $have[(string) $row['Field']] = true;
            }
        }

        return $have;
    }
    $stmt = flow_contacts_maint_repo($pdo)->query('PRAGMA table_info(' . $table . ')');
    $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($rows as $row) {
        if (is_array($row) && isset($row['name'])) {
            $have[(string) $row['name']] = true;
        }
    }

    return $have;
}


/**
 * @return array<string, array{table:string,company_col:string,company_paths:list<string>,contact_col:string,contact_paths:list<string>,json_col:?string,phone_col:string,phone_paths:list<string>,email_col:string,email_paths:list<string>,name_col:string,name_paths:list<string>,address_col:string,address_paths:list<string>}>
 */
function flow_contacts_sole_audit_specs(): array
{
    $column = static function (string $table, string $phone, string $email, string $name, string $address): array {
        return [
            'table' => $table,
            'company_col' => 'company',
            'company_paths' => [],
            'contact_col' => 'contact_id',
            'contact_paths' => [],
            'json_col' => null,
            'phone_col' => $phone,
            'phone_paths' => [],
            'email_col' => $email,
            'email_paths' => [],
            'name_col' => $name,
            'name_paths' => [],
            'address_col' => $address,
            'address_paths' => [],
        ];
    };

    return [
        'bookings' => $column('bookings', 'phone', 'email', 'customer_name', 'address'),
        'reminders' => $column('reminders', 'phone', 'email', 'customer_name', 'address'),
        'purchases' => [
            'table' => 'purchases',
            'company_col' => 'company',
            'company_paths' => ['$.company'],
            'contact_col' => 'contact_id',
            'contact_paths' => ['$.contact_id'],
            'json_col' => 'payload',
            'phone_col' => '',
            'phone_paths' => ['$.phone', '$.mobil', '$.customer_phone', '$.applicant.phone'],
            'email_col' => '',
            'email_paths' => ['$.email', '$.customer_email', '$.applicant.email'],
            'name_col' => '',
            'name_paths' => ['$.customer_name', '$.name', '$.huvudsokande', '$.applicant.name'],
            'address_col' => '',
            'address_paths' => ['$.address', '$.adress', '$.huvudsokande_address'],
        ],
        'inkorg_threads' => [
            'table' => 'inkorg_threads',
            'company_col' => '',
            'company_paths' => ['$.company', '$.brand'],
            'contact_col' => '',
            'contact_paths' => ['$.contact_id'],
            'json_col' => 'row_json',
            'phone_col' => '',
            'phone_paths' => ['$.lead_customer.phone', '$.phone', '$.customer_phone'],
            'email_col' => '',
            'email_paths' => ['$.customer_email', '$.lead_customer.email', '$.email'],
            'name_col' => '',
            'name_paths' => ['$.customer_name', '$.lead_customer.name', '$.name'],
            'address_col' => '',
            'address_paths' => ['$.lead_customer.address', '$.address', '$.customer_address'],
        ],
        'inkorg_list' => [
            'table' => 'inkorg_list',
            'company_col' => 'company',
            'company_paths' => ['$.company', '$.brand'],
            'contact_col' => 'contact_id',
            'contact_paths' => ['$.contact_id'],
            'json_col' => 'row_json',
            'phone_col' => '',
            'phone_paths' => ['$.lead_customer.phone', '$.phone', '$.customer_phone'],
            'email_col' => 'customer_email',
            'email_paths' => ['$.customer_email', '$.lead_customer.email', '$.email'],
            'name_col' => '',
            'name_paths' => ['$.customer_name', '$.lead_customer.name', '$.name'],
            'address_col' => '',
            'address_paths' => ['$.lead_customer.address', '$.address', '$.customer_address'],
        ],
    ];
}

/**
 * @param array<string, mixed> $spec
 * @param array<string, true> $cols
 * @param array<string, true> $contactCols
 * @param array<string, true> $listCols
 */

/**
 * @param array<string, mixed> $spec
 * @return array<string, array{total:int,empty_contact_id:int,missing_contact:int,differ:array{phone:int,email:int,name:int,address:int}}>
 */
function flow_contacts_sole_audit_store(PDO $pdo, array $spec, array $contactCols): array
{
    $out = [];
    foreach (flow_contacts_sole_audit_companies() as $company) {
        $out[$company] = flow_contacts_sole_audit_empty_store();
    }
    $table = (string) ($spec['table'] ?? '');
    $cols = flow_contacts_sole_audit_columns($pdo, $table);
    if ($cols === []) {
        return $out;
    }
    $mysql = flow_contacts_sole_audit_mysql($pdo);
    $listCols = [];
    if ($table === 'inkorg_threads' && flow_contacts_sole_audit_table($pdo, 'inkorg_list')) {
        $listCols = flow_contacts_sole_audit_columns($pdo, 'inkorg_list');
    }
    $sql = flow_contacts_sole_audit_sql($mysql, $spec, $cols, $contactCols, $listCols);
    $stmt = flow_contacts_sole_audit_run($pdo, $sql, isset($contactCols['id']));
    $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $company = (string) ($row['company_key'] ?? '');
        if (!isset($out[$company])) {
            continue;
        }
        $out[$company] = [
            'total' => (int) ($row['total'] ?? 0),
            'empty_contact_id' => (int) ($row['empty_contact_id'] ?? 0),
            'missing_contact' => (int) ($row['missing_contact'] ?? 0),
            'differ' => [
                'phone' => (int) ($row['d_phone'] ?? 0),
                'email' => (int) ($row['d_email'] ?? 0),
                'name' => (int) ($row['d_name'] ?? 0),
                'address' => (int) ($row['d_address'] ?? 0),
            ],
            'failed' => 0,
        ];
    }
    if (($table === 'inkorg_threads' || $table === 'inkorg_list') && isset($cols['id'])) {
        $seen = [];
        foreach ($out as $company => $bucket) {
            $out[$company]['differ']['thread_ids'] = [];
            $seen[$company] = [];
        }
        $idSql = flow_contacts_sole_audit_sql($mysql, $spec, $cols, $contactCols, $listCols, true);
        $idStmt = flow_contacts_sole_audit_run($pdo, $idSql, isset($contactCols['id']));
        $idRows = $idStmt instanceof PDOStatement ? $idStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($idRows as $idRow) {
            if (!is_array($idRow)) {
                continue;
            }
            $company = (string) ($idRow['company_key'] ?? '');
            $rowId = trim((string) ($idRow['row_id'] ?? ''));
            if ($rowId === '' || !isset($out[$company])) {
                continue;
            }
            $seen[$company][$rowId] = true;
        }
        foreach ($seen as $company => $ids) {
            $list = array_keys($ids);
            sort($list, SORT_STRING);
            $out[$company]['differ']['thread_ids'] = $list;
        }
    }

    return $out;
}

function flow_contacts_sole_audit_office(string $raw): string
{
    $fold = trim($raw);
    if (function_exists('mb_strtolower')) {
        $fold = mb_strtolower($fold, 'UTF-8');
    } else {
        $fold = strtolower($fold);
    }
    $fold = strtr($fold, ['Å' => 'a', 'Ä' => 'a', 'Ö' => 'o', 'å' => 'a', 'ä' => 'a', 'ö' => 'o']);

    return function_exists('flow_normalize_company') ? (string) (flow_normalize_company($fold) ?? '') : '';
}

/** @param array<string, mixed> $json */
function flow_contacts_sole_audit_case(array $json): bool
{
    if (!empty($json['deleted']) || trim((string) ($json['deleted_at'] ?? '')) !== '') {
        return false;
    }
    $lead = is_array($json['lead_customer'] ?? null) ? $json['lead_customer'] : [];
    $email = trim((string) ($lead['email'] ?? ''));
    if ($email === '') {
        $email = trim((string) ($json['customer_email'] ?? ''));
    }
    $phone = trim((string) ($lead['phone'] ?? ''));
    if ($phone === '') {
        $phone = trim((string) ($json['phone'] ?? ''));
    }
    if ($email === '' && $phone === '') {
        return false;
    }
    $first = is_array($json['first'] ?? null) ? $json['first'] : [];
    $labels = is_array($first['labels'] ?? null) ? $first['labels'] : [];
    if ($labels === [] && is_array($json['labels'] ?? null)) {
        $labels = $json['labels'];
    }
    $type = (string) ($labels['type'] ?? $json['list_type'] ?? '');
    if ($type === 'Ny lead') {
        return true;
    }

    return is_array($json['lead_customer'] ?? null);
}

/**
 * Tom contact_id på kärnan är fel. Inkorg utan contact_id är alltid info (historiktrådar);
 * inkorg_with_reminder räknar dem som reminders.thread_id pekar på.
 *
 * @param array<string, array<string, mixed>> $byCompany
 * @return array{errors:array<string, mixed>,info:array<string, mixed>}
 */
function flow_contacts_sole_audit_gaps(PDO $pdo, array $byCompany): array
{
    $core = static function (): array {
        return [
            'reminders' => 0,
            'bookings' => 0,
            'purchases' => 0,
            'orders' => 0,
            'inkorg_list' => 0,
            'inkorg_threads' => 0,
            'inkorg_cases' => 0,
        ];
    };
    $inbox = static function (): array {
        return ['inkorg_list' => 0, 'inkorg_threads' => 0, 'inkorg_cases' => 0, 'inkorg_with_reminder' => 0];
    };
    $errors = ['total' => 0, 'failed' => 0];
    $info = [];
    foreach (flow_contacts_sole_audit_companies() as $company) {
        $errors[$company] = $core();
        $info[$company] = $inbox();
        foreach (['reminders', 'bookings', 'purchases'] as $name) {
            $store = is_array($byCompany[$company][$name] ?? null) ? $byCompany[$company][$name] : [];
            // Bokning får sakna contact_id. Tomma bokningar räknas i store-raderna, inte som fel.
            $empty = $name === 'bookings' ? 0 : (int) ($store['empty_contact_id'] ?? 0);
            $errors[$company][$name] = $empty;
            $errors['total'] += $empty;
        }
        $errors[$company]['orders'] = $errors[$company]['purchases'];
    }
    try {
        $linked = [];
        $remCols = flow_contacts_sole_audit_columns($pdo, 'reminders');
        if (isset($remCols['thread_id'])) {
            $stmt = ReminderRepository::query($pdo, 'ra2e5962a66');
            $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['thread_id'] ?? ''));
                if ($id !== '') {
                    $linked[$id] = true;
                }
            }
        }
        $listById = [];
        $listCols = flow_contacts_sole_audit_columns($pdo, 'inkorg_list');
        if (isset($listCols['id'])) {
            $pick = ['id'];
            foreach (['company', 'contact_id', 'row_json'] as $column) {
                if (isset($listCols[$column])) {
                    $pick[] = $column;
                }
            }
            if (!function_exists('flow_inbox_threads')) {
                require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
            }
            $rows = flow_inbox_threads($pdo)->selectListColumns($pick);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                $json = flow_contacts_sole_audit_json((string) ($row['row_json'] ?? ''));
                $listById[$id] = ['company' => (string) ($row['company'] ?? ''), 'json' => $json];
                flow_contacts_sole_audit_gap_row($errors, $info, 'inkorg_list', $id, (string) ($row['contact_id'] ?? ''), (string) ($row['company'] ?? ''), $json, isset($linked[$id]));
            }
        }
        $threadCols = flow_contacts_sole_audit_columns($pdo, 'inkorg_threads');
        if (isset($threadCols['id'])) {
            $pick = ['id'];
            if (isset($threadCols['row_json'])) {
                $pick[] = 'row_json';
            }
            if (!function_exists('flow_inbox_threads')) {
                require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
            }
            $rows = flow_inbox_threads($pdo)->selectThreadColumns($pick);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                $json = flow_contacts_sole_audit_json((string) ($row['row_json'] ?? ''));
                $company = flow_contacts_sole_audit_office((string) ($json['company'] ?? ''));
                if ($company === '') {
                    $company = flow_contacts_sole_audit_office((string) ($json['brand'] ?? ''));
                }
                if ($company === '' && isset($listById[$id])) {
                    $company = flow_contacts_sole_audit_office((string) $listById[$id]['company']);
                    if ($company === '') {
                        $listJson = is_array($listById[$id]['json'] ?? null) ? $listById[$id]['json'] : [];
                        $company = flow_contacts_sole_audit_office((string) ($listJson['company'] ?? ''));
                        if ($company === '') {
                            $company = flow_contacts_sole_audit_office((string) ($listJson['brand'] ?? ''));
                        }
                    }
                }
                $cid = trim((string) ($json['contact_id'] ?? ''));
                flow_contacts_sole_audit_gap_row($errors, $info, 'inkorg_threads', $id, $cid, $company, $json, isset($linked[$id]));
            }
        }
    } catch (Throwable) {
        $errors['failed'] = 1;
    }

    return ['errors' => $errors, 'info' => $info];
}

/** @return array<string, mixed> */
function flow_contacts_sole_audit_json(string $raw): array
{
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param array<string, mixed> $errors
 * @param array<string, mixed> $info
 * @param array<string, mixed> $json
 */
function flow_contacts_sole_audit_gap_row(array &$errors, array &$info, string $table, string $id, string $columnId, string $companyRaw, array $json, bool $linked): void
{
    $first = flow_company_first();
    if ($id === '' || $first === '' || !isset($errors[$first]) || !is_array($errors[$first])) {
        return;
    }
    $cid = trim($columnId);
    if ($cid === '') {
        $cid = trim((string) ($json['contact_id'] ?? ''));
    }
    if ($cid !== '') {
        return;
    }
    $company = flow_contacts_sole_audit_office($companyRaw);
    if ($company === '') {
        $company = flow_contacts_sole_audit_office((string) ($json['company'] ?? ''));
    }
    if ($company === '') {
        $company = flow_contacts_sole_audit_office((string) ($json['brand'] ?? ''));
    }
    if (!isset($errors[$company]) || !is_array($errors[$company]) || !isset($info[$company]) || !is_array($info[$company])) {
        return;
    }
    // Historiktrådar utan kontakt visas och räknas som info, även när en påminnelse pekar på dem.
    if ($linked) {
        $info[$company]['inkorg_with_reminder'] = (int) ($info[$company]['inkorg_with_reminder'] ?? 0) + 1;
    }
    $info[$company][$table] = (int) ($info[$company][$table] ?? 0) + 1;
    if (flow_contacts_sole_audit_case($json)) {
        $info[$company]['inkorg_cases'] = (int) ($info[$company]['inkorg_cases'] ?? 0) + 1;
    }
}

function flow_contacts_sole_audit_marker(): bool
{
    if (!function_exists('flow_data_dir')) {
        return false;
    }
    $dir = rtrim(flow_data_dir(), '/');
    if ($dir === '') {
        return false;
    }

    return is_file($dir . '/inkorg/contacts.json.migrated');
}

function flow_contacts_sole_audit_inbox_count(PDO $pdo): int
{
    if (!flow_contacts_sole_audit_table($pdo, 'inkorg_contacts')) {
        return 0;
    }
    return flow_contacts_repo($pdo)->countInbox();
}

/**
 * @return array{value:int,source:string}
 */
function flow_contacts_sole_audit_flag(string $name): array
{
    $resolved = function_exists('flow_flag_effective')
        ? flow_flag_effective($name)
        : ['value' => 0, 'source' => 'default'];
    $source = (string) ($resolved['source'] ?? 'default');
    if ($source === 'file') {
        $source = 'flags.json';
    }
    if (!in_array($source, ['env', 'flags.json', 'settings', 'default', 'globals'], true)) {
        $source = 'default';
    }

    return [
        'value' => !empty($resolved['value']) ? 1 : 0,
        'source' => $source,
    ];
}

/**
 * Släpper igenom bara räknare och kända etiketter.
 *
 * @param array<string, mixed> $node
 * @return array<string, mixed>
 */
function flow_contacts_sole_audit_scrub(array $node): array
{
    $allow = [
        'contacts.sole_audit',
        'Fel token.',
        'Ingen lagring.',
        'env',
        'flags.json',
        'settings',
        'default',
        'globals',
        'Solkampanj är en egen lista utanför kontakter.',
    ];
    $out = [];
    foreach ($node as $key => $value) {
        if ((string) $key === 'thread_ids' && is_array($value)) {
            $ids = [];
            foreach ($value as $id) {
                if (!is_string($id) || $id === '' || str_contains($id, '@') || preg_match('/\s/u', $id) === 1) {
                    continue;
                }
                if (preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $id) !== 1) {
                    continue;
                }
                $ids[$id] = true;
            }
            $list = array_keys($ids);
            sort($list, SORT_STRING);
            $out['thread_ids'] = $list;
            continue;
        }
        if (is_array($value)) {
            $out[(string) $key] = flow_contacts_sole_audit_scrub($value);
            continue;
        }
        if (is_int($value) || is_bool($value)) {
            $out[(string) $key] = $value;
            continue;
        }
        if (is_string($value) && in_array($value, $allow, true)) {
            $out[(string) $key] = $value;
        }
    }

    return $out;
}

/**
 * @return array<string, mixed>
 */
function flow_contacts_sole_audit(?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowPdoStore) {
        return [
            'ok' => false,
            'error' => 'Ingen lagring.',
            'action' => 'contacts.sole_audit',
            'read_only' => true,
            'written' => false,
            'dry' => true,
        ];
    }
    $pdo = $store->pdo();
    $contactCols = flow_contacts_sole_audit_columns($pdo, 'contacts');
    $byCompany = [];
    foreach (flow_contacts_sole_audit_companies() as $company) {
        $byCompany[$company] = [];
    }
    foreach (flow_contacts_sole_audit_specs() as $name => $spec) {
        try {
            $counts = flow_contacts_sole_audit_store($pdo, $spec, $contactCols);
        } catch (Throwable) {
            $counts = [];
            foreach (flow_contacts_sole_audit_companies() as $company) {
                $empty = flow_contacts_sole_audit_empty_store();
                $empty['failed'] = 1;
                $counts[$company] = $empty;
            }
        }
        foreach (flow_contacts_sole_audit_companies() as $company) {
            $byCompany[$company][$name] = $counts[$company] ?? flow_contacts_sole_audit_empty_store();
        }
    }
    foreach (flow_contacts_sole_audit_companies() as $company) {
        $byCompany[$company]['orders'] = $byCompany[$company]['purchases'] ?? flow_contacts_sole_audit_empty_store();
    }
    try {
        $inbox = flow_contacts_sole_audit_inbox_count($pdo);
    } catch (Throwable) {
        $inbox = 0;
    }
    $gaps = flow_contacts_sole_audit_gaps($pdo, $byCompany);

    return flow_contacts_sole_audit_scrub([
        'ok' => true,
        'action' => 'contacts.sole_audit',
        'read_only' => true,
        'written' => false,
        'dry' => true,
        'flags' => [
            'CONTACTS_SOLE' => flow_contacts_sole_audit_flag('CONTACTS_SOLE'),
            'CONTACTS_STRICT' => flow_contacts_sole_audit_flag('CONTACTS_STRICT'),
        ],
        'inkorg_contacts_migrated' => flow_contacts_sole_audit_marker(),
        'inkorg_contacts' => $inbox,
        'errors' => $gaps['errors'],
        'info' => $gaps['info'],
        'co' => $byCompany,
        'note' => 'Solkampanj är en egen lista utanför kontakter.',
    ]);
}

/**
 * Revisionsfrågan. Med kontakttabellen har JOIN:en en parameter: tenant (ContactRepository::auditContactJoin). En
 * tenant-tabell som källa (reminders) har dessutom `b.tenant_id = ?` efter JOIN:en (fas 4). Alla parametrar är tenant.
 */
function flow_contacts_sole_audit_run(PDO $pdo, string $sql, bool $joined): PDOStatement|false
{
    // Alla platshållare är kunden: kontaktjoinen, b.tenant_id och listjoinen (fas 4 Inkorg).
    $n = ($joined ? 1 : 0) + substr_count($sql, 'b.tenant_id = ?') + substr_count($sql, 'flow_list.tenant_id = ?');
    if ($n === 0) {
        return flow_contacts_maint_repo($pdo)->query($sql);
    }
    $stmt = flow_contacts_maint_repo($pdo)->prepare($sql);

    return $stmt instanceof PDOStatement && $stmt->execute(array_fill(0, $n, flow_tenant_param())) ? $stmt : false;
}
