<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/secrets.php';

/**
 * Sendora, api.sendora.se. Ett brev per anrop så att messageId
 * kan kopplas till webhooken. Utskick (broadcast) får inte egna
 * List-Unsubscribe-rubriker. Sendora sätter dem och kräver
 * {{ unsubscribe_url }} i text och HTML. Transaktion skickar
 * rubrikerna som de är.
 */
final class FlowSendoraTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'sendora';
    }

    public function rateLimits(): array
    {
        $broadcast = flow_sendora_is_broadcast();
        $default = $broadcast ? 10 : 5;
        $per = $default;
        if (function_exists('flow_utskick_setting')) {
            $raw = flow_utskick_setting('utskick_sendora_per_sec', '');
            if ($raw !== '') {
                $per = (int) $raw;
            }
        }
        $max = $broadcast ? 50 : 10;
        $per = max(1, min($max, $per));

        return [
            'per_second' => $per,
            'per_minute' => $per * 60,
            'per_day' => 500000,
        ];
    }

    public function supportsHeaders(): bool
    {
        return true;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        $token = flow_sendora_token();
        if ($token === '' && !isset($GLOBALS['FLOW_UTSKICK_HTTP'])) {
            return new FlowMailResult(false, '', null, true, 0, 'nyckel_saknas');
        }
        $broadcast = flow_sendora_is_broadcast();
        $html = $message->html;
        $text = $message->text;
        $headers = [];
        foreach ($message->headers as $name => $value) {
            $name = trim((string) $name);
            $value = trim(str_replace(["\r", "\n"], '', (string) $value));
            if ($name === '' || $value === '') {
                continue;
            }
            if ($broadcast && flow_sendora_reserved_header($name)) {
                continue;
            }
            $headers[$name] = $value;
        }
        if ($broadcast) {
            if (!str_contains($html, '{{ unsubscribe_url }}')) {
                $html .= '<p><a href="{{ unsubscribe_url }}">Avregistrera</a></p>';
            }
            if (!str_contains($text, '{{ unsubscribe_url }}')) {
                $text .= "\n{{ unsubscribe_url }}\n";
            }
        }
        $meta = [];
        foreach ($message->metadata as $key => $value) {
            $meta[(string) $key] = (string) $value;
        }
        $to = ['email' => $message->to];
        if ($message->toName !== '') {
            $to['name'] = $message->toName;
        }
        $from = ['email' => $message->fromEmail];
        if ($message->fromName !== '') {
            $from['name'] = $message->fromName;
        }
        $payload = [
            'from' => $from,
            'to' => [$to],
            'subject' => $message->subject,
            'text' => $text,
            'html' => $html,
            'tag' => $message->tag,
            'metadata' => $meta,
        ];
        if ($headers !== []) {
            $payload['headers'] = $headers;
        }
        if ($message->replyTo !== '') {
            $payload['replyTo'] = $message->replyTo;
        }
        $stream = function_exists('flow_utskick_setting') ? trim(flow_utskick_setting('utskick_sendora_stream', '')) : '';
        if ($broadcast && $stream !== '' && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $stream) === 1) {
            $payload['streamId'] = $stream;
        }
        $reqHeaders = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
        $cid = (string) ($message->metadata['campaign_id'] ?? '');
        $rid = (string) ($message->metadata['recipient_id'] ?? '');
        if ($cid !== '' && $rid !== '' && preg_match('/^\d+$/', $cid) === 1 && preg_match('/^\d+$/', $rid) === 1) {
            $reqHeaders[] = 'Idempotency-Key: c' . $cid . '-r' . $rid;
        }
        $res = flow_utskick_http_request(
            'POST',
            'https://api.sendora.se/v1/email',
            $reqHeaders,
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        $id = is_array($decoded) ? (string) ($decoded['messageId'] ?? '') : '';
        $status = is_array($decoded) ? strtolower((string) ($decoded['status'] ?? '')) : '';
        $code = (int) ($res['code'] ?? 0);
        $ok = empty($res['blocked']) && ($code === 200 || $code === 202) && $status === 'accepted' && $id !== '';

        return flow_utskick_http_mail_result($res, $ok, $id);
    }
}

function flow_sendora_is_broadcast(): bool
{
    if (!function_exists('flow_utskick_setting')) {
        return false;
    }

    return strtolower(flow_utskick_setting('utskick_sendora_kind', '')) === 'broadcast';
}

function flow_sendora_reserved_header(string $name): bool
{
    $name = strtolower($name);

    return $name === 'list-unsubscribe' || $name === 'list-unsubscribe-post';
}

function flow_sendora_token(): string
{
    $stored = flow_utskick_secret_get('sendora', 'api_token');
    if ($stored !== '') {
        return $stored;
    }
    if (flow_tenant_param() !== 1) {
        return '';
    }
    $env = getenv('SENDORA_API_TOKEN');

    return is_string($env) ? $env : '';
}

function flow_sendora_webhook_secret(): string
{
    $stored = flow_utskick_secret_get('sendora', 'webhook_secret');
    if ($stored !== '') {
        return $stored;
    }
    if (flow_tenant_param() !== 1) {
        return '';
    }
    $env = getenv('SENDORA_WEBHOOK_SECRET');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $global = $GLOBALS['FLOW_UTSKICK_WEBHOOK_SECRET'] ?? null;

    return is_string($global) ? $global : '';
}

final class FlowSendoraWebhook implements FlowMailWebhookNormalizer
{
    public function name(): string
    {
        return 'sendora';
    }

    public function verify(array $request): bool
    {
        $secret = flow_sendora_webhook_secret();
        if ($secret === '' || !function_exists('flow_utskick_secret_equals')) {
            return false;
        }
        $headers = flow_utskick_header_map((array) ($request['headers'] ?? []));
        $header = trim((string) ($headers['sendora-signature'] ?? ''));
        if ($header === '' || preg_match('/(?:^|,)t=(\d+)/', $header, $time) !== 1) {
            return false;
        }
        $stamp = (int) $time[1];
        $now = function_exists('flow_utskick_unix') ? flow_utskick_unix() : time();
        if (abs($now - $stamp) > 300) {
            return false;
        }
        if (preg_match_all('/v1=([a-f0-9]+)/i', $header, $sigs) < 1) {
            return false;
        }
        $expect = hash_hmac('sha256', $stamp . '.' . (string) ($request['body'] ?? ''), $secret);
        foreach ($sigs[1] as $given) {
            if (flow_utskick_secret_equals($expect, strtolower((string) $given))) {
                return true;
            }
        }

        return false;
    }

    public function normalize(array $payload): array
    {
        $name = strtolower((string) ($payload['type'] ?? $payload['event'] ?? ''));
        $map = [
            'delivered' => 'delivered',
            'bounced' => 'bounce',
            'deferred' => 'bounce_soft',
            'spam_complaint' => 'complaint',
            'unsubscribed' => 'unsubscribe',
            'opened' => 'open',
            'clicked' => 'click',
        ];
        if (!isset($map[$name])) {
            return [];
        }
        $type = $map[$name];
        $details = is_array($payload['details'] ?? null) ? $payload['details'] : [];
        if ($type === 'bounce') {
            $type = !empty($details['hard']) ? 'bounce_hard' : 'bounce_soft';
        }
        $email = flow_utskick_event_email((string) ($payload['recipient'] ?? $payload['email'] ?? ''));
        if ($email === '') {
            return [];
        }
        $meta = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $reason = (string) ($details['reason'] ?? $details['type'] ?? $details['description'] ?? '');

        return [[
            'type' => $type,
            'email' => $email,
            'provider_message_id' => (string) ($payload['messageId'] ?? ''),
            'campaign_id' => (int) ($meta['campaign_id'] ?? 0),
            'recipient_id' => (int) ($meta['recipient_id'] ?? 0),
            'at' => flow_utskick_event_stamp((string) ($payload['occurredAt'] ?? '')),
            'raw_reason' => flow_utskick_event_reason($reason),
        ]];
    }
}
