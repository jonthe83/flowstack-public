<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/esign_store.php';
require_once __DIR__ . '/esign_events.php';

/**
 * E-signmejl. guard_mode manual for personalens klick, auto for tick och
 * foljder av en signatur. skip_sent_poll hoppar over den synkrona Skickat-kollen.
 *
 * @return array<string, mixed>
 */
function flow_esign_mail_send(string $to, string $subject, string $body, string $mode, ?string $pdfPath = null, ?string $pdfName = null, string $docToken = ''): array
{
    $to = trim($to);
    if ($docToken !== '' && function_exists('fullmakt_customer_send_blocked') && fullmakt_customer_send_blocked(['token' => $docToken])) {
        return ['ok' => false, 'queued' => false, 'error' => 'Utskick till kunden är avstängt för det här dokumentet.', 'path' => '', 'id' => ''];
    }
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'queued' => false, 'error' => 'Mottagarens e-post saknas.', 'path' => '', 'id' => ''];
    }
    $mailFile = __DIR__ . '/esign_mail.php';
    if (is_file($mailFile)) {
        require_once $mailFile;
    }
    if (function_exists('flow_esign_ensure_mailer')) {
        flow_esign_ensure_mailer();
    }
    if (!function_exists('fullmakt_send_mail_result')) {
        $mailer = dirname(__DIR__) . '/fullmakt/lib/mailer.php';
        if (is_file($mailer)) {
            require_once $mailer;
        }
    }
    if (!function_exists('fullmakt_send_mail_result')) {
        return ['ok' => false, 'queued' => false, 'error' => 'Mejlet kunde inte skickas.', 'path' => '', 'id' => ''];
    }
    $mode = $mode === 'manual' ? 'manual' : 'auto';
    try {
        $result = fullmakt_send_mail_result($to, $subject, $body, $pdfPath, $pdfName, [
            'skip_sent_poll' => true,
            'guard_mode' => $mode,
            'guard_template' => 'esign',
            'guard_via' => 'esign',
        ]);
    } catch (Throwable) {
        return ['ok' => false, 'queued' => false, 'error' => 'Mejlet kunde inte skickas.', 'path' => '', 'id' => ''];
    }

    return is_array($result) ? $result : ['ok' => false, 'queued' => false, 'error' => 'Mejlet kunde inte skickas.', 'path' => '', 'id' => ''];
}

function flow_esign_mail_queued(array $result): bool
{
    return !empty($result['queued']) || trim((string) ($result['path'] ?? '')) === 'queued';
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_staff_notice_email(array $doc): string
{
    foreach (['sent_by_email', 'uploaded_by_email', 'staff_email'] as $key) {
        $email = strtolower(trim((string) ($doc[$key] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return $email;
        }
    }

    return '';
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_notify_staff(array $doc, array $signer, string $what): void
{
    $to = flow_esign_staff_notice_email($doc);
    if ($to === '' || !flow_esign_is_v2($doc)) {
        return;
    }
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    if ($title === '') {
        $title = 'Dokument';
    }
    $name = trim((string) ($signer['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($signer['email'] ?? 'Signatären'));
    }
    $signed = $what !== 'declined';
    $subject = ($signed ? 'Signerat: ' : 'Nekat: ') . $title;
    $body = $name . ($signed ? ' har signerat' : ' har avböjt') . " dokumentet \"" . $title . "\".\n";
    if (!$signed) {
        $reason = trim((string) ($signer['decline_reason'] ?? ''));
        if ($reason !== '') {
            $body .= "Orsak: " . $reason . "\n";
        }
    }
    $result = flow_esign_mail_send($to, $subject, $body, 'auto');
    $token = (string) ($doc['token'] ?? '');
    $detail = ($signed ? 'notis signerad' : 'notis nekad');
    if (flow_esign_mail_queued($result)) {
        flow_esign_event($token, (int) ($signer['id'] ?? 0) ?: null, 'queued', [
            'actor' => 'system',
            'detail' => $detail,
        ]);

        return;
    }
    if (!empty($result['ok'])) {
        $sentDetail = $detail;
        if (!empty($result['sent_unverified'])) {
            $sentDetail .= ' verifieras';
        }
        flow_esign_event($token, (int) ($signer['id'] ?? 0) ?: null, 'sent', [
            'actor' => 'system',
            'detail' => $sentDetail,
        ]);
        if (!empty($result['ref'])) {
            flow_esign_sent_check_add((string) $result['ref'], $token, (int) ($signer['id'] ?? 0), (string) ($result['from'] ?? ''));
        }
    }
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_send_signed_copies(array $doc): void
{
    if (!flow_esign_is_v2($doc)) {
        return;
    }
    $token = (string) ($doc['token'] ?? '');
    $path = function_exists('fullmakt_signed_pdf_path') ? fullmakt_signed_pdf_path($token) : '';
    if ($path === '' || !is_readable($path)) {
        return;
    }
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    if ($title === '') {
        $title = 'Dokument';
    }
    foreach (flow_esign_signers($token) as $signer) {
        if ((string) ($signer['role'] ?? 'signer') === 'viewer') {
            continue;
        }
        $email = trim((string) ($signer['email'] ?? ''));
        if ($email === '') {
            continue;
        }
        $name = trim((string) ($signer['name'] ?? ''));
        $hello = $name !== '' ? 'Hej ' . $name . ',' : 'Hej,';
        $body = $hello . "\n\nHär är en kopia av det signerade dokumentet \"" . $title . "\".\n";
        $result = flow_esign_mail_send($email, 'Kopia: ' . $title, $body, 'auto', $path, 'signerat.pdf', $token);
        $sid = (int) ($signer['id'] ?? 0);
        if (flow_esign_mail_queued($result)) {
            flow_esign_event($token, $sid, 'queued', ['actor' => 'system', 'detail' => 'kopia']);
            continue;
        }
        if (!empty($result['ok'])) {
            $detail = !empty($result['sent_unverified']) ? 'kopia verifieras' : 'kopia';
            flow_esign_event($token, $sid, 'sent', ['actor' => 'system', 'detail' => $detail]);
            if (!empty($result['ref'])) {
                flow_esign_sent_check_add((string) $result['ref'], $token, $sid, (string) ($result['from'] ?? ''));
            }
        }
    }
}

/**
 * @param array<string, mixed> $doc
 */
function flow_esign_notify_revoked(array $doc): void
{
    if (!flow_esign_is_v2($doc)) {
        return;
    }
    $token = (string) ($doc['token'] ?? '');
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    if ($title === '') {
        $title = 'Dokument';
    }
    $body = "Dokumentet \"" . $title . "\" är återkallat och kan inte längre signeras.\n";
    foreach (flow_esign_signers($token) as $signer) {
        if (trim((string) ($signer['sent_at'] ?? '')) === '') {
            continue;
        }
        $email = trim((string) ($signer['email'] ?? ''));
        if ($email === '') {
            continue;
        }
        $result = flow_esign_mail_send($email, 'Dokumentet är återkallat', $body, 'manual', null, null, $token);
        $sid = (int) ($signer['id'] ?? 0);
        if (flow_esign_mail_queued($result)) {
            flow_esign_event($token, $sid, 'queued', ['actor' => 'system', 'detail' => 'återkallelse']);
            continue;
        }
        if (!empty($result['ok'])) {
            flow_esign_event($token, $sid, 'sent', [
                'actor' => 'system',
                'detail' => !empty($result['sent_unverified']) ? 'återkallelse verifieras' : 'återkallelse',
            ]);
        }
    }
}
