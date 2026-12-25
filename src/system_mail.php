<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/mail_queue/AttachmentRefs.php';
require_once __DIR__ . '/mail_route.php'; // flow_system_mail_route: ses (standard) eller graph (Flow)
require_once __DIR__ . '/filnamn_utf8.php';

/**
 * One system-mail stack for company mail (invites, booking mail, automatic mail).
 * Graph is the only mail path (Inkorgen for live companies, otherwise Graph directly). Never PHP mail().
 *
 * $opts['company'] selects From. A company is one of the customer's own companies (settings `companies`);
 * omitted or unknown company becomes the customer's first company. Sender address and name come from that
 * company row. Customer-specific values (fallback names, extra sender domains, personal-mailbox routes) live in
 * kunder/<customer>/ behind the hook mail_company (see flow_system_mail_ext).
 */

/**
 * Systemmejl är kategori 1: mötesbekräftelser, offerter, kalenderpåminnelser.
 * Den kan inte väljas bort. Kampanj och annat massutskick sätter
 * mail_category till 2 eller 3. Utan det fältet stannar kategorin på 1.
 *
 * @param array<string, mixed> $opts
 */
function flow_system_mail_category(array $opts = []): int
{
    $raw = (int) ($opts['mail_category'] ?? 1);
    if ($raw === 2 || $raw === 3) {
        return $raw;
    }

    return 1;
}

/** Del av kundens krok mail_company (default, alias, identity, sender_domains, person_route, direct_graph, utskick_defaults), eller null. */
function flow_system_mail_ext(string $part): mixed
{
    $ext = flow_ext('mail_company');

    return is_array($ext) ? ($ext[$part] ?? null) : null;
}

/** @return list<string> kundens bolag-id i visningsordning (tom när kunden saknar bolag) */
function flow_system_mail_company_ids(): array
{
    if (function_exists('flow_app_company_catalog')) {
        return array_map('strval', array_keys(flow_app_company_catalog()));
    }
    return array_map('strval', array_keys(flow_system_mail_company_rows()));
}

/** @return array<string, string> kundens bolag: id => etikett (visningsnamn i väljare) */
function flow_system_mail_company_labels(): array
{
    if (function_exists('flow_app_company_catalog')) {
        return array_map('strval', flow_app_company_catalog());
    }
    $out = [];
    foreach (flow_system_mail_company_rows() as $id => $row) {
        $out[(string) $id] = trim((string) (is_array($row) ? ($row['label'] ?? '') : '')) ?: (string) $id;
    }
    return $out;
}

/** @return array<string, array<string, string>> kundens bolagsrader (companies) ur kundens egen konfiguration */
function flow_system_mail_company_rows(): array
{
    if (!function_exists('flow_tenant_config_load')) {
        return [];
    }
    try {
        $rows = flow_tenant_config_load()['companies'] ?? [];
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        $rows = [];
    }
    return is_array($rows) ? $rows : [];
}

/** Standardbolaget: kundens krok default, annars kundens första bolag, annars '' (inget bolag). */
function flow_system_mail_default_company(): string
{
    $default = flow_system_mail_ext('default');
    if (is_callable($default)) {
        return (string) $default();
    }
    return flow_system_mail_company_ids()[0] ?? '';
}

function flow_system_mail_company(mixed $company = null): string
{
    if (function_exists('flow_normalize_company')) {
        $id = flow_normalize_company($company);
    } else {
        $raw = function_exists('mb_strtolower')
            ? mb_strtolower(trim((string) $company), 'UTF-8')
            : strtolower(trim((string) $company));
        $raw = strtr($raw, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
        $alias = flow_system_mail_ext('alias');
        $id = is_callable($alias) ? $alias($raw) : (preg_match('/^[a-z0-9_-]{1,32}$/', $raw) === 1 ? $raw : null);
    }
    $known = flow_system_mail_company_ids();
    if ($id === null || ($known !== [] && !in_array($id, $known, true))) {
        return flow_system_mail_default_company();
    }
    return $id;
}

/**
 * Bolagets avsändare: adress (contact_email, annars kontakt@domän) och namn (mail_name, annars etikett) ur kundens companies.
 * En kund med kundkod kan ersätta hela svaret (krok mail_company.identity). Saknas bolaget blir båda tomma.
 *
 * @return array{email: string, name: string}
 */
function flow_system_mail_identity(?string $company = null): array
{
    $company = flow_system_mail_company($company);
    $identity = flow_system_mail_ext('identity');
    if (is_callable($identity)) {
        return $identity($company);
    }
    $row = flow_system_mail_company_rows()[$company] ?? [];
    $row = is_array($row) ? $row : [];
    $domain = strtolower(trim((string) ($row['domain'] ?? '')));
    $contact = strtolower(trim((string) ($row['contact_email'] ?? '')));
    if ($contact !== '' && filter_var($contact, FILTER_VALIDATE_EMAIL) !== false) {
        $email = $contact;
    } else {
        $email = $domain !== '' && !str_contains($domain, '@') && !str_contains($domain, '/') ? 'kontakt@' . $domain : '';
    }
    $name = trim((string) ($row['mail_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($row['label'] ?? ''));
    }
    return ['email' => $email, 'name' => $name];
}

function flow_system_mail_address(?string $company = null): string
{
    return flow_system_mail_identity($company)['email'];
}

function flow_system_mail_from_name(?string $company = null): string
{
    return flow_system_mail_identity($company)['name'];
}

/**
 * Bolagens avsändaradresser. contact@ och kontakt@ på ett bolagsdomän är samma
 * avsändare. Kundens krok kan lägga till domäner.
 *
 * @return array<string, list<string>> bolag => domäner
 */
function flow_system_mail_sender_domains(): array
{
    $base = flow_system_mail_ext('sender_domains');
    $out = is_callable($base) ? $base() : [];
    foreach (flow_system_mail_company_ids() ?: array_keys($out) as $company) {
        $out[$company] ??= [];
        $domain = strtolower((string) substr(strrchr(flow_system_mail_address($company), '@') ?: '', 1));
        if ($domain !== '' && !in_array($domain, $out[$company], true)) {
            $out[$company][] = $domain;
        }
    }
    return $out;
}

/** Lokala delar som räknas som bolagets egen avsändare. */
function flow_system_mail_sender_locals(): array
{
    return ['kontakt', 'contact'];
}

/**
 * Normaliserad avsändare. «Namn <x@y>» och versaler tas bort. contact@/kontakt@
 * på ett bolagsdomän blir bolagets kanoniska adress (flow_system_mail_address).
 * Andra adresser lämnas som de är (gemener).
 */
function flow_system_mail_sender_key(string $email): string
{
    $email = trim($email);
    if (preg_match('/<([^>]+)>/', $email, $m)) {
        $email = trim($m[1]);
    }
    $email = strtolower($email);
    $at = strrpos($email, '@');
    if ($at === false) {
        return $email;
    }
    $local = substr($email, 0, $at);
    $domain = substr($email, $at + 1);
    if (!in_array($local, flow_system_mail_sender_locals(), true)) {
        return $email;
    }
    foreach (flow_system_mail_sender_domains() as $company => $domains) {
        if (in_array($domain, $domains, true)) {
            return strtolower(flow_system_mail_address($company));
        }
    }
    return $email;
}

/** Är adressen bolagets egen avsändare (inklusive alias)? Tom adress räknas som ja. */
function flow_system_mail_is_company_sender(string $company, string $email): bool
{
    if (trim($email) === '') {
        return true;
    }
    $company = flow_system_mail_company($company);
    return flow_system_mail_sender_key($email) === strtolower(flow_system_mail_address($company));
}

/**
 * From som faktiskt ska stå på mejlet. opts.from_email vinner över bolagets
 * standard.
 *
 * @param array<string, mixed> $opts
 * @return array{email: string, name: string}
 */
function flow_system_mail_from_identity(array $opts): array
{
    $company = flow_system_mail_company($opts['company'] ?? null);
    $email = trim((string) ($opts['from_email'] ?? ''));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $email = flow_system_mail_address($company);
    }
    $name = trim((string) ($opts['from_name'] ?? ''));
    if ($name === '') {
        $name = flow_system_mail_from_name($company);
    }
    return ['email' => $email, 'name' => $name];
}

/**
 * Graph från en känd personbrevlåda när bolagets brevlåda inte kan vara avsändare.
 * null = ingen person_from, anroparen tar den vanliga felvägen.
 *
 * @param array<string, mixed> $opts
 * @param list<array<string, mixed>> $attachments
 * @param array<string, mixed> $gate
 * @return array{ok: bool, path: string, error: ?string, id: string}|null
 */
function flow_system_mail_person_fallback(array $opts, string $to, string $subject, string $text, array $attachments, array $gate): ?array
{
    $person = strtolower(trim((string) ($opts['person_from'] ?? '')));
    if ($person === '') {
        return null;
    }
    if (!function_exists('flow_gp_send') || !function_exists('flow_normalize_person_email') || !function_exists('flow_gp_staff_emails')) {
        return flow_system_mail_fail('Personens brevlåda saknas.', false);
    }
    $email = flow_normalize_person_email($person) ?? '';
    $staff = flow_gp_staff_emails();
    if ($email === '' || !isset($staff[$email])) {
        return flow_system_mail_fail('Okänd personbrevlåda.', false);
    }
    $html = trim((string) ($opts['html'] ?? ''));
    if ($html === '') {
        $html = flow_system_mail_html($text);
    }
    $name = trim((string) ($opts['from_name'] ?? ''));
    if ($name === '') {
        $name = (string) ($staff[$email]['name'] ?? '');
    }
    $sent = flow_gp_send($email, $to, $subject, $html, $attachments, [], [
        'reply_to' => $email,
        'reply_to_name' => $name,
        'guard_template' => (string) ($opts['guard_template'] ?? 'email'),
        'guard_mode' => (string) ($opts['guard_mode'] ?? 'manual'),
        'guard_via' => (string) ($opts['guard_via'] ?? 'manual'),
        'guard_actor' => (string) ($opts['guard_actor'] ?? ''),
        'guard_body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
    ]);
    if (empty($sent['ok'])) {
        $held = flow_system_mail_hold_blocked($opts, $to, $text, $sent);
        if ($held !== null) {
            return $held;
        }
        $why = trim((string) ($sent['error'] ?? ''));
        return flow_system_mail_fail($why !== '' ? $why : 'Personens brevlåda avvisade mejlet.', false);
    }
    $out = [
        'ok' => true,
        'path' => 'graph',
        'error' => null,
        'id' => trim((string) ($sent['graph_id'] ?? $sent['message_id'] ?? 'graph')),
        'from' => $email,
        'to' => (string) ($sent['to'] ?? $to),
    ];
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
}

function flow_system_mail_path_label(string $path): string
{
    return match ($path) {
        'inkorg' => 'Inkorgen',
        'graph' => 'Graph',
        default => '',
    };
}

function flow_system_mail_html(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<div>' . nl2br($safe, false) . '</div>';
}

/**
 * @param list<array<string, mixed>> $attachments
 * @return list<array{filename: string, fileName: string, content_type: string, mimeType: string, content: string, data: string}>
 */
function flow_system_mail_attachments(array $attachments): array
{
    $out = [];
    foreach ($attachments as $i => $att) {
        if (!is_array($att)) {
            continue;
        }
        $name = trim(flow_filnamn_utf8((string) ($att['filename'] ?? $att['fileName'] ?? $att['file_name'] ?? '')));
        if ($name === '') {
            $name = 'bilaga-' . ($i + 1);
        }
        $name = basename($name);
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'bilaga-' . ($i + 1);
        }
        $mime = trim((string) ($att['content_type'] ?? $att['mimeType'] ?? $att['mime_type'] ?? 'application/octet-stream'));
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }
        $bytes = '';
        $b64 = '';
        if (isset($att['content']) && is_string($att['content']) && $att['content'] !== '') {
            $bytes = $att['content'];
            $b64 = base64_encode($bytes);
        } else {
            $b64 = trim((string) ($att['data'] ?? $att['content_base64'] ?? ''));
            if (str_contains($b64, ',')) {
                $b64 = substr($b64, (int) strrpos($b64, ',') + 1);
            }
            $b64 = preg_replace('/\s+/', '', $b64) ?? '';
            $decoded = $b64 !== '' ? base64_decode($b64, true) : false;
            if ($b64 === '' || $decoded === false) {
                continue;
            }
            $bytes = $decoded;
        }
        if ($bytes === '') {
            continue;
        }
        $row = [
            'filename' => $name,
            'fileName' => $name,
            'content_type' => $mime,
            'mimeType' => $mime,
            'content' => $bytes,
            'data' => $b64,
        ];
        $cid = trim((string) ($att['content_id'] ?? $att['contentId'] ?? ''));
        if ($cid !== '' && !str_contains($cid, ' ') && !str_contains($cid, "\n")) {
            $row['content_id'] = $cid;
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * @param array<string, mixed> $opts
 * @return array{ok: bool, path: string, error: ?string, id: string}
 */
function flow_system_mail_fail(string $error, bool $log = true): array
{
    $error = trim($error);
    if ($error === '') {
        $error = 'Mejlet kunde inte skickas.';
    }
    if ($log && function_exists('flow_log_app_error')) {
        flow_log_app_error('email', $error);
    }
    return ['ok' => false, 'path' => '', 'error' => $error, 'id' => ''];
}

/**
 * Felsvar som bär oklart utfall från det inre svaret. Utan flaggorna släpper kroken nyckeln och mejlet kan gå två gånger.
 *
 * @param array<string, mixed> $inner
 * @return array{ok: false, path: string, error: string, id: string}
 */
function flow_system_mail_fail_keep(array $inner, string $error, bool $log = true): array
{
    $out = flow_system_mail_fail($error, $log);
    if (!empty($inner['uncertain']) && empty($inner['blocked'])) {
        $out['uncertain'] = true;
    }
    if (($inner['transport'] ?? null) === true && empty($inner['blocked'])) {
        $out['transport'] = true;
    }

    return $out;
}

function flow_system_mail_pref_log(string $email, int $category): void
{
    if ($email === '' || ($category !== 2 && $category !== 3) || !function_exists('flow_store')) {
        return;
    }
    try {
        $pdo = flow_store()->pdo();
        if (function_exists('flow_ensure_utskick_tables')) {
            $driver = function_exists('flow_utskick_driver_name') ? flow_utskick_driver_name($pdo) : 'sqlite';
            flow_ensure_utskick_tables($pdo, $driver);
        }
        if (!function_exists('flow_mail_pref_log_skip')) {
            require_once __DIR__ . '/mail_pref.php';
        }
        flow_mail_pref_log_skip($pdo, 0, 0, $email, 'pref:' . $category);
    } catch (Throwable) {
    }
}

/**
 * Ett Graph-sendMail från bolagets kontakt@. Ett försök. Ingen mail().
 *
 * @param array<string, mixed> $opts
 * @param list<array<string, mixed>> $attachments
 * @return array{ok: bool, path: string, error: ?string, id: string}
 */
function flow_system_mail_graph(array $opts, string $html, array $attachments): array
{
    if (!function_exists('flow_graph_api') || !function_exists('flow_graph_mailboxes')) {
        return flow_system_mail_fail('Graph-utskick saknas.', false);
    }
    $mocked = isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!$mocked && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return flow_system_mail_fail('Microsoft 365 är inte kopplat.', false);
    }
    $company = flow_system_mail_company($opts['company'] ?? null);
    $mailboxes = flow_graph_mailboxes();
    $box = (string) ($mailboxes[$company] ?? '');
    // opts.from_email blir Graph-brevlåda bara om den är en av tenantens egna (aldrig en godtycklig adress).
    $wanted = strtolower(trim((string) ($opts['from_email'] ?? '')));
    if ($wanted !== '' && $wanted !== strtolower($box) && in_array($wanted, array_map('strtolower', array_map('strval', array_values($mailboxes))), true)) {
        $box = $wanted;
    }
    if ($box === '' && $company !== '' && function_exists('flow_graph_tenant') && flow_graph_tenant() > 1) {
        // Kund 2+ har egna bolag-id: brevlådan är bolagets kontaktadress, aldrig Flows.
        $box = flow_system_mail_address($company);
    }
    if ($box === '') {
        return flow_system_mail_fail('Graph-utskick saknas.', false);
    }
    $reply = flow_system_mail_from_identity($opts);
    // opts.reply_to (t.ex. handläggarens mejl) används bara om den är en giltig adress; annars bolagets svarsadress.
    $replyTo = trim((string) ($opts['reply_to'] ?? ''));
    $replyAddress = $replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false ? $replyTo : $reply['email'];
    $to = (string) ($opts['to'] ?? '');
    $msg = [
        'subject' => (string) ($opts['subject'] ?? ''),
        'body' => ['contentType' => 'HTML', 'content' => $html],
        'toRecipients' => function_exists('flow_graph_recips')
            ? flow_graph_recips([$to])
            : [['emailAddress' => ['address' => $to]]],
        'from' => ['emailAddress' => ['name' => $reply['name'], 'address' => $box]],
        'replyTo' => [['emailAddress' => ['name' => $reply['name'], 'address' => $replyAddress]]],
    ];
    $files = [];
    if (function_exists('flow_outbound_graph_attachments')) {
        $files = flow_outbound_graph_attachments($attachments);
    } else {
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $b64 = trim((string) ($att['data'] ?? ''));
            if ($b64 === '' && isset($att['content']) && is_string($att['content']) && $att['content'] !== '') {
                $b64 = base64_encode($att['content']);
            }
            if ($b64 === '') {
                continue;
            }
            $files[] = [
                '@odata.type' => '#microsoft.graph.fileAttachment',
                'name' => flow_filnamn_utf8((string) ($att['filename'] ?? $att['fileName'] ?? 'bilaga')),
                'contentType' => (string) ($att['content_type'] ?? $att['mimeType'] ?? 'application/octet-stream'),
                'contentBytes' => $b64,
            ];
        }
    }
    if ($files !== []) {
        $msg['attachments'] = $files;
    }
    $replyGraph = trim((string) ($opts['reply_graph_id'] ?? ''));
    if ($replyGraph !== '') {
        $replyMsg = $msg;
        unset($replyMsg['subject']);
        $comment = trim((string) ($opts['text'] ?? ''));
        if ($comment === '') {
            $comment = trim(strip_tags($html));
        }
        $replied = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($replyGraph) . '/reply', [
            'message' => $replyMsg,
            'comment' => $comment,
        ]);
        if ((int) ($replied['code'] ?? 0) === 202) {
            return flow_system_mail_graph_result($box, $to, 202, $replyGraph, $replyGraph);
        }
    }
    $r = flow_graph_api('POST', 'users/' . rawurlencode($box) . '/sendMail', [
        'message' => $msg,
        // graph_only: hemlig länk, ingen kopia i den delade brevlådans Skickat.
        'saveToSentItems' => empty($opts['graph_only']),
    ]);
    $code = (int) ($r['code'] ?? 0);
    if ($code !== 202) {
        $detail = $code === 0 ? 'Microsoft 365 är inte kopplat.' : ('Graph svarade ' . $code . '.');
        $fail = flow_system_mail_fail('Graph: ' . $detail, false);
        $fail['from'] = $box;
        $fail['to'] = $to;
        $fail['provider'] = flow_system_mail_provider('graph', $code, $box, $to, '', false);
        // Bara ett riktigt curl-försök sätter transport === true. Spärrade lägen (off/test) ger en sträng och ska inte bli oklart.
        if (($r['transport'] ?? null) === true && empty($r['blocked'])) {
            // Curl nådde tidsgränsen: Graph kan ha tagit emot mejlet. Oklart, så nyckeln släpps inte (fynd 4).
            $fail['transport'] = true;
            $fail['uncertain'] = true;
            $fail['error'] = 'Graph: Graph svarade inte.';
        }
        if (!empty($r['blocked']) || ($code === 0 && function_exists('flow_page_blocks_external') && flow_page_blocks_external())) {
            $fail['blocked'] = true;
        }
        return $fail;
    }
    $id = trim((string) ($r['body']['id'] ?? ''));
    return flow_system_mail_graph_result($box, $to, $code, $id !== '' ? $id : 'graph', '');
}

/**
 * @return array{name:string,code:int,from:string,to:string,id:string,ok:bool}
 */
function flow_system_mail_provider(string $name, int $code, string $from, string $to, string $id, bool $ok): array
{
    return [
        'name' => $name,
        'code' => $code,
        'from' => $from,
        'to' => $to,
        'id' => $id,
        'ok' => $ok,
    ];
}

/**
 * @return array{ok:bool,path:string,error:null,id:string,from:string,to:string,provider:array{name:string,code:int,from:string,to:string,id:string,ok:bool},graph_id?:string}
 */
function flow_system_mail_graph_result(string $from, string $to, int $code, string $id, string $graphId): array
{
    $out = [
        'ok' => true,
        'path' => 'graph',
        'error' => null,
        'id' => $id,
        'from' => $from,
        'to' => $to,
        'provider' => flow_system_mail_provider('graph', $code, $from, $to, $id, true),
    ];
    if ($graphId !== '') {
        $out['graph_id'] = $graphId;
    }
    return $out;
}

/**
 * Systemmejl för kunder med transport ses (standard): Amazon SES från kundens subdomän, Reply-To till bolaget.
 * Spärren (flow_send_guard_gate) är redan körd i flow_system_mail_send och körs inte igen. Aldrig Graph som reserv.
 *
 * @param array<string, mixed> $opts
 * @param list<array<string, mixed>> $attachments
 * @param array<string, mixed> $gate
 * @return array<string, mixed>
 */
function flow_system_mail_ses(array $opts, string $to, string $subject, string $text, array $attachments, array $gate): array
{
    require_once __DIR__ . '/ses_outbound.php';
    $mark = static fn (array $out): array => function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    $cfg = flow_ses_outbound_config();
    if ($cfg === []) {
        return flow_system_mail_fail('Utgående mejl via SES är inte klart. Inget mejl har skickats.');
    }
    $identity = flow_system_mail_from_identity($opts);
    $local = 'noreply';
    $registered = false;
    foreach (flow_ses_inbound_repo()->listByTenant(flow_tenant_param()) as $row) {
        $candidate = strtolower(trim((string) ($row['local_part'] ?? '')));
        if ($candidate !== '') {
            $local = $candidate;
            $registered = true;
            break;
        }
    }
    $senderDomain = flow_mail_sender_domain();
    if (flow_mail_sender_is_flow_host($senderDomain)) {
        $local = FLOW_SES_INBOUND_HOST_LOCAL; // kundvärden tar bara emot kontakt@, så svar hamnar i kundens inkorg
        $registered = true;
    }
    $from = $local . '@' . $senderDomain;
    $rule = flow_ses_payload_sender_check(['FromEmailAddress' => $from], flow_tenant_param()); // före tak och uppslag; loggar bara domän och tenant-id
    if (!$rule['ok']) {
        return flow_system_mail_fail(FLOW_SES_SENDER_REFUSED . (!$registered ? ' Kunden saknar avsändaradress: lägg till ett eget värdnamn eller en adress.' : ''));
    }
    $replyTo = trim((string) ($opts['reply_to'] ?? ''));
    if (filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
        $replyTo = filter_var($identity['email'], FILTER_VALIDATE_EMAIL) !== false ? $identity['email'] : '';
    }
    $html = trim((string) ($opts['html'] ?? '')) !== '' ? (string) $opts['html'] : flow_system_mail_html($text);
    if (function_exists('flow_inbox_mail_take')) {
        $taken = flow_inbox_mail_take(['channel' => 'ses', 'op' => 'send', 'to' => $to, 'subject' => $subject, 'from' => $from]);
        if ($taken !== null) {
            return $mark($taken);
        }
    }
    $sent = flow_ses_outbound_system_post($cfg, $from, $identity['name'], $to, [], $replyTo, $subject, $text, $html, $attachments, []);
    if (empty($sent['ok'])) {
        if (!empty($sent['sender_refused'])) {
            return $mark(flow_system_mail_fail(FLOW_SES_SENDER_REFUSED));
        }
        $why = trim((string) ($sent['status'] ?? '') . ' ' . (string) ($sent['aws_type'] ?? '') . (($sent['aws_message'] ?? '') !== '' ? ': ' . $sent['aws_message'] : ''));
        if ($why === '0') {
            $why = 'ingen kontakt med SES';
        }
        if (str_contains((string) ($sent['error'] ?? ''), 'blockerad')) {
            $why = 'blockerad';
        }

        return $mark(flow_system_mail_fail('Mejlet kunde inte skickas via SES' . ($why !== '' ? ' (' . $why . ')' : '') . '.'));
    }

    return $mark(['ok' => true, 'path' => 'ses', 'error' => null, 'id' => (string) ($sent['message_id'] ?? ''), 'from' => (string) ($sent['from'] ?? $from)]);
}

/**
 * Send one system mail. Graph is the only path: Inkorgen (flow_outbound_system_mail) for live companies, otherwise
 * Graph directly.
 * A live company uses Inkorgen (Graph plus a closed case) and does not send a second time.
 *
 * $opts: to, subject, text, job_type?, tags?, attachments?, company?
 * company: one of the customer's company ids (default: the first). Selects From.
 * graph_only: bara Graph-sendMail, inget sparas (ingen Inkorg, ingen kö, inget i Skickat).
 *   Spärren körs som vanligt men får varken text eller adress; köar den mejlet blir svaret ett fel.
 *   För mejl med hemlig länk (återställning av lösenord).
 * attachments: {filename|fileName, content_type|mimeType, content bytes | data base64}
 *
 * @param array<string, mixed> $opts
 * @return array{ok: bool, path: string, error: ?string, id: string}
 */
function flow_system_mail_send(array $opts): array
{
    // Spelas en köad rad upp har bilagorna bara referens: bygg om till bytes, annars skickas inget.
    if (is_array($opts['attachments'] ?? null)) {
        $rebuilt = flow_mail_att_rebuild($opts['attachments']);
        if (!$rebuilt['ok']) {
            return flow_system_mail_fail('bilagan ' . $rebuilt['file'] . ' kunde inte byggas om', false);
        }
        $opts['attachments'] = $rebuilt['atts'];
    }
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail((string) ($opts['to'] ?? ''), (array) ($opts['cc'] ?? []), $opts);
        if (!empty($mail['block_to'])) {
            return flow_system_mail_fail('test lead', false);
        }
        $opts = $mail['opts'];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send((string) ($opts['to'] ?? ''), (array) ($opts['cc'] ?? []), 'system-mail');
        if ($why !== '') {
            return flow_system_mail_fail($why, false);
        }
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return flow_system_mail_fail('Omklassning skickar inget mejl.', false);
    }
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('mail');
        return flow_system_mail_fail('Mejl är avstängt under sammanslagning och import.', false);
    }
    $mailCategory = flow_system_mail_category($opts);
    if ($mailCategory !== 1) {
        if (!function_exists('flow_mail_pref_should_send')) {
            require_once __DIR__ . '/mail_pref.php';
        }
        $prefTo = (string) ($opts['to'] ?? '');
        if (!flow_mail_pref_should_send($prefTo, $mailCategory)) {
            flow_system_mail_pref_log($prefTo, $mailCategory);

            return flow_system_mail_fail('Avprenumererad.', false);
        }
    }
    $company = flow_system_mail_company($opts['company'] ?? null);
    $opts['company'] = $company;
    if (isset($GLOBALS['FLOW_SYSTEM_MAIL']) && is_callable($GLOBALS['FLOW_SYSTEM_MAIL'])) {
        $mocked = ($GLOBALS['FLOW_SYSTEM_MAIL'])($opts);
        if (!is_array($mocked)) {
            return flow_system_mail_fail('Systemmejlet svarade fel.');
        }
        $mockedOut = [
            'ok' => !empty($mocked['ok']),
            'path' => trim((string) ($mocked['path'] ?? '')),
            'error' => isset($mocked['error']) && is_string($mocked['error']) ? $mocked['error'] : null,
            'id' => trim((string) ($mocked['id'] ?? '')),
        ];
        if (!empty($mocked['queued'])) {
            $mockedOut['queued'] = true;
        }
        foreach (['thread_id', 'graph_id', 'from', 'to'] as $extra) {
            $value = trim((string) ($mocked[$extra] ?? ''));
            if ($value !== '') {
                $mockedOut[$extra] = $value;
            }
        }
        if (is_array($mocked['provider'] ?? null)) {
            $mockedOut['provider'] = $mocked['provider'];
        }
        return $mockedOut;
    }
    $to = trim((string) ($opts['to'] ?? ''));
    $subject = trim((string) ($opts['subject'] ?? ''));
    if ($subject === '') {
        $subject = 'Bokad tid';
    }
    $text = (string) ($opts['text'] ?? '');
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return flow_system_mail_fail('Mottagarens e-post är ogiltig.');
    }
    if (trim($text) === '' && trim((string) ($opts['html'] ?? '')) === '') {
        return flow_system_mail_fail('Meddelandetext saknas.');
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    if (function_exists('flow_demo_open_email_cc') && flow_demo_open_email_cc(['x']) === []) {
        unset($opts['cc'], $opts['bcc']); // demogäst: ingen CC/BCC, före kön
    }
    $graphOnly = !empty($opts['graph_only']);
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $deliverCustomer = trim((string) ($opts['deliver_customer_email'] ?? ''));
        unset($opts['deliver_customer_email']);
        $guardContext = [
            'template' => (string) ($opts['guard_template'] ?? 'email'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'system_mail',
            'job' => flow_mail_att_strip_job('system_mail', ['opts' => $opts]),
        ];
        if ($graphOnly) {
            // Kön och mail_queue får aldrig texten (länken) eller adressen. Ett köat jobb kan inte skickas om.
            $guardContext['handler'] = '';
            $guardContext['job'] = [];
        }
        if ($deliverCustomer !== '') {
            $guardContext['deliver_customer_email'] = $deliverCustomer;
        }
        $gate = flow_send_guard_gate('email', $to, $text !== '' ? $text : (string) ($opts['html'] ?? ''), $guardContext);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            if ($graphOnly && is_array($stopped) && !empty($stopped['queued'])) {
                return flow_system_mail_fail('Spärren köade mejlet; det skickas inte.', false);
            }
            return is_array($stopped) ? $stopped : flow_system_mail_fail('Automatiska utskick är stoppade.', false);
        }
    }
    try {
    if (flow_system_mail_route() === 'ses') {
        // SES-kunder: aldrig Graph som reserv. Gaten är redan körd ovan och körs inte igen i SES-vägen.
        return flow_system_mail_ses($opts, $to, $subject, $text, flow_system_mail_attachments((array) ($opts['attachments'] ?? [])), $gate);
    }
    if ($graphOnly) {
        $opts['to'] = $to;
        $opts['subject'] = $subject;
        $graph = flow_system_mail_graph($opts, trim((string) ($opts['html'] ?? '')) !== '' ? (string) $opts['html'] : flow_system_mail_html($text), []);
        if (!empty($graph['ok'])) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $graph) : $graph;
        }

        return flow_system_mail_fail_keep($graph, trim((string) ($graph['error'] ?? '')) ?: 'Graph avvisade mejlet.', false); // ingen kö
    }
    $attachments = flow_system_mail_attachments((array) ($opts['attachments'] ?? []));
    $fromIdentity = flow_system_mail_from_identity($opts);
    // Graph (via Inkorgen) är enda mejlvägen.
    $personRoute = flow_system_mail_ext('person_route');
    $personRoute = is_callable($personRoute) ? $personRoute($opts, $fromIdentity) : null;
    if (is_array($personRoute)) {
        // Kundens personbrevlåda (kundkod, krok mail_company.person_route). Den skickar alltid som bolagets kontakt@
        // och får inte bli ett kundsvar i bolagets tråd. Personens adress är inte den, så vi går direkt till Graph.
        // Aldrig PHP:s mail-funktion.
        $personCompany = (string) $personRoute['company'];
        if (!function_exists('flow_outbound_graph_send')) {
            return flow_system_mail_fail((string) ($personRoute['label'] ?? 'Personens utskick') . ' saknar Graph.');
        }
        $htmlBody = trim((string) ($opts['html'] ?? ''));
        $sent = flow_outbound_graph_send($personCompany, $to, $subject, $htmlBody !== '' ? $htmlBody : $text, $htmlBody !== '', $attachments, [], [
            'person_email' => $fromIdentity['email'],
            'from_name' => $fromIdentity['name'] !== '' ? $fromIdentity['name'] : (string) ($personRoute['name_prefix'] ?? '') . flow_system_mail_from_name($personCompany),
        ] + (array) ($personRoute['extra'] ?? []));
        if (empty($sent['ok'])) {
            $held = flow_system_mail_hold_blocked($opts, $to, $text, $sent);
            if ($held !== null) {
                return $held;
            }
            return flow_system_mail_fail(trim((string) ($sent['error'] ?? '')) ?: (string) ($personRoute['label'] ?? 'Personens utskick') . ' misslyckades.');
        }
        if (function_exists('flow_inbox_sent_record')) {
            $loggedFrom = trim((string) ($sent['from'] ?? ''));
            $systemExtra = [
                'from' => $loggedFrom !== '' ? $loggedFrom : (string) $fromIdentity['email'],
            ];
            if (function_exists('flow_inbox_sent_mail_snapshot')) {
                $systemExtra['snapshot'] = flow_inbox_sent_mail_snapshot($to, $subject, $htmlBody !== '' ? $htmlBody : $text);
            }
            flow_inbox_sent_record(trim((string) ($opts['thread_id'] ?? '')), 'auto', 'system', 'system', $systemExtra);
        }
        $inkorgOut = [
            'ok' => true,
            'path' => 'inkorg',
            'error' => null,
            'id' => trim((string) ($sent['message_id'] ?? $sent['graph_id'] ?? '')),
            'from' => $fromIdentity['email'],
        ];
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $inkorgOut) : $inkorgOut;
    }
    $tags = [];
    foreach ((array) ($opts['tags'] ?? ['kalender']) as $tag) {
        $tag = trim((string) $tag);
        if ($tag !== '') {
            $tags[] = $tag;
        }
    }
    if ($tags === []) {
        $tags = ['kalender'];
    }
    $job = trim((string) ($opts['job_type'] ?? ''));
    // Kundens bolag som skickar direkt via Graph (krok mail_company.direct_graph): deliver_to ska lämna Graph sendMail
    // från bolagets kontakt@ och ta med svaret.
    $directGraph = flow_system_mail_ext('direct_graph');
    if (!empty($opts['deliver_direct']) && is_callable($directGraph) && $directGraph($company)) {
        unset($opts['deliver_direct']);
        $opts['to'] = $to;
        $opts['subject'] = $subject;
        $graph = flow_system_mail_graph($opts, trim((string) ($opts['html'] ?? '')) !== '' ? (string) $opts['html'] : flow_system_mail_html($text), $attachments);
        $held = flow_system_mail_hold_blocked($opts, $to, $text, $graph);
        if ($held !== null) {
            return $held;
        }
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $graph) : $graph;
    }
    // Kunder med egen personroutning (krok mail_company.person_route): en From som inte är bolagets kontakt@ (eller alias)
    // skickas från personens egen brevlåda via Graph, annars är det ett fel. Samma regel som förut, utan Help Scout.
    $foreignFrom = trim((string) ($opts['from_email'] ?? ''));
    if (is_callable(flow_system_mail_ext('person_route')) && !flow_system_mail_is_company_sender($company, $foreignFrom)) {
        $personSent = flow_system_mail_person_fallback($opts, $to, $subject, $text, $attachments, $gate);
        if ($personSent !== null) {
            return $personSent;
        }
        return flow_system_mail_fail('Bekräftelsen skickas från ' . strtolower($foreignFrom) . ', som inte är bolagets kontakt@-adress.');
    }
    // Mejlet går via Inkorgen för live-bolag och annars via Graph.
    $hsError = 'Mejlet kunde inte skickas via inkorgen/Graph.';
    $opts['to'] = $to;
    $opts['subject'] = $subject;
    $live = function_exists('flow_inkorg_company_live') && flow_inkorg_company_live($company);
    if ($live && function_exists('flow_outbound_system_mail')) {
        $out = flow_outbound_system_mail(array_merge($opts, ['to' => $to, 'subject' => $subject, 'tags' => $tags, 'job_type' => $job]), $text, $attachments);
        if (!empty($out['ok'])) {
            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
        }
        $held = flow_system_mail_hold_blocked($opts, $to, $text, $out);
        if ($held !== null) {
            return $held;
        }
        $outError = trim((string) ($out['error'] ?? '')) ?: 'Inkorgen avvisade mejlet.';
        $both = $hsError;
        if ($outError !== '' && $outError !== $hsError) {
            $both .= '. ' . $outError;
        }
        return flow_system_mail_fail_keep($out, $both);
    }
    $graph = flow_system_mail_graph($opts, trim((string) ($opts['html'] ?? '')) !== '' ? (string) $opts['html'] : flow_system_mail_html($text), $attachments);
    if (!empty($graph['ok'])) {
        return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $graph) : $graph;
    }
    $held = flow_system_mail_hold_blocked($opts, $to, $text, $graph);
    if ($held !== null) {
        return $held;
    }
    $graphError = trim((string) ($graph['error'] ?? ''));
    $both = $hsError;
    if ($graphError !== '' && $graphError !== $hsError) {
        $both .= '. ' . $graphError;
    }
    return flow_system_mail_fail_keep($graph, $both);
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

/**
 * Sidan blockerade Graph (http 0, blocked=1). Kön tar emot mejlet.
 * Själva anropet skickar inte och betar inte av.
 *
 * @param array<string, mixed> $opts
 * @param array<string, mixed> $result
 * @return array<string, mixed>|null
 */
function flow_system_mail_blocked_send(array $result): bool
{
    if (!empty($result['blocked'])) {
        return true;
    }
    if (!function_exists('flow_page_blocks_external') || !flow_page_blocks_external()) {
        return false;
    }
    $error = trim((string) ($result['error'] ?? ''));

    return $error === 'graph 0' || str_ends_with($error, 'graph 0');
}

/**
 * @param array<string, mixed> $opts
 * @param array<string, mixed> $result
 * @return array<string, mixed>|null
 */
function flow_system_mail_hold_blocked(array $opts, string $to, string $text, array $result): ?array
{
    if (!flow_system_mail_blocked_send($result) || !function_exists('flow_send_guard_queue_blocked')) {
        return null;
    }
    if (trim((string) ($opts['to'] ?? '')) === '') {
        $opts['to'] = $to;
    }
    if (trim((string) ($opts['text'] ?? '')) === '' && $text !== '') {
        $opts['text'] = $text;
    }
    // Inga filer sparas hos oss: bilagor med referens köas som referens (byggs om vid uppspelning), övriga som förut.
    if (is_array($opts['attachments'] ?? null) && function_exists('flow_mail_att_strip_known')) {
        $opts['attachments'] = flow_mail_att_strip_known($opts['attachments']);
    }
    $queued = flow_send_guard_queue_blocked($opts, $to, $text);

    return is_array($queued) ? $queued : null;
}

/** «an***@example.com». Hela adressen visas aldrig i diagnosen. */
function flow_system_mail_mask(string $email): string
{
    $email = trim($email);
    $at = strrpos($email, '@');
    if ($at === false) {
        return $email === '' ? '' : '***';
    }
    $local = substr($email, 0, $at);
    return substr($local, 0, min(2, strlen($local))) . '***' . substr($email, $at);
}
