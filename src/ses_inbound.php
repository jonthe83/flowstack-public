<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/ses_inbound/SesInboundRepository.php';
require_once __DIR__ . '/ses_inbound/mime.php';
require_once __DIR__ . '/inkorg/lank_text.php';
require_once __DIR__ . '/mail_transport/ses.php'; // flow_aws_sigv4_signature, flow_ses_amz_date. Ändras inte.

/**
 * Mejl in via Amazon SES (Irland) till adresser på app.example.com. Se docs/ses-inbound.md.
 *
 * Flödet: SES sparar råmejlet i S3 och publicerar en notis (utan innehåll) till SNS. SNS anropar ses-hook.php.
 * 1. Notisens signatur kontrolleras (SNS v1/v2) mot ett cert från exakt sns.<region>.amazonaws.com, och TopicArn måste vara
 *    det konfigurerade. Annars 403 och ingen åtgärd.
 * 2. Gamla notiser släpps. Dubbletter släpps per (kund, SES mail.messageId), tabellen ses_inbound_seen; SNS MessageId används bara i signaturen.
 * 3. Mottagaren (lokal del) slås upp i ses_inbound_addresses -> kund. Okänd släpps, loggas bara som hash.
 * 4. Råmejlet hämtas från S3 (SigV4, bara konfigurerad bucket och prefix) och läggs i kundens inkorg med flow_inkorg_ingest.
 * Inga utskick. Ingen kunddata i loggar.
 */

/** Hämtning och HTTP går att byta i test: $GLOBALS['FLOW_SES_INBOUND_HTTP'] = fn(string $method, string $url, array $headers): array{code:int, body:string}. */
const FLOW_SES_INBOUND_MAX_AGE = 3600;
/** Vitlista: de ok:false-svar från flow_inkorg_ingest som är permanenta (samma svar vid omförsök). Allt annat ok:false ger 503 och omförsök. */
const FLOW_SES_INBOUND_PERMANENT_ERRORS = ['message_id och giltig from krävs.'];
const FLOW_SES_INBOUND_MAX_NOTIFICATION = 262144;
/** Föräldradomänen: mejl till <etikett>.flowstack.se routas till kunden som äger värden (tenant_domains). */
const FLOW_SES_INBOUND_PARENT = 'flowstack.se';
/** Den enda lokala delen som tas emot på en kundvärd (+tagg tillåts). Övriga släpps, så ordboksspam inte fyller inkorgen. */
const FLOW_SES_INBOUND_HOST_LOCAL = 'kontakt';

/**
 * Konfiguration: data/.private/secrets/ses-inbound.json, annars config-nyckeln 'ses_inbound'. Tomt när något obligatoriskt saknas
 * eller är ogiltigt (då svarar ses-hook.php 503 och gör inget).
 *
 * @return array{topic_arn:string, bucket:string, prefix:string, region:string, domain:string, access_key_id:string, secret_access_key:string, session_token:string, max_bytes:int}|array{}
 */
function flow_ses_inbound_config(): array
{
    $raw = [];
    $path = flow_data_dir() . '/secrets/ses-inbound.json';
    if (is_file($path) && is_readable($path)) {
        $json = json_decode((string) file_get_contents($path), true);
        $raw = is_array($json) ? $json : [];
    }
    if ($raw === [] && function_exists('flow_config')) {
        $cfg = flow_config();
        $raw = is_array($cfg) && is_array($cfg['ses_inbound'] ?? null) ? $cfg['ses_inbound'] : [];
    }
    $c = [
        'topic_arn' => trim((string) ($raw['topic_arn'] ?? '')),
        'bucket' => trim((string) ($raw['bucket'] ?? '')),
        'prefix' => trim((string) ($raw['prefix'] ?? 'flow/')),
        'region' => strtolower(trim((string) ($raw['region'] ?? 'eu-west-1'))),
        'domain' => strtolower(trim((string) ($raw['domain'] ?? 'app.example.com'))),
        'access_key_id' => trim((string) ($raw['access_key_id'] ?? '')),
        'secret_access_key' => trim((string) ($raw['secret_access_key'] ?? '')),
        'session_token' => trim((string) ($raw['session_token'] ?? '')),
        'max_bytes' => max(1024, min(25 * 1024 * 1024, (int) ($raw['max_bytes'] ?? 10 * 1024 * 1024))),
    ];
    $ok = preg_match('/^arn:aws:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]{1,256}$/', $c['topic_arn']) === 1
        && preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $c['bucket']) === 1
        && preg_match('/^[a-z]{2}-[a-z]+-\d$/', $c['region']) === 1
        && preg_match('/^[A-Za-z0-9._-]+\/$/', $c['prefix']) === 1
        && !str_contains($c['prefix'], '..')
        && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $c['domain']) === 1
        && $c['access_key_id'] !== '' && $c['secret_access_key'] !== '';

    return $ok ? $c : [];
}

/** Logg utan innehåll och utan adresser i klartext. Samlas också i minnet så att test kan läsa den. */
function flow_ses_inbound_log(string $msg): void
{
    $msg = 'ses-inbound: ' . substr($msg, 0, 200);
    $GLOBALS['_FLOW_SES_INBOUND_LOGS'][] = $msg;
    if (function_exists('flow_log_app_error')) {
        try {
            flow_log_app_error('inkorg', $msg);

            return;
        } catch (Throwable) {
        }
    }
    error_log($msg);
}

function flow_ses_inbound_hash(string $s): string
{
    return substr(hash('sha256', strtolower($s)), 0, 10);
}

/**
 * GET mot SNS eller S3. Följer inga omdirigeringar, har tidsgräns och tak på storlek.
 *
 * @param list<string> $headers
 * @return array{code:int, body:string, too_big?:bool}
 */
function flow_ses_inbound_http(string $url, array $headers, int $maxBytes): array
{
    $fn = $GLOBALS['FLOW_SES_INBOUND_HTTP'] ?? null;
    if (is_callable($fn)) {
        $out = $fn('GET', $url, $headers);

        return is_array($out) ? ['code' => (int) ($out['code'] ?? 0), 'body' => (string) ($out['body'] ?? '')] + (empty($out['too_big']) ? [] : ['too_big' => true]) : ['code' => 0, 'body' => ''];
    }
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return ['code' => 0, 'body' => ''];
    }
    $ch = function_exists('curl_init') ? curl_init($url) : false;
    if ($ch === false) {
        return ['code' => 0, 'body' => ''];
    }
    $buf = '';
    $big = false;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf, &$big, $maxBytes): int {
            if (strlen($buf) + strlen($chunk) > $maxBytes) {
                $big = true;

                return 0; // avbryter överföringen
            }
            $buf .= $chunk;

            return strlen($chunk);
        },
    ]);
    $exec = flow_isolation_curl_exec($ch, 'ses');
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return flow_ses_inbound_http_result($exec, $code, $big, $buf);
}

/** En avbruten hämtning (tidsgräns efter rubrikerna: koden är 200, bufferten en del) blir code 0, aldrig ett stympat mejl. */
function flow_ses_inbound_http_result(string|bool $exec, int $code, bool $big, string $buf): array
{
    if ($big) {
        return ['code' => $code, 'body' => '', 'too_big' => true];
    }

    return $exec === false ? ['code' => 0, 'body' => ''] : ['code' => $code, 'body' => $buf];
}

/** https, host exakt sns.<region>.amazonaws.com, ingen port eller inloggning, ingen fragment. Query bara om $allowQuery. */
function flow_ses_inbound_sns_url_ok(string $url, string $region, bool $allowQuery): bool
{
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\s<>"\'\\\\\x00-\x1f]/', $url) === 1) {
        return false;
    }
    $p = parse_url($url);
    if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($p['user']) || isset($p['pass']) || isset($p['port']) || isset($p['fragment'])) {
        return false;
    }
    if (!$allowQuery && isset($p['query'])) {
        return false;
    }
    if (strtolower((string) ($p['host'] ?? '')) !== 'sns.' . $region . '.amazonaws.com') {
        return false;
    }
    $path = (string) ($p['path'] ?? '');

    return $allowQuery ? $path === '/' || $path === '' : preg_match('/^\/[A-Za-z0-9._-]+\.pem$/', $path) === 1;
}

/** Strängen som SNS har signerat, exakt enligt AWS (nycklar i bokstavsordning, «namn\nvärde\n»). Tom när något obligatoriskt saknas. */
function flow_ses_inbound_string_to_sign(array $m): string
{
    $type = (string) ($m['Type'] ?? '');
    if ($type === 'Notification') {
        $keys = ['Message', 'MessageId'];
        if (isset($m['Subject'])) {
            $keys[] = 'Subject'; // bara när den finns (null räknas som saknad)
        }
        $keys = array_merge($keys, ['Timestamp', 'TopicArn', 'Type']);
    } elseif ($type === 'SubscriptionConfirmation' || $type === 'UnsubscribeConfirmation') {
        $keys = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
    } else {
        return '';
    }
    $out = '';
    foreach ($keys as $k) {
        if (!isset($m[$k]) || !is_string($m[$k])) {
            return '';
        }
        $out .= $k . "\n" . $m[$k] . "\n";
    }

    return $out;
}

/** Certet (PEM). Bara i minnet under anropet: ingen fil, så ingen annan process kan plantera ett cert. Null när det inte går. */
function flow_ses_inbound_cert(string $url, string $region): ?string
{
    static $mem = [];
    if (isset($mem[$url])) {
        return $mem[$url];
    }
    if (!flow_ses_inbound_sns_url_ok($url, $region, false)) {
        return null;
    }
    $res = flow_ses_inbound_http($url, [], 65536);
    if ($res['code'] !== 200 || !str_contains($res['body'], 'BEGIN CERTIFICATE')) {
        return null;
    }

    return $mem[$url] = $res['body'];
}

/**
 * Kontrollerar en SNS-signerad notis. Tom sträng = godkänd, annars en kort orsak (för loggen, aldrig till avsändaren).
 *
 * @param array<string, mixed> $m
 * @param array<string, mixed> $cfg
 */
function flow_ses_inbound_verify(array $m, array $cfg): string
{
    $type = (string) ($m['Type'] ?? '');
    if (!in_array($type, ['Notification', 'SubscriptionConfirmation', 'UnsubscribeConfirmation'], true)) {
        return 'typ';
    }
    if (!isset($m['TopicArn']) || !is_string($m['TopicArn']) || !hash_equals((string) $cfg['topic_arn'], $m['TopicArn'])) {
        return 'topic';
    }
    $algo = match ((string) ($m['SignatureVersion'] ?? '')) {
        '1' => OPENSSL_ALGO_SHA1,
        '2' => OPENSSL_ALGO_SHA256,
        default => 0,
    };
    if ($algo === 0) {
        return 'signaturversion';
    }
    $certUrl = (string) ($m['SigningCertURL'] ?? '');
    if (!flow_ses_inbound_sns_url_ok($certUrl, (string) $cfg['region'], false)) {
        return 'cert_url';
    }
    $ts = strtotime((string) ($m['Timestamp'] ?? ''));
    if ($ts === false || $ts < time() - FLOW_SES_INBOUND_MAX_AGE || $ts > time() + 600) {
        return 'tid';
    }
    $string = flow_ses_inbound_string_to_sign($m);
    $sig = base64_decode((string) ($m['Signature'] ?? ''), true);
    if ($string === '' || !is_string($sig) || $sig === '') {
        return 'signatur';
    }
    $pem = flow_ses_inbound_cert($certUrl, (string) $cfg['region']);
    if ($pem === null) {
        return 'cert';
    }

    return openssl_verify($string, $sig, $pem, $algo) === 1 ? '' : 'signatur';
}

/**
 * Råmejlet från S3. Bara konfigurerad bucket och prefix (anroparen har redan kontrollerat nyckeln).
 *
 * @param array<string, mixed> $cfg
 * @return array{code:int, body:string, too_big?:bool}
 */
function flow_ses_inbound_s3_get(array $cfg, string $key): array
{
    $region = (string) $cfg['region'];
    $host = $cfg['bucket'] . '.s3.' . $region . '.amazonaws.com';
    $uri = '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    $amz = flow_ses_amz_date();
    $empty = hash('sha256', '');
    $signed = ['host' => $host, 'x-amz-content-sha256' => $empty, 'x-amz-date' => $amz];
    if ($cfg['session_token'] !== '') {
        $signed['x-amz-security-token'] = (string) $cfg['session_token'];
    }
    ksort($signed);
    $sig = flow_aws_sigv4_signature('GET', $uri, '', $signed, '', (string) $cfg['secret_access_key'], $region, 's3', $amz);
    $scope = substr($amz, 0, 8) . '/' . $region . '/s3/aws4_request';
    $headers = [
        'Host: ' . $host,
        'X-Amz-Date: ' . $amz,
        'X-Amz-Content-Sha256: ' . $empty,
        'Authorization: AWS4-HMAC-SHA256 Credential=' . $cfg['access_key_id'] . '/' . $scope . ', SignedHeaders=' . implode(';', array_keys($signed)) . ', Signature=' . $sig,
    ];
    if ($cfg['session_token'] !== '') {
        $headers[] = 'X-Amz-Security-Token: ' . $cfg['session_token'];
    }

    return flow_ses_inbound_http('https://' . $host . $uri, $headers, (int) $cfg['max_bytes']);
}

/** Lokal del ur en mottagaradress på vår domän: gemener, utan +tagg. Null för andra domäner och ogiltiga adresser. */
function flow_ses_inbound_local(string $addr, string $domain): ?string
{
    $addr = strtolower(trim($addr));
    $at = strrpos($addr, '@');
    if ($at === false || substr($addr, $at + 1) !== $domain) {
        return null;
    }
    $local = explode('+', substr($addr, 0, $at))[0];

    return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $local) === 1 ? $local : null;
}

/**
 * Mottagare ur en adress: antingen lokal del på den delade domänen ($domain), eller kontakt@<etikett>.flowstack.se (en etikett under
 * flowstack.se, inte flowstack.se själv). Alla andra adresser ger null och släpps. Gemener, +tagg ignoreras.
 *
 * @return array{local:string, host:string}|null host är tom för den delade domänen
 */
function flow_ses_inbound_recipient(string $addr, string $domain): ?array
{
    $addr = strtolower(trim($addr));
    $at = strrpos($addr, '@');
    if ($at === false) {
        return null;
    }
    if (substr($addr, $at + 1) === $domain) {
        $local = flow_ses_inbound_local($addr, $domain);

        return $local === null ? null : ['local' => $local, 'host' => ''];
    }
    $host = substr($addr, $at + 1);
    $suffix = '.' . FLOW_SES_INBOUND_PARENT;
    if (!str_ends_with($host, $suffix) || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', substr($host, 0, -strlen($suffix))) !== 1) {
        return null;
    }

    return explode('+', substr($addr, 0, $at))[0] === FLOW_SES_INBOUND_HOST_LOCAL ? ['local' => FLOW_SES_INBOUND_HOST_LOCAL, 'host' => $host] : null;
}

/** Kunden som äger kundvärden (egen, icke-delad värd i tenant_domains), eller null. Aktivkontrollen görs av anroparen. */
function flow_ses_inbound_host_tenant(PDO $pdo, string $host, array $cfg): ?int
{
    require_once __DIR__ . '/tenants/TenantsRepository.php';
    $shared = array_map('strtolower', defined('FLOW_SHARED_HOSTS') ? (array) FLOW_SHARED_HOSTS : []);
    $shared[] = (string) $cfg['domain'];

    return (new FlowTenantsRepository($pdo))->tenantForOwnHost($host, $shared, true);
}

/**
 * Kunder som får ta emot. Utan tenant-läge finns bara kund 1. Ett databasfel kastas (503, SNS försöker igen) i stället för
 * att ge en tom lista, som skulle släppa mejlet som «okänd mottagare». Saknad tabell räknas som tom.
 *
 * @return list<int>
 */
function flow_ses_inbound_active_tenants(PDO $pdo): array
{
    if (!function_exists('flow_tenant_mode') || !flow_tenant_mode()) {
        return [1];
    }
    require_once __DIR__ . '/tenants/TenantsRepository.php';

    return (new FlowTenantsRepository($pdo))->activeTenantIds(true);
}

/** Kör $fn som kund $tenant (som tick). Utan tenant-läge är det alltid kund 1 och $fn körs direkt. */
function flow_ses_inbound_as_tenant(int $tenant, callable $fn): mixed
{
    if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
        require_once __DIR__ . '/tenant.php';

        return flow_tenant_enter($tenant, $fn);
    }

    return $fn();
}

/**
 * Adress och domän (gemener) ur ett From-värde, eller ['', ''] när det inte går att läsa ut säkert.
 * Kommentarer, citerade namn och kodade ord (RFC 2047) tas bort före läsningen. Exakt en adress får finnas:
 * <adress> med inget @ utanför, eller en ren adress.
 *
 * @return array{0:string, 1:string}
 */
function flow_ses_inbound_from_parts(string $value): array
{
    $v = $value;
    for ($i = 0; $i < 5; $i++) {
        $n = preg_replace('/\((?:[^()\\\\]|\\\\.)*\)/s', ' ', $v);
        if ($n === null || $n === $v) {
            break;
        }
        $v = $n;
    }
    $v = preg_replace(['/"(?:[^"\\\\]|\\\\.)*"/s', '/=\?[^?\s]+\?[bBqQ]\?[^?\s]*\?=/'], ' ', $v) ?? '';
    if (substr_count($v, '<') > 1 || substr_count($v, '>') > 1) {
        return ['', ''];
    }
    if (preg_match('/^(.*)<([^<>]*)>(.*)$/s', $v, $m) === 1) {
        if (str_contains($m[1] . $m[3], '@')) {
            return ['', ''];
        }
        $cand = trim($m[2]);
    } else {
        $cand = trim($v);
    }
    if (preg_match('/\s/', $cand) === 1 || substr_count($cand, '@') !== 1 || !filter_var($cand, FILTER_VALIDATE_EMAIL)) {
        return ['', ''];
    }
    $cand = strtolower($cand);

    return [$cand, substr($cand, (int) strrpos($cand, '@') + 1)];
}

/** Verdict i notisen (receipt[$k].status) -> ordet i Authentication-Results. Samma avbildning används för felraden (verdicts för uppspelning). */
function flow_ses_inbound_verdict_word(array $receipt, string $k): string
{
    $st = strtoupper((string) (is_array($receipt[$k] ?? null) ? ($receipt[$k]['status'] ?? '') : ''));

    return match ($st) {
        'PASS' => 'pass', 'FAIL' => 'fail', 'GRAY' => 'neutral', 'PROCESSING_FAILED' => 'temperror', default => 'none',
    };
}

/** SES egen From-domän (mail.commonHeaders.from, exakt ett värde), gemener. Tom när den inte går att läsa säkert. */
function flow_ses_inbound_ses_from_domain(array $mailInfo): string
{
    $sesFrom = is_array($mailInfo['commonHeaders'] ?? null) ? ($mailInfo['commonHeaders']['from'] ?? null) : null;

    return is_array($sesFrom) && count($sesFrom) === 1 && is_string(reset($sesFrom)) ? flow_ses_inbound_from_parts((string) reset($sesFrom))[1] : '';
}

/**
 * Det notisen sa om autentiseringen, sparat i felraden så att uppspelning kan använda det: spf, dkim, dmarc (ord) och SES From-domän.
 * Inget annat, ingen rubrik ur mejlet. from är tom om domänen inte går att läsa säkert (då blir dmarc aldrig pass vid uppspelning).
 *
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $mailInfo
 * @return array{spf:string, dkim:string, dmarc:string, from:string}
 */
function flow_ses_inbound_verdicts(array $receipt, array $mailInfo): array
{
    $dom = flow_ses_inbound_ses_from_domain($mailInfo);

    return [
        'spf' => flow_ses_inbound_verdict_word($receipt, 'spfVerdict'),
        'dkim' => flow_ses_inbound_verdict_word($receipt, 'dkimVerdict'),
        'dmarc' => flow_ses_inbound_verdict_word($receipt, 'dmarcVerdict'),
        'from' => preg_match('/^[a-z0-9.-]{1,60}$/', $dom) === 1 ? $dom : '',
    ];
}

/**
 * Authentication-Results ur SES-verdikten i notisen (signerad av SNS), som Exchange-raden för Graph-mejl. Avsändarens egen rubrik följer aldrig med.
 * header.from tas ur SES egen tolkning (mail.commonHeaders.from, exakt ett värde) och måste vara samma domän som den avsändare inkorgen sparar ($storedFrom).
 * Annars blir dmarc=none och header.from utelämnas, så en förfalskad From aldrig kan ge dmarc=pass.
 * header.d tas inte med: DKIM-domänen står bara i avsändarens egen rubrik, så spf+dkim-vägen i klassningen kan inte öppnas av en förfalskning.
 *
 * @param array<string, mixed> $receipt
 * @param array<string, mixed> $mailInfo
 */
function flow_ses_inbound_auth_results(array $receipt, array $mailInfo, string $storedFrom): string
{
    $word = static fn (string $k): string => flow_ses_inbound_verdict_word($receipt, $k);
    $dom = static fn (string $addr): string => preg_match('/@([A-Za-z0-9.-]{1,253})>?\s*$/', trim($addr), $m) === 1 ? strtolower($m[1]) : '';
    $sesDom = flow_ses_inbound_ses_from_domain($mailInfo);
    $storedDom = flow_ses_inbound_from_parts($storedFrom)[1];
    $match = $sesDom !== '' && $sesDom === $storedDom;
    $line = 'amazonses.com; spf=' . $word('spfVerdict');
    if (($d = $dom((string) ($mailInfo['source'] ?? ''))) !== '') {
        $line .= ' smtp.mailfrom=' . $d;
    }
    $line .= '; dkim=' . $word('dkimVerdict') . '; dmarc=' . ($match ? $word('dmarcVerdict') : 'none');
    if ($match) {
        $line .= ' header.from=' . $sesDom;
    }

    return $line;
}

/** S3-nyckel inom konfigurerat prefix, bara tillåtna tecken, ingen «..» och ingen «//». Används vid hämtning av mejl och av bilaga. */
function flow_ses_inbound_key_ok(array $cfg, string $key): bool
{
    return str_starts_with($key, (string) $cfg['prefix']) && preg_match('/^[A-Za-z0-9._\/=+-]{1,512}$/D', $key) === 1
        && !str_contains($key, '..') && !str_contains($key, '//');
}

/** Repot på kundens nuvarande anslutning, med tabellerna säkrade (flow_ensure_ses_inbound_tables). */
function flow_ses_inbound_repo(): FlowSesInboundRepository
{
    $pdo = flow_store()->pdo();
    flow_ensure_ses_inbound_tables($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

    return new FlowSesInboundRepository($pdo);
}

/** Ett mejl till en kunds inkorg. Källa 'ses'. Spam enligt SES stängs som skräp. Returnerar ingest-svaret. */
function flow_ses_inbound_ingest(array $mail, array $target, string $sesId, string $received, bool $spam, string $suffix, string $authResults = '', string $objKey = ''): array
{
    $mid = $mail['message_id'] !== '' ? $mail['message_id'] : $sesId . '@ses.app.example.com';
    $text = $mail['text'];
    if (trim($text) === '' && trim($mail['html']) !== '') {
        // Samma omvandling som flow_inkorg_ingest gör för Graph-mejl: html -> text. Annars försvinner innehållet när en bilaga läggs till.
        // Länkarna bevaras i texten som `text <url>` (ingen HTML sparas); Original-vyn gör dem klickbara.
        $text = flow_inkorg_mail_html_to_text($mail['html']);
    }
    if (trim($text) === '' && trim($mail['html']) === '') {
        $text = '(Mejlet saknar text)';
    }
    if ($mail['attachments'] !== []) {
        $text = rtrim($text) . "\n\n[Bilagor: " . implode(', ', array_slice($mail['attachments'], 0, 20)) . ']';
    }
    $in = [
        // Samma modell som Graph: det sparade message_id är det råa, kunden går bara in i id-fröet (id får suffixet, trådningen känner igen gamla .t<kund>-rader).
        'message_id' => $mid,
        'id_seed' => $mid . $suffix,
        'from' => $mail['from'],
        'to' => $mail['to'],
        'cc' => $mail['cc'],
        'subject' => $mail['subject'],
        'date' => $mail['date'],
        'received_at' => $received,
        'headers' => ($authResults !== '' ? ['Authentication-Results' => $authResults] : []) + $mail['headers'] + ['X-Flowstack-Source' => 'ses', 'X-Flowstack-Inbound-Box' => (string) $target['mailbox']],
        'body_text' => $text,
        'body_html' => $mail['html'],
        'in_reply_to' => $mail['in_reply_to'],
        'references' => $mail['references'],
        'source' => 'ses',
    ];
    // Bilagor går att hämta bara när råmejlets S3-nyckel finns (ses_part = bilagans index i MIME-genomgången). Texten behåller [Bilagor: …].
    $hasRaw = !$spam && $objKey !== '' && ($mail['attachment_meta'] ?? []) !== [];
    if ($hasRaw) {
        $in['attachments'] = [];
        foreach (array_slice($mail['attachment_meta'], 0, 60, true) as $i => $a) {
            $in['attachments'][] = ['name' => $a['name'], 'mime' => $a['type'], 'size' => $a['size'], 'ses_part' => $i];
        }
    }
    if (in_array((string) $target['company'], flow_company_scan_ids(), true)) {
        $in['company'] = (string) $target['company'];
    }
    $fn = $GLOBALS['FLOW_SES_INBOUND_INGEST'] ?? null; // bara test: injicerat ingest-svar
    $res = is_callable($fn) ? $fn($in) : flow_inkorg_ingest($in);
    // Även vid duplicate: läker en saknad rad när samma mejl kommer in igen med PASS (insert-only, skriver aldrig över).
    if ($hasRaw && !empty($res['ok']) && (string) ($res['id'] ?? '') !== '') {
        try {
            flow_ses_inbound_repo()->putRaw(function_exists('flow_tenant_id') ? flow_tenant_id() : (int) $target['tenant_id'], (string) $res['id'], $objKey, empty($res['duplicate']));
        } catch (Throwable) {
            flow_ses_inbound_log('bilagereferens kunde inte sparas id=' . flow_ses_inbound_hash($sesId));
        }
    }
    if ($spam && !empty($res['ok']) && empty($res['duplicate']) && function_exists('flow_inkorg_spam_finish')) {
        try {
            flow_inkorg_spam_finish((string) ($res['thread_id'] ?? ''), 'ses');
        } catch (Throwable) {
            flow_ses_inbound_log('spam kunde inte stängas');
        }
    }

    return $res;
}

/**
 * En verifierad notis. Returnerar HTTP-status och en kort kod. Kastar inte. $replay: manuell uppspelning (flow_ses_inbound_replay),
 * då hoppar den över dubblettmarkören.
 *
 * @param array<string, mixed> $m
 * @param array<string, mixed> $cfg
 * @return array{status:int, result:string}
 */
function flow_ses_inbound_notification(array $m, array $cfg, bool $replay = false): array
{
    try {
        $repo = flow_ses_inbound_repo();
        $event = json_decode((string) ($m['Message'] ?? ''), true);
        if (!is_array($event) || (string) ($event['notificationType'] ?? $event['eventType'] ?? '') !== 'Received') {
            return ['status' => 200, 'result' => 'ignored']; // till exempel SESs egen «setup»-notis
        }
        $mailInfo = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $receipt = is_array($event['receipt'] ?? null) ? $event['receipt'] : [];
        $sesId = (string) ($mailInfo['messageId'] ?? '');
        if (preg_match('/^[A-Za-z0-9._=+-]{1,128}$/', $sesId) !== 1) {
            flow_ses_inbound_log('notis utan giltigt mail.messageId');

            return ['status' => 200, 'result' => 'invalid'];
        }
        if (mt_rand(1, 50) === 1) {
            $repo->prune();
        }
        $verdict = static fn (string $k): string => strtoupper((string) (is_array($receipt[$k] ?? null) ? ($receipt[$k]['status'] ?? '') : ''));
        if ($verdict('virusVerdict') === 'FAIL') {
            flow_ses_inbound_log('virus enligt SES, släppt id=' . flow_ses_inbound_hash($sesId));

            return ['status' => 200, 'result' => 'virus'];
        }
        $spam = $verdict('spamVerdict') === 'FAIL';
        $attOk = $verdict('virusVerdict') === 'PASS'; // bara PASS ger nedladdningsbara bilagor (GRAY, saknad verdict, uppspelning: bara namnraden)

        // Mottagare -> kund. Delad domän: lokal del -> ses_inbound_addresses. kontakt@<etikett>.flowstack.se: värden -> kunden som äger den
        // (tenant_domains). Allt annat släpps. Bara aktiva kunder. Ett mejl till flera kunder ger ett mål per kund.
        $locals = [];
        $hosts = [];
        foreach (is_array($receipt['recipients'] ?? null) ? array_slice($receipt['recipients'], 0, 50) : [] as $addr) {
            $r = is_string($addr) ? flow_ses_inbound_recipient($addr, (string) $cfg['domain']) : null;
            if ($r === null) {
                flow_ses_inbound_log('okänd mottagare släppt h=' . flow_ses_inbound_hash(is_string($addr) ? $addr : ''));
            } elseif ($r['host'] !== '') {
                $hosts[$r['host']] = true;
            } else {
                $locals[$r['local']] = true;
            }
        }
        $found = $repo->lookup(array_keys($locals));
        $hostTenant = [];
        foreach (array_keys($hosts) as $host) {
            $hostTenant[$host] = flow_ses_inbound_host_tenant(flow_store()->pdo(), $host, $cfg);
        }
        $active = $found === [] && array_filter($hostTenant, static fn (?int $t): bool => $t !== null) === [] ? [] : flow_ses_inbound_active_tenants(flow_store()->pdo());
        $targets = [];
        foreach (array_keys($locals) as $local) {
            if (isset($found[$local]) && in_array($found[$local]['tenant_id'], $active, true)) {
                $targets[$found[$local]['tenant_id']] ??= $found[$local] + ['local' => $local];
            } else {
                flow_ses_inbound_log('okänd mottagare släppt h=' . flow_ses_inbound_hash($local));
            }
        }
        foreach ($hostTenant as $host => $tenant) {
            if ($tenant !== null && in_array($tenant, $active, true)) {
                // Mailbox och bolag tomma som för automatiska adresser. I feltabellen sparas «@<etikett>» (ryms i local_part, högst 64 tecken).
                $targets[$tenant] ??= ['tenant_id' => $tenant, 'mailbox' => '', 'company' => '', 'local' => '@' . substr($host, 0, -strlen('.' . FLOW_SES_INBOUND_PARENT))];
            } else {
                flow_ses_inbound_log('okänd kundvärd släppt h=' . flow_ses_inbound_hash($host));
            }
        }
        if ($targets === []) {
            return ['status' => 200, 'result' => 'unknown_recipient'];
        }

        $received = is_string($mailInfo['timestamp'] ?? null) && strtotime($mailInfo['timestamp']) !== false ? $mailInfo['timestamp'] : '';
        $objKey = '';
        $verdicts = flow_ses_inbound_verdicts($receipt, $mailInfo); // sparas i felraden, så att en uppspelning ger samma Authentication-Results
        // Ett mejl som inte kom in får en rad (kund, SES-id, S3-nyckel, felkod) så att det går att spela upp. Får aldrig fälla mejlflödet.
        $record = static function (int $tenant, string $local, string $err) use ($repo, $sesId, &$objKey, $received, $spam, $verdicts): void {
            try {
                $repo->recordFailure($tenant, $sesId, $objKey, $local, $received, $spam, FlowSesInboundRepository::errorWithAuth($err, $verdicts));
            } catch (Throwable) {
                flow_ses_inbound_log('feltabellen kunde inte skrivas id=' . flow_ses_inbound_hash($sesId));
            }
        };

        // Innehåll: notisens egen content, annars S3 (bara konfigurerad bucket och prefix).
        $raw = null;
        if (is_string($event['content'] ?? null) && $event['content'] !== '') {
            $raw = $event['content'];
        } else {
            $action = is_array($receipt['action'] ?? null) ? $receipt['action'] : [];
            $bucket = (string) ($action['bucketName'] ?? '');
            $objKey = (string) ($action['objectKey'] ?? '');
            if (strtoupper((string) ($action['type'] ?? '')) !== 'S3' || !hash_equals((string) $cfg['bucket'], $bucket)
                || !flow_ses_inbound_key_ok($cfg, $objKey)) {
                flow_ses_inbound_log('notis med fel bucket eller nyckel avvisad id=' . flow_ses_inbound_hash($sesId));

                return ['status' => 200, 'result' => 'bad_object'];
            }
            $got = flow_ses_inbound_s3_get($cfg, $objKey);
            if (!empty($got['too_big'])) {
                flow_ses_inbound_log('mejl över storleksgränsen släppt id=' . flow_ses_inbound_hash($sesId));

                return ['status' => 200, 'result' => 'too_big'];
            }
            if ($got['code'] !== 200) {
                flow_ses_inbound_log('S3 svarade ' . $got['code'] . ', försöker igen');
                foreach ($targets as $tenant => $target) {
                    $record((int) $tenant, (string) $target['local'], 's3:' . (int) $got['code']);
                }

                return ['status' => 503, 'result' => 's3'];
            }
            $raw = $got['body'];
        }
        if (strlen($raw) > (int) $cfg['max_bytes']) {
            flow_ses_inbound_log('mejl över storleksgränsen släppt id=' . flow_ses_inbound_hash($sesId));

            return ['status' => 200, 'result' => 'too_big'];
        }

        $mail = flow_ses_mime_parse($raw);
        // Avsändaren: From utan kommentarer. Går den inte att läsa används SES egen tolkning, sedan kuvertets avsändare. Finns ingen släpps mejlet (200) i stället för en 503-slinga.
        // Vid uppspelning används SES From bara för Authentication-Results (flow_ses_inbound_ses_from_domain), aldrig som avsändare: den syntetiska adressen skulle annars sparas som mottagare-avsändare.
        $sesFrom = !$replay && is_array($mailInfo['commonHeaders'] ?? null) && is_array($mailInfo['commonHeaders']['from'] ?? null) && count($mailInfo['commonHeaders']['from']) === 1 ? (string) reset($mailInfo['commonHeaders']['from']) : '';
        $authFrom = '';
        if (flow_ses_inbound_from_parts($mail['from'])[0] !== '') {
            $clean = trim((string) preg_replace('/\((?:[^()\\\\]|\\\\.)*\)/s', ' ', $mail['from']));
            $mail['from'] = filter_var(flow_inkorg_addr($clean)[0], FILTER_VALIDATE_EMAIL) ? $clean : flow_ses_inbound_from_parts($mail['from'])[0];
            $authFrom = $mail['from_count'] === 1 ? $mail['from'] : ''; // flera From-rubriker i råmejlet: aldrig dmarc=pass
        } elseif (($alt = flow_ses_inbound_from_parts($sesFrom)[0] ?: flow_ses_inbound_from_parts((string) ($mailInfo['source'] ?? ''))[0]) !== '') {
            $mail['from'] = $alt;
        } else {
            flow_ses_inbound_log('mejl utan läsbar avsändare släppt id=' . flow_ses_inbound_hash($sesId));

            return ['status' => 200, 'result' => 'no_sender'];
        }
        $authResults = flow_ses_inbound_auth_results($receipt, $mailInfo, $authFrom); // reservavsändare: aldrig dmarc=pass
        $tenantMode = function_exists('flow_tenant_mode') && flow_tenant_mode();
        $failed = false;
        $dups = 0;
        foreach ($targets as $tenant => $target) {
            // Dubblettmarkören gäller (kund, SES-id). Den sätts först efter lyckad ingest (eller permanent avvisning), så att en
            // död PHP-process mitt i ingest inte gör att SNS-omförsöket får «duplicate» för ett mejl som aldrig sparades.
            // Ett omförsök efter en avbruten ingest ger dubblett på Message-ID i inkorgen, inte en ny rad.
            $key = hash('sha256', 'ses:' . $sesId . ':t' . $tenant);
            try {
                if (!$replay && flow_ses_inbound_repo()->seen($key)) {
                    $dups++;
                    continue;
                }
            } catch (Throwable) {
                $failed = true;
                continue;
            }
            // Id (PK) är global i inkorgen: en annan kund än 1 får suffix i id-fröet så att samma Message-ID hos en annan kund inte krockar. Message-ID sparas rått.
            $suffix = $tenantMode && (int) $tenant !== 1 ? '.t' . $tenant : '';
            $ok = false;
            $permanent = false;
            $err = '';
            try {
                $res = flow_ses_inbound_as_tenant((int) $tenant, static fn (): array => flow_ses_inbound_ingest($mail, $target, $sesId, $received, $spam, $suffix, $authResults, $attOk ? $objKey : ''));
                $ok = !empty($res['ok']);
                if (!$ok && in_array((string) ($res['error'] ?? ''), FLOW_SES_INBOUND_PERMANENT_ERRORS, true)) {
                    // Permanent: inkorgen avvisar innehållet, ett nytt försök ger samma svar. Markören sätts och svaret blir 200 (ingen SNS-slinga).
                    flow_ses_inbound_log('inkorgen avvisade mejlet, släppt id=' . flow_ses_inbound_hash($sesId));
                    $permanent = true;
                }
                if (!$ok) {
                    $err = 'ingest:' . substr((string) ($res['error'] ?? ''), 0, 150);
                }
                if (!$ok && !$permanent) {
                    flow_ses_inbound_log('ingest gav tillfälligt fel, försöker igen id=' . flow_ses_inbound_hash($sesId));
                }
            } catch (Throwable $e) {
                $state = $e instanceof PDOException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';
                $err = get_class($e) . ($state !== '' ? ':' . $state : '');
                flow_ses_inbound_log('ingest föll: ' . $err . ' id=' . flow_ses_inbound_hash($sesId));
                if ($state === '23000') {
                    // Nyckelkrock: ett nytt försök ger samma svar. Permanent (markör, 200), spåret ligger i feltabellen.
                    $permanent = true;
                }
            }
            if (!$ok) {
                $record((int) $tenant, (string) $target['local'], $err !== '' ? $err : 'ingest');
            } else {
                try {
                    flow_ses_inbound_repo()->markResolved((int) $tenant, $sesId); // ett senare lyckat försök (SNS eller uppspelning) stänger raden
                } catch (Throwable) {
                    flow_ses_inbound_log('feltabellen kunde inte märkas id=' . flow_ses_inbound_hash($sesId));
                }
            }
            if ($ok || $permanent) {
                try {
                    flow_ses_inbound_repo()->claim($key);
                } catch (Throwable) {
                    // Markören saknas: SNS försöker igen och ingest svarar «duplicate» på Message-ID, så inget dubbelsparas.
                    $failed = true;
                }
                continue;
            }
            $failed = true;
        }
        if ($failed) {
            return ['status' => 503, 'result' => 'ingest']; // SNS försöker igen; redan levererade kunder hoppas över
        }

        return ['status' => 200, 'result' => $dups === count($targets) ? 'duplicate' : 'stored'];
    } catch (Throwable $e) {
        flow_ses_inbound_log('fel: ' . get_class($e));

        return ['status' => 503, 'result' => 'error'];
    }
}

/**
 * Manuell uppspelning av ett mejl som inte kom in (adminåtgärd, ingen automatisk loop). Hämtar råmejlet från S3 på sparad nyckel och
 * kör samma väg som en SNS-notis, bara för den kund raden tillhör och bara om mottagaradressen fortfarande är den kundens.
 *
 * @return array{ok:bool, error?:string, result?:string, local?:string}
 */
function flow_ses_inbound_replay(int $tenant, int $failId): array
{
    $cfg = flow_ses_inbound_config();
    if ($cfg === []) {
        return ['ok' => false, 'error' => 'Mejl via SES är inte konfigurerat.'];
    }
    $repo = flow_ses_inbound_repo();
    $row = $repo->failureById($tenant, $failId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Felet finns inte hos den kunden.'];
    }
    if ($row['resolved_at'] !== '') {
        return ['ok' => false, 'error' => 'Mejlet är redan uppspelat.'];
    }
    if ($row['s3_key'] === '' || $row['local_part'] === '') {
        return ['ok' => false, 'error' => 'Mejlet saknar sparat S3-objekt och kan inte spelas upp.'];
    }
    $hostRow = str_starts_with($row['local_part'], '@'); // kundvärd: «@<etikett>», se flow_ses_inbound_notification
    $recipient = $row['local_part'] . '@' . $cfg['domain'];
    if ($hostRow) {
        $host = substr($row['local_part'], 1) . '.' . FLOW_SES_INBOUND_PARENT;
        $recipient = FLOW_SES_INBOUND_HOST_LOCAL . '@' . $host;
        $owner = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', substr($row['local_part'], 1)) === 1 ? flow_ses_inbound_host_tenant(flow_store()->pdo(), $host, $cfg) : null;
    } else {
        $owner = $repo->lookup([$row['local_part']])[$row['local_part']]['tenant_id'] ?? 0;
    }
    if ($owner !== $tenant) {
        return ['ok' => false, 'error' => $hostRow ? 'Värden tillhör inte längre kunden.' : 'Mottagaradressen tillhör inte längre kunden.'];
    }
    // Verdicts från notisen (sparade i felraden) ger samma Authentication-Results som vid den ursprungliga leveransen. Saknas de (rader från före
    // sparandet) blir det overifierat, som förut. Rubriker i S3-objektet används aldrig för dem.
    $auth = $row['auth'];
    $mail = ['messageId' => $row['ses_id'], 'timestamp' => $row['received']];
    $receipt = [
        'recipients' => [$recipient],
        'spamVerdict' => ['status' => $row['spam'] === 1 ? 'FAIL' : 'PASS'],
        'virusVerdict' => ['status' => 'PASS'],
        'action' => ['type' => 'S3', 'bucketName' => (string) $cfg['bucket'], 'objectKey' => $row['s3_key']],
    ];
    if (is_array($auth)) {
        $status = static fn (string $w): string => ['pass' => 'PASS', 'fail' => 'FAIL', 'neutral' => 'GRAY', 'temperror' => 'PROCESSING_FAILED'][$w] ?? 'NONE';
        $receipt += ['spfVerdict' => ['status' => $status($auth['spf'])], 'dkimVerdict' => ['status' => $status($auth['dkim'])], 'dmarcVerdict' => ['status' => $status($auth['dmarc'])]];
        if ($auth['from'] !== '') {
            $mail['commonHeaders'] = ['from' => ['uppspelning@' . $auth['from']]]; // bara domänen används (flow_ses_inbound_ses_from_domain)
        }
    }
    $event = ['notificationType' => 'Received', 'mail' => $mail, 'receipt' => $receipt];
    $res = flow_ses_inbound_notification(['Message' => (string) json_encode($event)], $cfg, true);
    $done = ($repo->failureById($tenant, $failId)['resolved_at'] ?? '') !== '';

    return ['ok' => $done, 'result' => $res['result'], 'local' => $row['local_part']] + ($done ? [] : ['error' => 'Uppspelningen lyckades inte (' . $res['result'] . '). Raden ligger kvar.']);
}

/**
 * Hela anropet. $raw är SNS-kroppen. Svaret säger bara status och en kort kod för loggen och tester; ses-hook.php skickar aldrig koden vidare.
 *
 * @return array{status:int, result:string}
 */
function flow_ses_inbound_handle(string $raw): array
{
    $cfg = flow_ses_inbound_config();
    if ($cfg === []) {
        return ['status' => 503, 'result' => 'not_configured'];
    }
    if ($raw === '' || strlen($raw) > FLOW_SES_INBOUND_MAX_NOTIFICATION) {
        return ['status' => 400, 'result' => 'unreadable'];
    }
    $m = json_decode($raw, true);
    if (!is_array($m)) {
        return ['status' => 400, 'result' => 'unreadable'];
    }
    $why = flow_ses_inbound_verify($m, $cfg);
    if ($why !== '') {
        flow_ses_inbound_log('avvisad: ' . $why);

        return ['status' => 403, 'result' => 'forbidden'];
    }
    // Från och med här är avsändaren AWS SNS för vårt ämne.
    $type = (string) $m['Type'];
    if ($type === 'UnsubscribeConfirmation') {
        flow_ses_inbound_log('avprenumeration mottagen, ingen åtgärd');

        return ['status' => 200, 'result' => 'ignored'];
    }
    if ($type === 'SubscriptionConfirmation') {
        $url = (string) ($m['SubscribeURL'] ?? '');
        if (!flow_ses_inbound_sns_url_ok($url, (string) $cfg['region'], true)) {
            flow_ses_inbound_log('prenumeration avvisad: SubscribeURL');

            return ['status' => 403, 'result' => 'forbidden'];
        }
        $res = flow_ses_inbound_http($url, [], 65536);
        if ($res['code'] < 200 || $res['code'] >= 300) {
            flow_ses_inbound_log('prenumeration kunde inte bekräftas');

            return ['status' => 503, 'result' => 'confirm_failed'];
        }

        return ['status' => 200, 'result' => 'confirmed'];
    }

    return flow_ses_inbound_notification($m, $cfg);
}
