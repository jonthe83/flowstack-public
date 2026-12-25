<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once __DIR__ . '/integrations.php';

/**
 * Vem som är inloggad, kodens fingeravtryck och diagnosen.
 * Ingen SQL här. who-picks läser SQL via loggfunktionen och filen via porten.
 */

/** Höj för att glömma alla sparade personval (session) vid nästa sidladdning. 4: Sam L ska inte ärva Sam W. */
const FLOW_WHO_VER = 4;
/** Hur länge ett personval i en adress (who=…) gäller utan att sessionen känner det. */
const FLOW_WHO_URL_TTL = 30 * 60;
const FLOW_WHO_DIAG_KEEP = 3 * 24 * 60 * 60;

/** @return array{ver:string,fp:?string,key:?string} */
function flow_who_cookie_info(?string $value = null): array
{
    $value = $value ?? (isset($_COOKIE[flow_auth_cookie_name()]) ? (string) $_COOKIE[flow_auth_cookie_name()] : null);
    $out = ['ver' => '', 'fp' => null, 'key' => null];
    if ($value === null || $value === '' || !function_exists('flow_auth_payload')) {
        return $out;
    }
    $payload = flow_auth_payload($value);
    if ($payload === null) {
        return $out;
    }
    $parts = function_exists('flow_auth_payload_parts') ? flow_auth_payload_parts($payload) : explode('.', $payload);
    $ver = (string) ($parts[0] ?? '');
    $out['ver'] = $ver;
    if ($ver === '3' || $ver === '4') {
        $fp = strtolower((string) ($parts[1] ?? ''));
        if (strlen($fp) === 16 && ctype_xdigit($fp)) {
            $out['fp'] = $fp;
        }
    } elseif ($ver === '2') {
        $entry = flow_auth_entry_by_email(flow_auth_decode_email_part((string) ($parts[1] ?? '')));
        $hash = is_array($entry) ? (string) ($entry['hash'] ?? '') : '';
        if ($hash !== '') {
            $out['fp'] = flow_auth_hash_fingerprint($hash);
        }
    }
    if ($out['fp'] !== null) {
        $out['key'] = 'fp:' . $out['fp'];
    } elseif ($ver === '1') {
        // v1 bär varken kod eller e-post; kakan byts aldrig ut, så den själv är nyckeln.
        $out['key'] = 'c1:' . substr(hash('sha256', $payload), 0, 16);
    }
    return $out;
}

function flow_who_picks_path(): string
{
    return flow_data_dir() . '/who-picks.json';
}

/** @return array<string, array{person:string,at:int}> */
function flow_who_picks_read(): array
{
    $jsonOnly = function_exists('flow_cutover_forces_json') && flow_cutover_forces_json('who_picks');
    if (!$jsonOnly && function_exists('flow_log_who_picks')) {
        $sql = flow_log_who_picks();
        if (is_array($sql)) {
            return $sql;
        }
    }
    if (!$jsonOnly && function_exists('flow_cutover_who_picks_map')) {
        $cut = flow_cutover_who_picks_map();
        if (is_array($cut)) {
            return $cut;
        }
    }
    return flow_who_picks_files()->read(flow_who_picks_path());
}

function flow_who_pick_save(string $key, string $personId): bool
{
    if ($key === '' || $personId === '') {
        return false;
    }
    $jsonOnly = function_exists('flow_cutover_forces_json') && flow_cutover_forces_json('who_picks');
    if (!$jsonOnly && function_exists('flow_log_who_pick_put') && flow_log_who_pick_put($key, $personId)) {
        return true;
    }
    if (!$jsonOnly && function_exists('flow_cutover_who_pick_put') && flow_cutover_who_pick_put($key, $personId)) {
        return true;
    }
    $path = flow_who_picks_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $map = flow_who_picks_read();
    $map[$key] = ['person' => $personId, 'at' => time()];

    return flow_who_picks_files()->write($path, $map);
}

function flow_who_person_by_id(string $id): ?array
{
    foreach (flow_people() as $row) {
        if (strcasecmp((string) $row['id'], $id) === 0) {
            return $row;
        }
    }
    return null;
}

/** Personen för förvalet i listorna. Bara inloggningen, aldrig ett webbläsarval. */
function flow_who_me_person(): ?array
{
    $person = function_exists('flow_auth_user_person') ? flow_auth_user_person() : null;

    return is_array($person) ? $person : null;
}

function flow_who_me_source(): string
{
    $src = function_exists('flow_auth_user_person_source') ? flow_auth_user_person_source() : '';

    return $src !== '' ? $src : 'none';
}

/** Namnet på den inloggade personen, även när stadsväljaren visar det andra bolaget. */
function flow_who_me_name(): string
{
    $me = flow_who_me_person();
    if (!is_array($me)) {
        return '';
    }

    return trim((string) ($me['name'] ?? ''));
}

/**
 * Namnet på den inloggade visas inte i Mina/Alla-rutan.
 * Okänd person får en egen rad på sidan, utan namn.
 */
function flow_who_scope_note_html(string $company, string $back = ''): string
{
    unset($company, $back);

    return '';
}

/** Engångsflytt: glöm alla sparade personval från före FLOW_WHO_VER. */
function flow_who_migrate(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if ((int) ($_SESSION['flow_who_ver'] ?? 0) === FLOW_WHO_VER) {
        return;
    }
    unset($_SESSION['flow_reminder_who'], $_SESSION['flow_ordrar_filter']);
    $_SESSION['flow_who_ver'] = FLOW_WHO_VER;
    $GLOBALS['_FLOW_WHO_MIGRATED'] = true;
}

/** who=… i adressen är färskt (klickat nyss) om ws= är högst FLOW_WHO_URL_TTL gammalt. */
function flow_who_url_fresh(): bool
{
    $ws = trim((string) ($_GET['ws'] ?? ''));
    if ($ws === '' || !ctype_digit($ws)) {
        return false;
    }
    $age = time() - (int) $ws;
    return $age >= -120 && $age <= FLOW_WHO_URL_TTL;
}

// ---- Diagnos --------------------------------------------------------------------------------

function flow_who_diag_path(): string
{
    return flow_data_dir() . '/who-diag.jsonl';
}

function flow_who_diag_note(string $page, ?string $who, string $source): void
{
    $GLOBALS['_FLOW_WHO_DIAG'] = ['page' => $page, 'who' => $who ?? 'Alla', 'src' => $source];
}

function flow_who_ua_family(string $ua): string
{
    $os = preg_match('/iPhone|iPad/i', $ua) ? 'iOS' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Mac OS X/i', $ua) ? 'Mac' : (preg_match('/Windows/i', $ua) ? 'Windows' : (preg_match('/Linux/i', $ua) ? 'Linux' : '?'))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/FxiOS|Firefox\//', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : '?')));
    if (stripos($ua, 'HeadlessChrome') !== false || stripos($ua, 'flow-verify') !== false) {
        $br = 'agent';
    }
    return $os . '/' . $br;
}

function flow_who_diag_record(): void
{
    $note = $GLOBALS['_FLOW_WHO_DIAG'] ?? null;
    if (!is_array($note)) {
        return;
    }
    // Påminnelser sätter noteringen på varje sidvisning. Omskrivningen av
    // diagnosfilen ska inte hålla webbläsaren: svaret är redan byggt.
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    $info = flow_who_cookie_info();
    $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
    $me = flow_who_me_person();
    $row = [
        'at' => date('Y-m-d H:i:s'),
        'page' => $note['page'],
        'm' => strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')),
        'intent' => (string) ($_GET['intent'] ?? ''),
        'co' => flow_selected_company(),
        'ver' => $info['ver'],
        'fp' => $info['fp'],
        'key' => $info['key'] !== null && str_starts_with($info['key'], 'c1:') ? $info['key'] : null,
        'email' => $email,
        'me' => $me['id'] ?? null,
        'me_src' => flow_who_me_source(),
        'why' => function_exists('flow_who_identity_reason') ? flow_who_identity_reason() : '',
        'who' => $note['who'],
        'who_src' => $note['src'],
        'q_who' => array_key_exists('who', $_GET) ? (string) $_GET['who'] : null,
        'picker' => !empty($GLOBALS['_FLOW_WHO_PICKER_SHOWN']),
        'ws' => array_key_exists('ws', $_GET),
        'migrated' => !empty($GLOBALS['_FLOW_WHO_MIGRATED']),
        'ua' => flow_who_ua_family((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
    ];
    $jsonOnly = function_exists('flow_cutover_forces_json') && flow_cutover_forces_json('who_diag');
    if (!$jsonOnly && function_exists('flow_log_who_diag_append') && flow_log_who_diag_append($row)) {
        return;
    }
    if (!$jsonOnly && function_exists('flow_cutover_who_diag_sql') && flow_cutover_who_diag_sql($row)) {
        return;
    }
    $path = flow_who_diag_path();
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) {
        return;
    }
    $keep = [];
    if (is_file($path)) {
        $cut = date('Y-m-d H:i:s', time() - FLOW_WHO_DIAG_KEEP);
        foreach (array_slice((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -3000) as $line) {
            $old = json_decode((string) $line, true);
            if (is_array($old) && (string) ($old['at'] ?? '') >= $cut) {
                $keep[] = $line;
            }
        }
    }
    $keep[] = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($path, implode("\n", $keep) . "\n", LOCK_EX);
}
