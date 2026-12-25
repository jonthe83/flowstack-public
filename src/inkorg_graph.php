<?php

declare(strict_types=1);

/**
 * Inkorg via Microsoft Graph (ersätter Help Scout som källa).
 * Läser kontakt@company.example.com och kontakt@branch.example.com. Skickar via sendMail
 * bara när en användare trycker Skicka (inställning send_enabled, standard på).
 *
 * Hemlighet (aldrig git/loggar/backup): tenant_secrets 'm365' (krypterad) när raden finns, annars
 *   data/.private/tenants/{id}/graph/m365.json {"tenant_id","client_id","client_secret","client_state"}
 * Tillstånd: token-cachen i tenant_secrets 'm365_token' när m365 ligger i SQL, annars
 * data/.private/tenants/{id}/graph/m365-token.json. inkorg/graph-state.json (prenumerationer, deltaLinks, conversationId → ärende).
 * Läsning importerar aldrig filerna till SQL: det gör bara secrets.migrate med mode=write.
 */

require_once __DIR__ . '/Inbox/Repository/RestRepository.php';
require_once __DIR__ . '/tenant_secrets.php';
require_once __DIR__ . '/mail_queue/AttachmentRefs.php';
require_once __DIR__ . '/mail_accounts/M365App.php';
require_once __DIR__ . '/mail_accounts/M365Accounts.php';
require_once __DIR__ . '/mail_accounts/M365Send.php';
require_once __DIR__ . '/inkorg_graph_skrappost.php';

const FLOW_GRAPH_HOOK_URL = 'https://flowstack.example.test/index.php?graph_hook=1';

/** Hook-adressen: public_base + base_path ur config, annars konstanten ovan. */
function flow_graph_hook_url(): string
{
    return function_exists('flow_public_url') ? flow_public_url('index.php?graph_hook=1') : FLOW_GRAPH_HOOK_URL;
}
const FLOW_GRAPH_DELTA_RECOVERY_PAGES = 20;
const FLOW_GRAPH_DELTA_RECOVERY_SECONDS = 25;
const FLOW_GRAPH_BACKFILL_FRESH_SEC = 1800;

/** Webhook-kön slutar försöka efter så här många misslyckade intag. Raden ligger kvar. */
const FLOW_GRAPH_HOOK_ATTEMPTS = 8;

/** Första gången ett mejl ses inom två dygn ska ett lead fortfarande få offert och påminnelse. Äldre historik förblir tyst. */
const FLOW_GRAPH_LEAD_CATCHUP_SEC = 172800;

/**
 * Kund > 1 efter ett kundbyte (flow_tenant_enter släpper anslutningen): öppnar butiken så att bolag och personer läses ur kundens
 * egna SQL-rader. Utan den läser flow_tenant_config_load() ingenting och bolagskatalogen faller tillbaka på installationens
 * config, alltså flows brevlåda.
 */
function flow_graph_tenant_ready(): void
{
    if (flow_graph_tenant() > 1 && function_exists('flow_store')) {
        try {
            flow_store()->pdo();
        } catch (Throwable) {
        }
    }
}

function flow_graph_mailboxes(): array
{
    flow_graph_tenant_ready();
    // Kundens brevlådor per bolag (kroken mail_company, del graph_mailboxes; Flow: hq och branch ur bolagskatalogen).
    $ext = function_exists('flow_ext_mail_part') ? flow_ext_mail_part('graph_mailboxes') : null;
    if (is_array($ext)) {
        return $ext;
    }
    // Utan krok: bara kundens egna bolagsrader, aldrig någon annans config eller standardbolag.
    try {
        $sql = flow_tenant_config_load()['companies'] ?? [];
    } catch (Throwable) {
        $sql = [];
    }
    $out = [];
    foreach (is_array($sql) ? $sql : [] as $id => $row) {
        $out[(string) $id] = strtolower(trim((string) (is_array($row) ? ($row['contact_email'] ?? '') : '')));
    }

    return $out;
}

/** Mejlboxar som läses in via Graph: bolag som ligger i Help Scout hoppas över. */
function flow_graph_ingest_mailboxes(): array
{
    return array_filter(flow_graph_mailboxes(), fn($co) => !function_exists('flow_inkorg_company_live') || flow_inkorg_company_live((string) $co), ARRAY_FILTER_USE_KEY);
}

/**
 * Brevlådor som pollas och tas in via Graph: alla bolagets lådor utom graph_poll_skip (kroken mail_company).
 * Oberoende av om bolaget är live (flow_graph_ingest_mailboxes styr bara skicka): ett bolag som ligger i Help Scout
 * kan ändå läsas in under en parallellperiod, då utan automatik (se flow_graph_ingest_message).
 */
function flow_graph_poll_mailboxes(?array $accounts = null): array
{
    // Kopplade M365-konton (Mejlkonton PR4) läggs bara här, aldrig i flow_graph_mailboxes(): de läses in men blir ingen avsändare
    // (system_mail, transport, skicka, svarsutkast). Avsändarvägen öppnas i PR5. Kontot vinner över ett bolag utan egen adress
    // (add kräver att bolaget saknar brevlåda). Tom för kund 1 och kunder med egen app.
    $boxes = array_replace(flow_graph_mailboxes(), array_map(static fn (array $b): string => $b['address'], $accounts ?? flow_m365_account_boxes()));
    $skip = function_exists('flow_ext_mail_part') ? flow_ext_mail_part('graph_poll_skip') : null;
    foreach (is_array($skip) ? $skip : [] as $company) {
        unset($boxes[(string) $company]);
    }
    return $boxes;
}

/** Kunden som körs nu (1 när tenantläget är av). */
function flow_graph_tenant(): int
{
    return max(1, flow_tenant_config_tenant());
}

/**
 * Sökväg till en fil bland Graph-hemligheterna. Nycklarna (m365.json) och token-cachen (m365-token.json) ligger per kund
 * under tenants/{id}/graph/ (KOM-83). Allt annat (till exempel postmark.json) ligger kvar i secrets/.
 * Additiv kopia, aldrig radering: kund 1 en gång från secrets/<namn> (när nya filen saknas eller är tom); kund > 1 (bara
 * m365.json) från sin egen secrets/m365-tenant-{id}.json (deployens fil, följer ett giltigt nyckelbyte), aldrig flows filer. I isolationsläge ingen gammal källa.
 */
function flow_graph_secret_path(string $name): string
{
    if ($name !== 'm365.json' && $name !== 'm365-token.json') {
        return flow_data_dir() . '/secrets/' . $name;
    }
    $iso = function_exists('flow_isolation_active') && flow_isolation_active();
    $t = flow_graph_tenant();
    $rel = 'graph/' . $name;
    if ($t === 1) {
        return flow_tenant_private_file($rel, $iso ? [] : [flow_data_dir() . '/secrets/' . $name]);
    }
    $path = flow_tenant_private_file($rel, []);
    if ($iso || $name !== 'm365.json') {
        return $path;
    }
    // Deployen skriver kundens fil i secrets/ vid varje skarp deploy. En giltig, ändrad fil kopieras in (så nyckelbyte via
    // deploy går igenom som förut); en trasig eller tom fil rör aldrig kopian. Gamla filen raderas aldrig.
    $old = flow_data_dir() . '/secrets/m365-tenant-' . $t . '.json';
    $raw = is_file($old) && is_readable($old) ? (string) @file_get_contents($old) : '';
    $dec = json_decode($raw, true);
    if (!is_array($dec) || $dec === []) {
        return $path;
    }
    if (is_file($path) && (int) @filesize($path) > 0 && hash_equals(hash('sha256', $raw), hash_file('sha256', $path) ?: '')) {
        return $path;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return $old;
    }
    $mask = umask(0077);
    $ok = flow_shield_write_file($path, $raw);
    umask($mask);
    if ($ok) {
        @chmod($path, 0600);
    }

    return is_file($path) && (int) @filesize($path) > 0 ? $path : $old;
}

/** graph_daily och graph_poll bor bara i SQL. Filen läses högst en gång, när tabellraden saknas, och skrivs aldrig. */
function flow_graph_sql_only_id(string $p): string
{
    return match (basename($p)) {
        'graph-daily.json' => 'graph_daily',
        'graph-poll.json' => 'graph_poll',
        default => '',
    };
}

/** @return array<string, mixed> */
function flow_graph_sql_only_read(string $id, string $p): array
{
    if (!function_exists('flow_remain_doc_get')) {
        return [];
    }
    $doc = flow_remain_doc_get($id);
    if (is_array($doc)) {
        return $doc;
    }
    // Engångsimport: raden saknas, så filen från före bytet är enda källan. Filerna är kund 1:s.
    $old = flow_graph_tenant() === 1 && is_file($p) ? json_decode((string) file_get_contents($p), true) : null;
    if (!is_array($old) || $old === []) {
        return [];
    }
    flow_remain_doc_put($id, $old);

    return $old;
}

function flow_graph_json_read(string $p): array
{
    // Kund > 1: bara SQL (egen nyckel per kund), aldrig kund 1:s filer eller dess SQL-rader.
    if (flow_graph_tenant() > 1) {
        $id = function_exists('flow_cutover_graph_id') ? flow_cutover_graph_id($p) : '';

        return $id !== '' && function_exists('flow_remain_doc_get') ? (flow_remain_doc_get($id) ?? []) : [];
    }
    $sqlId = flow_graph_sql_only_id($p);
    if ($sqlId !== '') {
        return flow_graph_sql_only_read($sqlId, $p);
    }
    $graphId = function_exists('flow_cutover_graph_id') ? flow_cutover_graph_id($p) : '';
    if ($graphId === 'graph_state' && function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('graph_state') === 'sql' && function_exists('flow_remain_doc_get')) {
        $doc = flow_remain_doc_get('graph_state');
        if (is_array($doc)) {
            return $doc;
        }
    }
    if (function_exists('flow_cutover_graph_read')) {
        $sql = flow_cutover_graph_read($p);
        if (is_array($sql)) {
            return $sql;
        }
    }
    if (function_exists('flow_isolation_guard_path')) {
        flow_isolation_guard_path($p);
    }
    $d = is_file($p) ? json_decode((string) file_get_contents($p), true) : null;
    return is_array($d) ? $d : [];
}

function flow_graph_json_write(string $p, array $d): bool
{
    if (flow_graph_tenant() > 1) {
        $id = function_exists('flow_cutover_graph_id') ? flow_cutover_graph_id($p) : '';

        return $id !== '' && function_exists('flow_remain_doc_put') && flow_remain_doc_put($id, $d);
    }
    $sqlId = flow_graph_sql_only_id($p);
    if ($sqlId !== '') {
        return function_exists('flow_remain_doc_put') && flow_remain_doc_put($sqlId, $d);
    }
    $graphId = function_exists('flow_cutover_graph_id') ? flow_cutover_graph_id($p) : '';
    if ($graphId === 'graph_state' && function_exists('flow_remain_sql_mode')) {
        if (flow_remain_sql_mode('graph_state') === 'json') {
            flow_graph_json_write_file($p, $d);

            return true;
        }
        if (function_exists('flow_remain_doc_put') && flow_remain_doc_put('graph_state', $d)) {
            return true;
        }
    }
    // graph_status läser SQL först. En lyckad SQL-skrivning lämnar filen orörd.
    if (function_exists('flow_cutover_graph_write') && flow_cutover_graph_write($p, $d)) {
        return true;
    }
    $graphId = function_exists('flow_cutover_graph_id') ? flow_cutover_graph_id($p) : '';
    if ($graphId !== '' && function_exists('flow_data_type_forced') && flow_data_type_forced('sql', $graphId)) {
        return true;
    }
    flow_graph_json_write_file($p, $d);

    return true;
}

function flow_graph_json_write_file(string $p, array $d): void
{
    if (flow_graph_tenant() > 1) {
        return;
    }
    if (!is_dir(dirname($p))) {
        @mkdir(dirname($p), 0700, true);
    }
    $tmp = $p . '.tmp';
    file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($tmp, 0600);
    @rename($tmp, $p);
}

/**
 * Uppslag i tenant_secrets utan import från fil. I isolationsläge aldrig SQL (unavailable).
 *
 * @return array{status: string, value: array<string, mixed>|null}
 */
function flow_graph_secret_sql(string $name): array
{
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return ['status' => 'unavailable', 'value' => null];
    }

    return flow_secret_lookup_cached($name);
}

/**
 * Kund > 1: kundens egen fil tenants/<id>/graph/m365.json (engångskopia av deployens secrets/m365-tenant-<id>.json, egen Entra-app, aldrig flows m365.json) importeras krypterat
 * till tenant_secrets 'm365' när raden saknas eller filens sha256 ändrats sedan importen. Raden med status error skrivs
 * aldrig över, och i isolationsläget importeras inget. Nyckelbyte rensar token-cachen. Ger raden efter importen.
 *
 * @param array{status: string, value: array<string, mixed>|null, fp?: string|null} $sql
 * @return array{status: string, value: array<string, mixed>|null, fp?: string|null}
 */
function flow_graph_tenant_file_import(array $sql): array
{
    $t = flow_graph_tenant();
    $file = flow_graph_tenant_file();
    if ($t <= 1 || $file === '' || $sql['status'] === 'error' || $sql['status'] === 'unavailable'
        || (function_exists('flow_isolation_active') && flow_isolation_active())) {
        return $sql;
    }
    $sha = flow_graph_tenant_file_sha($file);
    // shared_app-raden (Mejlkonton PR3b) saknar fp och får inte skrivas över av en nyckelfil.
    if ($sha === '' || ($sql['status'] === 'ok' && (($sql['fp'] ?? null) === $sha || ($sql['value']['shared_app'] ?? false) === true))) {
        return $sql;
    }
    $raw = json_decode((string) @file_get_contents($file), true);
    if (!is_array($raw)) {
        return $sql;
    }
    $new = [];
    foreach (['tenant_id', 'client_id', 'client_secret'] as $k) {
        $new[$k] = trim((string) ($raw[$k] ?? ''));
        if ($new[$k] === '') {
            return $sql;
        }
    }
    $old = $sql['status'] === 'ok' && is_array($sql['value']) ? $sql['value'] : [];
    $state = trim((string) ($raw['client_state'] ?? ''));
    $new['client_state'] = $state !== '' ? $state : ((string) ($old['client_state'] ?? '') !== '' ? (string) $old['client_state'] : bin2hex(random_bytes(24)));
    $new['saved_at'] = date('c');
    flow_secret_reopen_pdo();
    if (!flow_secret_put('m365', $new + [FLOW_SECRET_FILE_FP => $sha])) {
        return ['status' => 'error', 'value' => null];
    }
    if ($old !== [] && ($old['tenant_id'] ?? '') . ($old['client_id'] ?? '') . ($old['client_secret'] ?? '') !== $new['tenant_id'] . $new['client_id'] . $new['client_secret']) {
        flow_graph_token_forget();
        flow_secret_delete('m365_token');
    }

    return flow_graph_secret_sql('m365');
}

/** Sökvägen till kundens egen nyckelfil. Tom för kund 1 (som har m365.json). */
function flow_graph_tenant_file(): string
{
    $t = flow_graph_tenant();

    return $t > 1 ? flow_graph_secret_path('m365.json') : '';
}

/** sha256 av kundens nyckelfil, tom när den saknas. Läses om bara när mtime eller storlek ändrats. */
function flow_graph_tenant_file_sha(string $file): string
{
    static $memo = [];
    clearstatcache(true, $file);
    $st = is_file($file) ? @stat($file) : false;
    if (!$st) {
        return '';
    }
    $k = $file . "\0" . (int) $st['mtime'] . '/' . (int) $st['size'];
    if (!isset($memo[$k])) {
        $c = @file_get_contents($file);
        $memo[$k] = is_string($c) ? hash('sha256', $c) : '';
    }

    return $memo[$k];
}

/** SQL-raden 'm365' när den går att läsa, annars m365.json som förut (bara tenant 1; andra kunder: egen rad, aldrig m365.json). */
function flow_graph_config(): array
{
    $sql = flow_graph_tenant_file_import(flow_graph_secret_sql('m365'));
    $c = $sql['status'] === 'ok' && is_array($sql['value']) ? $sql['value'] : (flow_secret_file_fallback() ? flow_graph_json_read(flow_graph_secret_path('m365.json')) : []);
    // Flowstacks delade app (Mejlkonton PR3b): bara kund > 1. Raden har shared_app och ingen client_secret; appens nycklar ur m365-app.json.
    if (flow_graph_tenant() > 1 && ($c['shared_app'] ?? false) === true) {
        $app = empty($c['disabled']) ? flow_m365_app_config() : null;
        if ($app === null) {
            return []; // frånkopplad eller appfilen saknas: fail closed
        }
        $c['client_id'] = $app['client_id'];
        $c['client_secret'] = $app['client_secret'];
    }
    foreach (['tenant_id', 'client_id', 'client_secret'] as $k) {
        if (trim((string) ($c[$k] ?? '')) === '') {
            return [];
        }
    }
    return $c;
}

function flow_graph_configured(): bool
{
    return flow_graph_config() !== [];
}

/**
 * Sparar nycklarna. client_state skapas om den saknas. Inget ekas tillbaka.
 * Ligger 'm365' redan i tenant_secrets sparas den där (krypterat, ingen fil). Annars m365.json som förut.
 * Andra kunder än tenant 1 sparar alltid i sin rad och läser eller skriver aldrig flows filer.
 * En rad som finns men inte går att läsa (error) skrivs inte över av filen: då sparas inget.
 */
function flow_graph_secret_save(array $in): array
{
    $sql = flow_graph_tenant_file_import(flow_graph_secret_sql('m365'));
    if ($sql['status'] === 'error') {
        return ['ok' => false, 'error' => 'Nycklarna i databasen går inte att läsa. Inget sparades.'];
    }
    // Delad app (Mejlkonton PR3b, bara kund > 1 så att tenant 1 är byte-identisk): en egen nyckelsparning skulle skriva över raden utan att släppa claimen. Efter frånkoppling (disabled) går det.
    if (flow_graph_tenant() > 1 && $sql['status'] === 'ok' && is_array($sql['value']) && ($sql['value']['shared_app'] ?? false) === true && ($sql['value']['disabled'] ?? false) !== true) {
        return ['ok' => false, 'error' => 'Microsoft 365 är kopplat med Flowstacks delade app. Koppla från först.'];
    }
    $file = flow_secret_file_fallback();
    // I isolationsläget skrivs inga nycklar i SQL (samma spärr som secrets.migrate).
    if (!$file && function_exists('flow_isolation_active') && flow_isolation_active()) {
        return ['ok' => false, 'error' => 'Nycklarna kunde inte sparas.'];
    }
    $inSql = $sql['status'] === 'ok' && is_array($sql['value']);
    $old = $inSql ? $sql['value'] : ($file ? flow_graph_json_read(flow_graph_secret_path('m365.json')) : []);
    $new = [];
    foreach (['tenant_id', 'client_id', 'client_secret'] as $k) {
        $new[$k] = trim((string) ($in[$k] ?? ($old[$k] ?? '')));
        if ($new[$k] === '') {
            return ['ok' => false, 'error' => $k . ' saknas.'];
        }
    }
    $new['client_state'] = (string) ($old['client_state'] ?? '') !== '' ? (string) $old['client_state'] : bin2hex(random_bytes(24));
    $new['saved_at'] = date('c');
    if ($inSql || !$file) {
        flow_secret_reopen_pdo();
        // Kund > 1: filens sha256 med i värdet, så en äldre fil på disk inte skriver över UI-sparade nycklar före nästa deploy.
        $fileSha = flow_graph_tenant_file() !== '' ? flow_graph_tenant_file_sha(flow_graph_tenant_file()) : '';
        if (!flow_secret_put('m365', $new + ($fileSha !== '' ? [FLOW_SECRET_FILE_FP => $fileSha] : []))) {
            return ['ok' => false, 'error' => 'Nycklarna kunde inte sparas.'];
        }
    } else {
        flow_graph_json_write(flow_graph_secret_path('m365.json'), $new);
    }
    // Token-cachen hör till de gamla nycklarna: bort både i SQL och på disk.
    flow_graph_token_forget();
    if ($inSql || !$file || flow_graph_secret_sql('m365_token')['status'] === 'ok') {
        flow_secret_reopen_pdo();
        flow_secret_delete('m365_token');
    }
    if ($file) {
        @unlink(flow_graph_secret_path('m365-token.json'));
    }
    return ['ok' => true, 'saved' => true];
}

/** Feltext utan hemligheter. curl_error innehåller inte Authorization. */
function flow_graph_http_note(array $r): string
{
    if ((int) ($r['code'] ?? 0) !== 0 || empty($r['transport'])) {
        return '';
    }
    $errno = (int) ($r['curl_errno'] ?? 0);
    $ms = (int) ($r['ms'] ?? 0);
    $err = trim(str_replace(["\r", "\n"], ' ', (string) ($r['curl_error'] ?? '')));
    if (strlen($err) > 160) {
        $err = substr($err, 0, 160);
    }
    if (!empty($r['budget_cut']) && $errno === 28) {
        return ' tidsbudget graph ms=' . $ms . ' cap=' . (int) ($r['cap'] ?? 0);
    }
    $note = ' curl_errno=' . $errno . ' ms=' . $ms;
    if ($err !== '') {
        $note .= ' ' . $err;
    }

    return $note;
}

/**
 * @param array<string, mixed> $r
 * @return array{ok: false, error: string, transport?: true, blocked?: true}
 */
function flow_graph_fail(string $prefix, array $r): array
{
    $out = ['ok' => false, 'error' => $prefix . (int) ($r['code'] ?? 0) . flow_graph_http_note($r)];
    if (!empty($r['transport'])) {
        $out['transport'] = true;
    }
    if (!empty($r['blocked'])) {
        $out['blocked'] = true;
    }

    return $out;
}

/**
 * Reply som inte är HTTP 202 och inte ett tydligt 4xx/5xx.
 * Timeout (kod 0) kan redan vara mottagen. Då får ingen andra kopia gå via sendMail.
 *
 * @param array<string, mixed> $r
 */
function flow_graph_reply_uncertain(array $r): bool
{
    $code = (int) ($r['code'] ?? 0);
    if ($code === 202) {
        return false;
    }

    return !empty($r['transport']) || $code < 400;
}

/**
 * @param array<string, mixed> $r
 * @return array{ok: false, error: string, transport?: true, blocked?: true}
 */
function flow_graph_reply_uncertain_fail(array $r): array
{
    $code = (int) ($r['code'] ?? 0);
    $fail = ['ok' => false, 'error' => 'graph ' . $code];
    if (!empty($r['transport']) || $code === 0) {
        $fail['transport'] = true;
    }
    if (!empty($r['blocked'])) {
        $fail['blocked'] = true;
    }

    return $fail;
}

function flow_graph_http_log_zero(string $method, string $url, int $errno, string $error, int $ms, bool $blocked, bool $budgetCut = false, int $cap = 0): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    if ($blocked && strtoupper($method) !== 'POST') {
        return;
    }
    $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
    $err = trim(str_replace(["\r", "\n"], ' ', $error));
    if (strlen($err) > 180) {
        $err = substr($err, 0, 180);
    }
    $line = 'graph http status 0'
        . ($blocked ? ' blocked=1' : '')
        . ($budgetCut ? ' tidsbudget graph' : ' curl_errno=' . $errno . ' curl_error=' . $err)
        . ' ms=' . $ms
        . ($budgetCut ? ' cap=' . $cap : '')
        . ' method=' . strtoupper($method)
        . ($host !== '' ? ' host=' . $host : '');
    $timing = (string) ($GLOBALS['_FLOW_CURL_LAST_TIMING'] ?? '');
    unset($GLOBALS['_FLOW_CURL_LAST_TIMING']);
    if ($timing !== '' && !$blocked) {
        $line .= ' ' . $timing;
    }
    // Budgetkapad GET: förväntad utgång (deltat tar upp där det slutade nästa tick), grönt.
    flow_log_app_error('inkorg', $line, $budgetCut ? ['level' => 'info'] : []);
}

/**
 * Tidsbudget som tog slut innan anropet startade. Inte ett transportfel.
 * drain = tickens offertkö. budget = webbens offertbudget.
 */
function flow_graph_http_pause(array $r): string
{
    $status = (string) ($r['status'] ?? '');
    if ($status === 'drain' || $status === 'budget') {
        return $status;
    }
    $err = (string) ($r['curl_error'] ?? '');
    if ($err === 'quote drain') {
        return 'drain';
    }
    if ($err === 'quote budget') {
        return 'budget';
    }

    return '';
}

/** @return array{code:int,body:array<string,mixed>,status:string,deferred:bool,curl_errno:int,curl_error:string,ms:int} */
function flow_graph_http_pause_result(string $which): array
{
    $which = $which === 'budget' ? 'budget' : 'drain';

    return [
        'code' => 0,
        'body' => [],
        'status' => $which,
        'deferred' => true,
        'curl_errno' => 28,
        'curl_error' => $which === 'budget' ? 'quote budget' : 'quote drain',
        'ms' => 0,
    ];
}

/** @return array{ok:false,error:string,deferred:bool,status:string}|null */
function flow_graph_http_pause_fail(array $r): ?array
{
    $pause = flow_graph_http_pause($r);
    if ($pause === '') {
        return null;
    }

    return [
        'ok' => false,
        'error' => $pause === 'budget' ? 'quote budget' : 'quote drain',
        'deferred' => true,
        'status' => $pause,
    ];
}

/**
 * Typ av Graph-anrop ur URL:en (inga värden, bara typ). Används som op i fartloggen (ext-noten).
 * Ren funktion, ingen I/O.
 */
function flow_graph_op_kind(string $method, string $url): string
{
    unset($method);
    $u = strtolower($url);
    if (str_contains($u, '/oauth2/')) {
        return 'tok';
    }
    if (str_contains($u, 'subscriptions')) {
        return 'sub';
    }
    if (str_contains($u, '/messages/delta') || str_contains($u, 'delta?')) {
        return 'delta';
    }
    if (str_contains($u, '/sendmail') || str_contains($u, '/reply') || str_contains($u, '/forward')) {
        return 'send';
    }
    if (str_contains($u, '/sentitems')) {
        return 'sent';
    }
    if (str_contains($u, 'calendarview') || str_contains($u, '/calendar') || str_contains($u, '/events')) {
        return 'cal';
    }
    $at = strpos($u, '/messages/');
    if ($at !== false && strlen($u) > $at + strlen('/messages/')) {
        return 'msg';
    }
    if (str_contains($u, '/messages')) {
        return 'list';
    }

    return 'ovr';
}

/** Bara Graph-läsning, och bara när anroparen inte ska skriva i databasen efteråt. */
function flow_graph_read_may_release(string $method): bool
{
    if (!empty($GLOBALS['_FLOW_PDO_HOLD'])) {
        return false;
    }

    return in_array(strtoupper($method), ['GET', 'HEAD'], true);
}

/**
 * Timeout (curl 28) på GET/HEAD där en tidsbudget gav taket: budgetsättaren har markerat samma värde
 * (_FLOW_GRAPH_BUDGET_CAP) som det effektiva taket, taket var snävare än fullt tak och högst 12 s
 * (budgettak är det designmässigt). Fasta tak (bilaga, ix_part, manuell sändning) nollställer markeringen. POST aldrig.
 */
function flow_graph_http_budget_cut(string $method, int $errno, int $cap, int $full, int $mark): bool
{
    return $errno === 28 && in_array(strtoupper($method), ['GET', 'HEAD'], true)
        && $mark > 0 && $mark === $cap && $cap < $full && $cap <= 12;
}

function flow_graph_http(string $method, string $url, ?array $body = null, array $headers = [], ?string $form = null): array
{
    if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
        flow_graph_http_log_zero($method, $url, 0, '', 0, true);

        return ['code' => 0, 'body' => [], 'blocked' => true];
    }
    if (function_exists('flow_auto_quote_web_budget_active') && flow_auto_quote_web_budget_active()) {
        $left = flow_auto_quote_web_remaining_seconds();
        if ($left < 1) {
            return flow_graph_http_pause_result('budget');
        }
        $prevCap = (int) ($GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? 25) ?: 25;
        $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = min($prevCap, $left);
        if ($left < $prevCap) {
            $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = (int) $left; // budgeten gav taket
        }
    }
    if (function_exists('flow_quote_drain_row_over_budget') && flow_quote_drain_row_over_budget()) {
        return flow_graph_http_pause_result('drain');
    }
    if (function_exists('flow_quote_drain_job_seconds_left')) {
        $jobLeft = flow_quote_drain_job_seconds_left();
        if ($jobLeft !== null && $jobLeft < 1.0) {
            return flow_graph_http_pause_result('drain');
        }
    }
    $restoreGraphLimits = false;
    $hadGraphTimeout = false;
    $hadGraphConnect = false;
    $prevGraphTimeout = null;
    $prevGraphConnect = null;
    $hadBudgetCap = array_key_exists('_FLOW_GRAPH_BUDGET_CAP', $GLOBALS);
    $prevBudgetCap = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] ?? null;
    if (function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) {
        $left = flow_quote_drain_tick_deadline() - microtime(true);
        if ($left < 1) {
            return flow_graph_http_pause_result('drain');
        }
        $limits = function_exists('flow_quote_drain_tick_curl_limits') ? flow_quote_drain_tick_curl_limits($url) : null;
        if (is_array($limits)) {
            $hadGraphTimeout = array_key_exists('_FLOW_GRAPH_HTTP_TIMEOUT', $GLOBALS);
            $prevGraphTimeout = $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? null;
            $hadGraphConnect = array_key_exists('_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT', $GLOBALS);
            $prevGraphConnect = $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] ?? null;
            $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = (int) $limits['timeout'];
            $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] = (int) $limits['connect'];
            $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = (int) $limits['timeout'];
            $restoreGraphLimits = true;
        }
    }
    try {
    if (flow_graph_read_may_release($method) && function_exists('flow_pdo_release_if_idle')) {
        flow_pdo_release_if_idle();
    }
    if (isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP'])) {
        return ($GLOBALS['_FLOW_GRAPH_HTTP'])($method, $url, $body, $headers, $form);
    }
    $h = $headers;
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
    }
    $graphTimeout = $fullTimeout = function_exists('flow_inkorg_external_timeout') ? flow_inkorg_external_timeout(25) : 25;
    $cap = (int) ($GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? 0);
    if ($cap > 0) {
        $graphTimeout = min($graphTimeout, $cap);
    }
    $GLOBALS['_FLOW_EXT_OP_HINT'] = flow_graph_op_kind($method, $url);
    try {
        $transport = flow_integration_run('graph', 'http', $url, function () use ($method, $url, $h, $form, $body, $graphTimeout) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['init' => false];
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $graphTimeout,
                CURLOPT_CONNECTTIMEOUT => $graphTimeout < 25 ? min(4, $graphTimeout) : 10,
                CURLOPT_HTTPHEADER => $h,
            ]);
            if ($form !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $form);
            } elseif ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            if (flow_graph_read_may_release($method) && function_exists('flow_pdo_release_if_idle')) {
                flow_pdo_release_if_idle();
            }
            $started = hrtime(true);
            $raw = flow_isolation_curl_exec($ch, 'graph');
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = (int) curl_errno($ch);
            $error = (string) curl_error($ch);
            $ms = (int) round((hrtime(true) - $started) / 1e6);
            curl_close($ch);
            if (function_exists('flow_resend_profile_add')) {
                flow_resend_profile_add('graph', $ms);
            }

            return ['init' => true, 'raw' => $raw, 'code' => $code, 'errno' => $errno, 'error' => $error, 'ms' => $ms];
        }, ['init' => true, 'raw' => false, 'code' => 0, 'errno' => 7, 'error' => 'avslaget', 'ms' => 0, 'refused' => true]);
    } finally {
        unset($GLOBALS['_FLOW_EXT_OP_HINT']);
    }
    if (empty($transport['init'])) {
        flow_graph_http_log_zero($method, $url, 0, 'curl_init misslyckades', 0, false);

        return ['code' => 0, 'body' => [], 'transport' => true, 'curl_errno' => 0, 'curl_error' => 'curl_init misslyckades', 'ms' => 0];
    }
    $raw = $transport['raw'] ?? false;
    $code = (int) ($transport['code'] ?? 0);
    $errno = (int) ($transport['errno'] ?? 0);
    $error = (string) ($transport['error'] ?? '');
    $ms = (int) ($transport['ms'] ?? 0);
    $d = null;
    $jsonError = '';
    if (is_string($raw) && $raw !== '') {
        $d = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $jsonError = json_last_error_msg();
            $d = null;
        }
    }
    $out = ['code' => $code, 'body' => is_array($d) ? $d : []];
    if ($jsonError !== '') {
        $out['json_error'] = $jsonError;
    }
    if ($code === 0) {
        $safe = trim(str_replace(["\r", "\n"], ' ', $error));
        if (strlen($safe) > 180) {
            $safe = substr($safe, 0, 180);
        }
        $out['transport'] = true;
        $out['curl_errno'] = $errno;
        $out['curl_error'] = $safe;
        $out['ms'] = $ms;
        // Taket kom från en tidsbudget (inte fast tak) och var snävare än fullt tak: ingen nätfel.
        $budgetCut = flow_graph_http_budget_cut($method, $errno, $cap, $fullTimeout, (int) ($GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] ?? 0));
        if ($budgetCut) {
            $out['budget_cut'] = true;
            $out['cap'] = $graphTimeout;
        }
        flow_graph_http_log_zero($method, $url, $errno, $safe, $ms, false, $budgetCut, $graphTimeout);
    }

    return $out;
    } finally {
        if ($restoreGraphLimits) {
            if ($hadGraphTimeout) {
                $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $prevGraphTimeout;
            } else {
                unset($GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT']);
            }
            if ($hadGraphConnect) {
                $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] = $prevGraphConnect;
            } else {
                unset($GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT']);
            }
            if ($hadBudgetCap) {
                $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = $prevBudgetCap;
            } else {
                unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']);
            }
        }
    }
}

/** Token som hämtats i den här requesten, per tenant och nycklar. Så ger en misslyckad skrivning inte ett nytt token-anrop per Graph-anrop. */
function &flow_graph_token_memory(): array
{
    static $mem = [];

    return $mem;
}

function flow_graph_token_forget(): void
{
    $mem = &flow_graph_token_memory();
    $mem = [];
}

function flow_graph_token(): ?string
{
    if (isset($GLOBALS['_FLOW_GRAPH_HTTP']) && empty($GLOBALS['_FLOW_GRAPH_TOKEN_VIA_HTTP'])) {
        return 'test';
    }
    $c = flow_graph_config();
    if (!$c) {
        return null;
    }
    $mem = &flow_graph_token_memory();
    $mk = flow_tenant_config_tenant() . "\0" . hash('sha256', $c['tenant_id'] . "\0" . $c['client_id'] . "\0" . $c['client_secret']);
    if (isset($mem[$mk]) && (int) $mem[$mk]['expires_at'] > time() + 120) {
        return (string) $mem[$mk]['access_token'];
    }
    unset($mem[$mk]);
    $cp = flow_graph_secret_path('m365-token.json');
    // SQL-läge när m365 eller token-cachen ligger i tenant_secrets, och alltid för andra kunder än tenant 1:
    // cachen läses och skrivs krypterat, aldrig på disk.
    $tokSql = flow_graph_secret_sql('m365_token');
    $useSql = !flow_secret_file_fallback() || $tokSql['status'] === 'ok' || flow_graph_secret_sql('m365')['status'] === 'ok';
    $cache = $useSql ? (is_array($tokSql['value']) ? $tokSql['value'] : []) : flow_graph_json_read($cp);
    if ((string) ($cache['access_token'] ?? '') !== '' && (int) ($cache['expires_at'] ?? 0) > time() + 120) {
        $mem[$mk] = ['access_token' => (string) $cache['access_token'], 'expires_at' => (int) $cache['expires_at']];

        return (string) $cache['access_token'];
    }
    $r = flow_graph_http('POST', 'https://login.microsoftonline.com/' . rawurlencode((string) $c['tenant_id']) . '/oauth2/v2.0/token', null,
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials']));
    $t = (string) ($r['body']['access_token'] ?? '');
    if ($t === '') {
        return null;
    }
    $fresh = ['access_token' => $t, 'expires_at' => time() + (int) ($r['body']['expires_in'] ?? 3000)];
    $mem[$mk] = $fresh;
    if ($useSql) {
        // Misslyckas skrivningen gäller minnet resten av requesten. Ingen klartext på disk.
        flow_secret_reopen_pdo();
        flow_secret_put('m365_token', $fresh);
    } else {
        flow_graph_json_write($cp, $fresh);
    }
    return $t;
}

/** Cachad token (minne eller krypterad SQL-cache) utan nätanrop; null när ingen finns. */
function flow_graph_token_cached(): ?string
{
    if (isset($GLOBALS['_FLOW_GRAPH_HTTP']) && empty($GLOBALS['_FLOW_GRAPH_TOKEN_VIA_HTTP'])) {
        return 'test';
    }
    $c = flow_graph_config();
    if (!$c) {
        return null;
    }
    $mem = &flow_graph_token_memory();
    $mk = flow_tenant_config_tenant() . "\0" . hash('sha256', $c['tenant_id'] . "\0" . $c['client_id'] . "\0" . $c['client_secret']);
    if (isset($mem[$mk]) && (int) $mem[$mk]['expires_at'] > time() + 120) {
        return (string) $mem[$mk]['access_token'];
    }
    // Samma val av cache som flow_graph_token (SQL eller tokenfil), men ingen hämtning och inget nätanrop.
    // Tokenfilen är per tenant (flow_graph_secret_path, rad ~108-122: tenant>1 läser bara sin egen privata fil, aldrig flows).
    $tokSql = flow_graph_secret_sql('m365_token');
    $useSql = !flow_secret_file_fallback() || $tokSql['status'] === 'ok' || flow_graph_secret_sql('m365')['status'] === 'ok';
    $v = $useSql ? (is_array($tokSql['value']) ? $tokSql['value'] : []) : flow_graph_json_read(flow_graph_secret_path('m365-token.json'));

    return (string) ($v['access_token'] ?? '') !== '' && (int) ($v['expires_at'] ?? 0) > time() + 120 ? (string) $v['access_token'] : null;
}

function flow_graph_api(string $method, string $path, ?array $body = null, array $extra = []): array
{
    return flow_graph_api_run($method, $path, $body, $extra);
}

function flow_graph_api_run(string $method, string $path, ?array $body = null, array $extra = []): array
{
    if (!function_exists('flow_inbox_transport_reject_write')) {
        $gateFile = __DIR__ . '/Inbox/Integration/Transports.php';
        if (is_file($gateFile)) {
            require_once $gateFile;
        }
    }
    if (function_exists('flow_inbox_transport_reject_write')) {
        $blocked = flow_inbox_transport_reject_write($method, $path, $body);
        if ($blocked !== null) {
            return $blocked;
        }
    }
    $t = flow_graph_token();
    if ($t === null) {
        $out = ['code' => 0, 'body' => ['error' => ['message' => 'Graph ej konfigurerat.']]];
        if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
            $out['body'] = [];
            $out['blocked'] = true;
        }

        return $out;
    }
    $url = str_starts_with($path, 'https://') ? $path : 'https://graph.microsoft.com/v1.0/' . ltrim($path, '/');
    return flow_graph_http($method, $url, $body, array_merge(['Authorization: Bearer ' . $t], $extra));
}

/* ---------- Tillstånd ---------- */

function flow_graph_state(): array
{
    return flow_graph_json_read(flow_inkorg_dir() . '/graph-state.json');
}

function flow_graph_state_update(callable $fn): mixed
{
    // Läs-ändra-skriv ska aldrig se requestens minne: släpp det så läsningen under låset går mot SQL.
    if (function_exists('flow_remain_doc_memo_reset')) {
        flow_remain_doc_memo_reset('graph_state');
    }
    // Kund > 1: bara SQL-raden 'graph_state:t<id>' i en transaktion, aldrig lås- eller dokumentfiler på disk.
    if (flow_graph_tenant() > 1) {
        $r = null;
        flow_remain_doc_update('graph_state', static function (array $d) use ($fn, &$r): array {
            $r = $fn($d);

            return $d;
        });

        return $r;
    }
    if (function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('graph_state') === 'sql' && function_exists('flow_remain_pdo') && flow_remain_pdo() instanceof PDO && function_exists('flow_remain_doc_put')) {
        $lockPath = flow_inkorg_dir() . '/graph-state.json.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock && flock($lock, LOCK_EX)) {
            try {
                if (function_exists('flow_remain_doc_memo_reset')) {
                    flow_remain_doc_memo_reset('graph_state');
                }
                $d = flow_graph_state();
                $r = $fn($d);
                if (flow_remain_doc_put('graph_state', $d)) {
                    return $r;
                }
                flow_graph_json_write_file(flow_inkorg_dir() . '/graph-state.json', $d);

                return $r;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('graph_state') && function_exists('flow_cutover_doc_put')) {
        $d = flow_graph_state();
        $r = $fn($d);
        flow_cutover_doc_put('graph_state', $d);
        return $r;
    }
    return flow_inkorg_locked('graph-state.json', function (?array $d) use ($fn) {
        $d = $d ?? [];
        $r = $fn($d);
        return [$r, $d];
    });
}

/* ---------- Intag ---------- */

/** Källor som Help Scout-vägarna skriver (live, import och Filial-synken). Prefix, som i flow_inkorg_twin_find. */
const FLOW_GRAPH_HS_SOURCES = ['helpscout', 'branch_hs'];

/** Help Scout-källor att matcha mot för ett bolag. branch_hs är Filial-synkens källa och söks aldrig för andra bolag. */
function flow_graph_hs_sources(string $company): array
{
    return array_values(array_filter(
        FLOW_GRAPH_HS_SOURCES,
        static fn (string $prefix): bool => $prefix !== 'branch_hs' || $company === 'branch'
    ));
}

/**
 * Dubblett mot Help Scout-import: samma avsändare (From eller Reply-To, t.ex. kontaktformulär)
 * + rubrik i ett helpscout-ärende. Returnerar [thread_id, exakt dubblett (inom 20 min)].
 */
function flow_graph_hs_match(string $from, string $subject, string $received, array $alt = [], string $company = ''): array
{
    $senders = array_merge([$from], $alt);
    $first = null;
    foreach ($company === '' ? FLOW_GRAPH_HS_SOURCES : flow_graph_hs_sources($company) as $prefix) {
        $hit = flow_inkorg_twin_find($senders, $subject, $received, $prefix, 60 * 86400, ['company' => $company, 'skip_deleted' => true]);
        if ($hit['exact']) {
            return [$hit['thread_id'], true];
        }
        $first = $first ?? $hit;
    }
    return [(string) ($first['thread_id'] ?? ''), false];
}

/**
 * Märker ett intaget mejl (och en ny tråd) no_auto, så inkorg_auto aldrig pekar på det. Tråden märks inte om
 * Help Scout-synken redan äger den (Kims tråd), den styr sin egen automatik.
 */
function flow_graph_mark_no_auto(string $msgId, string $threadId): void
{
    try {
        if ($msgId !== '') {
            flow_inkorg_update($msgId, static function (array $m): array {
                $m['no_auto'] = true;
                return $m;
            });
        }
        if ($threadId !== '' && empty(flow_inkorg_thread_meta($threadId)['branch_hs_kim'])) {
            flow_inkorg_thread_write($threadId, static function (array $t): array {
                $t['no_auto'] = true;
                return $t;
            });
        }
    } catch (Throwable) {
    }
}

function flow_graph_mail_within(string $received, int $window): bool
{
    $ts = strtotime($received);
    if ($ts === false || $ts <= 0) {
        return false;
    }

    return $ts >= time() - max(0, $window);
}

/** Äldre än 48 timmar är historik och får inte auto. Inom 48 timmar är mejlet fortfarande ett lead, även om tick kom efter 30 minuter. */
function flow_graph_received_forces_backfill(string $received): bool
{
    $window = (int) ($GLOBALS['_FLOW_GRAPH_LEAD_CATCHUP_SEC'] ?? FLOW_GRAPH_LEAD_CATCHUP_SEC);

    return !flow_graph_mail_within($received, $window);
}

/** Lucka och catch-up: äldre än 48 timmar utan auto. Senaste två dygnen följer vanliga regler. */
function flow_graph_ingest_backfill(string $company, string $graphId, string $received): array
{
    $backfilled = flow_graph_received_forces_backfill($received);

    return flow_graph_ingest_once($company, $graphId, !$backfilled, $backfilled);
}

function flow_graph_ingest_once(string $company, string $graphId, bool $auto = true, bool $backfilled = false, bool $junk = false): array
{
    if ($backfilled) {
        $auto = false;
    }
    if (function_exists('flow_pdo_retry_mail')) {
        $out = flow_pdo_retry_mail(static function () use ($company, $graphId, $auto, $backfilled, $junk): array {
            return flow_graph_ingest_id($company, $graphId, $auto, $backfilled, $junk);
        });

        return is_array($out) ? $out : ['ok' => false, 'error' => 'okänt fel'];
    }

    return flow_graph_ingest_id($company, $graphId, $auto, $backfilled, $junk);
}

/** Hämtar ett meddelande från Graph och lägger det i Inkorgen. Idempotent. */
function flow_graph_ingest_id(string $company, string $graphId, bool $auto = true, bool $backfilled = false, bool $junk = false): array
{
    $box = flow_graph_poll_mailboxes()[$company] ?? '';
    if ($box === '' && (flow_graph_mailboxes()[$company] ?? '') !== '') {
        return ['ok' => true, 'skipped' => 'helpscout'];
    }
    if ($box === '' || $graphId === '') {
        return ['ok' => false, 'error' => 'okänd mejlbox'];
    }
    $sel = 'id,internetMessageId,conversationId,from,toRecipients,ccRecipients,subject,receivedDateTime,body,isDraft,internetMessageHeaders,hasAttachments';
    if (function_exists('flow_pdo_hold_push')) {
        flow_pdo_hold_push();
    }
    try {
        $r = flow_graph_api('GET', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($graphId) . '?$select=' . $sel, null, ['Prefer: outlook.body-content-type="text"']);
        if ((int) $r['code'] !== 200) {
            if ((int) $r['code'] === 404) {
                return ['ok' => true, 'skipped' => 'gone'];
            }

            return ['ok' => false, 'error' => flow_graph_public_error($r)];
        }

        return flow_graph_ingest_message($company, $r['body'], $auto, $backfilled, $junk);
    } finally {
        if (function_exists('flow_pdo_hold_pop')) {
            flow_pdo_hold_pop();
        }
    }
}

/** Feltext till status och logg. Ingen clientState, ingen mejltext. */
function flow_graph_public_error(array $r): string
{
    $msg = trim(str_replace(["\r", "\n"], ' ', (string) ($r['body']['error']['message'] ?? '')));
    if (function_exists('flow_log_mask_text')) {
        $msg = trim(flow_log_mask_text($msg));
    }
    if (function_exists('mb_substr')) {
        $msg = mb_substr($msg, 0, 180, 'UTF-8');
    } else {
        $msg = substr($msg, 0, 180);
    }
    $line = 'graph ' . (int) ($r['code'] ?? 0);
    if ($msg !== '') {
        $line .= ': ' . $msg;
    }
    $line .= flow_graph_http_note($r);
    if (strlen($line) > 240) {
        $line = substr($line, 0, 240);
    }
    return $line;
}

/** $junk: mejlet låg i skräppostmappen. Det lagras tyst i Skräppost och går aldrig vidare till trådmatchning eller automatik. */
function flow_graph_ingest_message(string $company, array $g, bool $auto = true, bool $backfilled = false, bool $junk = false): array
{
    // Spärr för alla vägar (delta, lista, hook-kö, catch-up): mejl äldre än 48 timmar får aldrig auto-offert.
    // Ett lead som tick hann med inom två dygn ska fortfarande få offert och påminnelse.
    if (!$backfilled && flow_graph_received_forces_backfill((string) ($g['receivedDateTime'] ?? ''))) {
        $backfilled = true;
    }
    // Flows automatik (auto-offert, ombokning, stängning, skräpkoll) gäller bara kund 1. Andra kunder tar bara in mejlet.
    if ($backfilled || flow_graph_tenant() > 1) {
        $auto = false;
    }
    // Ett uppslag av kontona för både pollen och golvet; kan det inte läsas hoppas mejlet över och försöks igen (fail closed).
    try {
        $accounts = flow_m365_account_boxes(null, true);
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'M365-konton kunde inte läsas'];
    }
    $poll = flow_graph_poll_mailboxes($accounts);
    if (!isset($poll[$company])) {
        return ['ok' => true, 'skipped' => 'helpscout'];
    }
    $box = $poll[$company];
    // Bara nya mejl (Mejlkonton PR4): ett kopplat M365-konto tar inte in mejl äldre än sitt connected_at (golv, inte delta_since;
    // täcker även flyttade och kopierade äldre mejl). Saknad eller ogiltig tid ger skip (fail closed). Kund 1 har inget golv.
    $floor = $accounts[$company]['floor'] ?? 0;
    if ($floor > 0) {
        $ts = strtotime((string) ($g['receivedDateTime'] ?? ''));
        if ($ts === false || $ts < $floor) {
            return ['ok' => true, 'skipped' => 'before_connected'];
        }
    }
    // Bolag som inte är live (ligger i Help Scout) läses bara in: ingen automatik, ingen offert, inga utskick.
    $live = isset(flow_graph_ingest_mailboxes()[$company]);
    if (!$live) {
        $auto = false;
    }
    if (!empty($g['isDraft'])) {
        return ['ok' => true, 'skipped' => 'draft'];
    }
    $from = (string) ($g['from']['emailAddress']['address'] ?? '');
    $conv = (string) ($g['conversationId'] ?? '');
    $mid = trim((string) ($g['internetMessageId'] ?? ''), '<> ');
    if ($mid === '') {
        $mid = 'graph-' . (string) ($g['id'] ?? '') . '@graph.flow';
    }
    // PK i inkorg_messages och inkorg_threads är globala: samma mejl till två kunder får aldrig samma id. Kund 1 oförändrad.
    // Det sparade message_id är det råa; bara id-fröet (och därmed id) får tenantsuffixet.
    $tenantSuffix = flow_graph_tenant() > 1 ? '.t' . flow_graph_tenant() : '';
    $idSeed = $mid . $tenantSuffix;
    $received = (string) ($g['receivedDateTime'] ?? date('c'));
    $subject = (string) ($g['subject'] ?? '');
    $headers = [];
    $authSeen = false;
    foreach ((array) ($g['internetMessageHeaders'] ?? []) as $h) {
        $n = (string) ($h['name'] ?? '');
        $key = strtolower($n);
        if (!in_array($key, ['in-reply-to', 'references', 'list-unsubscribe', 'list-unsubscribe-post', 'list-id', 'precedence', 'auto-submitted', 'reply-to', 'delivered-to', 'authentication-results', 'x-flow-test'], true)) {
            continue;
        }
        if ($key === 'authentication-results') {
            // Bara den översta raden är Exchanges egen. Lägre rader kan avsändaren ha skrivit (förfalskat «dmarc=pass»).
            if ($authSeen) {
                continue;
            }
            $authSeen = true;
        }
        $headers[$n] = (string) ($h['value'] ?? '');
    }
    $existingId = substr(hash('sha256', $idSeed), 0, 16);
    $storedEarly = flow_inkorg_get($existingId);
    $graphBodyEarly = (string) ($g['body']['content'] ?? '');
    if ($junk) {
        if (is_array($storedEarly)) {
            // Känt mejl: ett ärende som redan ligger i Inkorgen göms aldrig av att mejlet hamnat i skräpposten.
            if (flow_inkorg_body_same_mail((string) ($storedEarly['body'] ?? ''), $graphBodyEarly) && (string) ($storedEarly['graph_id'] ?? '') !== (string) ($g['id'] ?? '')) {
                flow_inkorg_junk_graph_ref($existingId, (string) ($g['id'] ?? ''));
            }

            return ['ok' => true, 'duplicate' => true, 'id' => $existingId, 'thread_id' => (string) ($storedEarly['thread_id'] ?? '')];
        }
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => true, 'skipped' => 'invalid_from'];
        }

        return flow_inkorg_ingest([
            'message_id' => $mid,
            'internet_message_id' => $mid,
            'id_seed' => $idSeed,
            'from' => $from,
            'from_name' => (string) ($g['from']['emailAddress']['name'] ?? ''),
            'to' => $box,
            'subject' => $subject,
            'date' => $received,
            'received_at' => $received,
            'headers' => $headers,
            'body_text' => $graphBodyEarly,
            // Egen källa: inkorgens listlucka räknas från senaste mejlet med källan graph-<bolag>.
            'source' => 'graph-skrappost-' . $company,
            // En tråd per mejl och egen nyckel: avsändaren styr conversationId och ska inte kunna hamna i en kunds tråd.
            'thread_key' => 'g-' . substr(hash('sha256', $idSeed . ':skrappost'), 0, 16),
            'graph_id' => (string) ($g['id'] ?? ''),
            'graph_conversation_id' => $conv,
            'graph_mailbox' => $box,
            'company' => $company,
            'junk' => 1,
        ]);
    }
    if (is_array($storedEarly) && flow_inkorg_body_same_mail((string) ($storedEarly['body'] ?? ''), $graphBodyEarly)) {
        $storedTid = trim((string) ($storedEarly['thread_id'] ?? ''));
        if ($storedTid === '') {
            $storedTid = trim((string) ($storedEarly['id'] ?? $existingId));
        }
        if (flow_inkorg_junk_message($storedEarly)) {
            // Mejlet ligger nu i inkorgen: någon har flyttat ut det ur skräpposten i Outlook.
            flow_inkorg_junk_graph_ref($existingId, (string) ($g['id'] ?? ''));
            flow_inkorg_junk_release($storedTid, [$storedEarly]);
        }
        // Tom karta ger nästa mejl i konversationen ett nytt g-ärende. En redan satt
        // koppling (Help Scout-absorb) skrivs inte över av samma mejl igen.
        if ($conv !== '' && $storedTid !== '') {
            flow_graph_state_update(static function (array &$d) use ($conv, $storedTid): bool {
                if (!isset($d['conv']) || !is_array($d['conv'])) {
                    $d['conv'] = [];
                }
                if (trim((string) ($d['conv'][$conv] ?? '')) === '') {
                    $d['conv'][$conv] = $storedTid;
                }

                return true;
            });
        }

        return ['ok' => true, 'duplicate' => true, 'id' => $existingId, 'thread_id' => $storedTid];
    }
    // Samma mejl har redan kommit via Help Scout (Internet-Message-ID): en tråd, ingen andra rad.
    $hsByMid = strncmp($mid, 'graph-', 6) === 0 ? null : flow_inkorg_find_by_internet_message_id($mid, flow_graph_hs_sources($company), $company);
    if (is_array($hsByMid)) {
        $hsMidTid = (string) ($hsByMid['thread_id'] ?? $hsByMid['id'] ?? '');
        if ($conv !== '' && $hsMidTid !== '') {
            flow_graph_state_update(function (array &$d) use ($conv, $hsMidTid) {
                if (trim((string) ($d['conv'][$conv] ?? '')) === '') {
                    $d['conv'][$conv] = $hsMidTid;
                }
                return true;
            });
        }
        return ['ok' => true, 'duplicate' => true, 'helpscout' => true, 'thread_id' => $hsMidTid];
    }
    $state = flow_graph_state();
    $tid = $conv !== '' ? (string) ($state['conv'][$conv] ?? '') : '';
    if ($tid === '') {
        $replyTo = (string) (flow_inkorg_addr((string) (flow_inkorg_header($headers, 'Reply-To') ?? ''))[0] ?? '');
        [$hsTid, $exact] = flow_graph_hs_match($from, $subject, $received, $replyTo !== '' ? [$replyTo] : [], $company);
        $graphBody = (string) ($g['body']['content'] ?? '');
        // Träffen kommer alltid från en Help Scout-källa. Ett svar (In-Reply-To) räknas också som samma mejl när tid och text stämmer.
        $sameMail = $exact && $hsTid !== '' && flow_inkorg_thread_has_same_mail($hsTid, $graphBody);
        if ($sameMail) {
            if ($conv !== '') {
                flow_graph_state_update(function (array &$d) use ($conv, $hsTid) {
                    $d['conv'][$conv] = $hsTid;
                    return true;
                });
            }
            return ['ok' => true, 'duplicate' => true, 'helpscout' => true, 'thread_id' => $hsTid];
        }
        $tid = $hsTid !== '' ? $hsTid : 'g-' . substr(hash('sha256', $conv !== '' ? $conv . ($tenantSuffix !== '' ? ':t' . flow_graph_tenant() : '') : $idSeed), 0, 16);
    }
    $to = implode(', ', array_map(fn($x) => (string) ($x['emailAddress']['address'] ?? ''), (array) ($g['toRecipients'] ?? [])));
    $graphId = (string) ($g['id'] ?? '');
    $attachments = [];
    $incomingListed = false;
    if (function_exists('flow_inkorg_attachment_meta_list') && isset($g['attachments']) && is_array($g['attachments']) && $g['attachments'] !== []) {
        $attachments = flow_inkorg_attachment_meta_list($g['attachments'], [
            'graph_message_id' => $graphId,
            'mailbox' => $box,
            'company' => $company,
            'from_graph' => true,
        ]);
        $incomingListed = true;
    } elseif (!empty($g['hasAttachments']) && $graphId !== '' && $box !== '' && function_exists('flow_inkorg_graph_attachment_query')) {
        $listed = flow_inkorg_graph_attachment_query($box, $graphId);
        if (!empty($listed['ok'])) {
            $attachments = $listed['rows'];
            $incomingListed = true;
        }
    }
    unset($listed);
    $incoming = [
        'message_id' => $mid,
        'internet_message_id' => $mid,
        'id_seed' => $idSeed,
        'from' => $from,
        'from_name' => (string) ($g['from']['emailAddress']['name'] ?? ''),
        'to' => trim($to !== '' ? $to : $box),
        'subject' => $subject,
        'date' => $received,
        'received_at' => $received,
        'headers' => $headers,
        'body_text' => (string) ($g['body']['content'] ?? ''),
        'source' => 'graph-' . $company,
        'thread_key' => $tid,
        'graph_id' => $graphId,
        'graph_conversation_id' => $conv,
        'graph_mailbox' => $box,
        'backfilled' => $backfilled ? 1 : 0,
    ];
    if (!empty($incomingListed)) {
        $incoming['attachments_listed'] = 1;
    }
    if ($attachments !== []) {
        $incoming['attachments'] = $attachments;
    }
    $res = flow_inkorg_ingest($incoming);
    if (!$live && ($res['ok'] ?? false) && empty($res['duplicate'])) {
        flow_graph_mark_no_auto((string) ($res['id'] ?? ''), (string) ($res['thread_id'] ?? $tid));
    }
    if (($res['ok'] ?? false) && $conv !== '') {
        // Formulärkuvert kan ha flyttats till kundens öppna ärende. Kartan ska peka dit, inte på det förberedda g-id:t.
        $bound = trim((string) ($res['thread_id'] ?? ''));
        if ($bound === '' && function_exists('flow_inkorg_get')) {
            $stored = flow_inkorg_get((string) ($res['id'] ?? ''));
            $bound = is_array($stored) ? trim((string) ($stored['thread_id'] ?? '')) : '';
        }
        if ($bound === '') {
            $bound = $tid;
        }
        if ($bound !== '') {
            flow_graph_state_update(static function (array &$d) use ($conv, $bound): bool {
                if (!isset($d['conv']) || !is_array($d['conv'])) {
                    $d['conv'] = [];
                }
                $d['conv'][$conv] = $bound;

                return true;
            });
        }
    }
    if (!$auto) {
        return $res;
    }
    $ranAuto = false;
    $graphMsg = (($res['ok'] ?? false) && empty($res['duplicate']) && function_exists('flow_inkorg_get')) ? flow_inkorg_get((string) ($res['id'] ?? '')) : null;
    $graphTest = is_array($graphMsg) && function_exists('flow_test_lead_fields') ? flow_test_lead_fields($graphMsg) : ['test' => false];
    if (!empty($graphTest['test'])) {
        $res['test_lead'] = (string) ($graphTest['reason'] ?? 'test');
        if (function_exists('flow_auto_on_message')) {
            $res['auto'] = flow_auto_on_message((string) $res['id']);
        }
        if (($res['auto']['why'] ?? '') !== 'testlead' && function_exists('flow_test_lead_log')) {
            flow_test_lead_log('offert', (string) $graphTest['reason'], (string) $graphTest['email'], (string) $graphTest['phone']);
        }
        if (function_exists('flow_test_lead_mark')) {
            flow_test_lead_mark((string) ($res['thread_id'] ?? ''));
        }
        $ranAuto = true;
    }
    if (($res['ok'] ?? false) && empty($res['duplicate']) && !$ranAuto && function_exists('flow_rebook_on_message')) {
        try {
            $res['rebook'] = flow_rebook_on_message((string) $res['id']);
            if (!in_array((string) ($res['rebook']['action'] ?? ''), ['moved', 'offered', 'hold'], true) && function_exists('flow_auto_on_message')) {
                $res['auto'] = flow_auto_on_message((string) $res['id']);
                $ranAuto = true;
            }
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                $why = function_exists('flow_rebook_safe_why') ? flow_rebook_safe_why($e->getMessage()) : 'okänt fel';
                flow_log_app_error('inkorg', 'Ombokning: ' . $why);
            }
        }
    }
    if (($res['ok'] ?? false) && empty($res['duplicate']) && empty($res['skipped']) && !$ranAuto && function_exists('flow_inkorg_maybe_close_quoted')) {
        $closeTid = (string) ($res['thread_id'] ?? '');
        try {
            flow_inkorg_maybe_close_quoted($closeTid);
            if (function_exists('flow_inkorg_close_retry_forget')) {
                flow_inkorg_close_retry_forget($closeTid);
            }
        } catch (Throwable $e) {
            $why = trim($e->getMessage());
            if (function_exists('flow_log_mask_text')) {
                $why = trim(flow_log_mask_text($why));
            }
            if ($why === '') {
                $why = 'okänt fel';
            }
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('inkorg', 'Stängning av offertärende stoppades. ' . $why);
            }
            if (function_exists('flow_inkorg_close_retry_remember')) {
                flow_inkorg_close_retry_remember($closeTid, $why);
            }
        }
    }
    if (($res['ok'] ?? false) && empty($res['duplicate']) && function_exists('flow_inkorg_close_open_for_thread')) {
        try {
            flow_inkorg_close_open_for_thread((string) ($res['thread_id'] ?? ''));
        } catch (Throwable $e) {
            unset($e);
        }
    }
    return $res;
}

/* ---------- Webhook ---------- */

/** Graph-id från resourceData eller från resource-sökvägen. */
function flow_graph_notification_message_id(array $n): string
{
    $id = trim((string) ($n['resourceData']['id'] ?? ''));
    if ($id !== '') {
        return $id;
    }
    $odata = (string) ($n['resourceData']['@odata.id'] ?? $n['resource'] ?? '');
    if (preg_match("/messages\\('([^']+)'\\)/i", $odata, $m) === 1) {
        return rawurldecode($m[1]);
    }
    if (preg_match('#/messages/([^/?]+)#i', $odata, $m) === 1) {
        return rawurldecode($m[1]);
    }

    return '';
}

/** Bolag från prenumerations-id, annars från mejlboxen i resource. */
function flow_graph_notification_company(array $n, array $subs): string
{
    $sid = trim((string) ($n['subscriptionId'] ?? ''));
    if ($sid !== '') {
        foreach ($subs as $co => $s) {
            $have = trim((string) ($s['id'] ?? ''));
            if ($have !== '' && strlen($have) === strlen($sid) && hash_equals(strtolower($have), strtolower($sid))) {
                return (string) $co;
            }
        }
    }
    $hay = strtolower((string) ($n['resourceData']['@odata.id'] ?? '') . ' ' . (string) ($n['resource'] ?? ''));
    foreach (flow_graph_poll_mailboxes() as $co => $box) {
        $box = strtolower(trim((string) $box));
        if ($box !== '' && str_contains($hay, $box)) {
            return (string) $co;
        }
    }

    return '';
}

/** Notiser från Graph. Svarar alltid snabbt; clientState måste stämma. */
function flow_graph_notifications(array $payload): array
{
    $want = trim((string) (flow_graph_config()['client_state'] ?? ''));
    $subs = (array) (flow_graph_state()['subs'] ?? []);
    $out = ['ok' => true, 'accepted' => 0, 'rejected' => 0, 'auth_failed' => 0, 'jobs' => [], 'reset' => [], 'renew' => [], 'removed' => []];
    foreach ((array) ($payload['value'] ?? []) as $n) {
        if (!is_array($n)) {
            $out['rejected']++;
            continue;
        }
        $cs = trim((string) ($n['clientState'] ?? ''));
        if ($want === '' || strlen($want) !== strlen($cs) || !hash_equals($want, $cs)) {
            $out['rejected']++;
            $out['auth_failed']++;
            continue;
        }
        $company = flow_graph_notification_company($n, $subs);
        $event = (string) ($n['lifecycleEvent'] ?? '');
        if ($event !== '') {
            if ($company === '') {
                $out['rejected']++;
                continue;
            }
            $out['accepted']++;
            if ($event === 'missed' || $event === 'subscriptionRemoved') {
                $out['reset'][] = $company;
            }
            if ($event === 'reauthorizationRequired' || $event === 'subscriptionRemoved') {
                $out['renew'][] = $company;
            }
            if ($event === 'subscriptionRemoved') {
                $out['removed'][] = $company;
            }
            continue;
        }
        $id = flow_graph_notification_message_id($n);
        if ($company === '' || $id === '') {
            $out['rejected']++;
            continue;
        }
        $out['accepted']++;
        $out['jobs'][] = [$company, $id];
    }
    return $out;
}

/**
 * Skriver last_hook så fort en notis tagits emot, och nollställer delta vid missed/removed.
 * Intag sker senare via kön. last_hook får inte vänta på det.
 */
function flow_graph_hook_remember(array $res): void
{
    $accepted = (int) ($res['accepted'] ?? 0);
    $rejected = (int) ($res['rejected'] ?? 0);
    $unreadable = !empty($res['unreadable']);
    $reset = array_values(array_unique(array_filter(array_map('strval', (array) ($res['reset'] ?? [])))));
    $renew = array_values(array_unique(array_filter(array_map('strval', (array) ($res['renew'] ?? [])))));
    $removed = array_values(array_unique(array_filter(array_map('strval', (array) ($res['removed'] ?? [])))));
    if ($accepted === 0 && $rejected === 0 && $reset === [] && $renew === [] && $removed === [] && !$unreadable) {
        return;
    }
    flow_graph_state_update(function (array &$d) use ($res, $accepted, $rejected, $unreadable, $reset, $renew, $removed) {
        if ($accepted > 0 || $rejected > 0 || $unreadable) {
            $hook = [
                'at' => date('c'),
                'jobs' => count((array) ($res['jobs'] ?? [])),
                'accepted' => $accepted,
                'rejected' => $rejected,
            ];
            if ($unreadable) {
                $hook['unreadable'] = true;
            }
            $d['last_hook'] = $hook;
        }
        foreach ($reset as $co) {
            unset($d['delta'][$co]);
            $d['delta_since'][$co] = flow_graph_delta_since_unix($d, $co);
        }
        foreach (array_unique(array_merge($renew, $removed)) as $co) {
            if (!is_array($d['subs'][$co] ?? null)) {
                $d['subs'][$co] = [];
            }
            $d['subs'][$co]['expires'] = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
            $d['subs'][$co]['checked_at'] = 0;
            if (in_array($co, $removed, true)) {
                $d['subs'][$co]['id'] = '';
            }
        }

        return true;
    });
}

/**
 * 401 bara när clientState saknas eller är fel och inget accepterades.
 * Okänt prenumerations-id är 202 så Graph inte släpper prenumerationen.
 */
function flow_graph_hook_http_status(array $res): int
{
    if (!empty($res['unreadable'])) {
        return 400;
    }
    if ((int) ($res['auth_failed'] ?? 0) > 0 && (int) ($res['accepted'] ?? 0) === 0) {
        return 401;
    }

    return 202;
}

/**
 * Aktiva kunder när webhooken kommer in på en delad värd (app.example.com) med minst två kunder. Annars tom lista:
 * då gäller värdnamnets kund (kunds egen domän, eller en ensam kund) som förut. Aldrig något fält i anropet.
 *
 * @return list<int>
 */
function flow_graph_notifications_fanout_ids(): array
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode() || !function_exists('flow_tenant_enter')) {
        return [];
    }
    flow_tenant_id(); // väljer kund, och sätter delad-flaggan
    if (!flow_tenant_shared_request()) {
        return [];
    }
    try {
        $pdo = flow_store()->pdo();
    } catch (Throwable) {
        return [];
    }
    if (!$pdo instanceof PDO) {
        return [];
    }
    require_once __DIR__ . '/tenants/TenantsRepository.php';
    $ids = (new FlowTenantsRepository($pdo))->activeTenantIds();

    return count($ids) >= 2 ? $ids : [];
}

/** Kön före 202: last_hook och köade jobb för den kund som körs nu. Sant när allt köades. */
function flow_graph_notifications_apply(array $res): bool
{
    try {
        flow_graph_hook_remember($res);
    } catch (Throwable) {
    }
    if (empty($res['jobs'])) {
        return true;
    }
    try {
        return flow_graph_hook_enqueue($res['jobs']) === true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Direktintag efter 202 i graph-hook.php, när svaret redan lämnat processen. Samma drain som ticken, så mejlet syns inom sekunder.
 * Tick och cron ligger kvar som reserv. clientState prövas redan i dispatch. Kastar aldrig.
 *
 * @param array{status?:int, res?:array<string, mixed>, tenants?:array<int, bool>, fanout?:bool} $done
 * @return array{ran:bool, why?:string, drained?:int}
 */
function flow_graph_hook_ingest_now(array $done): array
{
    $total = 0;
    $fail = static function (Throwable $e): void {
        $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : '';
        if (function_exists('flow_log_mask_text')) {
            $why = trim(flow_log_mask_text($why));
        }
        if ($why === '') {
            $why = 'okänt fel';
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'Graph-hook direktintag: ' . $why);
        }
    };
    try {
        if ((flow_config()['graph_hook_ingest_now'] ?? true) === false) {
            return ['ran' => false, 'why' => 'av'];
        }
        if ((int) ($done['status'] ?? 0) !== 202) {
            return ['ran' => false, 'why' => 'status'];
        }
        $res = (array) ($done['res'] ?? []);
        $tenants = (array) ($done['tenants'] ?? []);
        if (empty($res['jobs']) && empty($res['renew']) && !in_array(true, $tenants, true)) {
            return ['ran' => false, 'why' => 'inget'];
        }
        @ignore_user_abort(true);
        @set_time_limit(15);
        // Resten av appen (auto-offert, ombokning, stängning) är function_exists-vaktad och hoppas annars över.
        if (function_exists('flow_bootstrap_load_files') && function_exists('flow_bootstrap_legacy_files')) {
            try {
                flow_bootstrap_load_files(flow_bootstrap_legacy_files());
            } catch (Throwable) {
            }
        }
        $started = microtime(true);
        $run = static function (bool $renewWanted) use ($started): array {
            $GLOBALS['_FLOW_IX_WARM_DEFER'] = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 0) + 1;
            try {
                $ex = flow_graph_hook_drain_ex(10, $started + 8.0, 'hook');
                $drained = (int) $ex['done'];
                flow_graph_hook_direct_note($ex['busy'] ? 'las' : 'ja');
                if ($renewWanted && microtime(true) < $started + 10.0) {
                    flow_graph_subscriptions_ensure();
                }

                return ['drained' => $drained];
            } finally {
                $left = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 1) - 1;
                if ($left <= 0) {
                    unset($GLOBALS['_FLOW_IX_WARM_DEFER']);
                    if (function_exists('flow_inkorg_count_warm_pending')) {
                        try {
                            flow_inkorg_count_warm_pending();
                        } catch (Throwable) {
                        }
                    }
                } else {
                    $GLOBALS['_FLOW_IX_WARM_DEFER'] = $left;
                }
            }
        };
        if (empty($done['fanout'])) {
            $total += (int) ($run(!empty($res['renew']))['drained'] ?? 0);
        } else {
            foreach ($tenants as $tid => $renew) {
                try {
                    $r = flow_tenant_enter((int) $tid, static fn (): array => $run((bool) $renew));
                    $total += (int) ($r['drained'] ?? 0);
                } catch (Throwable $e) {
                    $fail($e);
                }
            }
        }

        return ['ran' => true, 'drained' => $total];
    } catch (Throwable $e) {
        $fail($e);

        return ['ran' => true, 'drained' => $total];
    }
}

/**
 * Webhookens notiser till rätt kund. På delad värd med två kunder eller fler avgör bara notisens clientState (jämförs i
 * konstant tid mot varje aktiv kunds egen m365-rad) vilken kund den hör till: den kunden köar och ingen annan. Matchar den
 * ingen eller flera kunder är den auth_failed. Annars exakt som förut för värdnamnets kund.
 * 503 när en kö inte kunde skrivas (Graph försöker igen), 401 när inget accepterades och något hade fel clientState, annars 202.
 *
 * tenants: kund-id => true när kundens notiser gav förnyelse (renew). Bara vid fanout. fanout säger vilken väg som kördes.
 *
 * @return array{status:int, res:array<string, mixed>, tenants:array<int, bool>, fanout:bool}
 */
function flow_graph_notifications_dispatch(array $payload): array
{
    $ids = flow_graph_notifications_fanout_ids();
    if ($ids === []) {
        $res = flow_graph_notifications($payload);
        $stored = flow_graph_notifications_apply($res);

        return ['status' => $stored ? flow_graph_hook_http_status($res) : 503, 'res' => $res, 'tenants' => [], 'fanout' => false];
    }
    $wants = [];
    foreach ($ids as $tid) {
        // En kund med oläsbar hemlighet får ingen träff, men tar inte med sig övriga kunder.
        try {
            $cs = trim((string) flow_tenant_enter($tid, static fn (): string => (string) (flow_graph_config()['client_state'] ?? '')));
        } catch (Throwable) {
            $cs = '';
        }
        $wants[$tid] = $cs;
    }
    $groups = [];
    $out = ['ok' => true, 'accepted' => 0, 'rejected' => 0, 'auth_failed' => 0, 'jobs' => [], 'reset' => [], 'renew' => [], 'removed' => []];
    foreach ((array) ($payload['value'] ?? []) as $n) {
        if (!is_array($n)) {
            $out['rejected']++;
            continue;
        }
        $cs = trim((string) ($n['clientState'] ?? ''));
        $hits = [];
        foreach ($wants as $tid => $want) {
            if ($want !== '' && strlen($want) === strlen($cs) && hash_equals($want, $cs)) {
                $hits[] = $tid;
            }
        }
        if (count($hits) !== 1) {
            $out['rejected']++;
            $out['auth_failed']++;
            continue;
        }
        $groups[$hits[0]][] = $n;
    }
    $stored = true;
    $tenants = [];
    foreach ($groups as $tid => $notes) {
        try {
            [$res, $ok] = flow_tenant_enter((int) $tid, static function () use ($notes): array {
                $res = flow_graph_notifications(['value' => $notes]);

                return [$res, flow_graph_notifications_apply($res)];
            });
        } catch (Throwable) {
            $stored = false;
            continue;
        }
        $stored = $stored && $ok;
        foreach (['accepted', 'rejected', 'auth_failed'] as $k) {
            $out[$k] += (int) ($res[$k] ?? 0);
        }
        $out['jobs'] = array_merge($out['jobs'], (array) ($res['jobs'] ?? []));
        $renew = !empty($res['renew']);
        if ($renew || !empty($res['jobs'])) {
            $tenants[(int) $tid] = $renew;
        }
    }

    return ['status' => $stored ? flow_graph_hook_http_status($out) : 503, 'res' => $out, 'tenants' => $tenants, 'fanout' => true];
}

/**
 * Sant när ett sparat Graph-mejl är minst 10 min nyare än senaste krok, omväpning eller skapad prenumeration.
 * Saknad last_hook och saknad omväpning räknas inte: historiska mejl ska inte skapa om i en loop.
 * renewed ingår inte. Ett färskt förnyande ska inte dölja att kroken tystnat.
 */
function flow_graph_hook_is_behind(array $state, string $co): bool
{
    $latest = flow_graph_latest_graph_received_unix($co);
    if ($latest <= 0) {
        return false;
    }
    $hookAt = strtotime((string) ($state['last_hook']['at'] ?? '')) ?: 0;
    $sub = (array) ($state['subs'][$co] ?? []);
    $rearmed = (int) ($sub['hook_rearmed_at'] ?? 0);
    if ($hookAt <= 0 && $rearmed <= 0) {
        return false;
    }
    $born = strtotime((string) ($sub['created'] ?? '')) ?: 0;

    return $latest > max($hookAt, $rearmed, $born) + 600;
}

/* ---------- Prenumerationer + delta ---------- */

function flow_graph_subscriptions_ensure(): array
{
    $c = flow_graph_config();
    if (!$c) {
        return ['ok' => false, 'error' => 'Graph ej konfigurerat.'];
    }
    $exp = gmdate('Y-m-d\TH:i:s\Z', time() + 4000 * 60);
    $state = flow_graph_state();
    $subs = (array) ($state['subs'] ?? []);
    $out = ['ok' => true, 'subs' => []];
    $wantUrl = flow_graph_hook_url();
    $wantCs = trim((string) ($c['client_state'] ?? ''));
    foreach (flow_graph_poll_mailboxes() as $co => $box) {
        $cur = (array) ($subs[$co] ?? []);
        $curId = (string) ($cur['id'] ?? '');
        $curUrl = (string) ($cur['notificationUrl'] ?? '');
        $life = (string) ($cur['lifecycleNotificationUrl'] ?? '');
        $checked = (int) ($cur['checked_at'] ?? 0);
        $behind = flow_graph_hook_is_behind($state, (string) $co);
        $res = null;
        // Graph byter varken notificationUrl eller lifecycleNotificationUrl. Läs den levande posten
        // när tillståndet är osäkert, så en gammal graph-hook.php-URL inte bara förnyas.
        if ($curId !== '' && ($curUrl !== $wantUrl || $life !== $wantUrl || $checked < time() - 3600)) {
            $live = flow_graph_api('GET', 'subscriptions/' . rawurlencode($curId));
            if ($live['code'] === 200) {
                $liveUrl = trim((string) ($live['body']['notificationUrl'] ?? ''));
                if ($liveUrl !== '') {
                    $curUrl = $liveUrl;
                }
                if (array_key_exists('lifecycleNotificationUrl', (array) $live['body'])) {
                    $life = trim((string) $live['body']['lifecycleNotificationUrl']);
                }
                $liveCs = trim((string) ($live['body']['clientState'] ?? ''));
                if ($liveCs !== '' && ($wantCs === '' || strlen($liveCs) !== strlen($wantCs) || !hash_equals($wantCs, $liveCs))) {
                    $curUrl = '';
                    $life = '';
                }
            } elseif ($live['code'] === 404) {
                $curId = '';
            }
        }
        if ($behind) {
            $curUrl = '';
            $life = '';
        }
        if ($curId !== '' && $curUrl === $wantUrl && $life === $wantUrl) {
            $r = flow_graph_api('PATCH', 'subscriptions/' . rawurlencode($curId), ['expirationDateTime' => $exp]);
            if ($r['code'] === 200) {
                $res = [
                    'id' => $curId,
                    'expires' => (string) ($r['body']['expirationDateTime'] ?? $exp),
                    'renewed' => date('c'),
                    'notificationUrl' => $wantUrl,
                    'lifecycleNotificationUrl' => $wantUrl,
                    'checked_at' => time(),
                ];
                if ((string) ($cur['created'] ?? '') !== '') {
                    $res['created'] = (string) $cur['created'];
                }
                if ((int) ($cur['hook_rearmed_at'] ?? 0) > 0) {
                    $res['hook_rearmed_at'] = (int) $cur['hook_rearmed_at'];
                }
            }
        }
        if ($res === null && $curId !== '' && ($curUrl !== $wantUrl || $life !== $wantUrl)) {
            $del = flow_graph_api('DELETE', 'subscriptions/' . rawurlencode($curId));
            if (in_array($del['code'], [200, 202, 204, 404], true)) {
                $curId = '';
            } else {
                $res = [
                    'id' => $curId,
                    'expires' => (string) ($cur['expires'] ?? ''),
                    'notificationUrl' => $curUrl,
                    'lifecycleNotificationUrl' => $life,
                    'error' => flow_graph_public_error($del),
                    'error_at' => date('c'),
                ];
            }
        }
        if ($res === null) {
            $r = flow_graph_api('POST', 'subscriptions', [
                'changeType' => 'created',
                'notificationUrl' => $wantUrl,
                'lifecycleNotificationUrl' => $wantUrl,
                'resource' => "users/{$box}/mailFolders('inbox')/messages",
                'expirationDateTime' => $exp,
                'clientState' => (string) $c['client_state'],
            ]);
            if ($r['code'] === 201 && (string) ($r['body']['id'] ?? '') !== '') {
                $res = [
                    'id' => (string) ($r['body']['id'] ?? ''),
                    'expires' => (string) ($r['body']['expirationDateTime'] ?? $exp),
                    'created' => date('c'),
                    'notificationUrl' => $wantUrl,
                    'lifecycleNotificationUrl' => $wantUrl,
                    'checked_at' => time(),
                ];
                if ($behind) {
                    $res['hook_rearmed_at'] = time();
                }
            } else {
                $err = flow_graph_public_error($r);
                $res = [
                    'id' => $curId,
                    'expires' => (string) ($cur['expires'] ?? ''),
                    'notificationUrl' => $curUrl,
                    'lifecycleNotificationUrl' => $life,
                    'error' => $err,
                    'error_at' => date('c'),
                ];
            }
        }
        $out['subs'][$co] = $res;
        $err = trim((string) ($res['error'] ?? ''));
        if ($err === '') {
            flow_graph_state_update(function (array &$d) use ($co, $res) {
                $d['subs'][$co] = $res;
                return true;
            });
        } else {
            $prev = trim((string) ($cur['error'] ?? ''));
            if ($prev !== $err || (string) ($cur['id'] ?? '') !== (string) ($res['id'] ?? '')) {
                flow_graph_state_update(function (array &$d) use ($co, $res) {
                    $d['subs'][$co] = $res;
                    return true;
                });
            }
            if ($prev !== $err && function_exists('flow_log_app_error')) {
                flow_log_app_error('inkorg', 'Graph-prenumeration ' . $co . ': ' . $err);
            }
            $out['ok'] = false;
        }
    }
    return $out;
}

/** Sant när en pollad mejlbox saknar prenumeration, har feltext, annan URL, tyst krok eller går ut inom ett dygn. */
function flow_graph_subs_need_renew(): bool
{
    if (!flow_graph_configured()) {
        return false;
    }
    $state = flow_graph_state();
    $subs = (array) ($state['subs'] ?? []);
    $soon = time() + 86400;
    foreach (flow_graph_poll_mailboxes() as $co => $box) {
        unset($box);
        $s = (array) ($subs[$co] ?? []);
        if ((string) ($s['id'] ?? '') === '' || trim((string) ($s['error'] ?? '')) !== '') {
            return true;
        }
        if ((string) ($s['notificationUrl'] ?? '') !== flow_graph_hook_url()) {
            return true;
        }
        if ((string) ($s['lifecycleNotificationUrl'] ?? '') !== flow_graph_hook_url()) {
            return true;
        }
        if ((int) ($s['checked_at'] ?? 0) < time() - 3600) {
            return true;
        }
        $exp = strtotime((string) ($s['expires'] ?? ''));
        if ($exp === false || $exp < $soon) {
            return true;
        }
        if (flow_graph_hook_is_behind($state, (string) $co)) {
            return true;
        }
    }
    return false;
}

/** Delta på inkorgen per mejlbox: allt som missats av webhooken tas in (idempotent). */
function flow_graph_delta(int $days = 0, int $maxPages = 10): array
{
    if (function_exists('flow_pdo_hold_push')) {
        flow_pdo_hold_push();
    }
    try {
        return flow_graph_delta_held($days, $maxPages);
    } finally {
        if (function_exists('flow_pdo_hold_pop')) {
            flow_pdo_hold_pop();
        }
        if (empty($GLOBALS['_FLOW_IX_WARM_DEFER']) && function_exists('flow_inkorg_count_warm_pending')) {
            try {
                flow_inkorg_count_warm_pending();
            } catch (Throwable) {
            }
        }
    }
}

function flow_graph_delta_progress_max(string $current, string $candidate): string
{
    $candidate = trim($candidate);
    if ($candidate === '') {
        return $current;
    }
    if ($current === '') {
        return $candidate;
    }
    $a = strtotime($current);
    $b = strtotime($candidate);
    if ($b === false) {
        return $current;
    }
    if ($a === false || $b > $a) {
        return $candidate;
    }

    return $current;
}

/** Tid att börja om från: nyaste sedda mejlet minus 10 min, annars senaste lyckade delta minus 10 min. */
function flow_graph_delta_since_unix(array $state, string $co, string $progressIso = ''): int
{
    $progressIso = $progressIso !== '' ? $progressIso : (string) ($state['delta_progress'][$co] ?? '');
    $fromProgress = 0;
    $progressAt = strtotime($progressIso);
    if ($progressAt !== false && $progressAt > 0) {
        $fromProgress = $progressAt - 600;
    }
    $explicit = (int) ($state['delta_since'][$co] ?? 0);
    if ($fromProgress > 0 || $explicit > 0) {
        return max($fromProgress, $explicit);
    }
    $lastOk = (int) ($state['delta_ok_at'][$co] ?? 0);
    if ($lastOk > 0) {
        return $lastOk - 600;
    }

    return time();
}

function flow_graph_delta_time_link(string $box, int $sinceUnix): string
{
    $since = gmdate('Y-m-d\TH:i:s\Z', $sinceUnix);

    return 'users/' . rawurlencode($box) . "/mailFolders('inbox')/messages/delta?\$select=id,receivedDateTime&\$filter=receivedDateTime+ge+{$since}";
}

function flow_graph_tick_time_up(): bool
{
    $deadline = (float) ($GLOBALS['_FLOW_GRAPH_TICK_DEADLINE'] ?? 0);

    return $deadline > 0 && microtime(true) >= $deadline - 0.4;
}

/** Nyaste redan sparade Graph-mejlet. 0 om inkorgen saknar källan. */
function flow_graph_latest_graph_received_unix(string $co): int
{
    $prefix = 'graph-' . $co;
    if (isset($GLOBALS['_FLOW_INKORG_MSGS']) && is_array($GLOBALS['_FLOW_INKORG_MSGS'])
        && function_exists('flow_inkorg_messages_fp')
        && (string) ($GLOBALS['_FLOW_INKORG_MSGS_FP'] ?? '') === flow_inkorg_messages_fp()) {
        $latest = 0;
        foreach ($GLOBALS['_FLOW_INKORG_MSGS'] as $m) {
            if (!is_array($m) || (string) ($m['source'] ?? '') !== $prefix) {
                continue;
            }
            $t = strtotime((string) ($m['received_at'] ?? ''));
            if ($t !== false && $t > $latest) {
                $latest = $t;
            }
        }

        return $latest;
    }
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        return $store->latestReceivedUnixForSource($prefix);
    }
    $latest = 0;
    foreach (flow_inkorg_messages() as $m) {
        if ((string) ($m['source'] ?? '') !== $prefix) {
            continue;
        }
        $t = strtotime((string) ($m['received_at'] ?? ''));
        if ($t !== false && $t > $latest) {
            $latest = $t;
        }
    }

    return $latest;
}

/**
 * Startpunkt för listbackfyllningen: senaste graph-mejlet minus 10 minuter. Undantag: en låda som inte är live (till exempel
 * Filial under parallellperioden) vars senaste sparade graph-mejl är äldre än fångstfönstret (48 timmar), eller saknas, börjar
 * från «nu». Annars skulle gamla rader bakåtfylla hundratals mejl när lådan börjar pollas. Live-lådor (Huvudkontor) tar alltid
 * luckan efter ett driftstopp, hur långt det än var.
 */
function flow_graph_list_start_unix(string $co): int
{
    $latest = flow_graph_latest_graph_received_unix($co);
    if (!isset(flow_graph_ingest_mailboxes()[$co])) {
        $window = (int) ($GLOBALS['_FLOW_GRAPH_LEAD_CATCHUP_SEC'] ?? FLOW_GRAPH_LEAD_CATCHUP_SEC);
        if ($latest <= 0 || $latest < time() - max(0, $window)) {
            return time();
        }
    }

    return $latest > 0 ? $latest - 600 : time();
}

function flow_graph_list_time_link(string $box, int $sinceUnix, bool $orderBy): string
{
    $since = gmdate('Y-m-d\TH:i:s\Z', max(0, $sinceUnix));
    $q = "\$select=id,receivedDateTime&\$filter=receivedDateTime+ge+{$since}&\$top=50";
    if ($orderBy) {
        $q .= '&$orderby=receivedDateTime+asc';
    }

    return 'users/' . rawurlencode($box) . "/mailFolders('inbox')/messages?" . $q;
}

/**
 * Sparar deltacursor efter varje läst sida så ett avbrutet tick inte tappar nästa länk.
 * En tom filtrerad deltaLink flyttar inte markören till «nu».
 */
function flow_graph_delta_store_cursor(string $co, string $deltaLink, string $nextLink, string $progress, bool $bumpNow): void
{
    if ($deltaLink !== '') {
        if ($bumpNow) {
            $progress = flow_graph_delta_progress_max($progress, gmdate('Y-m-d\TH:i:s\Z'));
        }
        flow_graph_state_update(function (array &$d) use ($co, $deltaLink, $progress) {
            $d['delta'][$co] = $deltaLink;
            $d['delta_ok_at'][$co] = time();
            if ($progress !== '') {
                $d['delta_progress'][$co] = $progress;
            }
            unset($d['delta_since'][$co]);

            return true;
        });

        return;
    }
    if ($nextLink === '') {
        return;
    }
    flow_graph_state_update(function (array &$d) use ($co, $nextLink, $progress) {
        $d['delta'][$co] = $nextLink;
        if ($progress !== '') {
            $d['delta_progress'][$co] = $progress;
        }

        return true;
    });
}

/** Sidan får flytta markören bara när varje id är sparat, dubblett eller överhoppat. */
function flow_graph_ingest_kept(array $res): bool
{
    return !empty($res['ok']);
}

/**
 * Listar inkorgen från senaste sparade Graph-mejlet minus 10 min.
 * En tom filtrerad deltaLink är inte ett bevis på att luckan är läst.
 *
 * @param array{seen:int,new:int,duplicates:int,errors:int,limited?:bool,error?:string,list_error?:string} $st
 * @return array{seen:int,new:int,duplicates:int,errors:int,limited?:bool,error?:string,list_error?:string}
 */
function flow_graph_list_backfill(string $co, string $box, array $st): array
{
    if (!flow_graph_configured()) {
        return $st;
    }
    $state = flow_graph_state();
    $pendingList = (string) ($state['delta_list'][$co] ?? '');
    if ($pendingList === '' && (int) ($state['delta_listed_through'][$co] ?? 0) > 0) {
        return $st;
    }
    $cursor = (string) ($state['delta'][$co] ?? '');
    if ($pendingList === '' && $cursor !== '' && !str_contains($cursor, 'deltatoken')) {
        return $st;
    }
    $link = $pendingList;
    if ($link === '') {
        $link = flow_graph_list_time_link($box, flow_graph_list_start_unix($co), true);
    }
    $orderRetry = str_contains($link, 'orderby');
    $progress = (string) ($state['delta_progress'][$co] ?? '');
    $recoverySeconds = (float) ($GLOBALS['_FLOW_GRAPH_DELTA_RECOVERY_SECONDS'] ?? FLOW_GRAPH_DELTA_RECOVERY_SECONDS);
    $started = microtime(true);
    $pages = 0;
    while ($link !== '' && $pages < FLOW_GRAPH_DELTA_RECOVERY_PAGES) {
        if (flow_graph_tick_time_up() || ($pages > 0 && (microtime(true) - $started) >= $recoverySeconds)) {
            $st['limited'] = true;
            if ($link !== '') {
                $keep = $link;
                $keepProgress = $progress;
                flow_graph_state_update(function (array &$d) use ($co, $keep, $keepProgress) {
                    $d['delta_list'][$co] = $keep;
                    if ($keepProgress !== '') {
                        $d['delta_progress'][$co] = $keepProgress;
                    }

                    return true;
                });
            }
            break;
        }
        $r = flow_graph_api('GET', $link, null, ['Prefer: odata.maxpagesize=50']);
        if ($orderRetry && (int) $r['code'] === 400 && str_contains($link, 'orderby')) {
            $link = flow_graph_list_time_link($box, flow_graph_list_start_unix($co), false);
            $orderRetry = false;
            continue;
        }
        if ((int) $r['code'] !== 200) {
            $st['list_error'] = flow_graph_public_error($r);
            break;
        }
        $orderRetry = false;
        $pageLink = $link;
        $pageFailed = false;
        foreach ((array) ($r['body']['value'] ?? []) as $m) {
            if (!is_array($m) || (string) ($m['id'] ?? '') === '') {
                continue;
            }
            $progress = flow_graph_delta_progress_max($progress, (string) ($m['receivedDateTime'] ?? ''));
            $st['seen']++;
            try {
                $res = flow_graph_ingest_backfill($co, (string) $m['id'], (string) ($m['receivedDateTime'] ?? ''));
            } catch (Throwable $e) {
                $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : $e->getMessage();
                if (function_exists('flow_log_mask_text')) {
                    $why = trim(flow_log_mask_text($why));
                }
                $res = ['ok' => false, 'error' => $why !== '' ? $why : 'okänt fel'];
            }
            if (!flow_graph_ingest_kept($res)) {
                $pageFailed = true;
                $st['errors']++;
                if (trim((string) ($st['error'] ?? '')) === '') {
                    $st['error'] = trim((string) ($res['error'] ?? '')) !== '' ? trim((string) $res['error']) : 'okänt fel';
                }
            } elseif (!empty($res['duplicate']) || !empty($res['skipped'])) {
                $st['duplicates']++;
            } else {
                $st['new']++;
            }
        }
        $pages++;
        if ($pageFailed) {
            // Misslyckat intag: behåll sidan. Nästa tick läser samma länk.
            $keep = $pageLink;
            flow_graph_state_update(function (array &$d) use ($co, $keep) {
                $d['delta_list'][$co] = $keep;
                unset($d['delta_listed_through'][$co]);

                return true;
            });
            break;
        }
        $link = (string) ($r['body']['@odata.nextLink'] ?? '');
        $saveLink = $link;
        $saveProgress = $progress;
        $done = $saveLink === '';
        if ($done) {
            $saveProgress = flow_graph_delta_progress_max($saveProgress, gmdate('Y-m-d\TH:i:s\Z'));
        }
        flow_graph_state_update(function (array &$d) use ($co, $saveLink, $saveProgress, $done) {
            if ($done) {
                unset($d['delta_list'][$co]);
                $d['delta_listed_through'][$co] = time();
            } else {
                $d['delta_list'][$co] = $saveLink;
            }
            if ($saveProgress !== '') {
                $d['delta_progress'][$co] = $saveProgress;
            }

            return true;
        });
    }

    return $st;
}

function flow_graph_delta_held(int $days, int $maxPages): array
{
    unset($days);
    $out = ['ok' => true, 'boxes' => []];
    // Bolag i Help Scout: glöm deltaläget så att en senare återkoppling börjar från «nu» (ingen bakåtfyllning).
    $off = array_diff_key(flow_graph_mailboxes(), flow_graph_poll_mailboxes());
    $stored = flow_graph_state();
    $tracked = (array) ($stored['delta'] ?? [])
        + (array) ($stored['delta_ok_at'] ?? [])
        + (array) ($stored['delta_progress'] ?? [])
        + (array) ($stored['delta_since'] ?? [])
        + (array) ($stored['delta_list'] ?? [])
        + (array) ($stored['delta_listed_through'] ?? []);
    if ($off && array_intersect_key($tracked, $off)) {
        flow_graph_state_update(function (array &$d) use ($off) {
            foreach (array_keys($off) as $co) {
                unset(
                    $d['delta'][$co],
                    $d['delta_ok_at'][$co],
                    $d['delta_progress'][$co],
                    $d['delta_since'][$co],
                    $d['delta_list'][$co],
                    $d['delta_listed_through'][$co]
                );
            }
            return true;
        });
    }
    $recoverySeconds = (float) ($GLOBALS['_FLOW_GRAPH_DELTA_RECOVERY_SECONDS'] ?? FLOW_GRAPH_DELTA_RECOVERY_SECONDS);
    foreach (flow_graph_poll_mailboxes() as $co => $box) {
        $state = flow_graph_state();
        $link = (string) ($state['delta'][$co] ?? '');
        $progress = (string) ($state['delta_progress'][$co] ?? '');
        if ($link === '') {
            // Första synken börjar från «nu». Efter 410/400: markör minus 10 min, annars delta_ok_at minus 10 min.
            $link = flow_graph_delta_time_link($box, flow_graph_delta_since_unix($state, (string) $co, $progress));
        }
        $recovery = !str_contains($link, 'deltatoken');
        $pageCap = $recovery ? max($maxPages, FLOW_GRAPH_DELTA_RECOVERY_PAGES) : $maxPages;
        $st = ['seen' => 0, 'new' => 0, 'duplicates' => 0, 'errors' => 0];
        $next = null;
        $resets = 0;
        $emptyFilterDelta = false;
        $started = microtime(true);
        $held = false;
        $p = 0;
        while ($p < $pageCap && $link !== '') {
            if (flow_graph_tick_time_up() || ($recovery && $p > 0 && (microtime(true) - $started) >= $recoverySeconds)) {
                $st['limited'] = true;
                break;
            }
            $requested = $link;
            $r = flow_graph_api('GET', $link, null, ['Prefer: odata.maxpagesize=50']);
            if ($r['code'] === 410 || $r['code'] === 400) {
                $st['error'] = flow_graph_public_error($r);
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('inkorg', 'Graph-delta ' . $co . ': ' . $st['error']);
                }
                $sinceUnix = 0;
                flow_graph_state_update(function (array &$d) use ($co, $progress, &$sinceUnix) {
                    $sinceUnix = flow_graph_delta_since_unix($d, (string) $co, $progress);
                    unset($d['delta'][$co]);
                    $d['delta_since'][$co] = $sinceUnix;
                    if ($progress !== '') {
                        $d['delta_progress'][$co] = $progress;
                    }
                    return true;
                });
                $st['reset'] = true;
                $next = null;
                if ($resets >= 1) {
                    $link = '';
                    break;
                }
                $resets++;
                $recovery = true;
                $pageCap = $p + 1 + FLOW_GRAPH_DELTA_RECOVERY_PAGES;
                $started = microtime(true);
                $link = flow_graph_delta_time_link($box, $sinceUnix);
                $p++;
                continue;
            }
            if ($r['code'] !== 200) {
                $st['error'] = flow_graph_public_error($r);
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('inkorg', 'Graph-delta ' . $co . ': ' . $st['error']);
                }
                break;
            }
            $pageFailed = false;
            $pageDone = 0;
            // Id:n som en tidigare tick redan hann klara på just den här sidan: hoppas över utan Graph-anrop (annars livelock).
            // Ett lyckat intag är idempotent, så hoppet är säkert även om sidans länk skulle ha ändrats (tidsfilter efter 410).
            $resume = array_slice(array_values((array) ((flow_graph_state()['delta_resume'][$co] ?? [])['ids'] ?? [])), -200);
            $doneIds = $resume;
            $pageErr = false;
            foreach ((array) ($r['body']['value'] ?? []) as $m) {
                if (!is_array($m) || isset($m['@removed']) || (string) ($m['id'] ?? '') === '') {
                    continue;
                }
                if (in_array((string) $m['id'], $resume, true)) {
                    $progress = flow_graph_delta_progress_max($progress, (string) ($m['receivedDateTime'] ?? ''));
                    continue;
                }
                if ($pageDone > 0 && flow_graph_tick_time_up()) {
                    // Tiden slut mitt i sidan: sidan hålls (som vid fel). Klara id:n sparas så nästa tick kommer längre.
                    $pageFailed = true;
                    $st['limited'] = true;
                    if (!$pageErr) {
                        flow_graph_state_update(static function (array &$d) use ($co, $doneIds): bool {
                            $d['delta_resume'][$co] = ['ids' => array_slice($doneIds, -200)];

                            return true;
                        });
                    }
                    break;
                }
                $pageDone++;
                $progress = flow_graph_delta_progress_max($progress, (string) ($m['receivedDateTime'] ?? ''));
                $st['seen']++;
                $graphId = (string) $m['id'];
                try {
                    $res = flow_graph_ingest_backfill($co, $graphId, (string) ($m['receivedDateTime'] ?? ''));
                } catch (Throwable $e) {
                    $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : $e->getMessage();
                    if (function_exists('flow_log_mask_text')) {
                        $why = trim(flow_log_mask_text($why));
                    }
                    if ($why === '') {
                        $why = 'okänt fel';
                    }
                    $res = ['ok' => false, 'error' => $why];
                }
                if (flow_graph_ingest_kept($res)) {
                    $doneIds[] = $graphId;
                } else {
                    $pageErr = true;
                }
                if (!flow_graph_ingest_kept($res)) {
                    $pageFailed = true;
                    $st['errors']++;
                    $why = trim((string) ($res['error'] ?? ''));
                    if ($why === '') {
                        $why = 'okänt fel';
                    }
                    if (trim((string) ($st['error'] ?? '')) === '') {
                        $st['error'] = $why;
                    }
                    if (function_exists('flow_log_app_error')) {
                        $logWhy = function_exists('flow_log_mask_text') ? trim(flow_log_mask_text($why)) : $why;
                        flow_log_app_error('inkorg', 'Graph-intag ' . $co . ': ' . ($logWhy !== '' ? $logWhy : 'okänt fel'));
                    }
                } elseif (!empty($res['duplicate']) || !empty($res['skipped'])) {
                    $st['duplicates']++;
                } else {
                    $st['new']++;
                }
            }
            $deltaLink = (string) ($r['body']['@odata.deltaLink'] ?? '');
            $nextLink = (string) ($r['body']['@odata.nextLink'] ?? '');
            if ($pageFailed) {
                // Fel på sidan: skriv inte deltaLink eller nextLink. Nästa tick tar samma sida.
                $held = true;
                break;
            }
            if ($resume !== []) {
                flow_graph_state_update(static function (array &$d) use ($co): bool {
                    unset($d['delta_resume'][$co]);

                    return true;
                });
            }
            $link = $nextLink;
            $next = $deltaLink !== '' ? $deltaLink : $next;
            if ($deltaLink !== '' && !str_contains($requested, 'deltatoken') && (int) $st['seen'] === 0) {
                $emptyFilterDelta = true;
            } elseif ((int) $st['seen'] > 0) {
                $emptyFilterDelta = false;
            }
            if ($link !== '' && !str_contains($link, 'deltatoken')) {
                $recovery = true;
                $pageCap = max($pageCap, FLOW_GRAPH_DELTA_RECOVERY_PAGES);
            }
            $bump = $deltaLink !== '' && !$emptyFilterDelta && (int) (flow_graph_state()['delta_listed_through'][$co] ?? 0) > 0;
            flow_graph_delta_store_cursor((string) $co, $deltaLink, $deltaLink === '' ? $link : '', $progress, $bump);
            $p++;
        }
        if (!$held && $next) {
            $bump = !$emptyFilterDelta && (int) (flow_graph_state()['delta_listed_through'][$co] ?? 0) > 0;
            flow_graph_delta_store_cursor((string) $co, (string) $next, '', $progress, $bump);
        } elseif (!$held && $link !== '') {
            // Fler sidor kvar: spara nextLink och hur långt vi kom, så en utgången länk inte börjar om från samma tid.
            flow_graph_delta_store_cursor((string) $co, '', $link, $progress, false);
        }
        $st = flow_graph_list_backfill((string) $co, (string) $box, $st);
        $out['boxes'][$co] = $st;
    }
    return $out;
}

function flow_graph_status_remember(array $subs, array $delta): void
{
    $boxes = isset($delta['boxes']) && is_array($delta['boxes']) ? $delta['boxes'] : [];
    $dir = flow_inkorg_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $subsError = [];
    $subsOk = !array_key_exists('ok', $subs) || !empty($subs['ok']);
    $listed = (array) ($subs['subs'] ?? []);
    if (($subs['skipped'] ?? '') === 'färsk') {
        $listed = (array) (flow_graph_state()['subs'] ?? []);
        $subsOk = true;
    }
    foreach ($listed as $co => $s) {
        if (!is_array($s)) {
            continue;
        }
        $err = trim((string) ($s['error'] ?? ''));
        if ($err !== '') {
            $subsError[(string) $co] = $err;
            $subsOk = false;
        }
    }
    $dailyPath = $dir . '/graph-daily.json';
    $prev = flow_graph_json_read($dailyPath);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    flow_graph_json_write($dir . '/graph-poll.json', ['at' => time(), 'result' => $boxes]);
    flow_graph_json_write($dailyPath, [
        'date' => (string) ($prev['date'] ?? '') !== '' ? (string) $prev['date'] : $today,
        'at' => time(),
        'result' => [
            'subs_ok' => $subsOk,
            'subs_error' => $subsError,
            'delta' => $boxes,
        ],
    ]);
}

/**
 * Köar Graph-id från webhooken. Bara bolag och id, ingen kundtext.
 * Sant när varje jobb finns i kön (ny rad eller samma rad sedan tidigare).
 *
 * @param list<array{0:string,1:string}|array<int,string>> $jobs
 */
/** sha256 av bolag och Graph-id. Samma par blir samma rad. */
function flow_graph_hook_queue_key(string $company, string $messageId): string
{
    // Global PK i graph_hook_queue: kund > 1 får tenant i hashen så samma mejl hos två kunder blir två rader.
    $t = flow_graph_tenant();

    return hash('sha256', ($t > 1 ? 't' . $t . "\n" : '') . $company . "\n" . $messageId);
}

function flow_graph_hook_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    if (!is_object($store) || !method_exists($store, 'pdo')) {
        return null;
    }
    $pdo = $store->pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_ensure_graph_hook_queue')) {
        flow_ensure_graph_hook_queue($pdo, $driver);
    }

    return $pdo;
}

function flow_graph_hook_enqueue(array $jobs): bool
{
    $add = [];
    foreach ($jobs as $job) {
        if (!is_array($job)) {
            continue;
        }
        $co = trim((string) ($job[0] ?? ''));
        $id = trim((string) ($job[1] ?? ''));
        if ($co === '' || $id === '') {
            continue;
        }
        $add[$co . "\n" . $id] = [$co, $id];
    }
    if ($add === []) {
        return true;
    }
    $pdo = flow_graph_hook_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $stmt = InboxRestRepository::graphInsertStatement($pdo, $driver === 'mysql');
    $now = date('Y-m-d H:i:s');
    $check = InboxRestRepository::graphExistsStatement($pdo);
    foreach ($add as [$co, $id]) {
        $key = flow_graph_hook_queue_key($co, $id);
        $stmt->execute([
            $key,
            mb_substr($co, 0, 32),
            $id,
            $now,
        ]);
        $check->execute([flow_tenant_param(), $key]);
        if ($check->fetchColumn() === false) {
            return false;
        }
    }

    return true;
}

/**
 * Mätning: sätter last_hook.direct till 'ja' (direktintag kördes), 'las' (draindet var upptaget, ticken tar det) eller orsaken till att det hoppades över (gzip, zlib).
 * Bara en kort orsakskod. last_hook skrivs om vid varje notis, så värdet gäller den senaste.
 */
function flow_graph_hook_direct_note(string $why): void
{
    $why = in_array($why, ['ja', 'gzip', 'zlib', 'las'], true) ? $why : 'nej';
    try {
        flow_graph_state_update(static function (array &$d) use ($why): bool {
            if (!is_array($d['last_hook'] ?? null)) {
                $d['last_hook'] = [];
            }
            $d['last_hook']['direct'] = $why;

            return true;
        });
    } catch (Throwable) {
    }
}

/**
 * Senaste lyckade intag per bolag: bara tid, bolag, via och väntetid. Ingen avsändare, inget ämne, ingen kod, inget meddelande-id.
 */
function flow_graph_last_ingest_remember(string $company, string $queuedAt, string $via): void
{
    $via = $via === 'hook' ? 'hook' : 'tick';
    $queued = $queuedAt !== '' ? strtotime($queuedAt) : false;
    $wait = $queued === false ? -1 : max(0, time() - $queued);
    flow_graph_state_update(static function (array &$d) use ($company, $via, $wait): bool {
        $d['last_ingest'][$company] = ['at' => date('c'), 'via' => $via, 'wait_s' => $wait];

        return true;
    });
}

/**
 * Tar kön. Tick (via 'tick') tar allt inom sin tidsbudget. Webhooken (via 'hook') tar högst $limit rader och stannar vid $deadline.
 * Raden tas bort först när intaget är ok, och ett lyckat intag stämplas i last_ingest.
 */
function flow_graph_hook_drain(int $limit = 0, float $deadline = 0.0, string $via = 'tick'): int
{
    return (int) flow_graph_hook_drain_ex($limit, $deadline, $via)['done'];
}

/**
 * Som flow_graph_hook_drain men skiljer upptaget lås från noll rader.
 *
 * @return array{done:int, busy:bool}
 */
function flow_graph_hook_drain_ex(int $limit = 0, float $deadline = 0.0, string $via = 'tick'): array
{
    $via = $via === 'hook' ? 'hook' : 'tick';
    $lock = flow_graph_drain_lock($via);
    if ($lock === false) {
        if ($via === 'tick') {
            // Syns i flow_graph_status (last_drain_skip), så en tick som svälter av webhookar kan upptäckas.
            try {
                flow_graph_state_update(static function (array &$d): bool {
                    $d['last_drain_skip'] = ['at' => date('c'), 'via' => 'tick'];

                    return true;
                });
            } catch (Throwable) {
            }
        }

        return ['done' => 0, 'busy' => true];
    }
    try {
        return ['done' => flow_graph_hook_drain_rows($limit, $deadline, $via), 'busy' => false];
    } finally {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }
}

/**
 * Lås mellan webhookens direktintag och tickens drain, så samma mejl inte tas in av båda samtidigt (kön har ingen lease).
 * Webhooken tar ett delat lås (flera mejl kan tas in samtidigt, raderna är redan uppdelade via claim). Ticken tar ett
 * ensamt lås och hoppar över drain när en webhook håller det (delta tar det som ändå missas). Låset släpps när processen dör.
 * Går filen inte att öppna körs drain utan lås.
 *
 * @return resource|false|null false = upptaget, null = inget lås kunde öppnas
 */
function flow_graph_drain_lock(string $via)
{
    $fh = @fopen(flow_inkorg_dir() . '/graph-drain-t' . flow_graph_tenant() . '.lock', 'c');
    if (!is_resource($fh)) {
        return null;
    }
    if (!@flock($fh, ($via === 'hook' ? LOCK_SH : LOCK_EX) | LOCK_NB)) {
        @fclose($fh);

        return false;
    }

    return $fh;
}

function flow_graph_hook_drain_rows(int $limit, float $deadline, string $via): int
{
    try {
        $pdo = flow_graph_hook_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        $cap = FLOW_GRAPH_HOOK_ATTEMPTS;
        $rows = InboxRestRepository::graphDueRows($pdo, (int) $cap);
        if ($rows === []) {
            return 0;
        }
        $claim = InboxRestRepository::graphClaimStatement($pdo);
        $del = InboxRestRepository::graphDeleteStatement($pdo);
        $done = 0;
        $tried = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($limit > 0 && $tried >= $limit) || ($deadline > 0 && microtime(true) >= $deadline)) {
                break;
            }
            $key = (string) ($row['idem_key'] ?? '');
            $co = trim((string) ($row['company'] ?? ''));
            $id = trim((string) ($row['message_id'] ?? ''));
            $attempts = (int) ($row['attempts'] ?? 0);
            if ($key === '' || $co === '' || $id === '' || $attempts >= $cap) {
                continue;
            }
            // Webhooken tar bara färska rader. Rader som redan misslyckats ligger kvar åt ticken, så försöken inte tar slut på minuter.
            if ($via === 'hook' && $attempts > 0) {
                continue;
            }
            $claim->execute([flow_tenant_param(), $key, $attempts]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $tried++;
            try {
                $r = flow_graph_ingest_once($co, $id);
            } catch (Throwable $e) {
                $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : '';
                if (function_exists('flow_log_mask_text')) {
                    $why = trim(flow_log_mask_text($why));
                }
                if ($why === '') {
                    $why = 'okänt fel';
                }
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('inkorg', 'Graph-hook kö: ' . $why);
                }
                $r = ['ok' => false];
            }
            if (!empty($r['ok'])) {
                $del->execute([flow_tenant_param(), $key]);
                $done++;
                try {
                    flow_graph_last_ingest_remember($co, (string) ($row['queued_at'] ?? ''), $via);
                } catch (Throwable) {
                }
                continue;
            }
            if ($attempts + 1 >= $cap && function_exists('flow_log_app_error')) {
                flow_log_app_error('inkorg', 'Graph-hook kö: försök slut (' . $co . ')');
            }
        }

        return $done;
    } catch (Throwable $e) {
        $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : '';
        if (function_exists('flow_log_mask_text')) {
            $why = trim(flow_log_mask_text($why));
        }
        if ($why !== '' && function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'Graph-hook kö: ' . $why);
        }

        return 0;
    }
}

/**
 * Tick: delta och listlucka först, status direkt efter, prenumeration bara om tid finns kvar.
 * Förnyelsen är ett långt Graph-anrop. Låg den före deltat dog tickens tidsgräns innan något mejl lästes.
 *
 * @return array{subscriptions: array<string, mixed>, delta: array<string, mixed>, hook: int}
 */
function flow_graph_mail_tick(float $deadline = 0.0): array
{
    if ($deadline > 0) {
        $GLOBALS['_FLOW_GRAPH_TICK_DEADLINE'] = $deadline;
        $left = (int) floor($deadline - microtime(true));
        if ($left > 0) {
            $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = max(1, min(25, $left));
        }
    }
    unset($GLOBALS['_FLOW_TICK_GRAPH_NOTE']);
    try {
        // Kön tömdes förut utan tak och deadline (#1291): en webhook-skur gav hundratals intag i en tick och PHP-taket slog.
        // Drain får högst hälften av tiden; resten ligger kvar i kön till nästa tick.
        $drainDeadline = $deadline > 0 ? microtime(true) + max(0.5, ($deadline - microtime(true)) / 2) : 0.0;
        if (function_exists('flow_tick_run_step')) {
            flow_tick_run_step('graph_hook', false);
        }
        $hook = flow_graph_hook_drain(0, $drainDeadline);
        $GLOBALS['_FLOW_TICK_GRAPH_NOTE'] = 'hook=' . (int) $hook;
        if (function_exists('flow_tick_run_step')) {
            flow_tick_run_step('graph_delta', false);
        }
        $delta = flow_graph_delta(0, 3);
        $GLOBALS['_FLOW_TICK_GRAPH_NOTE'] = 'hook=' . (int) $hook . ',seen=' . array_sum(array_map(static fn ($b): int => is_array($b) ? (int) ($b['seen'] ?? 0) : 0, (array) ($delta['boxes'] ?? [])));
        if (function_exists('flow_tick_run_step')) {
            flow_tick_run_step('graph_subs', false);
        }
        $subs = ['ok' => true, 'skipped' => 'färsk', 'subs' => (array) (flow_graph_state()['subs'] ?? [])];
        flow_graph_status_remember($subs, $delta);
        $remain = $deadline > 0 ? $deadline - microtime(true) : 999.0;
        if ($remain >= 3.0 && flow_graph_subs_need_renew()) {
            if ($deadline > 0) {
                $left = (int) floor($remain);
                if ($left > 0) {
                    $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = max(1, min(25, $left));
                }
            }
            $subs = flow_graph_subscriptions_ensure();
            flow_graph_status_remember($subs, $delta);
        }
        // Skräpposten sist och bara med tid över: inkorgen går alltid före.
        $junk = [];
        if ($deadline <= 0 || $deadline - microtime(true) >= 3.0) {
            if ($deadline > 0) {
                $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = max(1, min(25, (int) floor($deadline - microtime(true))));
            }
            $junk = flow_graph_junk_sync();
        }

        return ['subscriptions' => $subs, 'delta' => $delta, 'hook' => $hook, 'junk' => $junk];
    } finally {
        unset($GLOBALS['_FLOW_GRAPH_TICK_DEADLINE'], $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'], $GLOBALS['_FLOW_GRAPH_BUDGET_CAP']);
    }
}

function flow_graph_sync(): array
{
    $own = empty($GLOBALS['_FLOW_IX_WARM_DEFER']) && empty($GLOBALS['_FLOW_TICK']);
    if ($own) {
        $GLOBALS['_FLOW_IX_WARM_DEFER'] = 1;
    }
    try {
        $subs = flow_graph_subscriptions_ensure();
        $delta = flow_graph_delta();
        flow_graph_status_remember($subs, $delta);

        return ['subscriptions' => $subs, 'delta' => $delta, 'junk' => flow_graph_junk_sync()];
    } finally {
        if ($own) {
            unset($GLOBALS['_FLOW_IX_WARM_DEFER']);
            if (function_exists('flow_inkorg_count_warm_pending')) {
                try {
                    flow_inkorg_count_warm_pending();
                } catch (Throwable) {
                }
            }
        }
    }
}

/**
 * Hämtning av nya mejl. Bara sms-tick / sms-cron. Inte från en sidklick.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_mail_poll(): array
{
    if (!function_exists('flow_graph_configured') || !flow_graph_configured()) {
        return ['ok' => true, 'skipped' => 'graph'];
    }
    try {
        return ['ok' => true, 'graph' => flow_graph_sync()];
    } catch (Throwable $e) {
        $why = function_exists('flow_throwable_log_message') ? flow_throwable_log_message($e) : $e->getMessage();
        if (function_exists('flow_log_mask_text')) {
            $why = trim(flow_log_mask_text($why));
        }
        if ($why === '') {
            $why = 'okänt fel';
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'Graph-poll: ' . $why);
        }
        return ['ok' => false, 'skipped' => 'graph', 'error' => $why];
    }
}

/** Förnya prenumerationer och delta. Bara när tick sätter FLOW_MAIL_POLL. Inte från ett klick. */
function flow_graph_daily_schedule(): void
{
    if (empty($GLOBALS['FLOW_MAIL_POLL'])) {
        return;
    }
    if (PHP_SAPI === 'cli' || !flow_graph_configured()) {
        return;
    }
    if (function_exists('flow_request_skips_deferred_jobs') && flow_request_skips_deferred_jobs()) {
        return;
    }
    $p = flow_inkorg_dir() . '/graph-daily.json';
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    if ((string) (flow_graph_json_read($p)['date'] ?? '') === $today) {
        flow_graph_poll_schedule();
        return;
    }
    $run = static function () use ($p, $today): void {
        $slot = function_exists('flow_db_slot_acquire') ? flow_db_slot_acquire(2) : null;
        if ($slot === null && function_exists('flow_db_slot_acquire')) {
            return;
        }
        $lock = @fopen($p . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (function_exists('flow_db_slot_release')) {
                flow_db_slot_release($slot);
            }
            return;
        }
        try {
            if ((string) (flow_graph_json_read($p)['date'] ?? '') === $today) {
                return;
            }
            // Utan SQL finns ingen spärr. Kör inte sync vid varje sidladdning.
            if (!flow_graph_json_write($p, ['date' => $today, 'at' => time()])) {
                return;
            }
            @set_time_limit(90);
            $r = flow_graph_sync();
            $subErr = [];
            foreach ((array) ($r['subscriptions']['subs'] ?? []) as $co => $s) {
                if (is_array($s) && trim((string) ($s['error'] ?? '')) !== '') {
                    $subErr[(string) $co] = (string) $s['error'];
                }
            }
            $sum = [
                'subs_ok' => !empty($r['subscriptions']['ok']),
                'subs_error' => $subErr,
                'delta' => $r['delta']['boxes'] ?? [],
            ];
            flow_graph_json_write($p, ['date' => $today, 'at' => time(), 'result' => $sum]);
        } catch (Throwable) {
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            if (function_exists('flow_db_slot_release')) {
                flow_db_slot_release($slot);
            }
        }
    };
    if (function_exists('flow_defer_after_response')) {
        flow_defer_after_response($run);
        return;
    }
    register_shutdown_function($run);
}

/**
 * Reserv när webhooken inte når fram: delta högst var 5:e minut
 * (ett Graph-anrop per mejlbox när inget är nytt). Sidklick anropar den inte.
 */
function flow_graph_poll_schedule(int $every = 300): void
{
    if (function_exists('flow_request_skips_deferred_jobs') && flow_request_skips_deferred_jobs()) {
        return;
    }
    $p = flow_inkorg_dir() . '/graph-poll.json';
    if (time() - (int) (flow_graph_json_read($p)['at'] ?? 0) < $every) {
        return;
    }
    $run = static function () use ($p, $every): void {
        $slot = function_exists('flow_db_slot_acquire') ? flow_db_slot_acquire(2) : null;
        if ($slot === null && function_exists('flow_db_slot_acquire')) {
            return;
        }
        $lock = @fopen($p . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (function_exists('flow_db_slot_release')) {
                flow_db_slot_release($slot);
            }
            return;
        }
        try {
            if (time() - (int) (flow_graph_json_read($p)['at'] ?? 0) < $every) {
                return;
            }
            if (!flow_graph_json_write($p, ['at' => time()])) {
                return;
            }
            @set_time_limit(60);
            $GLOBALS['_FLOW_IX_WARM_DEFER'] = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 0) + 1;
            try {
                $r = flow_graph_delta(0, 3);
            } finally {
                $left = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 1) - 1;
                if ($left <= 0) {
                    unset($GLOBALS['_FLOW_IX_WARM_DEFER']);
                    if (function_exists('flow_inkorg_count_warm_pending')) {
                        try {
                            flow_inkorg_count_warm_pending();
                        } catch (Throwable) {
                        }
                    }
                } else {
                    $GLOBALS['_FLOW_IX_WARM_DEFER'] = $left;
                }
            }
            flow_graph_json_write($p, ['at' => time(), 'result' => $r['boxes'] ?? []]);
        } catch (Throwable) {
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            if (function_exists('flow_db_slot_release')) {
                flow_db_slot_release($slot);
            }
        }
    };
    if (function_exists('flow_defer_after_response')) {
        flow_defer_after_response($run);
        return;
    }
    register_shutdown_function($run);
}

/**
 * Prenumerationerna per bolag ur Graph-tillståndet: utgång, senaste kontroll och fel. Inget id och ingen clientState.
 *
 * @param array<string, mixed> $st
 * @return array<string, array<string, mixed>>
 */
function flow_graph_subs_status(array $st): array
{
    $subs = [];
    foreach ((array) ($st['subs'] ?? []) as $co => $s) {
        if (!is_array($s)) {
            continue;
        }
        $checked = (int) ($s['checked_at'] ?? 0);
        $row = [
            'has_id' => (string) ($s['id'] ?? '') !== '',
            'expires' => (string) ($s['expires'] ?? ''),
            'notification_url' => (string) ($s['notificationUrl'] ?? ''),
            'lifecycle_url' => (string) ($s['lifecycleNotificationUrl'] ?? ''),
            'checked_at' => $checked > 0 ? date('c', $checked) : '',
        ];
        $err = trim((string) ($s['error'] ?? ''));
        if ($err !== '') {
            $row['error'] = $err;
        }
        $subs[(string) $co] = $row;
    }
    return $subs;
}

function flow_graph_status(): array
{
    $st = flow_graph_state();
    $count = [];
    $latest = [];
    foreach (flow_inkorg_messages() as $m) {
        $s = (string) ($m['source'] ?? '');
        if (str_starts_with($s, 'graph-')) {
            $count[$s] = ($count[$s] ?? 0) + 1;
            $latest[$s] = max($latest[$s] ?? '', (string) ($m['received_at'] ?? ''));
        }
    }
    $subs = flow_graph_subs_status($st);
    $polled = flow_graph_poll_mailboxes();
    $companies = [];
    foreach (array_keys(flow_graph_mailboxes()) as $co) {
        if (!isset($polled[$co])) {
            $companies[$co] = ['mode' => 'off', 'polled' => false];
        } else {
            // live = bolaget skickar via Graph. Ett pollat bolag som inte är live läses bara in (parallellperiod).
            $companies[$co] = ['mode' => 'graph', 'polled' => true, 'live' => isset(flow_graph_ingest_mailboxes()[$co])];
        }
    }
    return [
        'configured' => flow_graph_configured(),
        'mail_readwrite' => function_exists('flow_svarsutkast_roles_ok') ? flow_svarsutkast_roles_ok(true)['ok'] : null, // ja/nej, null = ingen cachad token (aldrig nätanrop)
        'send_enabled' => flow_inkorg_send_enabled(),
        'ingest' => array_keys(flow_graph_ingest_mailboxes()),
        'companies' => $companies,
        'poll_note' => 'Bolag som pollas men inte är live läses bara in via Graph, utan automatik och utan skicka.',
        'subs' => $subs,
        'delta_set' => array_map(fn($x) => $x !== '', (array) ($st['delta'] ?? [])),
        'delta_progress' => (array) ($st['delta_progress'] ?? []),
        'delta_ok_at' => array_map(static fn($t) => (int) $t > 0 ? date('c', (int) $t) : '', (array) ($st['delta_ok_at'] ?? [])),
        'conversations' => count((array) ($st['conv'] ?? [])),
        'messages' => $count,
        'latest_received' => $latest,
        'daily' => flow_graph_json_read(flow_inkorg_dir() . '/graph-daily.json'),
        'poll' => flow_graph_json_read(flow_inkorg_dir() . '/graph-poll.json'),
        'last_hook' => (array) ($st['last_hook'] ?? []),
        'last_ingest' => (array) ($st['last_ingest'] ?? []),
        'last_drain_skip' => (array) ($st['last_drain_skip'] ?? []),
    ];
}

/* ---------- Skicka (bakom brytaren) ---------- */

function flow_graph_recips(array $list): array
{
    return array_map(fn($a) => ['emailAddress' => ['address' => $a]], array_values($list));
}

/** Svar på ett befintligt Graph-mejl (trådas i kundens klient). */
function flow_graph_reply(string $company, string $graphId, string $to, array $cc, string $text, array $opts = []): array
{
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail($to, $cc, $opts);
        if (!empty($mail['block_to'])) {
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead'];
        }
        $cc = $mail['cc'];
        $opts = $mail['opts'];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte', 'sent' => 0];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send($to, $cc, 'graph-reply');
        if ($why !== '') {
            return ['ok' => false, 'error' => $why];
        }
    }
    if (!flow_inkorg_send_enabled()) {
        return ['ok' => false, 'error' => 'Skicka är avstängt.'];
    }
    // Kopplad M365-brevlåda (kund ≥ 2, delad app): kontot ska höra till trådens bolag (nyckeln), adressen ur kontoraden, aldrig fritext; stängt = fel
    $acct = ($opts['from_account'] ?? '') !== '' ? flow_m365_send_account($company, $opts) : null;
    if ($acct !== null && $acct['error'] !== '') {
        return ['ok' => false, 'error' => $acct['error']];
    }
    // Kopplad brevlåda i testläge (klicktest, demo): ingen HTTP. skicka.php faller då vidare till flow_graph_send, som fångas av flow_inbox_mail_take.
    if ($acct !== null && function_exists('flow_inbox_transport_mode') && flow_inbox_transport_mode() !== 'live') {
        return ['ok' => false, 'error' => 'testläge'];
    }
    if ($acct === null && !isset(flow_graph_ingest_mailboxes()[$company]) && !(($opts['guard_mode'] ?? '') === 'manual' && flow_inkorg_company_manual($company))) {
        return ['ok' => false, 'error' => 'Bolaget kan inte skicka automatiskt.'];
    }
    $box = $acct['box'] ?? (flow_graph_mailboxes()[$company] ?? '');
    if (empty($opts['attachments']) && isset($GLOBALS['_FLOW_GRAPH_ATTACHMENTS']) && is_array($GLOBALS['_FLOW_GRAPH_ATTACHMENTS'])) {
        $opts['attachments'] = $GLOBALS['_FLOW_GRAPH_ATTACHMENTS'];
    }
    $atts = isset($opts['attachments']) && is_array($opts['attachments']) ? $opts['attachments'] : [];
    $rebuilt = flow_mail_att_rebuild($atts);
    if (!$rebuilt['ok']) {
        return ['ok' => false, 'error' => 'bilagan ' . $rebuilt['file'] . ' kunde inte byggas om'];
    }
    $graphFiles = ($atts !== [] && function_exists('flow_outbound_graph_attachments'))
        ? flow_outbound_graph_attachments($rebuilt['atts'])
        : [];
    unset($opts['attachments']);
    // Jobbet får aldrig bära bytes: bilagorna sparas som referenser och byggs om vid uppspelning.
    $jobOpts = $atts !== [] ? $opts + ['attachments' => $atts] : $opts;
    if ($box === '' || $graphId === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Fel mottagare eller bolag.'];
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $gate = flow_send_guard_gate('email', $to, $text, [
            'template' => (string) ($opts['guard_template'] ?? 'svar'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'graph_reply',
            'job' => flow_mail_att_strip_job('graph_reply', ['company' => $company, 'graph_id' => $graphId, 'to' => $to, 'cc' => $cc, 'text' => $text, 'opts' => $jobOpts]),
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
        }
    }
    try {
    $msg = ['toRecipients' => flow_graph_recips([$to])];
    if ($cc || !empty($opts['strip_cc'])) {
        $msg['ccRecipients'] = flow_graph_recips($cc);
    }
    if ($graphFiles !== []) {
        $msg['attachments'] = $graphFiles;
    }
    $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($graphId) . '/reply', ['message' => $msg, 'comment' => $text]);
    $replyOut = $r['code'] === 202 ? ['ok' => true, 'via' => 'graph-reply', 'from' => $box] : flow_graph_fail('graph reply ', $r);
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $replyOut) : $replyOut;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

function flow_graph_send(string $company, string $to, string $subject, string $text, array $cc = [], array $opts = []): array
{
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail($to, $cc, $opts);
        if (!empty($mail['block_to'])) {
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead'];
        }
        $cc = $mail['cc'];
        $opts = $mail['opts'];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte', 'sent' => 0];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send($to, $cc, 'graph-send');
        if ($why !== '') {
            return ['ok' => false, 'error' => $why];
        }
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('mail');
        return ['ok' => false, 'error' => 'Mejl är avstängt under sammanslagning och import.'];
    }
    if (!flow_inkorg_send_enabled()) {
        return ['ok' => false, 'error' => 'Skicka är avstängt.'];
    }
    // Kopplad M365-brevlåda (kund ≥ 2, delad app): kontot ska höra till trådens bolag (nyckeln), adressen ur kontoraden, aldrig fritext; stängt = fel
    $acct = ($opts['from_account'] ?? '') !== '' ? flow_m365_send_account($company, $opts) : null;
    if ($acct !== null && $acct['error'] !== '') {
        return ['ok' => false, 'error' => $acct['error']];
    }
    if ($acct === null && !isset(flow_graph_ingest_mailboxes()[$company]) && !(($opts['guard_mode'] ?? '') === 'manual' && flow_inkorg_company_manual($company))) {
        return ['ok' => false, 'error' => 'Bolaget kan inte skicka automatiskt.'];
    }
    $box = $acct['box'] ?? (flow_graph_mailboxes()[$company] ?? '');
    if (empty($opts['attachments']) && isset($GLOBALS['_FLOW_GRAPH_ATTACHMENTS']) && is_array($GLOBALS['_FLOW_GRAPH_ATTACHMENTS'])) {
        $opts['attachments'] = $GLOBALS['_FLOW_GRAPH_ATTACHMENTS'];
    }
    $atts = isset($opts['attachments']) && is_array($opts['attachments']) ? $opts['attachments'] : [];
    $rebuilt = flow_mail_att_rebuild($atts);
    if (!$rebuilt['ok']) {
        return ['ok' => false, 'error' => 'bilagan ' . $rebuilt['file'] . ' kunde inte byggas om'];
    }
    $graphFiles = ($atts !== [] && function_exists('flow_outbound_graph_attachments'))
        ? flow_outbound_graph_attachments($rebuilt['atts'])
        : [];
    unset($opts['attachments']);
    // Jobbet får aldrig bära bytes: bilagorna sparas som referenser och byggs om vid uppspelning.
    $jobOpts = $atts !== [] ? $opts + ['attachments' => $atts] : $opts;
    if ($box === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Fel mottagare eller bolag.'];
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $gate = flow_send_guard_gate('email', $to, $text, [
            'template' => (string) ($opts['guard_template'] ?? 'svar'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'graph_send',
            'job' => flow_mail_att_strip_job('graph_send', ['company' => $company, 'to' => $to, 'subject' => $subject, 'text' => $text, 'cc' => $cc, 'opts' => $jobOpts]),
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
        }
    }
    try {
    if (!function_exists('flow_inbox_mail_take')) {
        $gateFile = __DIR__ . '/Inbox/Integration/Transports.php';
        if (is_file($gateFile)) {
            require_once $gateFile;
        }
    }
    if (function_exists('flow_inbox_mail_take')) {
        $taken = flow_inbox_mail_take([
            'channel' => 'graph',
            'op' => 'send',
            'company' => $company,
            'to' => $to,
            'subject' => $subject,
            'from' => $box,
        ]);
        if ($taken !== null) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $taken) : $taken;
        }
    }
    $sendMessage = [
        'subject' => $subject,
        'body' => ['contentType' => 'Text', 'content' => $text],
        'toRecipients' => flow_graph_recips([$to]),
        'ccRecipients' => flow_graph_recips($cc),
    ];
    if ($graphFiles !== []) {
        $sendMessage['attachments'] = $graphFiles;
    }
    $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/sendMail', [
        'message' => $sendMessage,
        'saveToSentItems' => true,
    ]);
    $sendOut = $r['code'] === 202 ? ['ok' => true, 'via' => 'graph', 'from' => $box] : flow_graph_fail('graph ', $r);
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $sendOut) : $sendOut;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}


/** Rubrik till hook-svar. Personnummer tas bort. Ingen brödtext. */
function flow_graph_subject_public(string $subject): string
{
    $subject = preg_replace('/(?<!\d)(?:(?:19|20)\d{6}|\d{6})[-+]\d{4}(?!\d)/', '[pnr]', $subject) ?? $subject;
    $subject = preg_replace('/(?<!\d)(?:19|20)\d{10}(?!\d)/', '[pnr]', $subject) ?? $subject;
    $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? $subject);
    if (function_exists('mb_substr')) {
        return mb_substr($subject, 0, 120, 'UTF-8');
    }

    return substr($subject, 0, 120);
}

/**
 * Läser en mejlbox från en tidpunkt och rapporterar Graph-id som saknas i Inkorgen.
 * dry=true ändrar inget. dry=false tar in via ingest_once utan auto-offert eller utskick.
 *
 * @return array<string, mixed>
 */
function flow_graph_catchup(string $company, string $since, bool $dry = true): array
{
    $company = trim($company);
    $box = flow_graph_mailboxes()[$company] ?? '';
    if ($box === '') {
        throw new InvalidArgumentException('Okänt bolag.');
    }
    $ts = strtotime($since);
    if ($ts === false) {
        throw new InvalidArgumentException('Ogiltig tid.');
    }
    $sinceIso = gmdate('Y-m-d\TH:i:s\Z', $ts);
    $known = [];
    foreach (flow_inkorg_messages() as $m) {
        $gid = trim((string) ($m['graph_id'] ?? ''));
        if ($gid !== '') {
            $known[$gid] = true;
        }
    }
    $missing = [];
    $seen = 0;
    $link = 'users/' . rawurlencode($box) . "/mailFolders('inbox')/messages?\$select=id,receivedDateTime,subject&\$filter=receivedDateTime+ge+{$sinceIso}&\$top=50";
    $started = microtime(true);
    $pages = 0;
    while ($link !== '' && $pages < FLOW_GRAPH_DELTA_RECOVERY_PAGES && (microtime(true) - $started) < FLOW_GRAPH_DELTA_RECOVERY_SECONDS) {
        $r = flow_graph_api('GET', $link, null, ['Prefer: odata.maxpagesize=50']);
        if ((int) $r['code'] !== 200) {
            return ['ok' => false, 'dry' => $dry, 'company' => $company, 'since' => $sinceIso, 'error' => flow_graph_public_error($r), 'missing' => $missing];
        }
        foreach ((array) ($r['body']['value'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $seen++;
            $id = trim((string) ($m['id'] ?? ''));
            if ($id === '' || isset($known[$id])) {
                continue;
            }
            $received = (string) ($m['receivedDateTime'] ?? '');
            $missing[] = [
                'id' => $id,
                'received' => $received,
                'subject' => flow_graph_subject_public((string) ($m['subject'] ?? '')),
                'offer' => false,
                'backfilled' => 1,
            ];
        }
        $link = (string) ($r['body']['@odata.nextLink'] ?? '');
        $pages++;
    }
    usort($missing, static function (array $a, array $b): int {
        return strcmp((string) ($a['received'] ?? ''), (string) ($b['received'] ?? ''));
    });
    $ingested = [];
    if (!$dry) {
        foreach ($missing as $row) {
            $res = flow_graph_ingest_once($company, (string) $row['id'], false, true);
            $ingested[] = [
                'id' => (string) $row['id'],
                'ok' => !empty($res['ok']),
                'duplicate' => !empty($res['duplicate']),
                'skipped' => (string) ($res['skipped'] ?? ''),
                'auto' => false,
                'backfilled' => 1,
                'offer' => false,
            ];
        }
    }
    $noOffer = [];
    foreach (flow_inkorg_messages() as $m) {
        if ((string) ($m['source'] ?? '') !== 'graph-' . $company || (int) ($m['backfilled'] ?? 0) !== 1) {
            continue;
        }
        $rec = (string) ($m['received_at'] ?? '');
        $recTs = strtotime($rec);
        if ($recTs === false || $recTs < $ts) {
            continue;
        }
        $noOffer[] = [
            'id' => (string) ($m['graph_id'] ?? ''),
            'received' => $rec,
            'subject' => flow_graph_subject_public((string) ($m['subject'] ?? '')),
            'backfilled' => 1,
            'offer' => false,
        ];
    }
    usort($noOffer, static function (array $a, array $b): int {
        return strcmp((string) ($a['received'] ?? ''), (string) ($b['received'] ?? ''));
    });

    return [
        'ok' => true,
        'dry' => $dry,
        'company' => $company,
        'since' => $sinceIso,
        'seen' => $seen,
        'missing' => $missing,
        'no_offer' => $noOffer,
        'ingested' => $ingested,
    ];
}

/**
 * Engångsstädning: Graph-ärenden som bakåtfylldes före övergången (redan hanterade i Help Scout)
 * flyttas till papperskorgen. Behåller ärenden med något mejl efter $cutover, annan källa än Graph,
 * skickade/godkända svar eller mejl från egna kontakt@-adresser. dry=true ändrar inget.
 */
function flow_graph_cutover_cleanup(string $cutover, bool $dry = true): array
{
    $cut = strtotime($cutover);
    if ($cut === false) {
        throw new InvalidArgumentException('Ogiltig tid.');
    }
    $own = array_map('strtolower', array_values(flow_graph_mailboxes()));
    $meta = flow_inkorg_threads_meta();
    $out = ['dry' => $dry, 'cutover' => date('c', $cut), 'remove' => [], 'kept' => [], 'before' => [], 'remove_count' => []];
    foreach (flow_inkorg_threads() as $t) {
        if (!empty($t['deleted'])) {
            continue;
        }
        $co = (string) $t['company'];
        $out['before'][$co] = ($out['before'][$co] ?? 0) + 1;
        $srcs = array_unique(array_map(fn($m) => (string) ($m['source'] ?? ''), $t['messages']));
        $allGraph = !array_filter($srcs, fn($s) => !str_starts_with($s, 'graph-'));
        if (!$allGraph) {
            continue;
        }
        $why = [];
        foreach ($t['messages'] as $m) {
            if (strtotime((string) ($m['received_at'] ?? '')) >= $cut) {
                $why['efter_cutover'] = true;
            }
            if (in_array(strtolower((string) ($m['from'] ?? '')), $own, true)) {
                $why['egen_avsandare'] = true;
            }
        }
        foreach ((array) ($meta[$t['id']]['drafts'] ?? []) as $d) {
            if (!empty($d['sent']) || in_array((string) ($d['state'] ?? ''), ['sent', 'approved'], true)) {
                $why['skickat_svar'] = true;
            }
        }
        $row = ['id' => $t['id'], 'company' => $co, 'msgs' => count($t['messages']), 'status' => $t['status'],
            'last' => (string) ($t['last']['received_at'] ?? ''), 'subject' => mb_substr((string) ($t['first']['subject'] ?? ''), 0, 60)];
        if ($why) {
            $out['kept'][] = $row + ['why' => array_keys($why)];
            continue;
        }
        if (function_exists('flow_lead_trash_protected') && flow_lead_trash_protected($t)) {
            $out['kept'][] = $row + ['why' => ['lead_med_produkt']];
            continue;
        }
        $out['remove'][] = $row;
        $out['remove_count'][$co] = ($out['remove_count'][$co] ?? 0) + 1;
    }
    if (!$dry && $out['remove']) {
        $out['backup'] = 'sql';
        $ids = array_column($out['remove'], 'id');
        flow_inkorg_locked('threads', function (?array $d) use ($ids) {
            $d = $d ?? ['threads' => []];
            foreach ($ids as $id) {
                $cur = (array) ($d['threads'][$id] ?? ['status' => 'open', 'tags' => []]);
                $cur['deleted_at'] = date('c');
                $cur['deleted_by'] = 'graph-cutover';
                $cur['updated_at'] = date('c');
                $d['threads'][$id] = $cur;
            }
            return [count($ids), $d];
        });
    }
    return $out;
}
