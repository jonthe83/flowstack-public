<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, anrop till språkmodellen (xAI): tidsgränser, payload, transport och fel.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/xai_key.php';

function flow_auto_llm_config_int(string $key, int $fallback): int
{
    if (!function_exists('flow_config')) {
        return $fallback;
    }
    $cfg = flow_config();
    $n = (int) ($cfg[$key] ?? 0);

    return $n > 0 ? $n : $fallback;
}

function flow_auto_llm_classify_is_cron(): bool
{
    return !flow_auto_llm_is_web_request() || !empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_CLASSIFY_DRAIN']);
}

function flow_auto_llm_classify_timeout(): int
{
    if (!flow_auto_llm_classify_is_cron()) {
        return flow_auto_llm_curl_timeout();
    }

    return flow_auto_llm_config_int('xai_cron_timeout', 180);
}

function flow_auto_llm_classify_connect_timeout(): int
{
    if (!flow_auto_llm_classify_is_cron()) {
        return flow_auto_llm_curl_connect_timeout();
    }

    return flow_auto_llm_config_int('xai_cron_connect_timeout', 10);
}

/**
 * En curl-överföring. Webb: högst 15 s, och aldrig längre än det som återstår av 30 s.
 * CLI/cron: 24 s så två försök (24+24) stannar under 50 s.
 * I tickens offertkö: en läsning lämnar åtta sekunder och tar högst åtta.
 * CURLOPT_TIMEOUT inkluderar anslutningstiden.
 */
function flow_auto_llm_curl_timeout(): int
{
    $tick = flow_quote_drain_tick_curl_limits();
    if ($tick !== null) {
        return $tick['timeout'];
    }
    if (!flow_auto_llm_is_web_request()) {
        return 24;
    }
    $cap = 15;
    if (flow_auto_quote_web_budget_active()) {
        $cap = min($cap, flow_auto_quote_web_remaining_seconds());
    }

    return max(1, $cap);
}

function flow_auto_llm_curl_connect_timeout(): int
{
    $tick = flow_quote_drain_tick_curl_limits();
    if ($tick !== null) {
        return $tick['connect'];
    }

    return flow_auto_llm_is_web_request() ? 5 : 10;
}

/** Webb: ett försök. CLI/cron: högst ett omförsök. Tickens offertkö: ett försök. */
function flow_auto_llm_max_attempts(): int
{
    if (flow_quote_drain_tick_deadline() !== null) {
        return 1;
    }

    return flow_auto_llm_is_web_request() ? 1 : 2;
}

/** Långa leadtexter klipps så grok-4.7 medium hinner svara. */
function flow_auto_llm_body_cap(): int
{
    return 4000;
}

/** Rader som ska överleva klippet: kontaktfält och kundens formulärsvar. */
function flow_auto_llm_lead_key_re(): string
{
    return '/behov|intresse|produkt|önskemål|onskemal|e-?post|telefon|\bnamn\b|adress|postnummer|\bort\b|offert|batteri|solceller|laddbox|laddare|\belbil\b|\bvälj\b|\bvalj\b|\bsol\b|^[^:\n]{2,40}\s*[:：]\s*\S/iu';
}

/**
 * Citerad historik. «gammal offert» är inte ett formulärsvar.
 * «Behov: batteri» och «Offert på batteri» behålls.
 */
function flow_auto_llm_quote_key_re(): string
{
    return '/behov|intresse|produkt|önskemål|onskemal|e-?post|telefon|\bnamn\b|adress|postnummer|\bort\b|\boffert på\b|batteri|solceller|laddbox|laddare|\belbil\b|\bvälj\b|\bvalj\b|\bsol\b|^[^:\n]{2,40}\s*[:：]\s*\S/iu';
}

/** Tak för systemtexten. Mallen efter «Mall:» klipps först. Reglerna före den lämnas. */
function flow_auto_llm_system_cap(): int
{
    return 9000;
}

/** Ogiltig UTF-8 gör json_encode tomt. Då postas en tom kropp och anropet ser ut som HTTP 0. */
function flow_auto_llm_utf8(string $text): string
{
    if ($text === '' || preg_match('//u', $text) === 1) {
        return $text;
    }
    if (function_exists('mb_scrub')) {
        $clean = mb_scrub($text, 'UTF-8');
        if (is_string($clean)) {
            return $clean;
        }
    }
    $clean = iconv('UTF-8', 'UTF-8//IGNORE', $text);

    return is_string($clean) ? $clean : '';
}

/**
 * Bilagor, PDF-text och citerad historik hör inte hemma i det korta svaret.
 * Nyckelfält efter citatet behålls.
 */
function flow_auto_llm_strip_noise(string $text): string
{
    $text = flow_auto_llm_utf8($text);
    if ($text === '') {
        return '';
    }
    $keyRe = flow_auto_llm_quote_key_re();
    $quoteRe = '/^(?:>|-----Original Message-----|-----Ursprungligt meddelande-----|Den .+ skrev\b|On .+ wrote:)/iu';
    $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
    $out = [];
    $quoted = false;
    foreach ($lines as $line) {
        $trim = trim((string) $line);
        if ($trim !== '' && preg_match($quoteRe, $trim) === 1) {
            $quoted = true;
        }
        if ($quoted) {
            if ($trim !== '' && mb_strlen($trim) <= 240 && preg_match($keyRe, $trim) === 1) {
                $out[] = $trim;
            }
            continue;
        }
        if ($trim === '') {
            $out[] = '';
            continue;
        }
        if (str_starts_with($trim, '%PDF-')) {
            continue;
        }
        $flat = preg_replace('/\s+/', '', $trim) ?? '';
        if (strlen($flat) >= 80 && preg_match('/^[A-Za-z0-9+\/=]+$/', $flat) === 1) {
            continue;
        }
        $out[] = rtrim((string) $line);
    }

    return trim(implode("\n", $out));
}

/**
 * Behåller början och några nyckelfält (behov, produkt, kontakt) inom taket.
 */
function flow_auto_llm_trim_lead(string $text): string
{
    $text = flow_auto_llm_strip_noise($text);
    $cap = flow_auto_llm_body_cap();
    if ($cap < 1 || mb_strlen($text) <= $cap) {
        return $text;
    }
    $keyRe = flow_auto_llm_lead_key_re();
    $kept = [];
    $seen = [];
    foreach (preg_split("/\r\n|\n|\r/", mb_substr($text, $cap)) ?: [] as $line) {
        $line = rtrim((string) $line);
        if ($line === '' || mb_strlen($line) > 240 || preg_match($keyRe, $line) !== 1) {
            continue;
        }
        $id = mb_strtolower($line);
        if (isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $kept[] = $line;
        if (count($kept) >= 8) {
            break;
        }
    }
    while ($kept !== []) {
        $suffix = "\n" . implode("\n", $kept);
        $room = $cap - mb_strlen($suffix);
        if ($room >= 800) {
            $head = rtrim(mb_substr($text, 0, $room));
            $fresh = [];
            foreach ($kept as $line) {
                if (mb_strpos($head, $line) === false) {
                    $fresh[] = $line;
                }
            }
            if ($fresh === []) {
                return $head;
            }

            return $head . "\n" . implode("\n", $fresh);
        }
        array_pop($kept);
    }

    return rtrim(mb_substr($text, 0, $cap));
}

/** @param list<array<string, mixed>> $messages */
function flow_auto_llm_trim_messages(array $messages): array
{
    $systemCap = flow_auto_llm_system_cap();
    foreach ($messages as $i => $msg) {
        if (!is_array($msg)) {
            continue;
        }
        $role = (string) ($msg['role'] ?? '');
        $content = flow_auto_llm_utf8((string) ($msg['content'] ?? ''));
        if ($role === 'user') {
            $messages[$i]['content'] = flow_auto_llm_trim_lead($content);
            continue;
        }
        if ($role === 'system' && $systemCap > 0 && mb_strlen($content) > $systemCap) {
            $mark = "\n\nMall:\n";
            $at = mb_strpos($content, $mark);
            if ($at !== false) {
                $head = mb_substr($content, 0, $at + mb_strlen($mark));
                $mall = mb_substr($content, $at + mb_strlen($mark));
                $room = $systemCap - mb_strlen($head);
                $messages[$i]['content'] = $room > 0 ? $head . rtrim(mb_substr($mall, 0, $room)) : rtrim($head);
                continue;
            }
            $messages[$i]['content'] = rtrim(mb_substr($content, 0, $systemCap));
            continue;
        }
        $messages[$i]['content'] = $content;
    }

    return $messages;
}

/**
 * Webboffertens JSON-prompt är högst 4000 tecken.
 * Mallen efter «Mall:» klipps först, sedan slutet av systemtexten.
 *
 * @param list<array<string, mixed>> $messages
 * @param array{model?: string, reasoning_effort?: string} $opts
 * @return list<array<string, mixed>>
 */
function flow_auto_llm_fit_quote_prompt(array $messages, array $opts, int $cap = 4000): array
{
    if ($cap < 1) {
        return $messages;
    }
    $messages = flow_auto_llm_trim_messages($messages);
    $encoded = static function (array $messages) use ($opts): int {
        return mb_strlen(flow_auto_llm_encode_payload(flow_auto_llm_payload($messages, $opts)));
    };
    $systemAt = null;
    $userAt = null;
    foreach ($messages as $i => $msg) {
        if (!is_array($msg)) {
            continue;
        }
        $role = (string) ($msg['role'] ?? '');
        if ($role === 'system' && $systemAt === null) {
            $systemAt = $i;
        }
        if ($role === 'user' && $userAt === null) {
            $userAt = $i;
        }
    }
    $guard = 0;
    while ($encoded($messages) > $cap && $guard < 24) {
        $guard++;
        $over = $encoded($messages) - $cap;
        $drop = $over + 8;
        if ($userAt !== null) {
            $content = (string) ($messages[$userAt]['content'] ?? '');
            if (mb_strlen($content) > 500) {
                $messages[$userAt]['content'] = rtrim(mb_substr($content, 0, max(500, mb_strlen($content) - $drop)));
                continue;
            }
        }
        if ($systemAt !== null) {
            $content = (string) ($messages[$systemAt]['content'] ?? '');
            $mark = "\n\nMall:\n";
            $at = mb_strpos($content, $mark);
            if ($at !== false) {
                $mallAt = $at + mb_strlen($mark);
                $mall = mb_substr($content, $mallAt);
                if ($mall !== '') {
                    $keep = max(0, mb_strlen($mall) - $drop);
                    $messages[$systemAt]['content'] = rtrim(mb_substr($content, 0, $mallAt) . mb_substr($mall, 0, $keep));
                    continue;
                }
            }
            if (mb_strlen($content) > 0) {
                $messages[$systemAt]['content'] = rtrim(mb_substr($content, 0, max(0, mb_strlen($content) - $drop)));
                continue;
            }
        }
        if ($userAt !== null) {
            $content = (string) ($messages[$userAt]['content'] ?? '');
            if (mb_strlen($content) > 80) {
                $messages[$userAt]['content'] = rtrim(mb_substr($content, 0, max(80, mb_strlen($content) - $drop)));
                continue;
            }
        }
        break;
    }

    return $messages;
}

function flow_auto_llm_transport_timed_out(int $errno, string $error, int $status): bool
{
    if ($status !== 0) {
        return false;
    }
    if ($errno === 28) {
        return true;
    }

    return $errno === 0 && preg_match('/time(?:d)?\s*out/i', $error) === 1;
}

function flow_auto_llm_host(string $url): string
{
    return strtolower(trim((string) (parse_url($url, PHP_URL_HOST) ?? ''), '[]'));
}

/** api.x.ai får anropas även när sidvisningen stoppar Graph och övriga värdar. */
function flow_auto_llm_host_allowlisted(string $url): bool
{
    return flow_auto_llm_host($url) === 'api.x.ai';
}

/**
 * Sidvisningen (samma grind som Graph, #879) ger HTTP 0 utan curl.
 * POST, AJAX, hook och CLI släpper Graph. api.x.ai släpps även på sidvisningen.
 */
function flow_auto_llm_page_blocked(string $url): bool
{
    if (!function_exists('flow_page_blocks_external') || !flow_page_blocks_external()) {
        return false;
    }

    return !flow_auto_llm_host_allowlisted($url);
}

/**
 * Ett försök mot xAI. Tidsgränsen är 15 s på webben (anslutning 5 s) och 24 s i CLI (anslutning 10 s).
 * Nyckeln hämtas här ur flow_xai_key_for_tenant() för den kund förfrågan kör som; ingen anropare kan skicka en egen.
 * Utan nyckel görs inget anrop alls. Varje riktigt anrop räknas (flow_xai_call_record).
 *
 * @return array{status:int,body:string|false,errno:int,error:string,curl:bool,blocked?:bool}
 */
function flow_auto_llm_http_once(string $url, string $body, int $timeout = 0, int $connectTimeout = 0): array
{
    $cfg = flow_xai_key_current();
    if ($cfg === null) {
        return ['status' => 0, 'body' => false, 'errno' => 0, 'error' => 'Grok ej ansluten', 'curl' => false, 'no_key' => true];
    }
    $res = flow_auto_llm_http_send($url, $body, (string) $cfg['key'], $timeout, $connectTimeout);
    if (empty($res['blocked']) && empty($res['refused'])) {
        flow_xai_call_record('complete', (int) $res['status'], $res['body']);
    }

    return $res;
}

/**
 * Själva transporten. Privat för flow_auto_llm_http_once: tar nyckeln därifrån och aldrig från någon annan.
 *
 * @return array{status:int,body:string|false,errno:int,error:string,curl:bool,blocked?:bool}
 */
function flow_auto_llm_http_send(string $url, string $body, string $key, int $timeout, int $connectTimeout): array
{
    if (flow_auto_llm_page_blocked($url)) {
        return ['status' => 0, 'body' => false, 'errno' => 0, 'error' => 'blocked=1 ms=0', 'curl' => false, 'blocked' => true];
    }
    $limit = $timeout > 0 ? $timeout : flow_auto_llm_curl_timeout();
    $connect = $connectTimeout > 0 ? $connectTimeout : flow_auto_llm_curl_connect_timeout();
    if ($connect > $limit) {
        $connect = $limit;
    }
    $GLOBALS['_FLOW_AUTO_LLM_HTTP_TIMEOUT'] = $limit;
    $GLOBALS['_FLOW_AUTO_LLM_HTTP_CONNECT_TIMEOUT'] = $connect;
    if (isset($GLOBALS['_FLOW_AUTO_LLM_HTTP']) && is_callable($GLOBALS['_FLOW_AUTO_LLM_HTTP'])) {
        $raw = ($GLOBALS['_FLOW_AUTO_LLM_HTTP'])($url, $body);
        if (!is_array($raw)) {
            return ['status' => 0, 'body' => false, 'errno' => 0, 'error' => '', 'curl' => true];
        }

        return [
            'status' => (int) ($raw['status'] ?? 0),
            'body' => is_string($raw['body'] ?? null) ? $raw['body'] : false,
            'errno' => (int) ($raw['errno'] ?? 0),
            'error' => (string) ($raw['error'] ?? ''),
            'curl' => true,
        ];
    }
    $safe = function_exists('flow_integration_safe_target') ? flow_integration_safe_target($url) : 'https://api.x.ai/v1/chat/completions';

    return flow_integration_run('xai', 'complete', $safe, function () use ($url, $body, $key, $limit, $connect) {
        $status = 0;
        $resp = false;
        $errno = 0;
        $error = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $key,
                    ],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => $limit,
                    CURLOPT_CONNECTTIMEOUT => $connect,
                    CURLOPT_FOLLOWLOCATION => false,
                ]);
                $exec = flow_isolation_curl_exec($ch, 'xai');
                $resp = is_string($exec) ? $exec : false;
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $errno = (int) curl_errno($ch);
                $error = (string) curl_error($ch);
                curl_close($ch);
            }

            return ['status' => $status, 'body' => $resp, 'errno' => $errno, 'error' => $error, 'curl' => true];
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => $limit, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $key . "\r\n",
            'content' => $body,
        ]]);
        $hdrs = [];
        $read = flow_isolation_http_get($url, false, $ctx, 'xai', $saw, $hdrs);
        $resp = is_string($read) ? $read : false;
        if (isset($hdrs[0]) && preg_match('#\s(\d{3})\b#', (string) $hdrs[0], $m) === 1) {
            $status = (int) $m[1];
        }
        if ($status === 0) {
            $last = error_get_last();
            $error = is_array($last) ? trim((string) ($last['message'] ?? '')) : '';
        }

        return ['status' => $status, 'body' => $resp, 'errno' => $errno, 'error' => $error, 'curl' => false];
    }, ['status' => 0, 'body' => false, 'errno' => 0, 'error' => 'avslaget', 'curl' => true, 'refused' => true]);
}

function flow_auto_llm_ascii(string $text): string
{
    $text = trim(preg_replace('/[^\x20-\x7E]+/', ' ', flow_auto_llm_utf8($text)) ?? '');
    if (strlen($text) > 180) {
        $text = substr($text, 0, 180);
    }

    return trim($text);
}

function flow_auto_llm_encode_payload(array $payload): string
{
    $flags = JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $body = json_encode($payload, $flags);

    return is_string($body) ? $body : '';
}

function flow_auto_llm_response_status(int $status, mixed $resp): string
{
    if (!is_string($resp) || $resp === '') {
        return $status === 0 ? 'empty' : 'http ' . $status;
    }
    $flat = flow_auto_llm_ascii($resp);
    if ($flat === '') {
        return 'http ' . $status;
    }

    return 'http ' . $status . ' ' . $flat;
}

/**
 * @param array<string, mixed> $extra
 */
function flow_auto_llm_log_http0(int $errno, string $error, int $attempt, array $extra = []): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    if (!empty($extra['blocked'])) {
        $ms = (int) ($extra['ms'] ?? 0);
        $detail = 'blocked=1 curl_errno=' . $errno . ' ms=' . $ms;
        $safe = 'blocked=1 ms=' . $ms;
    } else {
        $safe = flow_auto_llm_ascii($error);
        $detail = 'errno ' . $errno;
        if ($safe !== '') {
            $detail .= ' ' . $safe;
        }
        if ($attempt > 1) {
            $detail .= ' försök ' . $attempt;
        }
        $timing = (string) ($GLOBALS['_FLOW_CURL_LAST_TIMING'] ?? '');
        unset($GLOBALS['_FLOW_CURL_LAST_TIMING']);
        if ($timing !== '') {
            $detail .= ' ' . $timing;
        }
    }
    flow_log_app_error('inkorg.xai', 'xAI HTTP 0 ' . $detail, [
        'no_webhook' => true,
        'skip_request' => true,
        'curl_errno' => $errno,
        'curl_error' => $safe,
    ] + $extra);
}

/**
 * @param array<string, mixed> $row
 */
function flow_auto_llm_remember_transport(array $row): void
{
    $GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'] = $row;
}

/**
 * Anrop till samma modell som ombokningen. error är tom när anropet gick fram.
 * @return array{json: ?array, error: string}
 */
function flow_auto_llm_exchange(array $messages, array $opts = []): array
{
    $messages = flow_auto_llm_trim_messages($messages);
    if (!empty($opts['fit_prompt'])) {
        $messages = flow_auto_llm_fit_quote_prompt($messages, $opts, flow_auto_llm_body_cap());
    }
    $GLOBALS['_FLOW_AUTO_LLM_LAST'] = flow_auto_llm_payload($messages, $opts);
    if (empty($opts['skip_rebook']) && isset($GLOBALS['_FLOW_REBOOK_LLM']) && is_callable($GLOBALS['_FLOW_REBOOK_LLM'])) {
        try {
            $raw = ($GLOBALS['_FLOW_REBOOK_LLM'])($messages);
        } catch (Throwable $e) {
            return ['json' => null, 'error' => 'AI-fel: ' . mb_substr($e->getMessage(), 0, 160)];
        }
        if (is_array($raw)) {
            $err = trim((string) ($raw['error'] ?? ''));
            if ($err !== '') {
                return ['json' => null, 'error' => $err];
            }
            return ['json' => $raw, 'error' => ''];
        }
        $out = is_string($raw) ? json_decode(trim($raw), true) : null;
        if (!is_array($out)) {
            return ['json' => null, 'error' => 'AI-fel: tomt svar'];
        }
        return ['json' => $out, 'error' => ''];
    }
    if (!flow_auto_ai_key_present()) {
        return ['json' => null, 'error' => 'AI-fel: saknad nyckel'];
    }
    $cfg = flow_inkorg_llm_config();
    if ($cfg === null || trim((string) ($cfg['key'] ?? '')) === '') {
        return ['json' => null, 'error' => 'AI-fel: saknad nyckel'];
    }
    $httpOpts = $opts;
    if (trim((string) ($httpOpts['model'] ?? '')) === '') {
        $httpOpts['model'] = (string) $cfg['model'];
    }
    $payload = flow_auto_llm_payload($messages, $httpOpts);
    $GLOBALS['_FLOW_AUTO_LLM_LAST'] = $payload;
    $model = trim((string) ($payload['model'] ?? ''));
    $started = hrtime(true);
    $body = flow_auto_llm_encode_payload($payload);
    $chars = mb_strlen($body);
    if ($body === '') {
        $encodeError = 'json_encode ' . json_last_error_msg();
        flow_auto_llm_remember_transport([
            'chars' => 0,
            'model' => $model,
            'elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'http' => 0,
            'curl_errno' => 0,
            'curl_error' => flow_auto_llm_ascii($encodeError),
            'response' => 'empty',
        ]);
        flow_auto_llm_log_http0(0, $encodeError, 1);

        return ['json' => null, 'error' => 'AI-fel: HTTP 0'];
    }
    if (empty($opts['ignore_web_budget']) && flow_auto_quote_web_budget_active() && flow_auto_quote_web_remaining_seconds() < 1) {
        flow_auto_llm_remember_transport([
            'chars' => $chars,
            'model' => $model,
            'elapsed_ms' => 0,
            'http' => 0,
            'curl_errno' => 28,
            'curl_error' => 'quote budget',
            'blocked' => 0,
            'response' => 'empty',
        ]);
        flow_auto_llm_log_http0(28, 'quote budget', 1);

        return ['json' => null, 'error' => 'AI-fel: HTTP 0'];
    }
    // Ett xAI-anrop med en sekunds timeout är bortkastat. För lite tid kvar: inget anrop alls, inget curl-fel i loggen.
    if (flow_quote_drain_xai_blocked()) {
        flow_quote_drain_mark('xai_skip');

        return ['json' => null, 'error' => 'AI-fel: tidsgrans'];
    }
    $status = 0;
    $resp = false;
    $transportErrno = 0;
    $transportError = '';
    $attempt = 0;
    $usedCurl = false;
    $blocked = false;
    $callTimeout = (int) ($opts['timeout'] ?? 0);
    $connectTimeout = (int) ($opts['connect_timeout'] ?? 0);
    $maxAttempts = (int) ($opts['max_attempts'] ?? 0);
    if ($maxAttempts < 1) {
        $maxAttempts = flow_auto_llm_max_attempts();
    }
    do {
        $attempt++;
        $once = flow_auto_llm_http_once((string) $cfg['url'], $body, $callTimeout, $connectTimeout);
        $status = $once['status'];
        $resp = $once['body'];
        $transportErrno = $once['errno'];
        $transportError = $once['error'];
        $usedCurl = $once['curl'];
        $blocked = !empty($once['blocked']);
    } while (!$blocked && $attempt < $maxAttempts && $usedCurl && flow_auto_llm_transport_timed_out($transportErrno, $transportError, $status));
    $safeError = $blocked ? 'blocked=1 ms=0' : flow_auto_llm_ascii($transportError);
    $elapsedMs = $blocked ? 0 : (int) round((hrtime(true) - $started) / 1e6);
    flow_auto_llm_remember_transport([
        'chars' => $chars,
        'model' => $model,
        'elapsed_ms' => $elapsedMs,
        'http' => $status,
        'curl_errno' => $transportErrno,
        'curl_error' => $safeError,
        'blocked' => $blocked ? 1 : 0,
        'response' => $blocked ? 'blocked=1 ms=0' : flow_auto_llm_response_status($status, $resp),
    ]);
    if ($blocked) {
        flow_auto_llm_log_http0(0, 'blocked=1 ms=0', 1, ['blocked' => 1, 'ms' => 0]);
    } elseif ($status === 0) {
        flow_auto_llm_log_http0($transportErrno, $safeError, $attempt);
    }
    if (!is_string($resp) || $status < 200 || $status >= 300) {
        if ($status > 0 && function_exists('flow_log_app_error')) {
            $flat = flow_auto_llm_ascii(is_string($resp) ? $resp : '');
            flow_log_app_error('inkorg.xai', 'xAI HTTP ' . $status . ($flat !== '' ? ' ' . $flat : ''), [
                'no_webhook' => true,
                'skip_request' => true,
            ]);
        }

        return ['json' => null, 'error' => 'AI-fel: HTTP ' . ($status > 0 ? (string) $status : '0')];
    }
    $j = json_decode($resp, true);
    $raw = is_array($j) ? (string) ($j['choices'][0]['message']['content'] ?? '') : '';
    $out = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw) ?? ''), true);
    if (!is_array($out)) {
        return ['json' => null, 'error' => 'AI-fel: tomt svar'];
    }
    return ['json' => $out, 'error' => ''];
}

/** Synlig text när ett AI-anrop faller och mallen ändå används. */
function flow_auto_llm_failure_notice(string $err): string
{
    $transport = is_array($GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'] ?? null) ? $GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'] : [];
    $errno = (int) ($transport['curl_errno'] ?? 0);
    if (!empty($transport['blocked'])) {
        return 'AI-anropet stoppades av sidskyddet (blocked=1, ms=0, curl errno ' . $errno . '). Mallen används utan det korta svaret.';
    }
    if (str_contains($err, 'saknad nyckel')) {
        return 'Grok ej ansluten. Mallen används utan det korta svaret.';
    }
    $detail = trim($err);
    if ($errno > 0 && !str_contains($detail, (string) $errno)) {
        $detail .= ', curl errno ' . $errno;
    }
    if ($detail === '') {
        $detail = 'AI-fel';
    }

    return 'AI-anropet misslyckades (' . $detail . '). Mallen används utan det korta svaret.';
}
