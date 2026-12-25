<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';

/**
 * Graph sendMail via JSON. internetMessageHeaders tar bara egna X-rubriker
 * (Microsoft Graph, message resource). List-Unsubscribe sätts därför inte här.
 * Synlig avregistrering ligger i sidfoten. List-Unsubscribe sätts av Postmark.
 * Svarets status och Retry-After läses i den här drivern, inte i flow_graph_http.
 */
final class FlowGraphTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'graph';
    }

    public function rateLimits(): array
    {
        $minute = 20;
        $day = 8000;
        if (function_exists('flow_utskick_setting')) {
            $minute = max(1, (int) flow_utskick_setting('utskick_graph_per_min', '20'));
            $day = max(1, (int) flow_utskick_setting('utskick_graph_per_day', '8000'));
        }

        return [
            'per_second' => max(1, $minute),
            'per_minute' => $minute,
            'per_day' => $day,
        ];
    }

    public function supportsHeaders(): bool
    {
        return false;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        $from = $message->fromEmail !== '' ? $message->fromEmail : (function_exists('flow_graph_mailboxes') ? (string) (array_values(array_filter(flow_graph_mailboxes()))[0] ?? '') : ''); // kundens första bolagsbrevlåda
        $token = '';
        if (!isset($GLOBALS['FLOW_UTSKICK_HTTP']) && function_exists('flow_graph_token')) {
            $token = (string) (flow_graph_token() ?? '');
        }
        $payload = flow_graph_send_payload($message);
        $url = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($from) . '/sendMail';
        $headers = ['Content-Type: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $res = flow_utskick_http_request('POST', $url, $headers, (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!empty($res['blocked'])) {
            return new FlowMailResult(false, '', null, true, 0, 'blockerad');
        }
        $code = (int) ($res['code'] ?? 0);
        $retry = flow_utskick_retry_after(is_array($res['headers'] ?? null) ? $res['headers'] : []);
        $id = '';
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        if (is_array($decoded)) {
            $id = (string) ($decoded['id'] ?? '');
        }
        if ($code === 202 || $code === 200 || $code === 201) {
            return new FlowMailResult(true, $id !== '' ? $id : 'graph', null, false, $code);
        }
        $permanent = $code >= 400 && $code < 500 && $code !== 429;
        if ($code === 0 || $code === 429 || $code >= 500) {
            $permanent = false;
        }

        return new FlowMailResult(false, '', $retry, $permanent, $code, flow_graph_fail_error($code, (string) ($res['body'] ?? '')), $code === 0 && !empty($res['sent']));
    }
}

/**
 * Graph tillåter högst fem egna internetMessageHeaders. Namn måste börja med x-/X-,
 * vara unika (utan hänsyn till skiftläge) och får inte vara List-Unsubscribe.
 *
 * @param array<string, string> $headers
 * @param array<string, scalar> $metadata
 * @return list<array{name:string, value:string}>
 */
function flow_graph_internet_headers(array $headers, array $metadata = []): array
{
    $out = [];
    $seen = [];
    $add = static function (string $name, string $value) use (&$out, &$seen): void {
        $name = trim($name);
        if ($name === '' || (!str_starts_with($name, 'X-') && !str_starts_with($name, 'x-'))) {
            return;
        }
        if (preg_match('/[\s:]/', $name) === 1) {
            return;
        }
        $key = strtolower($name);
        if (isset($seen[$key]) || count($out) >= 5) {
            return;
        }
        $value = str_replace(["\r", "\n", "\0"], '', $value);
        if (function_exists('mb_substr')) {
            $value = (string) mb_substr($value, 0, 256);
        } else {
            $value = substr($value, 0, 256);
        }
        $seen[$key] = true;
        $out[] = ['name' => $name, 'value' => $value];
    };
    foreach ($headers as $name => $value) {
        $add((string) $name, (string) $value);
    }
    $cid = (string) ($metadata['campaign_id'] ?? '');
    $rid = (string) ($metadata['recipient_id'] ?? '');
    if ($cid !== '') {
        $add(flow_ext_header_prefix() . 'Campaign', $cid);
    }
    if ($rid !== '') {
        $add(flow_ext_header_prefix() . 'Recipient', $rid);
    }

    return $out;
}

function flow_graph_send_payload(FlowMailMessage $message): array
{
    $payload = [
        'message' => [
            'subject' => $message->subject,
            'body' => ['contentType' => 'HTML', 'content' => $message->html],
            'toRecipients' => [[
                'emailAddress' => ['address' => $message->to, 'name' => $message->toName],
            ]],
        ],
        'saveToSentItems' => false,
    ];
    $xHeaders = flow_graph_internet_headers($message->headers, $message->metadata);
    if ($xHeaders !== []) {
        $payload['message']['internetMessageHeaders'] = $xHeaders;
    }
    if ($message->replyTo !== '') {
        $payload['message']['replyTo'] = [[
            'emailAddress' => ['address' => $message->replyTo],
        ]];
    }

    return $payload;
}

function flow_graph_sanitize_error(string $raw): string
{
    $raw = str_replace(["\r", "\n", "\0"], ' ', $raw);
    $raw = preg_replace('/[<>]/', '', $raw) ?? $raw;
    $raw = preg_replace('/\S+@\S+/', '', $raw) ?? $raw;
    $raw = preg_replace('/\b(?:Bearer\s+)?[A-Za-z0-9._\-]{24,}\b/', '', $raw) ?? $raw;
    $raw = trim(preg_replace('/\s+/', ' ', $raw) ?? $raw);
    if (function_exists('mb_substr') && mb_strlen($raw) > 120) {
        $raw = rtrim((string) mb_substr($raw, 0, 119)) . '.';
    } elseif (strlen($raw) > 120) {
        $raw = rtrim(substr($raw, 0, 119)) . '.';
    }

    return $raw;
}

function flow_graph_fail_error(int $code, string $body): string
{
    $raw = '';
    $decoded = json_decode($body, true);
    if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
        $raw = trim((string) ($decoded['error']['message'] ?? $decoded['error']['code'] ?? ''));
    }
    $raw = flow_graph_sanitize_error($raw);
    if ($raw === '') {
        $raw = $code > 0 ? 'http ' . $code : 'okänt fel';
    }

    return 'Graph nekade: ' . $raw;
}

