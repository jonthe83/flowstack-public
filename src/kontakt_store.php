<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contact_store.php';
require_once __DIR__ . '/contacts/ContactRepository.php';
require_once __DIR__ . '/crm/CrmList.php';

/**
 * Kontaktregister och inkorgens contacts.json.
 * Registret är bara SQL. Saknas databasen loggas det och anropet kastar.
 * Flaggan kontakter_storage väljer fortfarande om inkorgens contacts.json
 * skrivs, tills den flaggan är sql. Sidan läser bara flaggan contacts_list_cols_v1.
 */

const FLOW_KONTAKTER_STORAGE_KEY = 'kontakter_storage';

function flow_contact_store_pdo(): ?PDO
{
    if (!function_exists('flow_store') || !empty($GLOBALS['_FLOW_STORE_OPENING'])) {
        return null;
    }
    try {
        $store = flow_store();
        return $store instanceof FlowPdoStore ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

/** Inkorgens contacts.json. Registret använder inte det här läget. */
function flow_kontakter_storage_mode(): string
{
    $legacy = 'json';
    $pdo = flow_contact_store_pdo();
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $legacy = flow_settings_value($pdo, $driver, FLOW_KONTAKTER_STORAGE_KEY) === 'sql' ? 'sql' : 'json';
    }
    if (function_exists('flow_cutover_storage_file')) {
        $file = flow_cutover_storage_file(FLOW_KONTAKTER_STORAGE_KEY);
        if ($file === 'sql' || $file === 'json') {
            $legacy = $file;
        }
    }
    return function_exists('flow_data_storage') ? flow_data_storage('contacts', $legacy) : $legacy;
}

/** GET på kontakter ska bara läsa. Schema och påfyllnad hör hemma i tick. */
function flow_kontakter_page_read(): bool
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        return false;
    }
    $page = strtolower(trim((string) ($_GET['p'] ?? '')));

    return $page === 'kontakter';
}

function flow_kontakter_use_sql(): bool
{
    if (flow_kontakter_storage_mode() !== 'sql') {
        return false;
    }
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    if (!flow_kontakter_page_read() && function_exists('flow_ensure_contacts_tables')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_contacts_tables($pdo, $driver);
    }
    return true;
}

function flow_kontakter_writes_sql_only(): bool
{
    if (!empty($GLOBALS['_FLOW_DATA_MIGRATE']) && flow_contact_store_pdo() instanceof PDO) {
        return true;
    }
    return flow_kontakter_use_sql();
}

function flow_kontakter_sql_fail(): never
{
    static $logged = false;
    if (!$logged && function_exists('flow_log_app_error')) {
        $logged = true;
        flow_log_app_error('contacts', 'SQL saknas');
    }
    throw new RuntimeException('Kontaktregistret kan inte sparas.');
}

function flow_kontakter_pdo_store(): ?FlowPdoContactStore
{
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    if (!flow_kontakter_page_read() && function_exists('flow_ensure_contacts_tables')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_contacts_tables($pdo, $driver);
    }
    return new FlowPdoContactStore($pdo);
}

/**
 * Alla adresser på en kontakt. Indexeras, så listan inte läser hela registret.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_contact_email_list(array $row): array
{
    $set = [];
    $add = static function (string $email) use (&$set): void {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : mb_strtolower(trim($email));
        if ($email !== '' && str_contains($email, '@')) {
            $set[$email] = true;
        }
    };
    if (function_exists('flow_kontakt_row_emails')) {
        foreach (flow_kontakt_row_emails($row) as $email) {
            $add((string) $email);
        }
    }
    foreach (['email', 'customer_email'] as $key) {
        $add((string) ($row[$key] ?? ''));
    }
    foreach (['owners', 'extra_owners'] as $list) {
        foreach ((array) ($row[$list] ?? []) as $owner) {
            if (is_array($owner)) {
                $add((string) ($owner['email'] ?? ''));
            }
        }
    }
    foreach (['email2', 'email3'] as $key) {
        $add((string) ($row[$key] ?? ''));
    }

    return array_keys($set);
}

function flow_contact_emails_missing(Throwable $e): bool
{
    $message = $e->getMessage();

    return str_contains($message, 'contact_emails')
        && (str_contains($message, 'no such table')
            || str_contains($message, 'Base table or view not found')
            || str_contains($message, '42S02')
            || str_contains($message, '1146'));
}

function flow_contact_emails_sync(PDO $pdo, string $id, array $row): void
{
    $id = trim($id);
    if ($id === '') {
        return;
    }
    if (function_exists('flow_contact_emails_table_exists') && !flow_contact_emails_table_exists($pdo)) {
        return;
    }
    try {
        $repo = flow_contacts_repo($pdo);
        $want = array_map(static fn ($e): string => mb_substr((string) $e, 0, 191), flow_contact_email_list($row));
        try {
            $have = array_map('strval', $repo->selectColumn('contact_emails', 'email', 'contact_id = ?', [$id]));
            sort($have);
            $sorted = $want;
            sort($sorted);
            if ($have === $sorted) {
                return; // oförändrat: ingen skrivning, ingen generation_bump
            }
        } catch (Throwable) {
            // läsningen föll: gamla vägen
        }
        $repo->deleteWhere('contact_emails', 'contact_id = ?', [$id]);
        foreach ($want as $email) {
            $repo->insertEmailLink($email, $id);
        }
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    } catch (Throwable $e) {
        if (flow_contact_emails_missing($e)) {
            if (function_exists('flow_contact_emails_table_exists')) {
                flow_contact_emails_table_exists($pdo, false);
            }

            return;
        }
        throw $e;
    }
}

/**
 * @param list<string> $emails
 * @return array<string, true>
 */
function flow_contact_emails_find(array $emails): array
{
    $want = [];
    foreach ($emails as $email) {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) $email) : mb_strtolower(trim((string) $email));
        if ($email !== '') {
            $want[$email] = true;
        }
    }
    if ($want === []) {
        return [];
    }
    $GLOBALS['_FLOW_CONTACT_EMAIL_FINDS'] = (int) ($GLOBALS['_FLOW_CONTACT_EMAIL_FINDS'] ?? 0) + 1;
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $found = [];
    foreach (array_chunk(array_keys($want), 200) as $chunk) {
        $repo = flow_contacts_repo($pdo);
        $reads = [
            static fn (): array => $repo->ownerEmailsIn($chunk),
        ];
        if (function_exists('flow_contact_secondary_columns_ready') && flow_contact_secondary_columns_ready($pdo)) {
            $reads[] = static fn (): array => $repo->secondaryEmailsIn('email2', $chunk);
            $reads[] = static fn (): array => $repo->secondaryEmailsIn('email3', $chunk);
        }
        if (!function_exists('flow_contact_emails_table_exists') || flow_contact_emails_table_exists($pdo)) {
            array_unshift($reads, static fn (): array => $repo->contactEmailsIn($chunk));
        }
        foreach ($reads as $read) {
            try {
                $emails = $read();
            } catch (Throwable $e) {
                if (flow_contact_emails_missing($e)) {
                    if (function_exists('flow_contact_emails_table_exists')) {
                        flow_contact_emails_table_exists($pdo, false);
                    }
                    continue;
                }
                throw $e;
            }
            foreach ($emails as $email) {
                $email = mb_strtolower(trim((string) $email));
                if ($email !== '') {
                    $found[$email] = true;
                }
            }
        }
    }

    return $found;
}

/** @param array<string, mixed> $row */
function flow_contact_store_index_fields(array $row): array
{
    return [
        'street_key' => trim((string) ($row['street_key'] ?? '')),
        'postal_code' => function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($row['postal_code'] ?? '')) : trim((string) ($row['postal_code'] ?? '')),
        'owner_email' => function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '',
        'owner_phone' => function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '',
        'owner_name_fold' => function_exists('flow_kontakt_fold_text') && function_exists('flow_kontakt_row_name')
            ? flow_kontakt_fold_text(flow_kontakt_row_name($row))
            : '',
    ];
}

/**
 * Kolumner för listan: bolag, sökbar ort och samma sortering som PHP-listan.
 *
 * @param array<string, mixed> $row
 * @return array{company:string,city_fold:string,sort_key:string,sort_city:string}
 */
function flow_contact_store_list_fields(array $row): array
{
    $company = function_exists('flow_normalize_company')
        ? (flow_normalize_company($row['company'] ?? null) ?? '')
        : trim((string) ($row['company'] ?? ''));
    $city = (string) ($row['city'] ?? '');
    $cityFold = function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($city) : trim($city);
    $missing = function_exists('flow_kontakt_has_address')
        ? !flow_kontakt_has_address($row)
        : trim((string) ($row['street'] ?? '')) === '';
    $sortText = $missing
        ? (function_exists('flow_kontakt_list_name') ? flow_kontakt_list_name($row) : '')
        : (string) ($row['street'] ?? '');
    $sortKey = function_exists('flow_kontakt_sort_key') ? flow_kontakt_sort_key($sortText) : $sortText;
    $sortCity = function_exists('flow_kontakt_sort_key') ? flow_kontakt_sort_key($city) : $city;

    return [
        'company' => mb_substr($company, 0, 32),
        'city_fold' => mb_substr($cityFold, 0, 191),
        'sort_key' => mb_substr($sortKey, 0, 191),
        'sort_city' => mb_substr($sortCity, 0, 191),
    ];
}

/**
 * Fyller listkolumner i bitar. En settings-flagga hoppar över jobbet när det är klart,
 * så en sidvisning inte läser hela registret.
 * Från ticken (KOM-75, #741) ges $deadline: för lite tid kvar startas ingen bit, och biten slutar mellan två rader
 * när tiden är slut (det som hunnits skrivs, resten tas nästa tick). Bitens storlek är 400 rader, 200 med deadline.
 */
function flow_contacts_list_backfill(PDO $pdo, ?float $deadline = null): void
{
    $seen = flow_pdo_cache('contacts_list_backfill');
    $stamp = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '1');
    if (($seen[$pdo] ?? '') === $stamp) {
        return;
    }
    $seen[$pdo] = $stamp;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_ensure_contacts_tables')) {
        flow_ensure_contacts_tables($pdo, $driver);
    }
    // Flaggan 'ok' hoppar över jobbet, men rader som sedan hamnat på list_ready = 0 ska ändå fyllas på
    // (annars tvingar de uppslagen till full läsning). hasUnlistedRows är en indexerad fråga.
    if (function_exists('flow_settings_value') && flow_settings_value($pdo, $driver, 'contacts_list_cols_v1') === 'ok'
        && !flow_contacts_repo($pdo)->hasUnlistedRows()) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    if ($deadline !== null && $deadline - microtime(true) < 1.0) {
        return;
    }
    if (!function_exists('flow_db_get_lock') || !flow_db_get_lock($pdo, 'flow_contacts_list_backfill')) {
        return;
    }
    try {
        flow_pdo_transaction($pdo, static function () use ($pdo, $driver, $deadline): void {
            $rows = flow_contacts_repo($pdo)->selectNotListReady($deadline !== null ? 200 : 400);
            if ($rows === []) {
                if (function_exists('flow_settings_put')) {
                    flow_settings_put($pdo, $driver, 'contacts_list_cols_v1', 'ok');
                }

                return;
            }
            $repo = flow_contacts_repo($pdo);
            $wrote = false;
            $written = 0;
            $timeUp = $GLOBALS['_FLOW_CONTACTS_BACKFILL_TIMEUP'] ?? null; // test: klocka utan väntan
            foreach ($rows as $dbRow) {
                if ($deadline !== null && $wrote && ($timeUp instanceof Closure ? (bool) $timeUp($written) : microtime(true) >= $deadline)) {
                    break;
                }
                if (!is_array($dbRow)) {
                    continue;
                }
                $data = json_decode((string) ($dbRow['row_json'] ?? ''), true);
                $list = is_array($data) ? flow_contact_store_list_fields($data) : [
                    'company' => '',
                    'city_fold' => '',
                    'sort_key' => '',
                    'sort_city' => '',
                ];
                $repo->updateListReady([
                    $list['company'],
                    $list['city_fold'],
                    $list['sort_key'],
                    $list['sort_city'],
                    (string) ($dbRow['id'] ?? ''),
                ]);
                $wrote = true;
                $written++;
            }
            if ($wrote && function_exists('flow_kontakter_generation_bump')) {
                flow_kontakter_generation_bump();
            }
        });
    } catch (Throwable) {
    } finally {
        if (function_exists('flow_db_release_lock')) {
            flow_db_release_lock($pdo, 'flow_contacts_list_backfill');
        }
    }
}

/** @return array<string, array<string, mixed>> */
function flow_kontakter_json_file_load(): array
{
    $path = function_exists('flow_kontakter_path') ? flow_kontakter_path() : '';
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $rows = is_array($data) ? ($data['contacts'] ?? null) : null;
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $id => $row) {
        if (is_array($row)) {
            $out[(string) $id] = $row;
        }
    }
    return $out;
}

/** @return array<string, array<string, mixed>> */
function flow_inkorg_contacts_json_map(): array
{
    if (!function_exists('flow_inkorg_dir')) {
        return [];
    }
    $path = flow_inkorg_dir() . '/contacts.json';
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $rows = is_array($data) ? ($data['contacts'] ?? null) : null;
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $id => $row) {
        if (is_array($row)) {
            $out[(string) $id] = $row;
        }
    }
    return $out;
}

function flow_inkorg_contacts_sql_empty_log(): void
{
    static $logged = false;
    if ($logged) {
        return;
    }
    $logged = true;
    error_log('Inkorgskontakter: SQL är tom, JSON läses inte.');
}

/**
 * SQL är enda läskällan först när DATA_BACKEND är mysql efter en verifierad flytt.
 * kontakter_storage=sql räcker inte: en deploy ska läsa likadant som innan flytten.
 */
function flow_kontakter_sql_is_sole_source(): bool
{
    if (function_exists('flow_data_type_forced')
        && flow_data_type_forced('sql', 'contacts')
        && flow_data_type_forced('sql', 'inkorg_contacts')) {
        return true;
    }
    return function_exists('flow_data_backend_explicit')
        && flow_data_backend_explicit()
        && function_exists('flow_data_backend')
        && flow_data_backend() === 'mysql';
}

/**
 * SQL-butiken när listan får läsas med page().
 * Ensam källa räcker. Annars krävs contacts_list_cols_v1 = ok och inga list_ready = 0.
 */
function flow_kontakter_list_ready_store(): ?FlowPdoContactStore
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return null;
    }
    if (flow_kontakter_sql_is_sole_source()) {
        return $sql;
    }

    return $sql->listReady() ? $sql : null;
}

/**
 * Kontaktspärren på (STRICT/SOLE): inkorg_contacts är en dubblett av contacts och skrivs inte.
 * Gäller locked(). upsert() och replaceAll() används av migrering och undo (kontakter_sql_migrate.php) och lämnas.
 * Saknas flow_contacts_inbox_hold (PR 1 ej deployad) används flow_contacts_strict_active.
 * Saknas båda räknas tabellen som fryst (stängt) och det loggas.
 */
function flow_inkorg_contacts_write_frozen(): bool
{
    if (!function_exists('flow_contacts_inbox_hold') && is_file(__DIR__ . '/contacts_strict.php')) {
        require_once __DIR__ . '/contacts_strict.php';
    }
    if (function_exists('flow_contacts_inbox_hold')) {
        return flow_contacts_inbox_hold();
    }
    if (function_exists('flow_contacts_strict_active')) {
        return flow_contacts_strict_active();
    }
    static $logged = false;
    if (!$logged) {
        $logged = true;
        error_log('inkorg_contacts: kontaktspärren går inte att läsa, skrivning stoppad (fryst)');
    }

    return true;
}

/**
 * Svar från locked() när skrivningen stoppades. Array får frozen=true,
 * en räkning blir 0 och ett nytt id som aldrig sparades blir null.
 *
 * @param array<string, mixed> $contacts
 */
function flow_inkorg_contacts_frozen_result(mixed $out, array $contacts): mixed
{
    $GLOBALS['_FLOW_INKORG_CONTACTS_FROZEN'] = (int) ($GLOBALS['_FLOW_INKORG_CONTACTS_FROZEN'] ?? 0) + 1;
    error_log('inkorg_contacts: skrivning hoppad över, kontaktspärren är på');
    if (is_array($out)) {
        $out['frozen'] = true;

        return $out;
    }
    if (is_int($out)) {
        return 0;
    }
    if (is_string($out) && $out !== '' && !isset($contacts[$out])) {
        return null;
    }

    return $out;
}

/**
 * Inkorgens contacts.json, eller SQL när flaggan är på.
 * Rader som bara finns i JSON följer med som läsreserv tills DATA_BACKEND är mysql.
 * Då lämnas en tom SQL-tabell tom. Import sker bara i ett uttryckligt migrate.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_inkorg_contacts_marker_present(): bool
{
    if (!function_exists('flow_data_dir')) {
        return false;
    }
    $dir = rtrim(flow_data_dir(), '/');

    return $dir !== '' && is_file($dir . '/inkorg/contacts.json.migrated');
}

function flow_kontakt_inbox_read(): array
{
    if (flow_inkorg_contacts_marker_present()) {
        return [];
    }
    if (!flow_kontakter_use_sql()) {
        return flow_inkorg_contacts_json_map();
    }
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        return flow_inkorg_contacts_json_map();
    }
    $sql = (new FlowPdoInboxContactStore($pdo))->sqlAll();
    if (flow_kontakter_sql_is_sole_source()) {
        return $sql;
    }
    if ($sql === []) {
        return flow_inkorg_contacts_json_map();
    }
    foreach (flow_inkorg_contacts_json_map() as $id => $row) {
        if (!isset($sql[$id])) {
            $sql[$id] = $row;
        }
    }
    return $sql;
}

/** @param callable(?array): array{0:mixed,1:mixed} $fn */
function flow_kontakt_inbox_locked(callable $fn): mixed
{
    if (flow_kontakter_writes_sql_only()) {
        $pdo = flow_contact_store_pdo();
        if ($pdo instanceof PDO) {
            return (new FlowPdoInboxContactStore($pdo))->locked($fn);
        }
    }
    if (!function_exists('flow_inkorg_locked')) {
        throw new RuntimeException('Inkorgen kan inte sparas.');
    }
    return flow_inkorg_locked('contacts.json', $fn);
}

/** @param array<string, mixed> $row */
function flow_kontakt_inbox_index_fields(array $row): array
{
    $email = '';
    foreach ((array) ($row['emails'] ?? []) as $one) {
        $norm = function_exists('flow_norm_email') ? flow_norm_email((string) $one) : strtolower(trim((string) $one));
        if ($norm !== '') {
            $email = $norm;
            break;
        }
    }
    $mobile = trim((string) ($row['mobile'] ?? ''));
    return [
        'email' => mb_substr($email, 0, 191),
        'mobile' => mb_substr($mobile, 0, 32),
    ];
}

/** LIKE-escape är ! så MariaDB inte läser backslash som strängescape. */
function flow_kontakt_like_bang(string $value): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Prefix utan jokertecken hoppar över ESCAPE, så SQLite kan använda indexet.
 *
 * @return array{pattern:string,expr:string}
 */
function flow_kontakt_like_prefix(string $value): array
{
    if (!str_contains($value, '!') && !str_contains($value, '%') && !str_contains($value, '_')) {
        return ['pattern' => $value . '%', 'expr' => 'LIKE ?'];
    }

    return ['pattern' => flow_kontakt_like_bang($value) . '%', 'expr' => "LIKE ? ESCAPE '!'"];
}

/**
 * Intervall som betyder «börjar med». SQLite använder inte index för LIKE
 * när LIKE är skiftlägesokänsligt. Telefon och e-post är redan vikta.
 * Övre gränsen måste ligga efter prefixet i både binär ordning och
 * utf8mb4_unicode_ci, så 9 går till a och z eller skiljetecken faller tillbaka till LIKE.
 *
 * @return array{lower:string,upper:string}|null
 */
function flow_kontakt_prefix_span(string $value): ?array
{
    if ($value === '' || preg_match('/\A[\x21-\x7e]+\z/', $value) !== 1) {
        return null;
    }
    $last = $value[strlen($value) - 1];
    $ord = ord($last);
    if ($last === '9') {
        $upper = 'a';
    } elseif (($ord >= 0x30 && $ord <= 0x38) || ($ord >= 0x61 && $ord <= 0x79) || ($ord >= 0x41 && $ord <= 0x59)) {
        $upper = chr($ord + 1);
    } else {
        return null;
    }

    return [
        'lower' => $value,
        'upper' => substr($value, 0, -1) . $upper,
    ];
}

/**
 * Tom, e-post, telefon eller fri text.
 * Fem siffror utan landskod eller inledande 0 är postnummer och stannar som text.
 */
function flow_kontakt_search_kind(string $query): string
{
    $query = trim($query);
    if ($query === '') {
        return 'empty';
    }
    if (str_contains($query, '@') && preg_match('/\s/u', $query) !== 1 && !str_starts_with($query, '@')) {
        return 'email';
    }
    $compact = preg_replace('/[\s().\-]/u', '', $query) ?? $query;
    if (preg_match('/^\+?\d+$/', $compact) !== 1) {
        return 'text';
    }
    $digits = ltrim($compact, '+');
    if ($digits === '') {
        return 'text';
    }
    $mobile = str_starts_with($compact, '+')
        || str_starts_with($digits, '0')
        || (str_starts_with($digits, '46') && strlen($digits) >= 9);
    if (strlen($digits) >= 6 || ($mobile && strlen($digits) >= 4)) {
        return 'phone';
    }

    return 'text';
}

/**
 * Prefix mot lagrad +46-form. En eller två kandidater, så indexet kan användas.
 *
 * @return list<string>
 */
function flow_kontakt_phone_prefixes(string $query): array
{
    $compact = preg_replace('/[^\d+]/', '', $query) ?? '';
    $digits = preg_replace('/\D/', '', $compact) ?? '';
    if ($digits === '') {
        return [];
    }
    $out = [];
    $add = static function (string $prefix) use (&$out): void {
        $prefix = trim($prefix);
        if ($prefix === '' || strlen(ltrim($prefix, '+')) < 3) {
            return;
        }
        $out[$prefix] = $prefix;
    };
    if (str_starts_with($compact, '+') || str_starts_with($digits, '00')) {
        $national = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        $add('+' . ltrim($national, '0'));
        if (str_starts_with($national, '0')) {
            $add('+46' . substr($national, 1));
        }
    } elseif (str_starts_with($digits, '0')) {
        $add('+46' . substr($digits, 1));
    } elseif (str_starts_with($digits, '46') && strlen($digits) >= 9) {
        $add('+' . $digits);
    } else {
        $add('+' . $digits);
        $add('+46' . $digits);
    }

    return array_values($out);
}

/**
 * E-post och telefon är prefix. Namn, gata, ort och postnummer är oförändrat innehållssök.
 *
 * @return array{sql:string,args:list<string>,kind:string}
 */
function flow_kontakt_search_clause(string $query, bool $useEmailTable = true): array
{
    return ContactRepository::searchClause($query, $useEmailTable);
}

final class FlowPdoContactStore implements FlowContactStore
{
    public function __construct(private PDO $pdo)
    {
        if (flow_kontakter_page_read()) {
            return;
        }
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_contacts_tables($this->pdo, $driver);
    }

    private function maint(): ContactMaintRepository
    {
        return flow_contacts_maint_repo($this->pdo);
    }

    private function repo(): ContactRepository
    {
        return flow_contacts_repo($this->pdo);
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Läser bara. Saknade orderkolumner får inte skapa DDL på sidvisningen. */
    private function purchasesOfficeReady(): bool
    {
        $cache = flow_pdo_cache('contacts_purchases_office_ready');
        if (isset($cache[$this->pdo])) {
            return $cache[$this->pdo];
        }
        $need = ['contact_id' => false, 'company' => false];
        if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
            $cache[$this->pdo] = true;

            return true;
        }
        try {
            foreach (flow_order_repository()->columnNames($this->pdo) as $name) {
                if (array_key_exists($name, $need)) {
                    $need[$name] = true;
                }
            }
        } catch (Throwable) {
            $cache[$this->pdo] = false;

            return false;
        }
        $cache[$this->pdo] = $need['contact_id'] && $need['company'];

        return $cache[$this->pdo];
    }

    /**
     * Samma träffar som de sju kontorsvillkoren, en gång.
     * Eget bolag, koppling i det bolaget, eller tomt bolag utan koppling till ett annat.
     */
    private function officeUnionSql(): string
    {
        return $this->repo()->officeUnionSql();
    }

    /** @param array<string, mixed> $dbRow @return array<string, mixed>|null */
    private function decodeRow(array $dbRow): ?array
    {
        $data = json_decode((string) ($dbRow['row_json'] ?? ''), true);
        if (!is_array($data)) {
            return null;
        }
        $data['id'] = (string) ($dbRow['id'] ?? ($data['id'] ?? ''));
        return $data;
    }

    /** @return array<string, array<string, mixed>> */
    public function sqlAll(): array
    {
        $GLOBALS['_FLOW_CONTACTS_SQL_ALL'] = (int) ($GLOBALS['_FLOW_CONTACTS_SQL_ALL'] ?? 0) + 1;
        // Chunkat på id (keyset): råtexten för en bit frigörs innan nästa läses, så råtext och avkodat inte lever samtidigt.
        $out = [];
        $last = '';
        do {
            $rows = $this->repo()->select('contacts', ['id', 'row_json'], 'id > ?', [$last], 'ORDER BY id LIMIT 500');
            foreach ($rows as $dbRow) {
                $last = (string) ($dbRow['id'] ?? $last);
                $decoded = $this->decodeRow($dbRow);
                if (is_array($decoded) && (string) $decoded['id'] !== '') {
                    $out[(string) $decoded['id']] = $decoded;
                }
            }
            $n = count($rows);
            unset($rows, $dbRow);
        } while ($n === 500);
        return $out;
    }

    public function all(): array
    {
        return $this->sqlAll();
    }

    public function get(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        $rows = $this->repo()->select('contacts', ['id', 'row_json'], 'id = ?', [$id]);
        $dbRow = $rows[0] ?? null;
        if (!is_array($dbRow)) {
            return null;
        }
        $decoded = $this->decodeRow($dbRow);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function getMany(array $ids): array
    {
        $want = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $want[$id] = $id;
            }
        }
        if ($want === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values($want), 200) as $chunk) {
            $place = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->repo()->select('contacts', ['id', 'row_json'], 'id IN (' . $place . ')', $chunk) as $dbRow) {
                if (!is_array($dbRow)) {
                    continue;
                }
                $decoded = $this->decodeRow($dbRow);
                if (is_array($decoded)) {
                    $out[(string) ($decoded['id'] ?? $dbRow['id'] ?? '')] = $decoded;
                }
            }
        }
        return $out;
    }

    public function mutate(callable $fn, bool $allowMass = false): mixed
    {
        return flow_pdo_transaction($this->pdo, function () use ($fn, $allowMass): mixed {
            $contacts = $this->sqlAll();
            $before = $this->snapshot($contacts);
            $result = $fn($contacts);
            $this->applyDiff($before, $contacts, $allowMass);

            return $result;
        });
    }

    /**
     * Som mutate(), men läser och skriver bara kontakterna i $ids (plus nya rader som $fn lägger till).
     * Het väg för ett lead eller en påminnelse: aldrig en full tabellläsning (docs/sql-regler.md avsnitt 4).
     * Raderingar i $fn går genom samma massraderingsskydd som mutate(), utom när $allowMass är sant
     * (en beslutad sammanslagning i ett riktat urval tar bort en av få rader).
     * $ids kan vara en funktion som räknar fram id:n inne i transaktionen, så att uppslaget och skrivningen
     * ser samma läge. Null (från listan eller funktionen) betyder hela registret, som mutate().
     *
     * @param list<string>|callable(): (list<string>|null) $ids
     * @param callable(array<string, array<string, mixed>>): mixed $fn
     */
    public function mutateIds(array|callable $ids, callable $fn, bool $allowMass = false): mixed
    {
        return flow_pdo_transaction($this->pdo, function () use ($ids, $fn, $allowMass): mixed {
            if (!is_array($ids)) {
                $ids = $ids();
            }
            if ($ids === null) {
                $contacts = $this->sqlAll();
            } else {
                $contacts = $this->getMany($ids);
                ksort($contacts);
            }
            $before = $this->snapshot($contacts);
            $result = $fn($contacts);
            $this->applyDiff($before, $contacts, $allowMass);

            return $result;
        });
    }

    /** Högst så många id per kandidatfråga. Ger frågan fler är urvalet ofullständigt och anroparen tar hela registret. */
    private const CANDIDATE_LIMIT = 50;

    /**
     * Id på de kontakter som kan träffa ett uppslag på e-post, telefon eller adress.
     * Täcker allt flow_kontakt_find och flow_kontakt_secondary_holder läser: primär e-post,
     * alla ägares och sekundära e-postadresser (contact_emails, email2, email3), kontaktpersonens
     * telefon och adressen. Adressen hämtas på postnummer (eller ort) och husnummer, oavsett hur
     * kolumnen street_key är skriven, och prövas sedan av anroparen mot nyckeln ur raden.
     * Null, så att anroparen tar den fulla vägen, när något index saknas, när bakfyllningen av
     * contact_emails inte är klar (contact_emails_v1) eller när någon fråga når gränsen (50).
     *
     * @return list<string>|null
     */
    public function candidateIds(string $email, string $phone, string $streetKey, string $postal = '', string $city = ''): ?array
    {
        $ids = [];
        try {
            if ($email !== '') {
                if (!function_exists('flow_contact_secondary_columns_ready') || !flow_contact_secondary_columns_ready($this->pdo)) {
                    return null;
                }
                $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
                if (!function_exists('flow_settings_value') || flow_settings_value($this->pdo, $driver, 'contact_emails_v1') !== 'ok') {
                    return null;
                }
                if (function_exists('flow_contact_emails_table_exists') && !flow_contact_emails_table_exists($this->pdo)) {
                    return null;
                }
                foreach (['owner_email', 'email2', 'email3'] as $column) {
                    if ($this->indexedIds($ids, $column, [$email])) {
                        return null;
                    }
                }
                $found = $this->repo()->idsByContactEmailLimited($email);
                if (count($found) > self::CANDIDATE_LIMIT) {
                    return null;
                }
                foreach ($found as $id) {
                    $ids[$id] = true;
                }
            }
            if ($this->indexedIds($ids, 'owner_phone', [$phone])) {
                return null;
            }
            if ($streetKey !== '' && preg_match('/^\S+ (\d+)/u', $streetKey, $m) === 1) {
                $postalNorm = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : trim($postal);
                // Rader som listbakfyllningen inte nått syns inte i adressfrågan (tom city_fold och sort_key).
                // De som kan träffa tas separat på postnummer. Fler än 50 av dem: hela registret, som förut.
                if ($this->repo()->hasUnlistedRows()) {
                    $unlisted = $this->repo()->idsUnlistedByPostal($postalNorm);
                    if (count($unlisted) > self::CANDIDATE_LIMIT) {
                        return null;
                    }
                    foreach ($unlisted as $id) {
                        $ids[$id] = true;
                    }
                }
                $prefixes = $this->cityPrefixes($city);
                $found = $this->repo()->idsByAddress($postalNorm, $prefixes, $m[1], $streetKey);
                if (count($found) > self::CANDIDATE_LIMIT) {
                    return null;
                }
                foreach ($found as $id) {
                    $ids[$id] = true;
                }
            }
        } catch (Throwable $e) {
            if (function_exists('flow_contact_emails_missing') && flow_contact_emails_missing($e)) {
                return null;
            }
            throw $e;
        }
        $out = array_keys($ids);
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * Ortformer som flow_kontakt_find räknar som samma ort som leadets (flow_kontakt_city_key): leadets egen form,
     * kommunen och varje postort i samma kommun, med bindestreck och med mellanslag. Prefix i city_fold.
     *
     * @return list<string>
     */
    private function cityPrefixes(string $city): array
    {
        if (trim($city) === '') {
            return [];
        }
        if (!function_exists('flow_kontakt_city_fold') || !function_exists('flow_kontakt_city_key')) {
            return [mb_strtolower(trim($city), 'UTF-8')];
        }
        // Kolumnen city_fold är flow_kontakt_fold_text(ort): förkortningar («mlm») och tankstreck står kvar som sparade.
        $forms = [flow_kontakt_city_fold($city)];
        if (function_exists('flow_kontakt_fold_text')) {
            $forms[] = flow_kontakt_fold_text(trim($city));
        }
        $key = flow_kontakt_city_key($city);
        $forms[] = $key;
        $towns = array_keys((function_exists('flow_kontakt_places') ? flow_kontakt_places() : []) + (function_exists('flow_kontakt_postal_towns') ? flow_kontakt_postal_towns() : []));
        foreach ($towns as $town) {
            if ($key !== '' && flow_kontakt_city_key((string) $town) === $key) {
                $forms[] = flow_kontakt_city_fold((string) $town);
                $forms[] = (string) $town; // nyckeln är redan vikt och kan vara en förkortning (mlm, sthlm, hbg, gbg)
            }
        }
        $out = [];
        foreach ($forms as $form) {
            if ($form !== '') {
                $out[$form] = true;
                foreach (['-', '–', '—'] as $dash) {
                    $out[str_replace(' ', $dash, $form)] = true;
                }
            }
        }
        $out = array_keys($out);
        // Ett prefix som redan täcks av ett kortare behöver ingen egen fråga.
        usort($out, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
        $keep = [];
        foreach ($out as $form) {
            foreach ($keep as $short) {
                if (str_starts_with($form, $short)) {
                    continue 2;
                }
            }
            $keep[] = $form;
        }

        return $keep;
    }

    /**
     * Raderna för candidateIds(), id-ordnade (samma ordning som en full läsning).
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function candidateRows(string $email, string $phone, string $streetKey, string $postal = '', string $city = ''): ?array
    {
        $ids = $this->candidateIds($email, $phone, $streetKey, $postal, $city);
        if ($ids === null) {
            return null;
        }
        $rows = $this->getMany($ids);
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * Kontakter som kan vara samma kund på e-post (kontaktpersonens), telefon (alla skrivformer) eller gatunyckel.
     * Bara indexkolumnerna, högst 50 per värde. Anroparen kontrollerar träffen mot raden själv.
     *
     * @param list<string> $emails
     * @param list<string> $phones
     * @param list<string> $streetKeys
     * @return array<string, array<string, mixed>> id-ordnad
     */
    public function partyCandidates(array $emails, array $phones, array $streetKeys): array
    {
        $ids = [];
        $this->indexedIds($ids, 'owner_email', $emails);
        $this->indexedIds($ids, 'owner_phone', $phones);
        $this->indexedIds($ids, 'street_key', $streetKeys);
        $rows = $this->getMany(array_keys($ids));
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * @param array<string, true> $ids
     * @param list<string> $values
     * @return bool true när någon fråga gav fler än CANDIDATE_LIMIT rader (urvalet är då ofullständigt)
     */
    private function indexedIds(array &$ids, string $column, array $values): bool
    {
        $over = false;
        foreach (array_unique($values) as $value) {
            if (trim($value) === '') {
                continue;
            }
            $found = $this->repo()->idsByIndexed($column, $value);
            if (count($found) > self::CANDIDATE_LIMIT) {
                $over = true;
                $found = array_slice($found, 0, self::CANDIDATE_LIMIT);
            }
            foreach ($found as $id) {
                $ids[$id] = true;
            }
        }

        return $over;
    }

    /**
     * Skriver bara nya och ändrade rader. Raderar bara id som saknas mot
     * föregående ögonblicksbild. Tom lista raderar inget. Ingen DELETE NOT IN.
     *
     * @param array<string, array<string, mixed>> $contacts
     */
    public function replaceAll(array $contacts): void
    {
        $this->applyDiff($this->snapshot($this->sqlAll()), $contacts);
    }

    /**
     * @param array<string, string> $before id => hash av kanonisk form (snapshot())
     * @param array<string, array<string, mixed>> $after
     */
    private function applyDiff(array $before, array $after, bool $allowMass = false): void
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $keys = $this->idKeys($after);
        foreach ($keys as $id => $key) {
            $row = $after[$key];
            if (($row['id'] ?? null) !== $id) {
                $row['id'] = $id; // bara den här raden separeras
            }
            if (isset($before[$id]) && $before[$id] === $this->contactHash($row)) {
                continue;
            }
            $this->upsert($id, $row);
        }
        $drop = [];
        foreach ($before as $id => $_hash) {
            if (!isset($keys[$id])) {
                $drop[] = $id;
            }
        }
        if ($drop === []) {
            return;
        }
        if ($keys === [] && !$allowMass) {
            error_log('Kontakter: tom lista, inget raderas (' . count($before) . ' rader).');

            return;
        }
        if (!$allowMass && $this->refuseMassDelete(count($before), count($drop))) {
            return;
        }
        foreach ($drop as $id) {
            $this->deleteContact($id);
        }
    }

    /**
     * Mjuk radering av kända id: raden och adresserna sparas i arkivet (contacts_deleted, deleted_at/deleted_by) och
     * tas sedan ur registret, så de döljs i lista, sök, dubblettkontroll och uppslag. Samma massraderingsskydd som
     * mutate() när $allowMass är falskt. Arkivet måste finnas, annars sker ingen radering.
     *
     * @param list<string> $ids
     * @return list<string> id som arkiverades och togs ur registret
     */
    public function softDelete(array $ids, string $by, string $reason, bool $allowMass = false): array
    {
        $ready = flow_pdo_cache('contacts_deleted_ready');
        if (!isset($ready[$this->pdo])) {
            // Skapas före transaktionen (additivt; ensure hoppar över om en yttre transaktion pågår). Flaggan sätts bara när tabellen finns.
            if (function_exists('flow_ensure_contacts_deleted')) {
                flow_ensure_contacts_deleted($this->pdo, $this->isMysql() ? 'mysql' : 'sqlite');
            }
            try {
                flow_table_probe($this->pdo, 'contacts_deleted');
                $ready[$this->pdo] = true;
            } catch (Throwable) {
                // Tabellen saknas: arkivskrivningen nedan faller och ingenting raderas.
            }
        }
        return flow_pdo_transaction($this->pdo, function () use ($ids, $by, $reason, $allowMass): array {
            if (function_exists('flow_data_write_guard')) {
                flow_data_write_guard();
            }
            $ids = array_values(array_filter(array_map(static fn (mixed $i): string => trim((string) $i), $ids), static fn (string $i): bool => $i !== ''));
            if ($ids === []) {
                return [];
            }
            $rows = $this->repo()->select('contacts', ['id', 'row_json'], 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_values($ids));
            if ($rows === []) {
                return [];
            }
            if (!$allowMass && $this->refuseMassDelete($this->repo()->countContacts(), count($rows))) {
                return [];
            }
            $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
            $done = [];
            foreach ($rows as $dbRow) {
                $id = (string) ($dbRow['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                try {
                    $emails = $this->repo()->selectColumn('contact_emails', 'email', 'contact_id = ?', [$id]);
                } catch (Throwable $e) {
                    if (!function_exists('flow_contact_emails_missing') || !flow_contact_emails_missing($e)) {
                        throw $e;
                    }
                    $emails = [];
                }
                $this->repo()->archiveContact($id, (string) ($dbRow['row_json'] ?? ''), (string) json_encode(array_values($emails), JSON_UNESCAPED_UNICODE), $at, $by, $reason);
                $this->deleteContact($id);
                $done[] = $id;
            }

            return $done;
        });
    }

    /** @return list<array<string, mixed>> Tom när arkivtabellen saknas (äldre schema). */
    public function listDeleted(int $limit = 200): array
    {
        try {
            return $this->repo()->listDeleted($limit);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null Arkivraden för en raderad kontakt, null när den inte finns eller tabellen saknas. */
    public function deletedRow(string $id): ?array
    {
        try {
            return $this->repo()->deletedContact($id);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Ångra en mjuk radering: raden läggs tillbaka som den var (personnumret följer med) och deleted_at nollställs.
     * Finns kontakten redan i registret rörs den inte. False när arkivet inte har någon raderad rad för id.
     */
    public function restoreDeleted(string $id): bool
    {
        return flow_pdo_transaction($this->pdo, function () use ($id): bool {
            if (function_exists('flow_data_write_guard')) {
                flow_data_write_guard();
            }
            $archived = $this->repo()->deletedContact($id);
            if ($archived === null) {
                return false;
            }
            $row = json_decode((string) ($archived['row_json'] ?? ''), true);
            if (!is_array($row)) {
                return false;
            }
            if (!$this->repo()->ownsContact($id)) {
                $row['id'] = $id;
                $this->upsert($id, $row);
            }
            $this->repo()->clearDeleted($id);

            return true;
        });
    }

    /**
     * Ögonblicksbild id => hash av kanonisk form. Håller inga rader, så före-läget kostar bara ett litet tal per kontakt.
     *
     * @param array<string, array<string, mixed>> $contacts
     * @return array<string, string>
     */
    private function snapshot(array $contacts): array
    {
        $out = [];
        foreach ($this->idKeys($contacts) as $id => $key) {
            $row = $contacts[$key];
            if (($row['id'] ?? null) !== $id) {
                $row['id'] = $id;
            }
            $out[$id] = $this->contactHash($row);
        }

        return $out;
    }

    /**
     * Rensat id => nyckel i $contacts (id ur raden, annars nyckeln). Sista raden med samma id vinner, som förut.
     *
     * @param array<string, array<string, mixed>> $contacts
     * @return array<string, int|string>
     */
    private function idKeys(array $contacts): array
    {
        $out = [];
        foreach ($contacts as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = trim((string) ($row['id'] ?? $key));
            if ($cid === '') {
                continue;
            }
            $out[$cid] = $key;
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function contactHash(array $row): string
    {
        return md5($this->canonicalContact($row));
    }

    /** @param array<string, mixed> $row */
    private function canonicalContact(array $row): string
    {
        $this->sortContact($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '';
    }

    /** @param array<string, mixed> $row */
    private function sortContact(array &$row): void
    {
        foreach ($row as &$value) {
            if (is_array($value)) {
                $this->sortContact($value);
            }
        }
        unset($value);
        ksort($row);
    }

    private function refuseMassDelete(int $total, int $drop): bool
    {
        if ($drop <= 0) {
            return false;
        }
        $overCount = $drop > 20;
        $overShare = $total > 0 && ($drop / $total) > 0.05;
        if (!$overCount && !$overShare) {
            return false;
        }
        error_log('Kontakter: radering vägras (' . $drop . ' av ' . $total . ').');

        return true;
    }

    private function deleteContact(string $id): void
    {
        $id = trim($id);
        if ($id === '') {
            return;
        }
        $this->repo()->deleteWhere('contacts', 'id = ?', [$id]);
        if (!function_exists('flow_contact_emails_table_exists') || flow_contact_emails_table_exists($this->pdo)) {
            try {
                $this->repo()->deleteWhere('contact_emails', 'contact_id = ?', [$id]);
            } catch (Throwable $e) {
                if (!function_exists('flow_contact_emails_missing') || !flow_contact_emails_missing($e)) {
                    throw $e;
                }
                if (function_exists('flow_contact_emails_table_exists')) {
                    flow_contact_emails_table_exists($this->pdo, false);
                }
            }
        }
        if (function_exists('flow_contacts_sole_cache_forget')) {
            flow_contacts_sole_cache_forget($id);
        }
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    }

    /** @param array<string, mixed> $row */
    public function upsert(string $id, array $row): void
    {
        if (function_exists('flow_contact_apply_street_letter')) {
            $row = flow_contact_apply_street_letter($row);
        }
        $idx = flow_contact_store_index_fields($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Kunde inte spara kontakten.');
        }
        $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $created = trim((string) ($row['created_at'] ?? '')) ?: $now;
        $updated = trim((string) ($row['updated_at'] ?? '')) ?: $now;
        $list = flow_contact_store_list_fields($row);
        $this->repo()->upsertContact($this->isMysql(), [
            $id,
            $json,
            mb_substr($idx['street_key'], 0, 191),
            mb_substr($idx['postal_code'], 0, 16),
            mb_substr($idx['owner_email'], 0, 191),
            mb_substr($idx['owner_phone'], 0, 32),
            mb_substr($idx['owner_name_fold'], 0, 191),
            $list['company'],
            $list['city_fold'],
            $list['sort_key'],
            $list['sort_city'],
            $created,
            $updated,
        ]);
        flow_contact_emails_sync($this->pdo, $id, $row);
        if (function_exists('flow_contact_secondary_write_columns')) {
            flow_contact_secondary_write_columns($this->pdo, $id, $row);
        }
        if (function_exists('flow_contacts_sole_cache_forget')) {
            flow_contacts_sole_cache_forget($id);
        }
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    }

    /**
     * Chip-räknarna för ett kontor. Samma stämpel (antal + senaste updated_at)
     * gör att filterklicket inte räknar om unionen.
     *
     * @param list<string> $officeArgs
     * @return array{alla:int,adress:int,saknas:int}
     */
    private function officeCounts(string $cacheKey, string $officeSql, array $officeArgs, bool $phpStreet = false): array
    {
        if ($phpStreet) {
            $cacheKey = 'php:' . $cacheKey;
        }
        // Kunderna delar databas och cachefil: kund-id i nyckeln (Flow oförändrad).
        $tenant = flow_tenant_param();
        if ($tenant !== 1) {
            $cacheKey = 't' . $tenant . ':' . $cacheKey;
        }
        $withLinks = str_contains($officeSql, 'reminders')
            || str_contains($officeSql, 'bookings')
            || str_contains($officeSql, 'purchases');
        $stamp = $this->listStamp($withLinks);
        $cached = $this->countsCacheGet($cacheKey, $stamp);
        if (is_array($cached)) {
            $GLOBALS['_FLOW_KONTAKT_COUNT_CACHE'] = (int) ($GLOBALS['_FLOW_KONTAKT_COUNT_CACHE'] ?? 0) + 1;

            return $cached;
        }
        $countsRow = $this->repo()->streetBuckets($officeSql, $officeArgs, $phpStreet);
        $counts = [
            'alla' => (int) ($countsRow['alla'] ?? 0),
            'adress' => (int) ($countsRow['adress'] ?? 0),
            'saknas' => (int) ($countsRow['saknas'] ?? 0),
        ];
        $this->countsCachePut($cacheKey, $stamp, $counts);

        return $counts;
    }

    private function listStamp(bool $withLinks): string
    {
        $parts = [];
        try {
            $contactStamp = $this->repo()->contactsStamp();
        } catch (Throwable) {
            return '';
        }
        if ($contactStamp === null) {
            return '';
        }
        $parts[] = 'contacts:' . $contactStamp['n'] . ':' . $contactStamp['m'];
        // co=alla räknar bara contacts. Kopplade tabeller ändrar inte det talet.
        if (!$withLinks) {
            return implode('|', $parts);
        }
        foreach (['reminders', 'bookings', 'purchases'] as $table) {
            try {
                // Fas 4: en tenant-tabell räknas bara för den aktuella kunden.
                $tenant = in_array($table, FLOW_TENANT_TABLES, true);
                $tSql = 'SELECT COUNT(*) AS n, MAX(updated_at) AS m FROM ' . $table . ($tenant ? ' WHERE tenant_id = ?' : '');
                $row = ($tenant ? flow_tenant_query($this->maint()->pdo(), $tSql) : $this->maint()->query($tSql))->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                return '';
            }
            if (!is_array($row)) {
                return '';
            }
            $parts[] = $table . ':' . (int) ($row['n'] ?? 0) . ':' . (string) ($row['m'] ?? '');
        }

        return implode('|', $parts);
    }

    /** @return array{alla:int,adress:int,saknas:int}|null */
    private function countsCacheGet(string $key, string $stamp): ?array
    {
        if ($stamp === '') {
            return null;
        }
        $bag = $this->countsCacheBag();
        $hit = $bag['rows'][$stamp][$key] ?? null;
        if (is_array($hit)) {
            return $this->countsCacheRow($hit);
        }
        if (!empty($bag['_file'])) {
            return null;
        }
        $file = $this->countsCacheRead();
        foreach ($file as $cachedStamp => $offices) {
            if (!isset($bag['rows'][$cachedStamp]) && is_array($offices)) {
                $bag['rows'][$cachedStamp] = $offices;
            }
        }
        $bag['_file'] = true;
        $GLOBALS['_FLOW_KONTAKT_COUNT_BAG'] = $bag;
        $hit = $bag['rows'][$stamp][$key] ?? null;

        return is_array($hit) ? $this->countsCacheRow($hit) : null;
    }

    /** @param array{alla:int,adress:int,saknas:int} $counts */
    private function countsCachePut(string $key, string $stamp, array $counts): void
    {
        if ($stamp === '') {
            return;
        }
        $bag = $this->countsCacheBag();
        $offices = is_array($bag['rows'][$stamp] ?? null) ? $bag['rows'][$stamp] : [];
        unset($bag['rows'][$stamp]);
        $offices[$key] = $counts;
        $bag['rows'][$stamp] = $offices;
        // shortcut: åtta stämplar i filen, höj om fler kontor växlas mot samma register
        while (count($bag['rows']) > 8) {
            unset($bag['rows'][array_key_first($bag['rows'])]);
        }
        $bag['_file'] = true;
        $GLOBALS['_FLOW_KONTAKT_COUNT_BAG'] = $bag;
        $rows = $bag['rows'];
        @file_put_contents($this->countsCachePath(), json_encode(['rows' => $rows]), LOCK_EX);
    }

    /** @return array{_file?:bool, rows: array<string, array<string, mixed>>} */
    private function countsCacheBag(): array
    {
        $bag = $GLOBALS['_FLOW_KONTAKT_COUNT_BAG'] ?? null;
        if (!is_array($bag) || !is_array($bag['rows'] ?? null)) {
            return ['rows' => []];
        }

        return $bag;
    }

    /** @return array<string, array<string, mixed>> */
    private function countsCacheRead(): array
    {
        $raw = @file_get_contents($this->countsCachePath());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return [];
        }
        // Gammal fil: ett stämpelfack. Den stämpeln får ligga kvar.
        if (isset($data['stamp']) && is_string($data['stamp']) && $data['stamp'] !== '' && is_array($data['rows'] ?? null)) {
            return [$data['stamp'] => $data['rows']];
        }
        $rows = $data['rows'] ?? null;

        return is_array($rows) ? $rows : [];
    }

    /** @param array<string, mixed> $row @return array{alla:int,adress:int,saknas:int} */
    private function countsCacheRow(array $row): array
    {
        return [
            'alla' => (int) ($row['alla'] ?? 0),
            'adress' => (int) ($row['adress'] ?? 0),
            'saknas' => (int) ($row['saknas'] ?? 0),
        ];
    }

    private function countsCachePath(): string
    {
        $id = (string) spl_object_id($this->pdo);
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $row = $this->maint()->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC);
                $id = is_array($row) ? (string) ($row['file'] ?? $id) : $id;
            } else {
                $name = $this->maint()->query('SELECT DATABASE()')->fetchColumn();
                $id = is_string($name) && $name !== '' ? $name : $id;
            }
        } catch (Throwable) {
        }

        return rtrim(sys_get_temp_dir(), '/') . '/flow-kt-counts-' . hash('sha256', $id) . '.json';
    }

    /**
     * Listkolumnerna är fyllda: flaggan ok och ingen rad med list_ready = 0.
     */
    public function listReady(): bool
    {
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        if (!function_exists('flow_settings_value') || flow_settings_value($this->pdo, $driver, 'contacts_list_cols_v1') !== 'ok') {
            return false;
        }

        return !$this->repo()->hasUnlistedRows();
    }

    /** Gammalt inkorgs-id i övrigt, samma träff som flow_kontakt_migrate_already. */
    public function migratedId(string $oldId): ?string
    {
        $oldId = trim($oldId);
        if ($oldId === '') {
            return null;
        }

        return $this->repo()->idByOvrigtNeedle('inkorg ' . $oldId);
    }

    /**
     * @param array{kf?:list<mixed>,ko?:list<mixed>,kv?:list<mixed>,kj?:list<mixed>} $input
     * @return array{sql:string,args:list<mixed>}
     */
    public function contactFilterClause(array $input, string $office = ''): array
    {
        $col = static function (array $input, string $key): array {
            $raw = $input[$key] ?? [];
            if (!is_array($raw)) {
                return [];
            }
            $out = [];
            foreach (array_values($raw) as $value) {
                if (is_array($value)) {
                    continue;
                }
                $out[] = trim((string) $value);
            }

            return $out;
        };

        return $this->repo()->listFilterClause($col($input, 'kf'), $col($input, 'ko'), $col($input, 'kv'), $col($input, 'kj'), $office);
    }

    /**
     * En sida från SQL. Hämtar inte hela registret.
     * $phpStreet räknar adress som trim(street), samma som PHP-listan. Ensam källa behåller street_key.
     *
     * @param array{sql?:string,args?:list<mixed>} $contactFilter
     * @return array{rows: array<string, array<string, mixed>>, total: int, counts: array{alla:int,adress:int,saknas:int}}
     */
    public function page(string $query, string $filter, ?string $office, int $limit, bool $phpStreet = false, array $relationWhere = [], array $contactFilter = []): array
    {
        $driver = $this->isMysql() ? 'mysql' : 'sqlite';
        if (function_exists('flow_settings_value')) {
            flow_settings_value($this->pdo, $driver, 'contacts_list_cols_v1');
        }
        $limit = max(1, $limit);
        $office = function_exists('flow_normalize_company') ? (flow_normalize_company($office) ?? '') : trim((string) $office);
        if (!in_array($filter, ['alla', 'adress', 'saknas'], true)) {
            $filter = 'alla';
        }
        if (function_exists('flow_kontakt_fold_text')) {
            $query = flow_kontakt_fold_text($query);
        }
        $query = trim($query);
        $search = flow_kontakt_search_clause($query);
        if (($search['kind'] ?? '') === 'email'
            && function_exists('flow_contact_emails_table_exists')
            && !flow_contact_emails_table_exists($this->pdo)) {
            $search = flow_kontakt_search_clause($query, false);
        }
        $officeSql = '1 = 1';
        $officeArgs = [];
        if ($office !== '') {
            // OR av egna IN. En UNION i derived bygger hela id-mängden i temptabell.
            if ($this->purchasesOfficeReady()) {
                $officeSql = $this->repo()->officeMemberSql();
                $officeArgs = $this->repo()->officeMemberArgs($office);
            } else {
                $officeSql = '(company = ? OR company = \'\')';
                $officeArgs = [$office];
            }
        }
        $searchSql = $search['sql'];
        $chipSql = match ($filter) {
            'adress' => ' AND ' . $this->repo()->addressFilledSql($phpStreet),
            'saknas' => ' AND ' . $this->repo()->addressEmptySql($phpStreet),
            default => '',
        };
        $searchArgs = $search['args'];
        $counts = $this->officeCounts($office === '' ? '*' : $office, $officeSql, $officeArgs, $phpStreet);
        $where = $officeSql . $chipSql . $searchSql;
        $args = array_merge($officeArgs, $searchArgs);
        // Relationsfiltret (CrmList) påverkar rader och total, aldrig rutorna (counts).
        $relSql = (string) ($relationWhere['sql'] ?? '');
        if ($relSql !== '') {
            $where .= $relSql;
            $args = array_merge($args, array_values((array) ($relationWhere['args'] ?? [])));
        }
        $filterSql = (string) ($contactFilter['sql'] ?? '');
        if ($filterSql !== '') {
            $where .= $filterSql;
            $args = array_merge($args, array_values((array) ($contactFilter['args'] ?? [])));
        }
        // Tom sökning: träffarna är samma tal som chipet.
        // Samma stämpel som chipen: en skrivning som inte rör updated_at syns inte förrän stämpeln ändras.
        $total = $searchSql === '' && $relSql === '' && $filterSql === ''
            ? (int) ($counts[$filter] ?? 0)
            : $this->repo()->countWhere('contacts', $where, $args);
        // N-9: sort_key kodar å/ä/ö som { | } så de hamnar efter z. MySQL:s
        // unicode_ci/swedish_ci sorterar skiljetecken först, så jämför binärt.
        $bin = flow_kontakt_store_sort_collate($this->pdo);
        $rows = [];
        foreach ($this->repo()->selectPage($where, $args, $bin, $limit, $phpStreet) as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (!is_array($decoded) || (string) ($decoded['id'] ?? '') === '') {
                continue;
            }
            $rows[(string) $decoded['id']] = $decoded;
        }

        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    /**
     * Sorterad på namn (owner_name_fold) A–Ö, kund ≥ 2. Samma WHERE som page(), annan ORDER BY.
     *
     * @return array{rows: array<string, array<string, mixed>>, total: int, counts: array{alla:int,adress:int,saknas:int}}
     */
    public function pageByName(string $query, string $filter, ?string $office, int $limit, bool $phpStreet = false, array $relationWhere = [], array $contactFilter = []): array
    {
        $result = $this->page($query, $filter, $office, $limit * 3, $phpStreet, $relationWhere, $contactFilter);
        $rows = $result['rows'];
        $sortKey = static function (array $row): string {
            $name = '';
            foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
                if (is_array($owner)) {
                    $n = trim((string) ($owner['name'] ?? ''));
                    if ($n !== '') { $name = $n; break; }
                }
            }
            if (function_exists('flow_kontakt_sort_key')) {
                return flow_kontakt_sort_key($name !== '' ? $name : "\xff");
            }
            return mb_strtolower($name !== '' ? $name : "\xff", 'UTF-8');
        };
        $keys = [];
        foreach ($rows as $id => $row) {
            $keys[$id] = $sortKey($row);
        }
        uksort($rows, static fn ($a, $b): int => strcmp($keys[$a], $keys[$b]) ?: strcmp((string) $a, (string) $b));
        $rows = array_slice($rows, 0, $limit, true);
        return ['rows' => $rows, 'total' => $result['total'], 'counts' => $result['counts']];
    }

    /**
     * Sorterad på relation: grupperna i CRM_RELATIONS-ordning, inom varje grupp den vanliga adressordningen.
     * Högst en fråga per relation. Fyller $limit grupp för grupp; total är summan av grupptalen.
     *
     * @return array{rows: array<string, array<string, mixed>>, total: int, counts: array{alla:int,adress:int,saknas:int}}
     */
    public function pageByRelation(string $query, string $filter, ?string $office, int $limit, bool $phpStreet, int $tenant, array $contactFilter = []): array
    {
        $limit = max(1, $limit);
        $rows = [];
        $total = 0;
        $counts = ['alla' => 0, 'adress' => 0, 'saknas' => 0];
        foreach (array_keys(CRM_RELATIONS) as $relation) {
            $left = $limit - count($rows);
            $part = $this->page($query, $filter, $office, max(1, $left), $phpStreet, crm_list_where((string) $relation, $tenant), $contactFilter);
            $counts = $part['counts'];
            $total += (int) $part['total'];
            if ($left > 0) {
                $rows += $part['rows'];
            }
        }

        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    public function findByEmail(string $email): array
    {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : trim($email);
        return $this->findColumn('owner_email', $email);
    }

    public function findByPhone(string $phone): array
    {
        $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone($phone) : trim($phone);
        return $this->findColumn('owner_phone', $phone);
    }

    public function findByStreetKey(string $streetKey): array
    {
        return $this->findColumn('street_key', trim($streetKey));
    }

    public function findByPostalCode(string $postal): array
    {
        $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : trim($postal);
        return $this->findColumn('postal_code', $postal);
    }

    public function findByOwnerNameFold(string $fold): array
    {
        return $this->findColumn('owner_name_fold', trim($fold));
    }

    public function count(): int
    {
        return $this->repo()->countContacts();
    }

    public function backup(): string
    {
        $app = function_exists('flow_store') ? flow_store() : null;
        if (!$app instanceof FlowStore || !function_exists('flow_kontakter_backup_snapshot')) {
            return '';
        }
        return flow_kontakter_backup_snapshot($app);
    }

    /** @param list<array<string, mixed>> $rows @return list<string> */
    public function insertMany(array $rows): array
    {
        $saved = $this->mutate(static function (array &$contacts) use ($rows): array {
            $ids = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '' || isset($contacts[$id])) {
                    continue;
                }
                $row['id'] = $id;
                if (function_exists('flow_idnr_normalize_row')) {
                    $row = flow_idnr_normalize_row($row);
                }
                $contacts[$id] = $row;
                $ids[] = $id;
            }
            return $ids;
        });
        return is_array($saved) ? array_values($saved) : [];
    }

    /** @return list<array<string, mixed>> */
    private function findColumn(string $column, string $value): array
    {
        if ($value === '' || !in_array($column, ['owner_email', 'owner_phone', 'street_key', 'postal_code', 'owner_name_fold'], true)) {
            return [];
        }
        return $this->fetchDecodedRows($this->repo()->select('contacts', ['id', 'row_json'], $column . ' = ?', [$value]));
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private function fetchDecodedRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $dbRow) {
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }
}

final class FlowPdoInboxContactStore
{
    public function __construct(private PDO $pdo)
    {
        if (flow_kontakter_page_read()) {
            return;
        }
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_contacts_tables($this->pdo, $driver);
    }

    private function repo(): ContactRepository
    {
        return flow_contacts_repo($this->pdo);
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** @param array<string, mixed> $dbRow @return array<string, mixed>|null */
    private function decodeRow(array $dbRow): ?array
    {
        $data = json_decode((string) ($dbRow['row_json'] ?? ''), true);
        if (!is_array($data)) {
            return null;
        }
        $data['id'] = (string) ($dbRow['id'] ?? ($data['id'] ?? ''));
        return $data;
    }

    /** @return array<string, array<string, mixed>> */
    public function sqlAll(): array
    {
        if (function_exists('flow_inkorg_contacts_marker_present') && flow_inkorg_contacts_marker_present()) {
            return [];
        }
        $rows = $this->repo()->select('inkorg_contacts', ['id', 'row_json'], '', [], 'ORDER BY id');
        $out = [];
        foreach ($rows as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded) && (string) $decoded['id'] !== '') {
                $out[(string) $decoded['id']] = $decoded;
            }
        }
        return $out;
    }

    public function count(): int
    {
        return $this->repo()->countInbox();
    }

    /** @return list<array<string, mixed>> */
    public function findByEmail(string $email): array
    {
        if (function_exists('flow_inkorg_contacts_marker_present') && flow_inkorg_contacts_marker_present()) {
            return [];
        }
        $email = function_exists('flow_norm_email') ? flow_norm_email($email) : strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        return $this->fetchDecodedRows($this->repo()->select('inkorg_contacts', ['id', 'row_json'], 'email = ?', [mb_substr($email, 0, 191)]));
    }

    /** @return list<array<string, mixed>> */
    public function findByMobile(string $mobile): array
    {
        if (function_exists('flow_inkorg_contacts_marker_present') && flow_inkorg_contacts_marker_present()) {
            return [];
        }
        $mobile = trim($mobile);
        if ($mobile === '') {
            return [];
        }
        return $this->fetchDecodedRows($this->repo()->select('inkorg_contacts', ['id', 'row_json'], 'mobile = ?', [mb_substr($mobile, 0, 32)]));
    }

    /** @param callable(?array): array{0:mixed,1:mixed} $fn */
    public function locked(callable $fn): mixed
    {
        return flow_pdo_transaction($this->pdo, function () use ($fn): mixed {
            $contacts = $this->sqlAll();
            if ($contacts === []) {
                flow_inkorg_contacts_sql_empty_log();
            }
            [$out, $new] = $fn(['contacts' => $contacts]);
            if ($new !== null && flow_inkorg_contacts_write_frozen()) {
                return flow_inkorg_contacts_frozen_result($out, $contacts);
            }
            if ($new !== null) {
                $rows = is_array($new) && is_array($new['contacts'] ?? null) ? $new['contacts'] : [];
                $this->replaceAll($rows);
            }

            return $out;
        });
    }

    /**
     * Skriver bara nya och ändrade rader. Raderar bara id som saknas mot
     * föregående ögonblicksbild. Tom lista raderar inget.
     *
     * @param array<string, mixed> $contacts
     */
    public function replaceAll(array $contacts): void
    {
        $this->applyDiff($this->sqlAll(), $contacts);
    }

    /**
     * @param array<string, array<string, mixed>> $before
     * @param array<string, mixed> $after
     */
    private function applyDiff(array $before, array $after): void
    {
        if (function_exists('flow_data_write_guard')) {
            flow_data_write_guard();
        }
        $before = $this->indexContacts($before);
        $next = $this->indexContacts($after);
        foreach ($next as $id => $row) {
            if (isset($before[$id]) && $this->canonicalContact($before[$id]) === $this->canonicalContact($row)) {
                continue;
            }
            $this->upsert($id, $row);
        }
        if ($next === []) {
            if ($before !== []) {
                error_log('Inkorgskontakter: tom lista, inget raderas (' . count($before) . ' rader).');
            }

            return;
        }
        $drop = [];
        foreach ($before as $id => $_row) {
            if (!isset($next[$id])) {
                $drop[] = $id;
            }
        }
        if ($this->refuseMassDelete(count($before), count($drop))) {
            return;
        }
        foreach ($drop as $id) {
            $this->repo()->deleteInbox($id);
        }
    }

    /**
     * @param array<string, mixed> $contacts
     * @return array<string, array<string, mixed>>
     */
    private function indexContacts(array $contacts): array
    {
        $out = [];
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = trim((string) ($row['id'] ?? $id));
            if ($cid === '') {
                $cid = trim((string) $id);
            }
            if ($cid === '') {
                continue;
            }
            $row['id'] = $cid;
            $out[$cid] = $row;
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function canonicalContact(array $row): string
    {
        $this->sortContact($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : '';
    }

    /** @param array<string, mixed> $row */
    private function sortContact(array &$row): void
    {
        foreach ($row as &$value) {
            if (is_array($value)) {
                $this->sortContact($value);
            }
        }
        unset($value);
        ksort($row);
    }

    private function refuseMassDelete(int $total, int $drop): bool
    {
        if ($drop <= 0) {
            return false;
        }
        $overCount = $drop > 20;
        $overShare = $total > 0 && ($drop / $total) > 0.05;
        if (!$overCount && !$overShare) {
            return false;
        }
        error_log('Inkorgskontakter: radering vägras (' . $drop . ' av ' . $total . ').');

        return true;
    }

    /** @param array<string, mixed> $row */
    public function upsert(string $id, array $row): void
    {
        $idx = flow_kontakt_inbox_index_fields($row);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Kunde inte spara kontakten.');
        }
        $updated = trim((string) ($row['updated_at'] ?? ''));
        if ($updated === '') {
            $updated = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        }
        $this->repo()->upsertInbox($this->isMysql(), [$id, $json, $idx['email'], $idx['mobile'], $updated]);
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private function fetchDecodedRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $dbRow) {
            if (!is_array($dbRow)) {
                continue;
            }
            $decoded = $this->decodeRow($dbRow);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }
}

/** N-9: binär ordning på sort_key i MySQL. SQLite jämför redan binärt. */
function flow_kontakt_store_sort_collate(PDO $pdo): string
{
    try {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' COLLATE utf8mb4_bin' : '';
    } catch (Throwable) {
        return '';
    }
}
