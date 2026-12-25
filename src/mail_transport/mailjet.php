<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/secrets.php';

/**
 * Mailjet Send API v3.1. Spårning i Mailjet är av. Flow har egna
 * öppnings- och klicklänkar. Webhooken har ingen signatur.
 * Den skyddas med Basic auth. Lösenordet visas på Leverantör,
 * inte i adressen, så att det inte hamnar i accessloggen.
 * blocked räknas som hård studs: Mailjet försöker inte igen.
 */
final class FlowMailjetTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'mailjet';
    }

    public function rateLimits(): array
    {
        return flow_mail_rate_per_second('utskick_mailjet_per_sec', 10);
    }

    public function supportsHeaders(): bool
    {
        return true;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        [$key, $secret] = flow_mailjet_keys();
        if (($key === '' || $secret === '') && !isset($GLOBALS['FLOW_UTSKICK_HTTP'])) {
            return new FlowMailResult(false, '', null, true, 0, 'nyckel_saknas');
        }
        $headers = [];
        foreach ($message->headers as $name => $value) {
            $name = trim((string) $name);
            $value = trim(str_replace(["\r", "\n"], '', (string) $value));
            if ($name === '' || $value === '') {
                continue;
            }
            $headers[$name] = $value;
        }
        $cid = (string) ($message->metadata['campaign_id'] ?? '');
        $rid = (string) ($message->metadata['recipient_id'] ?? '');
        $custom = ($cid !== '' && $rid !== '') ? 'c' . $cid . '-r' . $rid : $message->tag;
        $item = [
            'From' => ['Email' => $message->fromEmail, 'Name' => $message->fromName],
            'To' => [['Email' => $message->to, 'Name' => $message->toName]],
            'Subject' => $message->subject,
            'TextPart' => $message->text,
            'HTMLPart' => $message->html,
            'CustomID' => $custom,
            'EventPayload' => (string) json_encode([
                'campaign_id' => (int) $cid,
                'recipient_id' => (int) $rid,
            ], JSON_UNESCAPED_UNICODE),
            'TrackOpens' => 'disabled',
            'TrackClicks' => 'disabled',
        ];
        if ($message->replyTo !== '') {
            $item['ReplyTo'] = ['Email' => $message->replyTo];
        }
        if ($headers !== []) {
            $item['Headers'] = $headers;
        }
        $body = (string) json_encode(['Messages' => [$item]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = flow_utskick_http_request('POST', 'https://api.mailjet.com/v3.1/send', [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($key . ':' . $secret),
        ], $body);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        $first = is_array($decoded) && is_array($decoded['Messages'][0] ?? null) ? $decoded['Messages'][0] : [];
        $status = strtolower((string) ($first['Status'] ?? ''));
        $to = is_array($first['To'][0] ?? null) ? $first['To'][0] : [];
        $id = (string) ($to['MessageUUID'] ?? $to['MessageID'] ?? '');
        $code = (int) ($res['code'] ?? 0);
        $ok = empty($res['blocked']) && $code === 200 && $status === 'success' && $id !== '';

        return flow_utskick_http_mail_result($res, $ok, $id);
    }
}

/** @return array{0:string,1:string} */
function flow_mailjet_keys(): array
{
    $key = flow_utskick_secret_get('mailjet', 'api_key');
    $secret = flow_utskick_secret_get('mailjet', 'secret_key');
    $own = flow_tenant_param() === 1; // Servergemensamma reserver (miljö, globaler, filer i data/) är kund 1:s.
    if ($own && $key === '') {
        $env = getenv('MAILJET_API_KEY');
        $key = is_string($env) ? $env : '';
    }
    if ($own && $secret === '') {
        $env = getenv('MAILJET_SECRET_KEY');
        $secret = is_string($env) ? $env : '';
    }

    return [$key, $secret];
}

function flow_mailjet_webhook_user(): string
{
    $user = flow_utskick_secret_get('mailjet', 'webhook_user');

    return $user !== '' ? $user : 'mailjet';
}

function flow_mailjet_webhook_password(): string
{
    $stored = flow_utskick_secret_get('mailjet', 'webhook_password');
    if ($stored !== '') {
        return $stored;
    }
    $own = flow_tenant_param() === 1; // Servergemensamma reserver (miljö, globaler, filer i data/) är kund 1:s.
    if (!$own) {
        return '';
    }
    $env = getenv('MAILJET_WEBHOOK_PASSWORD');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $global = $GLOBALS['FLOW_UTSKICK_WEBHOOK_SECRET'] ?? null;

    return is_string($global) ? $global : '';
}

final class FlowMailjetWebhook implements FlowMailWebhookNormalizer
{
    public function name(): string
    {
        return 'mailjet';
    }

    public function verify(array $request): bool
    {
        $password = flow_mailjet_webhook_password();
        if ($password === '' || !function_exists('flow_utskick_secret_equals')) {
            return false;
        }
        $headers = flow_utskick_header_map((array) ($request['headers'] ?? []));
        $token = trim((string) ($headers['x-utskick-token'] ?? ''));
        if ($token !== '' && flow_utskick_secret_equals($password, $token)) {
            return true;
        }
        $raw = (string) ($headers['authorization'] ?? '');
        if (stripos($raw, 'basic ') !== 0) {
            return false;
        }
        $decoded = base64_decode(trim(substr($raw, 6)), true);
        if (!is_string($decoded) || !str_contains($decoded, ':')) {
            return false;
        }
        [$user, $pass] = explode(':', $decoded, 2);

        return flow_utskick_secret_equals(flow_mailjet_webhook_user(), $user)
            && flow_utskick_secret_equals($password, $pass);
    }

    public function normalize(array $payload): array
    {
        $events = flow_mailjet_event_list($payload);
        $out = [];
        foreach ($events as $event) {
            $row = flow_mailjet_one($event);
            if ($row !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }
}

/** @param array<string, mixed> $payload @return list<array<string, mixed>> */
function flow_mailjet_event_list(array $payload): array
{
    if (isset($payload[0]) && is_array($payload[0])) {
        $out = [];
        foreach ($payload as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }
    if (isset($payload['event'])) {
        return [$payload];
    }

    return [];
}

/**
 * @param array<string, mixed> $event
 * @return array{type:string,email:string,provider_message_id:string,campaign_id:int,recipient_id:int,at:string,raw_reason:string}|null
 */
function flow_mailjet_one(array $event): ?array
{
    $name = strtolower((string) ($event['event'] ?? ''));
    $type = match ($name) {
        'sent' => 'delivered',
        'open' => 'open',
        'click' => 'click',
        'bounce' => !empty($event['hard_bounce']) ? 'bounce_hard' : 'bounce_soft',
        'blocked' => 'bounce_hard',
        'spam' => 'complaint',
        'unsub' => 'unsubscribe',
        default => '',
    };
    $email = flow_utskick_event_email((string) ($event['email'] ?? ''));
    if ($type === '' || $email === '') {
        return null;
    }
    [$campaign, $recipient] = flow_mailjet_ids($event);
    $reason = (string) ($event['error'] ?? $event['comment'] ?? ($name === 'blocked' ? 'blocked' : ''));

    return [
        'type' => $type,
        'email' => $email,
        'provider_message_id' => (string) ($event['MessageID'] ?? $event['MessageUUID'] ?? ''),
        'campaign_id' => $campaign,
        'recipient_id' => $recipient,
        'at' => flow_utskick_event_stamp((string) ($event['time'] ?? '')),
        'raw_reason' => flow_utskick_event_reason($reason),
    ];
}

/** @param array<string, mixed> $event @return array{0:int,1:int} */
function flow_mailjet_ids(array $event): array
{
    $campaign = 0;
    $recipient = 0;
    $payload = $event['Payload'] ?? '';
    if (is_string($payload) && $payload !== '') {
        $decoded = json_decode($payload, true);
        $payload = is_array($decoded) ? $decoded : [];
    }
    if (is_array($payload)) {
        $campaign = (int) ($payload['campaign_id'] ?? 0);
        $recipient = (int) ($payload['recipient_id'] ?? 0);
    }
    $custom = (string) ($event['CustomID'] ?? '');
    if (($campaign === 0 || $recipient === 0) && preg_match('/^c(\d+)-r(\d+)$/', $custom, $m) === 1) {
        $campaign = (int) $m[1];
        $recipient = (int) $m[2];
    }

    return [$campaign, $recipient];
}
