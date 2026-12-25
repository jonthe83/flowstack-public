<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/secrets.php';

/**
 * Postmark broadcast. Nyckeln läses från data/secrets/postmark.json eller
 * miljövariabeln POSTMARK_SERVER_TOKEN. Den skrivs inte i logg eller svar.
 * Rubriker (List-Unsubscribe) och metadata följer med. Webhook-formen är
 * Postmarks dokumenterade RecordType: Bounce, SpamComplaint, Delivery, Open, Click.
 */
final class FlowPostmarkTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'postmark';
    }

    public function rateLimits(): array
    {
        $per = 20;
        if (function_exists('flow_utskick_setting')) {
            $per = (int) flow_utskick_setting('utskick_postmark_per_sec', '20');
        }
        $per = max(10, min(50, $per));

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
        $token = flow_postmark_server_token();
        if ($token === '' && !isset($GLOBALS['FLOW_UTSKICK_HTTP'])) {
            return new FlowMailResult(false, '', null, true, 0, 'nyckel_saknas');
        }
        $headerRows = [];
        foreach ($message->headers as $name => $value) {
            $name = trim((string) $name);
            $value = trim((string) $value);
            if ($name === '' || $value === '') {
                continue;
            }
            $headerRows[] = ['Name' => $name, 'Value' => $value];
        }
        $meta = [];
        foreach ($message->metadata as $key => $value) {
            $meta[(string) $key] = (string) $value;
        }
        $from = $message->fromName !== '' ? flow_mail_quote_name($message->fromName) . ' <' . $message->fromEmail . '>' : $message->fromEmail;
        $payload = [
            'From' => $from,
            'To' => $message->to,
            'Subject' => $message->subject,
            'HtmlBody' => $message->html,
            'TextBody' => $message->text,
            'MessageStream' => $message->stream !== '' ? $message->stream : 'broadcast',
            'TrackOpens' => false,
            'TrackLinks' => 'None',
            'Headers' => $headerRows,
            'Metadata' => $meta,
            'Tag' => $message->tag,
        ];
        if ($message->replyTo !== '') {
            $payload['ReplyTo'] = $message->replyTo;
        }
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Postmark-Server-Token: ' . $token,
        ];
        $res = flow_utskick_http_request(
            'POST',
            'https://api.postmarkapp.com/email',
            $headers,
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        if (!empty($res['blocked'])) {
            return new FlowMailResult(false, '', null, true, 0, 'blockerad');
        }
        $code = (int) ($res['code'] ?? 0);
        $retry = flow_utskick_retry_after(is_array($res['headers'] ?? null) ? $res['headers'] : []);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        $id = is_array($decoded) ? (string) ($decoded['MessageID'] ?? '') : '';
        if ($code === 200 && $id !== '') {
            return new FlowMailResult(true, $id, null, false, $code);
        }
        $permanent = $code >= 400 && $code < 500 && $code !== 429;
        if ($code === 0 || $code === 429 || $code >= 500) {
            $permanent = false;
        }

        return new FlowMailResult(false, '', $retry, $permanent, $code, 'http ' . $code, $code === 0 && !empty($res['sent']));
    }
}

function flow_postmark_server_token(): string
{
    $own = flow_tenant_param() === 1; // Servergemensamma reserver (miljö, globaler, filer i data/) är kund 1:s.
    $env = getenv('POSTMARK_SERVER_TOKEN');
    if ($own && is_string($env) && $env !== '') {
        return $env;
    }
    if (function_exists('flow_utskick_secret_get')) {
        $stored = flow_utskick_secret_get('postmark', 'server_token');
        if ($stored !== '') {
            return $stored;
        }
    }
    $file = $own ? flow_postmark_secret_file() : '';
    if ($file === '' || !is_file($file)) {
        return '';
    }
    $data = json_decode((string) file_get_contents($file), true);

    return is_array($data) ? trim((string) ($data['server_token'] ?? '')) : '';
}

function flow_postmark_webhook_secret(): string
{
    $own = flow_tenant_param() === 1; // Servergemensamma reserver (miljö, globaler, filer i data/) är kund 1:s.
    if ($own && isset($GLOBALS['FLOW_UTSKICK_WEBHOOK_SECRET']) && is_string($GLOBALS['FLOW_UTSKICK_WEBHOOK_SECRET'])) {
        return $GLOBALS['FLOW_UTSKICK_WEBHOOK_SECRET'];
    }
    if (function_exists('flow_utskick_secret_get')) {
        $stored = flow_utskick_secret_get('postmark', 'webhook_secret');
        if ($stored !== '') {
            return $stored;
        }
    }
    $file = $own ? flow_postmark_secret_file() : '';
    if ($file !== '' && is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data)) {
            $secret = trim((string) ($data['webhook_secret'] ?? ''));
            if ($secret !== '') {
                return $secret;
            }
        }
    }
    if (function_exists('flow_utskick_setting')) {
        return flow_utskick_setting('utskick_webhook_secret', '');
    }

    return '';
}

function flow_postmark_secret_file(): string
{
    if (!empty($GLOBALS['_FLOW_POSTMARK_SECRET_FILE']) && is_string($GLOBALS['_FLOW_POSTMARK_SECRET_FILE'])) {
        return $GLOBALS['_FLOW_POSTMARK_SECRET_FILE'];
    }
    if (function_exists('flow_graph_secret_path')) {
        return flow_graph_secret_path('postmark.json');
    }
    if (function_exists('flow_data_dir')) {
        return flow_data_dir() . '/secrets/postmark.json';
    }

    return '';
}

final class FlowPostmarkWebhook implements FlowMailWebhookNormalizer
{
    public function name(): string
    {
        return 'postmark';
    }

    public function verify(array $request): bool
    {
        $secret = flow_postmark_webhook_secret();
        if ($secret === '') {
            return false;
        }
        $headers = [];
        foreach ((array) ($request['headers'] ?? []) as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }
        $given = trim((string) ($headers['x-utskick-token'] ?? ''));
        if ($given === '' && isset($headers['authorization']) && stripos($headers['authorization'], 'basic ') === 0) {
            $decoded = base64_decode(trim(substr($headers['authorization'], 6)), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                $given = explode(':', $decoded, 2)[1];
            }
        }
        if (!function_exists('flow_utskick_secret_equals')) {
            return false;
        }

        return flow_utskick_secret_equals($secret, $given);
    }

    public function normalize(array $payload): array
    {
        $type = (string) ($payload['RecordType'] ?? '');
        $email = flow_postmark_event_email($payload);
        $messageId = (string) ($payload['MessageID'] ?? '');
        $meta = is_array($payload['Metadata'] ?? null) ? $payload['Metadata'] : [];
        $campaign = (int) ($meta['campaign_id'] ?? 0);
        $recipient = (int) ($meta['recipient_id'] ?? 0);
        $at = flow_postmark_event_time($payload);
        $reason = trim((string) ($payload['Description'] ?? $payload['Name'] ?? $payload['Type'] ?? ''));
        if (strlen($reason) > 180) {
            $reason = substr($reason, 0, 180);
        }
        $mapped = flow_postmark_map_type($type, $payload);
        if ($mapped === '' || $email === '') {
            return [];
        }

        return [[
            'type' => $mapped,
            'email' => $email,
            'provider_message_id' => $messageId,
            'campaign_id' => $campaign,
            'recipient_id' => $recipient,
            'at' => $at,
            'raw_reason' => $reason,
        ]];
    }
}

function flow_postmark_event_email(array $payload): string
{
    $raw = (string) ($payload['Email'] ?? $payload['Recipient'] ?? '');
    if (function_exists('flow_utskick_email')) {
        return flow_utskick_email($raw);
    }
    $raw = strtolower(trim($raw));

    return str_contains($raw, '@') ? $raw : '';
}

function flow_postmark_event_time(array $payload): string
{
    foreach (['DeliveredAt', 'BouncedAt', 'ReceivedAt'] as $key) {
        $raw = trim((string) ($payload[$key] ?? ''));
        if ($raw === '') {
            continue;
        }
        try {
            $dt = new DateTimeImmutable($raw);
            return $dt->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
        }
    }

    return function_exists('flow_utskick_now') ? flow_utskick_now() : date('Y-m-d H:i:s');
}

/** @param array<string, mixed> $payload */
function flow_postmark_map_type(string $record, array $payload): string
{
    if ($record === 'Delivery') {
        return 'delivered';
    }
    if ($record === 'Open') {
        return 'open';
    }
    if ($record === 'Click') {
        return 'click';
    }
    if ($record === 'SpamComplaint') {
        return 'complaint';
    }
    if ($record === 'SubscriptionChange') {
        $suppress = (string) ($payload['SuppressSending'] ?? '');
        if ($suppress === 'true' || $suppress === '1') {
            return 'unsubscribe';
        }
        return '';
    }
    if ($record !== 'Bounce') {
        return '';
    }
    $name = strtolower((string) ($payload['Type'] ?? $payload['Name'] ?? ''));
    $code = (int) ($payload['TypeCode'] ?? 0);
    $hard = ['hardbounce', 'bademailaddress', 'manuallydeactivated', 'blocked', 'dmarcpolicy'];
    $hardCodes = [1, 100000, 100002, 100004, 100007];
    if (in_array($name, $hard, true) || in_array($code, $hardCodes, true)) {
        return 'bounce_hard';
    }
    if ($name === 'unsubscribe' || $code === 16) {
        return 'unsubscribe';
    }
    if ($name === 'spamcomplaint' || $code === 100001 || $code === 512) {
        return 'complaint';
    }

    return 'bounce_soft';
}
