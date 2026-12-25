<?php

declare(strict_types=1);

require_once __DIR__ . '/mail_transport/contract.php';
require_once __DIR__ . '/mail_transport/ses.php';
require_once __DIR__ . '/mail_transport/http.php';
require_once __DIR__ . '/ses_inbound.php'; // flow_ses_inbound_repo: kundens adresser på app.example.com

/**
 * Instack-utgående via Amazon SES för kunder utan Microsoft Graph. Plattformens nycklar (inte kundens utskick-nycklar och
 * inte inbound-nycklarna). Avsändaren är kundens egen adress på app.example.com (ses_inbound_addresses).
 * Konfig: data/.private/secrets/ses-outbound.json (skrivs av deploy), annars config-nyckeln ses_outbound.
 * Nycklarna skrivs aldrig ut. Bilagor stöds inte (Simple-payload): de ger ett tydligt fel och inget mejl.
 */

const FLOW_SES_OUTBOUND_NOT_READY = 'Utgående mejl är inte klart för kontot ännu: ingen avsändare på app.example.com eller utgående SES saknas. Inget mejl har skickats.';

/** @return array{region:string, domain:string, access_key_id:string, secret_access_key:string}|array{} */
function flow_ses_outbound_config(): array
{
    $raw = [];
    $path = flow_data_dir() . '/secrets/ses-outbound.json';
    if (is_file($path) && is_readable($path)) {
        $json = json_decode((string) file_get_contents($path), true);
        $raw = is_array($json) ? $json : [];
    }
    if ($raw === [] && function_exists('flow_config')) {
        $cfg = flow_config();
        $raw = is_array($cfg) && is_array($cfg['ses_outbound'] ?? null) ? $cfg['ses_outbound'] : [];
    }
    $c = [
        'region' => strtolower(trim((string) ($raw['region'] ?? 'eu-north-1'))),
        'domain' => strtolower(trim((string) ($raw['domain'] ?? 'app.example.com'))),
        'access_key_id' => trim((string) ($raw['access_key_id'] ?? '')),
        'secret_access_key' => trim((string) ($raw['secret_access_key'] ?? '')),
    ];
    $ok = preg_match('/^[a-z]{2}-[a-z]+-\d+$/', $c['region']) === 1
        && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $c['domain']) === 1
        && $c['access_key_id'] !== '' && $c['secret_access_key'] !== '';

    return $ok ? $c : [];
}

/**
 * Avsändaren: kundens adress på domänen. Trådens ursprungliga mottagare väger först, annars första lokala delen (ORDER BY local_part).
 *
 * @param array{domain:string} $cfg
 * @param list<string> $preferred gemener
 */
function flow_ses_outbound_from(array $cfg, array $preferred): string
{
    // Kund med mejlvärd <slug>.flowstack.se: svaret går från kontakt@<värd> (svar landar i kundens inkorg via domänroutningen).
    $host = function_exists('flow_mail_customer_flow_host') ? flow_mail_customer_flow_host() : '';
    if ($host !== '') {
        return FLOW_SES_INBOUND_HOST_LOCAL . '@' . $host;
    }
    $locals = [];
    foreach (flow_ses_inbound_repo()->listByTenant(flow_tenant_param()) as $row) {
        $local = (string) ($row['local_part'] ?? '');
        if ($local !== '') {
            $locals[] = $local;
        }
    }
    foreach ($preferred as $addr) {
        $at = strrpos($addr, '@');
        if ($at !== false && substr($addr, $at + 1) === $cfg['domain'] && in_array(substr($addr, 0, $at), $locals, true)) {
            return $addr;
        }
    }

    return $locals === [] ? '' : $locals[0] . '@' . $cfg['domain'];
}

/**
 * Tenantens egna SES-avsändare som adress => bolag (gemener; bolag '' = inget eget bolag): raderna i ses_inbound_addresses på
 * konfigurerad domän samt kontakt@<kundvärd>. Tom när SES-konfigen är ofullständig, rutten är Graph (Flow, oförändrat) eller
 * tenanten saknar adresser. Raderna läses en gång per request och tenant (cache i $GLOBALS['_FLOW_SES_SENDER_MAP']).
 * Radadresserna ligger på den konfigurerade domänen och godkänns av flow_ses_sender_allowed av konstruktion; bara värdadressen kontrolleras.
 *
 * @return array<string,string>
 */
function flow_ses_outbound_tenant_sender_map(): array
{
    if (!function_exists('flow_system_mail_route') || flow_system_mail_route() === 'graph') {
        return [];
    }
    $cfg = flow_ses_outbound_config();
    if ($cfg === []) {
        return [];
    }
    $tenant = flow_tenant_param();
    $key = $tenant . '|' . $cfg['domain'];
    if (isset($GLOBALS['_FLOW_SES_SENDER_MAP'][$key])) {
        return $GLOBALS['_FLOW_SES_SENDER_MAP'][$key];
    }
    $map = [];
    foreach (flow_ses_inbound_repo()->listByTenant($tenant) as $row) {
        $local = strtolower(trim((string) ($row['local_part'] ?? '')));
        if ($local !== '') {
            $map[$local . '@' . $cfg['domain']] = trim((string) ($row['company'] ?? ''));
        }
    }
    $host = function_exists('flow_mail_customer_flow_host') ? flow_mail_customer_flow_host() : '';
    if ($host !== '') {
        $addr = FLOW_SES_INBOUND_HOST_LOCAL . '@' . strtolower($host);
        if (!isset($map[$addr]) && flow_ses_sender_allowed($addr, $tenant)['ok']) {
            $map[$addr] = '';
        }
    }

    return $GLOBALS['_FLOW_SES_SENDER_MAP'][$key] = $map;
}

/**
 * Visningsnamn för en av tenantens avsändaradresser, härlett ur DENNA tenants personer (ingen kundgren, ingen hårdkodning).
 * Första träff vinner: (1) flow_people() vars username, id, e-postens lokala del eller alias == adressens lokala del,
 * (2) kontolistans etikett (auth_users.label) för konto med samma lokala del, (3) unik förnamnsträff bland (1) och (2).
 * Inget namn eller fel: '' (bara adressen). Cache per request och tenant.
 */
function flow_ses_outbound_display_name(string $fromAddress): string
{
    $local = strtolower(trim(explode('@', $fromAddress, 2)[0]));
    if ($local === '') {
        return '';
    }
    $tenant = flow_tenant_param();
    $key = $tenant . '|' . $local;
    if (isset($GLOBALS['_FLOW_SES_DISPLAY_NAME'][$key])) {
        return $GLOBALS['_FLOW_SES_DISPLAY_NAME'][$key];
    }
    $name = '';
    try {
        $clean = static function (string $n): string {
            if (str_contains($n, '@')) {
                return ''; // ett namn som är en adress är inget namn
            }
            $n = (string) preg_replace('/[\x00-\x1F\x7F"<>@,;:\\\\\p{Cf}\x{2028}\x{2029}]/u', ' ', $n);
            $n = trim((string) preg_replace('/\s+/u', ' ', $n));
            if (mb_strlen($n) > 40) {
                $cut = mb_substr($n, 0, 40);
                $sp = mb_strrpos($cut, ' ');
                $n = $sp !== false && $sp > 0 ? mb_substr($cut, 0, $sp) : $cut;
            }
            // RFC 2047: ett encoded-word (=?UTF-8?B?..?= = 12 tecken runt base64) får vara högst 75 tecken.
            while ($n !== '' && !preg_match('/^[\x20-\x7E]*$/', $n) && strlen(base64_encode($n)) + 12 > 75) {
                $n = rtrim(mb_substr($n, 0, -1));
            }

            return $n;
        };
        $fold = static fn(string $s): string => function_exists('flow_fold_person') ? flow_fold_person($s) : strtolower($s);
        $lp = static fn(string $e): string => strtolower(trim(explode('@', $e, 2)[0]));
        $names = []; // alla namn för steg 3
        foreach (flow_people() as $row) {
            $n = $clean((string) ($row['name'] ?? ''));
            $names[] = $n;
            $keys = [strtolower((string) ($row['username'] ?? '')), strtolower((string) ($row['id'] ?? '')), $lp((string) ($row['email'] ?? ''))];
            foreach ([$row['alias'] ?? '', $row['aliases'] ?? ''] as $extra) {
                foreach (is_array($extra) ? $extra : explode(',', (string) $extra) as $a) {
                    $keys[] = strtolower(trim((string) $a));
                }
            }
            if ($name === '' && $n !== '' && in_array($local, $keys, true)) {
                $name = $n;
            }
        }
        $repo = function_exists('flow_login_settings_roles_repo') ? flow_login_settings_roles_repo() : null;
        foreach ($repo !== null ? $repo->accounts($tenant) : [] as $acc) {
            $n = $clean((string) ($acc['name'] ?? ''));
            $names[] = $n;
            if ($name === '' && $n !== '' && ($lp((string) ($acc['email'] ?? '')) === $local || $lp((string) ($acc['login_email'] ?? '')) === $local)) {
                $name = $n;
            }
        }
        if ($name === '') {
            $hits = [];
            foreach (array_unique(array_filter($names, static fn(string $n): bool => $n !== '')) as $n) {
                if ($fold($local) !== '' && $fold(explode(' ', $n, 2)[0]) === $fold($local)) {
                    $hits[] = $n;
                }
            }
            $name = count($hits) === 1 ? $hits[0] : '';
        }
        if ($name !== '' && str_contains($name, '@')) {
            $name = '';
        }
    } catch (Throwable) {
        $name = '';
    }

    return $GLOBALS['_FLOW_SES_DISPLAY_NAME'][$key] = $name;
}

/** @return list<string> */
function flow_ses_outbound_tenant_senders(): array
{
    return array_keys(flow_ses_outbound_tenant_sender_map());
}

/**
 * Avsändare användaren får välja: adresser utan eget bolag eller med ett av användarens bolag.
 *
 * @param list<string> $userCompanies
 * @return array<string,string> adress => bolag
 */
function flow_ses_outbound_user_senders(array $userCompanies): array
{
    return array_filter(flow_ses_outbound_tenant_sender_map(), static fn (string $co): bool => $co === '' || in_array($co, $userCompanies, true));
}

/**
 * Skickar ett mejl via SES med spärren som Graph-vägen: samma guard-opts (guard_mode, guard_template, guard_via, guard_actor).
 * Returnerar Graph-formen: ok, via 'ses', from. Saknas avsändare eller nycklar kastas ett allmänt fel.
 *
 * @param list<string> $cc
 * @param list<array<string, mixed>> $files
 * @param list<string> $preferred gemener, trådens ursprungliga mottagare
 * @param array<string, mixed> $opts
 * @return array<string, mixed>
 */
function flow_ses_outbound_send(string $to, array $cc, string $subject, string $text, array $files, array $preferred, string $inReplyTo, array $opts): array
{
    // Samma förkontroller som flow_graph_send (src/inkorg_graph.php), före avsändare, HTTP och spärren.
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail($to, $cc, $opts);
        if (!empty($mail['block_to'])) {
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead'];
        }
        $cc = $mail['cc'];
        $opts = $mail['opts'];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte', 'sent' => 0];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send($to, $cc, 'ses-send');
        if ($why !== '') {
            return ['ok' => false, 'error' => $why];
        }
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('mail');
        return ['ok' => false, 'error' => 'Mejl är avstängt under sammanslagning och import.'];
    }
    if (!flow_inkorg_send_enabled()) {
        return ['ok' => false, 'error' => 'Skicka är avstängt.'];
    }
    $cfg = flow_ses_outbound_config();
    if ($cfg === []) {
        $from = '';
    } elseif (isset($opts['from_exact'])) {
        // Exakt vald avsändare: bara om den är en av tenantens egna, annars som saknad avsändare.
        $want = strtolower(trim((string) $opts['from_exact']));
        $from = in_array($want, flow_ses_outbound_tenant_senders(), true) ? $want : '';
    } else {
        $from = flow_ses_outbound_from($cfg, $preferred);
    }
    if ($from === '') {
        throw new InvalidArgumentException(FLOW_SES_OUTBOUND_NOT_READY);
    }
    if (!flow_ses_sender_allowed($from, flow_tenant_param())['ok']) {
        flow_ses_payload_sender_check(['FromEmailAddress' => $from], flow_tenant_param()); // loggar domän och tenant
        return ['ok' => false, 'error' => FLOW_SES_SENDER_REFUSED, 'sender_refused' => true];
    }
    if ($files !== []) {
        throw new InvalidArgumentException('Bilagor kan inte skickas här ännu. Inget mejl har skickats.');
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Fel mottagare eller bolag.'];
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $gate = flow_send_guard_gate('email', $to, $text, [
            'template' => (string) ($opts['guard_template'] ?? 'svar'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => '',
            'handler' => 'ses_outbound',
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            $stopped = is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
            return $stopped;
        }
    }
    try {
        if (function_exists('flow_inbox_mail_take')) {
            $taken = flow_inbox_mail_take(['channel' => 'ses', 'op' => 'send', 'to' => $to, 'subject' => $subject, 'from' => $from]);
            if ($taken !== null) {
                return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $taken) : $taken;
            }
        }
        $out = flow_ses_outbound_post($cfg, $from, $to, $cc, $subject, $text, $inReplyTo, flow_ses_outbound_display_name($from));

        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

/**
 * SigV4-signerad POST till SES v2. Payload och signering som utskicket (flow_ses_payload, flow_aws_sigv4_signature).
 * HTTP byts i test via $GLOBALS['FLOW_SES_OUTBOUND_HTTP'] (fn(method, url, headers, body): array).
 *
 * @param array{region:string, domain:string, access_key_id:string, secret_access_key:string} $cfg
 * @param list<string> $cc
 * @return array<string, mixed>
 */
function flow_ses_outbound_post(array $cfg, string $from, string $to, array $cc, string $subject, string $text, string $inReplyTo, string $fromName = ''): array
{
    // Ingen egen Message-ID: SES v2 Simple avvisar den rubriken (400 «Header <Message-ID> is not supported») och sätter den själv.
    $headers = [];
    if ($inReplyTo !== '') {
        $headers['In-Reply-To'] = $inReplyTo;
        $headers['References'] = $inReplyTo;
    }
    $message = new FlowMailMessage($to, '', $from, $fromName, '', $subject, '', $text, $headers, []);
    $payload = flow_ses_payload($message);
    unset($payload['Content']['Simple']['Body']['Html']); // tom HTML-del: bara text
    if ($cc !== []) {
        $payload['Destination']['CcAddresses'] = array_map(static fn(string $a): string => flow_ses_address($a, ''), $cc);
    }

    return flow_ses_outbound_request($cfg, $payload, $from);
}

/**
 * SigV4-signerat anrop med färdig nyttolast till SES v2. Samma svar för alla anropare. Avsändaren prövas först mot tenantregeln
 * (flow_ses_sender_allowed) och nekas den görs inget anrop. Ingen reservavsändare: ett anrop, ett svar.
 *
 * @param array{region:string, domain:string, access_key_id:string, secret_access_key:string} $cfg
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function flow_ses_outbound_request(array $cfg, array $payload, string $from): array
{
    $rule = flow_ses_payload_sender_check($payload, flow_tenant_param());
    if (!$rule['ok'] || !flow_ses_sender_allowed($from, flow_tenant_param())['ok']) {
        return ['ok' => false, 'error' => FLOW_SES_SENDER_REFUSED, 'status' => 0, 'aws_type' => '', 'aws_message' => '', 'sender_refused' => true];
    }
    $host = 'email.' . $cfg['region'] . '.amazonaws.com';
    $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $amzDate = flow_ses_amz_date();
    $hash = hash('sha256', $body);
    $signed = [
        'content-type' => 'application/json',
        'host' => $host,
        'x-amz-content-sha256' => $hash,
        'x-amz-date' => $amzDate,
    ];
    ksort($signed);
    $sig = flow_aws_sigv4_signature('POST', '/v2/email/outbound-emails', '', $signed, $body, $cfg['secret_access_key'], $cfg['region'], 'ses', $amzDate);
    $scope = substr($amzDate, 0, 8) . '/' . $cfg['region'] . '/ses/aws4_request';
    $reqHeaders = [
        'Content-Type: application/json',
        'Host: ' . $host,
        'X-Amz-Date: ' . $amzDate,
        'X-Amz-Content-Sha256: ' . $hash,
        'Authorization: AWS4-HMAC-SHA256 Credential=' . $cfg['access_key_id'] . '/' . $scope . ', SignedHeaders=' . implode(';', array_keys($signed)) . ', Signature=' . $sig,
    ];
    $url = 'https://' . $host . '/v2/email/outbound-emails';
    $fn = $GLOBALS['FLOW_SES_OUTBOUND_HTTP'] ?? null;
    $res = is_callable($fn) ? $fn('POST', $url, $reqHeaders, $body) : flow_utskick_http_request('POST', $url, $reqHeaders, $body, 'ses');
    $decoded = json_decode((string) ($res['body'] ?? ''), true);
    $id = is_array($decoded) ? (string) ($decoded['MessageId'] ?? '') : '';
    $code = (int) ($res['code'] ?? 0);
    if (empty($res['blocked']) && $code === 200 && $id !== '') {
        return ['ok' => true, 'via' => 'ses', 'from' => $from, 'message_id' => flow_ses_outbound_message_id($id, (string) $cfg['region']), 'ses_message_id' => $id];
    }
    if (!empty($res['blocked'])) {
        return ['ok' => false, 'error' => 'ses ' . $code . ' blockerad', 'status' => $code, 'aws_type' => '', 'aws_message' => ''];
    }
    // AWS-felets typ och meddelande, kort och utan adresser. Aldrig nycklar, signatur eller nyttolast.
    $hdrs = is_array($res['headers'] ?? null) ? array_change_key_case($res['headers'], CASE_LOWER) : [];
    $type = (string) (is_array($decoded) ? ($decoded['__type'] ?? $decoded['Type'] ?? '') : '');
    $type = $type !== '' ? $type : (string) ($hdrs['x-amzn-errortype'] ?? '');
    $type = (string) preg_replace('/[^A-Za-z0-9_.]/', '', explode(':', (string) preg_replace('/^.*#/', '', $type))[0]);
    $msg = (string) (is_array($decoded) ? ($decoded['message'] ?? $decoded['Message'] ?? '') : '');
    $msg = (string) preg_replace('/arn:[^\s,;]+/i', '<arn>', $msg);
    $msg = (string) preg_replace('/\b\d{12}\b/', '<konto>', $msg);
    $msg = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\s<>"\']+@[^\s<>"\']+/', '<adress>', $msg)));
    $msg = mb_strlen($msg) > 160 ? mb_substr($msg, 0, 160) . '…' : $msg;
    $detail = trim($type . ($msg !== '' ? ': ' . $msg : ''));

    return ['ok' => false, 'error' => 'ses ' . $code . ($detail !== '' ? ' ' . $detail : ''), 'status' => $code, 'aws_type' => substr($type, 0, 60), 'aws_message' => $msg];
}

/** Message-ID-huvudet SES sätter på mejlet: `<MessageId>@<host>` (us-east-1 → email.amazonses.com, annars <region>.amazonses.com). Utan vinkelparenteser. */
function flow_ses_outbound_message_id(string $id, string $region): string
{
    $region = strtolower($region);
    return $id . '@' . ($region === 'us-east-1' ? 'email' : $region) . '.amazonses.com';
}

/**
 * Systemmejl (src/system_mail.php) via SES för kunder utan Graph: Simple (Html och Text) utan bilagor, Raw (MIME) med bilagor.
 * Reply-To är bolaget. Rubrikvärden rensas från styrtecken, så ingen rubrik kan injiceras. Ingen reservavsändare: nekas avsändardomänen
 * av SES eller av tenantregeln är felet slutgiltigt. Svaret har samma form som flow_ses_outbound_post.
 *
 * @param array{region:string, domain:string, access_key_id:string, secret_access_key:string} $cfg
 * @param list<string> $cc
 * @param list<array<string, mixed>> $attachments flow_system_mail_attachments-form (filename, content_type, content)
 * @param array<string, string> $headers extra rubriker, namn => värde
 * @return array<string, mixed>
 */
function flow_ses_outbound_system_post(array $cfg, string $from, string $fromName, string $to, array $cc, string $replyTo, string $subject, string $text, string $html, array $attachments, array $headers): array
{
    $clean = static fn (string $v): string => trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));
    $fromName = $clean($fromName);
    $subject = $clean($subject);
    $replyTo = $clean($replyTo);
    $headerRows = [];
    foreach ($headers as $name => $value) {
        $name = $clean((string) $name);
        $value = $clean((string) $value);
        if ($name !== '' && $value !== '' && preg_match('/^[A-Za-z0-9-]+$/', $name) === 1) {
            $headerRows[$name] = $value;
        }
    }
    $build = static function (string $sender) use ($to, $cc, $replyTo, $subject, $text, $html, $attachments, $headerRows, $fromName): array {
        $payload = flow_ses_payload(new FlowMailMessage($to, '', $sender, $fromName, $replyTo, $subject, $html, $text, $headerRows, []));
        if ($attachments === []) {
            // Simple: Html och Text, tom del utelämnas.
            $body = &$payload['Content']['Simple']['Body'];
            if ($html === '') {
                unset($body['Html']);
            }
            if ($text === '') {
                unset($body['Text']);
            }
        } else {
            // Raw: rubriker och Reply-To står i MIME, så de övre Simple-fälten tas bort.
            unset($payload['Content'], $payload['ReplyToAddresses'], $payload['EmailTags']);
            $payload['Content'] = ['Raw' => ['Data' => base64_encode(flow_ses_outbound_mime($sender, $fromName, $to, $cc, $replyTo, $subject, $text, $html, $attachments, $headerRows))]];
        }
        if ($cc !== []) {
            $payload['Destination']['CcAddresses'] = array_map(static fn(string $a): string => flow_ses_address($a, ''), $cc);
        }

        return $payload;
    };
    return flow_ses_outbound_request($cfg, $build($from), $from);
}

/** MIME för Raw-utskick: multipart/mixed med multipart/alternative (text och html) och base64-bilagor. */
function flow_ses_outbound_mime(string $from, string $fromName, string $to, array $cc, string $replyTo, string $subject, string $text, string $html, array $attachments, array $headers): string
{
    $mixed = 'mx' . bin2hex(random_bytes(12));
    $alt = 'alt' . bin2hex(random_bytes(12));
    $b64 = static fn (string $s): string => rtrim(chunk_split(base64_encode($s), 76, "\r\n"));
    $head = ['From' => flow_ses_address($from, $fromName), 'To' => flow_ses_address($to, '')];
    if ($cc !== []) {
        $head['Cc'] = implode(', ', array_map(static fn(string $a): string => flow_ses_address($a, ''), $cc));
    }
    if ($replyTo !== '') {
        $head['Reply-To'] = flow_ses_address($replyTo, '');
    }
    $head['Subject'] = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $head['Date'] = gmdate('D, d M Y H:i:s') . ' +0000';
    $head['MIME-Version'] = '1.0';
    $head += $headers;
    $head['Content-Type'] = 'multipart/mixed; boundary="' . $mixed . '"';
    $out = '';
    foreach ($head as $name => $value) {
        $out .= $name . ': ' . $value . "\r\n";
    }
    $out .= "\r\n--{$mixed}\r\nContent-Type: multipart/alternative; boundary=\"{$alt}\"\r\n\r\n";
    $out .= "--{$alt}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($text) . "\r\n";
    $out .= "--{$alt}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($html) . "\r\n";
    $out .= "--{$alt}--\r\n";
    foreach ($attachments as $i => $att) {
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/', '_', basename((string) ($att['filename'] ?? $att['fileName'] ?? '')));
        $name = trim($name, ". ") !== '' ? mb_substr($name, 0, 150) : 'bilaga-' . ($i + 1);
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $name);
        $type = (string) ($att['content_type'] ?? $att['mimeType'] ?? 'application/octet-stream');
        if (preg_match('/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i', $type) !== 1) {
            $type = 'application/octet-stream';
        }
        $out .= "--{$mixed}\r\nContent-Type: {$type}; name=\"{$ascii}\"\r\nContent-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name)
            . "\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64((string) ($att['content'] ?? '')) . "\r\n";
    }

    return $out . "--{$mixed}--\r\n";
}

/**
 * Trådens mottagare på kundens domän (gemener) och senaste inkommande Message-ID. Används för trådning och avsändarval.
 *
 * @param array<string, mixed> $thread
 * @return array{0:list<string>, 1:string}
 */
function flow_ses_outbound_thread_refs(array $thread): array
{
    $preferred = [];
    $inReplyTo = '';
    foreach (array_reverse((array) ($thread['messages'] ?? [])) as $m) {
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        if (flow_inkorg_mailbox_address($from)) {
            continue;
        }
        // Styrtecken och blanksteg bort: ett Message-ID med radbrytning får inte in i headern.
        $mid = preg_replace('/[\x00-\x1f\x7f<>\s]+/', '', (string) ($m['message_id'] ?? ''));
        if ($inReplyTo === '' && $mid !== '') {
            $inReplyTo = '<' . $mid . '>';
        }
        if (preg_match_all('/[a-z0-9._+\-]+@[a-z0-9.\-]+/', mb_strtolower((string) ($m['to'] ?? '')), $hits) > 0) {
            array_push($preferred, ...$hits[0]);
        }
    }

    return [array_values(array_unique($preferred)), $inReplyTo];
}
