<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
if (is_file(__DIR__ . '/bugg_github.php')) { require_once __DIR__ . '/bugg_github.php'; }

const FLOW_BUG_MAX_BYTES = 5 * 1024 * 1024;
const FLOW_BUG_TYPES = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
];

function flow_bug_reports_dir(): string
{
    $private = flow_data_dir() . '/bug-reports';
    $legacy = flow_public_data_dir() . '/bug-reports';
    if (!is_dir($private) && is_dir($legacy)) {
        $parent = dirname($private);
        if (!is_dir($parent)) {
            @mkdir($parent, 0775, true);
        }
        if (!@rename($legacy, $private) && is_dir($legacy) && !is_dir($private)) {
            $parentReady = is_dir($parent) && is_writable($parent);
            if (!$parentReady) {
                return $legacy;
            }
        }
    }
    return $private;
}

function flow_bug_uploads_dir(): string
{
    return flow_bug_reports_dir() . '/uploads';
}

function flow_bug_deny_htaccess(string $dir): void
{
    $path = $dir . '/.htaccess';
    if (is_file($path)) {
        return;
    }
    @file_put_contents($path, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
}

function flow_bug_ensure_dirs(): void
{
    foreach ([flow_bug_reports_dir(), flow_bug_uploads_dir()] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Kunde inte spara rapporten.');
        }
        flow_bug_deny_htaccess($dir);
    }
}

function flow_bug_new_id(): string
{
    return gmdate('Ymd') . '-' . bin2hex(random_bytes(8));
}

function flow_bug_id_ok(string $id): bool
{
    return (bool) preg_match('/^[0-9]{8}-[a-f0-9]{16}$/', $id);
}

function flow_bug_report_path(string $id): string
{
    return flow_bug_reports_dir() . '/' . $id . '.json';
}

function flow_bug_reporter(): string
{
    $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
    if ($email) {
        $person = function_exists('flow_login_identity') ? (flow_login_identity(false)['person'] ?? null) : null;
        $name = is_array($person) ? trim((string) ($person['name'] ?? '')) : '';
        return $name !== '' ? $name . ' <' . $email . '>' : $email;
    }
    return '';
}

function flow_bug_normalize_page_url(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (strlen($raw) > 2000) {
        throw new InvalidArgumentException('Adressen är för lång.');
    }
    if (preg_match('/^(javascript|data|vbscript):/i', $raw)) {
        throw new InvalidArgumentException('Ogiltig adress.');
    }
    return $raw;
}

function flow_bug_normalize_description(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        throw new InvalidArgumentException('Beskriv felet.');
    }
    if (function_exists('mb_strlen') ? mb_strlen($raw, 'UTF-8') > 20000 : strlen($raw) > 20000) {
        throw new InvalidArgumentException('Beskrivningen är för lång.');
    }
    return $raw;
}

function flow_bug_upload_ext(array $file): ?string
{
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE || !isset($file['tmp_name']) || !is_string($file['tmp_name']) || $file['tmp_name'] === '') {
        return null;
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Skärmdumpen är för stor (max 5 MB).');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Kunde inte läsa skärmdumpen.');
    }
    $tmp = $file['tmp_name'];
    if (!is_uploaded_file($tmp) && PHP_SAPI !== 'cli') {
        throw new InvalidArgumentException('Kunde inte läsa skärmdumpen.');
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size < 1 || $size > FLOW_BUG_MAX_BYTES) {
        throw new InvalidArgumentException('Skärmdumpen är för stor (max 5 MB).');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmp);
    $ext = FLOW_BUG_TYPES[$mime] ?? null;
    if ($ext === null) {
        throw new InvalidArgumentException('Skärmdump ska vara png, jpg eller webp.');
    }
    $info = @getimagesize($tmp);
    if (!is_array($info)) {
        throw new InvalidArgumentException('Skärmdump ska vara png, jpg eller webp.');
    }
    return $ext;
}

function flow_bug_write_json(string $path, array $row): void
{
    $json = json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Kunde inte spara rapporten.');
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        throw new RuntimeException('Kunde inte spara rapporten.');
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Kunde inte spara rapporten.');
    }
}

function flow_bug_read(string $id): ?array
{
    if (!flow_bug_id_ok($id)) {
        return null;
    }
    $path = flow_bug_report_path($id);
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : null;
}

/** Gränser per fönster (sekunder). Test kan skriva över med $GLOBALS['_FLOW_BUG_RATE_LIMITS'] = ['user' => n, 'tenant' => n, 'window' => s]. */
function flow_bug_rate_limits(): array
{
    $o = is_array($GLOBALS['_FLOW_BUG_RATE_LIMITS'] ?? null) ? $GLOBALS['_FLOW_BUG_RATE_LIMITS'] : [];

    return ['user' => (int) ($o['user'] ?? 5), 'tenant' => (int) ($o['tenant'] ?? 20), 'window' => (int) ($o['window'] ?? 600)];
}

/** Räknar rapporter från idag och igår (rapportens id börjar med datum). Anropas under .submit.lock. */
function flow_bug_rate_check(string $reporter, int $tenantId): void
{
    $lim = flow_bug_rate_limits();
    $since = time() - $lim['window'];
    $byUser = 0;
    $byTenant = 0;
    foreach ([gmdate('Ymd'), gmdate('Ymd', time() - 86400)] as $day) {
        foreach (glob(flow_bug_reports_dir() . '/' . $day . '-*.json') ?: [] as $file) {
            $row = flow_bug_read(basename($file, '.json'));
            $t = is_array($row) ? strtotime((string) ($row['created_at'] ?? '')) : false;
            if ($t === false || $t < $since) {
                continue;
            }
            $byTenant += (int) ($row['tenant_id'] ?? 1) === $tenantId ? 1 : 0;
            $byUser += $reporter !== '' && (string) ($row['reporter'] ?? '') === $reporter ? 1 : 0;
        }
    }
    if ($reporter !== '' && $byUser >= $lim['user']) {
        throw new InvalidArgumentException('Du har skickat många rapporter nyss. Vänta en stund och försök igen.');
    }
    if ($byTenant >= $lim['tenant']) {
        throw new InvalidArgumentException('Det har kommit många rapporter från er nyss. Vänta en stund och försök igen.');
    }
}

function flow_bug_submit(array $post, array $files): string
{
    // Maskas innan något sparas: mejl, telefon, personnummer och token-liknande strängar. Fritext: citat («Spara order 5») står kvar.
    $description = flow_log_mask_strict(flow_bug_normalize_description((string) ($post['description'] ?? '')), false);
    $pageUrl = flow_bug_normalize_page_url((string) ($post['page_url'] ?? ''));
    if ($pageUrl !== null) {
        $pageUrl = flow_bug_redact_url($pageUrl) ?? flow_log_mask_strict($pageUrl);
    }
    $file = is_array($files['screenshot'] ?? null) ? $files['screenshot'] : [];
    $ext = flow_bug_upload_ext($file);

    flow_bug_ensure_dirs();
    $reporter = flow_bug_reporter();
    $tenantId = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
    $lock = @fopen(flow_bug_reports_dir() . '/.submit.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Kunde inte spara rapporten.');
    }
    try {
        flow_bug_rate_check($reporter, $tenantId);
        $id = flow_bug_new_id();
        $created = flow_iso(flow_now());
        $screenshotName = null;
        if ($ext !== null) {
            $screenshotName = $id . '.' . $ext;
            $dest = flow_bug_uploads_dir() . '/' . $screenshotName;
            $tmp = (string) ($file['tmp_name'] ?? '');
            $moved = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, $dest) : @copy($tmp, $dest);
            if (!$moved || !is_file($dest)) {
                throw new RuntimeException('Kunde inte spara skärmdumpen.');
            }
            @chmod($dest, 0600);
        }

        $row = [
            'id' => $id,
            'created_at' => $created,
            'reporter' => $reporter,
            'tenant_id' => $tenantId,
            'tenant_name' => flow_bug_tenant_name($tenantId),
            'description' => $description,
            'page_url' => $pageUrl,
            'screenshot' => $screenshotName,
            'github_status' => 'pending',
            'github_issue_number' => null,
            'github_issue_url' => null,
            'github_error' => null,
            'github_synced_at' => null,
        ];
        flow_bug_write_json(flow_bug_report_path($id), $row);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    // GitHub är enda vägen (ingen webhook till Einstein). Fel eller nått tak stoppar aldrig kvittot: rapporten ligger kvar och synkas av tick.
    try {
        $how = flow_bug_github_create($row, true, 6);
    } catch (Throwable $e) {
        error_log('bugg github ' . $e::class);
        $row['github_status'] = 'failed';
        $row['github_error'] = 'fel';
        $how = 'failed';
    }
    flow_bug_write_json(flow_bug_report_path($id), $row);

    return $how === 'created' || $how === 'existing' ? 'Skickad.' : 'Sparad.';
}

function flow_bug_send_file(string $id): void
{
    $row = flow_bug_read($id);
    $name = is_array($row) ? trim((string) ($row['screenshot'] ?? '')) : '';
    // Bilagan hör till rapportens kund. Där får admin och rapportören själv hämta den; ingen annan.
    $sameTenant = is_array($row) && (int) ($row['tenant_id'] ?? 1) === (function_exists('flow_tenant_id') ? flow_tenant_id() : 1);
    $reporter = is_array($row) ? (string) ($row['reporter'] ?? '') : '';
    $allowed = $sameTenant && ((function_exists('flow_is_admin') && flow_is_admin()) || ($reporter !== '' && $reporter === flow_bug_reporter()));
    if (!$allowed || $name === '' || !preg_match('/^[0-9]{8}-[a-f0-9]{16}\.(png|jpg|webp)$/', $name)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Hittades inte.';
        exit;
    }
    $path = flow_bug_uploads_dir() . '/' . $name;
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Hittades inte.';
        exit;
    }
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
