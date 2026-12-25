<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/fullmakt_signed.php';
require_once __DIR__ . '/esign_mail.php';
require_once __DIR__ . '/esign_ext.php';
require_once __DIR__ . '/fullmakt/FullmaktRepository.php';
require_once __DIR__ . '/esign_vyer.php';

/** Största PDF som tas emot i e-signeringen. */
const FLOW_ESIGN_MAX_PDF = 12582912;

function flow_esign_boot_store(): void
{
    $root = dirname(__DIR__);
    require_once $root . '/fullmakt/lib/bootstrap.php';
    require_once $root . '/fullmakt/lib/store.php';
    require_once $root . '/fullmakt/lib/status.php';
    if (function_exists('fullmakt_boot')) {
        fullmakt_boot();
    }
}

/**
 * Kolumnen expires_at är valfri. Äldre tabeller saknar den.
 * Värdet ligger alltid i payload, så en rad utan kolumnen går att läsa.
 * ALTER körs bara när schemat får röras (POST, CLI, tick) — inte på sidvisning.
 */
function flow_esign_ensure_expires_column(?PDO $pdo = null): bool
{
    static $done = false;
    if ($done) {
        return true;
    }
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return false;
    }
    if (!$pdo instanceof PDO) {
        $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    }
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return false;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $table = 'fullmakt_docs';
        $existing = [];
        if ($driver === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM ' . flow_migrate_ident($pdo, $table));
            foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll() : [] as $col) {
                if (is_array($col)) {
                    $existing[] = (string) ($col['Field'] ?? '');
                }
            }
        } else {
            $stmt = $pdo->query('PRAGMA table_info(' . flow_migrate_ident($pdo, $table) . ')');
            foreach ($stmt instanceof PDOStatement ? $stmt->fetchAll() : [] as $col) {
                if (is_array($col)) {
                    $existing[] = (string) ($col['name'] ?? '');
                }
            }
        }
        if (!in_array('token', $existing, true)) {
            return false;
        }
        if (!in_array('expires_at', $existing, true)) {
            $type = $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT';
            $pdo->exec('ALTER TABLE ' . flow_migrate_ident($pdo, $table) . ' ADD COLUMN expires_at ' . $type);
        }
        if (!in_array('last_sent_at', $existing, true)) {
            $type = $driver === 'mysql' ? 'DATETIME NULL' : 'TEXT';
            $pdo->exec('ALTER TABLE ' . flow_migrate_ident($pdo, $table) . ' ADD COLUMN last_sent_at ' . $type);
        }
        if (!in_array('uploaded_by', $existing, true)) {
            $type = $driver === 'mysql' ? 'VARCHAR(191) NULL' : 'TEXT';
            $pdo->exec('ALTER TABLE ' . flow_migrate_ident($pdo, $table) . ' ADD COLUMN uploaded_by ' . $type);
        }
        $done = true;

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_esign_sync_expires_column(string $token, string $iso): void
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '' || !flow_esign_ensure_expires_column()) {
        return;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return;
    }
    $sqlValue = null;
    if (function_exists('fullmakt_parse_time')) {
        $dt = fullmakt_parse_time($iso);
        if ($dt instanceof DateTimeImmutable) {
            $sqlValue = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
    }
    try {
        flow_fullmakt_set_expires($pdo, $token, $sqlValue);
    } catch (Throwable) {
        // Payload är källan. Kolumnen är ett tillägg.
    }
}

/**
 * Uppladdaren i en egen kolumn. Tom sträng på gamla rader betyder «okänd»
 * och de räknas bara under Alla. Payload är källan om kolumnen saknas.
 */
function flow_esign_sync_uploader_column(string $token, string $who): void
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '' || !flow_esign_ensure_expires_column()) {
        return;
    }
    if (function_exists('mb_substr')) {
        $who = mb_substr(trim($who), 0, 191, 'UTF-8');
    } else {
        $who = substr(trim($who), 0, 191);
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return;
    }
    try {
        flow_fullmakt_set_uploader($pdo, $token, $who !== '' ? $who : null);
    } catch (Throwable) {
        // Payload är källan. Kolumnen är ett tillägg.
    }
}

/**
 * Två lås, samma idé som offertköns dry + confirm.
 * 1. Anroparen måste ha satt explicit (admin klickade Skicka).
 * 2. CLI och testläge skickar aldrig, även om explicit är satt.
 * Kontrollen görs två gånger, den andra precis före mejlvägen.
 *
 * @return array{ok:bool,sent:int,would_send:bool,mailed:bool,reason:string}
 */
function flow_esign_mail_blocked(): bool
{
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return true;
    }
    if (!empty($GLOBALS['FLOW_TEST']) || !empty($GLOBALS['FLOW_ESIGN_BLOCK_MAIL'])) {
        return true;
    }
    foreach (['FLOW_TEST', 'FLOW_ESIGN_BLOCK_MAIL', 'FULLMAKT_DISABLE_MAIL'] as $name) {
        if (getenv($name) === '1') {
            return true;
        }
    }

    return false;
}

function flow_esign_deliver(array $doc, bool $explicit): array
{
    $stopped = static function (string $reason, bool $ok = false): array {
        return [
            'ok' => $ok,
            'sent' => 0,
            'would_send' => false,
            'mailed' => false,
            'reason' => $reason,
        ];
    };
    $allow = $explicit && !flow_esign_mail_blocked();
    if (!$allow) {
        return $stopped($explicit ? 'test' : 'not_explicit', $explicit);
    }
    // Samma två lås en gång till, precis innan mejlet lämnar funktionen.
    $allow = $explicit && !flow_esign_mail_blocked();
    if (!$allow) {
        return $stopped('guard');
    }
    flow_esign_mailer();
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '' || !function_exists('fullmakt_sign_url') || !function_exists('fullmakt_send_invite')) {
        return $stopped('url');
    }
    if (!empty($doc['esign_v2'])) {
        $signFile = __DIR__ . '/esign_sign.php';
        if (is_file($signFile)) {
            require_once $signFile;
        }
        if (function_exists('flow_esign_v2_deliver')) {
            return flow_esign_v2_deliver($doc);
        }
    }
    $url = fullmakt_sign_url($token);
    if (function_exists('fullmakt_send_invite_result')) {
        $result = fullmakt_send_invite_result($doc, $url);
        $queued = !empty($result['queued']) || trim((string) ($result['path'] ?? '')) === 'queued';
        $ok = !empty($result['ok']) && !$queued;
        $note = '';
        $queueId = '';
        if ($queued) {
            $at = trim((string) ($result['send_at'] ?? ''));
            $note = $at !== '' ? 'Köad. Mejlet skickas omkring ' . $at . '.' : 'Köad. Mejlet skickas inom några minuter.';
            $queueId = trim((string) ($result['id'] ?? ''));
            if ($queueId === '' && function_exists('fullmakt_mail_last_queue_id')) {
                $queueId = fullmakt_mail_last_queue_id();
            }
        }
        if ($ok && function_exists('flow_esign_event')) {
            flow_esign_event($token, null, 'sent', ['detail' => (string) ($doc['epost'] ?? '')]);
        }

        return [
            'ok' => $ok || $queued,
            'sent' => $ok ? 1 : 0,
            'would_send' => false,
            'mailed' => $ok,
            'queued' => $queued,
            'queue_id' => $queueId,
            'queue_note' => $note,
            'reason' => ($ok || $queued) ? '' : (string) ($result['error'] ?? (function_exists('fullmakt_mail_last_error') ? fullmakt_mail_last_error() : 'mejl')),
        ];
    }
    $ok = fullmakt_send_invite($doc, $url);
    $queued = $ok && function_exists('fullmakt_mail_last_path') && fullmakt_mail_last_path() === 'queued';

    return [
        'ok' => $ok,
        'sent' => $ok ? 1 : 0,
        'would_send' => false,
        'mailed' => $ok && !$queued,
        'queued' => $queued,
        'queue_id' => $queued && function_exists('fullmakt_mail_last_queue_id') ? fullmakt_mail_last_queue_id() : '',
        'reason' => $ok ? '' : (function_exists('fullmakt_mail_last_error') ? fullmakt_mail_last_error() : 'mejl'),
    ];
}

function flow_esign_validate_email(string $email): string
{
    $email = trim($email);
    if ($email === '' || preg_match('/[\r\n\x00]/', $email) === 1) {
        return 'epost';
    }
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return 'epost';
    }
    if (strlen($email) > 120) {
        return 'epost';
    }

    return '';
}

function flow_esign_validate_pdf(string $bytes, string $name): string
{
    if ($bytes === '') {
        return 'saknas';
    }
    if (strlen($bytes) > FLOW_ESIGN_MAX_PDF) {
        return 'storlek';
    }
    if (strncmp($bytes, '%PDF-', 5) !== 0) {
        return 'pdf';
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext !== '' && $ext !== 'pdf') {
        return 'pdf';
    }

    return '';
}

function flow_esign_filename(string $name): string
{
    $base = basename(str_replace('\\', '/', $name));
    $base = preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $base) ?? '';
    $base = trim($base, " .\t");
    if ($base === '') {
        $base = 'dokument.pdf';
    }
    if (!str_ends_with(strtolower($base), '.pdf')) {
        $base .= '.pdf';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($base, 0, 120, 'UTF-8');
    }

    return substr($base, 0, 120);
}

function flow_esign_title_from_filename(string $filename): string
{
    $title = preg_replace('/\.pdf$/i', '', $filename) ?? $filename;
    // Bindestreck behålls (KT-04-utkast-1.pdf → KT-04-utkast-1, #1210); understreck blir mellanslag.
    $title = trim(str_replace('_', ' ', $title));

    return $title !== '' ? $title : 'Dokument';
}

function flow_esign_pdf_pages(string $bytes): int
{
    $n = preg_match_all('/\/Type\s*\/Page(?![A-Za-z])/', $bytes, $m);

    return is_int($n) ? $n : 0;
}

/**
 * @return array{bytes:string,name:string,code:string}
 */
function flow_esign_read_upload(): array
{
    $file = $_FILES['pdf'] ?? null;
    if (!is_array($file)) {
        return ['bytes' => '', 'name' => '', 'code' => 'saknas'];
    }
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['bytes' => '', 'name' => '', 'code' => 'storlek'];
    }
    if ($err === UPLOAD_ERR_NO_FILE) {
        return ['bytes' => '', 'name' => '', 'code' => 'saknas'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['bytes' => '', 'name' => '', 'code' => 'pdf'];
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($size > FLOW_ESIGN_MAX_PDF) {
        return ['bytes' => '', 'name' => (string) ($file['name'] ?? ''), 'code' => 'storlek'];
    }
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['bytes' => '', 'name' => '', 'code' => 'pdf'];
    }
    $bytes = file_get_contents($tmp);
    if (!is_string($bytes)) {
        return ['bytes' => '', 'name' => '', 'code' => 'pdf'];
    }

    return [
        'bytes' => $bytes,
        'name' => flow_esign_filename((string) ($file['name'] ?? '')),
        'code' => '',
    ];
}

function flow_esign_plain(string $value, int $max): string
{
    $value = trim(preg_replace('/\s+/u', ' ', str_replace(["\r", "\n", "\0"], ' ', $value)) ?? '');
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }

    return substr($value, 0, $max);
}

/**
 * @return array<string, mixed>
 */
function flow_esign_create_draft(string $bytes, string $filename, string $email, string $name, string $message): array
{
    flow_esign_boot_store();
    $normFile = __DIR__ . '/esign_pdf_normalize.php';
    if (is_file($normFile)) {
        require_once $normFile;
    }
    $uploadSha = hash('sha256', $bytes);
    $pages = 0;
    if (function_exists('flow_esign_pdf_normalize')) {
        $norm = flow_esign_pdf_normalize($bytes);
        if (empty($norm['ok']) || !is_string($norm['pdf'] ?? null) || $norm['pdf'] === '') {
            throw new FlowEsignPdfException(function_exists('flow_esign_pdf_reject_text') ? flow_esign_pdf_reject_text() : 'pdf');
        }
        $bytes = $norm['pdf'];
        $pages = (int) ($norm['pages'] ?? 0);
    }
    if ($pages < 1) {
        $pages = flow_esign_pdf_pages($bytes);
    }
    $filename = flow_esign_filename($filename);
    $title = flow_esign_title_from_filename($filename);
    $name = flow_esign_plain($name, 120);
    $message = trim($message);
    if (function_exists('mb_substr')) {
        $message = mb_substr($message, 0, 1000, 'UTF-8');
    } else {
        $message = substr($message, 0, 1000);
    }
    $fields = [
        'type' => 'overlay',
        'status' => 'draft',
        'namn' => $name,
        'epost' => $email,
        'invite_epost' => $email,
        'invite_namn' => $name,
        'title' => $title,
        'button' => 'Signera dokumentet',
        'lead' => 'Kontrollera dokumentet och signera.',
        'source_name' => $filename,
        'page_count' => $pages,
        'kundmeddelande' => $message,
        'expires_at' => fullmakt_fresh_expiry(),
        'esign' => true,
        'upload_sha256' => $uploadSha,
        'normalized_sha256' => hash('sha256', $bytes),
    ];
    $doc = fullmakt_create_doc($fields, $bytes);
    flow_esign_sync_expires_column((string) ($doc['token'] ?? ''), (string) ($doc['expires_at'] ?? ''));
    $storeFile = __DIR__ . '/esign_store.php';
    if (is_file($storeFile)) {
        require_once $storeFile;
        if (function_exists('flow_esign_v2_after_create')) {
            $doc = flow_esign_v2_after_create($doc);
        }
    }

    return $doc;
}

/**
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function flow_esign_mark_sent(array $doc): array
{
    flow_esign_boot_store();
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === 'signed') {
        throw new InvalidArgumentException('Dokumentet är redan signerat.');
    }
    if ($status === 'partial') {
        $doc['status'] = 'partial';
    } else {
        $opened = $status === 'opened' || trim((string) ($doc['viewed_at'] ?? '')) !== '';
        $doc['status'] = $opened ? 'opened' : 'pending';
    }
    $expiry = flow_esign_invite_expiry($doc);
    $doc['sent_at'] = fullmakt_status_now()->format(DateTimeInterface::ATOM);
    $doc['expires_at'] = $expiry['at'];
    if ($expiry['days'] !== null) {
        $doc['link_days'] = $expiry['days'];
    }
    unset($doc['expired_at'], $doc['revoked_at'], $doc['replaced_by']);
    foreach (flow_esign_actor_fields('sent_by') as $key => $value) {
        $doc[$key] = $value;
    }
    fullmakt_save_pending($doc);
    flow_esign_sync_expires_column((string) ($doc['token'] ?? ''), (string) $doc['expires_at']);
    try {
        flow_esign_link_replaced($doc);
    } catch (Throwable) {
    }

    return $doc;
}

/**
 * Ny version: samma order och kund, annars samma dokumentnamn och e-post.
 * Skicka igen återanvänder token och träffar inte ett annat dokument.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_link_replaced(array $doc): void
{
    if (flow_esign_doc_is_test($doc) || !flow_esign_is_esign_doc($doc)) {
        return;
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    $newTs = $token === '' ? null : flow_esign_doc_time($doc, ['sent_at', 'created_at']);
    if ($token === '' || $newTs === null) {
        return;
    }
    foreach (flow_esign_docs() as $old) {
        if (!is_array($old) || !flow_esign_is_esign_doc($old) || !flow_esign_can_be_replaced($old)) {
            continue;
        }
        $oldToken = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($old['token'] ?? '')) ?? '';
        if ($oldToken === '' || $oldToken === $token || !flow_esign_same_version($doc, $old)) {
            continue;
        }
        $oldTs = flow_esign_doc_time($old, ['sent_at', 'created_at']);
        if ($oldTs === null || $oldTs > $newTs || (string) ($old['replaced_by'] ?? '') === $token) {
            continue;
        }
        $old['replaced_by'] = $token;
        flow_esign_store_doc($old);
    }
}

function flow_esign_is_esign_doc(array $doc): bool
{
    if (!empty($doc['esign']) || !empty($doc['esign_v2'])) {
        return true;
    }

    return strtolower(trim((string) ($doc['type'] ?? ''))) === 'overlay';
}

function flow_esign_can_be_replaced(array $doc): bool
{
    if (flow_esign_is_deleted($doc)) {
        return false;
    }
    $status = strtolower(trim((string) ($doc['status'] ?? '')));

    return in_array($status, ['pending', 'opened', 'partial', 'revoked', 'expired'], true);
}

/**
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_esign_same_version(array $a, array $b): bool
{
    $keyA = flow_esign_party_key($a);
    $keyB = flow_esign_party_key($b);
    if ($keyA !== '' || $keyB !== '') {
        return $keyA !== '' && $keyA === $keyB;
    }
    $titleA = flow_esign_fold(flow_esign_card_title($a));
    $titleB = flow_esign_fold(flow_esign_card_title($b));
    if ($titleA === '' || $titleA !== $titleB) {
        return false;
    }
    $emailA = strtolower(trim((string) ($a['epost'] ?? $a['invite_epost'] ?? '')));
    $emailB = strtolower(trim((string) ($b['epost'] ?? $b['invite_epost'] ?? '')));

    return $emailA !== '' && $emailA === $emailB;
}

/**
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function flow_esign_mark_revoked(array $doc): array
{
    flow_esign_boot_store();
    if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
        throw new InvalidArgumentException('Ett signerat dokument kan inte återkallas.');
    }
    $doc['status'] = 'revoked';
    $doc['revoked_at'] = fullmakt_status_now()->format(DateTimeInterface::ATOM);
    fullmakt_save_pending($doc);
    $eventFile = __DIR__ . '/esign_events.php';
    if (is_file($eventFile)) {
        require_once $eventFile;
    }
    if (function_exists('flow_esign_event')) {
        flow_esign_event((string) ($doc['token'] ?? ''), null, 'revoked', []);
    }
    $storeFile = __DIR__ . '/esign_store.php';
    if (!function_exists('flow_esign_is_v2') && is_file($storeFile)) {
        require_once $storeFile;
    }
    if (function_exists('flow_esign_is_v2') && flow_esign_is_v2($doc)) {
        $notify = __DIR__ . '/esign_notify.php';
        if (is_file($notify)) {
            require_once $notify;
        }
        if (function_exists('flow_esign_notify_revoked')) {
            try {
                flow_esign_notify_revoked($doc);
            } catch (Throwable) {
            }
        }
    }

    return $doc;
}

/**
 * Giltighet vid utskick. Bara esign_v2. Kundens äldre dokument (krok legacy_doc) behåller fullmakt_fresh_expiry.
 * Tomt giltighet-fält vid omskick behåller ett datum som fortfarande ligger framåt.
 *
 * @param array<string, mixed> $doc
 * @return array{at:string,days:?int}
 */
function flow_esign_invite_expiry(array $doc): array
{
    $storeFile = __DIR__ . '/esign_store.php';
    if (!function_exists('flow_esign_is_v2') && is_file($storeFile)) {
        require_once $storeFile;
    }
    if (!function_exists('flow_esign_is_v2') || !flow_esign_is_v2($doc)) {
        return ['at' => fullmakt_fresh_expiry(), 'days' => null];
    }
    $posted = $_POST['giltighet'] ?? null;
    $raw = is_scalar($posted) ? trim((string) $posted) : '';
    $clock = function_exists('flow_esign_clock')
        ? flow_esign_clock()
        : new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm'));
    if ($raw === '') {
        $existing = trim((string) ($doc['expires_at'] ?? ''));
        $alreadySent = trim((string) ($doc['sent_at'] ?? '')) !== '';
        if ($alreadySent && $existing !== '') {
            try {
                $when = new DateTimeImmutable($existing);
                if ($when > $clock) {
                    return ['at' => $when->format(DateTimeInterface::ATOM), 'days' => null];
                }
            } catch (Throwable) {
            }
        }
        $days = isset($doc['link_days']) && is_numeric($doc['link_days']) ? (int) $doc['link_days'] : 30;
    } else {
        $days = preg_match('/\A[0-9]{1,3}\z/', $raw) === 1 ? (int) $raw : 30;
    }
    if ($days < 1) {
        $days = 1;
    }
    if ($days > 365) {
        $days = 365;
    }

    return ['at' => $clock->modify('+' . $days . ' days')->format(DateTimeInterface::ATOM), 'days' => $days];
}

/**
 * Ett uppslag. Ingen PDF läses.
 *
 * Med $onlyToken läses bara den raden. Posten är exakt den som listan ger för samma token (samma filter och
 * signerad-sammanslagning), och tom lista om token saknas. Utan parameter är beteendet oförändrat.
 * Testdokument (test=1) ingår bara med $withTests = true (E-signering-tavlan och uppslag via public id).
 *
 * @return array<string, array<string, mixed>>
 */
function flow_esign_docs(?string $onlyToken = null, bool $withTests = false): array
{
    $only = null;
    if ($onlyToken !== null) {
        $only = preg_replace('/[^A-Za-z0-9_-]/', '', $onlyToken) ?? '';
        if ($only === '') {
            return [];
        }
    }
    $docs = [];
    $rows = [];
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    $sqlOk = false;
    if ($only !== null && !flow_esign_sql_direct($pdo)) {
        $all = flow_esign_docs(null, $withTests);

        return isset($all[$only]) ? [$only => $all[$only]] : [];
    }
    if ($pdo instanceof PDO && function_exists('flow_migrate_ident')) {
        try {
            $sqlOk = true;
            if (function_exists('fullmakt_sql_import_files')) {
                fullmakt_sql_import_files();
            }
            if ($only === null) {
                $rows = flow_fullmakt_all_rows($pdo);
            } else {
                $one = FullmaktRepository::on($pdo)->selectRowByToken($only);
                $rows = $one === null ? [] : [$one];
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($row['token'] ?? '')) ?? '';
                if ($token === '') {
                    continue;
                }
                $payload = json_decode((string) ($row['payload'] ?? ''), true);
                $doc = is_array($payload) ? $payload : [];
                $doc['token'] = $token;
                $column = trim((string) ($row['status'] ?? ''));
                if ($column !== '') {
                    $doc['status'] = $column;
                }
                if (trim((string) ($doc['created_at'] ?? '')) === '') {
                    $doc['created_at'] = trim((string) ($row['created_at'] ?? ''));
                }
                if (!$withTests && flow_esign_doc_is_test($doc)) {
                    continue;
                }
                $docs[$token] = $doc;
            }
        } catch (Throwable $e) {
            $sqlOk = false;
            $docs = [];
            flow_esign_log_sql($e);
        }
    }
    if ($only !== null && !$sqlOk) {
        $all = flow_esign_docs(null, $withTests);

        return isset($all[$only]) ? [$only => $all[$only]] : [];
    }
    if (!$sqlOk && function_exists('flow_fullmakt_data_root')) {
        $pending = flow_fullmakt_data_root() . '/pending';
        foreach (glob($pending . '/*.json') ?: [] as $file) {
            $doc = flow_esign_doc_from_file((string) $file);
            if ($doc === null) {
                continue;
            }
            $token = (string) $doc['token'];
            if (!isset($docs[$token]) && ($withTests || !flow_esign_doc_is_test($doc))) {
                $docs[$token] = $doc;
            }
        }
    }
    if ($only === null && $sqlOk && flow_esign_sql_direct($pdo)) {
        // SQL på: signerad mängd och testflaggor ur raderna som nyss lästes. Ingen ny läsning av fullmakt_docs.
        [$sqlSigned, $signedTokens] = flow_esign_signed_from_rows($rows);
    } elseif ($only === null) {
        $sqlSigned = function_exists('flow_fullmakt_signed_sql_docs') ? flow_fullmakt_signed_sql_docs() : null;
        $signedTokens = function_exists('flow_fullmakt_signed_tokens') ? flow_fullmakt_signed_tokens() : [];
    } else {
        // Bara den här raden: samma urval som flow_fullmakt_signed_tokens(), utan att läsa alla signerade.
        $payload = flow_esign_only_signed_payload($only, $rows[0] ?? null);
        $sqlSigned = $payload === null ? null : [$only => $payload];
        $signedTokens = $payload === null ? [] : [$only];
    }
    foreach ($signedTokens as $token) {
        $token = (string) $token;
        if ($token === '') {
            continue;
        }
        if (is_array($sqlSigned) && isset($sqlSigned[$token]) && is_array($sqlSigned[$token])) {
            $existing = isset($docs[$token]) && is_array($docs[$token]) ? $docs[$token] : null;
            $signed = flow_esign_doc_from_signed_sql($token, $sqlSigned[$token], $existing);
            if (!$withTests && flow_esign_doc_is_test($signed)) {
                unset($docs[$token]);
                continue;
            }
            $docs[$token] = $signed;
            continue;
        }
        if (isset($docs[$token])) {
            continue;
        }
        if (!function_exists('flow_fullmakt_signed_resolve')) {
            continue;
        }
        $json = flow_fullmakt_signed_resolve($token, 'json');
        if ($json === null) {
            continue;
        }
        $doc = flow_esign_doc_from_file($json);
        if ($doc === null || (!$withTests && flow_esign_doc_is_test($doc))) {
            continue;
        }
        if (trim((string) ($doc['status'] ?? '')) === '') {
            $doc['status'] = 'signed';
        }
        $docs[$token] = $doc;
    }

    return $docs;
}

/**
 * SQL-vägen för uppslag: cutover på och en PDO. Annars läser flow_esign_docs filer (gamla vägen).
 */
function flow_esign_sql_direct(mixed $pdo): bool
{
    // Samma villkor som fullmakt-biblioteket använder, så att find och listan väljer samma spår.
    if (!$pdo instanceof PDO || !function_exists('flow_cutover_sql') || !flow_cutover_sql('fullmakt')) {
        return false;
    }
    if (!function_exists('fullmakt_sql_active')) {
        // Som flow_fullmakt_signed_sql_docs(): läs in biblioteket, annars hamnar find alltid på gamla vägen.
        $root = dirname(__DIR__);
        $boot = $root . '/fullmakt/lib/bootstrap.php';
        $store = $root . '/fullmakt/lib/store.php';
        if (!is_file($boot) || !is_file($store)) {
            return false;
        }
        require_once $boot;
        require_once $store;
    }

    return function_exists('fullmakt_sql_active') && fullmakt_sql_active();
}

/**
 * Signerad payload för en token, med samma urval som flow_fullmakt_signed_tokens(): status signed, läsbar payload
 * och inte testdokument (i payloaden eller i filen). null annars.
 *
 * @param array<string, mixed>|null $row
 * @return array<string, mixed>|null
 */
function flow_esign_only_signed_payload(string $token, ?array $row): ?array
{
    // Samma skiftlägesokänslighet som listans WHERE status = 'signed' i MySQL.
    if ($row === null || strtolower(trim((string) ($row['status'] ?? ''))) !== 'signed') {
        return null;
    }
    $payload = json_decode((string) ($row['payload'] ?? ''), true);
    if (!is_array($payload)) {
        return null;
    }
    // Testflaggan i payloaden och testfilen. Ingen SQL-flagga skickas: den som kortsluter den här kollen
    // är redan payloadens egen flagga, så sqlFlags är alltid tom här.
    if (flow_fullmakt_signed_doc_is_test($payload) || flow_fullmakt_signed_token_is_test($token, [])) {
        return null;
    }

    return $payload;
}

/**
 * Signerad mängd och testflaggor ur rader som redan lästs (samma urval som fullmakt_sql_docs_by_status('signed')
 * och flow_fullmakt_signed_sql_test_flags(), så att de två SQL-frågorna inte behöver köras igen).
 * Samma tokens i samma ordning som flow_fullmakt_signed_tokens() med SQL på. Status jämförs som MySQL:
 * skiftlägesokänsligt, efterföljande mellanslag ignoreras.
 * Obs: testharnessen (SQLite) jämförde tidigare exakt; här emuleras MySQL-beteendet för att matcha produktion.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
 */
function flow_esign_signed_from_rows(array $rows): array
{
    $sqlSigned = [];
    $flags = [];
    foreach ($rows as $row) {
        if (!is_array($row) || strtolower(rtrim((string) ($row['status'] ?? ''), ' ')) !== 'signed') {
            continue;
        }
        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        if (!is_array($payload)) {
            continue;
        }
        $raw = trim((string) ($row['token'] ?? ''));
        if ($raw !== '' && flow_fullmakt_signed_doc_is_test($payload)) {
            $flags[$raw] = true;
        }
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($row['token'] ?? '')) ?? '';
        if ($token !== '') {
            $sqlSigned[$token] = $payload;
        }
    }
    $tokens = [];
    $seen = [];
    foreach ($sqlSigned as $token => $doc) {
        $token = (string) $token;
        if ($token === '' || isset($seen[$token]) || flow_fullmakt_signed_token_is_test($token, $flags)) {
            continue;
        }
        if (flow_fullmakt_signed_doc_is_test($doc)) {
            continue;
        }
        $seen[$token] = true;
        $tokens[] = $token;
    }

    return [$sqlSigned, $tokens];
}

function flow_esign_doc_is_test(array $doc): bool
{
    if (function_exists('fullmakt_doc_is_test')) {
        return fullmakt_doc_is_test($doc);
    }
    $flag = $doc['test'] ?? false;

    return $flag === true || $flag === 1 || $flag === '1';
}

function flow_esign_log_sql(Throwable $e): void
{
    $detail = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
    if (function_exists('mb_substr')) {
        $detail = mb_substr($detail, 0, 180, 'UTF-8');
    } else {
        $detail = substr($detail, 0, 180);
    }
    error_log('esign: fullmakt_docs kunde inte läsas (' . get_class($e) . ')' . ($detail !== '' ? ' ' . $detail : ''));
}

/**
 * Signerad rad från SQL. En JSON-tvilling med samma token visas inte.
 * Status är signed. Signeringsdatum tas från SQL-raden.
 *
 * @param array<string, mixed> $payload
 * @param array<string, mixed>|null $existing
 * @return array<string, mixed>
 */
function flow_esign_doc_from_signed_sql(string $token, array $payload, ?array $existing = null): array
{
    $doc = $payload;
    $doc['token'] = $token;
    $doc['status'] = 'signed';
    if (trim((string) ($doc['created_at'] ?? '')) === '' && is_array($existing)) {
        $created = trim((string) ($existing['created_at'] ?? ''));
        if ($created !== '') {
            $doc['created_at'] = $created;
        }
    }
    if (trim((string) ($doc['signed_at'] ?? '')) === '' && is_array($existing)
        && strtolower(trim((string) ($existing['status'] ?? ''))) === 'signed') {
        $prev = trim((string) ($existing['signed_at'] ?? ''));
        if ($prev !== '') {
            $doc['signed_at'] = $prev;
        }
    }

    return $doc;
}

/**
 * @return array<string, mixed>|null
 */
function flow_esign_doc_from_file(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $doc = json_decode($raw, true);
    if (!is_array($doc)) {
        return null;
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '') {
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', basename($path, '.json')) ?? '';
    }
    if ($token === '') {
        return null;
    }
    $doc['token'] = $token;

    return $doc;
}

/**
 * Alla tokens i SQL för aktuell kund, utan payload. null när SQL-vägen inte är aktiv eller frågan föll
 * (då används den gamla vägen). Legacy-filerna importeras först, så att mängden blir densamma som listan.
 *
 * @return list<string>|null
 */
function flow_esign_sql_token_set(): ?array
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!flow_esign_sql_direct($pdo) || !function_exists('flow_migrate_ident')) {
        return null;
    }
    try {
        if (function_exists('fullmakt_sql_import_files')) {
            fullmakt_sql_import_files();
        }
        $rows = FullmaktRepository::on($pdo)->selectAllTokenColumn();
    } catch (Throwable) {
        return null;
    }
    if ($rows === null) {
        return null;
    }
    $seen = [];
    $tokens = [];
    foreach ($rows as $raw) {
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $raw) ?? '';
        if ($token !== '' && !isset($seen[$token])) {
            $seen[$token] = true;
            $tokens[] = $token;
        }
    }

    return $tokens;
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_public_id(array $doc): string
{
    return flow_fullmakt_signed_public_id((string) ($doc['token'] ?? ''));
}

/**
 * @return array{0:string,1:array<string,mixed>}|null
 */
function flow_esign_find(string $publicId): ?array
{
    if (preg_match('/^[a-f0-9]{24}$/', $publicId) !== 1) {
        return null;
    }
    // Snabb väg: hitta token med bara token-kolumnen, läs sedan bara det dokumentet.
    $tokens = flow_esign_sql_token_set();
    if ($tokens !== null) {
        foreach ($tokens as $token) {
            if (hash_equals(flow_fullmakt_signed_public_id($token), $publicId)) {
                $doc = flow_esign_docs($token, true)[$token] ?? null;
                if ($doc === null) {
                    return null;
                }
                $doc['token'] = $token;

                return [$token, $doc];
            }
        }

        return null;
    }
    foreach (flow_esign_docs(null, true) as $token => $doc) {
        if (hash_equals(flow_fullmakt_signed_public_id((string) $token), $publicId)) {
            $doc['token'] = (string) $token;

            return [(string) $token, $doc];
        }
    }

    return null;
}

function flow_esign_when_label(array $doc): string
{
    $raw = '';
    foreach (['signed_at', 'sent_at', 'revoked_at', 'created_at'] as $key) {
        $raw = trim((string) ($doc[$key] ?? ''));
        if ($raw !== '') {
            break;
        }
    }
    if (!function_exists('fullmakt_parse_time')) {
        flow_esign_boot_store();
    }
    $dt = fullmakt_parse_time($raw);
    if (!$dt instanceof DateTimeImmutable) {
        return '';
    }
    $dt = $dt->setTimezone(new DateTimeZone('Europe/Stockholm'));
    $months = [1 => 'jan', 2 => 'feb', 3 => 'mar', 4 => 'apr', 5 => 'maj', 6 => 'jun', 7 => 'jul', 8 => 'aug', 9 => 'sep', 10 => 'okt', 11 => 'nov', 12 => 'dec'];

    return $dt->format('j') . ' ' . ($months[(int) $dt->format('n')] ?? '');
}

function flow_esign_card_name(array $doc): string
{
    $name = trim((string) ($doc['namn'] ?? ''));
    if ($name === '' || strcasecmp($name, 'du') === 0) {
        $name = trim((string) ($doc['invite_namn'] ?? ''));
    }
    if ($name === '') {
        $name = trim((string) ($doc['epost'] ?? $doc['invite_epost'] ?? ''));
    }

    return $name !== '' ? $name : 'Kund';
}

function flow_esign_card_title(array $doc): string
{
    $title = flow_esign_card_title_base($doc);
    // Kundens rubrik efter dokumenttyp (krok display_title, t.ex. ALP-blankett). Gäller även sparade standardrubriker.
    $hook = flow_esign_ext('display_title');
    if ($hook !== null) {
        $over = $hook($doc, $title);
        if (is_string($over) && trim($over) !== '') {
            return trim($over);
        }
    }

    return $title;
}

function flow_esign_card_title_base(array $doc): string
{
    $title = trim((string) ($doc['title'] ?? ''));
    if ($title === '' || $title === 'Signera dokument') {
        $file = trim((string) ($doc['source_name'] ?? ''));
        if ($file !== '') {
            return flow_esign_title_from_filename($file);
        }
    }
    if ($title === '') {
        $hook = flow_esign_ext('default_title');

        return $hook !== null ? (string) $hook($doc) : 'Dokument';
    }

    return $title;
}

/**
 * @return array<string, string>
 */
function flow_esign_actor_fields(string $prefix): array
{
    $id = '';
    $name = '';
    $email = '';
    try {
        if (function_exists('flow_auth_user_person')) {
            $person = flow_auth_user_person();
            if (is_array($person)) {
                $id = trim((string) ($person['id'] ?? ''));
                $name = trim((string) ($person['name'] ?? ''));
                $email = strtolower(trim((string) ($person['email'] ?? '')));
            }
        }
        if ($email === '' && function_exists('flow_auth_user_email')) {
            $email = strtolower(trim((string) (flow_auth_user_email() ?? '')));
        }
    } catch (Throwable) {
        return [];
    }
    $key = $id !== '' ? $id : ($email !== '' ? $email : $name);
    if ($key === '') {
        return [];
    }
    if (function_exists('mb_substr')) {
        $key = mb_substr($key, 0, 191, 'UTF-8');
    } else {
        $key = substr($key, 0, 191);
    }

    return [
        $prefix => $key,
        $prefix . '_id' => $id,
        $prefix . '_email' => $email,
        $prefix . '_name' => $name,
    ];
}

function flow_esign_doc_is_mine(array $doc): bool
{
    $actor = flow_esign_actor_fields('me');
    // Gästen i den öppna demon har en person (för Mig), men demodokumenten laddades upp av gästkontot och är gästens.
    if (function_exists('flow_demo_open_guest_person') && flow_demo_open_guest_person() !== null) {
        $actor[] = FLOW_DEMO_OPEN_GUEST_EMAIL;
    }
    if ($actor === []) {
        return false;
    }
    $needles = [];
    foreach ($actor as $value) {
        $value = strtolower(trim($value));
        if ($value !== '') {
            $needles[$value] = true;
        }
    }
    if ($needles === []) {
        return false;
    }
    foreach (['uploaded_by', 'uploaded_by_id', 'uploaded_by_email', 'uploaded_by_name', 'sent_by', 'sent_by_id', 'sent_by_email', 'sent_by_name'] as $key) {
        $value = strtolower(trim((string) ($doc[$key] ?? '')));
        if ($value !== '' && isset($needles[$value])) {
            return true;
        }
    }

    return false;
}

function flow_esign_text(mixed $value, int $max = 200): string
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return '';
    }

    return flow_esign_plain((string) $value, $max);
}

/**
 * En rad: gata, postnummer och ort. Tomt om inget finns. Kastar inte.
 *
 * @param array<string, mixed> $src
 */
function flow_esign_address_line(array $src): string
{
    $street = flow_esign_text($src['adress'] ?? ($src['gata'] ?? ''), 160);
    $post = flow_esign_text($src['postnummer'] ?? ($src['postnr'] ?? ''), 12);
    $ort = flow_esign_text($src['ort'] ?? '', 60);
    if ($street === '' && $post === '' && $ort === '') {
        return flow_esign_text($src['address'] ?? '', 200);
    }
    $tail = trim($post . ' ' . $ort);
    if ($street !== '' && $tail !== '') {
        return $street . ', ' . $tail;
    }

    return $street !== '' ? $street : $tail;
}

function flow_esign_card_address(array $doc): string
{
    try {
        $line = flow_esign_address_line($doc);
        if ($line === '') {
            $hook = flow_esign_ext('card_address_fallback');
            $line = $hook !== null ? (string) $hook($doc) : '';
        }

        return $line;
    } catch (Throwable) {
        return '';
    }
}

function flow_esign_party_key(array $doc): string
{
    $hook = flow_esign_ext('party_key');

    return $hook !== null ? (string) $hook($doc) : '';
}

/**
 * @param array<string, mixed> $doc
 * @param list<string> $keys
 */
function flow_esign_doc_time(array $doc, array $keys): ?int
{
    foreach ($keys as $key) {
        $raw = trim((string) ($doc[$key] ?? ''));
        if ($raw === '' || !function_exists('fullmakt_parse_time')) {
            continue;
        }
        $dt = fullmakt_parse_time($raw);
        if ($dt instanceof DateTimeImmutable) {
            return $dt->getTimestamp();
        }
    }

    return null;
}

function flow_esign_is_deleted(array $doc): bool
{
    return trim((string) ($doc['esign_deleted_at'] ?? '')) !== '';
}

/**
 * Äldre osignerat utskick döljs i Skickat/öppnat när ett nyare utskick
 * för samma kund och order är signerat. Utkast och andra ordrar ligger kvar.
 *
 * @param array<string, array<string, mixed>> $docs
 * @return array<string, true>
 */
function flow_esign_superseded_tokens(array $docs): array
{
    $signedAt = [];
    foreach ($docs as $doc) {
        if (!is_array($doc) || flow_esign_is_deleted($doc) || flow_esign_doc_is_test($doc)) {
            continue;
        }
        if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'signed') {
            continue;
        }
        $key = flow_esign_party_key($doc);
        $ts = $key === '' ? null : flow_esign_doc_time($doc, ['signed_at', 'created_at']);
        if ($key === '' || $ts === null) {
            continue;
        }
        if (!isset($signedAt[$key]) || $ts > $signedAt[$key]) {
            $signedAt[$key] = $ts;
        }
    }
    $hide = [];
    foreach ($docs as $doc) {
        if (!is_array($doc) || flow_esign_doc_is_test($doc) || !function_exists('fullmakt_board_column')) {
            continue;
        }
        if (fullmakt_board_column($doc) !== 'skickat') {
            continue;
        }
        $key = flow_esign_party_key($doc);
        if ($key === '' || !isset($signedAt[$key])) {
            continue;
        }
        $ts = flow_esign_doc_time($doc, ['sent_at', 'created_at']);
        $token = (string) ($doc['token'] ?? '');
        if ($token !== '' && $ts !== null && $ts < $signedAt[$key]) {
            $hide[$token] = true;
        }
    }

    return $hide;
}

function flow_esign_fold(string $value): string
{
    $value = trim($value);

    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function flow_esign_search_query(): string
{
    $q = trim((string) ($_GET['q'] ?? ''));
    $q = str_replace(["\r", "\n", "\0"], ' ', $q);
    if (function_exists('mb_substr')) {
        return mb_substr($q, 0, 80, 'UTF-8');
    }

    return substr($q, 0, 80);
}

function flow_esign_scope(): string
{
    $scope = $_GET['scope'] ?? '';
    if ($scope === 'vantar' && flow_esign_links_on()) {
        return 'vantar';
    }

    return $scope === 'mina' ? 'mina' : 'alla';
}

function flow_esign_column_limit(string $column): int
{
    $floor = 10;
    $raw = (int) ($_GET['n_' . $column] ?? $floor);
    if ($raw < $floor) {
        return $floor;
    }

    return min(500, $raw);
}

/**
 * Tokenmängd från söktabellen för tavlans fritext. Null = använd flow_esign_doc_matches: tabellen saknas, modulen är inte
 * backfillad, eller taket nåddes (listan kan vara avkortad).
 *
 * @return array<string, true>|null
 */
function flow_esign_search_doc_tokens(string $q): ?array
{
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $hits = SearchDocRepository::on($pdo)->searchOrNull('esign', $q, ['limit' => SearchDocRepository::READ_CAP]);
    if ($hits === null || count($hits) >= SearchDocRepository::READ_CAP) {
        return null;
    }

    return array_fill_keys(array_column($hits, 'record_id'), true);
}

function flow_esign_doc_matches(array $doc, string $q): bool
{
    $q = flow_esign_fold($q);
    if ($q === '') {
        return true;
    }
    $hay = flow_esign_fold(implode("\n", [
        flow_esign_card_name($doc),
        flow_esign_card_address($doc),
        (string) ($doc['epost'] ?? ''),
        (string) ($doc['invite_epost'] ?? ''),
        flow_esign_card_title($doc),
        (string) ($doc['source_name'] ?? ''),
    ]));

    return str_contains($hay, $q);
}

/**
 * Tavlans kolumner: ett dokument per status (samma nycklar som statusfiltret).
 *
 * @return array<string, list<array<string, mixed>>>
 */
function flow_esign_board_groups(): array
{
    $groups = [
        'utkast' => [], 'skickat' => [], 'oppet' => [], 'delvis' => [],
        'signerat' => [], 'nekat' => [], 'utganget' => [], 'aterkallat' => [],
    ];
    // Testdokument (Jonathans testutskick) visas med Test-märke så att signerade tester går att öppna.
    $docs = flow_esign_docs(null, true);
    $hide = flow_esign_superseded_tokens($docs);
    $q = flow_esign_search_query();
    $tokens = $q !== '' ? flow_esign_search_doc_tokens($q) : null; // null: nuvarande träffning
    $mina = flow_esign_scope() === 'mina';
    $onMe = flow_esign_scope() === 'vantar' ? flow_esign_waiting_on_me() : null;
    foreach ($docs as $doc) {
        if (!is_array($doc) || flow_esign_is_deleted($doc)) {
            continue;
        }
        $token = (string) ($doc['token'] ?? '');
        if ($token !== '' && isset($hide[$token])) {
            continue;
        }
        if (($mina && !flow_esign_doc_is_mine($doc)) || ($onMe !== null && !isset($onMe[$token]))) {
            continue;
        }
        // Dokument utan token kan inte slås upp i söktabellen; de bedöms med gamla vägen i stället för att falla bort.
        if ($q !== '' && (($tokens !== null && $token !== '') ? !isset($tokens[$token]) : !flow_esign_doc_matches($doc, $q))) {
            continue;
        }
        $lage = flow_esign_list_status($doc);
        if (!isset($groups[$lage])) {
            $lage = 'skickat';
        }
        $groups[$lage][] = $doc;
    }
    foreach ($groups as $key => $rows) {
        usort($rows, static function (array $a, array $b): int {
            $ta = flow_esign_doc_time($a, ['signed_at', 'sent_at', 'created_at']) ?? 0;
            $tb = flow_esign_doc_time($b, ['signed_at', 'sent_at', 'created_at']) ?? 0;

            return $tb <=> $ta;
        });
        $groups[$key] = $rows;
    }

    return $groups;
}

/**
 * @param array<string, scalar|null> $over
 */
function flow_esign_query(array $over = []): string
{
    $params = ['p' => 'fullmakter'];
    $q = array_key_exists('q', $over) ? (string) $over['q'] : flow_esign_search_query();
    if ($q !== '') {
        $params['q'] = $q;
    }
    $scope = array_key_exists('scope', $over) ? (string) $over['scope'] : flow_esign_scope();
    if ($scope === 'mina' || $scope === 'vantar') {
        $params['scope'] = $scope;
    }
    $view = array_key_exists('vy', $over) ? (string) $over['vy'] : flow_esign_view();
    if ($view !== 'tavla') {
        $params['vy'] = $view;
    }
    foreach (['utkast', 'skickat', 'oppet', 'delvis', 'signerat', 'nekat', 'utganget', 'aterkallat'] as $column) {
        $floor = 10;
        $limit = array_key_exists('n_' . $column, $over) ? (int) $over['n_' . $column] : flow_esign_column_limit($column);
        if ($limit > $floor) {
            $params['n_' . $column] = (string) $limit;
        }
    }
    $rows = (int) ($over['n_rader'] ?? $_GET['n_rader'] ?? 0);
    if ($view !== 'tavla' && $rows > FLOW_ESIGN_ROWS) {
        $params['n_rader'] = (string) $rows;
    }
    // Affären och kontakten som sidan öppnades från följer med vid byte av vy och filter.
    $over += array_filter(array_intersect_key($_GET, ['affar' => 1, 'kontakt' => 1]), 'is_string');
    foreach (['m', 'red', 'kort', 'placera', 'affar', 'kontakt'] as $key) {
        if (isset($over[$key]) && (string) $over[$key] !== '') {
            $params[$key] = (string) $over[$key];
        }
    }
    $lage = array_key_exists('lage', $over) ? (string) $over['lage'] : trim((string) ($_GET['lage'] ?? ''));
    if (in_array($lage, ['utkast', 'skickat', 'oppet', 'delvis', 'signerat', 'nekat', 'utganget', 'aterkallat'], true)) {
        $params['lage'] = $lage;
    }
    $base = function_exists('flow_url') ? flow_url('index.php') : 'index.php';

    return $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function flow_esign_action(): string
{
    // Vyn följer med i adressen så att sidan efter en åtgärd ser ut som före.
    $url = 'index.php?p=fullmakter' . (flow_esign_view() !== 'tavla' ? '&vy=' . flow_esign_view() : '');

    return function_exists('flow_url') ? flow_url($url) : $url;
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_store_doc(array $doc): void
{
    flow_esign_boot_store();
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '') {
        throw new InvalidArgumentException('hittades');
    }
    $doc['token'] = $token;
    $signed = strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed';
    if ($signed) {
        if (function_exists('fullmakt_sql_active') && fullmakt_sql_active()) {
            fullmakt_sql_put($doc);

            return;
        }
        if (function_exists('fullmakt_signed_json_path') && function_exists('fullmakt_write_json')) {
            $path = fullmakt_signed_json_path($token);
            if (is_file($path)) {
                fullmakt_write_json($path, $doc);

                return;
            }
        }
        throw new InvalidArgumentException('hittades');
    }
    fullmakt_save_pending($doc);
}

/**
 * Kopierar ett utkast till ett nytt utkast: samma PDF, fält och signerare (med adresser), titel «(kopia)».
 *
 * @param array<string, mixed> $doc
 * @return array{code:string,public:string}
 */
function flow_esign_duplicate_draft(array $doc, string $once): array
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'draft') {
        return ['code' => 'skickat', 'public' => ''];
    }
    if (function_exists('flow_esign_staff_may_download') && !flow_esign_staff_may_download($doc)) {
        return ['code' => 'hittades', 'public' => ''];
    }
    if (flow_esign_once_key($once) === '') {
        return ['code' => 'nyckel', 'public' => ''];
    }
    $held = flow_esign_begin_once($once);
    if ($held['state'] !== 'fresh') {
        return ['code' => 'nyss', 'public' => ''];
    }
    $token = (string) ($doc['token'] ?? '');
    $path = function_exists('fullmakt_original_pdf_path') ? fullmakt_original_pdf_path($token) : '';
    $bytes = $path !== '' && is_readable($path) ? file_get_contents($path) : false;
    if (!is_string($bytes) || $bytes === '') {
        return ['code' => 'saknas', 'public' => ''];
    }
    try {
        $copy = flow_esign_create_draft(
            $bytes,
            (string) ($doc['source_name'] ?? 'dokument.pdf'),
            (string) ($doc['epost'] ?? ''),
            (string) ($doc['namn'] ?? ''),
            (string) ($doc['kundmeddelande'] ?? '')
        );
    } catch (Throwable) {
        return ['code' => 'pdf_trasig', 'public' => ''];
    }
    $newToken = (string) ($copy['token'] ?? '');
    if ($newToken === '') {
        return ['code' => 'fel', 'public' => ''];
    }
    $base = trim((string) ($doc['title'] ?? ''));
    if ($base === '') {
        $base = flow_esign_card_title_base($doc);
    }
    $copy['title'] = flow_esign_clip($base . ' (kopia)', 200);
    if (function_exists('fullmakt_save_pending')) {
        fullmakt_save_pending($copy);
    }
    // Signerarna och fälten kopieras med nya id: fälten pekar på signerarens nya rad.
    flow_esign_signers_delete_doc($newToken);
    $newIdOf = [];
    foreach (flow_esign_signers($token) as $row) {
        $inserted = flow_esign_signer_insert([
            'doc_token' => $newToken,
            'order_no' => (int) ($row['order_no'] ?? 1),
            'name' => (string) ($row['name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'role' => (string) ($row['role'] ?? 'signer') === 'viewer' ? 'viewer' : 'signer',
            'require_otp' => !empty($row['require_otp']) ? 1 : 0,
            'status' => 'draft',
        ]);
        $newIdOf[(int) ($row['id'] ?? 0)] = (int) ($inserted['id'] ?? 0);
    }
    $copyFields = [];
    foreach (flow_esign_fields($token) as $field) {
        $field['signer_id'] = $newIdOf[(int) ($field['signer_id'] ?? 0)] ?? 0;
        $copyFields[] = $field;
    }
    flow_esign_fields_replace($newToken, $copyFields);
    flow_esign_links_copy($token, $newToken, $newIdOf);

    return ['code' => 'kopierad', 'public' => flow_esign_public_id($copy)];
}

/**
 * Tar bort kortet från tavlan. PDF:er under originals/ och signed/ ligger kvar.
 * Signerat kräver confirm_signed. Ingen fil raderas.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_apply_delete(array $doc, bool $confirm, bool $confirmSigned): string
{
    if (!$confirm) {
        return 'bekrafta';
    }
    $signed = strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed';
    if ($signed && !$confirmSigned) {
        return 'signerad';
    }
    if (!flow_esign_is_deleted($doc)) {
        $status = strtolower(trim((string) ($doc['status'] ?? '')));
        $stamp = function_exists('fullmakt_status_now')
            ? fullmakt_status_now()->format(DateTimeInterface::ATOM)
            : flow_esign_clock()->format(DateTimeInterface::ATOM);
        $doc['esign_deleted_prev'] = $status;
        $doc['esign_deleted_at'] = $stamp;
        if (!$signed && $status !== 'revoked') {
            $doc['status'] = 'revoked';
            $doc['revoked_at'] = $stamp;
        }
        flow_esign_store_doc($doc);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_esign_undo'] = [
            'id' => flow_esign_public_id($doc),
            'at' => time(),
        ];
    }

    return 'raderad';
}

function flow_esign_apply_undo(): string
{
    $bag = (session_status() === PHP_SESSION_ACTIVE) ? ($_SESSION['flow_esign_undo'] ?? null) : null;
    if (!is_array($bag)) {
        return 'hittades';
    }
    $id = trim((string) ($bag['id'] ?? ''));
    $at = (int) ($bag['at'] ?? 0);
    unset($_SESSION['flow_esign_undo']);
    if ($id === '' || $at < time() - 3600) {
        return 'hittades';
    }
    $found = flow_esign_find($id);
    if ($found === null) {
        return 'hittades';
    }
    [, $doc] = $found;
    if (!flow_esign_is_deleted($doc)) {
        return 'angrad';
    }
    $prev = strtolower(trim((string) ($doc['esign_deleted_prev'] ?? '')));
    unset($doc['esign_deleted_at'], $doc['esign_deleted_prev']);
    if ($prev !== '' && $prev !== 'signed' && strtolower(trim((string) ($doc['status'] ?? ''))) === 'revoked') {
        $doc['status'] = $prev;
        if ($prev !== 'revoked') {
            unset($doc['revoked_at']);
        }
    }
    flow_esign_store_doc($doc);

    return 'angrad';
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $in
 */
function flow_esign_apply_edit(array $doc, array $in): string
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
        return 'signerad';
    }
    $email = trim((string) ($in['epost'] ?? ''));
    $err = flow_esign_validate_email($email);
    if ($err !== '') {
        return $err;
    }
    $name = flow_esign_plain((string) ($in['namn'] ?? ''), 120);
    if (isset($in['titel'])) {
        // Titeln ändras bara på utkast. Skickade dokument behåller titeln som mottagarna sett.
        $titel = flow_esign_plain((string) $in['titel'], 200);
        if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'draft') {
            if ($titel !== trim((string) ($doc['title'] ?? ''))) {
                return 'titel_skickad';
            }
        } elseif ($titel === '') {
            return 'titel';
        } else {
            $doc['title'] = $titel;
        }
    }
    flow_esign_boot_store();
    // v2-hjälparna ligger i esign_store.php. POST esign.edit laddade inte filen: undefined function → «hittades».
    require_once __DIR__ . '/esign_store.php';
    if (flow_esign_is_v2($doc)) {
        // Inbjudan går till signatärsraderna, så mottagaren byts där också (första raden, samma som kortet visar).
        $signers = flow_esign_signers((string) ($doc['token'] ?? ''));
        foreach ($signers as $row) {
            if (strtolower(trim((string) ($row['status'] ?? ''))) === 'signed') {
                return 'signering';
            }
        }
        if ($signers !== []) {
            flow_esign_signer_update((int) $signers[0]['id'], ['name' => $name, 'email' => $email]);
            flow_esign_signer_contacts_release((string) $doc['token'], $signers);
        }
    }
    $doc['namn'] = $name;
    $doc['invite_namn'] = $name;
    $doc['epost'] = $email;
    $doc['invite_epost'] = $email;
    $doc['adress'] = flow_esign_plain((string) ($in['adress'] ?? ''), 160);
    $doc['postnummer'] = flow_esign_plain((string) ($in['postnummer'] ?? ''), 12);
    $doc['ort'] = flow_esign_plain((string) ($in['ort'] ?? ''), 60);
    fullmakt_save_pending($doc);
    // Ändrade uppgifter till kontaktkortet med samma e-post i kunden. Skapar aldrig kontakt.
    if (function_exists('flow_contacts_sole_tillbaka_by_email')) {
        flow_contacts_sole_tillbaka_by_email(['name' => $name, 'email' => $email, 'street' => $doc['adress'], 'postal' => $doc['postnummer'], 'city' => $doc['ort']]);
    }

    return 'andrad';
}

function flow_esign_mail_fail_notice(): string
{
    $detail = '';
    if (isset($_SESSION) && is_array($_SESSION)) {
        $detail = trim((string) ($_SESSION['flow_esign_mail_error'] ?? ''));
        unset($_SESSION['flow_esign_mail_error']);
    }
    if ($detail !== '') {
        return $detail;
    }

    return 'Mejlet kunde inte skickas.';
}

function flow_esign_notice(string $code): string
{

    if ($code === 'koad') {
        $note = '';
        if (session_status() === PHP_SESSION_ACTIVE) {
            $note = trim((string) ($_SESSION['flow_esign_queue_note'] ?? ''));
        }

        return $note !== '' ? $note : 'Inbjudan är köad och skickas tidigast om 5 minuter. Kortet visar Köad tills den har gått.';
    }
    if ($code === 'pdf_trasig') {
        $normFile = __DIR__ . '/esign_pdf_normalize.php';
        if (is_file($normFile)) {
            require_once $normFile;
        }

        return function_exists('flow_esign_pdf_reject_text')
            ? flow_esign_pdf_reject_text()
            : 'PDF:en går inte att signera (krypterad eller trasig). Spara om den som PDF/A eller PDF 1.4 och försök igen.';
    }

    return match ($code) {
        'utkast' => 'Utkastet är sparat. Inget mejl skickades.',
        'skickad' => 'Länken är skickad till kunden.',
        'pamind' => 'Påminnelsen är skickad.',
        'mall' => 'Mallen är sparad.',
        'mallstart' => 'Ett nytt dokument är skapat från mallen.',
        'mallborttagen' => 'Mallen är borttagen från listan. Den finns kvar i arkivet.',
        'telefon' => 'SMS-kod kräver ett telefonnummer.',
        'nekad' => 'Du har inte behörighet till den mallen.',
        'test' => 'Utskicket stoppades i testläge. Inget mejl skickades.',
        'aterkallad' => 'Länken är återkallad.',
        'epost' => 'Ange en giltig e-postadress.',
        'pdf' => 'Filen måste vara en PDF.',
        'fel' => 'Dokumentet kunde inte sparas. Försök igen.',
        'signatar' => 'Alla fält måste höra till en signatär som signerar. Tilldela fälten under «Fältet tillhör» och spara igen. Inget sparades.',
        'storlek' => 'PDF:en är för stor. Högst 12 MB.',
        'saknas' => 'Välj en PDF.',
        'mejl' => flow_esign_mail_fail_notice(),
        'dubblett' => 'Stoppad av dubblettskydd.',
        'nyss' => 'Länken skickades nyss. Vänta ' . flow_esign_resend_wait_label() . ' innan du skickar igen.',
        'nyckel' => 'Ladda om sidan och försök igen.',
        'signerad' => 'Ett signerat dokument kan inte ändras så. Bekräfta om du vill ta bort kortet.',
        'hittades' => 'Dokumentet hittades inte.',
        'andrad' => 'Kundens uppgifter är uppdaterade.',
        'titel' => 'Ange en titel.',
        'titel_skickad' => 'Titeln kan inte ändras när dokumentet är skickat.',
        'sparat' => 'Signatärerna är sparade.',
        'falt' => 'Fälten är sparade.',
        'skickat' => 'Dokumentet är redan skickat och kan inte ändras här.',
        'sida' => 'Ett fält ligger på en sida som inte finns i dokumentet. Öppna placeringen igen.',
        'kopierad' => 'Kopian är skapad i Utkast.',
        'annat_flode' => 'Dokumentet hör till ett annat signeringsflöde och kan inte skickas som e-signering här.',
        'signering' => 'Signering har börjat. Signatärer kan inte bytas.',
        'raderad' => 'Dokumentet är borttaget från tavlan. Den signerade PDF:en ligger kvar.',
        'angrad' => 'Dokumentet ligger på tavlan igen.',
        'bekrafta' => 'Bekräfta att dokumentet ska tas bort från tavlan.',
        default => '',
    };
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_card_html(array $doc, string $column): string
{
    $id = flow_esign_public_id($doc);
    if (preg_match('/^[a-f0-9]{24}$/', $id) !== 1) {
        return '';
    }
    $kortHref = flow_esign_query(['kort' => $id]);
    $address = flow_esign_card_address($doc);
    $wait = flow_esign_links_on() ? flow_esign_wait_html($doc) : '';
    ob_start();
    ?>
<article class="esign-card" data-esign-card>
    <a class="esign-open" href="<?= e($kortHref) ?>" target="_blank" rel="noopener noreferrer">
        <h3><?= e(flow_esign_card_name($doc)) ?></h3>
        <?php if ($address !== ''): ?>
            <p class="esign-addr"><?= e($address) ?></p>
        <?php endif; ?>
        <p class="esign-doc"><?= e(flow_esign_card_title($doc)) ?></p>
        <p class="esign-meta">
            <?= flow_esign_badge_html($doc, $column) ?>
            <span class="esign-when"><?= e(flow_esign_when_label($doc)) ?></span>
        </p>
        <?php
        $progress = '';
        if (!empty($doc['esign_v2']) && function_exists('flow_esign_progress_text')) {
            $progress = flow_esign_progress_text((string) ($doc['token'] ?? ''));
        }
        ?>
        <?php if ($progress !== ''): ?>
            <p class="esign-progress"><?= e($progress) ?></p>
        <?php endif; ?>
        <?php if ($wait !== ''): ?>
            <p class="esign-waitline"><?= $wait ?></p>
        <?php endif; ?>
    </a>
<?= flow_esign_menu_html($doc, $column) ?>
<?= flow_esign_edit_html($doc, $column) ?>
</article>
    <?php

    return (string) ob_get_clean();
}

/**
 * Statusbrickan, med utskickets kö och Test-märke. Samma i alla vyer.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_badge_html(array $doc, string $column): string
{
    $lage = flow_esign_list_status($doc);
    $badge = flow_esign_list_label($lage);
    $badgeClass = $lage;
    if ($column === 'skickat' || in_array($lage, ['skickat', 'oppet', 'delvis'], true)) {
        $queueState = flow_esign_invite_queue_state($doc);
        if ($queueState === 'waiting' || $queueState === 'sending') {
            $badge = 'Köad';
            $badgeClass = 'koad';
        } elseif ($queueState === 'failed') {
            $badge = 'Ej skickat';
            $badgeClass = 'ejskickat';
        }
    }

    return '<span class="esign-badge esign-badge-' . e($badgeClass) . '" data-esign-badge="' . e($badgeClass) . '">' . e($badge) . '</span>'
        . (flow_esign_doc_is_test($doc) ? ' <span class="esign-badge esign-badge-test">Test</span>' : '');
}

/**
 * ⋮-menyn. Samma i alla vyer.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_menu_html(array $doc, string $column): string
{
    $id = flow_esign_public_id($doc);
    $action = flow_esign_action();
    $join = str_contains($action, '?') ? '&' : '?';
    $vis = $action . $join . 'vis=' . rawurlencode($id);
    $hamta = $action . $join . 'hamta=' . rawurlencode($id);
    $kortHref = flow_esign_query(['kort' => $id]);
    $placeHref = flow_esign_query(['placera' => $id]);
    $editHref = flow_esign_query(['red' => $id]);
    $lage = flow_esign_list_status($doc);
    $signed = strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed' || $column === 'signerat';
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    ob_start();
    ?>
    <details class="esign-menu">
        <summary aria-label="Fler åtgärder">⋮</summary>
        <div>
            <a href="<?= e($vis) ?>" target="_blank" rel="noopener noreferrer">Visa</a>
            <a href="<?= e($kortHref) ?>">Detalj</a>
            <?php if (!$signed): ?>
                <a href="<?= e($placeHref) ?>">Placera fält</a>
            <?php endif; ?>
            <?php if (!$signed): ?>
                <a href="<?= e($editHref) ?>">Redigera</a>
            <?php endif; ?>
            <a href="<?= e($hamta) ?>" target="_blank" rel="noopener noreferrer">Ladda ner</a>
            <?php if ($lage === 'utkast'): ?>
                <form method="post" action="<?= e($action) ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="esign_once" value="<?= e(bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="id" value="<?= e($id) ?>">
                    <input type="hidden" name="scope" value="<?= e(flow_esign_scope()) ?>">
                    <input type="hidden" name="q" value="<?= e(flow_esign_search_query()) ?>">
                    <button type="submit" name="action" value="esign.duplicate">Kopiera</button>
                </form>
            <?php endif; ?>
            <?php if (!$signed): ?>
                <form method="post" action="<?= e($action) ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="esign_once" value="<?= e(bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="id" value="<?= e($id) ?>">
                    <input type="hidden" name="scope" value="<?= e(flow_esign_scope()) ?>">
                    <input type="hidden" name="q" value="<?= e(flow_esign_search_query()) ?>">
                    <button type="submit" name="action" value="esign.send"><?= $column === 'utkast' ? 'Skicka' : 'Skicka igen' ?></button>
                </form>
            <?php endif; ?>
            <details class="esign-confirm">
                <summary class="esign-danger">Radera</summary>
                <form method="post" action="<?= e($action) ?>" data-esign-delete<?= $signed ? ' data-esign-signed="1"' : '' ?>>
                    <?= $csrf ?>
                    <input type="hidden" name="id" value="<?= e($id) ?>">
                    <input type="hidden" name="confirm" value="1">
                    <?php if ($signed): ?>
                        <input type="hidden" name="confirm_signed" value="1">
                        <p>Ta bort det signerade dokumentet från tavlan? PDF:en raderas inte.</p>
                    <?php else: ?>
                        <p>Ta bort dokumentet från tavlan?</p>
                    <?php endif; ?>
                    <button type="submit" class="esign-danger" name="action" value="esign.delete">Radera</button>
                </form>
            </details>
        </div>
    </details>
    <?php

    return (string) ob_get_clean();
}

/**
 * Redigeringsformuläret, bara för dokumentet som är valt med red=.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_edit_html(array $doc, string $column): string
{
    $id = flow_esign_public_id($doc);
    $signed = strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed' || $column === 'signerat';
    if ($signed || trim((string) ($_GET['red'] ?? '')) !== $id) {
        return '';
    }
    $action = flow_esign_action();
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    ob_start();
    ?>
        <form class="esign-edit" method="post" action="<?= e($action) ?>">
            <?= $csrf ?>
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <input type="hidden" name="scope" value="<?= e(flow_esign_scope()) ?>">
            <input type="hidden" name="q" value="<?= e(flow_esign_search_query()) ?>">
            <?php if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'draft'): ?>
                <label>Titel<input name="titel" type="text" maxlength="200" value="<?= e(trim((string) ($doc['title'] ?? ''))) ?>"></label>
            <?php endif; ?>
            <label>Namn<input name="namn" type="text" maxlength="120" autocomplete="name" value="<?= e(trim((string) ($doc['namn'] ?? $doc['invite_namn'] ?? ''))) ?>"></label>
            <label>E-post<input name="epost" type="email" inputmode="email" maxlength="120" autocomplete="email" required value="<?= e(trim((string) ($doc['epost'] ?? $doc['invite_epost'] ?? ''))) ?>"></label>
            <label>Adress<input name="adress" type="text" maxlength="160" autocomplete="street-address" value="<?= e(trim((string) ($doc['adress'] ?? ''))) ?>"></label>
            <label>Postnummer<input name="postnummer" type="text" maxlength="12" inputmode="numeric" autocomplete="postal-code" value="<?= e(trim((string) ($doc['postnummer'] ?? ''))) ?>"></label>
            <label>Ort<input name="ort" type="text" maxlength="60" autocomplete="address-level2" value="<?= e(trim((string) ($doc['ort'] ?? ''))) ?>"></label>
            <button type="submit" class="esign-send" name="action" value="esign.edit">Spara</button>
            <a href="<?= e(flow_esign_query()) ?>">Avbryt</a>
        </form>
    <?php

    return (string) ob_get_clean();
}

/**
 * Finare status än tavlans fyra kolumner. Återkallat vinner över datumutgång.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_list_status(array $doc): string
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === 'signed') {
        return 'signerat';
    }
    if ($status === 'revoked') {
        return 'aterkallat';
    }
    if ($status === 'declined') {
        return 'nekat';
    }
    if ($status === 'expired' || (function_exists('fullmakt_is_expired') && fullmakt_is_expired($doc))) {
        return 'utganget';
    }
    if ($status === 'draft') {
        return 'utkast';
    }
    if ($status === 'partial') {
        return 'delvis';
    }
    if ($status === 'opened' || trim((string) ($doc['viewed_at'] ?? '')) !== '') {
        return 'oppet';
    }

    return 'skickat';
}

function flow_esign_list_label(string $lage): string
{
    return match ($lage) {
        'utkast' => 'Utkast',
        'skickat' => 'Skickat',
        'oppet' => 'Öppnat',
        'delvis' => 'Delvis signerat',
        'signerat' => 'Signerat',
        'nekat' => 'Nekat',
        'utganget' => 'Utgånget',
        'aterkallat' => 'Återkallat',
        default => 'Skickat',
    };
}

function flow_esign_list_column(string $lage): string
{
    return match ($lage) {
        'utkast' => 'utkast',
        'signerat' => 'signerat',
        'nekat', 'utganget', 'aterkallat' => 'utganget',
        default => 'skickat',
    };
}

/**
 * @param list<array<string, mixed>> $docs
 */
function flow_esign_page_warm(array $docs): void
{
    $file = __DIR__ . '/esign_store.php';
    if (is_file($file)) {
        require_once $file;
    }
    if (function_exists('flow_esign_progress_warm')) {
        flow_esign_progress_warm($docs);
    }
    flow_esign_invite_queue_warm($docs);
    flow_esign_signers_warm(array_map(static fn (array $d): string => (string) ($d['token'] ?? ''), $docs));
}

/** @param string $from dolda fält som följer med «Starta från mall» (affär och kontakt) */
function flow_esign_list_section(string $from = ''): string
{
    $groups = flow_esign_board_groups();
    $q = flow_esign_search_query();
    $counts = array_map('count', $groups);
    $total = array_sum($counts);
    $filter = trim((string) ($_GET['lage'] ?? ''));
    if (!isset($counts[$filter])) {
        $filter = '';
    }
    $filters = [
        '' => 'Alla',
        'utkast' => 'Utkast',
        'skickat' => 'Skickat',
        'oppet' => 'Öppnat',
        'delvis' => 'Delvis signerat',
        'signerat' => 'Signerat',
        'nekat' => 'Nekat',
        'utganget' => 'Utgånget',
        'aterkallat' => 'Återkallat',
    ];
    // Fem fasta kolumner; Delvis signerat, Nekat och Utgånget ritas när de har dokument. Ett valt filter visar bara sin kolumn.
    $columns = [];
    foreach (array_keys($counts) as $key) {
        if ($filter !== '' ? $key === $filter : (in_array($key, ['utkast', 'skickat', 'oppet', 'signerat', 'aterkallat'], true) || $counts[$key] > 0)) {
            $columns[] = $key;
        }
    }
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $action = flow_esign_action();
    ob_start();
    ?>
    <div class="chips esign-filters" role="navigation" aria-label="Status">
        <?php foreach ($filters as $key => $label): ?>
            <?php $count = $key === '' ? $total : $counts[$key]; ?>
            <a class="chip<?= $filter === $key ? ' is-on' : '' ?><?= $count === 0 ? ' is-zero' : '' ?>" data-esign-filter="<?= e($key === '' ? 'alla' : $key) ?>" href="<?= e(flow_esign_query(['lage' => $key])) ?>"><?= e($label) ?> <span><?= (int) $count ?></span></a>
        <?php endforeach; ?>
    </div>
    <?php if ($total === 0 && flow_esign_scope() === 'vantar'): ?>
        <p class="esign-empty">Inget väntar på din signatur.</p>
    <?php elseif ($total === 0 && $q === ''): ?>
        <section class="esign-empty-state">
            <h2>Skicka ett dokument för signering</h2>
            <p>E-signering skickar ett dokument till en eller flera personer. De öppnar en länk, läser dokumentet och signerar med mobilen. Ingen inloggning behövs för den som signerar.</p>
            <p><a class="esign-send" href="#esign-pdf">Skicka ett dokument för signering</a></p>
        </section>
    <?php elseif ($total === 0): ?>
        <p class="esign-empty">Inga träffar.</p>
    <?php elseif (flow_esign_view() !== 'tavla'): ?>
        <?= flow_esign_rows_html(array_merge(...array_values(array_intersect_key($groups, array_flip($columns)))), flow_esign_view()) ?>
    <?php else: ?>
        <?php
        $warm = [];
        foreach ($columns as $key) {
            foreach (array_slice($groups[$key], 0, flow_esign_column_limit($key)) as $doc) {
                $warm[] = $doc;
            }
        }
        flow_esign_page_warm($warm);
        ?>
        <div class="esign-board">
            <?php foreach ($columns as $key): ?>
                <?php
                $rows = $groups[$key];
                $limit = flow_esign_column_limit($key);
                $more = count($rows) > $limit;
                $cardColumn = flow_esign_list_column($key);
                ?>
                <section class="esign-col" data-esign-col="<?= e($key) ?>" aria-label="<?= e($filters[$key]) ?>">
                    <h2><?= e($filters[$key]) ?> <span><?= count($rows) ?></span></h2>
                    <?php if ($rows === []): ?>
                        <p class="esign-empty">Inga dokument</p>
                    <?php endif; ?>
                    <?php foreach (array_slice($rows, 0, $limit) as $doc): ?>
                        <?= flow_esign_card_html($doc, $cardColumn) ?>
                    <?php endforeach; ?>
                    <?php if ($more): ?>
                        <a class="esign-more" data-esign-more="<?= e($key) ?>" href="<?= e(flow_esign_query(['n_' . $key => $limit + 10])) ?>">Visa fler</a>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php
    $templates = [];
    $tplFile = __DIR__ . '/esign_templates.php';
    if (is_file($tplFile)) {
        require_once $tplFile;
        $company = '';
        if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_normalize_company')) {
            $company = strtolower((string) (flow_normalize_company($_SESSION['flow_company'] ?? null) ?? ''));
        }
        if (function_exists('flow_esign_templates')) {
            $templates = flow_esign_templates($company);
        }
    }
    ?>
    <section class="esign-templates">
        <h2>Mallar</h2>
        <?php if ($templates === []): ?>
            <p class="esign-file-help">Spara ett dokument som mall från detaljsidan. Mallen tar med roller och fält, inte kundens namn.</p>
        <?php else: ?>
            <ul class="esign-template-list">
                <?php foreach ($templates as $tpl): ?>
                    <?php if (!is_array($tpl)) { continue; } ?>
                    <li>
                        <form method="post" action="<?= e($action) ?>">
                            <?= $csrf ?>
                            <input type="hidden" name="mall_id" value="<?= (int) ($tpl['id'] ?? 0) ?>">
                            <?= $from ?>
                            <span><?= e((string) ($tpl['name'] ?? 'Mall')) ?></span>
                            <button type="submit" class="esign-ghost" name="action" value="esign.template_use">Starta från mall</button>
                        </form>
                        <details class="esign-confirm">
                            <summary class="esign-danger">Ta bort</summary>
                            <form method="post" action="<?= e($action) ?>">
                                <?= $csrf ?>
                                <input type="hidden" name="mall_id" value="<?= (int) ($tpl['id'] ?? 0) ?>">
                                <p>Ta bort mallen från listan? Dokumenten du startat från den påverkas inte.</p>
                                <button type="submit" class="esign-danger" name="action" value="esign.template_delete">Ta bort</button>
                            </form>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php

    return (string) ob_get_clean();
}

function flow_esign_page_html(): string
{
    $placera = trim((string) ($_GET['placera'] ?? ''));
    $kort = trim((string) ($_GET['kort'] ?? ''));
    if ($placera !== '' || $kort !== '') {
        $ui = __DIR__ . '/esign_ui.php';
        if (is_file($ui)) {
            require_once $ui;
        }
        if ($placera !== '' && function_exists('flow_esign_place_html')) {
            return flow_esign_place_html($placera);
        }
        if ($kort !== '' && function_exists('flow_esign_detail_html')) {
            return flow_esign_detail_html($kort);
        }
    }
    $noticeCode = trim((string) ($_GET['m'] ?? ''));
    $notice = flow_esign_notice($noticeCode);
    $action = flow_esign_action();
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $scope = flow_esign_scope();
    $q = flow_esign_search_query();
    $prefill = flow_esign_links_on() ? flow_esign_prefill($_GET) : ['deal' => null, 'contact' => null];
    $contact = $prefill['contact'];
    $fromDeal = $prefill['deal'] !== null ? '<input type="hidden" name="affar" value="' . (int) $prefill['deal']['id'] . '">' : '';
    // Finns även tomt: esign.js skriver in kontakten som väljs i väljaren.
    $fromContact = flow_esign_links_on() ? '<input type="hidden" name="kontakt" value="' . e($contact['id'] ?? '') . '">' : '';
    $searchAction = function_exists('flow_url') ? flow_url('index.php') : 'index.php';
    // GET-sidan släpper sessionslåset innan sidan ritas (flow_session_release_before_store),
    // men $_SESSION är kvar att läsa. Kravet på aktiv session gömde Ångra efter Radera.
    $undo = ($noticeCode === 'raderad' && isset($_SESSION) && is_array($_SESSION)) ? ($_SESSION['flow_esign_undo'] ?? null) : null;
    ob_start();
    ?>
<div class="esign esign-tavla">
    <header class="esign-hd">
        <div class="esign-titles">
            <h1>E-signering</h1>
            <p class="ordrar-help"><a href="<?= e(function_exists('flow_url') ? flow_url('index.php?p=links') : 'index.php?p=links') ?>">Tillbaka till Övrigt</a></p>
        </div>
        <div class="esign-hd-tools">
            <form class="esign-tools" method="get" action="<?= e($searchAction) ?>">
                <input type="hidden" name="p" value="fullmakter">
                <input type="hidden" name="scope" value="<?= e($scope) ?>">
                <?php if (flow_esign_view() !== 'tavla'): ?><input type="hidden" name="vy" value="<?= e(flow_esign_view()) ?>"><?php endif; ?>
                <?= $fromDeal . ($contact !== null ? $fromContact : '') ?>
                <label class="sr-only" for="esign-q">Sök</label>
                <input id="esign-q" name="q" type="search" maxlength="80" value="<?= e($q) ?>" placeholder="Sök namn, adress, e-post eller dokument" enterkeyhint="search">
                <button type="submit" class="sr-only esign-search-btn">Sök</button>
            </form>
            <div class="chips esign-scope">
                <a class="chip<?= $scope === 'mina' ? ' is-on' : '' ?>" data-scope="mina" href="<?= e(flow_esign_query(['scope' => 'mina'])) ?>">Mina</a>
                <a class="chip<?= $scope === 'alla' ? ' is-on' : '' ?>" data-scope="alla" href="<?= e(flow_esign_query(['scope' => 'alla'])) ?>">Alla</a>
                <?php if ($scope === 'vantar' || flow_esign_waiting_on_me() !== []): ?>
                    <a class="chip<?= $scope === 'vantar' ? ' is-on' : '' ?>" data-scope="vantar" href="<?= e(flow_esign_query(['scope' => 'vantar'])) ?>">Väntar på mig</a>
                <?php endif; ?>
            </div>
            <?= flow_esign_view_switch_html() ?>
            <a class="esign-new" data-esign-new href="#esign-pdf">+ Nytt dokument</a>
        </div>
    </header>
    <?php if ($notice !== ''): ?>
        <p class="esign-notice" role="status"><?= e($notice) ?></p>
        <?php if (is_array($undo) && trim((string) ($undo['id'] ?? '')) !== ''): ?>
            <form class="esign-undo" method="post" action="<?= e($action) ?>">
                <?= $csrf ?>
                <input type="hidden" name="scope" value="<?= e($scope) ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <button type="submit" name="action" value="esign.undo">Ångra</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <?= flow_esign_deal_banner_html($prefill['deal']) ?>
    <form class="esign-drop" data-esign-drop data-esign-pick-scope method="post" enctype="multipart/form-data" action="<?= e($action) ?>">
        <?= $csrf ?>
        <input type="hidden" name="esign_once" value="<?= e(bin2hex(random_bytes(16))) ?>">
        <input type="hidden" name="scope" value="<?= e($scope) ?>">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <label class="esign-file" for="esign-pdf">
            <span class="esign-file-title">Dra hit en PDF eller välj fil</span>
            <span class="esign-file-help">Fyll sedan i kundens e-post — dokumentet hamnar i Utkast tills du skickar</span>
            <input id="esign-pdf" name="pdf" type="file" accept="application/pdf,.pdf" required>
        </label>
        <?= $fromDeal ?>
        <?= flow_esign_contact_pick_html('kontakt', $contact['id'] ?? '') ?>
        <div class="esign-drop-fields">
            <label class="sr-only" for="esign-epost">Kundens e-post</label>
            <input id="esign-epost" name="epost" type="email" inputmode="email" autocomplete="email" maxlength="120" required placeholder="kund@example.se" data-esign-fill="email" value="<?= e($contact['email'] ?? trim((string) ($_GET['fill_epost'] ?? ''))) ?>">
            <label class="sr-only" for="esign-namn">Kundens namn, valfritt</label>
            <input id="esign-namn" name="namn" type="text" maxlength="120" autocomplete="name" placeholder="Namn, valfritt" data-esign-fill="name" value="<?= e($contact['name'] ?? trim((string) ($_GET['fill_namn'] ?? ''))) ?>">
            <label class="sr-only" for="esign-meddelande">Meddelande, valfritt</label>
            <input id="esign-meddelande" name="meddelande" type="text" maxlength="1000" placeholder="Meddelande, valfritt">
            <label for="esign-giltighet">Giltighet, dagar<input id="esign-giltighet" name="giltighet" type="number" min="1" max="365" value="30"></label>
            <button type="submit" class="esign-ghost" name="action" value="esign.create">Spara utkast</button>
            <?php if ($fromDeal === ''): ?><button type="submit" class="esign-send" name="action" value="esign.send_new">Skicka</button><?php endif; ?>
        </div>
    </form>
    <?php if ($scope === 'mina' && flow_esign_actor_fields('me') === []): ?>
        <p class="who-scope-note" role="status" data-mina-fallback="1">Din e-postadress finns inte i personregistret. Mina är tom.</p>
    <?php endif; ?>
    <?= flow_esign_list_section($fromDeal . $fromContact) ?>
</div>
<script src="<?= e(function_exists('flow_asset_url') ? flow_asset_url('assets/js/esign.js') : 'assets/js/esign.js') ?>" defer></script>
    <?php
    return (string) ob_get_clean();
}

function flow_esign_more_response(string $column): never
{
    $groups = flow_esign_board_groups();
    if (!array_key_exists($column, $groups)) {
        if (function_exists('flow_json')) {
            flow_json(['ok' => false, 'html' => '', 'more' => false], 400);
        }
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false}';
        exit;
    }
    flow_esign_page_warm($groups[$column]);
    $limit = flow_esign_column_limit($column);
    $offset = max(0, $limit - 10);
    $slice = array_slice($groups[$column], $offset, $limit - $offset);
    $html = '';
    foreach ($slice as $doc) {
        $html .= flow_esign_card_html($doc, flow_esign_list_column($column));
    }
    $more = count($groups[$column]) > $limit;
    $body = [
        'ok' => true,
        'html' => $html,
        'more' => $more,
        'next' => $more ? flow_esign_query(['n_' . $column => $limit + 10]) : '',
    ];
    if (function_exists('flow_json')) {
        flow_json($body);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function flow_esign_redirect(string $code, array $extra = []): never
{
    $over = $extra;
    $over['m'] = $code;
    $scope = (string) ($_POST['scope'] ?? $_GET['scope'] ?? '');
    if ($scope === 'mina' || $scope === 'vantar') {
        $over['scope'] = $scope;
    }
    $q = trim((string) ($_POST['q'] ?? $_GET['q'] ?? ''));
    if ($q !== '') {
        $over['q'] = function_exists('mb_substr') ? mb_substr($q, 0, 80, 'UTF-8') : substr($q, 0, 80);
    }
    $url = flow_esign_query($over);
    if (function_exists('flow_wants_json') && flow_wants_json()) {
        $ok = !in_array($code, ['epost', 'pdf', 'pdf_trasig', 'fel', 'signatar', 'storlek', 'saknas', 'mejl', 'dubblett', 'signerad', 'hittades', 'signering', 'titel', 'titel_skickad', 'skickat', 'sida'], true);
        flow_json([
            'ok' => $ok,
            'm' => $code,
            'error' => $ok ? '' : flow_esign_notice($code),
            'sent' => 0,
            'would_send' => false,
        ], $ok ? 200 : 400);
    }
    if (function_exists('flow_redirect')) {
        flow_redirect($url);
    }
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * Filen som Visa och Ladda ner läser: den signerade PDF:en för signerade dokument, annars originalet. Null om den saknas.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_pdf_path(string $token, array $doc): ?string
{
    flow_esign_boot_store();
    if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
        $signed = function_exists('flow_fullmakt_signed_resolve') ? flow_fullmakt_signed_resolve($token, 'pdf') : null;
        $signed ??= fullmakt_signed_pdf_path($token); // borta på disk: hämtas ur S3 om den finns där

        return is_file($signed) ? $signed : null; // visa aldrig det osignerade originalet som signerat
    }
    $orig = fullmakt_original_pdf_path($token);

    return is_file($orig) ? $orig : null;
}

/**
 * Dit «Visa PDF» leder för ett osignerat dokument: samma signeringsvy som kunden fick i mejlet (v1: dokumentets länk,
 * v2: aktuell signatärs personliga länk). Null när ingen länk går att bygga. Token hamnar bara i Location-huvudet, inte i HTML.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_view_url(string $token, array $doc): ?string
{
    if (!function_exists('fullmakt_sign_url')) {
        return null;
    }
    $use = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if (function_exists('flow_esign_is_v2') && flow_esign_is_v2($doc) && function_exists('flow_esign_signers')) {
        $use = '';
        $best = null;
        foreach (flow_esign_signers($token) as $row) {
            if (!is_array($row) || in_array(strtolower(trim((string) ($row['status'] ?? ''))), ['signed', 'declined'], true)) {
                continue;
            }
            $own = strtolower(preg_replace('/[^a-f0-9]/', '', (string) ($row['token'] ?? '')) ?? '');
            if (strlen($own) === 32 && ($best === null || (int) ($row['order_no'] ?? 1) < $best)) {
                $best = (int) ($row['order_no'] ?? 1);
                $use = $own;
            }
        }
    }

    if ($use === '') {
        return null;
    }
    // Visa körs på värden där dokumentet hittades (tenantens egen webbvärd, t.ex. demo). Länken går dit, inte till flow,
    // för flow slår upp tenanten från sin egen värd och hittar då inte dokumentet (404 «Länken gäller inte»).
    $here = function_exists('flow_public_host_normalize') ? flow_public_host_normalize((string) ($_SERVER['HTTP_HOST'] ?? '')) : '';
    if ($here !== '' && function_exists('flow_public_host_serves_web') && flow_public_host_serves_web($here)) {
        return 'https://' . $here . '/fullmakt/s/' . $use;
    }

    return fullmakt_sign_url($use);
}

function flow_esign_send_pdf(string $publicId, bool $download, bool $raw = false): void
{
    $found = flow_esign_find($publicId);
    if ($found === null) {
        if (!$download && function_exists('flow_fullmakt_signed_send')) {
            flow_fullmakt_signed_send($publicId);
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo "Hittades inte.\n";
        exit;
    }
    [$token, $doc] = $found;
    $signedNow = strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed';
    if (!$download && !$raw && !$signedNow) {
        // Före signering: «Visa PDF» öppnar kundens signeringsvy (osignerad ALP saknar käll-PDF och gav «Hittades inte.»).
        $store = __DIR__ . '/esign_store.php';
        if (is_file($store)) {
            require_once $store;
        }
        if (function_exists('flow_esign_staff_may_download') && !flow_esign_staff_may_download($doc)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo "Du har inte behörighet att ladda ner det här dokumentet.\n";
            exit;
        }
        $url = flow_esign_view_url($token, $doc);
        if ($url !== null) {
            header('Cache-Control: private, no-store');
            header('Referrer-Policy: no-referrer');
            header('Location: ' . $url, true, 302);
            exit;
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo "Signeringslänken saknas.\n";
        exit;
    }
    $path = flow_esign_pdf_path($token, $doc);
    if ($path === null || !is_file($path) || !is_readable($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Hittades inte.\n";
        exit;
    }
    $real = realpath($path);
    $allowed = false;
    if (is_string($real)) {
        foreach (array_filter([
            function_exists('flow_fullmakt_data_root') ? flow_fullmakt_data_root() : '',
            defined('FULLMAKT_DATA') ? (string) FULLMAKT_DATA : '',
        ]) as $root) {
            $rootReal = realpath($root);
            if (is_string($rootReal) && str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
                $allowed = true;
                break;
            }
        }
    }
    if (!$allowed) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Hittades inte.\n";
        exit;
    }
    $aclFile = __DIR__ . '/esign_store.php';
    if (is_file($aclFile)) {
        require_once $aclFile;
    }
    if (function_exists('flow_esign_staff_may_download') && !flow_esign_staff_may_download($doc)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo "Du har inte behörighet att ladda ner det här dokumentet.\n";
        exit;
    }
    $eventFile = __DIR__ . '/esign_events.php';
    if (is_file($eventFile)) {
        require_once $eventFile;
    }
    if (function_exists('flow_esign_event')) {
        flow_esign_event($token, null, 'downloaded', ['detail' => $download ? 'hamta' : 'vis']);
    }
    $size = filesize($path);
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $pdfName = function_exists('fullmakt_pdf_filename') ? fullmakt_pdf_filename($doc) : 'dokument.pdf';
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $pdfName . '"');
    if (is_int($size) && $size >= 0) {
        header('Content-Length: ' . (string) $size);
    }
    readfile($path);
    exit;
}

if (!function_exists('flow_esign_clock')) { // samma funktion finns i esign_store.php, som kan vara laddad först
    function flow_esign_clock(): DateTimeImmutable
    {
        $zone = new DateTimeZone('Europe/Stockholm');
        $raw = $GLOBALS['_FLOW_ESIGN_NOW'] ?? null;
        if (is_int($raw) || (is_string($raw) && preg_match('/\A\d{1,12}\z/', $raw) === 1)) {
            return (new DateTimeImmutable('@' . (int) $raw))->setTimezone($zone);
        }
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return (new DateTimeImmutable($raw))->setTimezone($zone);
            } catch (Throwable) {
            }
        }
        if (function_exists('fullmakt_status_now')) {
            return fullmakt_status_now();
        }

        return new DateTimeImmutable('now', $zone);
    }
}

function flow_esign_stamp(?DateTimeImmutable $at = null): string
{
    return ($at ?? flow_esign_clock())->format('Y-m-d H:i:s');
}

/** Minsta tid mellan två utskick av samma dokument. Servern, inte knappen, håller den. */
function flow_esign_resend_wait_seconds(): int
{
    return 120;
}

function flow_esign_resend_wait_label(): string
{
    return match (flow_esign_resend_wait_seconds()) {
        60 => 'en minut',
        120 => 'två minuter',
        default => flow_esign_resend_wait_seconds() . ' sekunder',
    };
}

/**
 * Tar sändningen i flow_esign_resend_wait_seconds() innan mejlet går.
 * Lyckad UPDATE är enda sättet att få skicka. Osäkert utfall lämnar spärren kvar.
 *
 * @return 'claimed'|'busy'|'unavailable'
 */
function flow_esign_claim_send(string $token, ?DateTimeImmutable $now = null): string
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '') {
        return 'busy';
    }
    $now = $now ?? flow_esign_clock();
    $stamp = flow_esign_stamp($now);
    $cutoff = flow_esign_stamp($now->modify('-' . flow_esign_resend_wait_seconds() . ' seconds'));
    flow_esign_boot_store();
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_migrate_ident') && flow_esign_ensure_expires_column($pdo)) {
        try {
            $claim = flow_fullmakt_claim_send($pdo, $token, $stamp, $cutoff);
            if ($claim === 'claimed' || $claim === 'busy') {
                return $claim;
            }
        } catch (Throwable) {
            return 'busy';
        }
    }

    return flow_esign_claim_send_file($token, $stamp, $cutoff);
}

function flow_esign_claim_send_file(string $token, string $stamp, string $cutoff): string
{
    $dir = (defined('FULLMAKT_DATA') ? FULLMAKT_DATA : sys_get_temp_dir()) . '/send-lock';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return 'busy';
    }
    $path = $dir . '/' . $token . '.lock';
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        return 'busy';
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return 'busy';
        }
        $prev = trim((string) stream_get_contents($fh));
        if ($prev !== '' && $prev >= $cutoff) {
            return 'busy';
        }
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $stamp);
        fflush($fh);

        return 'claimed';
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function flow_esign_once_key(string $raw): string
{
    $raw = strtolower(trim($raw));

    return preg_match('/^[a-f0-9]{32}$/', $raw) === 1 ? $raw : '';
}

function flow_esign_once_pdo(): ?PDO
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_ensure_esign_once')) {
        return null;
    }
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return null;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_esign_once($pdo, $driver);
    } catch (Throwable) {
        return null;
    }

    return $pdo;
}

/**
 * @return array{state:string,token:string} state är fresh, busy eller doc
 */
function flow_esign_begin_once(string $key): array
{
    $key = flow_esign_once_key($key);
    if ($key === '') {
        return ['state' => 'busy', 'token' => ''];
    }
    $stamp = flow_esign_stamp();
    $pdo = flow_esign_once_pdo();
    if ($pdo instanceof PDO) {
        try {
            // Fas 4: nyckeln är global tills den blir (tenant_id, token). En annan kunds nyckel ger nyckelfel, aldrig överskrivning.
            $ins = $pdo->prepare('INSERT INTO esign_once (tenant_id, token, doc_token, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, \'\', ?)');
            $ok = $ins->execute([$key, $stamp]);
            if ($ok && $ins->rowCount() > 0) {
                return ['state' => 'fresh', 'token' => ''];
            }
        } catch (Throwable) {
            $ok = false;
        }
        try {
            $sel = $pdo->prepare('SELECT doc_token FROM esign_once WHERE tenant_id = ? AND token = ?');
            $sel->execute([flow_tenant_param(), $key]);
            $doc = trim((string) $sel->fetchColumn());
        } catch (Throwable) {
            return ['state' => 'busy', 'token' => ''];
        }

        return $doc !== '' ? ['state' => 'doc', 'token' => $doc] : ['state' => 'busy', 'token' => ''];
    }

    $dir = (defined('FULLMAKT_DATA') ? FULLMAKT_DATA : sys_get_temp_dir()) . '/once';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return ['state' => 'busy', 'token' => ''];
    }
    $path = $dir . '/' . $key;
    $fh = fopen($path, 'x');
    if ($fh !== false) {
        fwrite($fh, '');
        fclose($fh);

        return ['state' => 'fresh', 'token' => ''];
    }
    $existing = trim((string) @file_get_contents($path));

    return $existing !== '' ? ['state' => 'doc', 'token' => $existing] : ['state' => 'busy', 'token' => ''];
}

function flow_esign_finish_once(string $key, string $docToken): void
{
    $key = flow_esign_once_key($key);
    $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
    if ($key === '' || $docToken === '') {
        return;
    }
    $pdo = flow_esign_once_pdo();
    if ($pdo instanceof PDO) {
        try {
            $upd = $pdo->prepare('UPDATE esign_once SET doc_token = ? WHERE tenant_id = ? AND token = ? AND doc_token = \'\'');
            $upd->execute([$docToken, flow_tenant_param(), $key]);
        } catch (Throwable) {
        }

        return;
    }
    $path = (defined('FULLMAKT_DATA') ? FULLMAKT_DATA : sys_get_temp_dir()) . '/once/' . $key;
    if (is_file($path)) {
        file_put_contents($path, $docToken, LOCK_EX);
    }
}

/**
 * @return array{code:string,token:string}
 */
function flow_esign_submit_upload(string $bytes, string $filename, string $email, string $name, string $message, string $once, bool $send): array
{
    $code = flow_esign_validate_pdf($bytes, $filename);
    if ($code === '') {
        $code = flow_esign_validate_email($email);
    }
    if ($code !== '') {
        return ['code' => $code, 'token' => ''];
    }
    if (flow_esign_once_key($once) === '') {
        return ['code' => 'nyckel', 'token' => ''];
    }
    $held = flow_esign_begin_once($once);
    if ($held['state'] === 'busy') {
        return ['code' => 'nyss', 'token' => ''];
    }
    if ($held['state'] === 'doc') {
        $loaded = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($held['token']) : null;
        if (!is_array($loaded)) {
            return ['code' => 'nyss', 'token' => $held['token']];
        }
        if (!$send) {
            return ['code' => 'utkast', 'token' => $held['token']];
        }

        return ['code' => flow_esign_try_send($loaded), 'token' => $held['token']];
    }
    try {
        $doc = flow_esign_create_draft($bytes, $filename, $email, $name, $message);
    } catch (FlowEsignPdfException) {
        return ['code' => 'pdf_trasig', 'token' => ''];
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('esign.create_draft', $e);
        } else {
            error_log('esign.create_draft: ' . get_class($e));
        }

        return ['code' => 'fel', 'token' => ''];
    }
    $token = (string) ($doc['token'] ?? '');
    flow_esign_finish_once($once, $token);
    if (!$send) {
        return ['code' => 'utkast', 'token' => $token];
    }

    return ['code' => flow_esign_try_send($doc), 'token' => $token];
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_try_send(array $doc): string
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
        return 'signerad';
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    $claim = flow_esign_claim_send($token);
    if ($claim !== 'claimed') {
        return 'nyss';
    }
    $doc['last_sent_at'] = flow_esign_stamp();
    $doc = flow_esign_prepare_invite($doc);
    if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'signed') {
        flow_esign_boot_store();
        fullmakt_save_pending($doc);
    }
    $mail = flow_esign_deliver($doc, true);
    // Spärren sitter kvar även när mejlet inte bekräftas. Nästa försök väntar spärrtiden.
    if (($mail['reason'] ?? '') === 'test') {
        flow_esign_mark_sent($doc);

        return 'test';
    }
    if (!empty($mail['queued'])) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flow_esign_queue_note'] = (string) ($mail['queue_note'] ?? '');
        }
        $doc['invite_queue_id'] = (string) ($mail['queue_id'] ?? '');
        flow_esign_mark_sent($doc);

        return 'koad';
    }
    $why = trim((string) ($mail['reason'] ?? ''));
    if (function_exists('flow_esign_mail_is_duplicate') && flow_esign_mail_is_duplicate($why)) {
        return 'dubblett';
    }
    if (empty($mail['mailed'])) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $err = $why !== '' && $why !== 'mejl' ? $why : 'Mejlet kunde inte skickas.';
            $_SESSION['flow_esign_mail_error'] = $err;
        }

        return 'mejl';
    }
    unset($doc['invite_queue_id']);
    flow_esign_mark_sent($doc);

    return 'skickad';
}

/**
 * Status för en köad inbjudan i sändkön: waiting, sending, sent, failed eller ''.
 *
 * @param array<string, mixed> $doc
 */
/**
 * @param list<array<string, mixed>> $docs
 */
function flow_esign_invite_queue_warm(array $docs): void
{
    if (isset($GLOBALS['_FLOW_ESIGN_QUEUE_STATE']) && is_array($GLOBALS['_FLOW_ESIGN_QUEUE_STATE'])) {
        return;
    }
    $ids = [];
    foreach ($docs as $doc) {
        if (!is_array($doc)) {
            continue;
        }
        $id = (int) ($doc['invite_queue_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    $map = [];
    if ($ids !== []) {
        try {
            $pdo = function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null;
            if (!$pdo instanceof PDO && function_exists('flow_store')) {
                $store = flow_store();
                $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
            }
            if ($pdo instanceof PDO) {
                $list = array_keys($ids);
                foreach (array_chunk($list, 80) as $chunk) {
                    $marks = implode(',', array_fill(0, count($chunk), '?'));
                    $queueSql = 'SELECT id, status FROM send_queue WHERE tenant_id = ? AND id IN (' . $marks . ')';
                    $stmt = $pdo->prepare($queueSql);
                    $stmt->execute(array_merge([flow_tenant_param()], $chunk));
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $map[(int) ($row['id'] ?? 0)] = is_string($row['status'] ?? null) ? (string) $row['status'] : '';
                    }
                    $stmt->closeCursor();
                }
            }
        } catch (Throwable) {
            $map = [];
        }
    }
    foreach (array_keys($ids) as $id) {
        if (!array_key_exists($id, $map)) {
            $map[$id] = '';
        }
    }
    $GLOBALS['_FLOW_ESIGN_QUEUE_STATE'] = $map;
}

function flow_esign_invite_queue_state(array $doc): string
{
    $id = (int) ($doc['invite_queue_id'] ?? 0);
    if ($id < 1) {
        return '';
    }
    $map = $GLOBALS['_FLOW_ESIGN_QUEUE_STATE'] ?? null;
    if (is_array($map) && array_key_exists($id, $map)) {
        return (string) $map[$id];
    }
    try {
        $pdo = function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null;
        if (!$pdo instanceof PDO && function_exists('flow_store')) {
            $store = flow_store();
            $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
        }
        if (!$pdo instanceof PDO) {
            return '';
        }
        $stmt = $pdo->prepare('SELECT status FROM send_queue WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $status = $stmt->fetchColumn();
        $stmt->closeCursor();

        return is_string($status) ? $status : '';
    } catch (Throwable) {
        return '';
    }
}

function flow_esign_http_post(): never
{
    if (function_exists('flow_require_csrf')) {
        flow_require_csrf();
    } elseif (!function_exists('flow_csrf_ok') || !flow_csrf_ok()) {
        http_response_code(419);
        echo 'Ogiltig session.';
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === '' && isset($_FILES['pdf'])) {
        // Uppladdning utan knappens action (äldre esign.js i cache): spara som utkast, skicka aldrig.
        $action = 'esign.create';
    }
    $from = [];
    if (flow_esign_links_on()) {
        foreach (['affar', 'kontakt'] as $key) {
            $from[$key] = is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : '';
        }
        if ($action === 'esign.send_new' && $from['affar'] !== '') {
            // Från en affär skapas bara ett utkast, oavsett vilken knapp klienten säger.
            $action = 'esign.create';
        }
    }
    if ($action === 'esign.create' || $action === 'esign.send_new') {
        $upload = flow_esign_read_upload();
        $code = $upload['code'];
        if ($code === '') {
            $code = flow_esign_validate_pdf($upload['bytes'], $upload['name']);
        }
        if ($code === '') {
            $code = flow_esign_validate_email((string) ($_POST['epost'] ?? ''));
        }
        if ($code !== '') {
            flow_esign_redirect($code, $from);
        }
        $result = flow_esign_submit_upload(
            $upload['bytes'],
            $upload['name'],
            trim((string) ($_POST['epost'] ?? '')),
            (string) ($_POST['namn'] ?? ''),
            (string) ($_POST['meddelande'] ?? ''),
            (string) ($_POST['esign_once'] ?? ''),
            $action === 'esign.send_new'
        );
        if ($action === 'esign.create' && $result['code'] === 'utkast' && $result['token'] !== '' && function_exists('fullmakt_load_doc')) {
            $placed = fullmakt_load_doc($result['token']);
            if (is_array($placed)) {
                flow_esign_links_apply($placed, $from);
                flow_esign_redirect('utkast', ['placera' => flow_esign_public_id($placed)]);
            }
        }
        $sent = $action === 'esign.send_new' && $result['token'] !== '' ? fullmakt_load_doc($result['token']) : null;
        if (is_array($sent)) {
            flow_esign_links_apply($sent, $from);
        }
        // Inget dokument skapades: affären och kontakten följer med till nästa försök.
        flow_esign_redirect($result['code'], $result['token'] === '' ? $from : []);
    }
    if ($action === 'esign.template_use') {
        $tplFile = __DIR__ . '/esign_templates.php';
        if (is_file($tplFile)) {
            require_once $tplFile;
        }
        $started = function_exists('flow_esign_template_start')
            ? flow_esign_template_start((int) ($_POST['mall_id'] ?? 0))
            : ['code' => 'hittades', 'public' => ''];
        // Inget dokument skapades: affären och kontakten följer med till nästa försök.
        $extra = $from;
        if (trim((string) ($started['public'] ?? '')) !== '') {
            $extra = ['placera' => (string) $started['public']];
            $begun = flow_esign_find((string) $started['public']);
            if ($begun !== null) {
                flow_esign_links_apply($begun[1], $from, true);
            }
        }
        flow_esign_redirect((string) ($started['code'] ?? 'hittades'), $extra);
    }
    if ($action === 'esign.template_delete') {
        $tplFile = __DIR__ . '/esign_templates.php';
        if (is_file($tplFile)) {
            require_once $tplFile;
        }
        $code = function_exists('flow_esign_template_archive')
            ? flow_esign_template_archive((int) ($_POST['mall_id'] ?? 0))
            : 'hittades';
        flow_esign_redirect($code);
    }
    if ($action === 'esign.undo') {
        // Ångra-formuläret har inget id; dokumentet ligger i sessionen sedan Radera.
        try {
            flow_esign_redirect(flow_esign_apply_undo());
        } catch (Throwable) {
            flow_esign_redirect('hittades');
        }
    }
    $found = flow_esign_find(trim((string) ($_POST['id'] ?? '')));
    if ($found === null) {
        flow_esign_redirect('hittades');
    }
    [, $doc] = $found;
    if ($action === 'esign.duplicate') {
        $copied = flow_esign_duplicate_draft($doc, trim((string) ($_POST['esign_once'] ?? '')));
        flow_esign_redirect($copied['code']);
    }
    if ($action === 'esign.copy') {
        flow_esign_boot_store();
        $token = (string) ($doc['token'] ?? '');
        $url = function_exists('fullmakt_sign_url') ? fullmakt_sign_url($token) : '';
        if (function_exists('flow_json')) {
            flow_json(['ok' => $url !== '', 'url' => $url, 'sent' => 0, 'would_send' => false]);
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $url !== '', 'url' => $url], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    try {
        if ($action === 'esign.send') {
            if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
                flow_esign_redirect('signerad');
            }
            $once = (string) ($_POST['esign_once'] ?? '');
            if (flow_esign_once_key($once) === '') {
                flow_esign_redirect('nyckel');
            }
            $held = flow_esign_begin_once($once);
            if ($held['state'] !== 'fresh') {
                flow_esign_redirect('nyss');
            }
            flow_esign_finish_once($once, (string) ($doc['token'] ?? ''));
            flow_esign_redirect(flow_esign_try_send($doc));
        }
        if ($action === 'esign.signers' || $action === 'esign.fields' || $action === 'esign.place_send') {
            $ui = __DIR__ . '/esign_ui.php';
            if (is_file($ui)) {
                require_once $ui;
            }
            $public = flow_esign_public_id($doc);
            if (flow_esign_v2_refused($doc)) {
                flow_esign_redirect('annat_flode', ['kort' => $public]);
            }
            if ($action === 'esign.signers' && function_exists('flow_esign_save_signers')) {
                flow_esign_redirect(flow_esign_save_signers($doc, $_POST), ['placera' => $public]);
            }
            if ($action === 'esign.fields' && function_exists('flow_esign_save_fields')) {
                flow_esign_redirect(flow_esign_save_fields($doc, $_POST), ['placera' => $public]);
            }
            if ($action === 'esign.place_send') {
                if (strtolower(trim((string) ($doc['status'] ?? ''))) === 'signed') {
                    flow_esign_redirect('signerad');
                }
                $once = (string) ($_POST['esign_once'] ?? '');
                if (flow_esign_once_key($once) === '') {
                    flow_esign_redirect('nyckel', ['placera' => $public]);
                }
                // Fälten sparas före engångsnyckeln: misslyckas sparandet ('fel', fälten rullade tillbaka) skickas
                // ingenting och nyckeln är inte förbrukad, så ett nytt försök går att göra. Övriga koder
                // (skickat, signering, signerad) hanteras som förut och stoppar inte sändningen här.
                if (function_exists('flow_esign_save_fields') && trim((string) ($_POST['fields_json'] ?? '')) !== '') {
                    // Bara 'falt' (sparat) går vidare. 'skickat' är ett redan skickat dokument: då svarar
                    // try_send som förut (nyss/skickat), så ett andra klick på Skicka ger inget nytt fel.
                    // Allt annat (fel, signatar, signering ...) stoppar före engångsnyckeln och sändningen.
                    $saved = flow_esign_save_fields($doc, $_POST);
                    if ($saved !== 'falt' && $saved !== 'skickat') {
                        flow_esign_redirect($saved, ['placera' => $public]);
                    }
                }
                $held = flow_esign_begin_once($once);
                if ($held['state'] !== 'fresh') {
                    flow_esign_redirect('nyss', ['placera' => $public]);
                }
                flow_esign_finish_once($once, (string) ($doc['token'] ?? ''));
                flow_esign_redirect(flow_esign_try_send($doc));
            }
        }
        if ($action === 'esign.edit') {
            flow_esign_redirect(flow_esign_apply_edit($doc, $_POST));
        }
        if ($action === 'esign.delete') {
            flow_esign_redirect(flow_esign_apply_delete(
                $doc,
                (string) ($_POST['confirm'] ?? '') === '1',
                (string) ($_POST['confirm_signed'] ?? '') === '1'
            ));
        }
        if ($action === 'esign.revoke') {
            flow_esign_mark_revoked($doc);
            flow_esign_redirect('aterkallad', ['kort' => flow_esign_public_id($doc)]);
        }
        if ($action === 'esign.remind') {
            $remindFile = __DIR__ . '/esign_reminders.php';
            if (is_file($remindFile)) {
                require_once $remindFile;
            }
            $code = function_exists('flow_esign_remind_now')
                ? flow_esign_remind_now($doc, (int) ($_POST['signer_id'] ?? 0))
                : 'hittades';
            flow_esign_redirect($code, ['kort' => flow_esign_public_id($doc)]);
        }
        if ($action === 'esign.template_save') {
            $tplFile = __DIR__ . '/esign_templates.php';
            if (is_file($tplFile)) {
                require_once $tplFile;
            }
            $code = function_exists('flow_esign_template_save')
                ? flow_esign_template_save($doc, (string) ($_POST['mallnamn'] ?? ''))
                : 'hittades';
            flow_esign_redirect($code, ['kort' => flow_esign_public_id($doc)]);
        }
    } catch (InvalidArgumentException) {
        flow_esign_redirect('signerad');
    } catch (Throwable) {
        flow_esign_redirect('hittades');
    }
    flow_esign_redirect('hittades');
}

/**
 * Dagar ett uppladdat original ligger kvar efter signering, återkallelse eller utgång.
 * Värdet är esign_original_retention_days i config. Saknas det, eller är det ogiltigt, gäller 365.
 */
function flow_esign_original_retention_days(): int
{
    $fallback = 365;
    $raw = $fallback;
    if (function_exists('flow_config')) {
        $cfg = flow_config();
        if (array_key_exists('esign_original_retention_days', $cfg)) {
            $raw = $cfg['esign_original_retention_days'];
        }
    }
    if (is_int($raw) || (is_string($raw) && preg_match('/\A[0-9]{1,4}\z/', trim($raw)) === 1)) {
        $days = (int) $raw;
        if ($days >= 1 && $days <= 3650) {
            return $days;
        }
    }

    return $fallback;
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_original_retention_reached(array $doc, string $key, DateTimeImmutable $now): bool
{
    $raw = trim((string) ($doc[$key] ?? ''));
    $when = $raw !== '' && function_exists('fullmakt_parse_time') ? fullmakt_parse_time($raw) : null;
    if (!$when instanceof DateTimeImmutable) {
        return false;
    }
    $days = flow_esign_original_retention_days();

    return !($now < $when->modify('+' . $days . ' days'));
}

/**
 * Originalet får tas bort när den signerade PDF:en är just den som byggdes
 * av den här filen. Annars ligger originalet kvar.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_signed_original_embedded(array $doc): bool
{
    if (strtolower(trim((string) ($doc['status'] ?? ''))) !== 'signed') {
        return false;
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    $wantSrc = strtolower(trim((string) ($doc['source_in_signed'] ?? '')));
    $wantSigned = strtolower(trim((string) ($doc['signed_sha256'] ?? '')));
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $wantSrc) || !preg_match('/^[a-f0-9]{64}$/', $wantSigned)) {
        return false;
    }
    if (!function_exists('fullmakt_original_pdf_path') || !function_exists('fullmakt_signed_pdf_path')) {
        return false;
    }
    // Originalet hämtas aldrig tillbaka för att gallras: saknas det på disk gäller S3-kopians sparade summa.
    $src = fullmakt_original_pdf_slot($token);
    $srcHash = is_file($src) ? (is_readable($src) ? hash_file('sha256', $src) : false) : ($doc['s3_original']['sha256'] ?? false);
    if (!is_string($srcHash) || !hash_equals($wantSrc, $srcHash)) {
        return false;
    }
    // Den signerade PDF:en måste däremot finnas på riktigt och hämtas ur S3 om disken saknar den.
    $signed = fullmakt_signed_pdf_path($token);
    $signedHash = is_file($signed) && is_readable($signed) ? hash_file('sha256', $signed) : false;
    if (!is_string($signedHash) || !hash_equals($wantSigned, $signedHash)) {
        return false;
    }
    $head = file_get_contents($signed, false, null, 0, 5);

    return $head === '%PDF-';
}

/**
 * Slutstatus som passerat retentionen. Utkast, väntande och giltiga skickade länkar ger tom sträng.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_original_drop_reason(array $doc, ?DateTimeImmutable $now = null): string
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === '' || $status === 'draft') {
        return '';
    }
    $now = $now ?? flow_esign_clock();
    if ($status === 'signed') {
        // Tiden först: kontrollen av filerna kan hämta den signerade PDF:en ur S3.
        return flow_esign_original_retention_reached($doc, 'signed_at', $now) && flow_esign_signed_original_embedded($doc) ? 'signed' : '';
    }
    if (!in_array($status, ['revoked', 'expired', 'pending', 'opened'], true)) {
        return '';
    }
    if (in_array($status, ['pending', 'opened'], true) && !fullmakt_is_expired($doc, $now)) {
        return '';
    }
    $raw = '';
    if ($status === 'revoked') {
        $raw = trim((string) ($doc['revoked_at'] ?? ''));
    }
    if ($raw === '') {
        $raw = trim((string) ($doc['expired_at'] ?? ''));
    }
    $when = $raw !== '' && function_exists('fullmakt_parse_time') ? fullmakt_parse_time($raw) : null;
    if (!$when instanceof DateTimeImmutable && function_exists('fullmakt_expires_at')) {
        $when = fullmakt_expires_at($doc);
    }
    if (!$when instanceof DateTimeImmutable) {
        return '';
    }
    $days = flow_esign_original_retention_days();
    if ($now < $when->modify('+' . $days . ' days')) {
        return '';
    }

    return $status === 'revoked' ? 'revoked' : 'expired';
}

/**
 * Tar bort högst $limit uppladdade original i originals/. Signerad PDF och JSON under signed/ rörs inte.
 * Varje körning läser 40 dokument och fortsätter där förra slutade; efter det sista fortsätter den från början.
 * Utkast, väntande och giltiga skickade länkar rörs inte, oavsett ålder.
 *
 * @return list<string> publika id för det som raderades
 */
function flow_esign_purge_originals(int $limit = 3): array
{
    $limit = max(1, min(5, $limit));
    flow_esign_boot_store();
    fullmakt_s3_sweep_strays();
    $docs = [];
    $driver = $cursorKey = $cursor = $next = '';
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_migrate_ident')) {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
            $cursorKey = flow_tenant_settings_key('esign_purge_cursor');
            $cursor = (string) flow_settings_value($pdo, $driver, $cursorKey);
            $rows = flow_fullmakt_purge_rows($pdo, $cursor);
            if (count($rows) < 40 && $cursor !== '') {
                // Slutet nått: fyll på från början, till och med markören.
                $rows = array_slice(array_merge($rows, array_filter(flow_fullmakt_purge_rows($pdo), static fn (array $row): bool => strcmp((string) $row['token'], $cursor) <= 0)), 0, 40);
            }
            $next = count($rows) === 40 ? (string) $rows[39]['token'] : '';
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $payload = json_decode((string) ($row['payload'] ?? ''), true);
                $doc = is_array($payload) ? $payload : [];
                $doc['token'] = (string) ($row['token'] ?? '');
                if (trim((string) ($row['status'] ?? '')) !== '') {
                    $doc['status'] = (string) $row['status'];
                }
                $docs[] = $doc;
            }
        } catch (Throwable) {
            $docs = [];
            $next = $cursor;
        }
    }
    // Reservvägen bara när SQL saknas. Med SQL och noll rader listas katalogen i onödan (fynd 21).
    if ($docs === [] && !(function_exists('fullmakt_sql_active') && fullmakt_sql_active()) && defined('FULLMAKT_ORIGINALS') && is_dir(FULLMAKT_ORIGINALS)) {
        $seen = 0;
        foreach (glob(FULLMAKT_ORIGINALS . '/*.pdf') ?: [] as $file) {
            if ($seen >= 40) {
                break;
            }
            $seen++;
            $token = preg_replace('/\.pdf$/', '', basename((string) $file)) ?? '';
            $doc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($token) : null;
            if (is_array($doc)) {
                $docs[] = $doc;
            }
        }
    }
    $deleted = [];
    $last = $cursor;
    foreach ($docs as $doc) {
        if (count($deleted) >= $limit) {
            $next = $last;
            break;
        }
        $last = (string) ($doc['token'] ?? '');
        $reason = flow_esign_original_drop_reason($doc);
        if ($reason === '') {
            continue;
        }
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
        if ($token === '' || !function_exists('fullmakt_original_pdf_path')) {
            continue;
        }
        $path = fullmakt_original_pdf_slot($token);
        $root = defined('FULLMAKT_ORIGINALS') ? realpath(FULLMAKT_ORIGINALS) : false;
        $file = is_file($path) ? realpath($path) : false;
        $inS3 = is_array($doc['s3_original'] ?? null);
        if (is_string($file) ? !is_string($root) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) : !$inS3) {
            continue;
        }
        if (!fullmakt_s3_delete($doc, 's3_original') || (is_string($file) && !@unlink($file))) {
            continue; // S3 svarar inte: allt ligger kvar till nästa körning
        }
        if ($inS3 && fullmakt_sql_active()) {
            // Går referensen inte att ta bort görs ett nytt försök nästa körning. Att radera ett borttaget objekt lyckas alltid.
            FullmaktRepository::on(flow_data_pdo())->forgetS3Original($token, (string) ($doc['s3_original']['key'] ?? ''));
            fullmakt_sql_cache_forget($token);
        }
        $public = function_exists('flow_fullmakt_signed_public_id')
            ? flow_fullmakt_signed_public_id($token)
            : substr(hash('sha256', $token), 0, 12);
        $deleted[] = $public;
        if (function_exists('fullmakt_log')) {
            fullmakt_log('esign-purge.log', 'original raderad id=' . $public . ' orsak=' . $reason);
        }
    }
    if ($pdo instanceof PDO && $next !== $cursor) {
        flow_settings_put($pdo, $driver, $cursorKey, $next);
    }

    return $deleted;
}
