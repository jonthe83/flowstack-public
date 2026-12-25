<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/kontakt_ext.php';
require_once __DIR__ . '/kontakt_paste.php';
require_once __DIR__ . '/contact_store.php';
require_once __DIR__ . '/kontakter.php';
require_once __DIR__ . '/kontakter_mailbox.php';
require_once __DIR__ . '/kontakter_set_region.php';

/**
 * kontakter.backfill
 *
 * Bygger kontaktregistret från Fortnox (läsning), inkorg och Graph-brevlådor.
 * Ingen språkmodell. Ingen skrivning till Fortnox. Inget kundmejl eller SMS.
 * Adress bekräftas med cache, postnr↔ort i registret, eller enbart det fria
 * adressuppslaget när kontakter.backfill_lm_address_free är på och taket räcker.
 * Den betalda fastighetsakten används inte.
 *
 * dry=1 är standard. limit/offset och cursor delar upp körningen.
 * Samma adress+ort låses i SQL så parallella källor inte skapar dubbletter.
 */

const FLOW_BACKFILL_LIMIT = 40;
const FLOW_BACKFILL_LIMIT_MAX = 80;
const FLOW_BACKFILL_TEXT = 2000;
const FLOW_BACKFILL_LM_ADDRESS_URL = 'https://api.lantmateriet.se/distribution/produkter/uppslag/adress/v3/fritext';

function flow_kontakter_backfill_authorized(): bool
{
    if (function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }
    return function_exists('flow_hook_scoped_authorized') && flow_hook_scoped_authorized('kontakter.backfill');
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_kontakter_backfill_dispatch(array $input): array
{
    if (!flow_kontakter_backfill_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $action = trim((string) ($input['action'] ?? ''));
    try {
        // Engångsverktygen (backfill-körning, export/import, berikning, kö-drop) är borttagna. Kvar: ångra och de två kontaktåtgärderna.
        if ($action === 'kontakter.backfill_undo') {
            $result = flow_kontakter_backfill_undo($input);
        } elseif ($action === 'kontakter.apply_suggestions') {
            require_once __DIR__ . '/kontakter_apply_suggestions.php';
            $result = flow_kontakter_apply_suggestions($input);
        } elseif ($action === 'kontakter.set_region_bulk') {
            require_once __DIR__ . '/kontakter_set_region.php';
            $result = flow_kontakter_set_region_bulk($input);
        } else {
            $result = ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
        }
    } catch (Throwable $e) {
        unset($e);
        $result = ['ok' => false, 'error' => 'Backfill avbröts.', 'status' => 500];
    }
    $result['status'] = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));
    return flow_kontakter_backfill_public($result);
}

/** @param array<string, mixed> $input */
function flow_kontakter_backfill_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];
    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/** @param array<string, mixed> $input @return array{error:string,companies:list<string>} */
function flow_kontakter_backfill_companies(array $input): array
{
    $raw = $input['company'] ?? $input['bolag'] ?? $input['co'] ?? '';
    if (is_array($raw) || is_object($raw)) {
        return ['error' => 'Bolaget är ogiltigt.', 'companies' => []];
    }
    $text = strtolower(trim((string) $raw));
    $text = strtr($text, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    if ($text === 'all' || $text === 'alla' || $text === 'bada' || $text === 'both') {
        return ['error' => '', 'companies' => flow_company_ids()];
    }
    $office = function_exists('flow_normalize_company') ? flow_normalize_company($text) : (in_array($text, flow_company_ids(), true) ? $text : null);
    if ($office === null) {
        return ['error' => 'Bolaget är ogiltigt.', 'companies' => []];
    }
    return ['error' => '', 'companies' => [$office]];
}

function flow_kontakter_backfill_limit(array $input): int
{
    $limit = array_key_exists('limit', $input) ? (int) $input['limit'] : FLOW_BACKFILL_LIMIT;
    if ($limit < 1) {
        $limit = 1;
    }
    return min(FLOW_BACKFILL_LIMIT_MAX, $limit);
}

function flow_kontakter_backfill_pdo(): ?PDO
{
    if (isset($GLOBALS['_FLOW_BACKFILL_PDO']) && $GLOBALS['_FLOW_BACKFILL_PDO'] instanceof PDO) {
        return $GLOBALS['_FLOW_BACKFILL_PDO'];
    }
    return function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
}

/**
 * kontakter_backfill_queue skapas inte längre; engångsdroppen av tabellen är borttagen. Journalen (ångra, 60 dagars TTL) skapas som förut.
 */
const FLOW_KONTAKTER_BACKFILL_TABLES = ['kontakter_backfill_addr', 'kontakter_backfill_journal', 'kontakter_backfill_cursor', 'kontakter_backfill_applied', 'kontakter_backfill_postnr'];

function flow_kontakter_backfill_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('kontakter_backfill_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    $done[$pdo] = true;
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if (!$mysql) {
        $pdo->exec('PRAGMA busy_timeout = 8000');
    }
    $id = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pk = $mysql ? 'PRIMARY KEY (id)' : '';
    if ($mysql) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_addr (
            tenant_id INT NOT NULL,
            key_hash VARCHAR(64) NOT NULL,
            address_key VARCHAR(191) NOT NULL,
            contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
            PRIMARY KEY (key_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_journal (
            tenant_id INT NOT NULL,
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id VARCHAR(64) NOT NULL,
            op VARCHAR(16) NOT NULL,
            contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
            address_key VARCHAR(191) NOT NULL DEFAULT \'\',
            before_json MEDIUMTEXT NULL,
            after_json MEDIUMTEXT NULL,
            extra_json TEXT NULL,
            PRIMARY KEY (id),
            KEY kontakter_backfill_journal_run (run_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_cursor (
            tenant_id INT NOT NULL,
            source VARCHAR(16) NOT NULL,
            company VARCHAR(16) NOT NULL,
            next_offset INT NOT NULL DEFAULT 0,
            PRIMARY KEY (source, company)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_applied (
            tenant_id INT NOT NULL,
            source VARCHAR(16) NOT NULL,
            source_ref VARCHAR(191) NOT NULL,
            digest CHAR(64) NOT NULL,
            PRIMARY KEY (source, source_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_postnr (
            tenant_id INT NOT NULL,
            postal CHAR(5) NOT NULL,
            city VARCHAR(120) NOT NULL,
            city_fold VARCHAR(120) NOT NULL,
            conflict TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (postal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        flow_ensure_tenant_indexes($pdo, 'mysql', FLOW_KONTAKTER_BACKFILL_TABLES);
        return;
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_addr (
        tenant_id INTEGER NOT NULL,
        key_hash TEXT PRIMARY KEY,
        address_key TEXT NOT NULL,
        contact_id TEXT NOT NULL DEFAULT \'\'
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_journal (
        tenant_id INTEGER NOT NULL,
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id TEXT NOT NULL,
        op TEXT NOT NULL,
        contact_id TEXT NOT NULL DEFAULT \'\',
        address_key TEXT NOT NULL DEFAULT \'\',
        before_json TEXT,
        after_json TEXT,
        extra_json TEXT
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS kontakter_backfill_journal_run ON kontakter_backfill_journal (run_id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_cursor (
        tenant_id INTEGER NOT NULL,
        source TEXT NOT NULL,
        company TEXT NOT NULL,
        next_offset INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (source, company)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_applied (
        tenant_id INTEGER NOT NULL,
        source TEXT NOT NULL,
        source_ref TEXT NOT NULL,
        digest TEXT NOT NULL,
        PRIMARY KEY (source, source_ref)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS kontakter_backfill_postnr (
        tenant_id INTEGER NOT NULL,
        postal TEXT PRIMARY KEY,
        city TEXT NOT NULL,
        city_fold TEXT NOT NULL,
        conflict INTEGER NOT NULL DEFAULT 0
    )');
    flow_ensure_tenant_indexes($pdo, 'sqlite', FLOW_KONTAKTER_BACKFILL_TABLES);
    unset($id, $pk);
}

/** @param list<mixed> $rows @return array{rows:list<array<string,mixed>>,error:string,more:bool} */
function flow_kontakter_backfill_slice(array $rows, string $company, int $offset, int $limit): array
{
    $match = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $co = strtolower(trim((string) ($row['company'] ?? $row['_company'] ?? $row['bolag'] ?? '')));
        $co = strtr($co, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
        if ($co !== '' && $co !== $company && $co !== 'all') {
            continue;
        }
        $match[] = $row;
    }
    $slice = array_slice($match, $offset, $limit);
    return ['rows' => $slice, 'error' => '', 'more' => ($offset + count($slice)) < count($match)];
}

/** @return array{rows:list<array<string,mixed>>,error:string,more:bool} */
function flow_kontakter_backfill_read_mailbox(string $company, int $offset, int $limit): array
{
    $injected = $GLOBALS['_FLOW_BACKFILL_MAILBOX'] ?? null;
    if (is_array($injected)) {
        $errors = is_array($injected['errors'] ?? null) ? $injected['errors'] : [];
        if (isset($errors[$company]) && (string) $errors[$company] !== '') {
            return ['rows' => [], 'error' => (string) $errors[$company], 'more' => false];
        }
        $rows = is_array($injected['rows'] ?? null) ? $injected['rows'] : $injected;
        return flow_kontakter_backfill_slice($rows, $company, $offset, $limit);
    }
    if (!function_exists('flow_graph_api') || !function_exists('flow_graph_mailboxes')) {
        return ['rows' => [], 'error' => 'Brevlådan svarade inte.', 'more' => false];
    }
    $boxes = flow_graph_mailboxes();
    $box = (string) ($boxes[$company] ?? '');
    if ($box === '') {
        return ['rows' => [], 'error' => 'Brevlådan svarade inte.', 'more' => false];
    }
    $path = 'users/' . rawurlencode($box) . "/mailFolders('inbox')/messages?\$select=id,conversationId,subject,receivedDateTime,bodyPreview,from,sender,toRecipients,internetMessageId,internetMessageHeaders,body&\$top=" . (int) $limit . '&$skip=' . (int) $offset;
    $res = flow_graph_api('GET', $path);
    $code = (int) ($res['code'] ?? 0);
    if ($code !== 200) {
        return ['rows' => [], 'error' => 'Brevlådan svarade inte.', 'more' => false];
    }
    $value = is_array($res['body']['value'] ?? null) ? $res['body']['value'] : [];
    $rows = [];
    foreach ($value as $message) {
        if (!is_array($message)) {
            continue;
        }
        $message['company'] = $company;
        $rows[] = $message;
    }
    return ['rows' => $rows, 'error' => '', 'more' => count($rows) === $limit];
}

/** @param array<string, mixed> $row @return array<string, mixed>|null */
function flow_kontakter_backfill_candidate(string $source, string $company, array $row): ?array
{
    if ($source === 'fortnox') {
        $cand = flow_kontakter_backfill_from_fortnox($company, $row);
    } else {
        $cand = flow_kontakter_backfill_from_text($source, $company, $row);
    }
    if ($cand === null) {
        return null;
    }
    $cand['emails'] = array_slice(flow_kontakter_backfill_drop_own_list('email', (array) $cand['emails']), 0, 3);
    $cand['phones'] = array_slice(flow_kontakter_backfill_drop_own_list('phone', (array) $cand['phones']), 0, 2);
    if (flow_kontakter_backfill_is_own_name((string) $cand['name'])) {
        $cand['name'] = '';
    }
    $cand['street'] = flow_norm_street_letter(trim((string) $cand['street']));
    $cand['postal'] = flow_kontakt_postal((string) $cand['postal']);
    $cand['city'] = flow_kontakt_city_name((string) $cand['city']);
    if (function_exists('flow_kontakt_address_placeholder') && flow_kontakt_address_placeholder((string) $cand['street'])) {
        $cand['street'] = '';
    }
    $cand['digest'] = flow_kontakter_backfill_digest($cand);
    $cand['item_id'] = flow_kontakter_backfill_item_id($cand);
    if ($source === 'mailbox') {
        foreach (flow_kontakter_mailbox_meta($row) as $key => $value) {
            $cand[$key] = $value;
        }
    }
    return $cand;
}

/** @param array<string, mixed> $row @return array<string, mixed>|null */
function flow_kontakter_backfill_from_fortnox(string $company, array $row): ?array
{
    $name = trim((string) ($row['Name'] ?? $row['namn'] ?? ''));
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) ($row['Email'] ?? $row['mejl'] ?? '')) : '';
    $phones = [];
    foreach (['Phone1', 'Phone2', 'telefon', 'mobil'] as $key) {
        if (!isset($row[$key])) {
            continue;
        }
        $phone = flow_norm_phone((string) $row[$key]);
        if ($phone !== '' && !in_array($phone, $phones, true)) {
            $phones[] = $phone;
        }
    }
    $street = trim((string) ($row['Address1'] ?? $row['gata'] ?? ''));
    $postal = (string) ($row['ZipCode'] ?? $row['postnr'] ?? '');
    $city = (string) ($row['City'] ?? $row['ort'] ?? '');
    if (strcasecmp($city, 'Sverige') === 0 || strcasecmp($city, 'Sweden') === 0) {
        $city = '';
    }
    $pnr = '';
    $org = trim((string) ($row['OrganisationNumber'] ?? ''));
    if ($org !== '' && function_exists('flow_kontakt_pnr_valid') && flow_kontakt_pnr_valid($org)) {
        $pnr = flow_kontakt_pnr_store($org);
    }
    $ref = trim((string) ($row['CustomerNumber'] ?? $row['id'] ?? ''));
    if ($ref === '') {
        $ref = substr(hash('sha256', $name . '|' . $street . '|' . $postal), 0, 16);
    }
    $reason = flow_kontakter_backfill_clear_reason($name, $street, $postal, $city, '');
    return flow_kontakter_backfill_pack('fortnox', $company, $ref, $name, $email !== '' ? [$email] : [], $phones, $street, $postal, $city, $pnr, $name . "\n" . $street, $reason);
}

/** @param array<string, mixed> $row @return array<string, mixed>|null */
function flow_kontakter_backfill_from_text(string $source, string $company, array $row): ?array
{
    $text = flow_kontakter_backfill_text($row, $source === 'mailbox');
    if (trim($text) === '') {
        return null;
    }
    $preview = function_exists('flow_kontakt_paste_preview') ? flow_kontakt_paste_preview($text) : [];
    $name = trim((string) ($preview['name'] ?? ''));
    $emails = [];
    foreach (['email', 'email2', 'email3'] as $key) {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) ($preview[$key] ?? '')) : '';
        if ($email !== '' && !in_array($email, $emails, true)) {
            $emails[] = $email;
        }
    }
    $phones = [];
    foreach (['phone', 'phone2'] as $key) {
        $phone = flow_norm_phone((string) ($preview[$key] ?? ''));
        if ($phone !== '' && !in_array($phone, $phones, true)) {
            $phones[] = $phone;
        }
    }
    $street = trim((string) ($preview['street'] ?? ''));
    $postal = (string) ($preview['postal_code'] ?? '');
    $city = (string) ($preview['city'] ?? '');
    $notes = is_array($preview['uncertain'] ?? null) ? $preview['uncertain'] : [];
    $note = flow_kontakter_backfill_uncertain_note($notes);
    $reason = $note !== '' ? $note : flow_kontakter_backfill_clear_reason($name, $street, $postal, $city, $text);
    $ref = trim((string) ($row['id'] ?? $row['thread_id'] ?? $row['conversationId'] ?? ''));
    if ($ref === '') {
        $ref = substr(hash('sha256', $text), 0, 16);
    }
    $cap = $source === 'mailbox' ? FLOW_MAILBOX_STORE_CAP : FLOW_BACKFILL_TEXT;
    return flow_kontakter_backfill_pack($source, $company, $ref, $name, $emails, $phones, $street, $postal, $city, '', $text, $reason, $cap);
}

/**
 * @param list<string> $emails
 * @param list<string> $phones
 * @return array<string, mixed>|null
 */
function flow_kontakter_backfill_pack(string $source, string $company, string $ref, string $name, array $emails, array $phones, string $street, string $postal, string $city, string $pnr, string $text, string $reason, int $textCap = FLOW_BACKFILL_TEXT): ?array
{
    $text = trim($text);
    $textCap = max(1, $textCap);
    if (function_exists('mb_substr')) {
        $text = mb_substr($text, 0, $textCap, 'UTF-8');
    } else {
        $text = substr($text, 0, $textCap);
    }
    $empty = $name === '' && $emails === [] && $phones === [] && trim($street) === '' && trim($postal) === '' && trim($city) === '';
    if ($empty && ($reason === '' || $text === '')) {
        return null;
    }
    return [
        'source' => $source,
        'company' => $company,
        'ref' => $ref,
        'name' => $name,
        'emails' => array_values($emails),
        'phones' => array_values($phones),
        'street' => $street,
        'postal' => $postal,
        'city' => $city,
        'pnr' => $pnr,
        'text' => $text,
        'reason' => $reason,
        'clear' => $reason === '',
    ];
}

function flow_kontakter_backfill_clear_reason(string $name, string $street, string $postal, string $city, string $text): string
{
    $streetOk = trim($street) !== '' && preg_match('/\d/u', $street) === 1;
    $postalOk = flow_kontakt_postal($postal) !== '';
    $cityOk = flow_kontakter_backfill_city_ok($city);
    if (!$streetOk || !$postalOk || !$cityOk) {
        return 'oklar_adress';
    }
    if ($name !== '' && !flow_kontakter_backfill_name_clear($name)) {
        return 'oklart_namn';
    }
    if ($text !== '' && preg_match('/\?{2,}|blandad|osäker adress/iu', $text) === 1) {
        return 'blandad_text';
    }
    return '';
}

function flow_kontakter_backfill_name_clear(string $name): bool
{
    $name = trim($name);
    if ($name === '' || str_contains($name, '@') || preg_match('/\d|[\/|]/u', $name) === 1) {
        return false;
    }
    if ((function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > 80) {
        return false;
    }
    $words = preg_split('/\s+/u', $name) ?: [];
    return count($words) >= 2 && count($words) <= 6;
}

function flow_kontakter_backfill_city_ok(string $city): bool
{
    $city = flow_kontakt_city_name($city);
    $letters = preg_replace('/[^\p{L}]+/u', '', $city) ?? '';
    $len = function_exists('mb_strlen') ? mb_strlen($letters, 'UTF-8') : strlen($letters);
    return $len >= 2;
}

/** @param list<string> $notes */
function flow_kontakter_backfill_uncertain_note(array $notes): string
{
    foreach ($notes as $note) {
        $note = (string) $note;
        if (str_contains($note, 'Fler telefon') || str_contains($note, 'Fler e-post')) {
            continue;
        }
        if (str_contains($note, 'Fler adresser')) {
            return 'fler_adresser';
        }
        if (str_contains($note, 'Orten och adressen')) {
            return 'ort_skiljer';
        }
        if ($note !== '') {
            return 'blandad_text';
        }
    }
    return '';
}

/** @param array<string, mixed> $row */
function flow_kontakter_backfill_text(array $row, bool $mailbox = false): string
{
    $chunks = [];
    $messages = is_array($row['messages'] ?? null) ? $row['messages'] : [$row];
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        if (!empty($message['is_note'])) {
            continue;
        }
        $sender = flow_kontakter_mailbox_sender($message);
        $from = $sender['sender_name'];
        $addr = $sender['sender_email'];
        if ($from !== '' && !flow_kontakter_backfill_is_own_name($from) && !flow_kontakter_backfill_is_own_email($addr)) {
            $chunks[] = $from;
        }
        if ($addr !== '' && !flow_kontakter_backfill_is_own_email($addr)) {
            $chunks[] = $addr;
        }
        $to = $message['to'] ?? $message['toRecipients'] ?? '';
        if (is_string($to) && $to !== '' && !flow_kontakter_backfill_is_own_email($to)) {
            $chunks[] = $to;
        }
        if ($mailbox) {
            $body = flow_kontakter_mailbox_body($message, FLOW_MAILBOX_BODY_CAP);
        } else {
            $body = (string) ($message['body_text'] ?? $message['bodyPreview'] ?? '');
            if ($body === '' && is_array($message['body'] ?? null)) {
                $body = (string) ($message['body']['content'] ?? '');
            }
            if ($body === '') {
                $body = (string) ($message['body'] ?? '');
            }
            $body = trim(strip_tags($body));
        }
        if ($body !== '') {
            $chunks[] = $body;
        }
    }
    return trim(implode("\n", $chunks));
}

/** @param list<string> $values @return list<string> */
function flow_kontakter_backfill_drop_own_list(string $kind, array $values): array
{
    $out = [];
    foreach ($values as $value) {
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        $own = $kind === 'email' ? flow_kontakter_backfill_is_own_email($value) : flow_kontakter_backfill_is_own_phone($value);
        if (!$own && !in_array($value, $out, true)) {
            $out[] = $value;
        }
    }
    return $out;
}

function flow_kontakter_backfill_is_own_email(string $email): bool
{
    return function_exists('flow_kontakt_paste_is_own_email') && flow_kontakt_paste_is_own_email($email);
}

function flow_kontakter_backfill_is_own_phone(string $phone): bool
{
    return function_exists('flow_kontakt_paste_is_own_phone') && flow_kontakt_paste_is_own_phone($phone);
}

function flow_kontakter_backfill_is_own_name(string $name): bool
{
    return function_exists('flow_kontakt_paste_is_own_name') && flow_kontakt_paste_is_own_name($name);
}

/** @param array<string, mixed> $cand */
function flow_kontakter_backfill_digest(array $cand): string
{
    $pnr = (string) ($cand['pnr'] ?? '');
    $body = [
        (string) ($cand['source'] ?? ''),
        (string) ($cand['ref'] ?? ''),
        (string) ($cand['name'] ?? ''),
        array_values((array) ($cand['emails'] ?? [])),
        array_values((array) ($cand['phones'] ?? [])),
        (string) ($cand['street'] ?? ''),
        (string) ($cand['postal'] ?? ''),
        (string) ($cand['city'] ?? ''),
        $pnr !== '' ? hash('sha256', $pnr) : '',
    ];
    return hash('sha256', (string) json_encode($body));
}

/** @param array<string, mixed> $cand */
function flow_kontakter_backfill_item_id(array $cand): string
{
    return 'bfq_' . substr(hash('sha256', (string) ($cand['source'] ?? '') . '|' . (string) ($cand['company'] ?? '') . '|' . (string) ($cand['ref'] ?? '')), 0, 20);
}

/** Flyttar påminnelser, bokningar, ordrar och trådar till kontakten som finns kvar (samma mönster som spara.php). */
function flow_kontakter_follow_links(string $from, string $to, string $reason, string $caller): void
{
    if ($from === '' || $to === '' || !function_exists('flow_kontakt_repoint') || !function_exists('flow_kontakt_dedupe_log')) {
        return;
    }
    $store = function_exists('flow_store') ? flow_store() : null;
    $move = static function () use ($store, $from, $to): void {
        flow_kontakt_repoint($store instanceof FlowStore ? $store : null, $from, $to);
    };
    if (function_exists('flow_kontakt_quiet_call')) {
        flow_kontakt_quiet_call($move);
    } else {
        $move();
    }
    flow_kontakt_dedupe_log($from, $to, 'address', $reason, $caller);
}

/** @param array<string, mixed> $cand */
function flow_kontakter_backfill_applied_same(PDO $pdo, array $cand): bool
{
    $tbl = flow_kt_name('kontakter_backfill_applied', $pdo);
    $stmt = flow_tenant_query($pdo, 'SELECT digest FROM ' . $tbl . ' WHERE tenant_id = ? AND source = ? AND source_ref = ?', [(string) $cand['source'], (string) $cand['ref']]);
    $digest = $stmt->fetchColumn();
    return is_string($digest) && $digest === (string) $cand['digest'];
}

/** @param array<string, mixed> $cand */
function flow_kontakter_backfill_applied_put(PDO $pdo, array $cand): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $table = flow_kt_name('kontakter_backfill_applied', $pdo); // _t: nyckel (tenant_id, source, source_ref)
    $insert = 'INSERT INTO ' . $table . ' (tenant_id, source, source_ref, digest) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
    if ($driver === 'mysql') {
        $sql = $insert . ' ON DUPLICATE KEY UPDATE digest = VALUES(digest)';
    } else {
        $sql = $insert . ' ON CONFLICT(' . ($table === 'kontakter_backfill_applied' ? '' : 'tenant_id, ') . 'source, source_ref) DO UPDATE SET digest = excluded.digest';
    }
    $key = ['source' => (string) $cand['source'], 'source_ref' => (string) $cand['ref']];
    flow_tenant_upsert($pdo, $table, $key, $insert, $sql, [(string) $cand['source'], (string) $cand['ref'], (string) $cand['digest']]);
}

/**
 * Bara det fria adressuppslaget. Anropar aldrig search() och aldrig den betalda fastighetsakten.
 *
 * @return array{ok:bool,ambiguous:bool,street:string,postal:string,city:string,error:string}
 */
function flow_kontakter_backfill_lm_address_free_call(string $street, string $postal, string $city, mixed $marked = null): array
{
    $empty = ['ok' => false, 'ambiguous' => false, 'street' => '', 'postal' => '', 'city' => '', 'error' => ''];
    if (!flow_kontakt_lm_enabled()) {
        return $empty;
    }
    if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder($postal, $city, $street, $marked)) {
        return $empty;
    }
    if (function_exists('flow_kontakt_query_region_placeholder') && flow_kontakt_query_region_placeholder(trim($street . ' ' . $postal . ' ' . $city), $marked) !== '') {
        return $empty;
    }
    $GLOBALS['_FLOW_BACKFILL_LM_FREE_CALLS'] = (int) ($GLOBALS['_FLOW_BACKFILL_LM_FREE_CALLS'] ?? 0) + 1;
    $fn = $GLOBALS['_FLOW_BACKFILL_LM_ADDRESS_FREE_FN'] ?? null;
    if (is_callable($fn)) {
        $custom = $fn($street, $postal, $city);
        return is_array($custom) ? $custom + $empty : $empty;
    }
    $query = trim($street . ' ' . flow_kontakt_postal($postal) . ' ' . $city);
    if ($query === '') {
        return $empty;
    }
    if (!function_exists('flow_lm_free_auth_header')) {
        require_once __DIR__ . '/lm_paid.php';
    }
    $auth = function_exists('flow_lm_free_auth') ? flow_lm_free_auth() : ['header' => '', 'source' => 'none'];
    if (($auth['source'] ?? '') !== 'file') {
        $token = flow_kontakter_backfill_lm_token();
        $auth = [
            'header' => $token !== '' ? 'Authorization: Bearer ' . $token : '',
            'source' => $token !== '' ? 'company_oauth' : 'none',
        ];
    }
    $header = (string) ($auth['header'] ?? '');
    if ($header === '') {
        $empty['error'] = 'lm_auth_saknas';
        return $empty;
    }
    $params = [
        'adress' => $query,
        'maxHits' => 8,
        'splitAdress' => 'true',
    ];
    $url = FLOW_BACKFILL_LM_ADDRESS_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    if (!str_starts_with($url, FLOW_BACKFILL_LM_ADDRESS_URL . '?')) {
        $GLOBALS['_FLOW_BACKFILL_PAID_REACHED'] = true;
        return $empty;
    }
    $token = str_starts_with($header, 'Authorization: Bearer ') ? trim(substr($header, 22)) : '';
    $exchange = flow_kontakter_backfill_lm_http($url, $token, $header);
    if (($exchange['error'] ?? '') !== '') {
        $empty['error'] = (string) $exchange['error'];
        return $empty;
    }
    if (!is_array($exchange['body'] ?? null)) {
        $empty['error'] = 'lm_http_0';
        return $empty;
    }
    $matched = flow_kontakter_backfill_lm_free_match($exchange['body'], $street, $postal, $city);
    $matched['error'] = '';

    return $matched;
}

function flow_kontakter_backfill_lm_token(): string
{
    if (!function_exists('flow_lm_company_bearer')) {
        require_once __DIR__ . '/lm_paid.php';
    }

    return function_exists('flow_lm_company_bearer') ? flow_lm_company_bearer() : '';
}

/**
 * @return array{status:int,error:string,body:array<mixed>|null}
 */
function flow_kontakter_backfill_lm_http(string $url, string $token, string $header = ''): array
{
    $fail = static function (int $status): array {
        return ['status' => $status, 'error' => 'lm_http_' . ($status > 0 ? (string) $status : '0'), 'body' => null];
    };
    $http = $GLOBALS['_FLOW_BACKFILL_LM_HTTP'] ?? null;
    if (is_callable($http)) {
        $payload = $http($url, $token);
        if (!is_array($payload)) {
            return $fail(0);
        }
        if (array_key_exists('http_status', $payload)) {
            $status = (int) $payload['http_status'];
            $body = $payload['body'] ?? null;
            if ($status >= 400 || $status <= 0) {
                return $fail($status);
            }

            return ['status' => $status, 'error' => '', 'body' => is_array($body) ? $body : null];
        }

        return ['status' => 200, 'error' => '', 'body' => $payload];
    }
    if (preg_match('#^https://api\.lantmateriet\.se/distribution/produkter/uppslag/adress/v3/fritext\?#', $url) !== 1) {
        $GLOBALS['_FLOW_BACKFILL_PAID_REACHED'] = true;
        return $fail(0);
    }
    if ($header === '') {
        $header = 'Authorization: Bearer ' . $token;
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 8,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: FLOW-Adress\r\n" . $header . "\r\n",
        ],
    ]);
    $fetch = static function () use ($url, $ctx): array {
        if (function_exists('flow_isolation_active') && flow_isolation_active()) {
            $raw = function_exists('flow_isolation_http_get')
                ? flow_isolation_http_get($url, false, $ctx, 'lantmateriet')
                : false;

            return ['status' => 0, 'body' => is_string($raw) ? $raw : ''];
        }
        $saw = null;
        $hdrs = null;
        $raw = flow_isolation_http_get($url, false, $ctx, 'lantmateriet', $saw, $hdrs);
        $status = function_exists('flow_lm_http_status')
            ? flow_lm_http_status(is_array($hdrs ?? null) ? $hdrs : [])
            : 0;

        return ['status' => $status, 'body' => is_string($raw) ? $raw : ''];
    };
    if (function_exists('flow_integration_run') && function_exists('flow_isolation_http_get')) {
        $got = flow_integration_run('lantmateriet', 'backfill-free', $url, $fetch, ['status' => 0, 'body' => '']);
    } else {
        $got = $fetch();
    }
    $status = is_array($got) ? (int) ($got['status'] ?? 0) : 0;
    $raw = is_array($got) ? (string) ($got['body'] ?? '') : '';
    if ($status >= 400 || $status <= 0 || !is_string($raw) || $raw === '') {
        return $fail($status);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return $fail($status > 0 ? $status : 0);
    }

    return ['status' => $status, 'error' => '', 'body' => $data];
}

/**
 * @param array<string, mixed> $payload
 * @return array{ok:bool,ambiguous:bool,street:string,postal:string,city:string}
 */
function flow_kontakter_backfill_lm_free_match(array $payload, string $street, string $postal, string $city): array
{
    $empty = ['ok' => false, 'ambiguous' => false, 'street' => $street, 'postal' => $postal, 'city' => $city];
    if (array_key_exists('ok', $payload) && !isset($payload['features']) && !array_is_list($payload)) {
        return [
            'ok' => !empty($payload['ok']),
            'ambiguous' => !empty($payload['ambiguous']),
            'street' => (string) ($payload['street'] ?? $street),
            'postal' => (string) ($payload['postal'] ?? $postal),
            'city' => (string) ($payload['city'] ?? $city),
        ];
    }
    $hits = flow_kontakter_backfill_lm_free_hits($payload);
    $wantPostal = flow_kontakt_postal($postal);
    $wantCity = flow_kontakter_backfill_city_fold($city);
    $want = flow_kontakter_backfill_lm_number_letter($street);
    $matched = [];
    foreach ($hits as $hit) {
        if ($wantPostal !== '' && $hit['postal'] !== '' && $hit['postal'] !== $wantPostal) {
            continue;
        }
        if ($wantCity !== '' && $hit['city'] !== '' && $hit['city'] !== $wantCity) {
            continue;
        }
        if ($want['number'] !== '' && $hit['number'] !== '' && $hit['number'] !== $want['number']) {
            continue;
        }
        if ($want['letter'] !== $hit['letter']) {
            continue;
        }
        $matched[$hit['number'] . '|' . $hit['letter'] . '|' . $hit['postal'] . '|' . $hit['city']] = $hit;
    }
    if (count($matched) === 1) {
        $hit = array_values($matched)[0];
        $built = trim($hit['street'] . ' ' . $hit['number'] . $hit['letter']);
        return [
            'ok' => true,
            'ambiguous' => false,
            'street' => $built !== '' ? $built : $street,
            'postal' => $hit['postal'] !== '' ? $hit['postal'] : $postal,
            'city' => $hit['city_name'] !== '' ? $hit['city_name'] : $city,
        ];
    }
    if (count($matched) > 1) {
        $empty['ambiguous'] = true;
    }
    return $empty;
}

/** @return array{number:string,letter:string} */
function flow_kontakter_backfill_lm_number_letter(string $street): array
{
    if (function_exists('flow_lm_free_parse_label')) {
        $parsed = flow_lm_free_parse_label($street);
        return ['number' => $parsed['number'], 'letter' => $parsed['letter']];
    }
    if (preg_match('/(\d+)\s*([A-Za-zÅÄÖåäö]{0,2})\s*$/u', trim($street), $m) === 1) {
        $letter = function_exists('mb_strtoupper') ? mb_strtoupper($m[2], 'UTF-8') : strtoupper($m[2]);
        return ['number' => $m[1], 'letter' => $letter];
    }

    return ['number' => '', 'letter' => ''];
}

/** @param array<string, mixed> $payload @return list<array{street:string,number:string,letter:string,postal:string,city:string,city_name:string}> */
function flow_kontakter_backfill_lm_free_hits(array $payload): array
{
    if (isset($payload['features']) && is_array($payload['features'])) {
        $rows = $payload['features'];
    } elseif (isset($payload['hits']) && is_array($payload['hits'])) {
        $rows = $payload['hits'];
    } elseif (array_is_list($payload)) {
        $rows = $payload;
    } else {
        $rows = [$payload];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $props = is_array($row['properties'] ?? null) ? $row['properties'] : $row;
        $adress = $props['adress'] ?? $props['address'] ?? null;
        $streetName = '';
        $number = '';
        $letter = '';
        $postal = '';
        $cityName = '';
        if (is_array($adress)) {
            $streetName = trim((string) ($adress['adressomrade'] ?? ''));
            $number = trim((string) ($adress['adressplatsnummer'] ?? ''));
            $letter = trim((string) ($adress['bokstavstillagg'] ?? ''));
            $postal = flow_kontakt_postal((string) ($adress['postnummer'] ?? ''));
            $cityName = trim((string) ($adress['postort'] ?? ''));
            if ($cityName === '') {
                $cityName = trim((string) ($adress['kommun'] ?? ''));
            }
        } else {
            $postal = flow_kontakt_postal((string) ($props['postnummer'] ?? $props['postnr'] ?? $props['zip'] ?? ''));
            $cityName = trim((string) ($props['postort'] ?? $props['ort'] ?? $props['city'] ?? ''));
            $number = trim((string) ($props['adressplatsnummer'] ?? ''));
            $letter = trim((string) ($props['bokstavstillagg'] ?? ''));
            $line = is_string($adress) ? trim($adress) : '';
            if ($line !== '' && function_exists('flow_lm_free_parse_label')) {
                $parsed = flow_lm_free_parse_label($line);
                if ($number === '') {
                    $number = $parsed['number'];
                }
                if ($letter === '') {
                    $letter = $parsed['letter'];
                }
                if ($postal === '') {
                    $postal = $parsed['postal'];
                }
                if ($cityName === '') {
                    $cityName = $parsed['city'];
                }
                if ($streetName === '') {
                    $streetName = $parsed['street'];
                }
            } elseif ($number === '' && $line !== '' && preg_match('/(\d+)/u', $line, $m) === 1) {
                $number = $m[1];
            }
        }
        $letter = $letter === '' ? '' : (function_exists('mb_strtoupper') ? mb_strtoupper($letter, 'UTF-8') : strtoupper($letter));
        if ($postal === '' && $cityName === '' && $number === '') {
            continue;
        }
        $out[] = [
            'street' => $streetName,
            'number' => $number,
            'letter' => $letter,
            'postal' => $postal,
            'city' => flow_kontakter_backfill_city_fold($cityName),
            'city_name' => function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($cityName) : $cityName,
        ];
    }

    return $out;
}

function flow_kontakter_backfill_city_fold(string $city): string
{
    $city = flow_kontakt_city_name($city);
    if (function_exists('flow_kontakt_fold_text')) {
        return flow_kontakt_fold_text($city);
    }
    return function_exists('flow_norm_fold') ? flow_norm_fold($city) : strtolower($city);
}

/** @return array<string, array{city:string,fold:string,conflict:bool}> */
function flow_kontakter_backfill_postnr_map(PDO $pdo): array
{
    $map = [];
    try {
        $tbl = flow_kt_name('kontakter_backfill_postnr', $pdo);
        foreach (flow_tenant_query($pdo, 'SELECT postal, city, city_fold, conflict FROM ' . $tbl . ' WHERE tenant_id = ?') as $row) {
            if (!is_array($row)) {
                continue;
            }
            $map[(string) $row['postal']] = [
                'city' => (string) $row['city'],
                'fold' => (string) $row['city_fold'],
                'conflict' => !empty($row['conflict']),
            ];
        }
    } catch (Throwable) {
    }
    try {
        if (!function_exists('flow_contacts_repo')) {
            require_once __DIR__ . '/contacts/ContactRepository.php';
        }
        foreach (flow_contacts_repo($pdo)->select('contacts', ['postal_code', 'city'], "postal_code <> ''", [], 'LIMIT 5000') as $row) {
            if (!is_array($row)) {
                continue;
            }
            flow_kontakter_backfill_remember_postnr($pdo, $map, (string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), true);
        }
    } catch (Throwable) {
    }
    return $map;
}

/** @param array<string, array{city:string,fold:string,conflict:bool}> $map */
function flow_kontakter_backfill_remember_postnr(PDO $pdo, array &$map, string $postal, string $city, bool $memoryOnly): void
{
    $postal = flow_kontakt_postal($postal);
    $city = flow_kontakt_city_name($city);
    $fold = flow_kontakter_backfill_city_fold($city);
    if ($postal === '' || $fold === '') {
        return;
    }
    if (!isset($map[$postal])) {
        $map[$postal] = ['city' => $city, 'fold' => $fold, 'conflict' => false];
        if (!$memoryOnly) {
            flow_kontakter_backfill_postnr_save($pdo, $postal, $city, $fold, false);
        }
        return;
    }
    if ($map[$postal]['fold'] !== $fold) {
        $map[$postal]['conflict'] = true;
        if (!$memoryOnly) {
            flow_kontakter_backfill_postnr_save($pdo, $postal, (string) $map[$postal]['city'], (string) $map[$postal]['fold'], true);
        }
    }
}

function flow_kontakter_backfill_postnr_save(PDO $pdo, string $postal, string $city, string $fold, bool $conflict): void
{
    $flag = $conflict ? 1 : 0;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $table = flow_kt_name('kontakter_backfill_postnr', $pdo); // _t: nyckel (tenant_id, postal)
    $insert = 'INSERT INTO ' . $table . ' (tenant_id, postal, city, city_fold, conflict) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)';
    if ($driver === 'mysql') {
        $sql = $insert . '
            ON DUPLICATE KEY UPDATE conflict = GREATEST(conflict, VALUES(conflict))';
    } else {
        $sql = $insert . '
            ON CONFLICT(' . ($table === 'kontakter_backfill_postnr' ? '' : 'tenant_id, ') . 'postal) DO UPDATE SET conflict = MAX(conflict, excluded.conflict)';
    }
    flow_tenant_upsert($pdo, $table, ['postal' => $postal], $insert, $sql, [$postal, $city, $fold, $flag]);
}

/** @return array<string, array<string, mixed>> */
function flow_kontakter_backfill_find_key(PDO $pdo, string $addressKey, string $street, string $city): array
{
    $streetKey = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
    $cityFold = flow_kontakter_backfill_city_fold($city);
    $out = [];
    if ($streetKey !== '' && $cityFold !== '') {
        if (!function_exists('flow_contacts_repo')) {
            require_once __DIR__ . '/contacts/ContactRepository.php';
        }
        $found = flow_contacts_repo($pdo)->select(
            'contacts',
            ['id', 'row_json'],
            'street_key = ? AND city_fold = ?',
            [mb_substr($streetKey, 0, 191), mb_substr($cityFold, 0, 191)]
        );
        foreach ($found as $db) {
            if (!is_array($db)) {
                continue;
            }
            $row = json_decode((string) ($db['row_json'] ?? ''), true);
            if (!is_array($row)) {
                continue;
            }
            $row['id'] = (string) ($row['id'] ?? $db['id'] ?? '');
            if ($row['id'] === '') {
                continue;
            }
            if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
                continue;
            }
            if (flow_contact_address_key((string) ($row['street'] ?? ''), (string) ($row['city'] ?? '')) === $addressKey) {
                $out[$row['id']] = $row;
            }
        }
    }
    $hash = hash('sha256', $addressKey);
    $tbl = flow_kt_name('kontakter_backfill_addr', $pdo);
    $lock = flow_tenant_query($pdo, 'SELECT contact_id FROM ' . $tbl . ' WHERE tenant_id = ? AND key_hash = ?', [$hash]);
    $lockedId = trim((string) $lock->fetchColumn());
    if ($lockedId !== '' && !isset($out[$lockedId])) {
        $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        $row = $store instanceof FlowPdoContactStore ? $store->get($lockedId) : null;
        if (is_array($row)) {
            if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
                return $out;
            }
            $out[$lockedId] = $row;
        }
    }
    return $out;
}

/** @param array<string, array<string, mixed>> $found @return array<string, mixed> */
function flow_kontakter_backfill_master(array $found): array
{
    $best = null;
    $bestScore = -1;
    foreach ($found as $row) {
        $score = flow_kontakter_backfill_score($row);
        $better = $best === null || $score > $bestScore;
        if (!$better && $score === $bestScore && is_array($best)) {
            $better = strcmp((string) ($row['created_at'] ?? ''), (string) ($best['created_at'] ?? '')) < 0;
        }
        if ($better) {
            $best = $row;
            $bestScore = $score;
        }
    }
    return is_array($best) ? $best : [];
}

/** @param array<string, mixed> $row */
function flow_kontakter_backfill_score(array $row): int
{
    $values = flow_kontakter_backfill_values($row);
    $score = 0;
    foreach ($values as $value) {
        if ($value !== '') {
            $score++;
        }
    }
    if (flow_kontakter_backfill_src($row, 'street', (string) ($values['street'] ?? '')) === 'fortnox') {
        $score += 2;
    }
    return $score;
}

/** @param array<string, mixed> $keep @param array<string, mixed> $drop @return array<string, mixed> */
function flow_kontakter_backfill_take_rows(array $keep, array $drop): array
{
    $fake = [
        'source' => flow_kontakter_backfill_src($drop, 'street', (string) (flow_kontakter_backfill_values($drop)['street'] ?? '')) ?: 'inbox',
        'name' => flow_kontakter_backfill_values($drop)['name'],
        'emails' => array_values(array_filter([
            flow_kontakter_backfill_values($drop)['email'],
            flow_kontakter_backfill_values($drop)['email2'],
            flow_kontakter_backfill_values($drop)['email3'],
        ])),
        'phones' => array_values(array_filter([
            flow_kontakter_backfill_values($drop)['phone'],
            flow_kontakter_backfill_values($drop)['phone2'],
        ])),
        'street' => flow_kontakter_backfill_values($drop)['street'],
        'postal' => flow_kontakter_backfill_values($drop)['postal_code'],
        'city' => flow_kontakter_backfill_values($drop)['city'],
        'pnr' => flow_kontakter_backfill_values($drop)['personnummer'],
        'address_ok' => true,
    ];
    if ($fake['source'] === 'manual') {
        $fake['source'] = 'inbox';
    }
    return flow_kontakter_backfill_overlay($keep, $fake, (string) (($drop['identity_source']['street']['run_id'] ?? '') ?: 'merge'))['row'];
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $cand
 * @return array{row:array<string,mixed>,fields:list<string>}
 */
function flow_kontakter_backfill_overlay(array $row, array $cand, string $runId): array
{
    $before = flow_kontakter_backfill_values($row);
    $source = (string) ($cand['mark_source'] ?? $cand['source'] ?? 'inbox');
    $addressOk = !empty($cand['address_ok']);
    $candPlaceholder = flow_adress_region_is_placeholder((string) ($cand['postal'] ?? ''), (string) ($cand['city'] ?? ''), (string) ($cand['street'] ?? ''), $cand);
    if ($addressOk) {
        foreach (['street' => 'street', 'postal_code' => 'postal', 'city' => 'city'] as $field => $from) {
            if ($candPlaceholder && ($field === 'postal_code' || $field === 'city')) {
                continue;
            }
            $incoming = $field === 'postal_code' ? flow_kontakt_postal((string) ($cand[$from] ?? '')) : trim((string) ($cand[$from] ?? ''));
            if ($field === 'street') {
                $incoming = flow_norm_street_letter($incoming);
            }
            if ($field === 'city') {
                $incoming = flow_kontakt_city_name($incoming);
            }
            $row = flow_kontakter_backfill_prefer($row, $field, $incoming, $source, $runId, true);
        }
    }
    $row = flow_kontakter_backfill_prefer($row, 'name', trim((string) ($cand['name'] ?? '')), $source, $runId, false);
    $pnr = trim((string) ($cand['pnr'] ?? ''));
    if ($pnr !== '' && flow_kontakter_backfill_values($row)['personnummer'] === '') {
        $row = flow_kontakter_backfill_put_value($row, 'personnummer', $pnr);
        $row = flow_kontakter_backfill_mark($row, 'personnummer', $pnr, $source, $runId);
    }
    foreach ((array) ($cand['emails'] ?? []) as $email) {
        $row = flow_kontakter_backfill_add_channel($row, 'email', (string) $email, $source, $runId);
    }
    foreach ((array) ($cand['phones'] ?? []) as $phone) {
        $row = flow_kontakter_backfill_add_channel($row, 'phone', (string) $phone, $source, $runId);
    }
    $after = flow_kontakter_backfill_values($row);
    $fields = [];
    foreach ($after as $field => $value) {
        if ($value !== ($before[$field] ?? '')) {
            $fields[] = $field;
        }
    }
    if ($fields !== []) {
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $row['street_key'] = flow_kontakt_street_key((string) ($row['street'] ?? ''));
    }
    return ['row' => $row, 'fields' => $fields];
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_backfill_prefer(array $row, string $field, string $incoming, string $source, string $runId, bool $address): array
{
    $values = flow_kontakter_backfill_values($row);
    $current = $values[$field] ?? '';
    if (in_array($field, ['postal_code', 'city'], true) && flow_adress_region_is_placeholder((string) ($values['postal_code'] ?? ''), (string) ($values['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
        $current = '';
    }
    if ($incoming === '' || $incoming === $current) {
        return $row;
    }
    $curSrc = flow_kontakter_backfill_src($row, $field, $current);
    if ($current !== '' && $curSrc === 'manual') {
        return $row;
    }
    if ($current === '') {
        $row = flow_kontakter_backfill_put_value($row, $field, $incoming);
        return flow_kontakter_backfill_mark($row, $field, $incoming, $source, $runId);
    }
    if (!$address && $field === 'name') {
        $newWords = count(preg_split('/\s+/u', $incoming) ?: []);
        $oldWords = count(preg_split('/\s+/u', $current) ?: []);
        if ($newWords > $oldWords && flow_kontakter_backfill_rank($source) >= flow_kontakter_backfill_rank($curSrc)) {
            $row = flow_kontakter_backfill_put_value($row, $field, $incoming);
            return flow_kontakter_backfill_mark($row, $field, $incoming, $source, $runId);
        }
        return $row;
    }
    if ($address && $source === 'fortnox' && $curSrc !== 'fortnox') {
        $row = flow_kontakter_backfill_put_value($row, $field, $incoming);
        return flow_kontakter_backfill_mark($row, $field, $incoming, $source, $runId);
    }
    if ($address && $field === 'street' && $source === 'fortnox' && strlen($incoming) > strlen($current)) {
        $row = flow_kontakter_backfill_put_value($row, $field, $incoming);
        return flow_kontakter_backfill_mark($row, $field, $incoming, $source, $runId);
    }
    return $row;
}

function flow_kontakter_backfill_rank(string $source): int
{
    return match ($source) {
        'fortnox' => 3,
        'import' => 2,
        'inbox' => 2,
        'mailbox' => 1,
        default => 0,
    };
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_backfill_add_channel(array $row, string $kind, string $incoming, string $source, string $runId): array
{
    $incoming = $kind === 'email' ? flow_kontakt_email($incoming) : flow_norm_phone($incoming);
    if ($incoming === '') {
        return $row;
    }
    $values = flow_kontakter_backfill_values($row);
    $slots = $kind === 'email' ? ['email', 'email2', 'email3'] : ['phone', 'phone2'];
    foreach ($slots as $slot) {
        if (($values[$slot] ?? '') === $incoming) {
            return $row;
        }
    }
    foreach ($slots as $slot) {
        if (($values[$slot] ?? '') === '') {
            $row = flow_kontakter_backfill_put_value($row, $slot, $incoming);
            return flow_kontakter_backfill_mark($row, $slot, $incoming, $source, $runId);
        }
    }
    return $row;
}

/** @param array<string, mixed> $row @return array<string, string> */
function flow_kontakter_backfill_values(array $row): array
{
    $owners = is_array($row['owners'] ?? null) ? array_values($row['owners']) : [];
    $slot = 0;
    foreach ($owners as $i => $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            $slot = $i;
            break;
        }
    }
    $owner = is_array($owners[$slot] ?? null) ? $owners[$slot] : [];
    return [
        'name' => trim((string) ($owner['name'] ?? '')),
        'personnummer' => trim((string) ($owner['personnummer'] ?? '')),
        'email' => flow_kontakt_email((string) ($owner['email'] ?? '')),
        'email2' => flow_kontakt_email((string) ($row['email2'] ?? '')),
        'email3' => flow_kontakt_email((string) ($row['email3'] ?? '')),
        'phone' => flow_norm_phone((string) ($owner['phone'] ?? '')),
        'phone2' => flow_norm_phone((string) ($row['phone2'] ?? '')),
        'street' => trim((string) ($row['street'] ?? '')),
        'postal_code' => flow_kontakt_postal((string) ($row['postal_code'] ?? '')),
        'city' => trim((string) ($row['city'] ?? '')),
    ];
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_backfill_put_value(array $row, string $field, string $value): array
{
    if (in_array($field, ['email2', 'email3', 'phone2', 'street', 'postal_code', 'city'], true)) {
        $row[$field] = $value;
        if ($field === 'street') {
            $row['street_key'] = flow_kontakt_street_key($value);
        }
        return $row;
    }
    $owners = is_array($row['owners'] ?? null) ? array_values($row['owners']) : [];
    if ($owners === [] || !is_array($owners[0])) {
        $owners = [['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => '']];
    }
    $slot = 0;
    foreach ($owners as $i => $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            $slot = $i;
            break;
        }
    }
    $map = ['name' => 'name', 'personnummer' => 'personnummer', 'email' => 'email', 'phone' => 'phone'];
    $owners[$slot][$map[$field]] = $value;
    $row['owners'] = $owners;
    return $row;
}

/** @param array<string, mixed> $row */
function flow_kontakter_backfill_src(array $row, string $field, string $value): string
{
    if ($value === '') {
        return '';
    }
    $mark = is_array($row['identity_source'] ?? null) ? ($row['identity_source'][$field] ?? null) : null;
    if (!is_array($mark)) {
        return 'manual';
    }
    $src = (string) ($mark['src'] ?? '');
    if (!in_array($src, ['fortnox', 'inbox', 'mailbox', 'import'], true)) {
        return 'manual';
    }
    if ((string) ($mark['value'] ?? '') !== flow_kontakter_backfill_mark_value($field, $value)) {
        return 'manual';
    }
    return $src;
}

function flow_kontakter_backfill_mark_value(string $field, string $value): string
{
    if ($field === 'personnummer') {
        return $value === '' ? '' : hash('sha256', $value);
    }
    if ($field === 'street') {
        return function_exists('flow_contact_address_part') ? flow_contact_address_part($value, true) : strtolower(trim($value));
    }
    if ($field === 'city') {
        return function_exists('flow_contact_address_part') ? flow_contact_address_part($value, false) : strtolower(trim($value));
    }
    if ($field === 'postal_code') {
        return flow_kontakt_postal($value);
    }
    if ($field === 'email' || $field === 'email2' || $field === 'email3') {
        return flow_kontakt_email($value);
    }
    if ($field === 'phone' || $field === 'phone2') {
        return flow_norm_phone($value);
    }
    return trim($value);
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_backfill_mark(array $row, string $field, string $value, string $source, string $runId): array
{
    $marks = is_array($row['identity_source'] ?? null) ? $row['identity_source'] : [];
    $marks[$field] = [
        'src' => $source,
        'value' => flow_kontakter_backfill_mark_value($field, $value),
        'run_id' => $runId,
    ];
    $row['identity_source'] = $marks;
    return $row;
}

/** @param array<string, mixed> $row */
function flow_kontakter_backfill_save(PDO $pdo, array $row): void
{
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$store instanceof FlowPdoContactStore) {
        throw new RuntimeException('Ingen lagring.');
    }
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '') {
        throw new RuntimeException('Kontakt saknar id.');
    }
    $row['id'] = $id;
    if (function_exists('flow_idnr_normalize_row')) {
        $row = flow_idnr_normalize_row($row);
    }
    $store->upsert($id, $row);
    unset($pdo);
}

function flow_kontakter_backfill_delete(PDO $pdo, string $id): void
{
    $id = trim($id);
    if ($id === '') {
        return;
    }
    if (!function_exists('flow_contacts_repo')) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    $repo = flow_contacts_repo($pdo);
    $repo->deleteWhere('contacts', 'id = ?', [$id]);
    if (function_exists('flow_kontakter_generation_bump')) {
        flow_kontakter_generation_bump();
    }
    try {
        $repo->deleteWhere('contact_emails', 'contact_id = ?', [$id]);
        if (function_exists('flow_kontakter_generation_bump')) {
            flow_kontakter_generation_bump();
        }
    } catch (Throwable $e) {
        // Annars rullar transaktionen tillbaka i stället för att lämna en hängande e-postrad.
        if (!function_exists('flow_contact_emails_missing') || !flow_contact_emails_missing($e)) {
            throw $e;
        }
    }
}

/** @param callable(PDO): mixed $fn */
function flow_kontakter_backfill_tx(PDO $pdo, callable $fn): mixed
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver !== 'mysql') {
        $pdo->exec('PRAGMA busy_timeout = 8000');
    }
    $own = !$pdo->inTransaction();
    if ($own) {
        if ($driver === 'mysql') {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('BEGIN IMMEDIATE');
        }
    }
    try {
        $out = $fn($pdo);
        if ($own) {
            if ($driver === 'mysql') {
                $pdo->commit();
            } else {
                $pdo->exec('COMMIT');
            }
        }
        return $out;
    } catch (Throwable $e) {
        if ($own) {
            if ($driver === 'mysql') {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable) {
                }
            }
        }
        throw $e;
    }
}

/** @param array<string, mixed>|null $before @param array<string, mixed>|null $after @param array<string, mixed>|null $extra */
function flow_kontakter_backfill_journal(PDO $pdo, string $runId, string $op, string $contactId, string $addressKey, ?array $before, ?array $after, ?array $extra): void
{
    if ($runId === '') {
        return;
    }
    $pdo->prepare('INSERT INTO kontakter_backfill_journal (tenant_id, run_id, op, contact_id, address_key, before_json, after_json, extra_json) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?)')->execute([
        $runId,
        $op,
        $contactId,
        mb_substr($addressKey, 0, 191),
        $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
        $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
        $extra === null ? null : json_encode($extra, JSON_UNESCAPED_UNICODE),
    ]);
}

function flow_kontakter_backfill_cursor_get(PDO $pdo, string $source, string $company): int
{
    $tbl = flow_kt_name('kontakter_backfill_cursor', $pdo);
    $stmt = flow_tenant_query($pdo, 'SELECT next_offset FROM ' . $tbl . ' WHERE tenant_id = ? AND source = ? AND company = ?', [$source, $company]);
    return max(0, (int) $stmt->fetchColumn());
}

function flow_kontakter_backfill_cursor_put(PDO $pdo, string $source, string $company, int $next): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $table = flow_kt_name('kontakter_backfill_cursor', $pdo); // _t: nyckel (tenant_id, source, company)
    $insert = 'INSERT INTO ' . $table . ' (tenant_id, source, company, next_offset) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
    if ($driver === 'mysql') {
        $sql = $insert . ' ON DUPLICATE KEY UPDATE next_offset = VALUES(next_offset)';
    } else {
        $sql = $insert . ' ON CONFLICT(' . ($table === 'kontakter_backfill_cursor' ? '' : 'tenant_id, ') . 'source, company) DO UPDATE SET next_offset = excluded.next_offset';
    }
    flow_tenant_upsert($pdo, $table, ['source' => $source, 'company' => $company], $insert, $sql, [$source, $company, $next]);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_kontakter_backfill_undo(array $input): array
{
    $runId = trim((string) ($input['run_id'] ?? ''));
    if ($runId === '' || preg_match('/^bfr_[0-9]{14}_[a-f0-9]+$/', $runId) !== 1) {
        return ['ok' => false, 'error' => 'run_id saknas.', 'status' => 400];
    }
    $pdo = flow_kontakter_backfill_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    flow_kontakter_backfill_ensure($pdo);
    $dry = array_key_exists('dry', $input) ? flow_kontakter_backfill_dry($input) : false;
    $undoRun = $runId;
    $stmt = flow_tenant_query($pdo, 'SELECT id, op, contact_id, address_key, before_json, after_json, extra_json FROM kontakter_backfill_journal WHERE tenant_id = ? AND run_id = ? ORDER BY id DESC', [$runId]);
    $rows = $stmt->fetchAll();
    if (!is_array($rows) || $rows === []) {
        return ['ok' => false, 'error' => 'Körningen finns inte.', 'status' => 404];
    }
    $restored = 0;
    $deleted = 0;
    $act = function (PDO $tx) use ($rows, $undoRun, &$restored, &$deleted): void {
        foreach ($rows as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $op = (string) ($entry['op'] ?? '');
            if ($op === 'queue') {
                $extra = json_decode((string) ($entry['extra_json'] ?? ''), true);
                if (is_array($extra)) {
                    flow_kontakter_backfill_undo_queue($tx, $extra);
                }
                continue;
            }
            $id = (string) ($entry['contact_id'] ?? '');
            $before = json_decode((string) ($entry['before_json'] ?? ''), true);
            $after = json_decode((string) ($entry['after_json'] ?? ''), true);
            $before = is_array($before) ? $before : null;
            $after = is_array($after) ? $after : null;
            if ($op === 'delete' && is_array($before)) {
                if (flow_kontakter_backfill_load($tx, $id) === null) {
                    flow_kontakter_backfill_save($tx, $before);
                    $restored++;
                }
            } elseif ($op === 'upsert') {
                $current = flow_kontakter_backfill_load($tx, $id);
                if (!is_array($current) || !is_array($after)) {
                    continue;
                }
                $next = flow_kontakter_backfill_revert($current, $before, $after, $undoRun);
                if ($next === null) {
                    flow_kontakter_backfill_delete($tx, $id);
                    $deleted++;
                } else {
                    flow_kontakter_backfill_save($tx, $next);
                    $restored++;
                }
            }
            flow_kontakter_backfill_addr_sync($tx, (string) ($entry['address_key'] ?? ''));
        }
    };
    if (!$dry) {
        $runIdBound = $runId;
        flow_kontakter_backfill_tx($pdo, function (PDO $tx) use ($act, $runIdBound): void {
            $act($tx);
            $tx->prepare('DELETE FROM kontakter_backfill_journal WHERE tenant_id = ? AND run_id = ?')->execute([flow_tenant_param(), $runIdBound]);
        });
    }
    return ['ok' => true, 'dry' => $dry, 'run_id' => $runId, 'restored' => $restored, 'deleted' => $deleted, 'entries' => count($rows)];
}

/** @param array<string, mixed> $extra */
function flow_kontakter_backfill_undo_queue(PDO $pdo, array $extra): void
{
    $itemId = trim((string) ($extra['item_id'] ?? ''));
    if ($itemId === '') {
        return;
    }
    $before = $extra['before'] ?? null;
    try {
        if ($before === null || $before === '') {
            $pdo->prepare('DELETE FROM kontakter_backfill_queue WHERE tenant_id = ? AND item_id = ?')->execute([flow_tenant_param(), $itemId]);
            return;
        }
        $pdo->prepare('UPDATE kontakter_backfill_queue SET status = ? WHERE tenant_id = ? AND item_id = ?')->execute([(string) $before, flow_tenant_param(), $itemId]);
    } catch (PDOException $e) {
        // Kön är droppad (engångsdroppen). Journalen raderas ändå av undo, och kontakterna återställs av upsert-raderna.
        if (!flow_pdo_is_missing_table($e)) {
            throw $e;
        }
    }
}

/** @return array<string, mixed>|null */
function flow_kontakter_backfill_load(PDO $pdo, string $id): ?array
{
    if (!function_exists('flow_contacts_repo')) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    $loaded = flow_contacts_repo($pdo)->selectColumn('contacts', 'row_json', 'id = ?', [$id]);
    $json = $loaded[0] ?? null;
    if (!is_string($json) || $json === '') {
        return null;
    }
    $row = json_decode($json, true);
    return is_array($row) ? $row : null;
}

/**
 * Tar tillbaka bara fält som den här körningen skrev och som ingen senare körning ändrat.
 *
 * @param array<string, mixed> $current
 * @param array<string, mixed>|null $before
 * @param array<string, mixed> $after
 * @return array<string, mixed>|null
 */
function flow_kontakter_backfill_revert(array $current, ?array $before, array $after, string $runId): ?array
{
    $runId = $runId !== '' ? $runId : (string) (($after['identity_source']['street']['run_id'] ?? '') ?: '');
    $now = flow_kontakter_backfill_values($current);
    $was = $before === null ? array_fill_keys(array_keys($now), '') : flow_kontakter_backfill_values($before);
    $then = flow_kontakter_backfill_values($after);
    foreach ($now as $field => $value) {
        $mark = is_array($current['identity_source'][$field] ?? null) ? $current['identity_source'][$field] : [];
        if ((string) ($mark['run_id'] ?? '') !== $runId && $runId !== '') {
            continue;
        }
        if ((string) ($mark['run_id'] ?? '') === '' && $before !== null) {
            continue;
        }
        if ($value === '' || $value !== ($then[$field] ?? '')) {
            continue;
        }
        $restore = (string) ($was[$field] ?? '');
        $current = flow_kontakter_backfill_put_value($current, $field, $restore);
        $marks = is_array($current['identity_source'] ?? null) ? $current['identity_source'] : [];
        if ($before !== null && is_array($before['identity_source'][$field] ?? null)) {
            $marks[$field] = $before['identity_source'][$field];
        } else {
            unset($marks[$field]);
        }
        $current['identity_source'] = $marks;
    }
    $companyRun = $runId !== '' ? $runId : (string) (($after['identity_source']['company']['run_id'] ?? '') ?: '');
    $companyMark = is_array($current['identity_source']['company'] ?? null) ? $current['identity_source']['company'] : [];
    $curCo = trim((string) ($current['company'] ?? ''));
    $thenCo = trim((string) ($after['company'] ?? ''));
    $wasCo = $before === null ? '' : trim((string) ($before['company'] ?? ''));
    if ($companyRun !== '' && (string) ($companyMark['run_id'] ?? '') === $companyRun && $curCo === $thenCo && $curCo !== $wasCo) {
        if ($wasCo === '') {
            unset($current['company']);
        } else {
            $current['company'] = $wasCo;
        }
        $marks = is_array($current['identity_source'] ?? null) ? $current['identity_source'] : [];
        if ($before !== null && is_array($before['identity_source']['company'] ?? null)) {
            $marks['company'] = $before['identity_source']['company'];
        } else {
            unset($marks['company']);
        }
        $current['identity_source'] = $marks;
    }
    $left = flow_kontakter_backfill_values($current);
    $any = false;
    foreach ($left as $value) {
        if ($value !== '') {
            $any = true;
            break;
        }
    }
    if (!$any && $before === null) {
        return null;
    }
    $current['street_key'] = flow_kontakt_street_key((string) ($current['street'] ?? ''));
    return $current;
}

function flow_kontakter_backfill_addr_sync(PDO $pdo, string $addressKey): void
{
    $addressKey = trim($addressKey);
    if ($addressKey === '') {
        return;
    }
    $hash = hash('sha256', $addressKey);
    $parts = explode('|', $addressKey, 2);
    $found = flow_kontakter_backfill_find_key($pdo, $addressKey, (string) ($parts[0] ?? ''), (string) ($parts[1] ?? ''));
    if ($found === []) {
        $tbl = flow_kt_name('kontakter_backfill_addr', $pdo);
        $del = 'DELETE FROM ' . $tbl . ' WHERE tenant_id = ? AND key_hash = ?';
        $pdo->prepare($del)->execute([flow_tenant_param(), $hash]);
        return;
    }
    $master = flow_kontakter_backfill_master($found);
    $tbl = flow_kt_name('kontakter_backfill_addr', $pdo);
    $upd = 'UPDATE ' . $tbl . ' SET contact_id = ? WHERE tenant_id = ? AND key_hash = ?';
    $pdo->prepare($upd)->execute([(string) ($master['id'] ?? ''), flow_tenant_param(), $hash]);
}

/** @param array<string, mixed> $result @return array<string, mixed> */
function flow_kontakter_backfill_public(array $result): array
{
    $json = json_encode($result, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        return $result;
    }
    $kept = [];
    $json = preg_replace_callback('/kt_[0-9a-f]{8,}/i', static function (array $m) use (&$kept): string {
        $token = '«KTID' . count($kept) . '»';
        $kept[$token] = $m[0];
        return $token;
    }, $json) ?? $json;
    $json = preg_replace('/(?<!\d)(?:\d{6}|\d{8})[-+]?\d{4}(?!\d)/', '[pnr]', $json) ?? $json;
    if ($kept !== []) {
        $json = strtr($json, $kept);
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : $result;
}
