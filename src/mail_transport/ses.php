<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/secrets.php';

/**
 * Amazon SES v2, region eu-north-1 om inget annat sparats.
 * Signering är SigV4 i ren PHP. Webhook kommer via SNS.
 * List-Unsubscribe följer med som vanliga rubriker.
 * Studs och klagomål kräver ett configuration set med SNS.
 */
final class FlowSesTransport implements FlowMailTransport
{
    public function name(): string
    {
        return 'ses';
    }

    public function rateLimits(): array
    {
        return flow_mail_rate_per_second('utskick_ses_per_sec', 10);
    }

    public function supportsHeaders(): bool
    {
        return true;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        $rule = flow_ses_payload_sender_check(flow_ses_payload($message), flow_tenant_param());
        if (!$rule['ok']) {
            return new FlowMailResult(false, '', null, true, 0, FLOW_SES_SENDER_REFUSED);
        }
        [$access, $secret, $session] = flow_ses_credentials();
        if (($access === '' || $secret === '') && !isset($GLOBALS['FLOW_UTSKICK_HTTP'])) {
            return new FlowMailResult(false, '', null, true, 0, 'nyckel_saknas');
        }
        $region = flow_ses_region();
        $host = 'email.' . $region . '.amazonaws.com';
        $url = 'https://' . $host . '/v2/email/outbound-emails';
        $payload = flow_ses_payload($message);
        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $amzDate = flow_ses_amz_date();
        $signed = [
            'content-type' => 'application/json',
            'host' => $host,
            'x-amz-content-sha256' => hash('sha256', $body),
            'x-amz-date' => $amzDate,
        ];
        if ($session !== '') {
            $signed['x-amz-security-token'] = $session;
        }
        ksort($signed);
        $sig = flow_aws_sigv4_signature('POST', '/v2/email/outbound-emails', '', $signed, $body, $secret, $region, 'ses', $amzDate);
        $scope = substr($amzDate, 0, 8) . '/' . $region . '/ses/aws4_request';
        $signedNames = implode(';', array_keys($signed));
        $headers = [
            'Content-Type: application/json',
            'Host: ' . $host,
            'X-Amz-Date: ' . $amzDate,
            'X-Amz-Content-Sha256: ' . $signed['x-amz-content-sha256'],
            'Authorization: AWS4-HMAC-SHA256 Credential=' . $access . '/' . $scope . ', SignedHeaders=' . $signedNames . ', Signature=' . $sig,
        ];
        if ($session !== '') {
            $headers[] = 'X-Amz-Security-Token: ' . $session;
        }
        $res = flow_utskick_http_request('POST', $url, $headers, $body);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        $id = is_array($decoded) ? (string) ($decoded['MessageId'] ?? '') : '';
        $code = (int) ($res['code'] ?? 0);
        $ok = empty($res['blocked']) && $code === 200 && $id !== '';

        return flow_utskick_http_mail_result($res, $ok, $id);
    }
}

const FLOW_SES_SENDER_REFUSED = 'Avsändaren tillhör inte den här kunden. Inget har gått ut.';

/**
 * Plockar ut [lokal del, domän] (gemener på domänen) ur en adress eller «Namn <adress>». Null vid allt som inte är exakt en
 * ren adress: styrtecken, mellanrum, flera @, flera <, ogiltig domän. Visningsnamnet läses aldrig som adress.
 *
 * @return array{0:string,1:string}|null
 */
function flow_ses_sender_parse(string $value): ?array
{
    $value = trim($value);
    if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
        return null;
    }
    if (str_contains($value, '<') || str_contains($value, '>')) {
        if (substr_count($value, '<') !== 1 || substr_count($value, '>') !== 1 || !str_ends_with($value, '>')) {
            return null;
        }
        $value = substr($value, (int) strrpos($value, '<') + 1, -1);
    }
    if (substr_count($value, '@') !== 1 || preg_match('/^[^\s@<>",;:()\\\[\]]+@((?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63})$/', $value, $m) !== 1) {
        return null;
    }

    return [substr($value, 0, (int) strrpos($value, '@')), strtolower($m[1])];
}

/**
 * AVSÄNDARREGEL: en tenant skickar aldrig från en annan tenants adress eller domän, och ingen reservavsändare finns.
 * Gäller alla SES-vägar (flow_ses_outbound_request och FlowSesTransport::send) före varje nätverksanrop.
 * Tillåtna domäner för tenanten (gemener, exakt match eller äkta underdomän med punktgräns, aldrig endsWith utan punkt):
 *  (a) tenantens egna icke-delade värdar i tenant_domains (FlowTenantsRepository::ownHosts) och deras underdomäner,
 *  (b) tenantens egen avsändardomän under flowstack.se (flow_mail_sender_domain, t.ex. demo.example.com), ej en delad värd,
 *  (c) den delade domänen (FLOW_SHARED_HOSTS och SES-konfigens domain, app.example.com) bara när lokala delen är en av
 *      tenantens egna i ses_inbound_addresses, eller när tenanten är plattformen själv: tenant 1 (Flow är tenant 1 och
 *      plattformens systemmejl från flow-domänen går som tenant 1; tenant 1 får också sin egen utskicksdomän utskick_sender_domain).
 * Kundens sender_domain-krok (flow_mail_sender_domain) behålls medvetet: kroken är tenantens egen kod under kunder/<kund>/.
 * Tenant utom 1 får utskicksdomänen (flow_utskick_sender_domain) bara när den är en egen värd eller underdomän till en;
 * ett inledande «www.» på egna värdar tas bort först (kund.se gäller när tenanten har www.kund.se).
 * Skicka-vägens extra adresser (Return-Path, FeedbackForwardingEmailAddress, From/Sender i rå MIME) prövas med samma regel.
 *
 * @return array{ok:bool, reason:string} reason är domänen eller en kort orsak, aldrig hela adressen
 */
function flow_ses_sender_allowed(string $fromEmail, int $tenantId): array
{
    $parsed = flow_ses_sender_parse($fromEmail);
    if ($parsed === null) {
        return ['ok' => false, 'reason' => 'ogiltig adress'];
    }
    [$local, $domain] = $parsed;
    $shared = defined('FLOW_SHARED_HOSTS') ? array_map('strtolower', (array) FLOW_SHARED_HOSTS) : [];
    $shared[] = 'app.example.com';
    try {
        if (function_exists('flow_ses_outbound_config') && ($cfg = flow_ses_outbound_config()) !== []) {
            $shared[] = $cfg['domain'];
        }
    } catch (Throwable) {
    }
    $within = static fn (string $host): bool => $host !== '' && ($domain === $host || str_ends_with($domain, '.' . $host));
    if (in_array($domain, $shared, true)) {
        if ($tenantId === 1) {
            return ['ok' => true, 'reason' => $domain];
        }
        if (!function_exists('flow_ses_inbound_repo')) {
            require_once dirname(__DIR__) . '/ses_inbound.php';
        }
        try {
            $rows = flow_ses_inbound_repo()->listByTenant($tenantId);
        } catch (Throwable) {
            return ['ok' => false, 'reason' => 'uppslag misslyckades']; // fail-closed
        }
        foreach ($rows as $row) {
            if (strtolower(trim((string) ($row['local_part'] ?? ''))) === strtolower($local)) {
                return ['ok' => true, 'reason' => $domain];
            }
        }

        return ['ok' => false, 'reason' => $domain];
    }
    $own = [];
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO) {
        if (is_file(dirname(__DIR__) . '/tenants/TenantsRepository.php')) {
            require_once dirname(__DIR__) . '/tenants/TenantsRepository.php';
            try {
                $own = array_map('strtolower', (new FlowTenantsRepository($pdo))->ownHosts($tenantId, $shared));
            } catch (Throwable) {
            }
        }
    }
    $noWww = static fn (string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    $own = array_map($noWww, $own);
    if ($tenantId === flow_tenant_param()) {
        if (function_exists('flow_mail_sender_domain')) {
            try {
                $own[] = flow_mail_sender_domain();
            } catch (Throwable) {
            }
        }
        if (function_exists('flow_utskick_sender_domain')) {
            $ud = strtolower(flow_utskick_sender_domain());
            $inOwn = false;
            foreach ($own as $h) {
                $inOwn = $inOwn || ($h !== '' && ($ud === $h || str_ends_with($ud, '.' . $h)));
            }
            if ($tenantId === 1 || $inOwn) {
                $own[] = $ud;
            }
        }
    }
    foreach ($own as $host) {
        if (!in_array($host, $shared, true) && $within($host)) {
            return ['ok' => true, 'reason' => $domain];
        }
    }

    return ['ok' => false, 'reason' => $domain];
}

/**
 * Prövar alla avsändarfält i en SES v2-nyttolast mot flow_ses_sender_allowed: FromEmailAddress, FeedbackForwardingEmailAddress,
 * From/Sender/Return-Path i Simple.Headers och i rå MIME (Content.Raw, exakt en From-rubrik krävs). Vid nekan loggas bara
 * domän och tenant-id, och inget anrop ska göras.
 *
 * @param array<string, mixed> $payload
 * @return array{ok:bool, reason:string}
 */
function flow_ses_payload_sender_check(array $payload, int $tenantId): array
{
    $values = [];
    $from = $payload['FromEmailAddress'] ?? null;
    if (is_string($from)) {
        $values[] = $from;
    }
    if (is_string($payload['FeedbackForwardingEmailAddress'] ?? null)) {
        $values[] = $payload['FeedbackForwardingEmailAddress'];
    }
    foreach ((array) ($payload['Content']['Simple']['Headers'] ?? []) as $h) {
        if (is_array($h) && in_array(strtolower((string) ($h['Name'] ?? '')), ['from', 'sender', 'return-path'], true)) {
            $values[] = (string) ($h['Value'] ?? '');
        }
    }
    $rawData = $payload['Content']['Raw']['Data'] ?? null;
    $bad = !is_string($from) && !is_string($rawData); // ingen avsändare alls: SES väljer inte åt oss
    if (is_string($rawData)) {
        $mime = base64_decode($rawData, true);
        if ($mime === false) {
            $bad = true;
        } else {
            $head = (string) preg_split('/\r?\n\r?\n/', $mime, 2)[0];
            $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', $head); // vikta rubriker
            $froms = 0;
            foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
                if (preg_match('/^(From|Sender|Return-Path)\s*:\s*(.*)$/i', $line, $m) === 1) {
                    $froms += strtolower($m[1]) === 'from' ? 1 : 0;
                    $values[] = $m[2];
                }
            }
            $bad = $bad || $froms !== 1;
        }
    }
    $reason = $bad ? 'ogiltig avsändare' : '';
    foreach ($values as $v) {
        $r = flow_ses_sender_allowed($v, $tenantId);
        if (!$r['ok']) {
            $reason = $r['reason'];
            break;
        }
    }
    if ($reason === '') {
        return ['ok' => true, 'reason' => ''];
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('email', 'SES: avsändaren nekades av tenantskyddet (tenant ' . $tenantId . ', domän/orsak: ' . $reason . '). Inget har gått ut.');
    }

    return ['ok' => false, 'reason' => $reason];
}

/** @return array{0:string,1:string,2:string} */
function flow_ses_credentials(): array
{
    $access = flow_utskick_secret_get('ses', 'access_key_id');
    $secret = flow_utskick_secret_get('ses', 'secret_access_key');
    $session = flow_utskick_secret_get('ses', 'session_token');
    $own = flow_tenant_param() === 1; // Servergemensamma reserver (miljö, globaler, filer i data/) är kund 1:s.
    if ($own && $access === '') {
        $env = getenv('AWS_ACCESS_KEY_ID');
        $access = is_string($env) ? $env : '';
    }
    if ($own && $secret === '') {
        $env = getenv('AWS_SECRET_ACCESS_KEY');
        $secret = is_string($env) ? $env : '';
    }
    if ($own && $session === '') {
        $env = getenv('AWS_SESSION_TOKEN');
        $session = is_string($env) ? $env : '';
    }

    return [$access, $secret, $session];
}

function flow_ses_region(): string
{
    $region = function_exists('flow_utskick_setting') ? flow_utskick_setting('utskick_ses_region', '') : '';
    if ($region === '') {
        $env = getenv('AWS_REGION');
        $region = is_string($env) ? $env : '';
    }
    $region = strtolower(trim($region));
    if (preg_match('/^[a-z]{2}-[a-z]+-\d+$/', $region) !== 1) {
        return 'eu-north-1';
    }

    return $region;
}

function flow_ses_amz_date(): string
{
    $fixed = $GLOBALS['FLOW_UTSKICK_AMZ_DATE'] ?? null;
    if (is_string($fixed) && preg_match('/^\d{8}T\d{6}Z$/', $fixed) === 1) {
        return $fixed;
    }

    return gmdate('Ymd\THis\Z');
}

function flow_ses_address(string $email, string $name): string
{
    $email = trim(str_replace(["\r", "\n"], '', $email));
    $name = trim(str_replace(["\r", "\n", '"'], '', $name));
    if ($name === '') {
        return $email;
    }
    if (preg_match('/[^\x20-\x7E]/', $name) === 1) {
        // Icke-ASCII-namn kodas som encoded-word (RFC 2047), inte i citattecken.
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }

    return '"' . $name . '" <' . $email . '>';
}

function flow_ses_tag(string $value): string
{
    $value = preg_replace('/[^A-Za-z0-9_-]/', '', $value) ?? '';

    return substr($value, 0, 256);
}

/** @return array<string, mixed> */
function flow_ses_payload(FlowMailMessage $message): array
{
    $headerRows = [];
    foreach ($message->headers as $name => $value) {
        $name = trim((string) $name);
        $value = trim(str_replace(["\r", "\n"], '', (string) $value));
        if ($name === '' || $value === '' || preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1) {
            continue;
        }
        $headerRows[] = ['Name' => $name, 'Value' => $value];
    }
    $tags = [];
    foreach (['campaign_id', 'recipient_id'] as $key) {
        $value = flow_ses_tag((string) ($message->metadata[$key] ?? ''));
        if ($value !== '') {
            $tags[] = ['Name' => $key, 'Value' => $value];
        }
    }
    $simple = [
        'Subject' => ['Data' => $message->subject, 'Charset' => 'UTF-8'],
        'Body' => [
            'Html' => ['Data' => $message->html, 'Charset' => 'UTF-8'],
            'Text' => ['Data' => $message->text, 'Charset' => 'UTF-8'],
        ],
    ];
    if ($headerRows !== []) {
        $simple['Headers'] = $headerRows;
    }
    $payload = [
        'FromEmailAddress' => flow_ses_address($message->fromEmail, $message->fromName),
        'Destination' => ['ToAddresses' => [flow_ses_address($message->to, $message->toName)]],
        'Content' => ['Simple' => $simple],
    ];
    if ($message->replyTo !== '') {
        $payload['ReplyToAddresses'] = [flow_ses_address($message->replyTo, '')];
    }
    if ($tags !== []) {
        $payload['EmailTags'] = $tags;
    }
    $config = function_exists('flow_utskick_setting') ? trim(flow_utskick_setting('utskick_ses_config_set', '')) : '';
    if ($config !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $config) === 1) {
        $payload['ConfigurationSetName'] = $config;
    }

    return $payload;
}

/**
 * @param array<string, string> $headers lowercase name => value
 */
function flow_aws_sigv4_signature(
    string $method,
    string $uri,
    string $query,
    array $headers,
    string $body,
    string $secret,
    string $region,
    string $service,
    string $amzDate
): string {
    $canon = [];
    foreach ($headers as $name => $value) {
        $canon[strtolower(trim((string) $name))] = trim(preg_replace('/\s+/', ' ', (string) $value) ?? (string) $value);
    }
    ksort($canon);
    $canonHeaders = '';
    $signed = [];
    foreach ($canon as $name => $value) {
        $canonHeaders .= $name . ':' . $value . "\n";
        $signed[] = $name;
    }
    $payloadHash = hash('sha256', $body);
    $canonical = $method . "\n" . $uri . "\n" . $query . "\n" . $canonHeaders . "\n" . implode(';', $signed) . "\n" . $payloadHash;
    $scope = substr($amzDate, 0, 8) . '/' . $region . '/' . $service . '/aws4_request';
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
    $kDate = hash_hmac('sha256', substr($amzDate, 0, 8), 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', $service, $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

    return hash_hmac('sha256', $stringToSign, $kSigning);
}

/** Konfignyckeln `ses.campaign_topic_arn` i serverns config (kund 1). Tom = webhooken tar inte emot SES-händelser. Värdet skrivs aldrig ut. */
function flow_ses_campaign_topic_arn(): string
{
    if (flow_tenant_param() !== 1) {
        return ''; // som flow_utskick_providers_read(): serverns SES-inställningar är kund 1:s
    }
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $ses = is_array($cfg['ses'] ?? null) ? $cfg['ses'] : [];

    return trim((string) ($ses['campaign_topic_arn'] ?? ''));
}

final class FlowSesWebhook implements FlowMailWebhookNormalizer
{
    public function name(): string
    {
        return 'ses';
    }

    public function verify(array $request): bool
    {
        $payload = json_decode((string) ($request['body'] ?? ''), true);
        if (!is_array($payload)) {
            return false;
        }
        // Bara kampanjens ämne. Annars kan vem som helst med eget SNS-ämne spärra mottagare. Gäller alla SNS-typer.
        $topic = flow_ses_campaign_topic_arn();
        if ($topic === '' || !isset($payload['TopicArn']) || !is_string($payload['TopicArn']) || !hash_equals($topic, $payload['TopicArn'])) {
            error_log('utskick webhook ses: TopicArn avvisas (ingen konfigurerad eller fel ämne)');

            return false;
        }

        return flow_ses_sns_verify($payload);
    }

    public function normalize(array $payload): array
    {
        $event = flow_ses_event_body($payload);
        if ($event === null) {
            return [];
        }
        $kind = (string) ($event['eventType'] ?? $event['notificationType'] ?? '');
        $mail = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $messageId = (string) ($mail['messageId'] ?? '');
        $tags = is_array($mail['tags'] ?? null) ? $mail['tags'] : [];
        $campaign = (int) (is_array($tags['campaign_id'] ?? null) ? ($tags['campaign_id'][0] ?? 0) : ($tags['campaign_id'] ?? 0));
        $recipient = (int) (is_array($tags['recipient_id'] ?? null) ? ($tags['recipient_id'][0] ?? 0) : ($tags['recipient_id'] ?? 0));
        $destinations = [];
        if (is_array($mail['destination'] ?? null)) {
            foreach ($mail['destination'] as $email) {
                $destinations[] = (string) $email;
            }
        }
        $rows = [];
        $push = static function (string $type, string $email, string $at, string $reason) use (&$rows, $messageId, $campaign, $recipient): void {
            $email = flow_utskick_event_email($email);
            if ($type === '' || $email === '') {
                return;
            }
            $rows[] = [
                'type' => $type,
                'email' => $email,
                'provider_message_id' => $messageId,
                'campaign_id' => $campaign,
                'recipient_id' => $recipient,
                'at' => flow_utskick_event_stamp($at),
                'raw_reason' => flow_utskick_event_reason($reason),
            ];
        };
        if ($kind === 'Delivery') {
            $block = is_array($event['delivery'] ?? null) ? $event['delivery'] : [];
            $emails = is_array($block['recipients'] ?? null) ? $block['recipients'] : $destinations;
            foreach ($emails as $email) {
                $push('delivered', (string) $email, (string) ($block['timestamp'] ?? ''), '');
            }
        } elseif ($kind === 'Bounce') {
            $block = is_array($event['bounce'] ?? null) ? $event['bounce'] : [];
            $hard = strcasecmp((string) ($block['bounceType'] ?? ''), 'Permanent') === 0;
            $type = $hard ? 'bounce_hard' : 'bounce_soft';
            $reason = (string) ($block['bounceSubType'] ?? $block['bounceType'] ?? '');
            $people = is_array($block['bouncedRecipients'] ?? null) ? $block['bouncedRecipients'] : [];
            if ($people === []) {
                foreach ($destinations as $email) {
                    $push($type, $email, (string) ($block['timestamp'] ?? ''), $reason);
                }
            }
            foreach ($people as $person) {
                if (!is_array($person)) {
                    continue;
                }
                $why = (string) ($person['diagnosticCode'] ?? $reason);
                $push($type, (string) ($person['emailAddress'] ?? ''), (string) ($block['timestamp'] ?? ''), $why);
            }
        } elseif ($kind === 'Complaint') {
            $block = is_array($event['complaint'] ?? null) ? $event['complaint'] : [];
            $people = is_array($block['complainedRecipients'] ?? null) ? $block['complainedRecipients'] : [];
            if ($people === []) {
                foreach ($destinations as $email) {
                    $push('complaint', $email, (string) ($block['timestamp'] ?? ''), (string) ($block['complaintFeedbackType'] ?? ''));
                }
            }
            foreach ($people as $person) {
                if (!is_array($person)) {
                    continue;
                }
                $push('complaint', (string) ($person['emailAddress'] ?? ''), (string) ($block['timestamp'] ?? ''), (string) ($block['complaintFeedbackType'] ?? ''));
            }
        } elseif ($kind === 'Open') {
            $block = is_array($event['open'] ?? null) ? $event['open'] : [];
            $email = (string) ($destinations[0] ?? '');
            $push('open', $email, (string) ($block['timestamp'] ?? ''), '');
        } elseif ($kind === 'Click') {
            $block = is_array($event['click'] ?? null) ? $event['click'] : [];
            $email = (string) ($destinations[0] ?? '');
            $push('click', $email, (string) ($block['timestamp'] ?? ''), (string) ($block['link'] ?? ''));
        } elseif ($kind === 'Subscription') {
            $block = is_array($event['subscription'] ?? null) ? $event['subscription'] : [];
            if (!flow_ses_subscription_opt_out($block)) {
                return [];
            }
            $email = (string) ($destinations[0] ?? '');
            $push('unsubscribe', $email, (string) ($block['timestamp'] ?? ''), 'opt_out');
        }

        return $rows;
    }
}

/** @param array<string, mixed> $block */
function flow_ses_subscription_opt_out(array $block): bool
{
    $prefs = $block['newTopicPreferences'] ?? null;
    if (!is_array($prefs)) {
        return false;
    }
    if (!empty($prefs['unsubscribeAll'])) {
        return true;
    }
    $topics = $prefs['topicSubscriptionStatus'] ?? $prefs['topicPreferences'] ?? [];
    if (!is_array($topics)) {
        return false;
    }
    foreach ($topics as $topic) {
        if (!is_array($topic)) {
            continue;
        }
        if (strtoupper((string) ($topic['subscriptionStatus'] ?? '')) === 'OPT_OUT') {
            return true;
        }
    }

    return false;
}

/** @param array<string, mixed> $payload */
function flow_ses_event_body(array $payload): ?array
{
    if (isset($payload['eventType']) || isset($payload['notificationType'])) {
        return $payload;
    }
    if ((string) ($payload['Type'] ?? '') !== 'Notification') {
        return null;
    }
    $raw = $payload['Message'] ?? '';
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $event = json_decode($raw, true);

    return is_array($event) ? $event : null;
}

/** @param array<string, mixed> $message */
function flow_ses_sns_string_to_sign(array $message): string
{
    $type = (string) ($message['Type'] ?? '');
    if ($type === 'Notification') {
        $keys = ['Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type'];
        if (isset($message['Subject']) && (string) $message['Subject'] !== '') {
            $keys[] = 'Subject';
        }
    } elseif ($type === 'SubscriptionConfirmation' || $type === 'UnsubscribeConfirmation') {
        $keys = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
    } else {
        return '';
    }
    sort($keys);
    $out = '';
    foreach ($keys as $key) {
        if (!array_key_exists($key, $message)) {
            return '';
        }
        $out .= $key . "\n" . (string) $message[$key] . "\n";
    }

    return $out;
}

function flow_ses_aws_host(string $host): bool
{
    $host = strtolower($host);
    if ($host === 'amazonaws.com' || !str_ends_with($host, '.amazonaws.com')) {
        return false;
    }

    return preg_match('/^[a-z0-9.-]+\.amazonaws\.com$/', $host) === 1;
}

function flow_ses_cert_url_ok(string $url): bool
{
    if (preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return false;
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path === '' || !str_ends_with(strtolower($path), '.pem')) {
        return false;
    }

    return flow_ses_aws_host((string) ($parts['host'] ?? ''));
}

function flow_ses_subscribe_url_ok(string $url): bool
{
    if (preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return false;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));

    return preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host) === 1;
}

/** @param array<string, mixed> $message */
function flow_ses_sns_verify(array $message): bool
{
    if (!function_exists('openssl_verify')) {
        return false;
    }
    $version = (string) ($message['SignatureVersion'] ?? '');
    $algo = match ($version) {
        '1' => OPENSSL_ALGO_SHA1,
        '2' => OPENSSL_ALGO_SHA256,
        default => 0,
    };
    if ($algo === 0) {
        return false;
    }
    $certUrl = (string) ($message['SigningCertURL'] ?? $message['SigningCertUrl'] ?? '');
    if (!flow_ses_cert_url_ok($certUrl)) {
        return false;
    }
    $string = flow_ses_sns_string_to_sign($message);
    $signature = base64_decode((string) ($message['Signature'] ?? ''), true);
    if ($string === '' || !is_string($signature) || $signature === '') {
        return false;
    }
    $res = flow_utskick_http_request('GET', $certUrl, [], '');
    if (!empty($res['blocked']) || (int) ($res['code'] ?? 0) !== 200) {
        return false;
    }
    $pem = (string) ($res['body'] ?? '');
    if (!str_contains($pem, 'BEGIN CERTIFICATE')) {
        return false;
    }
    $ok = openssl_verify($string, $signature, $pem, $algo);

    return $ok === 1;
}

/** @param array<string, mixed> $message */
function flow_ses_confirm_subscription(array $message): bool
{
    $url = (string) ($message['SubscribeURL'] ?? '');
    if (!flow_ses_subscribe_url_ok($url)) {
        return false;
    }
    $res = flow_utskick_http_request('GET', $url, [], '');

    return empty($res['blocked']) && (int) ($res['code'] ?? 0) >= 200 && (int) ($res['code'] ?? 0) < 300;
}
