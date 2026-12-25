<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/esign_ext.php';

require_once __DIR__ . '/esign_store.php';
require_once __DIR__ . '/esign_events.php';
require_once __DIR__ . '/esign_identity.php';

/** Testet avbryter signeringsflodet utan att doa processen. */
class FlowEsignTestDone extends RuntimeException
{
}

function flow_esign_exit(): never
{
    if (!empty($GLOBALS['FLOW_ESIGN_TEST_RETURN'])) {
        throw new FlowEsignTestDone('done');
    }
    exit;
}

/**
 * Publik signeringsvag for esign_v2. Kundens äldre dokument (krok esign.legacy_doc) och overlay-dokument
 * gar inte in har. Funktionen returnerar utan att skriva nagot da.
 *
 * @param array<string, mixed>|null $doc
 */
function flow_esign_replaced_by_token(array $doc): string
{
    return preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($doc['replaced_by'] ?? ''))) ?? '';
}

function flow_esign_successor_signable(array $doc): bool
{
    if (trim((string) ($doc['esign_deleted_at'] ?? '')) !== '') {
        return false;
    }
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if (in_array($status, ['signed', 'revoked', 'expired', 'declined', 'draft', ''], true)) {
        return false;
    }
    if (function_exists('fullmakt_is_expired') && fullmakt_is_expired($doc)) {
        return false;
    }

    return true;
}

/**
 * Sista giltiga ersättaren. En senare ogiltig länk stoppar hoppet.
 *
 * @param array<string, mixed> $doc
 * @return array<string, mixed>|null
 */
function flow_esign_active_successor(array $doc): ?array
{
    if (!function_exists('fullmakt_load_doc')) {
        return null;
    }
    $seen = [];
    $self = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($self !== '') {
        $seen[$self] = true;
    }
    $current = $doc;
    $active = null;
    for ($i = 0; $i < 8; $i++) {
        $next = flow_esign_replaced_by_token($current);
        if ($next === '' || isset($seen[$next])) {
            break;
        }
        $seen[$next] = true;
        $loaded = fullmakt_load_doc($next);
        if (!is_array($loaded)) {
            break;
        }
        $active = flow_esign_successor_signable($loaded) ? $loaded : null;
        $current = $loaded;
    }

    return $active;
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_successor_url(array $doc, string $email): string
{
    if (!function_exists('fullmakt_sign_url')) {
        return '';
    }
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token === '') {
        return '';
    }
    if (function_exists('flow_esign_is_v2') && flow_esign_is_v2($doc) && function_exists('flow_esign_signers')) {
        $want = strtolower(trim($email));
        $signers = flow_esign_signers($token);
        $pick = '';
        foreach ($signers as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowEmail = strtolower(trim((string) ($row['email'] ?? '')));
            if ($want !== '' && $rowEmail === $want) {
                $pick = (string) ($row['token'] ?? '');
                break;
            }
        }
        if ($pick === '' && count($signers) === 1 && is_array($signers[0])) {
            $pick = (string) ($signers[0]['token'] ?? '');
        }
        $pick = strtolower(preg_replace('/[^a-f0-9]/', '', $pick) ?? '');
        if (strlen($pick) !== 32) {
            return '';
        }

        return fullmakt_sign_url($pick);
    }

    return fullmakt_sign_url($token);
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed>|null $signer
 */
function flow_esign_redirect_replaced(string $requestToken, array $doc, ?array $signer): bool
{
    $next = flow_esign_active_successor($doc);
    if (!is_array($next)) {
        return false;
    }
    $email = is_array($signer) ? (string) ($signer['email'] ?? '') : '';
    $url = flow_esign_successor_url($next, $email);
    if ($url === '' || preg_match('#/s/([A-Za-z0-9_-]+)\z#', $url, $match) !== 1) {
        return false;
    }
    if ($requestToken !== '' && $requestToken === $match[1]) {
        return false;
    }
    $code = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') ? 303 : 302;
    header('Location: ' . $url, true, $code);

    return true;
}

function flow_esign_public_dispatch(string $token, ?array $doc): void
{
    if (is_array($doc)) {
        if (flow_esign_redirect_replaced($token, $doc, null)) {
            flow_esign_exit();
        }
        if (flow_esign_is_v2($doc)) {
            flow_esign_v2_shared_token_page();
            flow_esign_exit();
        }

        return;
    }
    if ($token === '') {
        return;
    }
    $signer = flow_esign_signer_by_token($token);
    if (!is_array($signer)) {
        return;
    }
    $loaded = function_exists('fullmakt_load_doc') ? fullmakt_load_doc((string) ($signer['doc_token'] ?? '')) : null;
    if (!is_array($loaded) || !flow_esign_is_v2($loaded)) {
        return;
    }
    if (flow_esign_redirect_replaced($token, $loaded, $signer)) {
        flow_esign_exit();
    }
    flow_esign_signer_page($loaded, $signer);
    flow_esign_exit();
}

function flow_esign_v2_shared_token_page(): void
{
    if (function_exists('fullmakt_layout_start')) {
        fullmakt_layout_start('Personlig länk');
        echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p><h1>Använd länken i mejlet</h1></header>';
        echo '<section class="card"><p class="lead">Varje signatär har en egen länk. Öppna länken i mejlet du fick.</p></section>';
        fullmakt_layout_end();
        return;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Använd länken i mejlet.\n";
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_page(array $doc, array $signer): void
{
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    if ($status === 'revoked') {
        flow_esign_status_page('Dokumentet är återkallat', 'Dokumentet är återkallat och kan inte längre signeras.');
        return;
    }
    if ($status === 'expired' || (function_exists('fullmakt_is_expired') && fullmakt_is_expired($doc) && $status !== 'signed')) {
        flow_esign_status_page('Dokumentet har gått ut', 'Dokumentet har gått ut. Be oss skicka en ny länk om du behöver signera.');
        return;
    }
    if ($status === 'signed') {
        // Signerat: samma länk visar den signerade PDF:en (utgången länk ger 410, saknad PDF ett kort besked).
        flow_esign_signed_download($doc, $signer);
        return;
    }
    if ($status === 'declined') {
        flow_esign_status_page('Avböjt', 'Dokumentet har avböjts och kan inte längre signeras.');
        return;
    }
    $signerStatus = strtolower(trim((string) ($signer['status'] ?? '')));
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        flow_esign_signer_post($doc, $signer);
        return;
    }
    if (!function_exists('fullmakt_is_staff_viewer') || !fullmakt_is_staff_viewer($doc, (string) ($signer['email'] ?? ''))) {
        flow_esign_event_once((string) ($doc['token'] ?? ''), (int) ($signer['id'] ?? 0), 'link_hit', [
            'actor' => 'signer',
            'detail' => 'GET',
        ]);
    }
    if ($signerStatus === 'signed') {
        flow_esign_thanks_page($doc, $signer, false);
        return;
    }
    if ($signerStatus === 'declined') {
        flow_esign_status_page('Avböjt', 'Du har avböjt att signera det här dokumentet.');
        return;
    }
    if (!flow_esign_signer_in_turn($doc, $signer)) {
        flow_esign_waiting_page();
        return;
    }
    if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
        flow_esign_viewer_page($doc, $signer);
        return;
    }
    $error = '';
    flow_esign_signer_form($doc, $signer, $error);
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_post(array $doc, array $signer): void
{
    // Läs om signatären: en annan flik kan ha signerat eller avböjt sedan sidan laddades.
    $fresh = flow_esign_signer_by_id((int) ($signer['id'] ?? 0));
    if (is_array($fresh)) {
        $signer = $fresh;
    }
    $signerStatus = strtolower(trim((string) ($signer['status'] ?? '')));
    if ($signerStatus === 'signed') {
        flow_esign_thanks_page($doc, $signer, false);
        return;
    }
    if ($signerStatus === 'declined') {
        flow_esign_status_page('Avböjt', 'Du har avböjt att signera det här dokumentet.');
        return;
    }
    if (!flow_esign_signer_in_turn($doc, $signer)) {
        flow_esign_waiting_page();
        return;
    }
    $token = (string) ($signer['token'] ?? '');
    $bucket = hash('sha256', $token . '|' . flow_esign_event_ip());
    if (!flow_esign_rate_allow($bucket, 8, 600)) {
        flow_esign_signer_form($doc, $signer, 'För många försök. Vänta en stund och försök igen.');
        return;
    }
    $nonce = (string) ($_POST['esign_nonce'] ?? '');
    if (!flow_esign_nonce_ok($nonce, $token)) {
        flow_esign_signer_form($doc, $signer, 'Ladda om sidan och försök igen.');
        return;
    }
    $action = (string) ($_POST['esign_action'] ?? 'sign');
    if ($action === 'decline') {
        flow_esign_signer_decline($doc, $signer);
        return;
    }
    if ($action === 'otp_send' || $action === 'otp_verify') {
        flow_esign_signer_otp($doc, $signer, $action);
        return;
    }
    if (!empty($signer['require_otp']) && trim((string) ($signer['otp_verified_at'] ?? '')) === '') {
        flow_esign_signer_form($doc, $signer, 'Bekräfta SMS-koden innan du signerar.');
        return;
    }
    if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
        flow_esign_public_message('Du behöver inte signera. Du kan läsa dokumentet via länken.');
        return;
    }
    if ((string) ($_POST['esign_consent'] ?? '') !== '1') {
        flow_esign_signer_form($doc, $signer, 'Kryssa i att du har läst dokumentet och godkänner underskriften.');
        return;
    }
    flow_esign_apply_posted_fields($doc, $signer);
    $missing = flow_esign_missing_required_text($doc, (int) ($signer['id'] ?? 0));
    if ($missing) {
        flow_esign_signer_form($doc, $signer, 'Fyll i alla obligatoriska fält.');
        return;
    }
    $png = function_exists('fullmakt_decode_signature_png')
        ? fullmakt_decode_signature_png((string) ($_POST['underskrift'] ?? ''))
        : null;
    if (!is_string($png) || !function_exists('fullmakt_signature_has_ink') || !fullmakt_signature_has_ink($png)) {
        flow_esign_signer_form($doc, $signer, 'Välj ett sätt och signera innan du skickar.');
        return;
    }
    $id = (int) ($signer['id'] ?? 0);
    $path = flow_esign_sign_png_path($id);
    if (file_put_contents($path, $png, LOCK_EX) === false) {
        flow_esign_signer_form($doc, $signer, 'Kunde inte spara underskriften. Försök igen om en stund.');
        return;
    }
    @chmod($path, 0640);
    $method = flow_esign_normalize_method((string) ($_POST['sign_mode'] ?? 'rita'));
    if (trim((string) ($signer['otp_verified_at'] ?? '')) !== '') {
        $method = 'otp';
    }
    $consent = flow_esign_consent_text();
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $signers = flow_esign_signers((string) ($doc['token'] ?? ''));
    $last = flow_esign_is_last_signer($signers, $id);
    $signedRow = $signer;
    $signedRow['status'] = 'signed';
    $signedRow['signed_at'] = $now;
    $signedRow['method'] = $method;
    $signedRow['consent_text'] = $consent;
    $signedRow['ip'] = flow_esign_event_ip();
    $signedRow['ua'] = flow_esign_event_ua();
    if (flow_esign_evidence_load()) {
        // Enhetens tidszon, språk och skärm (validerade och kapade) loggas före bevissidan byggs.
        flow_ev_log_device((string) ($doc['token'] ?? ''), $id, $_POST);
    }
    if ($last) {
        try {
            $preview = [];
            foreach ($signers as $row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    $preview[] = $signedRow;
                } else {
                    $preview[] = $row;
                }
            }
            flow_esign_complete_doc($doc, $preview);
        } catch (Throwable) {
            flow_esign_signer_form($doc, $signer, 'Kunde inte spara dokumentet. Försök igen om en stund.');
            return;
        }
    }
    flow_esign_signer_update($id, [
        'status' => 'signed',
        'signed_at' => $now,
        'method' => $method,
        'consent_text' => $consent,
        'ip' => $signedRow['ip'],
        'ua' => $signedRow['ua'],
    ]);
    $docToken = (string) ($doc['token'] ?? '');
    flow_esign_event($docToken, $id, 'consented', [
        'actor' => 'signer',
        'method' => $method,
        'detail' => $consent,
    ]);
    flow_esign_event($docToken, $id, 'signed', [
        'actor' => 'signer',
        'method' => $method,
        'detail' => (string) ($signer['name'] ?? ''),
    ]);
    $notify = __DIR__ . '/esign_notify.php';
    if (is_file($notify)) {
        require_once $notify;
    }
    if ($last) {
        flow_esign_event($docToken, null, 'completed', ['actor' => 'system', 'detail' => 'Alla signatärer har signerat']);
        $fresh = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($docToken) : $doc;
        if (!is_array($fresh)) {
            $fresh = $doc;
        }
        try {
            if (function_exists('flow_esign_notify_staff')) {
                flow_esign_notify_staff($fresh, $signedRow, 'signed');
            }
            if (function_exists('flow_esign_send_signed_copies')) {
                flow_esign_send_signed_copies($fresh);
            }
        } catch (Throwable) {
        }
        flow_esign_thanks_page($fresh, $signedRow, true);
        return;
    }
    $doc['status'] = 'partial';
    if (function_exists('fullmakt_save_pending')) {
        try {
            fullmakt_save_pending($doc);
        } catch (Throwable) {
        }
    }
    flow_esign_invite_current($doc, true);
    try {
        if (function_exists('flow_esign_notify_staff')) {
            flow_esign_notify_staff($doc, $signedRow, 'signed');
        }
    } catch (Throwable) {
    }
    flow_esign_thanks_page($doc, $signedRow, false);
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_decline(array $doc, array $signer): void
{
    $reason = flow_esign_clip((string) ($_POST['decline_reason'] ?? ''), 300);
    if ($reason === '') {
        $reason = 'Avböjd';
    }
    $id = (int) ($signer['id'] ?? 0);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    flow_esign_signer_update($id, [
        'status' => 'declined',
        'declined_at' => $now,
        'decline_reason' => $reason,
        'ip' => flow_esign_event_ip(),
        'ua' => flow_esign_event_ua(),
    ]);
    flow_esign_event((string) ($doc['token'] ?? ''), $id, 'declined', [
        'actor' => 'signer',
        'detail' => $reason,
    ]);
    if (flow_esign_is_v2($doc)) {
        $doc['status'] = 'declined';
        $doc['declined_at'] = $now;
        if (function_exists('fullmakt_save_pending')) {
            try {
                fullmakt_save_pending($doc);
            } catch (Throwable) {
            }
        }
    }
    $notify = __DIR__ . '/esign_notify.php';
    if (is_file($notify)) {
        require_once $notify;
    }
    $signer['decline_reason'] = $reason;
    try {
        if (function_exists('flow_esign_notify_staff')) {
            flow_esign_notify_staff($doc, $signer, 'declined');
        }
    } catch (Throwable) {
    }
    flow_esign_status_page('Avböjt', 'Du har avböjt att signera. Vi har tagit emot det.');
}

/**
 * @param list<array<string, mixed>> $signers
 */
function flow_esign_is_last_signer(array $signers, int $id): bool
{
    foreach ($signers as $row) {
        if ((string) ($row['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        if ((int) ($row['id'] ?? 0) === $id) {
            continue;
        }
        if (strtolower((string) ($row['status'] ?? '')) !== 'signed') {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_apply_posted_fields(array $doc, array $signer): void
{
    $sid = (int) ($signer['id'] ?? 0);
    $docToken = (string) ($doc['token'] ?? '');
    foreach (flow_esign_fields($docToken) as $field) {
        if ((int) ($field['signer_id'] ?? 0) !== $sid) {
            continue;
        }
        $type = (string) ($field['type'] ?? '');
        if ($type !== 'text' && $type !== 'checkbox') {
            continue;
        }
        $key = 'field_' . (int) ($field['id'] ?? 0);
        if ($type === 'checkbox') {
            flow_esign_field_set_value((int) $field['id'], isset($_POST[$key]) ? '1' : '0', $docToken);
            continue;
        }
        if (isset($_POST[$key])) {
            flow_esign_field_set_value((int) $field['id'], (string) $_POST[$key], $docToken);
        }
    }
}

function flow_esign_missing_required_text(array $doc, int $signerId): bool
{
    foreach (flow_esign_fields((string) ($doc['token'] ?? '')) as $field) {
        if ((int) ($field['signer_id'] ?? 0) !== $signerId) {
            continue;
        }
        $type = (string) ($field['type'] ?? '');
        if (empty($field['required']) || ($type !== 'text' && $type !== 'checkbox')) {
            continue;
        }
        $value = trim((string) ($field['value'] ?? ''));
        if ($type === 'checkbox') {
            if (!in_array(strtolower($value), ['1', 'ja', 'on', 'x'], true)) {
                return true;
            }
            continue;
        }
        if ($value === '') {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 */
function flow_esign_complete_doc(array $doc, array $signers): void
{
    $token = (string) ($doc['token'] ?? '');
    $fields = flow_esign_fields($token);
    $events = flow_esign_events($token);
    $seen = [];
    foreach ($events as $ev) {
        $seen[((int) ($ev['signer_id'] ?? 0)) . '|' . (string) ($ev['event'] ?? '')] = true;
    }
    foreach ($signers as $row) {
        if (strtolower((string) ($row['status'] ?? '')) !== 'signed') {
            continue;
        }
        $sid = (int) ($row['id'] ?? 0);
        $at = trim((string) ($row['signed_at'] ?? ''));
        if ($at === '') {
            $at = gmdate('Y-m-d\TH:i:s\Z');
        }
        if (empty($seen[$sid . '|consented'])) {
            $events[] = [
                'event' => 'consented',
                'at' => $at,
                'actor' => 'signer',
                'ip' => (string) ($row['ip'] ?? ''),
                'ua' => (string) ($row['ua'] ?? ''),
                'method' => (string) ($row['method'] ?? ''),
                'detail' => (string) ($row['consent_text'] ?? ''),
                'signer_id' => $sid,
            ];
        }
        if (empty($seen[$sid . '|signed'])) {
            $events[] = [
                'event' => 'signed',
                'at' => $at,
                'actor' => 'signer',
                'ip' => (string) ($row['ip'] ?? ''),
                'ua' => (string) ($row['ua'] ?? ''),
                'method' => (string) ($row['method'] ?? ''),
                'detail' => (string) ($row['name'] ?? ''),
                'signer_id' => $sid,
            ];
        }
    }
    $events[] = [
        'event' => 'completed',
        'at' => gmdate('Y-m-d\TH:i:s\Z'),
        'actor' => 'system',
        'ip' => '',
        'ua' => '',
        'method' => '',
        'detail' => 'Alla signatärer har signerat',
        'signer_id' => null,
    ];
    $pdf = flow_esign_build_sealed_pdf($doc, $signers, $fields, $events);
    $srcPath = function_exists('fullmakt_original_pdf_path') ? fullmakt_original_pdf_path($token) : '';
    $srcHash = is_file($srcPath) ? hash_file('sha256', $srcPath) : false;
    $signedHash = hash('sha256', $pdf);
    $until = flow_esign_signed_link_until();
    $extra = [
        'stamp_method' => 'fpdi',
        'esign_v2' => 1,
        'signed_sha256' => $signedHash,
        'signed_link_expires_at' => $until,
    ];
    if (is_string($srcHash) && $srcHash !== '') {
        $extra['source_in_signed'] = $srcHash;
    }
    if (!function_exists('fullmakt_mark_signed')) {
        throw new RuntimeException('Kunde inte spara PDF');
    }
    fullmakt_mark_signed($token, $doc, $pdf, $extra);
    flow_esign_meta_put($token, [
        'signed_sha256' => $signedHash,
        'signed_link_expires_at' => $until,
    ]);
}

/**
 * @param array<string, mixed> $doc
 * @return array{ok:bool,sent:int,queued:bool,mailed:bool,would_send:bool,reason:string,queue_note:string}
 */
function flow_esign_v2_deliver(array $doc): array
{
    $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($doc['token'] ?? '')) ?? '';
    if ($token !== '' && flow_esign_signers($token) === []) {
        flow_esign_signer_insert([
            'doc_token' => $token,
            'order_no' => 1,
            'name' => (string) ($doc['namn'] ?? ''),
            'email' => (string) ($doc['epost'] ?? ''),
            'role' => 'signer',
            'status' => 'draft',
        ]);
    }
    flow_esign_ensure_default_fields($doc);

    return flow_esign_invite_current($doc, false);
}

/**
 * @param array<string, mixed> $doc
 * @return array{ok:bool,sent:int,queued:bool,mailed:bool,would_send:bool,reason:string,queue_note:string}
 */
function flow_esign_invite_current(array $doc, bool $onlyUnsent): array
{
    $empty = [
        'ok' => false,
        'sent' => 0,
        'queued' => false,
        'mailed' => false,
        'would_send' => false,
        'reason' => 'mejl',
        'queue_note' => '',
    ];
    $token = (string) ($doc['token'] ?? '');
    $signers = flow_esign_signers($token);
    $order = flow_esign_current_order($signers);
    if ($order === null) {
        $empty['ok'] = true;
        $empty['reason'] = '';

        return $empty;
    }
    $mailFile = __DIR__ . '/esign_mail.php';
    if (is_file($mailFile)) {
        require_once $mailFile;
    }
    if (function_exists('flow_esign_ensure_mailer')) {
        flow_esign_ensure_mailer();
    } elseif (function_exists('flow_esign_mailer')) {
        flow_esign_mailer();
    }
    $sent = 0;
    $queued = 0;
    $fail = 0;
    $note = '';
    $queueId = '';
    $lastError = '';
    foreach ($signers as $signer) {
        $role = (string) ($signer['role'] ?? 'signer');
        $ord = (int) ($signer['order_no'] ?? 1);
        if ($role === 'viewer') {
            if ($ord > $order) {
                continue;
            }
        } elseif ($ord !== $order) {
            continue;
        }
        $status = strtolower((string) ($signer['status'] ?? ''));
        if ($status === 'signed' || $status === 'declined') {
            continue;
        }
        if ($onlyUnsent && trim((string) ($signer['sent_at'] ?? '')) !== '') {
            continue;
        }
        $result = flow_esign_invite_one($doc, $signer);
        if (!empty($result['queued']) || trim((string) ($result['path'] ?? '')) === 'queued') {
            $queued++;
            $note = flow_esign_queue_note($result);
            if ($queueId === '') {
                $queueId = trim((string) ($result['id'] ?? ''));
                if ($queueId === '' && function_exists('fullmakt_mail_last_queue_id')) {
                    $queueId = fullmakt_mail_last_queue_id();
                }
            }
            flow_esign_event($token, (int) ($signer['id'] ?? 0), 'queued', [
                'actor' => flow_esign_event_actor(),
                'detail' => trim((string) ($signer['email'] ?? '') . ' ' . $note), // adressen först, som i sent: ny adress börjar om väntan
            ]);
            continue;
        }
        if (!empty($result['ok'])) {
            $sent++;
            $again = trim((string) ($signer['sent_at'] ?? '')) !== '';
            flow_esign_signer_update((int) ($signer['id'] ?? 0), [
                'status' => 'pending',
                'sent_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $detail = (string) ($signer['email'] ?? '');
            if (!empty($result['sent_unverified'])) {
                $detail = trim($detail . ' verifieras');
                if (trim((string) ($result['ref'] ?? '')) !== '') {
                    flow_esign_sent_check_add((string) $result['ref'], $token, (int) ($signer['id'] ?? 0), (string) ($result['from'] ?? ''));
                }
            }
            flow_esign_event($token, (int) ($signer['id'] ?? 0), $again ? 'resent' : 'sent', [
                'actor' => flow_esign_event_actor(),
                'detail' => $detail,
            ]);
            continue;
        }
        $fail++;
        $lastError = trim((string) ($result['error'] ?? ''));
    }
    if ($sent === 0 && $queued === 0 && $fail === 0) {
        $empty['ok'] = true;
        $empty['reason'] = '';

        return $empty;
    }
    $reason = '';
    if ($fail > 0) {
        if (function_exists('flow_esign_mail_is_duplicate') && flow_esign_mail_is_duplicate($lastError)) {
            $reason = 'duplicate';
        } elseif ($lastError !== '') {
            $reason = $lastError;
        } else {
            $reason = 'mejl';
        }
    }

    return [
        'ok' => $fail === 0 && ($sent > 0 || $queued > 0),
        'sent' => $sent,
        'queued' => $queued > 0,
        'mailed' => $sent > 0 && $queued === 0 && $fail === 0,
        'would_send' => false,
        'reason' => $reason,
        'queue_note' => $note,
        'queue_id' => $queueId,
    ];
}

/**
 * @param list<array<string, mixed>> $signers
 */
function flow_esign_current_order(array $signers): ?int
{
    $orders = [];
    foreach ($signers as $signer) {
        if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        $status = strtolower((string) ($signer['status'] ?? ''));
        if ($status === 'signed') {
            continue;
        }
        $orders[] = max(1, (int) ($signer['order_no'] ?? 1));
    }
    if ($orders === []) {
        return null;
    }
    sort($orders);

    return $orders[0];
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_in_turn(array $doc, array $signer): bool
{
    $signers = flow_esign_signers((string) ($doc['token'] ?? ''));
    $order = flow_esign_current_order($signers);
    $own = max(1, (int) ($signer['order_no'] ?? 1));
    if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
        return $order === null || $own <= $order;
    }
    if ($order === null) {
        return false;
    }

    return $own === $order;
}

function flow_esign_waiting_page(): void
{
    http_response_code(200);
    flow_esign_status_page(
        'Väntar på att tidigare signatär signerar',
        'Väntar på att tidigare signatär signerar. Du får ett mejl när det är din tur.'
    );
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 * @return array<string, mixed>
 */
function flow_esign_invite_one(array $doc, array $signer): array
{
    $email = trim((string) ($signer['email'] ?? ''));
    $personal = (string) ($signer['token'] ?? '');
    if ($email === '' || $personal === '' || !function_exists('fullmakt_sign_url') || !function_exists('fullmakt_send_invite_result')) {
        return ['ok' => false, 'queued' => false, 'error' => 'Mejlet kunde inte skickas.'];
    }
    $one = $doc;
    $one['invite_epost'] = $email;
    $one['epost'] = $email;
    $one['invite_namn'] = (string) ($signer['name'] ?? '');
    $one['namn'] = (string) ($signer['name'] ?? '');
    if (function_exists('flow_esign_prepare_invite')) {
        $one = flow_esign_prepare_invite($one);
    }

    return fullmakt_send_invite_result($one, fullmakt_sign_url($personal));
}

/**
 * @param array<string, mixed> $result
 */
function flow_esign_queue_note(array $result): string
{
    $at = trim((string) ($result['send_at'] ?? ''));
    if ($at !== '') {
        return 'Köad. Mejlet skickas omkring ' . flow_esign_time_stockholm($at) . '.';
    }

    return 'Köad. Mejlet skickas inom några minuter.';
}

/**
 * Dokumentets sidor först utan egen signeringssida, SHA-256 på dem, sedan bevissidan (src/esign_evidence.php).
 * Går beviset inte att bygga används den gamla signeringssidan, så en signering faller aldrig på beviset.
 *
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 * @param list<array<string, mixed>> $fields
 * @param list<array<string, mixed>> $events
 */
function flow_esign_build_sealed_pdf(array $doc, array $signers, array $fields, array $events): string
{
    if (flow_esign_evidence_load()) {
        try {
            flow_ev_body_only(true);
            try {
                $body = flow_esign_build_signed_pdf($doc, $signers, $fields, $events);
            } finally {
                flow_ev_body_only(false);
            }

            return flow_ev_seal_body($body, flow_ev_collect_v2($doc, $signers, $events));
        } catch (Throwable) {
            // Faller tillbaka på den gamla signeringssidan nedan.
        }
    }

    return flow_esign_build_signed_pdf($doc, $signers, $fields, $events);
}

function flow_esign_evidence_load(): bool
{
    if (!function_exists('flow_ev_seal_body')) {
        $file = __DIR__ . '/esign_evidence.php';
        if (is_file($file)) {
            require_once $file;
        }
    }

    return function_exists('flow_ev_seal_body');
}

/**
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 * @param list<array<string, mixed>> $fields
 * @param list<array<string, mixed>> $events
 */
function flow_esign_build_signed_pdf(array $doc, array $signers, array $fields, array $events): string
{
    $token = (string) ($doc['token'] ?? '');
    $src = function_exists('fullmakt_original_pdf_path') ? fullmakt_original_pdf_path($token) : '';
    if ($src === '' || !is_readable($src)) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }
    $bytes = (string) file_get_contents($src);
    require_once __DIR__ . '/esign_pdf_normalize.php';
    if (!flow_esign_pdf_classic_xref($bytes)) {
        $norm = flow_esign_pdf_normalize($bytes, true);
        if (empty($norm['ok']) || !is_string($norm['pdf'] ?? null) || $norm['pdf'] === '') {
            throw new RuntimeException('Kunde inte stämpla PDF');
        }
        $bytes = $norm['pdf'];
    }
    $tmp = fullmakt_write_tmp($bytes, '.pdf');
    $pngs = [];
    try {
        return flow_esign_fpdi_stamp($tmp, $doc, $signers, $fields, $events, $pngs);
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (!flow_esign_pdf_error_needs_normalize($msg)) {
            throw new RuntimeException('Kunde inte stämpla PDF', 0, $e);
        }
        $norm = flow_esign_pdf_normalize($bytes, true);
        if (empty($norm['ok']) || !is_string($norm['pdf'] ?? null)) {
            throw new RuntimeException('Kunde inte stämpla PDF', 0, $e);
        }
        $retry = fullmakt_write_tmp($norm['pdf'], '.pdf');
        try {
            return flow_esign_fpdi_stamp($retry, $doc, $signers, $fields, $events, $pngs);
        } finally {
            @unlink($retry);
        }
    } finally {
        @unlink($tmp);
        foreach ($pngs as $png) {
            if (is_string($png) && is_file($png)) {
                @unlink($png);
            }
        }
    }
}

function flow_esign_pdf_error_needs_normalize(string $msg): bool
{
    $msg = strtolower($msg);
    foreach (['compression', 'cross-reference', 'cross reference', 'xref', 'object stream', 'startxref'] as $needle) {
        if (str_contains($msg, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 * @param list<array<string, mixed>> $fields
 * @param list<array<string, mixed>> $events
 * @param list<string> $pngs
 */
function flow_esign_fpdi_stamp(string $src, array $doc, array $signers, array $fields, array $events, array &$pngs): string
{
    $root = defined('FULLMAKT_ROOT') ? FULLMAKT_ROOT : dirname(__DIR__) . '/fullmakt';
    require_once $root . '/vendor/fpdf/fpdf.php';
    require_once $root . '/vendor/fpdi/autoload.php';
    $pdf = new \setasign\Fpdi\Fpdi('P', 'mm', 'A4');
    $pdf->SetAutoPageBreak(false);
    $pdf->SetCompression(true);
    $pageCount = $pdf->setSourceFile($src);
    if ($pageCount < 1) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }
    $byPage = [];
    foreach ($fields as $field) {
        $byPage[(int) ($field['page'] ?? 1)][] = $field;
    }
    $byId = [];
    foreach ($signers as $signer) {
        $byId[(int) ($signer['id'] ?? 0)] = $signer;
    }
    for ($i = 1; $i <= $pageCount; $i++) {
        $tpl = $pdf->importPage($i);
        $size = $pdf->getTemplateSize($tpl);
        $orientation = ($size['width'] > $size['height']) ? 'L' : 'P';
        $pdf->AddPage($orientation, [$size['width'], $size['height']]);
        $pdf->useTemplate($tpl);
        foreach ($byPage[$i] ?? [] as $field) {
            flow_esign_stamp_field($pdf, $field, $byId[(int) ($field['signer_id'] ?? 0)] ?? [], (float) $size['width'], (float) $size['height'], $pngs);
        }
    }
    flow_esign_stamp_certificate($pdf, $doc, $signers, $events);
    $out = $pdf->Output('S');
    if (!is_string($out) || strncmp($out, '%PDF-', 5) !== 0) {
        throw new RuntimeException('Kunde inte stämpla PDF');
    }

    return $out;
}

/**
 * @param array<string, mixed> $field
 * @param array<string, mixed> $signer
 * @param list<string> $pngs
 */
function flow_esign_stamp_field(\setasign\Fpdi\Fpdi $pdf, array $field, array $signer, float $pageW, float $pageH, array &$pngs): void
{
    $mm = flow_esign_box_mm($field, $pageW, $pageH);
    $type = (string) ($field['type'] ?? 'text');
    if ($type === 'signature') {
        $id = (int) ($signer['id'] ?? $field['signer_id'] ?? 0);
        $path = flow_esign_sign_png_path($id);
        if (!is_file($path)) {
            return;
        }
        $raw = (string) file_get_contents($path);
        $box = $mm;
        if (function_exists('fullmakt_signature_transparent') && function_exists('fullmakt_trim_signature_png') && function_exists('fullmakt_fit_sig_box')) {
            $raw = fullmakt_trim_signature_png(fullmakt_signature_transparent($raw));
            $box = fullmakt_fit_sig_box($raw, $mm);
        }
        $tmp = fullmakt_write_tmp($raw, '.png');
        $pngs[] = $tmp;
        $pdf->Image($tmp, $box['x'], $box['y'], $box['w'], $box['h'], 'PNG');

        return;
    }
    $text = '';
    if ($type === 'name') {
        $text = (string) ($signer['name'] ?? $field['value'] ?? '');
    } elseif ($type === 'date') {
        $text = flow_esign_time_stockholm((string) ($signer['signed_at'] ?? ''));
        if ($text === '') {
            $text = flow_esign_time_stockholm(gmdate('Y-m-d\TH:i:s\Z'));
        }
    } elseif ($type === 'checkbox') {
        $pdf->Rect($mm['x'], $mm['y'], min($mm['h'], 6), min($mm['h'], 6));
        $on = in_array(strtolower(trim((string) ($field['value'] ?? ''))), ['1', 'ja', 'on', 'x'], true);
        if ($on) {
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->SetXY($mm['x'], $mm['y']);
            $pdf->Cell(min($mm['h'], 6), min($mm['h'], 6), 'X', 0, 0, 'C');
        }

        return;
    } else {
        $text = (string) ($field['value'] ?? '');
    }
    if ($text === '') {
        return;
    }
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->SetXY($mm['x'], $mm['y']);
    $pdf->Cell($mm['w'], max(3.2, $mm['h']), flow_esign_latin($text), 0, 0, 'L');
}

/**
 * @param array<string, mixed> $field
 * @return array{x:float,y:float,w:float,h:float}
 */
function flow_esign_box_mm(array $field, float $pageW, float $pageH): array
{
    $x = (float) ($field['x'] ?? 0);
    $y = (float) ($field['y'] ?? 0);
    $w = (float) ($field['w'] ?? 0);
    $h = (float) ($field['h'] ?? 0);
    if ((string) ($field['unit'] ?? 'pct') === 'pt') {
        $k = 25.4 / 72;

        return [
            'x' => $x * $k,
            'y' => $y * $k,
            'w' => max(2.0, $w * $k),
            'h' => max(2.0, $h * $k),
        ];
    }

    return [
        'x' => $x / 100 * $pageW,
        'y' => $y / 100 * $pageH,
        'w' => max(4.0, $w / 100 * $pageW),
        'h' => max(3.0, $h / 100 * $pageH),
    ];
}

/**
 * @param array<string, mixed> $doc
 * @param list<array<string, mixed>> $signers
 * @param list<array<string, mixed>> $events
 */
function flow_esign_stamp_certificate(\setasign\Fpdi\Fpdi $pdf, array $doc, array $signers, array $events): void
{
    if (function_exists('flow_ev_body_only') && flow_ev_body_only()) {
        return;
    }
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage('P', 'A4');
    $pdf->SetMargins(16, 16);
    $pdf->SetXY(16, 16);
    $pdf->SetFont('Helvetica', 'B', 16);
    $pdf->Cell(0, 8, flow_esign_latin('Signeringsintyg'), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Ln(2);
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    $pdf->MultiCell(0, 5, flow_esign_latin('Dokument: ' . $title));
    $pdf->MultiCell(0, 5, flow_esign_latin('Dokument-id: ' . flow_esign_certificate_doc_id($doc)));
    $upload = trim((string) ($doc['upload_sha256'] ?? ''));
    $norm = trim((string) ($doc['normalized_sha256'] ?? ''));
    $meta = flow_esign_meta_get((string) ($doc['token'] ?? ''));
    if ($upload === '') {
        $upload = trim((string) ($meta['upload_sha256'] ?? ''));
    }
    if ($norm === '') {
        $norm = trim((string) ($meta['normalized_sha256'] ?? ''));
    }
    if ($upload !== '') {
        $pdf->MultiCell(0, 5, flow_esign_latin('SHA-256 uppladdad fil: ' . $upload));
    }
    if ($norm !== '' && $norm !== $upload) {
        $pdf->MultiCell(0, 5, flow_esign_latin('SHA-256 fil som signerades: ' . $norm));
    }
    $pdf->Ln(2);
    $pdf->SetFont('Helvetica', 'B', 12);
    $pdf->Cell(0, 6, flow_esign_latin('Signatärer'), 0, 1);
    $pdf->SetFont('Helvetica', '', 9);
    foreach ($signers as $signer) {
        if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        $ua = (string) ($signer['ua'] ?? '');
        if (strlen($ua) > 180) {
            $ua = substr($ua, 0, 180);
        }
        $lines = [
            'Namn: ' . (string) ($signer['name'] ?? ''),
            'E-post: ' . (string) ($signer['email'] ?? ''),
            'Ordning: ' . (string) ($signer['order_no'] ?? ''),
            'Sätt: ' . flow_esign_method_label((string) ($signer['method'] ?? '')),
            'Samtycke: ' . (string) ($signer['consent_text'] ?? ''),
            'IP: ' . (string) ($signer['ip'] ?? ''),
            'Webbläsare: ' . $ua,
            'Tid: ' . flow_esign_time_stockholm((string) ($signer['signed_at'] ?? '')),
        ];
        foreach ($lines as $line) {
            $pdf->MultiCell(0, 4.4, flow_esign_latin($line));
        }
        $pdf->Ln(1);
    }
    $pdf->Ln(1);
    $pdf->SetFont('Helvetica', 'B', 12);
    $pdf->Cell(0, 6, flow_esign_latin('Händelser'), 0, 1);
    $pdf->SetFont('Helvetica', '', 8);
    foreach ($events as $event) {
        if ((string) ($event['event'] ?? '') === 'device') {
            continue;
        }
        $when = flow_esign_time_stockholm((string) ($event['at'] ?? ''));
        $label = flow_esign_event_label((string) ($event['event'] ?? ''));
        $who = (string) ($event['actor'] ?? '');
        $ip = (string) ($event['ip'] ?? '');
        $line = trim($when . '  ' . $label . '  ' . $who . ($ip !== '' ? '  ' . $ip : ''));
        $pdf->MultiCell(0, 4, flow_esign_latin($line));
    }
    $pdf->Ln(3);
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->MultiCell(0, 4.6, flow_esign_latin('SHA-256 av den färdiga filen lagras i systemet och visas i appen. En fil kan inte innehålla sin egen kontrollsumma.'));
}

/**
 * Samma 24 tecken som adminlistan. Den publika signeringssidan laddar
 * inte src/esign.php och inte src/fullmakt_signed.php, så intyget måste
 * kunna räkna id:t själv.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_certificate_doc_id(array $doc): string
{
    if (function_exists('flow_esign_public_id')) {
        $id = flow_esign_public_id($doc);
        if ($id !== '') {
            return $id;
        }
    }
    $token = (string) ($doc['token'] ?? '');
    if ($token === '') {
        return '';
    }
    if (function_exists('flow_fullmakt_signed_public_id')) {
        return flow_fullmakt_signed_public_id($token);
    }

    return substr(hash('sha256', 'flow-signed-v1:' . $token), 0, 24);
}

function flow_esign_latin(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $out = iconv('UTF-8', 'ISO-8859-1//IGNORE', $text);

    return is_string($out) ? $out : preg_replace('/[^\x20-\x7E\n]/', '?', $text) ?? '';
}

function flow_esign_sign_png_path(int $signerId): string
{
    $root = defined('FULLMAKT_DATA') ? FULLMAKT_DATA : sys_get_temp_dir();
    $dir = $root . '/signs';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return $dir . '/' . $signerId . '.png';
    }

    return $dir . '/' . $signerId . '.png';
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signed_download(array $doc, array $signer): void
{
    if (flow_esign_signed_link_expired($doc)) {
        flow_esign_expired_page($doc);
        return;
    }
    $token = (string) ($doc['token'] ?? '');
    $path = function_exists('fullmakt_signed_pdf_path') ? fullmakt_signed_pdf_path($token) : '';
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        flow_esign_public_message('Dokumentet är signerat. Be oss skicka filen om du behöver en kopia.');
        return;
    }
    flow_esign_event($token, (int) ($signer['id'] ?? 0), 'downloaded', [
        'actor' => 'signer',
        'detail' => 'signerlank',
    ]);
    if (function_exists('fullmakt_security_headers')) {
        fullmakt_security_headers();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="dokument.pdf"');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex');
    header('Cache-Control: private, no-store');
    $size = filesize($path);
    if (is_int($size) && $size >= 0) {
        header('Content-Length: ' . (string) $size);
    }
    readfile($path);
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_expired_page(array $doc): void
{
    http_response_code(410);
    $lines = flow_esign_contact_lines($doc);
    if (!function_exists('fullmakt_layout_start')) {
        header('Content-Type: text/plain; charset=utf-8');
        echo "Länken har gått ut, kontakta oss\n" . implode("\n", $lines) . "\n";
        flow_esign_exit();
    }
    fullmakt_layout_start('Länken har gått ut');
    echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p><h1>Länken har gått ut, kontakta oss</h1></header>';
    echo '<section class="card"><p class="lead">Den signerade filen kan inte längre hämtas via den här länken.</p><p>';
    foreach ($lines as $line) {
        echo e($line) . '<br>';
    }
    echo '</p></section>';
    fullmakt_layout_end();
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 * @return list<string>
 */
function flow_esign_contact_lines(array $doc): array
{
    $company = strtolower(trim((string) ($doc['company'] ?? '')));
    if ($company === '') {
        $meta = flow_esign_meta_get((string) ($doc['token'] ?? ''));
        $company = strtolower(trim((string) ($meta['company'] ?? '')));
    }
    $hook = flow_esign_ext('contact_lines');
    if ($hook !== null) {
        return $hook($company);
    }
    // Kund utan krok: det egna (första) bolagets namn, telefon och mejl. Tomma rader visas inte.
    $first = (string) (array_key_first(flow_company_catalog()) ?? '');
    $lines = [flow_company_name($first)];
    if ($first !== '') {
        $lines[] = flow_company_field($first, 'phone');
    }
    $lines[] = flow_company_contact_email($first);

    return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
}

function flow_esign_status_page(string $title, string $lead): void
{
    if (!function_exists('fullmakt_layout_start')) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $title . "\n" . $lead . "\n";
        flow_esign_exit();
    }
    fullmakt_layout_start($title, 'esign-sign');
    echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p>';
    echo '<h1>' . e($title) . '</h1></header>';
    echo '<section class="card"><p class="lead">' . e($lead) . '</p></section>';
    fullmakt_layout_end();
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_thanks_page(array $doc, array $signer, bool $complete): void
{
    $title = $complete ? 'Tack! Dokumentet är signerat' : 'Tack! Du har signerat';
    $lead = $complete
        ? 'Alla har signerat. Du kan ladda ner den signerade PDF:en.'
        : 'Vi meddelar när alla har signerat.';
    $href = '';
    if ($complete && function_exists('fullmakt_web_base')) {
        $personal = (string) ($signer['token'] ?? '');
        if ($personal !== '' && !flow_esign_signed_link_expired($doc)) {
            $href = fullmakt_web_base() . '/pdf.php?token=' . rawurlencode($personal);
        }
    }
    if (!function_exists('fullmakt_layout_start')) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $title . "\n" . $lead . "\n";
        flow_esign_exit();
    }
    fullmakt_layout_start($title, 'esign-sign');
    flow_esign_sign_css();
    echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p>';
    echo '<h1>' . e($title) . '</h1></header>';
    echo '<section class="card"><p class="lead">' . e($lead) . '</p>';
    if ($href !== '') {
        echo '<p><a class="primary esign-download" href="' . e($href) . '">Ladda ner signerad PDF</a></p>';
    }
    echo '</section>';
    fullmakt_layout_end();
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_otp(array $doc, array $signer, string $action): void
{
    $file = __DIR__ . '/esign_otp.php';
    if (is_file($file)) {
        require_once $file;
    }
    if ($action === 'otp_send') {
        $result = function_exists('flow_esign_otp_send')
            ? flow_esign_otp_send($signer)
            : ['ok' => false, 'error' => 'SMS-kod är inte aktiverad ännu.'];
        flow_esign_signer_form($doc, $signer, !empty($result['ok']) ? '' : (string) ($result['error'] ?? ''), !empty($result['ok']) ? 'Koden är skickad till din telefon.' : '');
        return;
    }
    $result = function_exists('flow_esign_otp_verify_result')
        ? flow_esign_otp_verify_result($signer, (string) ($_POST['otp_code'] ?? ''))
        : ['ok' => false, 'error' => 'Koden stämmer inte.'];
    if (empty($result['ok'])) {
        flow_esign_signer_form($doc, $signer, (string) ($result['error'] ?? 'Koden stämmer inte.'));
        return;
    }
    $fresh = flow_esign_signer_by_id((int) ($signer['id'] ?? 0));
    flow_esign_signer_form($doc, is_array($fresh) ? $fresh : $signer, '', 'Koden stämmer. Du kan signera nu.');
}

function flow_esign_sign_css(): void
{
    $href = function_exists('fullmakt_web_base') ? fullmakt_web_base() . '/assets/esign-sign.css' : 'assets/esign-sign.css';
    $file = dirname(__DIR__) . '/fullmakt/assets/esign-sign.css';
    if (is_file($file)) {
        $href .= '?v=' . (string) filemtime($file);
    }
    echo '<link rel="stylesheet" href="' . e($href) . '">';
}

function flow_esign_public_message(string $text): void
{
    if (!function_exists('fullmakt_layout_start')) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $text . "\n";
        flow_esign_exit();
    }
    fullmakt_layout_start('E-signering');
    echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p><h1>E-signering</h1></header>';
    echo '<section class="card"><p class="lead">' . e($text) . '</p></section>';
    fullmakt_layout_end();
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_viewer_page(array $doc, array $signer): void
{
    if (!function_exists('fullmakt_is_staff_viewer') || !fullmakt_is_staff_viewer($doc, (string) ($signer['email'] ?? ''))) {
        flow_esign_event_once((string) ($doc['token'] ?? ''), (int) ($signer['id'] ?? 0), 'viewed', ['actor' => 'signer']);
    }
    $src = function_exists('fullmakt_web_base') ? fullmakt_web_base() . '/fil.php?token=' . rawurlencode((string) ($signer['token'] ?? '')) : '';
    fullmakt_layout_start((string) ($doc['title'] ?? 'Dokument'));
    echo '<header class="brand"><h1>' . e((string) ($doc['title'] ?? 'Dokument')) . '</h1>';
    echo '<p class="lead">Du är med som läsare och behöver inte signera.</p></header>';
    if ($src !== '') {
        echo '<section class="card"><iframe title="Dokument" src="' . e($src) . '" style="width:100%;height:70vh;border:0"></iframe></section>';
    }
    fullmakt_layout_end();
    flow_esign_exit();
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_signer_form(array $doc, array $signer, string $error, string $note = ''): void
{
    $nonce = flow_esign_nonce_issue((string) ($doc['token'] ?? ''), (string) ($signer['token'] ?? ''));
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    $button = trim((string) ($doc['button'] ?? 'Signera dokumentet'));
    $base = function_exists('fullmakt_web_base') ? fullmakt_web_base() : '';
    $fileUrl = $base . '/fil.php?token=' . rawurlencode((string) ($signer['token'] ?? ''));
    $needsOtp = !empty($signer['require_otp']) && trim((string) ($signer['otp_verified_at'] ?? '')) === '';
    fullmakt_layout_start($title !== '' ? $title : 'Dokument', 'is-overlay esign-sign');
    flow_esign_sign_css();
    echo '<header class="brand"><p class="brand-kicker">' . e(flow_esign_brand_kicker()) . '</p>';
    echo '<h1>' . e($title !== '' ? $title : 'Dokument') . '</h1>';
    echo '<p class="lead">' . e((string) ($doc['lead'] ?? 'Kontrollera dokumentet och signera.')) . '</p></header>';
    if ($error !== '') {
        echo '<p class="banner" role="alert">' . e($error) . '</p>';
    }
    if ($note !== '') {
        echo '<p class="banner" role="status">' . e($note) . '</p>';
    }
    echo '<section class="card esign-doc-card"><h2>Dokument</h2>';
    echo '<div class="esign-doc-pages" data-pdf="' . e($fileUrl) . '"></div>';
    echo '<figure class="preview preview-pdf"><iframe title="Dokument att signera" src="' . e($fileUrl) . '"></iframe></figure>';
    echo '<p class="help"><a href="' . e($fileUrl) . '">Öppna PDF</a></p></section>';
    if ($needsOtp) {
        $phone = trim((string) ($signer['phone'] ?? ''));
        $masked = $phone;
        if (strlen($phone) > 4) {
            $masked = str_repeat('·', max(0, strlen($phone) - 4)) . substr($phone, -4);
        }
        echo '<form class="card form" method="post" action="">';
        echo '<input type="hidden" name="esign_nonce" value="' . e($nonce) . '">';
        echo '<input type="hidden" name="esign_action" value="otp_send">';
        echo '<h2>SMS-kod</h2><p class="help">En kod skickas till ' . e($masked !== '' ? $masked : 'ditt nummer') . '. Den gäller i 10 minuter.</p>';
        echo '<button type="submit" class="primary">Skicka kod</button></form>';
        echo '<form class="card form" method="post" action="">';
        echo '<input type="hidden" name="esign_nonce" value="' . e($nonce) . '">';
        echo '<input type="hidden" name="esign_action" value="otp_verify">';
        echo '<label for="esign-otp">Kod<input id="esign-otp" name="otp_code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required></label>';
        echo '<button type="submit" class="primary">Bekräfta kod</button></form>';
    }
    $sid = (int) ($signer['id'] ?? 0);
    $extra = '';
    $auto = '';
    foreach (flow_esign_fields((string) ($doc['token'] ?? '')) as $field) {
        if ((int) ($field['signer_id'] ?? 0) !== $sid) {
            continue;
        }
        $type = (string) ($field['type'] ?? '');
        $fid = (int) ($field['id'] ?? 0);
        $required = !empty($field['required']);
        // Etiketten är fritext från utkastets ägare: alltid e() vid utskrift, aldrig rått.
        $label = trim((string) ($field['label'] ?? ''));
        if ($type === 'name') {
            $shown = trim((string) ($signer['name'] ?? ''));
            $auto .= '<p class="esign-auto"><span>' . e($label !== '' ? $label : 'Namn') . '</span> ' . e($shown !== '' ? $shown : 'fylls i från din underskrift') . '</p>';
        } elseif ($type === 'date') {
            $auto .= '<p class="esign-auto"><span>' . e($label !== '' ? $label : 'Datum') . '</span> ' . e(flow_esign_clock()->format('Y-m-d')) . '</p>';
        } elseif ($type === 'text') {
            $extra .= '<label for="field-' . $fid . '">' . e($label !== '' ? $label : 'Text') . ($required ? ' (obligatoriskt)' : '') . '<input id="field-' . $fid . '" name="field_' . $fid . '" type="text" maxlength="500" value="' . e((string) ($field['value'] ?? '')) . '"' . ($required ? ' required' : '') . '></label>';
        } elseif ($type === 'checkbox') {
            // Ett förifyllt läge visas som ikryssat. Signeraren kan ändra det, och det som postas är det som stämplas.
            $on = in_array(strtolower(trim((string) ($field['value'] ?? ''))), ['1', 'ja', 'on', 'x'], true);
            $extra .= '<label class="esign-check" for="field-' . $fid . '"><input id="field-' . $fid . '" name="field_' . $fid . '" type="checkbox" value="1"' . ($on ? ' checked' : '') . ($required ? ' required' : '') . '> ' . e($label !== '' ? $label : 'Kryssruta') . ($required ? ' (obligatoriskt)' : '') . '</label>';
        }
    }
    if (!$needsOtp) {
        echo '<form class="card form" id="sign-form" method="post" action="" novalidate>';
        echo '<input type="hidden" name="esign_nonce" value="' . e($nonce) . '">';
        echo '<input type="hidden" name="esign_action" value="sign">';
        if ($auto !== '') {
            echo $auto;
        }
        if ($extra !== '') {
            echo '<h2>Dina fält</h2>' . $extra;
        }
        echo '<h2>Jag godkänner</h2>';
        echo '<label class="esign-consent" for="esign-consent"><input id="esign-consent" name="esign_consent" type="checkbox" value="1" required> ' . e(flow_esign_consent_text()) . '</label>';
        echo function_exists('fullmakt_sign_chooser_html') ? fullmakt_sign_chooser_html($button !== '' ? $button : 'Signera dokumentet', $base) : '';
        echo '</form>';
    }
    echo '<form class="card form esign-decline" method="post" action="">';
    echo '<input type="hidden" name="esign_nonce" value="' . e($nonce) . '">';
    echo '<input type="hidden" name="esign_action" value="decline">';
    echo '<h2>Avböj</h2><label for="decline-reason">Orsak, valfritt<input id="decline-reason" name="decline_reason" type="text" maxlength="300"></label>';
    echo '<button type="submit">Avböj</button></form>';
    $pdfJs = flow_esign_app_asset('assets/vendor/pdfjs/pdf.min.js');
    $worker = flow_esign_app_asset('assets/vendor/pdfjs/pdf.worker.min.js');
    $signJs = $base . '/assets/esign-sign.js';
    echo '<script>window.FLOW_ESIGN_PDFJS=' . json_encode($pdfJs, JSON_UNESCAPED_SLASHES) . ';window.FLOW_ESIGN_WORKER=' . json_encode($worker, JSON_UNESCAPED_SLASHES) . ';</script>';
    echo '<script src="' . e($signJs) . '" defer></script>';
    fullmakt_layout_end('app.js');
    flow_esign_exit();
}

function flow_esign_app_asset(string $path): string
{
    $base = function_exists('fullmakt_web_base') ? fullmakt_web_base() : '';
    if (str_ends_with($base, '/fullmakt')) {
        $base = substr($base, 0, -strlen('/fullmakt'));
    }

    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function flow_esign_beacon(string $token, string $ev): bool
{
    $signer = flow_esign_signer_by_token($token);
    if (!is_array($signer)) {
        return false;
    }
    $docToken = (string) ($signer['doc_token'] ?? '');
    $doc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($docToken) : null;
    if (!is_array($doc) || !flow_esign_is_v2($doc)) {
        return false;
    }
    if (function_exists('fullmakt_is_staff_viewer') && fullmakt_is_staff_viewer($doc, (string) ($signer['email'] ?? ''))) {
        return false;
    }
    $id = (int) ($signer['id'] ?? 0);
    $ev = strtolower(trim($ev));
    $now = gmdate('Y-m-d\TH:i:s\Z');
    if ($ev === '' || $ev === 'opened') {
        flow_esign_event_once($docToken, $id, 'opened', ['actor' => 'signer']);
        if (trim((string) ($signer['opened_at'] ?? '')) === '') {
            flow_esign_signer_update($id, ['opened_at' => $now]);
        }
    }
    if ($ev === '' || $ev === 'viewed') {
        flow_esign_event_once($docToken, $id, 'viewed', ['actor' => 'signer']);
        flow_esign_signer_update($id, ['viewed_at' => $now]);
    }
    if (trim((string) ($doc['viewed_at'] ?? '')) === '' && strtolower((string) ($doc['status'] ?? '')) !== 'signed' && function_exists('fullmakt_save_pending')) {
        $doc['viewed_at'] = function_exists('fullmakt_status_now')
            ? fullmakt_status_now()->format(DateTimeInterface::ATOM)
            : $now;
        try {
            fullmakt_save_pending($doc);
        } catch (Throwable) {
        }
    }

    return true;
}

function flow_esign_serve_original_for_signer(string $token): bool
{
    $signer = flow_esign_signer_by_token($token);
    if (!is_array($signer)) {
        return false;
    }
    $doc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc((string) ($signer['doc_token'] ?? '')) : null;
    if (!is_array($doc) || !flow_esign_is_v2($doc)) {
        return false;
    }
    if (strtolower((string) ($doc['status'] ?? '')) === 'signed') {
        return false;
    }
    if (function_exists('fullmakt_customer_block') && fullmakt_customer_block($doc) !== '') {
        return false;
    }
    $path = function_exists('fullmakt_original_pdf_path') ? fullmakt_original_pdf_path((string) ($doc['token'] ?? '')) : '';
    if ($path === '' || !is_file($path)) {
        return false;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="dokument.pdf"');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex');
    header('X-Frame-Options: SAMEORIGIN');
    readfile($path);

    return true;
}

function flow_esign_serve_signed_for_signer(string $token): bool
{
    $signer = flow_esign_signer_by_token($token);
    if (!is_array($signer)) {
        return false;
    }
    $doc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc((string) ($signer['doc_token'] ?? '')) : null;
    if (!is_array($doc) || !flow_esign_is_v2($doc) || strtolower((string) ($doc['status'] ?? '')) !== 'signed') {
        return false;
    }
    flow_esign_signed_download($doc, $signer);

    return true;
}
