<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/mail_system/MailSystemRepository.php';

/**
 * Hook mail.send_system: systemmejl till exakt en mottagare, bara via Microsoft Graph.
 * Används av AgentApi för Ellevio-fullmaktsinbjudningar och signeringslänkar.
 *
 * Ordning: POST och token, validering, uppslag (kontakt, fullmakt), spärr och testläge
 * (läsande), idempotens, hastighetsgräns, reservation, Graph, utfall.
 * Allt utskick går genom befintliga hjälpare och därmed genom src/send_guard*.
 * Ämne, brödtext och token sparas aldrig i tabellen eller loggen.
 */

const FLOW_MAIL_SYSTEM_ACTION = 'mail.send_system';
const FLOW_MAIL_SYSTEM_MAX_BYTES = 262144;
const FLOW_MAIL_SYSTEM_PENDING_SECONDS = 120;

/**
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function flow_mail_system_fail(int $status, string $error, array $extra = []): array
{
    return ['ok' => false, 'action' => FLOW_MAIL_SYSTEM_ACTION, 'error' => $error, 'status' => $status] + $extra;
}

/** Konfigurerade nycklar. Alla icke-tomma räknas. */
function flow_mail_system_keys(): array
{
    $keys = [];
    $cfg = flow_config()['mail_system_token'] ?? '';
    if (is_string($cfg) && trim($cfg) !== '') {
        $keys[] = trim($cfg);
    }
    $path = flow_data_file('secrets/mail-system-webhook.json');
    if (is_file($path) && is_readable($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        $key = is_array($decoded) && is_string($decoded['key'] ?? null) ? trim($decoded['key']) : '';
        if ($key !== '') {
            $keys[] = $key;
        }
    }
    if (function_exists('flow_agent_api_ellevio_fullmakt_webhook_secret')) {
        $secret = flow_agent_api_ellevio_fullmakt_webhook_secret();
        $key = is_array($secret) && is_string($secret['key'] ?? null) ? trim($secret['key']) : '';
        if ($key !== '') {
            $keys[] = $key;
        }
    }

    return array_values(array_unique($keys));
}

function flow_mail_system_authorized(): bool
{
    foreach (flow_mail_system_keys() as $key) {
        if (flow_incoming_token_ok($key)) {
            return true;
        }
    }

    return false;
}

/**
 * Egna avsändaradresser (gemener): bolagsbrevlådor och personalens brevlådor.
 *
 * @return array<string, array{kind: string, company: string}>
 */
function flow_mail_system_senders(): array
{
    $out = [];
    foreach (function_exists('flow_gp_staff_emails') ? flow_gp_staff_emails() : [] as $email => $info) {
        $out[strtolower(trim((string) $email))] = ['kind' => 'staff', 'company' => (string) ($info['company'] ?? '')];
    }
    foreach (flow_graph_mailboxes() as $company => $email) {
        $out[strtolower(trim((string) $email))] = ['kind' => 'company', 'company' => (string) $company];
    }

    return $out;
}

function flow_mail_system_nonempty(mixed $value): bool
{
    if ($value === null || $value === false) {
        return false;
    }
    if (is_string($value)) {
        return trim($value) !== '';
    }
    if (is_array($value)) {
        return $value !== [];
    }

    return true;
}

function flow_mail_system_truthy(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 'true';
}

/** @return array{ok: bool, error?: string, v?: array<string, mixed>} */
function flow_mail_system_validate(array $in): array
{
    $bad = static fn(string $error): array => ['ok' => false, 'error' => $error];

    foreach (['cc', 'bcc', 'recipients'] as $field) {
        if (flow_mail_system_nonempty($in[$field] ?? null)) {
            return $bad('Högst en mottagare per anrop.');
        }
    }
    $to = $in['to'] ?? null;
    if (!is_string($to) || $to === '' || preg_match('/[,;<>\s]/', $to) === 1 || strlen($to) > 254
        || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return $bad('Mottagaren måste vara exakt en giltig e-postadress.');
    }

    $from = $in['from'] ?? ($in['from_email'] ?? null);
    if (!is_string($from) || preg_match('/[\r\n<>]/', $from) === 1) {
        return $bad('Avsändaren är inte tillåten.');
    }
    $from = strtolower(trim($from));
    $sender = flow_mail_system_senders()[$from] ?? null;
    if ($sender === null || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        return $bad('Avsändaren är inte tillåten.');
    }
    $fromName = $in['from_name'] ?? '';
    if (!is_string($fromName)) {
        return $bad('Avsändarnamnet måste vara text.');
    }
    $fromName = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $fromName)), 0, 120);

    $subject = $in['subject'] ?? null;
    if (!is_string($subject) || trim($subject) === '' || preg_match('/[\r\n]/', $subject) === 1 || mb_strlen($subject) > 255) {
        return $bad('Ämnet måste vara en rad på 1 till 255 tecken.');
    }

    $html = '';
    $text = '';
    $body = $in['body'] ?? null;
    if (is_array($body)) {
        $html = $body['html'] ?? '';
        $text = $body['text'] ?? '';
    } elseif (is_string($body)) {
        $format = $in['body_type'] ?? ($in['format'] ?? '');
        if (!is_string($format) || !in_array(strtolower(trim($format)), ['', 'text', 'html'], true)) {
            return $bad('Brödtextens format måste vara text eller html.');
        }
        $asHtml = strtolower(trim($format)) === 'html' || flow_mail_system_truthy($in['is_html'] ?? false);
        $html = $asHtml ? $body : '';
        $text = $asHtml ? '' : $body;
    } elseif ($body !== null) {
        return $bad('Brödtexten måste vara text eller ett objekt.');
    }
    if ($html === '' || $html === null) {
        $html = $in['html'] ?? '';
    }
    if ($text === '' || $text === null) {
        $text = $in['text'] ?? '';
    }
    if (!is_string($html) || !is_string($text)) {
        return $bad('Brödtexten måste vara text.');
    }
    if (trim($html) === '' && trim($text) === '') {
        return $bad('Brödtext saknas.');
    }
    if (strlen($html) + strlen($text) > FLOW_MAIL_SYSTEM_MAX_BYTES) {
        return $bad('Brödtexten är för stor.');
    }

    $contactRaw = $in['contact_id'] ?? ($in['kontakt_id'] ?? '');
    if (!is_string($contactRaw) && !is_int($contactRaw)) {
        return $bad('Ogiltigt contact_id.');
    }
    $contactId = trim((string) $contactRaw);
    if ($contactId !== '' && preg_match('/^[A-Za-z0-9._:\-]{1,64}$/', $contactId) !== 1) {
        return $bad('Ogiltigt contact_id.');
    }
    $tokenRaw = $in['fullmakt_token'] ?? '';
    if (!is_string($tokenRaw)) {
        return $bad('Ogiltig fullmakt_token.');
    }
    $fullmaktToken = trim($tokenRaw);
    if ($fullmaktToken !== '' && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $fullmaktToken) !== 1) {
        return $bad('Ogiltig fullmakt_token.');
    }

    $dry = flow_mail_system_truthy($in['dry'] ?? false) || (string) ($_GET['dry'] ?? '') === '1';
    $keyRaw = $in['idempotency_key'] ?? '';
    if (!is_string($keyRaw)) {
        return $bad('Ogiltig idempotency_key.');
    }
    $key = trim($keyRaw);
    if ($key === '' && !$dry) {
        return $bad('idempotency_key krävs.');
    }
    if ($key !== '' && preg_match('/^[A-Za-z0-9._:\-]{1,128}$/', $key) !== 1) {
        return $bad('Ogiltig idempotency_key.');
    }

    $isHtml = trim($html) !== '';
    $to = trim($to);

    return ['ok' => true, 'v' => [
        'to' => $to,
        'from' => $from,
        'from_name' => $fromName,
        'sender' => $sender,
        'subject' => $subject,
        'html' => $html,
        'text' => $text,
        'is_html' => $isHtml,
        'contact_id' => $contactId,
        'fullmakt_token' => $fullmaktToken,
        'dry' => $dry,
        'key' => $key,
        'request_hash' => hash('sha256', $from . '|' . strtolower($to) . '|' . $subject . '|' . ($isHtml ? 'html' : 'text') . '|' . hash('sha256', $html . "\0" . $text)),
    ]];
}

function flow_mail_system_now(): DateTimeImmutable
{
    $stamp = isset($GLOBALS['_FLOW_MAIL_SYSTEM_NOW']) ? (int) $GLOBALS['_FLOW_MAIL_SYSTEM_NOW'] : time();

    return (new DateTimeImmutable('@' . $stamp))->setTimezone(new DateTimeZone('Europe/Stockholm'));
}

function flow_mail_system_sql_time(DateTimeImmutable $at, int $secondsBack = 0): string
{
    return $at->modify('-' . $secondsBack . ' seconds')->format('Y-m-d H:i:s');
}

function flow_mail_system_mask_token(string $token): string
{
    if ($token === '') {
        return '';
    }

    return substr($token, 0, strlen($token) > 8 ? 6 : 2) . '***';
}

function flow_mail_system_repo(): ?MailSystemRepository
{
    try {
        $pdo = flow_store()->pdo();
    } catch (Throwable) {
        return null;
    }

    return $pdo instanceof PDO ? MailSystemRepository::on($pdo) : null;
}

/** Säker logg: tid, avsändare, maskad mottagare, kopplingar, väg, status och felkod. */
function flow_mail_system_log(array $v, string $path, string $status, string $errorCode = ''): void
{
    if (!function_exists('flow_log_line_append_raw')) {
        return;
    }
    $line = json_encode([
        'at' => flow_mail_system_now()->format('Y-m-d H:i:s'),
        'from' => (string) $v['from'],
        'to' => flow_system_mail_mask((string) $v['to']),
        'contact_id' => (string) $v['contact_id'],
        'fullmakt_token' => flow_mail_system_mask_token((string) $v['fullmakt_token']),
        'path' => $path,
        'status' => $status,
        'error_code' => $errorCode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($line)) {
        flow_log_line_append_raw('mail_system', $line);
    }
}

function flow_mail_system_graph_mocked(): bool
{
    return (isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']))
        || (isset($GLOBALS['FLOW_GRAPH_SEND']) && is_callable($GLOBALS['FLOW_GRAPH_SEND']));
}

/**
 * Spärr och testläge, bara läsning. Ger null när mejlet får gå vidare till grinden.
 * Själva grinden (send_guard_check) anropas bara av utskickskedjan, aldrig här.
 *
 * @param array<string, mixed> $v
 * @param array<string, mixed> $opts
 * @return array{reason: string, status: int, error: string}|null
 */
function flow_mail_system_precheck(array $v, array $opts): ?array
{
    $to = (string) $v['to'];
    $lead = is_array($opts['lead'] ?? null) ? $opts['lead'] : [];
    $leadSource = $lead + ['is_test' => !empty($opts['is_test'])];
    if (function_exists('flow_test_lead_customer_probe') && function_exists('flow_test_lead_strict')) {
        $customer = flow_test_lead_customer_probe($leadSource);
        $probe = flow_test_lead_strict($customer);
        if (!empty($probe['test'])) {
            return ['reason' => 'testlage', 'status' => 200, 'error' => 'Testläge: inget skickas.'];
        }
    }
    if (function_exists('flow_test_lead_match') && !empty(flow_test_lead_match(['email' => $to])['test'])) {
        return ['reason' => 'testlage', 'status' => 200, 'error' => 'Testläge: inget skickas.'];
    }
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return ['reason' => 'pausat', 'status' => 503, 'error' => 'Utskicket är pausat.'];
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['reason' => 'omklassning', 'status' => 503, 'error' => 'Omklassning pågår. Utskick väntar.'];
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        return ['reason' => 'sammanslagning', 'status' => 503, 'error' => 'Utskick är avstängt under sammanslagning och import.'];
    }
    if (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($to)) {
        return ['reason' => 'leadkalla', 'status' => 422, 'error' => 'Mottagaren är en leadkälla.'];
    }
    if (function_exists('flow_send_guard_pdo') && function_exists('flow_send_guard_state')) {
        try {
            $guardPdo = flow_send_guard_pdo();
            if ($guardPdo instanceof PDO && (int) flow_send_guard_state($guardPdo)['killed'] === 1) {
                return ['reason' => 'nodstopp', 'status' => 503, 'error' => 'Automatiska utskick är stoppade.'];
            }
        } catch (Throwable) {
            return ['reason' => 'spar_sql', 'status' => 503, 'error' => 'Automatiska utskick är stoppade tills databasen svarar.'];
        }
    }
    $sender = (array) $v['sender'];
    if ($sender['kind'] === 'staff' && !flow_mail_system_graph_mocked() && (!function_exists('flow_gp_mail_on') || !flow_gp_mail_on())) {
        return ['reason' => 'personbrevlada_av', 'status' => 503, 'error' => 'Personbrevlådor är inte påslagna.'];
    }
    if (!flow_mail_system_graph_mocked() && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return ['reason' => 'graph_ej_kopplat', 'status' => 503, 'error' => 'Microsoft 365 är inte kopplat.'];
    }

    return null;
}

/**
 * Hastighetsgräns: rullande minut och timme. Läser bara.
 *
 * @return bool true = över gränsen
 */
function flow_mail_system_rate_limited(MailSystemRepository $repo, DateTimeImmutable $now): bool
{
    $perMin = max(1, (int) (flow_config()['mail_system_rate_limit_per_min'] ?? 20));
    $perHour = max(1, (int) (flow_config()['mail_system_rate_limit_per_hour'] ?? 200));

    return $repo->countSince(flow_mail_system_sql_time($now, 60)) >= $perMin
        || $repo->countSince(flow_mail_system_sql_time($now, 3600)) >= $perHour;
}

/**
 * Svar för en befintlig idempotensrad: replay, 409 eller null (raden är fri att ta).
 *
 * @param array<string, string> $row
 * @param array<string, mixed> $v
 * @return array<string, mixed>
 */
function flow_mail_system_existing(array $row, array $v, bool $dry): array
{
    if (!hash_equals($row['request_hash'], (string) $v['request_hash'])) {
        return flow_mail_system_fail(409, 'Idempotency-nyckeln har redan använts med annat innehåll.');
    }
    if (in_array($row['status'], ['sent', 'queued'], true)) {
        return [
            'ok' => true,
            'action' => FLOW_MAIL_SYSTEM_ACTION,
            'status' => 200,
            'dry' => $dry ? 1 : 0,
            'sent' => false,
            'would_send' => false,
            'idempotent_replay' => true,
            'queued' => $row['status'] === 'queued',
            'path' => $row['path'],
            'graph_id' => $row['graph_id'],
            'thread_id' => $row['thread_id'],
            'message_id' => $row['message_id'],
        ];
    }
    if ($row['status'] === 'uncertain') {
        return flow_mail_system_fail(409, 'Ett tidigare försök med samma nyckel är oklart. Kontrollera Skickat innan du försöker igen med ny nyckel.', ['uncertain' => true]);
    }

    return flow_mail_system_fail(409, 'Ett försök med samma nyckel pågår.', ['pending' => true]);
}

/**
 * Utskicket via befintliga Graph-hjälpare. Ingen annan utskicksväg.
 *
 * @param array<string, mixed> $v
 * @param array<string, mixed> $opts
 * @return array<string, mixed> resultat från hjälparen, plus path/thread_id
 */
function flow_mail_system_graph_send(array $v, array $opts): array
{
    $sender = (array) $v['sender'];
    $to = (string) $v['to'];
    $subject = (string) $v['subject'];
    $html = (string) $v['html'];
    $text = (string) $v['text'];
    $isHtml = (bool) $v['is_html'];
    $htmlBody = $isHtml ? $html : flow_system_mail_html($text);

    if ($sender['kind'] === 'staff') {
        $res = flow_gp_send((string) $v['from'], $to, $subject, $htmlBody, [], [], $opts);
        $res['path'] = 'graph_person';

        return $res;
    }

    $company = (string) $sender['company'];
    if (function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live($company)) {
        $res = flow_system_mail_send($opts + [
            'to' => $to,
            'subject' => $subject,
            'text' => $text,
            'html' => $isHtml ? $html : '',
            'company' => $company,
        ]);
        $res['path'] = 'graph';

        return $res;
    }

    $res = flow_outbound_graph_send($company, $to, $subject, $isHtml ? $html : $text, $isHtml, [], [], $opts);
    $res['path'] = 'inkorg';
    if (!empty($res['ok']) && empty($res['queued'])) {
        $plain = $text !== '' ? $text : trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $thread = '';
        try {
            $thread = flow_outbound_record($company, $res, $to, $subject, $plain, [
                'kind' => 'systemmejl',
                'tags' => ['systemmejl'],
                'job_type' => 'mail_system',
            ]);
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('mail_system', 'Skickat men inte sparat i Inkorgen: ' . $e::class);
            }
        }
        if ($thread !== '' && function_exists('flow_inbox_sent_record')) {
            $ref = trim((string) ($res['ref'] ?? $res['message_id'] ?? $res['graph_id'] ?? ''));
            flow_inbox_sent_record($thread, 'auto', 'system', 'system', [
                'from' => (string) ($res['from'] ?? $v['from']),
                'idem' => 'system|' . $thread . '|' . $ref,
            ]);
        }
        $res['thread_id'] = $thread;
    }

    return $res;
}

/** Oklart utfall: Graph kan ha tagit emot mejlet. */
function flow_mail_system_uncertain(array $res): bool
{
    if (!empty($res['uncertain']) || !empty($res['transport'])) {
        return true;
    }

    return empty($res['blocked']) && (string) ($res['error'] ?? '') === 'graph 0';
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed> svar med status (hook.php tar bort status och skickar den som HTTP-kod)
 */
function flow_mail_system_dispatch(array $input): array
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return flow_mail_system_fail(405, 'Använd POST.');
    }
    if (!flow_mail_system_authorized()) {
        return flow_mail_system_fail(401, 'Fel token.');
    }
    unset($input['token']);

    $parsed = flow_mail_system_validate($input);
    if (empty($parsed['ok'])) {
        return flow_mail_system_fail(422, (string) $parsed['error']);
    }
    $v = $parsed['v'];

    $opts = [
        'guard_mode' => 'auto',
        'guard_template' => $v['fullmakt_token'] !== '' ? 'fullmakt' : 'mail_system',
        'guard_via' => 'hook',
        'guard_actor' => 'hook:mail.send_system',
    ];
    if ($v['from_name'] !== '') {
        $opts['from_name'] = $v['from_name'];
    }
    if ($v['contact_id'] !== '' && function_exists('flow_kontakt_fetch')) {
        $contact = flow_kontakt_fetch($v['contact_id']);
        if (!is_array($contact)) {
            return flow_mail_system_fail(404, 'Kontakten finns inte.');
        }
        $emails = array_values(array_filter((array) ($contact['emails'] ?? []), 'is_scalar'));
        $isTest = !empty($contact['is_test']) || trim((string) ($contact['flag_reason'] ?? '')) !== '';
        foreach ((array) ($contact['owners'] ?? []) as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $emails[] = (string) ($owner['email'] ?? '');
            $isTest = $isTest || !empty($owner['is_test']) || trim((string) ($owner['flag_reason'] ?? '')) !== '';
        }
        if ($isTest) {
            // Bara det testkollen läser. Ingen annan kunddata följer med till spärrens kö.
            $opts['lead'] = [
                'email' => (string) ($contact['email'] ?? ''),
                'emails' => array_values(array_filter($emails, static fn($e): bool => is_scalar($e) && trim((string) $e) !== '')),
                'is_test' => true,
                'flag_reason' => (string) ($contact['flag_reason'] ?? ''),
            ];
        }
    }
    if ($v['fullmakt_token'] !== '') {
        if (!function_exists('fullmakt_load_doc')) {
            foreach (['bootstrap.php', 'store.php'] as $file) {
                $path = dirname(__DIR__) . '/fullmakt/lib/' . $file;
                if (is_file($path)) {
                    require_once $path;
                }
            }
        }
        $doc = function_exists('fullmakt_load_doc') ? fullmakt_load_doc($v['fullmakt_token']) : null;
        if (!is_array($doc)) {
            return flow_mail_system_fail(404, 'Fullmakten finns inte.');
        }
        if (function_exists('fullmakt_doc_is_test') && fullmakt_doc_is_test($doc)) {
            $opts['is_test'] = true;
        }
    }

    $repo = flow_mail_system_repo();
    if ($repo === null) {
        return flow_mail_system_fail(503, 'Databasen är upptagen. Försök igen om en stund.');
    }
    $now = flow_mail_system_now();
    $nowSql = flow_mail_system_sql_time($now);
    $staleSql = flow_mail_system_sql_time($now, FLOW_MAIL_SYSTEM_PENDING_SECONDS);
    $dry = (bool) $v['dry'];
    $key = (string) $v['key'];

    try {
        if ($key !== '') {
            $row = $repo->find($key);
            if ($row !== null) {
                // En gammal pending kan ha skickat före kraschen: oklar, aldrig ett nytt försök.
                $stale = $row['status'] === 'pending' && strcmp($row['created_at'], $staleSql) < 0;
                if ($stale) {
                    $row['status'] = 'uncertain';
                }
                if ($dry || !$stale) {
                    return flow_mail_system_existing($row, $v, $dry);
                }
            }
        }
        if (flow_mail_system_rate_limited($repo, $now)) {
            return flow_mail_system_fail(429, 'Hastighetsgräns nådd. Försök igen om en stund.', ['rate_limited' => true, 'retry_after' => 60]);
        }

        $blocked = flow_mail_system_precheck($v, $opts);
        if ($dry) {
            $out = [
                'ok' => true,
                'action' => FLOW_MAIL_SYSTEM_ACTION,
                'status' => 200,
                'dry' => 1,
                'sent' => false,
                'would_send' => $blocked === null,
                'from' => (string) $v['from'],
                'to' => flow_system_mail_mask((string) $v['to']),
                'format' => $v['is_html'] ? 'html' : 'text',
            ];
            if ($blocked !== null) {
                $out['reason'] = $blocked['reason'];
            }

            return $out;
        }
        if ($blocked !== null) {
            if ($blocked['status'] === 200) {
                flow_mail_system_log($v, '', 'skipped', $blocked['reason']);

                return [
                    'ok' => true,
                    'action' => FLOW_MAIL_SYSTEM_ACTION,
                    'status' => 200,
                    'sent' => false,
                    'skipped' => true,
                    'reason' => $blocked['reason'],
                ];
            }
            flow_mail_system_log($v, '', 'blocked', $blocked['reason']);

            return flow_mail_system_fail($blocked['status'], $blocked['error'], ['blocked' => true, 'reason' => $blocked['reason']]);
        }

        $reserved = $repo->reserve([
            'idem_key' => $key,
            'request_hash' => (string) $v['request_hash'],
            'from_addr' => (string) $v['from'],
            'to_hash' => hash('sha256', strtolower((string) $v['to'])),
            'contact_id' => (string) $v['contact_id'],
            'fullmakt_token' => flow_mail_system_mask_token((string) $v['fullmakt_token']),
        ], $nowSql, $staleSql);
    } catch (Throwable $e) {
        return flow_mail_system_exception($e, 'förberedelse');
    }
    if ($reserved['state'] !== 'go') {
        return is_array($reserved['row'])
            ? flow_mail_system_existing($reserved['row'], $v, false)
            : flow_mail_system_fail(409, 'Ett försök med samma nyckel pågår.', ['pending' => true]);
    }

    // Ingen transaktion är öppen härifrån. Graph-anropet hålls inte av databasen.
    $res = [];
    try {
        $res = flow_mail_system_graph_send($v, $opts);
    } catch (Throwable $e) {
        $repo->markUncertain($key, 'undantag', $nowSql);
        flow_mail_system_log($v, '', 'uncertain', 'undantag');

        return flow_mail_system_exception($e, 'utskick', ['uncertain' => true]);
    }
    $path = (string) ($res['path'] ?? '');

    try {
        if (!empty($res['ok'])) {
            $queued = !empty($res['queued']);
            $fields = [
                'path' => $queued ? 'queued' : $path,
                'graph_id' => (string) ($res['graph_id'] ?? ''),
                'thread_id' => (string) ($res['thread_id'] ?? ''),
                'message_id' => (string) ($res['message_id'] ?? ''),
            ];
            $repo->markDone($key, $queued ? 'queued' : 'sent', $fields, $nowSql);
            flow_mail_system_log($v, $fields['path'], $queued ? 'queued' : 'sent');

            return [
                'ok' => true,
                'action' => FLOW_MAIL_SYSTEM_ACTION,
                'status' => 200,
                'sent' => !$queued,
                'queued' => $queued,
            ] + $fields;
        }
        if (flow_mail_system_uncertain($res)) {
            $repo->markUncertain($key, 'graph_oklart', $nowSql);
            flow_mail_system_log($v, $path, 'uncertain', 'graph_oklart');

            return flow_mail_system_fail(502, 'Det är oklart om mejlet skickades. Kontrollera Skickat innan du försöker igen med ny nyckel.', ['uncertain' => true]);
        }
        $repo->release($key);
        $error = (string) ($res['error'] ?? '');
        if (!empty($res['skipped']) || str_contains($error, 'test lead') || str_contains($error, 'Testmottagare')) {
            flow_mail_system_log($v, $path, 'skipped', 'testlage');

            return ['ok' => true, 'action' => FLOW_MAIL_SYSTEM_ACTION, 'status' => 200, 'sent' => false, 'skipped' => true, 'reason' => 'testlage'];
        }
        if (!empty($res['blocked']) || preg_match('/stoppade|pausat|omklassning|sammanslagning/u', $error) === 1) {
            flow_mail_system_log($v, $path, 'blocked', 'sparr');

            return flow_mail_system_fail(503, 'Utskicket är stoppat just nu. Försök igen senare.', ['blocked' => true, 'reason' => 'sparr']);
        }
        flow_mail_system_log($v, $path, 'failed', 'graph_fel');

        return flow_mail_system_fail(502, 'Mejlet kunde inte skickas via Microsoft Graph.');
    } catch (Throwable $e) {
        return flow_mail_system_exception($e, 'utfall', ['uncertain' => !empty($res['ok'])]);
    }
}

/**
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function flow_mail_system_exception(Throwable $e, string $step, array $extra = []): array
{
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('mail_system', $step . ': ' . $e::class);
    }

    return flow_mail_system_fail(500, 'Något gick fel.', $extra);
}
