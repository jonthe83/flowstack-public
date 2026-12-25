<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/esign_store.php';
require_once __DIR__ . '/esign_events.php';

function flow_esign_otp_available(): bool
{
    return is_file(__DIR__ . '/sms.php');
}

function flow_esign_otp_last_error(?string $set = null): string
{
    static $error = '';
    if ($set !== null) {
        $error = $set;
    }

    return $error;
}

/**
 * SMS-kod får bara gå när det är signatärens tur. Annars nekas anropet
 * innan någon kod skapas och innan transporten anropas.
 *
 * @param array<string, mixed> $signer
 */
function flow_esign_otp_turn_open(array $signer): bool
{
    $docToken = trim((string) ($signer['doc_token'] ?? ''));
    if ($docToken === '') {
        return false;
    }
    if (!function_exists('flow_esign_signer_in_turn')) {
        $file = __DIR__ . '/esign_sign.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (!function_exists('flow_esign_signer_in_turn') || !function_exists('fullmakt_load_doc')) {
        return false;
    }
    $doc = fullmakt_load_doc($docToken);
    if (!is_array($doc)) {
        return false;
    }

    return flow_esign_signer_in_turn($doc, $signer);
}

/**
 * @param array<string, mixed> $signer
 * @return array{ok:bool,error:string}
 */
function flow_esign_otp_send(array $signer): array
{
    flow_esign_otp_last_error('');
    $docToken = trim((string) ($signer['doc_token'] ?? ''));
    if ($docToken !== '' && function_exists('fullmakt_customer_send_blocked') && fullmakt_customer_send_blocked(['token' => $docToken])) {
        $error = 'Utskick till kunden är avstängt för det här dokumentet.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    if (!flow_esign_otp_turn_open($signer)) {
        $error = 'Väntar på att tidigare signatär signerar. Du får ett mejl när det är din tur.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    if (!flow_esign_otp_available()) {
        return ['ok' => false, 'error' => 'SMS-kod är inte aktiverad ännu.'];
    }
    $phone = trim((string) ($signer['phone'] ?? ''));
    $id = (int) ($signer['id'] ?? 0);
    if ($id < 1 || $phone === '') {
        return ['ok' => false, 'error' => 'Telefonnummer saknas för SMS-koden.'];
    }
    if (empty($signer['require_otp'])) {
        return ['ok' => false, 'error' => 'SMS-kod krävs inte för den här signatären.'];
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Koden kunde inte skickas just nu.'];
    }
    flow_esign_store_ensure($pdo);
    $existing = flow_esign_otp_row($id);
    if (is_array($existing)) {
        $sentAt = strtotime((string) ($existing['sent_at'] ?? ''));
        if ($sentAt !== false && (flow_esign_clock()->getTimestamp() - $sentAt) < 60) {
            return ['ok' => false, 'error' => 'Vänta en minut innan du begär en ny kod.'];
        }
    }
    $code = (string) random_int(100000, 999999);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        return ['ok' => false, 'error' => 'Koden kunde inte skickas just nu.'];
    }
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $until = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
    if (isset($GLOBALS['_FLOW_ESIGN_NOW']) && (is_int($GLOBALS['_FLOW_ESIGN_NOW']) || (is_string($GLOBALS['_FLOW_ESIGN_NOW']) && ctype_digit((string) $GLOBALS['_FLOW_ESIGN_NOW'])))) {
        $base = (int) $GLOBALS['_FLOW_ESIGN_NOW'];
        $now = gmdate('Y-m-d\TH:i:s\Z', $base);
        $until = gmdate('Y-m-d\TH:i:s\Z', $base + 600);
    }
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_otp');
        $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND signer_id = ?';
        $pdo->prepare($tenantSql)->execute([flow_tenant_param(), $id]);
        $tenantSql = 'INSERT INTO ' . $table . ' (tenant_id, signer_id, code_hash, expires_at, attempts, sent_at) VALUES (' . flow_tenant_sql_id() . ',?,?,?,?,?)';
        $pdo->prepare($tenantSql)
            ->execute([$id, $hash, $until, 0, $now]);
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Koden kunde inte skickas just nu.'];
    }
    if (!function_exists('flow_sms_send')) {
        require_once __DIR__ . '/sms.php';
    }
    $text = 'Din kod för att signera dokumentet är ' . $code . '. Den gäller i 10 minuter.';
    $company = null;
    try {
        $sent = flow_sms_send($phone, $text, $company, null, [
            'sms_purpose' => 'esign_otp',
            'guard_mode' => 'manual',
            'guard_template' => 'esign',
            'guard_via' => 'esign',
        ]);
    } catch (Throwable) {
        $sent = ['ok' => false];
    }
    if (empty($sent['ok'])) {
        try {
            $pdo->prepare('DELETE FROM ' . flow_esign_sql_ident($pdo, 'esign_otp') . ' WHERE tenant_id = ? AND signer_id = ?')->execute([flow_tenant_param(), $id]);
        } catch (Throwable) {
        }
        $error = trim((string) ($sent['error'] ?? ''));

        return ['ok' => false, 'error' => function_exists('flow_demo_open_cap_refused') && flow_demo_open_cap_refused($error) ? $error : 'Koden kunde inte skickas just nu.'];
    }
    flow_esign_event((string) ($signer['doc_token'] ?? ''), $id, 'otp_sent', [
        'actor' => 'system',
        'method' => 'otp',
        'detail' => 'sms',
    ]);

    return ['ok' => true, 'error' => ''];
}

/**
 * @param array<string, mixed> $signer
 * @return array{ok:bool,error:string}
 */
function flow_esign_otp_verify_result(array $signer, string $code): array
{
    flow_esign_otp_last_error('');
    $id = (int) ($signer['id'] ?? 0);
    $code = preg_replace('/\D+/', '', $code) ?? '';
    if ($id < 1 || strlen($code) !== 6) {
        $error = 'Koden ska vara sex siffror.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    $row = flow_esign_otp_row($id);
    if (!is_array($row)) {
        $error = 'Begär en kod först.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    if ((int) ($row['attempts'] ?? 0) >= 5) {
        $error = 'För många försök. Begär en ny kod.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    $exp = strtotime((string) ($row['expires_at'] ?? ''));
    $now = flow_esign_clock()->getTimestamp();
    if ($exp === false || $now > $exp) {
        $error = 'Koden har gått ut. Begär en ny.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    // Räkna försöket före gissningen, atomiskt: samtidiga anrop kan inte passera taket.
    if (!flow_esign_otp_take_attempt($id)) {
        $error = 'För många försök. Begär en ny kod.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    $hash = (string) ($row['code_hash'] ?? '');
    if ($hash === '' || !password_verify($code, $hash)) {
        $error = ((int) ($row['attempts'] ?? 0) + 1) >= 5
            ? 'För många försök. Begär en ny kod.'
            : 'Koden stämmer inte.';
        flow_esign_otp_last_error($error);

        return ['ok' => false, 'error' => $error];
    }
    $stamp = gmdate('Y-m-d\TH:i:s\Z', $now);
    flow_esign_signer_update($id, ['otp_verified_at' => $stamp]);
    flow_esign_event((string) ($signer['doc_token'] ?? ''), $id, 'otp_verified', [
        'actor' => 'signer',
        'method' => 'otp',
        'detail' => 'sms',
    ]);
    try {
        $pdo = flow_esign_store_pdo();
        if ($pdo instanceof PDO) {
            $pdo->prepare('DELETE FROM ' . flow_esign_sql_ident($pdo, 'esign_otp') . ' WHERE tenant_id = ? AND signer_id = ?')->execute([flow_tenant_param(), $id]);
        }
    } catch (Throwable) {
    }

    return ['ok' => true, 'error' => ''];
}

/**
 * @return array<string, mixed>|null
 */
function flow_esign_otp_row(int $signerId): ?array
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO || $signerId < 1) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM ' . flow_esign_sql_ident($pdo, 'esign_otp') . ' WHERE tenant_id = ? AND signer_id = ?');
        $stmt->execute([flow_tenant_param(), $signerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

function flow_esign_otp_take_attempt(int $signerId): bool
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $stmt = $pdo->prepare('UPDATE ' . flow_esign_sql_ident($pdo, 'esign_otp') . ' SET attempts = attempts + 1 WHERE tenant_id = ? AND signer_id = ? AND attempts < 5');
        $stmt->execute([flow_tenant_param(), $signerId]);

        return $stmt->rowCount() === 1;
    } catch (Throwable) {
        return false;
    }
}

function flow_esign_otp_bump_attempts(int $signerId): void
{
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        $pdo->prepare('UPDATE ' . flow_esign_sql_ident($pdo, 'esign_otp') . ' SET attempts = attempts + 1 WHERE tenant_id = ? AND signer_id = ?')
            ->execute([flow_tenant_param(), $signerId]);
    } catch (Throwable) {
    }
}
