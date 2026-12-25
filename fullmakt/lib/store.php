<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__, 2) . '/src/fullmakt/FullmaktRepository.php';
require_once dirname(__DIR__, 2) . '/src/fullmakt/FullmaktDomain.php';
require_once dirname(__DIR__, 2) . '/src/fullmakt/Ports.php';
require_once __DIR__ . '/status.php';
require_once __DIR__ . '/s3.php';

function fullmakt_pending_path(string $token): string
{
    return fullmakt_slot('pending/' . $token . '.json');
}

function fullmakt_signed_json_path(string $token): string
{
    return fullmakt_slot('signed/' . $token . '.json');
}

/** Platsen på disk. Saknas filen men finns i S3 hämtas den dit först. */
function fullmakt_signed_pdf_path(string $token): string
{
    $path = fullmakt_signed_pdf_slot($token);
    if (!is_file($path)) {
        fullmakt_s3_restore($token, 's3_signed', $path);
    }

    return $path;
}

/** Bara platsen på disk, aldrig S3. För skrivning, lås och gallring. */
function fullmakt_signed_pdf_slot(string $token): string
{
    return fullmakt_slot('signed/' . $token . '.pdf');
}

/**
 * Serve the signed PDF for a known token. Read-only. Returns false if missing.
 * Filenames stay generic. No token, path, or signing URL is written to the body.
 */
function fullmakt_serve_signed_pdf(string $token): bool
{
    if ($token === '') {
        return false;
    }
    $path = fullmakt_signed_pdf_path($token);
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return false;
    }
    $servedDoc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($token) : null;
    fullmakt_security_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . fullmakt_pdf_filename(is_array($servedDoc) ? $servedDoc : null) . '"');
    header('X-Robots-Tag: noindex');
    header('Cache-Control: private, no-store');
    $size = filesize($path);
    if (is_int($size) && $size >= 0) {
        header('Content-Length: ' . (string) $size);
    }
    readfile($path);
    return true;
}

/** Platsen på disk. Saknas filen men finns i S3 hämtas den dit först. */
function fullmakt_original_pdf_path(string $token): string
{
    $path = fullmakt_original_pdf_slot($token);
    if (!is_file($path)) {
        fullmakt_s3_restore($token, 's3_original', $path);
    }

    return $path;
}

/** Bara platsen på disk, aldrig S3. För skrivning, lås och gallring. */
function fullmakt_original_pdf_slot(string $token): string
{
    return fullmakt_slot('originals/' . $token . '.pdf');
}

function fullmakt_preview_png_path(string $token): string
{
    return fullmakt_slot('originals/' . $token . '.png');
}

function fullmakt_sql_active(): bool
{
    return function_exists('flow_cutover_sql')
        && flow_cutover_sql('fullmakt')
        && function_exists('flow_data_pdo')
        && flow_data_pdo() instanceof PDO
        && function_exists('flow_data_write');
}

/**
 * Cacherna för SQL-läsningar nycklas på kund. En tenantbyte i samma process får aldrig ge en annan kunds rader.
 */
function fullmakt_sql_cache_slot(): string
{
    return (string) (function_exists('flow_tenant_param') ? flow_tenant_param() : 0);
}

function fullmakt_sql_cache_forget(?string $token = null): void
{
    if ($token === null || $token === '') {
        unset($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'], $GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS'], $GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS']);
        return;
    }
    if (isset($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()]) && is_array($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()])) {
        unset($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()][$token]);
    }
    // En token byter status, så statuslistorna för kundens slot kan vara fel. Andra kunders slots rörs inte.
    unset($GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS'][fullmakt_sql_cache_slot()], $GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS']);
}

function fullmakt_sql_cache_store(string $token, ?array $doc, bool $wrote = false): void
{
    if ($token === '') {
        return;
    }
    if (!isset($GLOBALS['_FLOW_FULLMAKT_SQL_DOC']) || !is_array($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'])) {
        $GLOBALS['_FLOW_FULLMAKT_SQL_DOC'] = [];
    }
    $GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()][$token] = $doc;
    if ($wrote) {
        unset($GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS']);
    }
}

function fullmakt_pending_exists(string $token): bool
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '') {
        return false;
    }
    if (fullmakt_sql_active()) {
        $doc = fullmakt_sql_get($token);

        return is_array($doc) && ($doc['status'] ?? '') !== 'signed';
    }

    return is_file(fullmakt_pending_path($token));
}

/** Raden som fullmakt_docs får för ett dokument. Delas av sparande med och utan att skriva över en signerad rad. */
function fullmakt_sql_row(array $doc): array
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '') {
        throw new RuntimeException('Dokumentet kan inte sparas');
    }
    $payload = json_encode(array_merge($doc, ['token' => $token]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
        throw new RuntimeException('JSON-fel');
    }

    return [
        'token' => $token,
        'status' => (string) ($doc['status'] ?? 'pending'),
        'created_at' => function_exists('flow_migrate_datetime') ? flow_migrate_datetime($doc['created_at'] ?? null) : null,
        'payload' => $payload,
    ];
}

function fullmakt_sql_put(array $doc): void
{
    $row = fullmakt_sql_row($doc);
    FullmaktRepository::writeRows([$row]);
    fullmakt_sql_cache_store($row['token'], array_merge($doc, ['token' => $row['token']]), true);
}

/** Stängt för signering: återkallad, utgången, avböjd eller utkast. Samma regel som kundsidan. */
function fullmakt_sign_closed(array $doc): bool
{
    return in_array((string) ($doc['status'] ?? ''), ['revoked', 'expired', 'declined', 'draft'], true)
        || fullmakt_customer_block($doc) !== '';
}

/**
 * En rad, prepared. Hookar får aldrig returnera payload: svaret stannar
 * i signeringslagret. flow_data_public tar bort nyckeln payload.
 */
function fullmakt_sql_get(string $token): ?array
{
    if (!fullmakt_sql_active() || $token === '') {
        return null;
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '') {
        return null;
    }
    fullmakt_sql_import_files();
    $cache = $GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()] ?? null;
    if (is_array($cache) && array_key_exists($token, $cache)) {
        $cached = $cache[$token];

        return is_array($cached) ? $cached : null;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return null;
    }
    $found = FullmaktRepository::on($pdo)->selectPayload($token);
    if (!$found['ok']) {
        return null;
    }
    if ($found['raw'] === null) {
        fullmakt_sql_cache_store($token, null);

        return null;
    }
    $payload = json_decode($found['raw'], true);
    $doc = is_array($payload) ? $payload : null;
    fullmakt_sql_cache_store($token, $doc);

    return $doc;
}

function fullmakt_read_json(string $path): ?array
{
    if (!is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function fullmakt_write_json(string $path, array $data): void
{
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('JSON-fel');
    }
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        throw new RuntimeException('Kunde inte skriva fil');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Kunde inte spara fil');
    }
}

/**
 * Alla dokument med given status, en fråga. Per-request-cache, nollställs vid skrivning.
 *
 * @return array<string, array<string, mixed>>|null
 */
/** Bara token, ingen payload. PDF-öppning ska inte avkoda varje dokument. */
function fullmakt_sql_tokens_by_status(string $status): ?array
{
    if (!fullmakt_sql_active()) {
        return null;
    }
    $status = preg_replace('/[^a-z]/', '', strtolower($status)) ?? '';
    if ($status === '') {
        return null;
    }
    fullmakt_sql_import_files();
    $cached = $GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS'][fullmakt_sql_cache_slot()][$status] ?? null;
    if (is_array($cached)) {
        return $cached;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return null;
    }
    $rows = FullmaktRepository::on($pdo)->selectTokensByStatus($status);
    if ($rows === null) {
        return null;
    }
    $out = [];
    foreach ($rows as $token) {
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $token) ?? '';
        if ($token !== '') {
            $out[] = $token;
        }
    }
    if (!isset($GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS']) || !is_array($GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS'])) {
        $GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS'] = [];
    }
    $GLOBALS['_FLOW_FULLMAKT_SQL_TOKENS'][fullmakt_sql_cache_slot()][$status] = $out;

    return $out;
}

function fullmakt_sql_docs_by_status(string $status): ?array
{
    if (!fullmakt_sql_active()) {
        return null;
    }
    $status = preg_replace('/[^a-z]/', '', strtolower($status)) ?? '';
    if ($status === '') {
        return null;
    }
    fullmakt_sql_import_files();
    $cached = $GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS'][fullmakt_sql_cache_slot()][$status] ?? null;
    if (is_array($cached)) {
        return $cached;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        return null;
    }
    $rows = FullmaktRepository::on($pdo)->selectTokenPayloadByStatus($status);
    if ($rows === null) {
        return null;
    }
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($row['token'] ?? '')) ?? '';
        if ($token === '') {
            continue;
        }
        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        if (!is_array($payload)) {
            continue;
        }
        $out[$token] = $payload;
        if (!isset($GLOBALS['_FLOW_FULLMAKT_SQL_DOC']) || !is_array($GLOBALS['_FLOW_FULLMAKT_SQL_DOC'])) {
            $GLOBALS['_FLOW_FULLMAKT_SQL_DOC'] = [];
        }
        $GLOBALS['_FLOW_FULLMAKT_SQL_DOC'][fullmakt_sql_cache_slot()][$token] = $payload;
    }
    if (!isset($GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS']) || !is_array($GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS'])) {
        $GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS'] = [];
    }
    $GLOBALS['_FLOW_FULLMAKT_SQL_BY_STATUS'][fullmakt_sql_cache_slot()][$status] = $out;

    return $out;
}

/**
 * Vem som laddade upp, när en inloggad person skapar dokumentet.
 * Saknas personen lämnas raden tom. Gamla dokument rörs inte.
 *
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function fullmakt_stamp_uploader(array $doc): array
{
    if (trim((string) ($doc['uploaded_by'] ?? '')) !== '') {
        return $doc;
    }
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
        return $doc;
    }
    $key = $id !== '' ? $id : ($email !== '' ? $email : $name);
    if ($key === '') {
        return $doc;
    }
    if (function_exists('mb_substr')) {
        $key = mb_substr($key, 0, 191, 'UTF-8');
    } else {
        $key = substr($key, 0, 191);
    }
    $doc['uploaded_by'] = $key;
    $doc['uploaded_by_id'] = $id;
    $doc['uploaded_by_email'] = $email;
    $doc['uploaded_by_name'] = $name;

    return $doc;
}

function fullmakt_create_doc(array $fields, ?string $pdfBytes = null, ?string $previewBytes = null): array
{
    $token = bin2hex(random_bytes(16));
    $doc = fullmakt_stamp_uploader($fields);
    $doc['token'] = $token;
    unset($doc['s3_original'], $doc['s3_signed']); // en kopia får aldrig peka på ett annat dokuments filer
    // Utkast från e-signeringen får stanna i draft. Övriga skapanden är pending.
    $wanted = strtolower(trim((string) ($fields['status'] ?? '')));
    $doc['status'] = $wanted === 'draft' ? 'draft' : 'pending';
    $doc['created_at'] = fullmakt_now()->format(DateTimeInterface::ATOM);
    // Ny fullmakt, även ny version och nytt fullmakt.start, fryser adressen.
    // Omskick av samma dokument anropar inte create och rör inte fältet.
    $createdKind = fullmakt_doc_type($doc);
    if ($createdKind !== 'overlay' && $createdKind !== 'foranmalan' && !fullmakt_installer_is_frozen($doc)) {
        $doc['installer'] = fullmakt_installer_snapshot();
    }

    if ($pdfBytes !== null && $pdfBytes !== '') {
        $pdfPath = fullmakt_original_pdf_slot($token);
        if (file_put_contents($pdfPath, $pdfBytes, LOCK_EX) === false) {
            throw new RuntimeException('Kunde inte spara käll-PDF');
        }
        @chmod($pdfPath, 0640);
        $doc['source_pdf'] = $token . '.pdf';
        $s3 = fullmakt_s3_save($token, 's3_original', $doc, $pdfBytes);
        if ($s3 !== null) {
            $doc['s3_original'] = $s3;
        }
    }
    if ($previewBytes !== null && $previewBytes !== '') {
        $pngPath = fullmakt_preview_png_path($token);
        if (file_put_contents($pngPath, $previewBytes, LOCK_EX) === false) {
            throw new RuntimeException('Kunde inte spara förhandsvisning');
        }
        @chmod($pngPath, 0640);
        $doc['preview_png'] = $token . '.png';
    }

    if (fullmakt_sql_active()) {
        try {
            fullmakt_sql_put($doc);
        } catch (Throwable $e) {
            fullmakt_s3_drop_unused($token, 's3_original', $doc['s3_original'] ?? null);
            throw $e;
        }
        if (function_exists('flow_esign_sync_uploader_column')) {
            flow_esign_sync_uploader_column($token, (string) ($doc['uploaded_by'] ?? ''));
        }
        fullmakt_evidence_event($token, 'created', true, ['detail' => (string) ($doc['title'] ?? '')]);

        return $doc;
    }
    fullmakt_write_json(fullmakt_pending_path($token), $doc);

    return $doc;
}

function fullmakt_save_pending(array $doc): void
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '' || ($doc['status'] ?? '') === 'signed') {
        throw new RuntimeException('Dokumentet kan inte uppdateras');
    }
    $path = fullmakt_pending_path($token);
    if (fullmakt_sql_active()) {
        if (fullmakt_sql_get($token) === null) {
            throw new RuntimeException('Dokumentet hittades inte');
        }
        $row = fullmakt_sql_row($doc);
        $repo = FullmaktRepository::on(flow_data_pdo());
        $written = $repo->updateUnsigned($token, $row['status'], $row['created_at'], $row['payload']) > 0;
        fullmakt_sql_cache_forget($token);
        // Oförändrat innehåll ger rowCount 0 i MySQL. Då avgörs det av raden, inte av antalet.
        if (!$written) {
            $now = $repo->selectPayloadStatus($token, false);
            if ($now === null || $now['status'] === 'signed') {
                throw new RuntimeException('Dokumentet kan inte uppdateras');
            }
        }
        return;
    }
    if (!is_file($path)) {
        throw new RuntimeException('Dokumentet hittades inte');
    }
    $doc['token'] = $token;
    fullmakt_write_json($path, $doc);
}

/**
 * Signeringssidan laddas utan FLOW-appen. Vid själva signeringen behövs
 * appens orderlager (MySQL) för att hitta ordern bakom token.
 * Utan det läses en gammal purchases.json och order_id blir tomt i
 * fullmakt.signed. Appen laddas därför här, en gång, efter att PDF och
 * json är sparade. Går det inte faller vi tillbaka på bara webhook-filen.
 */
function fullmakt_load_flow_for_signed(): void
{
    if (function_exists('flow_config') || defined('FLOW_ROOT')) {
        return;
    }
    $boot = dirname(FULLMAKT_ROOT) . '/src/bootstrap.php';
    if (!is_file($boot)) {
        return;
    }
    try {
        require_once $boot;
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'flow ' . $e->getMessage());
        }
    }
}

function fullmakt_load_agent_api_ellevio_webhook(): void
{
    fullmakt_load_flow_for_signed();
    if (function_exists('flow_agent_api_ellevio_fullmakt_notify')) {
        return;
    }
    $root = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(FULLMAKT_ROOT);
    if (!defined('FLOW_ROOT')) {
        define('FLOW_ROOT', $root);
    }
    $file = $root . '/src/agent_api_ellevio_fullmakt_webhook.php';
    if (is_file($file)) {
        require_once $file;
    }
}

function fullmakt_doc_is_test(array $doc): bool
{
    $flag = $doc['test'] ?? false;

    return $flag === true || $flag === 1 || $flag === '1';
}

function fullmakt_agent_api_ellevio_after_signed(array $signed): void
{
    if (fullmakt_doc_type($signed) === 'foranmalan') {
        fullmakt_foranmalan_after_signed($signed);
        return;
    }
    if (fullmakt_doc_type($signed) === 'branch_alp') {
        fullmakt_branch_alp_after_signed($signed); // ALP: ingen AgentApi, kopia-mejl (idempotent)
        return;
    }
    if (fullmakt_doc_type($signed) === 'seom') {
        fullmakt_seom_after_signed($signed);
        return;
    }
    if (fullmakt_doc_is_test($signed)) {
        return;
    }
    if (array_key_exists('_FLOW_FULLMAKT_AFTER_SIGNED_HITS', $GLOBALS)) {
        $GLOBALS['_FLOW_FULLMAKT_AFTER_SIGNED_HITS']++;
    }
    if (!flow_fullmakt_notifier()->allowsExternal()) {
        return;
    }
    try {
        fullmakt_load_agent_api_ellevio_webhook();
    } catch (Throwable $ignore) {
        return;
    }
    if (function_exists('flow_agent_api_ellevio_fullmakt_apply_signed_order')) {
        try {
            flow_agent_api_ellevio_fullmakt_apply_signed_order($signed);
        } catch (Throwable $ignore) {
        }
    }
    if (function_exists('flow_agent_api_ellevio_fullmakt_notify')) {
        try {
            flow_agent_api_ellevio_fullmakt_notify($signed);
        } catch (Throwable $ignore) {
        }
    }
}

function fullmakt_branch_alp_after_signed(array $signed): void
{
    if (fullmakt_doc_is_test($signed)) {
        return;
    }
    try {
        fullmakt_load_flow_for_signed();
        if (!function_exists('flow_branch_alp_after_signed') && function_exists('flow_ext_require')) {
            flow_ext_require('branch_alp.php');
        }
        if (function_exists('flow_branch_alp_after_signed')) {
            flow_branch_alp_after_signed($signed);
        }
    } catch (Throwable $e) {
        // Signeringen står kvar. Felet loggas utan uppgifter.
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'branch_alp after_signed ' . get_class($e));
        }
    }
}

function fullmakt_seom_after_signed(array $signed): void
{
    if (fullmakt_doc_is_test($signed)) {
        return;
    }
    try {
        fullmakt_load_flow_for_signed();
        if (!function_exists('flow_seom_esign_after_signed') && function_exists('flow_ext_require')) {
            flow_ext_require('seom_esign.php');
        }
        if (function_exists('flow_seom_esign_after_signed')) {
            flow_seom_esign_after_signed($signed);
        }
    } catch (Throwable $e) {
        // Signeringen står kvar. Felet loggas utan uppgifter.
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'seom after_signed ' . get_class($e));
        }
    }
}

/**
 * Får kunden få den signerade kopian? SEOM bara när SEOM_ESIGN_SEND är på. Övriga typer rörs inte här.
 */
function fullmakt_signed_copy_allowed(array $signed): bool
{
    return fullmakt_seom_customer_send_allowed($signed);
}

/**
 * Inloggad personal på ett riktigt SEOM-dokument: sidan är en förhandsgranskning. Kunden öppnar och signerar, inte personalen.
 * Testdokument får personalen signera (så testas flödet).
 *
 * @param array<string, mixed> $doc
 */
function fullmakt_seom_staff_preview(array $doc): bool
{
    if (strtolower(trim((string) ($doc['type'] ?? ''))) !== 'seom' || fullmakt_doc_is_test($doc)) {
        return false;
    }
    if (array_key_exists('_FLOW_FULLMAKT_STAFF_VIEWER', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_FULLMAKT_STAFF_VIEWER'];
    }
    try {
        if (function_exists('flow_auth_ok') && flow_auth_ok()) {
            return true;
        }

        return function_exists('fullmakt_is_staff_viewer') && fullmakt_is_staff_viewer($doc);
    } catch (Throwable) {
        return false;
    }
}

/**
 * Utskick till kunden är spärrat när dokumentet är SEOM och SEOM_ESIGN_SEND är av. Typen normaliseras (gemener, trim) och
 * läses både ur $doc och, när token finns, ur det lagrade dokumentet. Faller aldrig tillbaka på en standardtyp.
 *
 * @param array<string, mixed> $doc
 */
function fullmakt_customer_send_blocked(array $doc): bool
{
    $types = [strtolower(trim((string) ($doc['type'] ?? '')))];
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token !== '') {
        try {
            $stored = fullmakt_load_doc($token);
        } catch (Throwable) {
            $stored = null;
        }
        if (is_array($stored)) {
            $types[] = strtolower(trim((string) ($stored['type'] ?? '')));
        }
    }
    if (!in_array('seom', $types, true)) {
        return false;
    }

    return !fullmakt_seom_customer_send_allowed(['type' => 'seom']);
}

function fullmakt_seom_customer_send_allowed(array $signed): bool
{
    if (fullmakt_doc_type($signed) !== 'seom') {
        return true;
    }
    try {
        if (!function_exists('flow_seom_esign_customer_send_enabled') && function_exists('flow_ext_require')) {
            flow_ext_require('seom_esign.php');
        }
    } catch (Throwable) {
        return false;
    }

    return function_exists('flow_seom_esign_customer_send_enabled') && flow_seom_esign_customer_send_enabled() === true;
}

function fullmakt_foranmalan_after_signed(array $signed): void
{
    if (array_key_exists('_FLOW_FULLMAKT_AFTER_SIGNED_HITS', $GLOBALS) && !fullmakt_doc_is_test($signed)) {
        $GLOBALS['_FLOW_FULLMAKT_AFTER_SIGNED_HITS']++;
    }
    $foranmalan = dirname(FULLMAKT_ROOT) . '/src/foranmalan_pdf.php';
    if (is_file($foranmalan)) {
        require_once $foranmalan;
    }
    if (function_exists('flow_foranmalan_pdf_after_signed')) {
        try {
            flow_foranmalan_pdf_after_signed($signed);
        } catch (Throwable $ignore) {
        }
    }
}

function fullmakt_load_doc(string $token): ?array
{
    if ($token === '') {
        return null;
    }
    // /fullmakt/s/ når hit innan FLOW. Utan flow_cutover_sql läses bara JSON.
    if (!function_exists('flow_cutover_sql')) {
        if (!function_exists('fullmakt_load_flow')) {
            require_once __DIR__ . '/parties.php';
        }
        fullmakt_load_flow();
    }
    $sql = fullmakt_sql_get($token);
    if (is_array($sql)) {
        return $sql;
    }
    // SQL på: bara fullmakt_docs. Gamla filer har importerats av fullmakt_sql_get.
    if (fullmakt_sql_active()) {
        return null;
    }
    $pending = fullmakt_read_json(fullmakt_pending_path($token));
    if ($pending !== null) {
        return $pending;
    }
    $signed = fullmakt_read_json(fullmakt_signed_json_path($token));
    if ($signed !== null) {
        return $signed;
    }
    return null;
}

/**
 * Dokument som bara finns som JSON-fil och saknas i fullmakt_docs.
 * Bara en räknare. Inga token och ingen dokumenttext.
 * Flaggan av (SQL-vägen inte aktiv) ger 0, samma läge som innan räknaren fanns.
 *
 * @return array{ok:bool,dry:bool,json_only:int}
 */
function fullmakt_sql_verify(): array
{
    return [
        'ok' => true,
        'dry' => true,
        'json_only' => fullmakt_json_only_count(),
    ];
}

function fullmakt_json_only_count(): int
{
    if (!fullmakt_sql_active()) {
        return 0;
    }
    $sql = fullmakt_sql_token_set();
    if ($sql === null) {
        return 0;
    }
    $count = 0;
    foreach (fullmakt_json_doc_tokens() as $token) {
        if (!isset($sql[$token])) {
            $count++;
        }
    }

    return $count;
}

/** @return list<string> */
function fullmakt_json_doc_tokens(): array
{
    return array_keys(fullmakt_json_doc_files());
}

/**
 * Per-token-filer under pending/signed. Signed-filen vinner när samma token finns i båda.
 *
 * @return array<string, array{path:string,status:string}>
 */
function fullmakt_json_doc_files(bool $signedOnly = false): array
{
    $dirs = [];
    $legacy = function_exists('fullmakt_legacy_dirs') ? fullmakt_legacy_dirs() : [];
    if (defined('FULLMAKT_PENDING')) {
        $dirs[] = [FULLMAKT_PENDING, 'pending'];
    }
    foreach ($legacy as $root) {
        $dirs[] = [$root . '/pending', 'pending'];
    }
    if ($signedOnly) {
        $dirs = [];
    }
    if (defined('FULLMAKT_SIGNED')) {
        $dirs[] = [FULLMAKT_SIGNED, 'signed'];
    }
    foreach ($legacy as $root) {
        $dirs[] = [$root . '/signed', 'signed'];
    }
    $files = [];
    foreach ($dirs as [$dir, $slot]) {
        if (!is_dir($dir)) {
            continue;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if (!is_string($name) || !preg_match('/^([A-Za-z0-9_-]+)\.json$/', $name, $match)) {
                continue;
            }
            if ($slot === 'signed' || !isset($files[$match[1]])) {
                $files[$match[1]] = ['path' => $dir . '/' . $name, 'status' => $slot];
            }
        }
    }

    return $files;
}

/**
 * Importerar gamla signerade per-token-filer som saknas i fullmakt_docs, en gång per PDO och request.
 * En rad som redan finns skrivs aldrig över och status tas från filen. Tomma eller
 * trasiga filer hoppas över. Skickar ingenting och rör inga filer.
 */
function fullmakt_sql_import_files(): int
{
    if (!fullmakt_sql_active()) {
        return 0;
    }
    // Fas 4: filerna är flows (tenant 1). En annan kund får aldrig flows gamla dokument importerade till sig.
    if (function_exists('flow_tenant_param') && flow_tenant_param() !== 1) {
        return 0;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    $done = flow_pdo_cache('fullmakt_file_import');
    if (isset($done[$pdo])) {
        return 0;
    }
    // Drivrutinen från PDO:n, inte från config: samma som flow_data_maintenance_set.
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (fullmakt_sql_import_marked($pdo, $driver)) {
        return 0;
    }
    $have = fullmakt_sql_token_set();
    if ($have === null) {
        return 0;
    }
    $docs = [];
    // Bara signerade filer: en gammal pending-länk får inte bli signerbar igen när SQL är på.
    // Katalogerna scannas bara tills markören är satt. Filer som läggs till efter markören importeras inte
    // automatiskt: SQL är enda skrivvägen.
    foreach (fullmakt_json_doc_files(true) as $token => $file) {
        if (isset($have[$token])) {
            continue;
        }
        $doc = fullmakt_read_json($file['path']);
        if ($doc === null || $doc === []) {
            continue;
        }
        $doc['token'] = $token;
        $status = trim((string) ($doc['status'] ?? ''));
        $doc['status'] = $status !== '' ? $status : $file['status'];
        $docs[$token] = $doc;
    }
    $done[$pdo] = true;
    if ($docs === []) {
        fullmakt_sql_import_mark($pdo, $driver);

        return 0;
    }
    $added = 0;
    try {
        flow_data_write_guard();
        $repo = FullmaktRepository::on($pdo);
        $own = fullmakt_sql_tx_begin($pdo);
        try {
            foreach ($docs as $token => $doc) {
                $payload = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($payload)) {
                    continue;
                }
                $created = function_exists('flow_migrate_datetime') ? flow_migrate_datetime($doc['created_at'] ?? null) : null;
                $added += $repo->insertIfMissing((string) $token, (string) $doc['status'], $created, $payload) ? 1 : 0;
            }
        } catch (Throwable $e) {
            if ($own) {
                fullmakt_sql_tx_end($pdo, false);
            }
            throw $e;
        }
        fullmakt_sql_tx_commit($pdo, $own);
    } catch (Throwable $e) {
        unset($done[$pdo]);
        error_log('fullmakt: filimport misslyckades (' . get_class($e) . ')');

        return 0;
    }
    fullmakt_sql_cache_forget();
    fullmakt_sql_import_mark($pdo, $driver);

    return $added;
}

/** Markören: importen har lyckats en gång för kunden. Nyckeln är per kund (tenant 1 = 'fullmakt_file_import'). */
function fullmakt_sql_import_key(): string
{
    return flow_tenant_settings_key('fullmakt_file_import');
}

function fullmakt_sql_import_marked(PDO $pdo, string $driver): bool
{
    if (!function_exists('flow_settings_read')) {
        return false;
    }
    $read = flow_settings_read($pdo, $driver, fullmakt_sql_import_key());

    return !empty($read['ok']) && ($read['value'] ?? null) === 'ok';
}

/**
 * Sätter markören efter en lyckad import, också när det inte fanns något att importera. Inte om skrivning
 * spärras (flow_data_write_guard kastar), då körs importen igen nästa request.
 */
function fullmakt_sql_import_mark(PDO $pdo, string $driver): void
{
    try {
        flow_data_write_guard();
    } catch (Throwable) {
        return;
    }
    if (function_exists('flow_settings_put')) {
        flow_settings_put($pdo, $driver, fullmakt_sql_import_key(), 'ok');
    }
}

/** @return array<string, true>|null null när tabellen inte gick att läsa */
function fullmakt_sql_token_set(): ?array
{
    if (!function_exists('flow_data_pdo') || !function_exists('flow_migrate_ident')) {
        return null;
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $rows = FullmaktRepository::on($pdo)->selectAllTokenColumn();
    if ($rows === null) {
        return null;
    }
    $out = [];
    foreach ($rows as $token) {
        $token = trim((string) $token);
        if ($token !== '') {
            $out[$token] = true;
        }
    }

    return $out;
}

/**
 * Bevishändelse (created, opened, viewed, signed, device) i esign_events för v1-dokument. Kastar aldrig och gör inget
 * när FLOW-appen inte är laddad. $once: bara första förekomsten per dokument.
 *
 * @param array<string, mixed> $extra
 */
function fullmakt_evidence_event(string $token, string $event, bool $once, array $extra = []): void
{
    try {
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
        if ($token === '' || !function_exists('flow_data_pdo')) {
            return;
        }
        if (!function_exists('flow_esign_event')) {
            $file = dirname(FULLMAKT_ROOT) . '/src/esign_events.php';
            if (!is_file($file)) {
                return;
            }
            require_once $file;
        }
        if ($once) {
            flow_esign_event_once($token, null, $event, $extra);
        } else {
            flow_esign_event($token, null, $event, $extra);
        }
    } catch (Throwable) {
    }
}

/**
 * Signerat v1-dokument: loggar enhetens tidszon, språk och skärm samt händelsen «signed» (tid, IP, webbläsare ur
 * requesten) en gång, bara för den som vann signeringen. v2 loggar själv per signatär.
 *
 * @param array<string, mixed> $signed
 */
function fullmakt_evidence_signed(array $signed): void
{
    try {
        if (empty($signed['signed_winner']) || !empty($signed['esign_v2'])) {
            return;
        }
        $token = (string) ($signed['token'] ?? '');
        $evidence = dirname(FULLMAKT_ROOT) . '/src/esign_evidence.php';
        if (is_file($evidence)) {
            require_once $evidence;
            if (function_exists('fullmakt_evidence_event') && function_exists('flow_ev_client_from_post')) {
                $client = flow_ev_client_from_post($_POST);
                if ($client['tz'] . $client['lang'] . $client['screen'] !== '') {
                    fullmakt_evidence_event($token, 'device', true, ['actor' => 'signer', 'detail' => flow_ev_client_detail($client)]);
                }
            }
        }
        fullmakt_evidence_event($token, 'signed', true, ['actor' => 'signer']);
    } catch (Throwable) {
    }
}

function fullmakt_mark_signed(string $token, array $pending, string $pdfBytes, array $extra = []): array
{
    // Före radlåset, så att en långsam uppladdning aldrig håller det. Referensen sparas i samma skrivning som signeringen.
    unset($extra['s3_signed']);
    $s3 = fullmakt_s3_save($token, 's3_signed', $pending, $pdfBytes);
    if ($s3 !== null) {
        $extra['s3_signed'] = $s3;
    }
    try {
        $signed = fullmakt_mark_signed_store($token, $pending, $pdfBytes, $extra);
    } finally {
        fullmakt_s3_drop_unused($token, 's3_signed', $s3);
    }
    fullmakt_evidence_signed($signed);

    return $signed;
}

function fullmakt_mark_signed_store(string $token, array $pending, string $pdfBytes, array $extra = []): array
{
    if (fullmakt_sql_active()) {
        return fullmakt_mark_signed_sql($token, $pending, $pdfBytes, $extra);
    }
    $pendingPath = fullmakt_pending_path($token);
    $fh = fopen($pendingPath, 'c+');
    if ($fh === false) {
        throw new RuntimeException('Dokumentet hittades inte');
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            throw new RuntimeException('Kunde inte låsa dokumentet');
        }
        $fresh = fullmakt_read_json($pendingPath);
        if ($fresh === null || (($fresh['status'] ?? '') === 'signed')) {
            throw new RuntimeException('Dokumentet är redan signerat');
        }
        if (fullmakt_sign_closed($fresh)) {
            throw new RuntimeException('Dokumentet kan inte signeras');
        }
        $signed = flow_fullmakt_domain_stamp_signed(
            fullmakt_assert_ellevio_anlaggnings_id(array_merge($fresh, $extra)),
            $token,
            false
        );

        $pdfPath = fullmakt_signed_pdf_slot($token);
        $pdfTmp = $pdfPath . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($pdfTmp, $pdfBytes, LOCK_EX) === false) {
            throw new RuntimeException('Kunde inte spara PDF');
        }
        if (!rename($pdfTmp, $pdfPath)) {
            @unlink($pdfTmp);
            throw new RuntimeException('Kunde inte spara PDF');
        }
        @chmod($pdfPath, 0640);
        fullmakt_write_json(fullmakt_signed_json_path($token), $signed);
        flock($fh, LOCK_UN);
        fclose($fh);
        $fh = null;
        @unlink($pendingPath);
        // PDF och json är redan sparade. Webhook-fel får inte rulla tillbaka signeringen.
        fullmakt_agent_api_ellevio_after_signed($signed);
        $signed['signed_winner'] = true;
        return $signed;
    } catch (Throwable $e) {
        if ($fh) {
            try {
                flock($fh, LOCK_UN);
                fclose($fh);
            } catch (Throwable $ignore) {
            }
        }
        throw $e;
    }
}

/**
 * SQL är enda sanningen när SQL-vägen är aktiv. Pending-JSON läses inte
 * före signering. Saknas token i fullmakt_docs blir det fel (hittades inte).
 * Lås: BEGIN och SELECT payload, status ... FOR UPDATE. sqlite: BEGIN IMMEDIATE
 * utan FOR UPDATE. UPDATE kräver rowCount()==1, annars no-op (redan signerad).
 *
 * PDF skrivs till en tmp-fil i samma katalog före UPDATE och byter namn till
 * slutfilen efter commit. Vid rollback tas tmp-filen bort. Saknas PDF:en för
 * ett redan signerat dokument skrivs den på nytt, utan att röra en fil som
 * redan finns och utan en ny after_signed. Tmp och rename gäller bara PDF:en.
 *
 * R2: inTransaction() redan sann före start ger LogicException.
 * after_signed körs bara efter vår egen commit. PDO har ingen krok som väntar
 * in en yttre commit, så att kasta är det enkla säkra valet: ingen webhook
 * om den yttre transaktionen sedan rullas tillbaka.
 *
 * after_signed körs en gång, efter commit, av vinnaren, även om PDF-publiceringen faller
 * (PDF:en skrivs då om vid retry). signed_notified=false i payload markerar väntande
 * notis; retry tar den med compare-and-set. Rader utan nyckeln notifieras aldrig om.
 * Vid fel körs rollBack i finally.
 */
function fullmakt_mark_signed_sql(string $token, array $pending, string $pdfBytes, array $extra = []): array
{
    unset($pending);
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($token === '') {
        throw new RuntimeException('Dokumentet hittades inte');
    }
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident')) {
        throw new RuntimeException('Dokumentet hittades inte');
    }
    fullmakt_sql_cache_forget($token);
    if (function_exists('flow_pdo_in_tx') ? flow_pdo_in_tx($pdo) : $pdo->inTransaction()) {
        throw new LogicException('Signering kan inte dela en öppen transaktion');
    }
    if (function_exists('flow_migrate_find') && function_exists('flow_migrate_ensure')) {
        $module = flow_migrate_find('fullmakt');
        if (is_array($module)) {
            flow_migrate_ensure($pdo, $module);
        }
    }
    $own = false;
    $winner = null;
    $done = null;
    $error = null;
    $pdfTmp = null;
    try {
        $own = fullmakt_sql_tx_begin($pdo);
        $repo = FullmaktRepository::on($pdo);
        $row = $repo->selectPayloadStatus($token, true);
        if ($row === null) {
            throw new RuntimeException('Dokumentet hittades inte');
        }
        $status = $row['status'];
        if ($status === 'signed') {
            fullmakt_sql_tx_commit($pdo, $own);
            $own = false;
            $decoded = json_decode($row['payload'], true);
            $done = is_array($decoded) ? $decoded : ['token' => $token, 'status' => 'signed'];
        } else {
            $fresh = json_decode($row['payload'], true);
            if (!is_array($fresh)) {
                throw new RuntimeException('Dokumentet hittades inte');
            }
            // Kolumnens status gäller, inte en eventuell gammal status i payloaden.
            if (fullmakt_sign_closed(array_merge($fresh, ['status' => $status]))) {
                throw new RuntimeException('Dokumentet kan inte signeras');
            }
            $signed = flow_fullmakt_domain_stamp_signed(
                fullmakt_assert_ellevio_anlaggnings_id(array_merge($fresh, $extra)),
                $token,
                true
            );
            $payload = json_encode($signed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                throw new RuntimeException('JSON-fel');
            }
            $created = function_exists('flow_migrate_datetime') ? flow_migrate_datetime($signed['created_at'] ?? null) : null;
            $pdfTmp = fullmakt_stage_signed_pdf($token, $pdfBytes);
            if ($repo->markSignedIfPending($token, $created, $payload) !== 1) {
                fullmakt_discard_signed_pdf_tmp($pdfTmp);
                $pdfTmp = null;
                $lost = $repo->selectPayloadStatus($token, false);
                if ($lost === null || $lost['status'] !== 'signed') {
                    throw new RuntimeException('Dokumentet kan inte signeras');
                }
                fullmakt_sql_tx_commit($pdo, $own);
                $own = false;
                $decoded = json_decode($lost['payload'], true);
                $done = is_array($decoded) ? $decoded : ['token' => $token, 'status' => 'signed'];
            } else {
                fullmakt_sql_tx_commit($pdo, $own);
                $own = false;
                $staged = $pdfTmp;
                $pdfTmp = null;
                $winner = $signed;
                try {
                    fullmakt_signed_pdf_with_lock($token, static function () use ($staged, $token): void {
                        fullmakt_publish_signed_pdf($staged, $token, false);
                    });
                } catch (Throwable $publishError) {
                    // Signeringen är committad. after_signed ska ändå köras; PDF:en skrivs om vid retry.
                    fullmakt_discard_signed_pdf_tmp($staged);
                    error_log('fullmakt: PDF-publicering efter commit misslyckades (' . get_class($publishError) . ')');
                }
                $done = $signed;
            }
        }
    } catch (Throwable $e) {
        $error = $e;
    } finally {
        if ($own) {
            try {
                fullmakt_sql_tx_end($pdo, false);
            } catch (Throwable) {
            }
        }
        if (is_string($pdfTmp) && $pdfTmp !== '') {
            fullmakt_discard_signed_pdf_tmp($pdfTmp);
            $pdfTmp = null;
        }
    }
    if ($error instanceof Throwable) {
        throw $error;
    }
    if (is_array($winner)) {
        if (fullmakt_sql_claim_notify($pdo, $token)) {
            fullmakt_agent_api_ellevio_after_signed($winner);
        }
        $winner['signed_notified'] = true;
        $winner['signed_winner'] = true;

        return $winner;
    }
    if (is_array($done)) {
        // Finns en S3-kopia är den facit även när S3 är nere: en ny PDF på disk skulle skymma den och inte stämma med signed_sha256.
        if (($done['status'] ?? '') === 'signed' && empty($done['s3_signed']) && !is_file(fullmakt_signed_pdf_slot($token))) {
            try {
                fullmakt_write_signed_pdf($token, $pdfBytes);
            } catch (Throwable $pdfError) {
                error_log('fullmakt: PDF kunde inte skrivas om vid retry (' . get_class($pdfError) . ')');
            }
        }
        // Retry: after_signed som inte hann köras (signed_notified === false) körs nu, en gång.
        if (($done['status'] ?? '') === 'signed' && array_key_exists('signed_notified', $done) && $done['signed_notified'] === false
            && fullmakt_sql_claim_notify($pdo, $token)) {
            fullmakt_agent_api_ellevio_after_signed($done);
            $done['signed_notified'] = true;
        }

        return $done;
    }
    throw new RuntimeException('Dokumentet kan inte signeras');
}

/**
 * Tar notisen för en signerad rad med compare-and-set på payload.
 * Sant bara om signed_notified var exakt false och vår UPDATE ändrade raden.
 */
function fullmakt_sql_claim_notify(PDO $pdo, string $token): bool
{
    return FullmaktRepository::on($pdo)->claimNotify($token);
}

function fullmakt_sql_tx_begin(PDO $pdo): bool
{
    if (function_exists('flow_pdo_in_tx') ? flow_pdo_in_tx($pdo) : $pdo->inTransaction()) {
        return false;
    }
    if (function_exists('flow_pdo_begin_immediate')) {
        flow_pdo_begin_immediate($pdo);
    } else {
        $pdo->beginTransaction();
    }

    return true;
}

function fullmakt_sql_tx_commit(PDO $pdo, bool $own): void
{
    if (!$own) {
        return;
    }
    fullmakt_sql_tx_end($pdo, true);
}

/** PHP 8.3: en egen BEGIN IMMEDIATE syns inte i inTransaction(), så commit/rollback går via flow_pdo_end. */
function fullmakt_sql_tx_end(PDO $pdo, bool $commit): void
{
    if (function_exists('flow_pdo_end')) {
        flow_pdo_end($pdo, $commit);

        return;
    }
    if ($pdo->inTransaction()) {
        $commit ? $pdo->commit() : $pdo->rollBack();
    }
}

/**
 * Exklusivt lås på PDF-sökvägen. Samma process får nästla.
 * En förlorare som väntar ser vinnarens fil och skriver inte över den.
 *
 * @param callable(): mixed $fn
 */
function fullmakt_signed_pdf_with_lock(string $token, callable $fn): mixed
{
    $key = preg_replace('/[^A-Za-z0-9_-]/', '', $token) ?? '';
    if ($key === '') {
        throw new RuntimeException('Kunde inte spara PDF');
    }
    if (!isset($GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH']) || !is_array($GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'])) {
        $GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'] = [];
    }
    $depth = (int) ($GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'][$key] ?? 0);
    if ($depth > 0) {
        $GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'][$key] = $depth + 1;
        try {
            return $fn();
        } finally {
            $GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'][$key] = $depth;
        }
    }
    $pdfPath = fullmakt_signed_pdf_slot($key);
    $dir = dirname($pdfPath);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte spara PDF');
    }
    $fh = fopen($pdfPath . '.lock', 'c');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        throw new RuntimeException('Kunde inte spara PDF');
    }
    $GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'][$key] = 1;
    try {
        return $fn();
    } finally {
        $GLOBALS['_FLOW_FULLMAKT_PDF_LOCK_DEPTH'][$key] = 0;
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Idempotent. Skriver bara om slutfilen saknas. Används när SQL redan är
 * signed och ett nytt försök ska återskapa PDF:en.
 * Kontrollen av att filen saknas sker under samma lås som vinnarens publicering.
 */
function fullmakt_write_signed_pdf(string $token, string $pdfBytes): void
{
    fullmakt_signed_pdf_with_lock($token, static function () use ($token, $pdfBytes): void {
        if (is_file(fullmakt_signed_pdf_path($token))) {
            return;
        }
        $tmp = fullmakt_stage_signed_pdf($token, $pdfBytes);
        try {
            fullmakt_publish_signed_pdf($tmp, $token, true);
        } catch (Throwable $e) {
            fullmakt_discard_signed_pdf_tmp($tmp);
            throw $e;
        }
    });
}

/** Tmp-fil i samma katalog som slut-PDF:en. Returnerar sökvägen. */
function fullmakt_stage_signed_pdf(string $token, string $pdfBytes): string
{
    $pdfPath = fullmakt_signed_pdf_slot($token);
    $dir = dirname($pdfPath);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Kunde inte spara PDF');
    }
    $tmp = $pdfPath . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $pdfBytes, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('Kunde inte spara PDF');
    }

    return $tmp;
}

function fullmakt_publish_signed_pdf(string $tmp, string $token, bool $onlyIfMissing): void
{
    $pdfPath = fullmakt_signed_pdf_slot($token);
    if ($onlyIfMissing && is_file($pdfPath)) {
        fullmakt_discard_signed_pdf_tmp($tmp);

        return;
    }
    if (dirname($tmp) !== dirname($pdfPath) || !rename($tmp, $pdfPath)) {
        fullmakt_discard_signed_pdf_tmp($tmp);
        throw new RuntimeException('Kunde inte spara PDF');
    }
    @chmod($pdfPath, 0640);
}

function fullmakt_discard_signed_pdf_tmp(?string $tmp): void
{
    if (!is_string($tmp) || $tmp === '' || !is_file($tmp)) {
        return;
    }
    if (!preg_match('/\.pdf\.tmp\.[a-f0-9]+$/', str_replace('\\', '/', $tmp))) {
        return;
    }
    @unlink($tmp);
}
