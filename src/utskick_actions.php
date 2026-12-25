<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_audience.php';
require_once __DIR__ . '/utskick_queue.php';
require_once __DIR__ . '/utskick_report.php';
require_once __DIR__ . '/utskick_dns.php';
require_once __DIR__ . '/utskick_render.php';
require_once __DIR__ . '/mail_pref.php';

/**
 * @param array<string, mixed> $post
 */
function flow_utskick_action(string $action, array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    $GLOBALS['_FLOW_NEWS_ID'] = $id;
    if ($action === 'utskick.gate_on' || $action === 'utskick.gate_off') {
        return flow_utskick_action_gate($action === 'utskick.gate_on');
    }
    if ($action === 'utskick.cap') {
        return flow_utskick_action_cap($post);
    }
    if ($action === 'utskick.dns') {
        return flow_utskick_action_dns();
    }
    if ($action === 'utskick.suppress') {
        return flow_utskick_action_suppress($post);
    }
    if ($action === 'utskick.suppress_import') {
        return flow_utskick_action_suppress_import($post);
    }
    if ($action === 'utskick.unsuppress') {
        return flow_utskick_action_unsuppress($post);
    }
    if ($action === 'utskick.unsub_preview') {
        return flow_utskick_action_unsub_preview($post);
    }
    if ($action === 'utskick.pref_preview') {
        return flow_utskick_action_pref_preview($post);
    }
    if ($action === 'utskick.pref_import') {
        return flow_utskick_action_pref_import();
    }
    if ($action === 'utskick.pref_remove') {
        return flow_utskick_action_pref_remove($post);
    }
    if ($action === 'utskick.provider') {
        require_once __DIR__ . '/utskick_leverantor.php';

        return flow_utskick_provider_action($post);
    }
    if (!function_exists('flow_nyhetsbrev_campaign')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    if (str_starts_with($action, 'utskick.segment_')) {
        return flow_utskick_segment_action($action, $post);
    }
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null && $action !== 'utskick.export') {
        return 'Kampanjen finns inte.';
    }
    // Fynd 23: en arkiverad kampanj startas, pausas eller avbryts inte.
    if (($row['status'] ?? '') === 'arkiverad' && in_array($action, ['utskick.confirm', 'utskick.pause', 'utskick.cancel'], true)) {
        return 'Utskick. Arkiverad.';
    }
    return match ($action) {
        'utskick.test' => flow_utskick_action_test($row ?? [], $post),
        'utskick.confirm' => flow_utskick_action_confirm($row ?? [], $post),
        'utskick.pause' => flow_utskick_action_status($row ?? [], 'pausad', 'paused', 'Utskick. Pausad.'),
        'utskick.cancel' => flow_utskick_action_cancel($row ?? []),
        'utskick.resume' => flow_utskick_action_resume($row ?? []),
        'utskick.copy' => flow_utskick_action_copy($row ?? []),
        'utskick.resend' => flow_utskick_action_resend($row ?? [], $post),
        'utskick.followup' => flow_utskick_action_followup($row ?? [], $post),
        'utskick.export' => flow_utskick_action_export($id, $post),
        default => 'Kampanjen finns inte.',
    };
}

function flow_utskick_action_admin(): bool
{
    return function_exists('flow_is_admin') && flow_is_admin();
}

/** Fynd 24: kampanjutskick är påslaget bara för kund 1 tills Jonathan beslutar annat. */
function flow_utskick_kampanj_tillatet(): bool
{
    return flow_tenant_param() === 1;
}

function flow_utskick_action_gate(bool $on): string
{
    if ($on && !flow_utskick_kampanj_tillatet()) {
        return 'Utskick. Kampanjutskick är inte påslaget för ert konto ännu.';
    }
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    flow_utskick_put_setting('utskick_real_send', $on ? '1' : '0');
    try {
        [$pdo] = flow_nyhetsbrev_write();
        flow_utskick_audit($pdo, $on ? 'enabled' : 'disabled', 0, $on ? 'pa' : 'av');
    } catch (Throwable) {
    }

    return $on ? 'Utskick. Massutskick på.' : 'Utskick. Massutskick av.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_cap(array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $n = (int) ($post['cap'] ?? 0);
    if ($n < 1 || $n > 100000) {
        return 'Utskick. Taket är nått.';
    }
    flow_utskick_put_setting('utskick_cap', (string) $n);

    return 'Utskick. Taket sparat.';
}

function flow_utskick_action_dns(): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    flow_utskick_dns_check(true);

    return 'Utskick. DNS kollad.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_suppress(array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $email = flow_utskick_email((string) ($post['email'] ?? ''));
    if ($email === '') {
        return 'Utskick. Adressen är spärrad.';
    }
    flow_utskick_suppress($email, 'manual', null, 'admin');
    try {
        [$pdo] = flow_nyhetsbrev_write();
        flow_utskick_audit($pdo, 'suppressed', (int) ($post['id'] ?? 0), 'manual');
    } catch (Throwable) {
    }

    return 'Utskick. Spärrad.';
}

/**
 * Text plus innehållet i en uppladdad CSV/txt (högst 1 MB). Filen läses från tmp_name och sparas aldrig.
 *
 * @param array<string, mixed> $post
 * @param array<string, mixed>|null $file
 * @return array{raw:string,error:string}
 */
function flow_utskick_suppress_import_raw(array $post, ?array $file = null, ?callable $isUpload = null): array
{
    $text = (string) ($post['list'] ?? '');
    if (strlen($text) > 1000000) {
        return ['raw' => '', 'error' => 'Texten är större än 1 MB.'];
    }
    $file ??= is_array($_FILES['list_file'] ?? null) ? $_FILES['list_file'] : null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['raw' => $text, 'error' => ''];
    }
    $isUpload ??= 'is_uploaded_file';
    $size = (int) ($file['size'] ?? 0);
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE || $size > 1000000) {
        return ['raw' => '', 'error' => 'Filen är större än 1 MB.'];
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK || $size < 1 || $tmp === '' || !$isUpload($tmp)) {
        return ['raw' => '', 'error' => 'Filen kunde inte läsas.'];
    }
    $body = file_get_contents($tmp, false, null, 0, 1000001);
    if (!is_string($body) || strlen($body) > 1000000) {
        return ['raw' => '', 'error' => 'Filen är större än 1 MB.'];
    }

    return ['raw' => $text . "\n" . $body, 'error' => ''];
}

/**
 * @param array<string, mixed> $post
 * @param array<string, mixed>|null $file
 */
function flow_utskick_action_suppress_import(array $post, ?array $file = null, ?callable $isUpload = null): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $in = flow_utskick_suppress_import_raw($post, $file, $isUpload);
    if ($in['error'] !== '') {
        return 'Utskick. ' . $in['error'] . ' Inget sparades.';
    }
    $parsed = flow_utskick_suppress_parse($in['raw']);
    if ($parsed['error'] !== '') {
        return 'Utskick. ' . $parsed['error'] . ' Inget sparades.';
    }
    if (count($parsed['valid']) > FLOW_UTSKICK_SUPPRESS_IMPORT_MAX) {
        return 'Utskick. Listan har fler än 20 000 adresser. Dela upp den. Inget sparades.';
    }
    if ($parsed['valid'] === []) {
        return $parsed['invalid'] > 0
            ? 'Utskick. Inga giltiga adresser (' . $parsed['invalid'] . ' ogiltiga). Inget sparades.'
            : 'Utskick. Listan är tom.';
    }
    try {
        [$pdo] = flow_nyhetsbrev_write();
        $res = flow_utskick_suppress_import_store($parsed['valid']);
    } catch (Throwable $e) {
        error_log('utskick: spärrimport misslyckades (' . get_class($e) . ')');

        return 'Utskick. Importen misslyckades. Inget sparades.';
    }
    if (!$res['ok']) {
        return 'Utskick. Importen misslyckades. Inget sparades.';
    }
    // Spärrarna är sparade (commit klar). Ett fel i loggen eller sparandet av senaste import får inte visas som misslyckad import.
    try {
        $detail = 'nya=' . $res['new'] . ' fanns=' . $res['existing'] . ' ogiltiga=' . $parsed['invalid'] . ' dubbletter=' . $parsed['dupes'];
        flow_utskick_audit($pdo, 'suppress_import', 0, $detail);
        flow_utskick_put_setting('utskick_suppress_import_last', $detail . ' ' . flow_utskick_now());
    } catch (Throwable $e) {
        error_log('utskick: spärrimport loggades inte (' . get_class($e) . ')');
    }

    return 'Utskick. Import klar: ' . $res['new'] . ' nya spärrar, ' . $res['existing'] . ' fanns redan, '
        . $parsed['invalid'] . ' ogiltiga, ' . $parsed['dupes'] . ' dubbletter i listan.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_unsuppress(array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $email = flow_utskick_email((string) ($post['email'] ?? ''));
    if ($email === '') {
        return 'Utskick. Adressen saknas.';
    }
    if (!flow_utskick_unsuppress($email)) {
        return 'Utskick. Adressen saknas.';
    }
    try {
        [$pdo] = flow_nyhetsbrev_write();
        flow_utskick_audit($pdo, 'unsuppressed', (int) ($post['id'] ?? 0), 'borttagen');
    } catch (Throwable) {
    }

    return 'Utskick. Spärren borttagen.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_unsub_preview(array $post): string
{
    if (!function_exists('flow_utskick_unsub_preview')) {
        require_once __DIR__ . '/utskick_token.php';
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        unset($_SESSION['flow_utskick_unsub_preview']);
    }
    $result = flow_utskick_unsub_preview((string) ($post['email'] ?? ''));
    if (empty($result['ok'])) {
        return 'Utskick. ' . (string) ($result['error'] ?? 'Kunde inte visa länken.');
    }
    if (isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['flow_utskick_unsub_preview'] = $result;
    }

    return 'Utskick. Avregistreringslänken visas nedan.';
}

/**
 * @param array<string, mixed> $post
 */
function flow_utskick_pref_raw(array $post): string
{
    $text = (string) ($post['list'] ?? '');
    $file = $_FILES['list_file'] ?? null;
    if (!is_array($file)) {
        return $text;
    }
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        return $text;
    }
    if ($error !== UPLOAD_ERR_OK) {
        return $text;
    }
    $size = (int) ($file['size'] ?? 0);
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($size < 1 || $size > 2000000 || $tmp === '' || !is_uploaded_file($tmp)) {
        return $text;
    }
    $body = file_get_contents($tmp);

    return $text . "\n" . (is_string($body) ? $body : '');
}

/** @param array<string, mixed> $post */
function flow_utskick_action_pref_preview(array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $parsed = flow_mail_pref_parse(flow_utskick_pref_raw($post));
    if (count($parsed['valid']) > 20000) {
        return 'Utskick. Listan är för lång.';
    }
    if ($parsed['valid'] === [] && $parsed['invalid'] === 0) {
        return 'Utskick. Listan är tom.';
    }
    $also = (string) ($post['also_info'] ?? '') === '1';
    try {
        flow_nyhetsbrev_write();
    } catch (Throwable) {
        return 'Utskick. Listan kunde inte läsas.';
    }
    $counts = flow_mail_pref_preview($parsed['valid'], $parsed['invalid'], $also);
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_mail_pref_preview'] = [
            'emails' => $parsed['valid'],
            'invalid' => $parsed['invalid'],
            'also' => $also ? 1 : 0,
            'new' => $counts['new'],
            'already' => $counts['already'],
        ];
    }

    return 'Utskick. ' . $counts['new'] . ' nya, ' . $counts['already'] . ' redan i listan, ' . $counts['invalid'] . ' ogiltiga.';
}

function flow_utskick_action_pref_import(): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $preview = (isset($_SESSION) && is_array($_SESSION)) ? ($_SESSION['flow_mail_pref_preview'] ?? null) : null;
    if (!is_array($preview) || !is_array($preview['emails'] ?? null)) {
        return 'Utskick. Granska listan först.';
    }
    $emails = [];
    foreach ($preview['emails'] as $email) {
        if (is_string($email) && $email !== '') {
            $emails[] = $email;
        }
    }
    $invalid = (int) ($preview['invalid'] ?? 0);
    $also = (int) ($preview['also'] ?? 0) === 1;
    $counts = flow_mail_pref_import($emails, $invalid, $also, 'upload');
    unset($_SESSION['flow_mail_pref_preview']);
    try {
        [$pdo] = flow_nyhetsbrev_write();
        flow_utskick_audit($pdo, 'pref_import', 0, 'nya ' . $counts['new']);
    } catch (Throwable) {
    }

    return 'Utskick. ' . $counts['new'] . ' nya adresser sparade. ' . $counts['already'] . ' fanns redan. ' . $counts['invalid'] . ' ogiltiga hoppades över.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_pref_remove(array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $email = flow_mail_pref_email((string) ($post['email'] ?? ''));
    if ($email === '' || !flow_mail_pref_remove($email)) {
        return 'Utskick. Adressen saknas.';
    }
    try {
        [$pdo] = flow_nyhetsbrev_write();
        flow_utskick_audit($pdo, 'pref_remove', 0, 'borttagen');
    } catch (Throwable) {
    }

    return 'Utskick. Adressen är borttagen från avprenumerationen.';
}

function flow_utskick_test_stopped_flash(string $error): string
{
    $error = trim(str_replace(["\r", "\n", "\0"], ' ', $error));
    if ($error === 'blockerad') {
        $error = 'Utskick blockerat.';
    }
    if (function_exists('flow_graph_sanitize_error')) {
        $error = flow_graph_sanitize_error($error);
    } else {
        $error = str_replace(['<', '>', '@'], '', $error);
        $error = trim(preg_replace('/\s+/', ' ', $error) ?? $error);
    }
    if ($error === '') {
        $error = 'okänt fel';
    }
    $prefix = 'Utskick. Testsändning stoppades. ';
    $limit = 160 - (function_exists('mb_strlen') ? mb_strlen($prefix) : strlen($prefix));
    $len = function_exists('mb_strlen') ? mb_strlen($error) : strlen($error);
    if ($len > $limit) {
        $error = function_exists('mb_substr')
            ? rtrim((string) mb_substr($error, 0, $limit - 1)) . '.'
            : rtrim(substr($error, 0, $limit - 1)) . '.';
    }

    return $prefix . $error;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $post
 */
function flow_utskick_action_test(array $row, array $post): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $stopFlash = flow_utskick_test_stop_flash();
    if ($stopFlash !== '') {
        return $stopFlash;
    }
    if (!flow_utskick_ses_configured()) {
        return flow_utskick_ses_missing_text();
    }
    $raw = trim((string) ($post['test_email'] ?? ''));
    if ($raw === '') {
        $raw = flow_utskick_test_default();
        if ($raw === '') {
            return 'Utskick. Ingen testmottagare finns för det här kontot. Inget skickades.';
        }
    }
    $emails = flow_utskick_test_recipients($raw);
    if ($emails === []) {
        try {
            [$pdo] = flow_nyhetsbrev_write();
            flow_utskick_audit($pdo, 'test_blocked', (int) ($row['id'] ?? 0), 'otillaten');
        } catch (Throwable) {
        }

        return 'Utskick. Bara tillåtna testadresser.';
    }
    $open = [];
    $blocked = 0;
    $skipped = [];
    $category = flow_mail_pref_campaign_category($row);
    foreach ($emails as $email) {
        if (flow_utskick_is_suppressed($email) || !flow_mail_pref_should_send($email, $category)) {
            $blocked++;
            $skipped[] = $email;
            continue;
        }
        $open[] = $email;
    }
    if ($open === []) {
        try {
            [$pdo] = flow_nyhetsbrev_write();
            $id = (int) ($row['id'] ?? 0);
            foreach ($skipped as $email) {
                $why = flow_utskick_is_suppressed($email) ? 'sparr' : 'pref:' . $category;
                flow_mail_pref_log_skip($pdo, $id, 0, $email, $why);
            }
            flow_utskick_audit($pdo, 'test_blocked', $id, 'sparrad');
        } catch (Throwable) {
        }

        return 'Utskick. Adressen är spärrad.';
    }
    $id = (int) ($row['id'] ?? 0);
    [$pdo] = flow_nyhetsbrev_write();
    foreach ($skipped as $email) {
        $why = flow_utskick_is_suppressed($email) ? 'sparr' : 'pref:' . $category;
        flow_mail_pref_log_skip($pdo, $id, 0, $email, $why);
    }
    if (!flow_utskick_snapshot_links($pdo, $id)) {
        return 'Utskick. Designen går inte att skicka. Öppna och spara den på nytt.';
    }
    $blocks = flow_nyhetsbrev_blocks($id);
    $fresh = flow_nyhetsbrev_campaign($id) ?? $row;
    $links = json_decode((string) ($fresh['links_json'] ?? ''), true);
    if (!is_array($links)) {
        $links = [];
    }
    $transport = flow_mail_transport();
    $sent = 0;
    foreach ($open as $email) {
        $recipient = ['id' => 0, 'email' => $email, 'first_name' => flow_utskick_first_name((string) ($post['test_name'] ?? ''))];
        try {
            $message = flow_utskick_message($fresh, $recipient, $blocks, $links, $transport);
        } catch (FlowUtskickDesignException $e) {
            return match ($e->why) {
                'avreg_saknas' => 'Utskick. Testbrevet saknar avregistreringslänk, så det skickades inte.',
                'for_stor' => 'Utskick. Brevet blir för stort (över ca 95 kB) och skulle klippas i Gmail. Korta ner det.',
                'klick_antal' => 'Utskick. Klicklänkarna stämmer inte med designen. Spara designen på nytt.',
                default => 'Utskick. Designen går inte att skicka. Öppna och spara den på nytt.',
            };
        }
        $result = $transport->send($message);
        if (!$result->ok) {
            $flash = flow_utskick_test_stopped_flash($result->error);
            try {
                flow_utskick_audit($pdo, 'test_failed', $id, $flash);
            } catch (Throwable) {
            }

            return $flash;
        }
        flow_utskick_event($pdo, $id, 0, $email, 'test', null, $result->providerMessageId, '');
        $sent++;
    }
    flow_utskick_audit($pdo, 'test_sent', $id, 'test ' . $sent);
    if ($blocked > 0) {
        return 'Utskick. Testsändning skickad. Spärrad adress hoppades över.';
    }

    return 'Utskick. Testsändning skickad.';
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $post
 */
function flow_utskick_action_confirm(array $row, array $post): string
{
    if (!flow_utskick_kampanj_tillatet()) {
        return 'Utskick. Kampanjutskick är inte påslaget för ert konto ännu.';
    }
    if (!flow_utskick_real_send_enabled()) {
        return 'Utskick. Massutskick är av.';
    }
    if (!flow_utskick_ses_configured()) {
        return flow_utskick_ses_missing_text();
    }
    if ((string) ($post['confirm_word'] ?? '') !== 'SKICKA' || (string) ($post['confirm_check'] ?? '') !== '1') {
        return 'Utskick. Bekräfta med ordet SKICKA.';
    }
    $spec = flow_utskick_audience_from_campaign($row);
    try {
        $count = flow_utskick_audience_count($spec, true);
    } catch (Throwable $e) {
        // Utan säkert antal går varken adminkravet eller taket att pröva.
        error_log('utskick: målgruppen kunde inte räknas vid bekräftelsen (' . get_class($e) . ')');

        return 'Utskick. Mottagarna kunde inte räknas. Inget är skickat, försök igen.';
    }
    if ($count > flow_utskick_admin_threshold() && !flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $cap = flow_utskick_campaign_cap($row);
    if ($count > $cap) {
        return 'Utskick. Taket är nått.';
    }
    $status = (string) ($row['status'] ?? '');
    if (in_array($status, ['skickar', 'skickad', 'stoppad', 'avbruten', 'pausad', 'arkiverad'], true)) {
        return 'Utskick. Köad.';
    }
    require_once __DIR__ . '/utskick_render.php';
    if (flow_utskick_design_is_visual($row) && !flow_utskick_design_is_design($row)) {
        // En visuell kampanj utan sparad design får aldrig tyst bekräftas som ett tomt block-brev.
        return 'Utskick. Designen är tom. Öppna editorn och spara brevet först.';
    }
    if (flow_utskick_design_is_design($row)) {
        $tooBig = flow_utskick_design_precheck((string) $row['design_html']);
        if ($tooBig !== '') {
            return $tooBig;
        }
    }
    [$pdo] = flow_nyhetsbrev_write();
    $id = (int) ($row['id'] ?? 0);
    $when = trim((string) ($row['scheduled_at'] ?? ''));
    $future = $when !== '' && $when > flow_utskick_now();
    $next = $future ? 'schemalagd' : 'skickar';
    $claim = $pdo->prepare(
        'UPDATE newsletter_campaigns
         SET confirmed = 1, confirmed_by = ?, confirmed_at = ?, status = ?, updated_at = ?
         WHERE tenant_id = ? AND id = ? AND confirmed = 0' // atomiskt: bara en bekräftelse vinner
    );
    $claim->execute([flow_utskick_actor(), flow_utskick_now(), $next, flow_utskick_now(), flow_tenant_param(), $id]);
    if ($claim->rowCount() < 1) {
        return 'Utskick. Redan bekräftat.';
    }
    flow_utskick_audit($pdo, 'sent', $id, 'bekraftad ' . $count);
    if (!$future) {
        $fresh = flow_nyhetsbrev_campaign($id);
        if (is_array($fresh)) {
            $guard = 0;
            while ($guard < 40 && (int) ($fresh['enq_done'] ?? 0) !== 1) {
                try {
                    flow_utskick_enqueue_chunk($pdo, $fresh);
                } catch (FlowUtskickAudienceException) {
                    error_log('utskick: kampanj ' . $id . ' kunde inte köas vid bekräftelsen, tickjobbet försöker igen');
                    break;
                }
                $fresh = flow_nyhetsbrev_campaign($id) ?? $fresh;
                $guard++;
            }
        }
    }

    return 'Utskick. Köad.';
}

/**
 * @param array<string, mixed> $row
 */
function flow_utskick_action_status(array $row, string $status, string $audit, string $flash): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $id = (int) ($row['id'] ?? 0);
    [$pdo] = flow_nyhetsbrev_write();
    $pdo->prepare('UPDATE newsletter_campaigns SET status = ?, updated_at = ? WHERE tenant_id = ? AND id = ?')->execute([$status, flow_utskick_now(), flow_tenant_param(), $id]);
    flow_utskick_audit($pdo, $audit, $id, $status);

    return $flash;
}

/** @param array<string, mixed> $row */
function flow_utskick_action_cancel(array $row): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    $id = (int) ($row['id'] ?? 0);
    [$pdo] = flow_nyhetsbrev_write();
    $pdo->prepare("UPDATE newsletter_recipients SET status = 'skipped', updated_at = ? WHERE tenant_id = ? AND campaign_id = ? AND status IN ('pending', 'retry')")
        ->execute([flow_utskick_now(), flow_tenant_param(), $id]);
    $pdo->prepare("UPDATE newsletter_campaigns SET status = 'avbruten', updated_at = ? WHERE tenant_id = ? AND id = ?")->execute([flow_utskick_now(), flow_tenant_param(), $id]);
    flow_utskick_audit($pdo, 'cancelled', $id, 'avbruten');

    return 'Utskick. Avbruten.';
}

/** @param array<string, mixed> $row */
function flow_utskick_action_resume(array $row): string
{
    if (!flow_utskick_action_admin()) {
        return 'Utskick. Bara admin.';
    }
    if (!flow_utskick_real_send_enabled()) {
        return 'Utskick. Massutskick är av.';
    }
    if (!flow_utskick_ses_configured()) {
        return flow_utskick_ses_missing_text();
    }
    if ((string) ($row['status'] ?? '') !== 'pausad' || (int) ($row['confirmed'] ?? 0) !== 1) {
        return 'Utskick. Pausad.';
    }
    $id = (int) ($row['id'] ?? 0);
    [$pdo] = flow_nyhetsbrev_write();
    $pdo->prepare("UPDATE newsletter_campaigns SET status = 'skickar', updated_at = ? WHERE tenant_id = ? AND id = ?")->execute([flow_utskick_now(), flow_tenant_param(), $id]);
    flow_utskick_audit($pdo, 'resumed', $id, 'skickar');

    return 'Utskick. Köad.';
}

/** @param array<string, mixed> $row @param string|null $audience annan målgrupp än originalets (JSON) */
function flow_utskick_action_copy(array $row, ?string $audience = null, string $suffix = ' kopia'): string
{
    $id = (int) ($row['id'] ?? 0);
    [$pdo] = flow_nyhetsbrev_write();
    $now = flow_nyhetsbrev_now();
    $name = flow_nyhetsbrev_name((string) ($row['name'] ?? '') . $suffix);
    $pdo->prepare(
        'INSERT INTO newsletter_campaigns (tenant_id, name, subject, status, scheduled_at, created_at, updated_at, created_by, preheader, audience, template, mail_category, from_email)
         VALUES (' . flow_tenant_sql_id() . ', ?, ?, \'utkast\', NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $name,
        (string) ($row['subject'] ?? ''),
        $now,
        $now,
        flow_nyhetsbrev_actor(),
        (string) ($row['preheader'] ?? ''),
        $audience ?? (string) ($row['audience'] ?? ''),
        (string) ($row['template'] ?? ''),
        flow_mail_pref_campaign_category($row),
        (string) ($row['from_email'] ?? ''),
    ]);
    $newId = (int) $pdo->lastInsertId();
    $stmt = $pdo->prepare('SELECT kind, body, href, alt_text FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ? ORDER BY sort_order, id');
    $stmt->execute([flow_tenant_param(), $id]);
    $ins = $pdo->prepare('INSERT INTO newsletter_blocks (tenant_id, campaign_id, sort_order, kind, body, href, alt_text) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)');
    $sort = 1;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $block) {
        if (!is_array($block)) {
            continue;
        }
        $ins->execute([$newId, $sort, (string) $block['kind'], (string) $block['body'], (string) $block['href'], (string) $block['alt_text']]);
        $sort++;
    }
    $GLOBALS['_FLOW_NEWS_ID'] = $newId;
    flow_utskick_audit($pdo, 'copied', $newId, 'fran ' . $id);
    if (flow_utskick_design_is_design($row)) {
        // Designen följer med, annars blir kopian av ett visuellt brev ett tomt blockbrev.
        $design = flow_utskick_design_load($id);
        if ($design === null || !flow_utskick_design_save($newId, $design['design_json'], $design['design_html'])['ok']) {
            return 'Utskick. Kopian skapades men designen kunde inte följa med.';
        }
    }

    return 'Utskick. Kopierad.';
}

/** @param array<string, mixed> $post */
function flow_utskick_action_export(int $id, array $post): string
{
    $category = (string) ($post['category'] ?? 'sent');
    flow_utskick_report_csv($id, $category);

    return 'Utskick. Export klar.';
}

function flow_utskick_redirect(string $action, string $flash): string
{
    $id = (int) ($GLOBALS['_FLOW_NEWS_ID'] ?? 0);
    if ($id <= 0) {
        $id = (int) ($_POST['id'] ?? 0);
    }
    $vy = 'redigera';
    if (in_array($action, ['utskick.dns', 'utskick.gate_on', 'utskick.gate_off', 'utskick.cap', 'utskick.suppress', 'utskick.suppress_import', 'utskick.unsuppress', 'utskick.unsub_preview'], true)) {
        $vy = 'leverans';
    }
    if (in_array($action, ['utskick.pref_preview', 'utskick.pref_import', 'utskick.pref_remove'], true)) {
        $vy = 'avprenumeration';
    }
    if ($action === 'utskick.provider') {
        $vy = 'leverantor';
    }
    if (in_array($action, ['utskick.segment_save', 'utskick.segment_archive'], true)) {
        $vy = 'mottagare';
    }
    if (in_array($action, ['utskick.export', 'utskick.followup'], true)) {
        $vy = 'statistik';
    }
    $q = ['p' => 'utskick', 'flik' => 'nyhetsbrev', 'vy' => $vy];
    if ($flash !== '') {
        $q['flash'] = $flash;
    }
    if ($id > 0 && $vy !== 'leverans' && $vy !== 'leverantor') {
        $q['id'] = (string) $id;
    }

    return flow_url('index.php?' . http_build_query($q));
}
