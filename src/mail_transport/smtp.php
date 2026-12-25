<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/secrets.php';

/**
 * Generell SMTP med STARTTLS eller SSL och AUTH PLAIN eller AUTH LOGIN.
 * Ingen webhook. Studsar syns bara om värden har en egen väg tillbaka.
 * Tester sätter FLOW_UTSKICK_SMTP. Utan den öppnas ingen socket
 * när live-mail är spärrad, och aldrig mot app.example.com.
 */
final class FlowSmtpTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'smtp';
    }

    public function rateLimits(): array
    {
        $per = 2;
        if (function_exists('flow_utskick_setting')) {
            $raw = flow_utskick_setting('utskick_smtp_per_sec', '');
            if ($raw !== '') {
                $per = (int) $raw;
            }
        }
        $per = max(1, min(5, $per));

        return [
            'per_second' => $per,
            'per_minute' => $per * 60,
            'per_day' => 2000,
        ];
    }

    public function supportsHeaders(): bool
    {
        return true;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        $host = flow_smtp_host();
        $port = flow_smtp_port();
        $mode = flow_smtp_mode();
        if ($host === '' || $port < 1 || $port > 65535) {
            return new FlowMailResult(false, '', null, true, 0, 'smtp_varde');
        }
        if ($host === 'app.example.com' || str_ends_with($host, '.app.example.com')) {
            return new FlowMailResult(false, '', null, true, 0, 'blockerad');
        }
        $mock = $GLOBALS['FLOW_UTSKICK_SMTP'] ?? null;
        $password = flow_utskick_secret_get('smtp', 'password');
        if (!is_array($mock)) {
            if ($password === '') {
                return new FlowMailResult(false, '', null, true, 0, 'nyckel_saknas');
            }
            if (flow_utskick_live_mail_blocked()) {
                return new FlowMailResult(false, '', null, true, 0, 'blockerad');
            }
            if (function_exists('flow_integration_locked') && flow_integration_locked()) {
                return new FlowMailResult(false, '', null, true, 0, 'blockerad');
            }
            $mock = flow_smtp_live_io($host, $port, $mode);
            if ($mock === null) {
                return new FlowMailResult(false, '', 30, false, 0, 'smtp 0');
            }
        }
        $user = function_exists('flow_utskick_setting') ? trim(flow_utskick_setting('utskick_smtp_user', '')) : '';
        $auth = function_exists('flow_utskick_setting') ? strtolower(flow_utskick_setting('utskick_smtp_auth', 'plain')) : 'plain';
        if ($auth !== 'login') {
            $auth = 'plain';
        }

        return flow_smtp_dialogue($mock, $message, $user, $password, $mode, $auth);
    }
}

function flow_smtp_host(): string
{
    $host = function_exists('flow_utskick_setting') ? strtolower(trim(flow_utskick_setting('utskick_smtp_host', ''))) : '';
    if ($host === '' || preg_match('/^[a-z0-9.-]{1,253}$/', $host) !== 1) {
        return '';
    }
    if (str_starts_with($host, '.') || str_contains($host, '..')) {
        return '';
    }

    return $host;
}

function flow_smtp_port(): int
{
    $raw = function_exists('flow_utskick_setting') ? trim(flow_utskick_setting('utskick_smtp_port', '')) : '';
    if ($raw === '') {
        return flow_smtp_mode() === 'ssl' ? 465 : 587;
    }

    return (int) $raw;
}

function flow_smtp_mode(): string
{
    $mode = function_exists('flow_utskick_setting') ? strtolower(trim(flow_utskick_setting('utskick_smtp_mode', 'starttls'))) : 'starttls';

    return $mode === 'ssl' ? 'ssl' : 'starttls';
}

/** @return array{write:callable,read:callable,crypto:callable}|null */
function flow_smtp_live_io(string $host, int $port, string $mode): ?array
{
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return null;
    }
    $errno = 0;
    $err = '';
    $target = ($mode === 'ssl' ? 'ssl' : 'tcp') . '://' . $host . ':' . $port;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
        ],
    ]);
    $fp = @stream_socket_client($target, $errno, $err, 15, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($fp)) {
        return null;
    }
    stream_set_timeout($fp, 15);

    return [
        'write' => static function (string $data) use ($fp): void {
            fwrite($fp, $data);
        },
        'read' => static function () use ($fp): string {
            $line = fgets($fp, 4096);

            return is_string($line) ? $line : '';
        },
        'crypto' => static function () use ($fp): bool {
            return stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
        },
    ];
}

/**
 * @param array{write:callable,read:callable,crypto:callable} $io
 */
function flow_smtp_dialogue(array $io, FlowMailMessage $message, string $user, string $password, string $mode, string $auth): FlowMailResult
{
    [$code] = flow_smtp_reply($io);
    if ($code !== 220) {
        return flow_smtp_fail($code);
    }
    [$code] = flow_smtp_cmd($io, 'EHLO mail.local');
    if ($code !== 250) {
        return flow_smtp_fail($code);
    }
    if ($mode === 'starttls') {
        [$code] = flow_smtp_cmd($io, 'STARTTLS');
        if ($code !== 220) {
            return flow_smtp_fail($code);
        }
        $crypto = $io['crypto'];
        if ($crypto() !== true) {
            return new FlowMailResult(false, '', 30, false, 0, 'smtp 0');
        }
        [$code] = flow_smtp_cmd($io, 'EHLO mail.local');
        if ($code !== 250) {
            return flow_smtp_fail($code);
        }
    }
    if ($auth === 'login') {
        [$code] = flow_smtp_cmd($io, 'AUTH LOGIN');
        if ($code !== 334) {
            return flow_smtp_fail($code);
        }
        [$code] = flow_smtp_cmd($io, base64_encode($user));
        if ($code !== 334) {
            return flow_smtp_fail($code);
        }
        [$code] = flow_smtp_cmd($io, base64_encode($password));
        if ($code !== 235) {
            return flow_smtp_fail($code);
        }
    } else {
        [$code] = flow_smtp_cmd($io, 'AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $password));
        if ($code !== 235) {
            return flow_smtp_fail($code);
        }
    }
    [$code] = flow_smtp_cmd($io, 'MAIL FROM:<' . flow_smtp_path($message->fromEmail) . '>');
    if ($code !== 250) {
        return flow_smtp_fail($code);
    }
    [$code] = flow_smtp_cmd($io, 'RCPT TO:<' . flow_smtp_path($message->to) . '>');
    if ($code !== 250 && $code !== 251) {
        return flow_smtp_fail($code);
    }
    [$code] = flow_smtp_cmd($io, 'DATA');
    if ($code !== 354) {
        return flow_smtp_fail($code);
    }
    $write = $io['write'];
    $write(flow_smtp_dotstuff(flow_smtp_mime($message)) . "\r\n.\r\n");
    [$code, $text] = flow_smtp_reply($io);
    if ($code === 0) {
        // Svaret uteblev efter DATA: servern kan ha tagit emot mejlet.
        return new FlowMailResult(false, '', null, false, 0, 'smtp 0', true);
    }
    if ($code !== 250) {
        return flow_smtp_fail($code);
    }
    flow_smtp_cmd($io, 'QUIT');

    return new FlowMailResult(true, flow_smtp_message_id($text), null, false, 250);
}

function flow_smtp_fail(int $code): FlowMailResult
{
    if ($code >= 500) {
        return new FlowMailResult(false, '', null, true, $code, 'smtp ' . $code);
    }
    if ($code >= 400) {
        return new FlowMailResult(false, '', 60, false, $code, 'smtp ' . $code);
    }

    return new FlowMailResult(false, '', 30, false, $code, 'smtp 0');
}

function flow_smtp_path(string $email): string
{
    $email = trim(str_replace(["\r", "\n", '<', '>'], '', $email));

    return $email;
}

/** @param array{read:callable} $io @return array{0:int,1:string} */
function flow_smtp_reply(array $io): array
{
    $text = '';
    $read = $io['read'];
    for ($i = 0; $i < 40; $i++) {
        $line = $read();
        if (!is_string($line) || $line === '') {
            return [0, $text];
        }
        $line = rtrim($line, "\r\n");
        $text .= $line . "\n";
        if (preg_match('/^(\d{3}) /', $line, $m) === 1) {
            return [(int) $m[1], $text];
        }
        if (preg_match('/^\d{3}-/', $line) !== 1) {
            return [0, $text];
        }
    }

    return [0, $text];
}

/** @param array{write:callable,read:callable} $io @return array{0:int,1:string} */
function flow_smtp_cmd(array $io, string $line): array
{
    $write = $io['write'];
    $write($line . "\r\n");

    return flow_smtp_reply($io);
}

function flow_smtp_mime(FlowMailMessage $message): string
{
    $boundary = 'flow_' . bin2hex(random_bytes(8));
    $headers = [
        'From: ' . flow_smtp_mailbox($message->fromEmail, $message->fromName),
        'To: ' . flow_smtp_mailbox($message->to, $message->toName),
        'Subject: ' . flow_smtp_encoded($message->subject),
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    if ($message->replyTo !== '') {
        $headers[] = 'Reply-To: ' . flow_smtp_mailbox($message->replyTo, '');
    }
    $cid = (string) ($message->metadata['campaign_id'] ?? '');
    $rid = (string) ($message->metadata['recipient_id'] ?? '');
    $custom = $message->headers;
    $hp = flow_ext_header_prefix();
    if ($cid !== '' && !flow_smtp_has_header($custom, $hp . 'Campaign')) {
        $custom[$hp . 'Campaign'] = $cid;
    }
    if ($rid !== '' && !flow_smtp_has_header($custom, $hp . 'Recipient')) {
        $custom[$hp . 'Recipient'] = $rid;
    }
    foreach ($custom as $name => $value) {
        $name = trim((string) $name);
        $value = trim(str_replace(["\r", "\n"], '', (string) $value));
        if ($name === '' || $value === '' || preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1) {
            continue;
        }
        $headers[] = $name . ': ' . $value;
    }
    $plain = flow_smtp_part('text/plain', $message->text);
    $html = flow_smtp_part('text/html', $message->html);

    return implode("\r\n", $headers)
        . "\r\n\r\n--" . $boundary . "\r\n" . $plain
        . "\r\n--" . $boundary . "\r\n" . $html
        . "\r\n--" . $boundary . "--";
}

/** @param array<string, scalar> $headers */
function flow_smtp_has_header(array $headers, string $name): bool
{
    foreach ($headers as $key => $_value) {
        if (strcasecmp((string) $key, $name) === 0) {
            return true;
        }
    }

    return false;
}

function flow_smtp_part(string $type, string $body): string
{
    return 'Content-Type: ' . $type . '; charset=UTF-8' . "\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($body), 76, "\r\n");
}

function flow_smtp_mailbox(string $email, string $name): string
{
    $email = flow_smtp_path($email);
    $name = trim(str_replace(["\r", "\n"], '', $name));
    if ($name === '') {
        return $email;
    }

    return flow_smtp_encoded(flow_mail_quote_name($name)) . ' <' . $email . '>';
}

function flow_smtp_encoded(string $value): string
{
    $value = str_replace(["\r", "\n"], '', $value);
    if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    return $value;
}

function flow_smtp_dotstuff(string $mime): string
{
    $lines = preg_split("/\r\n|\n|\r/", $mime) ?: [];
    $out = [];
    foreach ($lines as $line) {
        if (str_starts_with($line, '.')) {
            $line = '.' . $line;
        }
        $out[] = $line;
    }

    return implode("\r\n", $out);
}

function flow_smtp_message_id(string $text): string
{
    if (preg_match('/<([^>\s]+)>/', $text, $m) === 1) {
        return $m[1];
    }
    if (preg_match('/\b(?:id|queued as)[=: ]+([A-Za-z0-9._@-]+)/i', $text, $m) === 1) {
        return $m[1];
    }

    return 'smtp';
}
