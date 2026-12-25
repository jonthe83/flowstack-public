<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/logg/severity.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/einstein_webhook.php';
require_once __DIR__ . '/filnamn_utf8.php';

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function flow_csrf_session_token(): string
{
    if (!empty($_SESSION['csrf']) && is_string($_SESSION['csrf'])) {
        return (string) $_SESSION['csrf'];
    }
    if (!empty($GLOBALS['_FLOW_SESSION_READONLY']) && function_exists('flow_session_write_once')) {
        flow_session_write_once(static function (): void {
            if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
            }
        });
        if (!empty($_SESSION['csrf']) && is_string($_SESSION['csrf'])) {
            return (string) $_SESSION['csrf'];
        }
    }
    if (session_status() !== PHP_SESSION_ACTIVE && empty($GLOBALS['_FLOW_SESSION_RELEASED']) && function_exists('flow_session_resume')) {
        flow_session_resume();
    }
    if (!empty($_SESSION['csrf']) && is_string($_SESSION['csrf'])) {
        return (string) $_SESSION['csrf'];
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!isset($GLOBALS['_FLOW_CSRF'])) {
            $GLOBALS['_FLOW_CSRF'] = bin2hex(random_bytes(32));
        }
        return $GLOBALS['_FLOW_CSRF'];
    }
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return (string) $_SESSION['csrf'];
}

function flow_csrf_auth_nonce(): string
{
    if (!empty($_SESSION['flow_csrf_auth_nonce']) && is_string($_SESSION['flow_csrf_auth_nonce'])) {
        return (string) $_SESSION['flow_csrf_auth_nonce'];
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_csrf_auth_nonce'] = bin2hex(random_bytes(16));
        return (string) $_SESSION['flow_csrf_auth_nonce'];
    }
    if (!empty($GLOBALS['_FLOW_SESSION_READONLY']) && function_exists('flow_session_write_once')) {
        flow_session_write_once(static function (): void {
            if (empty($_SESSION['flow_csrf_auth_nonce']) || !is_string($_SESSION['flow_csrf_auth_nonce'])) {
                $_SESSION['flow_csrf_auth_nonce'] = bin2hex(random_bytes(16));
            }
        });
        if (!empty($_SESSION['flow_csrf_auth_nonce']) && is_string($_SESSION['flow_csrf_auth_nonce'])) {
            return (string) $_SESSION['flow_csrf_auth_nonce'];
        }
    }
    if (empty($GLOBALS['_FLOW_CSRF_AUTH_NONCE']) || !is_string($GLOBALS['_FLOW_CSRF_AUTH_NONCE'])) {
        $GLOBALS['_FLOW_CSRF_AUTH_NONCE'] = bin2hex(random_bytes(16));
    }
    return (string) $GLOBALS['_FLOW_CSRF_AUTH_NONCE'];
}

function flow_csrf_identity(): ?string
{
    if (function_exists('flow_auth_user_email')) {
        $email = flow_auth_user_email();
        if ($email) {
            return 'email:' . $email;
        }
    }
    if (function_exists('flow_auth_ok') && flow_auth_ok()) {
        return 'auth:' . flow_csrf_auth_nonce();
    }
    return null;
}

function flow_csrf_signed_token(?string $identity = null): ?string
{
    $identity = $identity ?? flow_csrf_identity();
    if ($identity === null || !function_exists('flow_auth_secret')) {
        return null;
    }
    $memo = $GLOBALS['_FLOW_CSRF_SIGNED'] ?? null;
    if (is_array($memo) && array_key_exists($identity, $memo)) {
        $cached = $memo[$identity];

        return is_string($cached) ? $cached : null;
    }
    $secret = flow_auth_secret();
    if ($secret === '') {
        return null;
    }
    $token = hash_hmac('sha256', 'flow-csrf-v1|' . $identity, $secret);
    if (!isset($GLOBALS['_FLOW_CSRF_SIGNED']) || !is_array($GLOBALS['_FLOW_CSRF_SIGNED'])) {
        $GLOBALS['_FLOW_CSRF_SIGNED'] = [];
    }
    $GLOBALS['_FLOW_CSRF_SIGNED'][$identity] = $token;

    return $token;
}

function flow_csrf_token(): string
{
    return flow_csrf_signed_token() ?? flow_csrf_session_token();
}

/** Tyst förnyelse. Bara GET ?p=csrf. Kollar auth_epoch och kodens gräns i databasen, och förnyar bara kakan om det gick att kolla. */
function flow_csrf_refresh_request(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }

    return (string) ($_GET['p'] ?? '') === 'csrf';
}

function flow_csrf_refresh_respond(): never
{
    if (function_exists('flow_boot_session')) {
        flow_boot_session();
    }
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        if (function_exists('flow_auth_denied_respond')) {
            flow_auth_denied_respond(true); // tillfälligt fel: 503 retry, inte «Logga in först»
        }
        if (function_exists('flow_json')) {
            flow_json(['ok' => false, 'error' => 'Logga in först.'], 401);
        }
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"Logga in först."}';
        exit;
    }
    if (function_exists('flow_auth_bind_user')) {
        flow_auth_bind_user(function_exists('flow_auth_user_email') ? flow_auth_user_email() : null);
    }
    $payload = ['ok' => true, 'csrf' => flow_csrf_token()];
    // Sessionslåset släpps här, före epoch- och generationskollen nedan och den anslutning den tar.
    // flow_auth_bind_user ovan kan redan ha öppnat databasen (tenantkatalogen) medan låset satt. Den ligger
    // kvar före eftersom den skriver e-post och bolag i sessionen, vilket kräver att sessionen är öppen.
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    // flow_boot_session() skjuter upp epoch i FPM. Släpp det och kolla återkallelse på riktigt.
    if (!empty($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'])) {
        unset($GLOBALS['_FLOW_AUTH_EPOCH_DEFER'], $GLOBALS['_FLOW_AUTH_RENEW_AFTER_STORE'], $GLOBALS['_FLOW_AUTH_EPOCH_CACHE'], $GLOBALS['_FLOW_AUTH_OK'], $GLOBALS['_FLOW_AUTH_EMAIL']);
        foreach (array_keys($GLOBALS) as $key) {
            if (is_string($key) && str_starts_with($key, '_FLOW_AUTH_GEN_')) {
                unset($GLOBALS[$key]);
            }
        }
        if (!flow_auth_ok()) {
            flow_auth_denied_respond(true);
            flow_json(['ok' => false, 'error' => 'Logga in först.'], 401);
        }
    }
    // Går återkallelsen inte att kolla (databasen nere) förnyas ingen kaka.
    if (function_exists('flow_auth_renew_cookie')) {
        flow_auth_renew_cookie();
    }
    if (function_exists('flow_pdo_live_count') && flow_pdo_live_count() > 0 && function_exists('flow_pdo_release')) {
        flow_pdo_release();
    }
    header('Cache-Control: no-store');
    if (function_exists('flow_json')) {
        flow_json($payload);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function flow_csrf_field(): string
{
    $cached = $GLOBALS['_FLOW_CSRF_FIELD'] ?? null;
    if (is_string($cached)) {
        return $cached;
    }
    $html = '<input type="hidden" name="_csrf" value="' . e(flow_csrf_token()) . '">';
    $GLOBALS['_FLOW_CSRF_FIELD'] = $html;

    return $html;
}

function flow_request_csrf(): string
{
    $header = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($header !== '') {
        return $header;
    }
    return (string) ($_POST['_csrf'] ?? '');
}

function flow_csrf_ok(?string $token = null): bool
{
    $given = $token ?? flow_request_csrf();
    if ($given === '') {
        return false;
    }
    foreach ([flow_csrf_signed_token(), flow_csrf_session_token()] as $expected) {
        if (is_string($expected) && $expected !== '' && hash_equals($expected, $given)) {
            return true;
        }
    }
    return false;
}

/** Kunden som felloggen gäller. 0 när valet inte går att göra: läsningen blir då stängd för den delade filen. */
function flow_fellogg_tenant(): int
{
    try {
        return function_exists('flow_tenant_param') ? flow_tenant_param() : 1;
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Råtext för app_error. Kund 1 (plattformen) som förut: SQL och den delade filen. Kund ≠ 1 läser bara sina egna
 * log_lines och aldrig data/app-errors.jsonl, som är plattformens.
 */
function flow_app_errors_raw(bool $fileWhenEmpty = true): string
{
    if (flow_fellogg_tenant() !== 1) {
        $raw = function_exists('flow_log_kind_raw') ? flow_log_kind_raw('app_error') : null;

        return is_string($raw) ? $raw : '';
    }
    $raw = null;
    if (empty($GLOBALS['_FLOW_FELLOGG_DIR']) && function_exists('flow_log_kind_raw')) {
        $raw = flow_log_kind_raw('app_error');
    }
    if (!is_string($raw) || ($fileWhenEmpty && trim($raw) === '')) {
        $raw = flow_app_errors_file_own(@file_get_contents(flow_app_errors_path()));
    }

    return is_string($raw) ? $raw : '';
}

/** Den delade filen utan rader som bär en annan kunds tenant_id. Rader utan fältet är kund 1:s (plattformens). */
function flow_app_errors_file_own(string|false $raw): string
{
    if (!is_string($raw) || preg_match('/"tenant_id":\s*(?:[2-9]|1\d)/', $raw) !== 1) {
        return is_string($raw) ? $raw : '';
    }
    $keep = [];
    foreach (explode("\n", $raw) as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && (int) ($row['tenant_id'] ?? 1) > 1) {
            continue;
        }
        $keep[] = $line;
    }

    return implode("\n", $keep);
}

function flow_app_errors_path(): string
{
    return flow_fellogg_data_dir() . '/app-errors.jsonl';
}

// Personnummer och mobil: inte direkt efter en siffra (direkt efter bokstav maskas) och inte följt av bokstav eller siffra (mhs-1234567890ae9c är ett id).
function flow_log_mask_text(string $text): string
{
    $text = preg_replace('/(?<!\d)(?:\d{6}|\d{8})[-+]?\d{4}(?![A-Za-z0-9])/', '[pnr]', $text) ?? $text;
    $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[mejl]', $text) ?? $text;
    $text = preg_replace('/(?<!\d)(?:\+46\s*|0)7(?:[\s\-]?\d){7,}(?![A-Za-z0-9])/', '[tel]', $text) ?? $text;
    $text = preg_replace_callback(
        '/\b(\d{4,5})[-\s](\d{7,12})\b/',
        static function (array $match): string {
            return '****' . substr($match[2], -4);
        },
        $text
    ) ?? $text;
    return $text;
}

/**
 * Den enda hårda maskningen: det felloggen lagrar och allt som lämnar servern (fellogg-API:t, GitHub-ärenden).
 * flow_log_mask_text plus svenska telefonnummer, 10+ siffror, värden efter key/token/secret/password/code/sig/k m.fl.,
 * Bearer, query i adresser i löptext, citerade värden i feltexter och token-liknande strängar (JWT, base64, 24+ tecken).
 * Filnamn och snake_case-identifierare med korta led behålls.
 * $quoted falskt: citatregeln hoppas över. Den gäller bara feltexter, aldrig användarens fritext (buggbeskrivning, titel).
 * $max över 0: råtexten kapas först till $max + 512 tecken (några regler är kvadratiska på långa strängar), hela den kapade
 * texten maskas, och sedan kapas den maskade texten till $max med flow_log_cut_masked och får «…» sist. Aldrig omaskad rest.
 */
function flow_log_mask_strict(string $text, bool $quoted = true, int $max = 0): string
{
    // Ogiltig UTF-8 (svar från extern tjänst, substr mitt i ett tecken) får aldrig göra texten tom: /u-reglerna nedan ger annars null.
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_scrub($text, 'UTF-8');
    }
    $rawCut = false;
    $rawMid = false;
    if ($max > 0 && mb_strlen($text, 'UTF-8') > $max + 512) {
        $rawCut = true;
        $rawMid = preg_match('/\A\S/u', mb_substr($text, $max + 512, 1, 'UTF-8')) === 1;
        $text = mb_substr($text, 0, $max + 512, 'UTF-8');
    }
    // Adress i löptext: query utanför FLOW_LOG_SAFE_PARAMS blir REDACTED (avslutande skiljetecken står kvar).
    $text = preg_replace_callback(
        '~((?:https?://|www\.)[^\s"\'<>?#]+|[^\s"\'<>?#]*\.php)\?([^\s"\'<>#]+)~i',
        static function (array $m): string {
            $q = rtrim($m[2], '.,;:!)]');

            return $m[1] . '?' . flow_log_redact_query($q) . substr($m[2], strlen($q));
        },
        $text
    ) ?? '';
    $text = flow_log_mask_text($text);
    $text = preg_replace('/(?<![A-Za-z0-9+])(?:\+46|0046|0)[\s-]?\(?\d{1,3}\)?(?:[\s-]?\d){5,8}(?![A-Za-z0-9])/', '[tel]', $text) ?? '';
    $text = preg_replace('/(?<!\d)\d{10,}(?![A-Za-z0-9])/', '[nummer]', $text) ?? ''; // t.ex. 18-siffrigt anläggnings-id
    // Värdet efter password/secret/token/key/authorization/cookie (key=värde, key: värde, "key":"värde") oavsett längd.
    $text = preg_replace(
        '/((?<![A-Za-z0-9])[A-Za-z0-9_]*(?:password|passwd|pwd|secret|token|apikey|key|authorization|cookie)["\']?\s*[:=]\s*["\']?)(?:Bearer\s+)?[^\s"\'&,;]+/i',
        '$1[hemlig]',
        $text
    ) ?? '';
    // Korta nycklar i query-liknande text (?k=…&code=…&sig=…): bara key=värde, med ordgräns så «back=» inte träffas.
    $text = preg_replace('/(?<![A-Za-z0-9_])((?:k|code|sig|signature|hmac|auth|session|sid)\s*=\s*)[^\s"\'&,;]+/i', '$1[hemlig]', $text) ?? '';
    $text = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer [hemlig]', $text) ?? '';
    // Citerade värden i feltexter (Duplicate entry 'namn-adress', near '…'): innehåll på minst 4 tecken med mellanslag, @ eller siffra maskas.
    // «for key 'namn'» och rena identifierare behålls. Ett citattecken direkt efter bokstav eller siffra öppnar inget citat (it's),
    // och varje öppnande paras med närmaste stängande av samma slag på samma rad: "OK" och "Avbryt" är två citat.
    if ($quoted) {
        $text = preg_replace_callback(
            '/(\bDuplicate entry\s+)([\'"])(.*?)\2|(\bkey\s+)([\'"])([^\r\n]*?)\5|(?<![\p{L}\p{N}])([\'"])([^\r\n]*?)\7/iu',
            static function (array $m): string {
                if (($m[1] ?? '') !== '') {
                    return $m[1] . $m[2] . '[värde]' . $m[2];
                }
                if (($m[4] ?? '') !== '') {
                    return $m[0];
                }
                $v = $m[8] ?? '';

                return mb_strlen($v, 'UTF-8') >= 4 && preg_match('/[\s@\d]/u', $v) === 1 ? $m[7] . '[värde]' . $m[7] : $m[0];
            },
            $text
        ) ?? $text; // texten är scrubbad, och övriga regler har redan körts: aldrig tom
    }
    // Okänt namn=värde med värde på minst 16 tecken (nonce=…, flow_auth=… i en Cookie-rad). Behålls: rena ord i gemener
    // med _ eller - (thread=ink_leadfail_case), filvägar (slutar på filändelse, eller varje led mellan / högst 15 gemener, _ eller -)
    // och felkodsnamn i CamelCase utan siffror (error=ErrorItemNotFound).
    $text = preg_replace_callback(
        '/(?<![A-Za-z0-9_+\/=.~-])([A-Za-z][A-Za-z0-9_-]*=)([A-Za-z0-9_+\/.~-]{16,})(?![A-Za-z0-9_+\/=.~-])/',
        static function (array $m): string {
            $v = $m[2];
            // act=<åtgärd> på långsamma hook-rader (fortnox.invoices_read): bokstavsord (högst två siffror sist) med punkt/_/- emellan; hex/base64 med siffror mitt i maskas.
            $keep = ($m[1] === 'act=' && preg_match('/\A[a-z]+[0-9]{0,2}(?:[._-][a-z]+[0-9]{0,2})+\z/', $v) === 1)
                || preg_match('/\A[a-z]+(?:[_-][a-z]+)+\z/', $v) === 1
                || preg_match('/\A[A-Za-z0-9_.\/-]+\.(?:php|js|css|json|md|sql|html|txt|log)\z/i', $v) === 1
                || preg_match('~\A/?[a-z_-]{1,15}(?:/[a-z_-]{1,15})+/?\z~', $v) === 1
                || preg_match('/\A(?:[A-Z][a-z]+){2,}\z/', $v) === 1;

            return $keep ? $m[0] : $m[1] . '[hemlig]';
        },
        $text
    ) ?? '';
    // Base64/JWT-liknande (minst 20 tecken med + / = . ~): filnamn/sökvägar (slutar på filändelse) behålls.
    $text = preg_replace_callback(
        '/(?<![A-Za-z0-9_+\/=.~-])[A-Za-z0-9_+\/=.~-]{20,}(?![A-Za-z0-9_+\/=.~-])/',
        static function (array $m): string {
            $t = rtrim($m[0], '.');
            $tail = substr($m[0], strlen($t));
            if (preg_match('/\.(?:php|js|css|json|md|sql|html|txt|log)\z/i', $t) === 1) {
                return $m[0];
            }
            $secret = preg_match('/[+~]|=\z/', $t) === 1 // «=» räknas bara som utfyllnad i slutet: thread=ink_x är inget token
                || (!str_contains($t, '/') && substr_count($t, '.') >= 2)
                || (str_contains($t, '/') && !str_contains($t, '.') && preg_match('/\d/', $t) === 1 && preg_match('/[A-Z]/', $t) === 1 && preg_match('/[a-z]/', $t) === 1);

            return $secret ? '[token]' . $tail : $m[0];
        },
        $text
    ) ?? '';
    // Minst 24 tecken av [A-Za-z0-9_-]: utan _ och - är det alltid ett token (även bara bokstäver). Med _ eller - är det ett token
    // när ett led på minst 16 tecken blandar versaler och gemener efter första tecknet (URL-säker base64), eller när siffra och
    // bokstav finns och det inte är snake_case i gemener med led på högst 12 tecken (flow_m365_tenant_config). Ord i gemener
    // (Ellevio-fullmakt-webhook, agent_api_ellevio_fullmakt_webhook) behålls. Filnamn på .php och klassnamn i CamelCase som slutar
    // på Exception eller Error (InvalidArgumentException) behålls.
    $text = preg_replace_callback(
        '/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{24,}(?![A-Za-z0-9_-])(?!\.php\b)/',
        static fn (array $m): string => preg_match('/\A(?:[A-Z][a-z]+)+(?:Exception|Error)\z/', $m[0]) !== 1 && (strpbrk($m[0], '_-') === false
            || preg_match('/(?:\A|[_-])[A-Za-z0-9](?=[A-Za-z0-9]{15})(?=[A-Za-z0-9]*[A-Z])(?=[A-Za-z0-9]*[a-z])/', $m[0]) === 1
            || (preg_match('/\d/', $m[0]) === 1 && preg_match('/[A-Za-z]/', $m[0]) === 1
                && preg_match('/\A[a-z][a-z0-9]{0,11}(?:_[a-z0-9]{1,12}){2,}\z/', $m[0]) !== 1)) ? '[token]' : $m[0],
        $text
    ) ?? '';
    if ($max > 0 && mb_strlen($text, 'UTF-8') > $max) {
        return flow_log_cut_masked($text, $max, $quoted);
    }

    return $rawCut ? flow_log_trim_tail($text, $rawMid, $quoted) . '…' : $text;
}

/**
 * Kapar redan maskad text till $max tecken ($bytes: byte) med «…» sist, utan att lämna en rest av det som kapas
 * (se flow_log_trim_tail). Kortare text lämnas orörd.
 */
function flow_log_cut_masked(string $text, int $max, bool $quoted = true, bool $bytes = false): string
{
    if (($bytes ? strlen($text) : mb_strlen($text, 'UTF-8')) <= $max) {
        return $text;
    }
    if ($bytes) {
        $kept = mb_strcut($text, 0, max(0, $max - strlen('…')), 'UTF-8');
        $next = mb_substr(substr($text, strlen($kept)), 0, 1, 'UTF-8');
    } else {
        $kept = mb_substr($text, 0, $max, 'UTF-8');
        $next = mb_substr($text, $max, 1, 'UTF-8');
    }

    return flow_log_trim_tail($kept, preg_match('/\A\S/u', $next) === 1, $quoted) . '…';
}

/**
 * Slutet på en kapad text: kapades den mitt i ett ord (mejl, token, nummer) tas hela sista ordet bort, avslutande
 * siffergrupper (del av telefonnummer) tas bort, och med $quoted blir ett öppet citat på sista raden '[värde]'.
 */
function flow_log_trim_tail(string $kept, bool $midWord, bool $quoted): string
{
    if ($midWord) {
        $kept = preg_replace('/\S+\z/u', '', $kept) ?? '';
    }
    // Avslutande siffergrupper (070 123): strspn bakifrån, en regex här backtrackar kvadratiskt på långa siffer- och blankstegsrader.
    $n = min(32, strspn(strrev($kept), "0123456789 \t\r\n()+-")); // längre än ett telefonnummer behövs inte
    if ($n > 0 && strpbrk(substr($kept, -$n), '0123456789') !== false) {
        $kept = substr($kept, 0, strlen($kept) - $n);
    }
    if ($quoted) {
        $pos = strrpos($kept, "\n"); // bara \n: ett CR kan ligga inne i ett citatvärde (Duplicate entry)
        $start = $pos === false ? 0 : $pos + 1;
        $line = substr($kept, $start);
        // Samma parning som citatregeln i flow_log_mask_strict: parade citat blir blanksteg, kvar blir bara öppnande utan slut.
        $scan = preg_replace_callback(
            '/(\bDuplicate entry\s+)([\'"])(.*?)\2|(\bkey\s+)([\'"])([^\r\n]*?)\5|(?<![\p{L}\p{N}])([\'"])([^\r\n]*?)\7/iu',
            static fn (array $m): string => str_repeat(' ', strlen($m[0])),
            $line
        ) ?? '';
        if (preg_match('/(?<![\p{L}\p{N}])[\'"]/u', $scan, $q, PREG_OFFSET_CAPTURE) === 1) {
            $kept = substr($kept, 0, $start + $q[0][1]) . $q[0][0] . '[värde]' . $q[0][0];
        }
    }

    return $kept;
}

function flow_log_safe_path(string $uri): string
{
    $parts = parse_url($uri);
    $path = (string) ($parts['path'] ?? '');
    $query = (string) ($parts['query'] ?? '');
    if ($query === '') {
        return $path !== '' ? $path : $uri;
    }
    parse_str($query, $q);
    if (!is_array($q)) {
        return $path;
    }
    foreach (['token', 'amp;token', 'password', 'code', 'secret', 'key', 'k', 'campaign', '_csrf', 'csrf'] as $drop) {
        unset($q[$drop]);
    }
    $qs = http_build_query($q);
    return $qs === '' ? $path : $path . '?' . $qs;
}

// Tillåtelselista för adressers query i felloggen och GitHub-ärenden: bara parametrar som styr sidan och aldrig bär fri text eller kunddata.
const FLOW_LOG_SAFE_PARAMS = ['p', 'flik', 'vy', 'view', 'id', 'intent', 'scope', 'open', 'job', 'co', 'who', 'typ', 'produkt', 'd', 'w', 'n', 'offset', 'sida'];

/** Rå query (a=1&b=2): värden utanför FLOW_LOG_SAFE_PARAMS blir REDACTED. Namnet jämförs i gemener utan [...]-suffix. */
function flow_log_redact_query(string $query): string
{
    $parts = [];
    foreach (explode('&', $query) as $pair) {
        [$name, $val] = array_pad(explode('=', $pair, 2), 2, null);
        $n = (string) preg_replace('/\[.*$/s', '', strtolower(urldecode((string) $name))); // q[] och foo[bar] jämförs som q respektive foo
        $parts[] = !in_array($n, FLOW_LOG_SAFE_PARAMS, true) ? $name . '=REDACTED' : ($val === null ? $name : $name . '=' . $val);
    }

    return implode('&', $parts);
}

/** Adress som lagras i felloggen: flow_log_safe_path (tar bort token, kod m.fl.) och sedan tillåtelselistan. */
function flow_log_url(string $uri): string
{
    $safe = flow_log_safe_path($uri);
    $pos = strpos($safe, '?');

    return $pos === false ? $safe : substr($safe, 0, $pos) . '?' . flow_log_redact_query(substr($safe, $pos + 1));
}

function flow_log_surface_from_action(string $action): string
{
    if (str_starts_with($action, 'reminder.')) {
        return 'reminders';
    }
    if (str_starts_with($action, 'booking.') || str_starts_with($action, 'outlook')) {
        return 'calendar';
    }
    if (str_starts_with($action, 'purchase.') || str_starts_with($action, 'ordrar') || str_starts_with($action, 'inkop')) {
        return 'ordrar';
    }
    if (str_starts_with($action, 'fortnox.')) {
        return 'fortnox';
    }
    if (str_starts_with($action, 'rot')) {
        return 'rot';
    }
    if (str_starts_with($action, 'bugg')) {
        return 'bugg';
    }
    return $action !== '' ? $action : 'app';
}

function flow_log_trim_errors(string $path, int $room = 0, int $max = 10485760): void
{
    try {
        $max = $max > 0 ? $max : 10 * 1024 * 1024;
        if (!is_file($path)) {
            return;
        }
        $size = @filesize($path);
        if (!is_int($size)) {
            return;
        }
        $room = max(0, $room);
        $budget = $max - $room;
        if ($budget < 0) {
            $budget = 0;
        }
        if ($size <= $budget) {
            return;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            @file_put_contents($path, '', LOCK_EX);
            return;
        }
        $lines = preg_split("/\n/", $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($lines) || $lines === []) {
            @file_put_contents($path, '', LOCK_EX);
            return;
        }
        $kept = [];
        $used = 0;
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $chunk = $lines[$i] . "\n";
            $len = strlen($chunk);
            if ($kept !== [] && $used + $len > $budget) {
                break;
            }
            if ($kept === [] && $len > $budget) {
                break;
            }
            $kept[] = $lines[$i];
            $used += $len;
        }
        $kept = array_reverse($kept);
        @file_put_contents($path, $kept === [] ? '' : implode("\n", $kept) . "\n", LOCK_EX);
    } catch (Throwable) {
    }
}

function flow_fellogg_now(): int
{
    if (isset($GLOBALS['_FLOW_NOW']) && is_int($GLOBALS['_FLOW_NOW'])) {
        return $GLOBALS['_FLOW_NOW'];
    }
    return time();
}

function flow_fellogg_data_dir(): string
{
    if (!empty($GLOBALS['_FLOW_FELLOGG_DIR']) && is_string($GLOBALS['_FLOW_FELLOGG_DIR'])) {
        return rtrim($GLOBALS['_FLOW_FELLOGG_DIR'], '/');
    }
    $dir = flow_data_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function flow_fellogg_json_read(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function flow_fellogg_json_write(string $path, array $data): bool
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || $json === '') {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function flow_log_app_error_stack_first_line(string $stack): int
{
    if (preg_match('/#\d+\s+\S+?\((\d+)\)/', $stack, $m) === 1) {
        return (int) $m[1];
    }

    return 0;
}

function flow_log_app_error_stack_first_file(string $stack): string
{
    $stack = trim($stack);
    if ($stack === '') {
        return '';
    }
    if (preg_match('/#\d+\s+(\S+?)(?:\(|:|\s|$)/', $stack, $m)) {
        return trim((string) $m[1], " \t\"'");
    }
    $first = trim((string) (strtok($stack, "\n") ?: ''));
    if ($first !== '' && preg_match('/(\S+\.php)/', $first, $m)) {
        return (string) $m[1];
    }
    return '';
}

function flow_log_app_error_capture_stack(int $limit = 8): string
{
    $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit + 8);
    $lines = [];
    $n = 0;
    foreach ($frames as $frame) {
        $file = (string) ($frame['file'] ?? '');
        if ($file === '') {
            continue;
        }
        $norm = str_replace('\\', '/', $file);
        if (str_ends_with($norm, '/src/security.php')) {
            continue;
        }
        $line = (int) ($frame['line'] ?? 0);
        $fn = (string) ($frame['function'] ?? '');
        $lines[] = '#' . $n . ' ' . $file . '(' . $line . '): ' . $fn;
        $n++;
        if ($n >= $limit) {
            break;
        }
    }
    return implode("\n", $lines);
}

/**
 * Varför en CSRF-kontroll föll. Ändrar inte om begäran accepteras.
 * expired  — token finns, men inloggning saknas, session-cookie saknas, eller sessionen var tom (gammal flik)
 * mismatch — token finns, inloggning och session är aktuella, token är inte den vi väntar oss
 * other    — token saknas eller har inte formen vi ger ut
 */
function flow_csrf_reject_reason(?string $token = null): string
{
    $given = trim($token ?? flow_request_csrf());
    if ($given === '' || preg_match('/\A[0-9a-f]{64}\z/i', $given) !== 1) {
        return 'other';
    }
    $sessionName = session_name();
    if ($sessionName === '') {
        $sessionName = function_exists('flow_session_cookie_name') ? flow_session_cookie_name() : 'flow';
    }
    $sentSession = isset($_COOKIE[$sessionName]) && trim((string) $_COOKIE[$sessionName]) !== '';
    $active = session_status() === PHP_SESSION_ACTIVE;
    $authOk = function_exists('flow_auth_ok') && flow_auth_ok();
    $fresh = !empty($GLOBALS['_FLOW_SESSION_FRESH']);
    if (!$authOk || !$sentSession || !$active || $fresh) {
        return 'expired';
    }
    return 'mismatch';
}

function flow_log_id_hash(string $kind, string $value): string
{
    $value = trim($value);
    if (($kind !== 'user' && $kind !== 'session') || $value === '') {
        return '';
    }
    $key = function_exists('flow_auth_secret') ? flow_auth_secret() : '';
    if ($key === '') {
        $key = 'flow-fellogg-actor';
    }
    return $kind . ':' . substr(hash_hmac('sha256', $kind . '|' . $value, $key), 0, 16);
}

function flow_log_actor_hash(): string
{
    if (function_exists('flow_auth_user_email')) {
        $email = flow_auth_user_email();
        if (is_string($email) && $email !== '') {
            return flow_log_id_hash('user', $email);
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $sid = trim((string) session_id());
        if ($sid !== '') {
            return flow_log_id_hash('session', $sid);
        }
    }
    return '';
}

function flow_csrf_request_method(): string
{
    $method = strtoupper(trim((string) ($_SERVER['REQUEST_METHOD'] ?? '')));
    if (preg_match('/\A[A-Z]{1,16}\z/', $method) !== 1) {
        return '';
    }
    return $method;
}

function flow_csrf_request_url(): string
{
    $uri = trim((string) ($_SERVER['REQUEST_URI'] ?? ''));
    if ($uri === '') {
        $uri = trim((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    }
    $safe = flow_log_mask_text(flow_log_url($uri));
    if (strlen($safe) > 300) {
        $safe = substr($safe, 0, 300);
    }
    return $safe;
}

function flow_csrf_log_context(?string $token = null): array
{
    $context = [
        'url' => flow_csrf_request_url(),
        'method' => flow_csrf_request_method(),
        'reason' => flow_csrf_reject_reason($token),
    ];
    $actor = flow_log_actor_hash();
    if ($actor !== '') {
        $context['actor'] = $actor;
    }
    return $context;
}

function flow_log_row_diag(array $row): array
{
    $out = [];
    $url = trim((string) ($row['url'] ?? ''));
    if ($url !== '') {
        $url = flow_log_mask_text(flow_log_url($url));
        if (strlen($url) > 300) {
            $url = substr($url, 0, 300);
        }
        if ($url !== '') {
            $out['url'] = $url;
        }
    }
    $method = strtoupper(trim((string) ($row['method'] ?? '')));
    if (preg_match('/\A[A-Z]{1,16}\z/', $method) === 1) {
        $out['method'] = $method;
    }
    $actor = strtolower(trim((string) ($row['actor'] ?? '')));
    if (preg_match('/\A(?:user|session):[0-9a-f]{16}\z/', $actor) === 1) {
        $out['actor'] = $actor;
    }
    $reason = strtolower(trim((string) ($row['reason'] ?? '')));
    if (in_array($reason, ['expired', 'mismatch', 'other'], true)) {
        $out['reason'] = $reason;
    }
    $ref = trim((string) ($row['ref'] ?? ''));
    if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $ref) === 1) {
        $out['ref'] = $ref;
    }
    $type = strtolower(trim((string) ($row['type'] ?? '')));
    if ($type === 'classify_timeout' || $type === 'classify_skipped') {
        $out['type'] = $type;
    }
    if (isset($row['curl_errno']) && is_numeric($row['curl_errno'])) {
        $errno = (int) $row['curl_errno'];
        if ($errno >= 0 && $errno <= 999) {
            $out['curl_errno'] = $errno;
        }
    }
    // #1486: SQL utan värden och anroparens fil:rad vid «Illegal mix of collations» (flow_collation_context).
    $sqlNorm = trim((string) ($row['sql_norm'] ?? ''));
    $sqlCaller = trim((string) ($row['sql_caller'] ?? ''));
    if ($sqlNorm !== '') {
        $out['sql_norm'] = flow_log_mask_text(substr($sqlNorm, 0, 640));
    }
    if (preg_match('/\A[\w.\/-]{1,200}:\d{1,6}\z/', $sqlCaller) === 1) {
        $out['sql_caller'] = $sqlCaller;
    }
    $curlError = trim((string) ($row['curl_error'] ?? ''));
    if ($curlError !== '') {
        $curlError = flow_log_mask_text(trim(preg_replace('/\s+/', ' ', $curlError) ?? ''));
        if (strlen($curlError) > 180) {
            $curlError = substr($curlError, 0, 180);
        }
        if ($curlError !== '') {
            $out['curl_error'] = $curlError;
        }
    }
    return $out;
}

function flow_csrf_log_redact(string $line): string
{
    $needles = [];
    $token = trim(flow_request_csrf());
    if (strlen($token) >= 8) {
        $needles[] = $token;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $sid = trim((string) session_id());
        if (strlen($sid) >= 8) {
            $needles[] = $sid;
        }
    }
    if (function_exists('flow_auth_user_email')) {
        $email = flow_auth_user_email();
        if (is_string($email) && $email !== '') {
            $needles[] = $email;
        }
    }
    foreach ($needles as $needle) {
        $line = str_replace($needle, '[redacted]', $line);
    }
    return $line;
}

/**
 * Vilken order och vem, utan persondata: order-id som heltal och aktörens hash. Sida och åtgärd står redan i raden (path, action).
 * Aldrig adress, namn, mejl, telefon, query, body, kakor, headers, IP eller user agent.
 */
function flow_log_request_context(): array
{
    $out = [];
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
        $page = (string) ($_GET['p'] ?? '');
        if ($id > 0 && (str_starts_with($action, 'ordrar.') || $page === 'ordrar')) {
            $out['order_id'] = $id;
        }
        if (function_exists('flow_log_actor_hash')) {
            $actor = flow_log_actor_hash();
            if ($actor !== '') {
                $out['actor'] = $actor;
            }
        }
    } catch (Throwable) {
    }
    return $out;
}

function flow_throwable_log_message(Throwable $e): string
{
    $message = trim($e->getMessage());
    $text = $e::class . ($message !== '' ? ': ' . $message : '');
    $file = $e->getFile();
    $base = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__);
    if ($file !== '' && str_starts_with($file, $base)) {
        $file = ltrim(substr($file, strlen($base)), '/');
    }
    if ($file !== '') {
        $text .= ' @ ' . $file . ':' . $e->getLine();
    }
    $previous = $e->getPrevious();
    if ($previous instanceof Throwable && $previous !== $e) {
        $prev = trim($previous->getMessage());
        $text .= ' | ' . $previous::class . ($prev !== '' ? ': ' . $prev : '');
    }

    return $text;
}

/**
 * En avsedd svensk mening får visas. SQL, sökvägar, stack och hemligheter får inte det.
 * Det som stoppas loggas med flow_throwable_log_message via flow_log_uncaught.
 */
function flow_public_error_sentence(string $message): bool
{
    $message = trim($message);
    if ($message === '' || strlen($message) > 400) {
        return false;
    }
    if (preg_match('/[\r\n]/', $message) === 1) {
        return false;
    }
    if (preg_match('/\b(select|insert|delete|drop|alter|union|sqlstate|pdo|stack trace)\b/i', $message) === 1) {
        return false;
    }
    if (preg_match('/\bupdate\s+\S+\s+set\b/i', $message) === 1) {
        return false;
    }
    if (preg_match('/\.php\b|\\\\|\/(?:var|home|workspace|tmp)\b|password|secret|api[_-]?key|bearer\s+\S|token\s*=/i', $message) === 1) {
        return false;
    }

    return true;
}

/**
 * Användarorsakat valideringsfel (InvalidArgumentException med en mening som får visas) loggas som 'validation': gult, inte rött.
 * Programmeringsfel, RuntimeException och oväntade undantag får '' och förblir röda.
 */
function flow_log_level_for_throwable(Throwable $e): string
{
    return $e instanceof InvalidArgumentException && flow_public_error_sentence(trim($e->getMessage())) ? 'validation' : '';
}

/**
 * Förväntad vägran när #vunnen saknar adress eller kontakt.
 * Säljaren ska se meningen. Den är inget fel i felloggen.
 */
function flow_log_skip_expected_refusal(Throwable $e): bool
{
    // Redan skickad offert är en förväntad vägran (409), inte ett appfel. Klassen ärver RuntimeException.
    if (class_exists(FlowAlreadySentException::class, false) && $e instanceof FlowAlreadySentException) {
        return true;
    }
    if (!$e instanceof InvalidArgumentException) {
        return false;
    }

    $message = trim($e->getMessage());

    // Offertskyddet nekar Support, Service m.fl. (flow_inkorg_sales_class_block): väntad nekning, säljaren ser texten.
    return str_starts_with($message, 'Ordern skapades inte')
        || str_starts_with($message, 'Saknas för fullmakt:')
        || str_starts_with($message, 'Offerten skickades inte: klassen är ');
}

/** Texten användaren får se. Allt annat loggas med flow_throwable_log_message. */
function flow_public_error_text(Throwable $e): string
{
    if ($e instanceof FlowDbBusyException || (function_exists('flow_pdo_is_max_user_connections') && flow_pdo_is_max_user_connections($e))) {
        $busy = $e instanceof FlowDbBusyException ? trim($e->getMessage()) : '';
        if ($busy === '' && function_exists('flow_pdo_busy_message')) {
            $busy = flow_pdo_busy_message();
        }

        return $busy !== '' ? $busy : 'Databasen är upptagen. Försök igen om en stund.';
    }
    if (class_exists(FlowAlreadySentException::class, false) && $e instanceof FlowAlreadySentException) {
        return 'Offerten är redan skickad';
    }
    if (class_exists(FlowInkopSqlMissingException::class, false) && $e instanceof FlowInkopSqlMissingException) {
        return $e->getMessage();
    }
    if ($e instanceof InvalidArgumentException) {
        $message = trim($e->getMessage());
        if ($message !== '' && flow_public_error_sentence($message)) {
            return $message;
        }
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('public-error', $e);
        }

        return 'Något gick fel.';
    }

    return 'Något gick fel.';
}

function flow_log_uncaught(string $surface, Throwable $e): void
{
    $context = ['level' => flow_log_level_for_throwable($e)];
    if (function_exists('flow_collation_context')) { // #1486: SQL (utan värden) och anropare vid «Illegal mix of collations»
        $context += flow_collation_context($e);
    }
    flow_log_app_error($surface, flow_throwable_log_message($e), $context);
}

/**
 * Fatalfel (minne, tidsgräns, kompileringsfel) går förbi index.php:s catch. Svaret blev 500 utan JSON och utan rad i
 * felloggen («Svaret från servern gick inte att läsa (500)»). Skyddsnätet för POST loggar felet med fil:rad och svarar
 * JSON när huvudena inte är skickade. Utan fatalfel gör det ingenting. En process som dödas utifrån (SIGKILL) syns inte.
 */
/**
 * Efter ett minnesfel: släpp reserven och lyft gränsen 16 MB en gång, så att shutdown-funktionerna
 * (flow_log_php_fatal, flow_fatal_json_guard) hinner logga och svara. Live 23–24/11 dog de annars tyst.
 */
function flow_fatal_memory_release(): void
{
    unset($GLOBALS['_FLOW_FATAL_RESERVE']);
    if (!empty($GLOBALS['_FLOW_FATAL_LIFTED'])) {
        return;
    }
    $err = error_get_last();
    if (!is_array($err) || !str_contains((string) ($err['message'] ?? ''), 'Allowed memory size')) {
        return;
    }
    $GLOBALS['_FLOW_FATAL_LIFTED'] = true;
    $raw = trim((string) ini_get('memory_limit'));
    if ($raw === '' || $raw === '-1') {
        return;
    }
    $bytes = (int) $raw;
    $unit = strtolower(substr($raw, -1));
    $bytes *= $unit === 'g' ? 1073741824 : ($unit === 'm' ? 1048576 : ($unit === 'k' ? 1024 : 1));
    if ($bytes > 0) {
        @ini_set('memory_limit', (string) ($bytes + 16 * 1048576));
    }
}

function flow_fatal_json_guard(): void
{
    static $armed = false;
    if ($armed) {
        return;
    }
    $armed = true;
    // Minnesreserv: släpps först i shutdown så att felloggen och JSON-svaret får plats efter ett minnesfel.
    $GLOBALS['_FLOW_FATAL_RESERVE'] = str_repeat(' ', 262144);
    register_shutdown_function(static function (): void {
        flow_fatal_memory_release();
        $err = error_get_last();
        if (!is_array($err) || !in_array((int) ($err['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        $text = substr(trim((string) ($err['message'] ?? '')), 0, 300);
        try {
            flow_log_app_error('fatal', 'Fatalfel: ' . $text . ' @ ' . basename((string) ($err['file'] ?? '')) . ':' . (int) ($err['line'] ?? 0), ['level' => 'error']);
        } catch (Throwable) {
        }
        if (headers_sent() || !function_exists('flow_wants_json') || !flow_wants_json()) {
            return;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Servern avbröt (internt fel). Felet är loggat.'], JSON_UNESCAPED_UNICODE);
    });
}

/**
 * Långsam request, fråga eller klick-till-färdig. Samma dedupe som övriga app-fel.
 * Nivån info aviserar inte webhooken. Frågan loggas som verb och tabell.
 * En request över tröskeln får dessutom spår och normaliserad SQL, aldrig söktext.
 */
/** Spår och normaliserad SQL. Mejl, citat, länkar och taggar tas bort. */
function flow_log_slow_note_safe(string $note): string
{
    $note = preg_replace('/\s+/', ' ', trim($note)) ?? '';
    $note = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '?', $note) ?? $note;
    $note = preg_replace("/'[^']*'/", '?', $note) ?? $note;
    $note = preg_replace('/"[^"]*"/', '?', $note) ?? $note;
    if ($note === '' || preg_match('/[<>]|https?:|token=|@/i', $note) === 1) {
        return '';
    }
    if (strlen($note) > 420) {
        $note = substr($note, 0, 420);
    }

    return $note;
}

/** Hook-åtgärden (samma ordning som hook.php) för långsamma rader; tom om ogiltig. Läser aldrig php://input. */
function flow_log_slow_hook_act(): string
{
    $raw = $GLOBALS['_FLOW_RAW_BODY'] ?? '';
    $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
    $act = '';
    // Per källa: action först, sedan act.
    foreach ([is_array($json) ? $json : [], $post ? $_POST : [], $_GET] as $src) {
        foreach (['action', 'act'] as $k) {
            $c = $src[$k] ?? null;
            $act = is_string($c) ? strtolower(trim($c)) : '';
            if ($act !== '') {
                break 2;
            }
        }
    }

    return $act !== 'timing.click' && strlen($act) <= 64 && preg_match('/\A[a-z0-9._-]+\z/', $act) === 1 ? $act : '';
}

function flow_log_slow_request(string $kind, string $page, int $ms, string $detail = ''): void
{
    $kind = strtolower(preg_replace('/[^a-z]/', '', $kind) ?? '');
    if (!in_array($kind, ['total', 'query', 'click', 'session'], true)) {
        return;
    }
    if ($kind === 'session' && $detail !== 'sess_wait') {
        return;
    }
    $page = function_exists('flow_timing_page_slug') ? flow_timing_page_slug($page) : 'okand';
    $note = $kind === 'total' ? flow_log_slow_note_safe($detail) : '';
    if ($kind === 'session') {
        $note = 'sess_wait';
    }
    $shape = '';
    if ($kind === 'query' && preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\b(?:\s+([A-Za-z_][A-Za-z0-9_]{0,31}))?((?: \+(?:agg|hint|exists))*)/i', $detail, $shapeMatch) === 1) {
        $shape = strtoupper($shapeMatch[1]);
        $table = strtolower((string) ($shapeMatch[2] ?? ''));
        if ($table !== '') {
            $shape .= ' ' . $table;
        }
        $shape .= (string) ($shapeMatch[3] ?? '');
    }
    // Klick i dold flik (bg): märkt, inte dolt. Detaljen ingår i fingeravtrycket men inte i texten.
    $bg = $kind === 'click' && $detail === 'bg';
    $detail = $bg ? 'bg' : $shape;
    $ms = max(0, $ms);
    $label = match ($kind) {
        'query' => 'långsam fråga',
        'click' => $bg ? 'klick i bakgrundsflik' : 'långsamt klick',
        'session' => 'långsam session',
        default => 'långsam request',
    };
    $message = $label . ' ' . $ms . ' ms p=' . $page;
    // act ingår bara i texten, aldrig i fingeravtrycket nedan: antalet rader växer inte med utifrån styrda värden.
    if (strcmp($page, 'hook') === 0 && ($act = flow_log_slow_hook_act()) !== '') {
        $message .= ' act=' . $act;
    }
    if ($kind === 'query' && $detail !== '') {
        $message .= ' ' . $detail;
    }
    if ($note !== '') {
        $message .= ' ' . $note;
    }
    $window = function_exists('flow_timing_slow_window_seconds') ? flow_timing_slow_window_seconds() : 1800;
    flow_log_app_error('fart', $message, [
        'level' => 'info',
        // Nivån ingår: en rad som blir långsammare (gul -> röd) blir en ny rad med nytt id, så felrättarens markör ser den.
        'fingerprint' => hash('sha256', 'slow|' . $kind . '|' . $page . '|' . $detail . '|' . flow_log_slow_level($page, $ms, $kind)),
        'dedupe_seconds' => $window,
        'skip_request' => true,
        'path' => '/index.php?p=' . $page,
    ]);
}

function flow_log_app_error(string $surface, ?string $message = null, array $context = []): void
{
    try {
        $level = strtolower(trim((string) ($context['level'] ?? '')));
        $dir = flow_fellogg_data_dir();
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $stack = flow_log_app_error_capture_stack();
        $file = flow_log_app_error_stack_first_file($stack);
        $stackLine = flow_log_app_error_stack_first_line($stack);
        $messageText = trim((string) ($message ?? ''));
        $diag = flow_log_row_diag($context);
        $fpMessage = $messageText;
        if (isset($diag['reason'])) {
            $fpMessage .= '|' . $diag['reason'];
        }
        $fingerprint = flow_log_app_error_fingerprint($surface, $fpMessage, $stack);
        $givenFp = strtolower(trim((string) ($context['fingerprint'] ?? '')));
        if (preg_match('/\A[0-9a-f]{64}\z/', $givenFp) === 1) {
            $fingerprint = $givenFp;
        }
        $dedupeWindow = max(0, (int) ($context['dedupe_seconds'] ?? 0));
        $pathSource = array_key_exists('path', $context)
            ? (string) $context['path']
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $logTenant = flow_fellogg_tenant();
        $row = [
            'time' => function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'),
            'surface' => flow_log_mask_text($surface),
            'message' => flow_log_mask_strict($messageText, true, 4000), // 500 bara när raden annars blir över 4000 byte
            'action' => flow_log_mask_strict((string) ($_POST['action'] ?? ''), true, 200), // visas med högst 80
            'path' => flow_log_url($pathSource),
            'fingerprint' => $fingerprint,
            'count' => 1,
            'tenant_id' => $logTenant,
        ];
        if ($dedupeWindow > 0) {
            $seenAt = flow_fellogg_now();
            $row['last_seen'] = $seenAt;
            $row['opened_at'] = $seenAt;
        }
        if ($file !== '') {
            $row['file'] = $file;
        }
        if ($stackLine > 0) {
            $row['line'] = $stackLine;
        }
        $stackStored = flow_log_cut_masked(flow_log_mask_strict($stack, true, 4000), 900, true, true); // högst 900 byte
        if ($stackStored !== '') {
            $row['stack'] = $stackStored;
        }
        if ($level === 'info' || $level === 'validation') {
            $row['level'] = $level;
        }
        foreach ($diag as $key => $value) {
            $row[$key] = $value;
        }
        if (empty($context['skip_request'])) {
            foreach (flow_log_request_context() as $key => $value) {
                if (!isset($row[$key])) {
                    $row[$key] = $value;
                }
            }
        }
        $logFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $logFlags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $line = json_encode($row, $logFlags);
        if (!is_string($line) || $line === '') {
            $row['message'] = 'xAI HTTP 0 errno ' . (int) ($row['curl_errno'] ?? 0);
            $row['curl_error'] = 'log encode failed';
            $line = json_encode($row, $logFlags);
        }
        if (!is_string($line) || $line === '') {
            return;
        }
        if (strlen($line) > 4000 && isset($row['stack'])) {
            unset($row['stack']);
            $line = json_encode($row, $logFlags);
            if (!is_string($line) || $line === '') {
                return;
            }
        }
        if (strlen($line) > 4000) {
            $row['message'] = flow_log_cut_masked((string) $row['message'], 500);
            $line = json_encode($row, $logFlags);
            if (!is_string($line) || $line === '') {
                return;
            }
        }
        if (flow_log_app_error_norm($surface) === 'csrf') {
            $line = flow_csrf_log_redact($line);
        }
        $payload = $line . "\n";
        if (!function_exists('flow_remain_sql_mode')) {
            require_once __DIR__ . '/remain_sql.php';
        }
        $logPdo = function_exists('flow_log_pdo_raw') ? flow_log_pdo_raw() : null;
        $logBusy = $logPdo instanceof PDO && function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($logPdo);
        $jsonOnly = (function_exists('flow_cutover_forces_json') && flow_cutover_forces_json('app_errors'))
            || (function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'json');
        $trySql = !$jsonOnly && !$logBusy && empty($GLOBALS['_FLOW_FELLOGG_DIR']) && $logPdo instanceof PDO && function_exists('flow_log_app_error_append');
        // data/app-errors.jsonl är kund 1:s. En annan kunds fel går bara till SQL, annars till serverns error_log.
        $sharedFile = $logTenant === 1;
        if (!$trySql && !$sharedFile) {
            error_log('app_error tenant ' . $logTenant . ': ' . $line);
            return;
        }
        if ($dedupeWindow > 0) {
            if (flow_log_app_error_bump($fingerprint, $dedupeWindow, $row, $trySql)) {
                return;
            }
        }
        // Felloggen postar inte längre till Einsteins webhook. Agenter läser via p=api&r=fellogg (src/fellogg_api.php).
        if ($trySql && flow_log_app_error_append($line)) {
            return;
        }
        if (!$sharedFile) {
            error_log('app_error tenant ' . $logTenant . ': ' . $line);
            return;
        }
        if (!$jsonOnly && empty($GLOBALS['_FLOW_FELLOGG_DIR']) && function_exists('flow_cutover_log_append') && flow_cutover_log_append('app_errors', $line)) {
            return;
        }
        $path = flow_app_errors_path();
        flow_log_trim_errors($path, strlen($payload));
        $written = @file_put_contents($path, $payload, FILE_APPEND | LOCK_EX);
        if ($written === false) {
            flow_log_trim_errors($path, strlen($payload) + 1024);
            @file_put_contents($path, $payload, FILE_APPEND | LOCK_EX);
        }
    } catch (Throwable) {
    }
}

/**
 * Samma fingeravtryck inom fönstret: höj count och last_seen på raden som finns.
 * Ingen ny rad och inget webhook-anrop.
 */
function flow_log_app_error_bump(string $fingerprint, int $window, array $patch, bool $trySql): bool
{
    if ($fingerprint === '' || $window <= 0) {
        return false;
    }
    try {
        if ($trySql) {
            return flow_log_app_error_bump_sql($fingerprint, $window, $patch);
        }
        return flow_log_app_error_bump_file($fingerprint, $window, $patch);
    } catch (Throwable) {
        return false;
    }
}

function flow_log_app_error_bump_apply(array $row, int $window, array $patch): ?array
{
    $now = (int) ($patch['last_seen'] ?? flow_fellogg_now());
    $opened = (int) ($row['opened_at'] ?? 0);
    if ($opened <= 0) {
        $opened = (int) ($row['last_seen'] ?? 0);
    }
    if ($opened <= 0) {
        $parsed = strtotime((string) ($row['time'] ?? ''));
        $opened = $parsed === false ? 0 : $parsed;
    }
    if ($opened <= 0 || ($now - $opened) > $window) {
        return null;
    }
    $row['count'] = max(1, (int) ($row['count'] ?? 1)) + 1;
    $row['opened_at'] = $opened;
    $row['last_seen'] = $now;
    if (isset($patch['time'])) {
        $row['time'] = (string) $patch['time'];
    }
    if (isset($patch['message'])) {
        $row['message'] = (string) $patch['message'];
    }
    return $row;
}

function flow_log_app_error_bump_sql(string $fingerprint, int $window, array $patch): bool
{
    if (!function_exists('flow_log_pdo') || !function_exists('flow_log_line_hash')) {
        return false;
    }
    if (!function_exists('flow_log_repo')) {
        require_once __DIR__ . '/logg/LogRepository.php';
    }
    if (!function_exists('flow_log_repo')) {
        return false;
    }
    $pdo = flow_log_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    // Senaste app-felen via (kind, id), inte LIKE över hela payload.
    $stmt = flow_log_repo($pdo)->appErrorRecentStatement();
    $hit = null;
    $row = null;
    while ($cand = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!is_array($cand)) {
            continue;
        }
        $decoded = json_decode((string) ($cand['payload'] ?? ''), true);
        if (!is_array($decoded) || (string) ($decoded['fingerprint'] ?? '') !== $fingerprint) {
            continue;
        }
        $hit = $cand;
        $row = $decoded;
        break;
    }
    if (!is_array($hit) || !is_array($row)) {
        return false;
    }
    $next = flow_log_app_error_bump_apply($row, $window, $patch);
    if ($next === null) {
        return false;
    }
    $line = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line) || $line === '') {
        return false;
    }
    flow_log_repo($pdo)->updateAppErrorLine(
        flow_log_line_hash($line),
        (string) ($next['time'] ?? ''),
        $line,
        (int) $hit['id']
    );
    return true;
}

/**
 * Byter ut den senaste raden med samma fingeravtryck.
 * null = ingen träff. false = träff utanför fönstret.
 *
 * @return array{0:string,1:int}|false|null
 */
function flow_log_app_error_bump_replace(string $body, string $fingerprint, int $window, array $patch): array|false|null
{
    $lines = explode("\n", $body);
    $found = -1;
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $trim = trim((string) $lines[$i]);
        if ($trim === '') {
            continue;
        }
        $row = json_decode($trim, true);
        if (!is_array($row) || (string) ($row['fingerprint'] ?? '') !== $fingerprint) {
            continue;
        }
        $next = flow_log_app_error_bump_apply($row, $window, $patch);
        if ($next === null) {
            return false;
        }
        $encoded = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || $encoded === '') {
            return false;
        }
        $lines[$i] = $encoded;
        $found = $i;
        break;
    }
    if ($found < 0) {
        return null;
    }
    $offset = 0;
    for ($i = 0; $i < $found; $i++) {
        $offset += strlen($lines[$i]) + 1;
    }

    return [implode("\n", $lines), $offset];
}

function flow_log_app_error_bump_file(string $fingerprint, int $window, array $patch): bool
{
    $path = flow_app_errors_path();
    if (!is_file($path)) {
        return false;
    }
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        return false;
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return false;
        }
        $stat = fstat($fh);
        $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
        if ($size <= 0) {
            return false;
        }
        $tailBytes = 262144;
        $start = $size > $tailBytes ? $size - $tailBytes : 0;
        if (fseek($fh, $start) !== 0) {
            return false;
        }
        $raw = stream_get_contents($fh);
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $sliceFrom = 0;
        if ($start > 0) {
            $nl = strpos($raw, "\n");
            if ($nl === false) {
                $start = 0;
                if (fseek($fh, 0) !== 0) {
                    return false;
                }
                $raw = stream_get_contents($fh);
                if (!is_string($raw) || $raw === '') {
                    return false;
                }
            } else {
                $sliceFrom = $nl + 1;
            }
        }
        $body = substr($raw, $sliceFrom);
        $absBase = $start + $sliceFrom;
        $replaced = flow_log_app_error_bump_replace($body, $fingerprint, $window, $patch);
        if ($replaced === false) {
            return false;
        }
        if ($replaced === null && $start > 0) {
            if (fseek($fh, 0) !== 0) {
                return false;
            }
            $raw = stream_get_contents($fh);
            if (!is_string($raw) || $raw === '') {
                return false;
            }
            $replaced = flow_log_app_error_bump_replace($raw, $fingerprint, $window, $patch);
            $absBase = 0;
        }
        if (!is_array($replaced)) {
            return false;
        }
        [$newBody, $editAt] = $replaced;
        if (fseek($fh, $absBase + $editAt) !== 0) {
            return false;
        }
        $suffix = substr($newBody, $editAt);
        if (fwrite($fh, $suffix) === false) {
            return false;
        }
        $end = $absBase + $editAt + strlen($suffix);
        if ($end < $size) {
            ftruncate($fh, $end);
        }

        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function flow_log_app_error_norm(string $text): string
{
    $text = trim($text);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

function flow_log_app_error_fingerprint(string $surface, string $message, string $stack = ''): string
{
    $file = flow_log_app_error_stack_first_file($stack);
    return hash('sha256', flow_log_app_error_norm($surface) . '|' . flow_log_app_error_norm($message) . '|' . flow_log_app_error_norm($file));
}

function flow_log_app_error_webhook_seen_path(): string
{
    return flow_fellogg_data_dir() . '/app-errors-webhook-seen.json';
}

function flow_log_app_error_webhook_resolved_path(): string
{
    return flow_fellogg_data_dir() . '/app-errors-webhook-resolved.json';
}

function flow_fellogg_open_asks_path(): string
{
    return flow_fellogg_data_dir() . '/fellogg-open-asks.json';
}

function flow_log_app_error_resolved_ttl(): int
{
    return 90 * 24 * 60 * 60;
}

function flow_log_app_error_resolved_prune(array $map, ?int $now = null): array
{
    $now = $now ?? flow_fellogg_now();
    $ttl = flow_log_app_error_resolved_ttl();
    $fresh = [];
    foreach ($map as $fp => $row) {
        if (!is_string($fp) || $fp === '') {
            continue;
        }
        $at = 0;
        $by = 'einstein';
        $note = '';
        if (is_array($row)) {
            $at = (int) ($row['at'] ?? 0);
            $by = (string) ($row['by'] ?? 'einstein');
            $note = (string) ($row['note'] ?? '');
        } elseif (is_int($row) || is_numeric($row)) {
            $at = (int) $row;
        }
        if ($at <= 0 || ($now - $at) >= $ttl) {
            continue;
        }
        if ($by !== 'manual') {
            $by = 'einstein';
        }
        $fresh[$fp] = ['at' => $at, 'by' => $by, 'note' => $note];
    }
    return $fresh;
}

function flow_log_app_error_resolved_read(?int $now = null): array
{
    if (function_exists('flow_cutover_webhook_maps')) {
        $maps = flow_cutover_webhook_maps();
        if (is_array($maps)) {
            return flow_log_app_error_resolved_prune(is_array($maps['resolved'] ?? null) ? $maps['resolved'] : [], $now);
        }
    }

    return flow_log_app_error_resolved_prune(flow_fellogg_json_read(flow_log_app_error_webhook_resolved_path()), $now);
}

function flow_log_app_error_resolved_write(array $map, ?int $now = null): bool
{
    $pruned = flow_log_app_error_resolved_prune($map, $now);
    if (function_exists('flow_cutover_webhook_write') && function_exists('flow_cutover_webhook_maps')) {
        $maps = flow_cutover_webhook_maps();
        if (is_array($maps) || (function_exists('flow_cutover_sql') && flow_cutover_sql('app_errors_webhook'))) {
            $seen = is_array($maps) ? null : flow_fellogg_json_read(flow_log_app_error_webhook_seen_path());
            if (flow_cutover_webhook_write($seen, $pruned)) {
                return true;
            }
        }
    }

    return flow_fellogg_json_write(flow_log_app_error_webhook_resolved_path(), $pruned);
}

function flow_log_app_error_resolved_has(string $fingerprint, ?int $now = null): bool
{
    $fingerprint = strtolower(trim($fingerprint));
    if ($fingerprint === '') {
        return false;
    }
    $map = flow_log_app_error_resolved_read($now);
    if (isset($map[$fingerprint])) {
        return true;
    }
    if (preg_match('/\A[0-9a-f]{8,64}\z/', $fingerprint) !== 1) {
        return false;
    }
    foreach ($map as $key => $_row) {
        $key = strtolower(trim((string) $key));
        if (preg_match('/\A[0-9a-f]{8,64}\z/', $key) !== 1) {
            continue;
        }
        if (str_starts_with($fingerprint, $key) || str_starts_with($key, $fingerprint)) {
            return true;
        }
    }

    return false;
}

function flow_log_app_error_resolved_put(string $fingerprint, string $by = 'einstein', string $note = '', ?int $now = null): ?array
{
    if ($fingerprint === '') {
        return null;
    }
    $now = $now ?? flow_fellogg_now();
    $by = $by === 'manual' ? 'manual' : 'einstein';
    $map = flow_log_app_error_resolved_read($now);
    $row = ['at' => $now, 'by' => $by, 'note' => $note];
    $map[$fingerprint] = $row;
    flow_log_app_error_resolved_write($map, $now);
    return $row;
}

function flow_log_app_error_webhook_claim(string $fingerprint): bool
{
    if ($fingerprint === '') {
        return false;
    }
    $path = flow_log_app_error_webhook_seen_path();
    $now = flow_fellogg_now();
    $window = flow_log_app_error_webhook_window();
    $maps = function_exists('flow_cutover_webhook_maps') ? flow_cutover_webhook_maps() : null;
    if (is_array($maps) && function_exists('flow_cutover_webhook_mutate')) {
        // S4-4: avgör och skriv claim inne i samma lås.
        $claimed = false;
        $wrote = flow_cutover_webhook_mutate(static function (array $seen, array $resolved) use ($fingerprint, $now, $window, &$claimed): ?array {
            $fresh = [];
            foreach ($seen as $fp => $ts) {
                $at = is_int($ts) ? $ts : (int) $ts;
                if (is_string($fp) && $fp !== '' && $at > 0 && ($now - $at) < $window) {
                    $fresh[$fp] = $at;
                }
            }
            if (isset($fresh[$fingerprint])) {
                return null;
            }
            $fresh[$fingerprint] = $now;
            $claimed = true;

            return ['seen' => $fresh, 'resolved' => $resolved];
        });
        if ($wrote) {
            return $claimed;
        }
    }
    $seen = is_array($maps) ? (array) ($maps['seen'] ?? []) : flow_fellogg_json_read($path);
    $fresh = [];
    foreach ($seen as $fp => $ts) {
        if (!is_string($fp) || $fp === '') {
            continue;
        }
        $at = is_int($ts) ? $ts : (int) $ts;
        if ($at > 0 && ($now - $at) < $window) {
            $fresh[$fp] = $at;
        }
    }
    if (isset($fresh[$fingerprint])) {
        return false;
    }
    $fresh[$fingerprint] = $now;
    if (is_array($maps) || (function_exists('flow_cutover_sql') && flow_cutover_sql('app_errors_webhook') && function_exists('flow_cutover_webhook_write'))) {
        $resolved = is_array($maps) ? (array) ($maps['resolved'] ?? []) : [];
        if (!is_array($maps) && function_exists('flow_log_app_error_resolved_read')) {
            $resolved = flow_log_app_error_resolved_read($now);
        }
        if (function_exists('flow_cutover_webhook_write') && flow_cutover_webhook_write($fresh, $resolved)) {
            return true;
        }
    }
    if (!flow_fellogg_json_write($path, $fresh)) {
        return true;
    }
    return true;
}

function flow_fellogg_open_asks_read(): array
{
    $decoded = null;
    if (empty($GLOBALS['_FLOW_FELLOGG_DIR']) && function_exists('flow_log_open_asks_read')) {
        $decoded = flow_log_open_asks_read();
    }
    if (!is_array($decoded)) {
        $decoded = flow_fellogg_json_read(flow_fellogg_open_asks_path());
    }
    if (isset($decoded['asks']) && is_array($decoded['asks'])) {
        $decoded = $decoded['asks'];
    }
    $asks = [];
    foreach ($decoded as $row) {
        if (is_array($row) && trim((string) ($row['id'] ?? '')) !== '') {
            $asks[] = $row;
        }
    }
    return $asks;
}

function flow_fellogg_open_asks_write(array $asks): bool
{
    $asks = array_values($asks);
    if (empty($GLOBALS['_FLOW_FELLOGG_DIR']) && function_exists('flow_log_open_asks_write') && flow_log_open_asks_write($asks)) {
        return true;
    }
    return flow_fellogg_json_write(flow_fellogg_open_asks_path(), $asks);
}

function flow_fellogg_open_asks_sweep(array $asks, ?int $now = null): array
{
    $now = $now ?? flow_fellogg_now();
    $missAfter = 2 * 60 * 60;
    $missDedup = 24 * 60 * 60;
    foreach ($asks as $i => $ask) {
        if (!is_array($ask)) {
            continue;
        }
        $status = (string) ($ask['status'] ?? 'open');
        $askedAt = (int) ($ask['asked_at'] ?? 0);
        $posted = (int) ($ask['miss_posted_at'] ?? 0);
        $staleOpen = $status === 'open' && $askedAt > 0 && ($now - $askedAt) >= $missAfter;
        if (!$staleOpen) {
            continue;
        }
        $asks[$i]['status'] = 'miss';
        if ($posted > 0 && ($now - $posted) < $missDedup) {
            continue;
        }
        $asks[$i]['miss_posted_at'] = $now; // markeras bara: inget anrop till Einstein längre
    }
    return $asks;
}

function flow_fellogg_open_asks_persist_sweep(?int $now = null): array
{
    $asks = flow_fellogg_open_asks_sweep(flow_fellogg_open_asks_read(), $now);
    flow_fellogg_open_asks_write($asks);
    return $asks;
}

function flow_fellogg_open_ask_append(array $ask): ?array
{
    $now = flow_fellogg_now();
    $id = trim((string) ($ask['id'] ?? ''));
    if ($id === '') {
        $id = bin2hex(random_bytes(8));
    }
    $kind = (string) ($ask['kind'] ?? 'visa_mig');
    if ($kind !== 'fix') {
        $kind = 'visa_mig';
    }
    $row = [
        'id' => $id,
        'asked_at' => (int) ($ask['asked_at'] ?? $now),
        'kind' => $kind,
        'status' => 'open',
    ];
    $fingerprint = trim((string) ($ask['fingerprint'] ?? ''));
    if ($fingerprint !== '') {
        $row['fingerprint'] = $fingerprint;
    }
    $bugId = trim((string) ($ask['bug_id'] ?? ''));
    if ($bugId !== '') {
        $row['bug_id'] = $bugId;
    }
    $asks = flow_fellogg_open_asks_read();
    $asks[] = $row;
    $asks = flow_fellogg_open_asks_sweep($asks, $now);
    flow_fellogg_open_asks_write($asks);
    return $row;
}

function flow_fellogg_open_ask_ack(string $id): ?array
{
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    $asks = flow_fellogg_open_asks_sweep(flow_fellogg_open_asks_read());
    $found = null;
    foreach ($asks as $i => $ask) {
        if ((string) ($ask['id'] ?? '') === $id) {
            $asks[$i]['status'] = 'delivered';
            $found = $asks[$i];
            break;
        }
    }
    flow_fellogg_open_asks_write($asks);
    return $found;
}

function flow_fellogg_latest_visa_mig(): ?array
{
    $asks = flow_fellogg_open_asks_persist_sweep();
    $best = null;
    $bestAt = -1;
    foreach ($asks as $ask) {
        if (!is_array($ask) || (string) ($ask['kind'] ?? '') !== 'visa_mig') {
            continue;
        }
        $at = (int) ($ask['asked_at'] ?? 0);
        if ($at >= $bestAt) {
            $bestAt = $at;
            $best = $ask;
        }
    }
    return $best;
}

function flow_app_errors_stats(array $entries): array
{
    $count = 0;
    $first = '';
    $last = '';
    foreach ($entries as $row) {
        $count += max(1, (int) ($row['count'] ?? 1));
        foreach (['first', 'time'] as $key) {
            $t = trim((string) ($row[$key] ?? ''));
            if ($t !== '' && ($first === '' || strcmp($t, $first) < 0)) {
                $first = $t;
            }
        }
        foreach (['last', 'time'] as $key) {
            $t = trim((string) ($row[$key] ?? ''));
            if ($t !== '' && ($last === '' || strcmp($t, $last) > 0)) {
                $last = $t;
            }
        }
    }
    return ['count' => $count, 'first' => $first, 'last' => $last];
}

function flow_log_app_error_webhook_window(): int
{
    return 60 * 60;
}

function flow_fellogg_fp_hex(string $fp): bool
{
    return preg_match('/\A[0-9a-f]{8,64}\z/', strtolower($fp)) === 1;
}

/** Exakt träff, eller prefix när båda är minst 8 hextecken. */
function flow_fellogg_fp_matches(string $filter, string $fp): bool
{
    $filter = strtolower(trim($filter));
    $fp = strtolower(trim($fp));
    if ($filter === '' || $fp === '') {
        return false;
    }
    if ($filter === $fp) {
        return true;
    }
    if (!flow_fellogg_fp_hex($filter) || !flow_fellogg_fp_hex($fp)) {
        return false;
    }

    return str_starts_with($fp, $filter) || str_starts_with($filter, $fp);
}

/**
 * @return array{covered_by_resolved:bool,resolved_prefix:string}
 */
function flow_fellogg_resolved_cover(string $fingerprint): array
{
    $fingerprint = strtolower(trim($fingerprint));
    $hit = '';
    if ($fingerprint === '' || !function_exists('flow_log_app_error_resolved_read')) {
        return ['covered_by_resolved' => false, 'resolved_prefix' => ''];
    }
    foreach (flow_log_app_error_resolved_read() as $key => $_row) {
        $keyNorm = strtolower(trim((string) $key));
        if ($keyNorm === '' || !flow_fellogg_fp_matches($fingerprint, $keyNorm)) {
            continue;
        }
        if ($hit === '' || strlen((string) $key) > strlen($hit)) {
            $hit = (string) $key;
        }
    }

    return ['covered_by_resolved' => $hit !== '', 'resolved_prefix' => $hit];
}

/**
 * Läser felloggen. Hemligheten och lösta anteckningar ingår aldrig.
 *
 * @param array<string, mixed> $in
 * @return array{ok:bool,fingerprints:list<array{fingerprint:string,count:int,latest:string}>,secret_readable:bool,resolved:int,covered_by_resolved:bool,resolved_prefix:string}
 */
function flow_fellogg_stats(array $in): array
{
    $filter = trim((string) ($in['fingerprint'] ?? ''));
    $by = [];
    $raw = flow_app_errors_raw();
    if (is_string($raw) && trim($raw) !== '') {
        $lines = preg_split("/\n/", $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $row = json_decode((string) $line, true);
                if (!is_array($row)) {
                    continue;
                }
                $fp = trim((string) ($row['fingerprint'] ?? ''));
                if ($fp === '') {
                    $fp = flow_log_app_error_fingerprint(
                        (string) ($row['surface'] ?? ''),
                        (string) ($row['message'] ?? ''),
                        (string) ($row['file'] ?? '')
                    );
                }
                if ($fp === '') {
                    continue;
                }
                $time = trim((string) ($row['time'] ?? ''));
                if (!isset($by[$fp])) {
                    $by[$fp] = ['fingerprint' => $fp, 'count' => 0, 'latest' => ''];
                }
                $by[$fp]['count']++;
                if ($time !== '' && ($by[$fp]['latest'] === '' || strcmp($time, $by[$fp]['latest']) > 0)) {
                    $by[$fp]['latest'] = $time;
                }
            }
        }
    }
    if ($filter !== '') {
        $rows = [];
        foreach ($by as $fp => $row) {
            if (flow_fellogg_fp_matches($filter, (string) $fp)) {
                $rows[] = $row;
            }
        }
        if ($rows === []) {
            $rows = [['fingerprint' => $filter, 'count' => 0, 'latest' => '']];
        }
    } else {
        $rows = array_values($by);
    }
    $path = function_exists('flow_einstein_webhook_secret_path') ? flow_einstein_webhook_secret_path() : '';
    $readable = $path !== '' && is_file($path) && is_readable($path);
    $resolved = function_exists('flow_log_app_error_resolved_read') ? count(flow_log_app_error_resolved_read()) : 0;
    $cover = flow_fellogg_resolved_cover($filter);

    return [
        'ok' => true,
        'fingerprints' => $rows,
        'secret_readable' => $readable,
        'resolved' => $resolved,
        'covered_by_resolved' => $cover['covered_by_resolved'],
        'resolved_prefix' => $cover['resolved_prefix'],
    ];
}

/**
 * En felloggrad. Hemlighet, stack och personnummer ingår inte.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_fellogg_get(array $in): array
{
    $filter = strtolower(trim((string) ($in['fingerprint'] ?? '')));
    if (!flow_fellogg_fp_hex($filter)) {
        return ['ok' => false, 'error' => 'fingerprint saknas.', 'status' => 400];
    }
    $raw = flow_app_errors_raw();
    $hit = null;
    $count = 0;
    if (is_string($raw) && trim($raw) !== '') {
        $lines = preg_split("/\n/", $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $row = json_decode((string) $line, true);
                if (!is_array($row)) {
                    continue;
                }
                $fp = strtolower(trim((string) ($row['fingerprint'] ?? '')));
                if ($fp === '' || !flow_fellogg_fp_matches($filter, $fp)) {
                    continue;
                }
                $count++;
                $time = trim((string) ($row['time'] ?? ''));
                $prev = is_array($hit) ? trim((string) ($hit['time'] ?? '')) : '';
                if (!is_array($hit) || ($time !== '' && ($prev === '' || strcmp($time, $prev) >= 0))) {
                    $hit = $row;
                }
            }
        }
    }
    if (!is_array($hit)) {
        return [
            'ok' => true,
            'fingerprint' => $filter,
            'message' => '',
            'file' => '',
            'line' => 0,
            'time' => '',
            'surface' => '',
            'count' => 0,
        ];
    }
    $message = flow_log_mask_strict((string) ($hit['message'] ?? ''));
    $file = flow_log_mask_strict((string) ($hit['file'] ?? ''));
    $lineNo = (int) ($hit['line'] ?? 0);
    if ($lineNo <= 0 && preg_match('/\((\d+)\)/', $file, $m) === 1) {
        $lineNo = (int) $m[1];
    }
    $secretPath = function_exists('flow_einstein_webhook_secret_path') ? flow_einstein_webhook_secret_path() : '';
    if ($secretPath !== '' && is_file($secretPath)) {
        $secret = json_decode((string) @file_get_contents($secretPath), true);
        if (is_array($secret)) {
            foreach (['key', 'url'] as $key) {
                $value = trim((string) ($secret[$key] ?? ''));
                if ($value !== '' && strlen($value) >= 6) {
                    $message = str_replace($value, '[hemlighet]', $message);
                    $file = str_replace($value, '[hemlighet]', $file);
                }
            }
        }
    }

    $diag = function_exists('flow_log_row_diag') ? flow_log_row_diag($hit) : [];

    return [
        'ok' => true,
        'fingerprint' => strtolower(trim((string) ($hit['fingerprint'] ?? $filter))),
        'message' => $message,
        'file' => $file,
        'line' => $lineNo,
        'time' => flow_log_mask_text((string) ($hit['time'] ?? '')),
        'surface' => flow_log_mask_text((string) ($hit['surface'] ?? '')),
        'count' => $count,
        'curl_errno' => (int) ($diag['curl_errno'] ?? 0),
        'curl_error' => (string) ($diag['curl_error'] ?? ''),
    ];
}

/**
 * Som flow_app_errors_raw men bara de nyaste raderna ur SQL (inget COUNT av hela typen, ingen SELECT utan LIMIT).
 * Samma regler för fil och kund: kund 1 kan merga den delade filen, kund ≠ 1 läser bara sina egna rader.
 * Faller tillbaka på flow_app_errors_raw när SQL saknas.
 */
function flow_app_errors_raw_tail(int $limit): string
{
    try {
        $pdo = empty($GLOBALS['_FLOW_FELLOGG_DIR']) && function_exists('flow_log_pdo_raw') ? flow_log_pdo_raw() : null;
        if (!$pdo instanceof PDO || !function_exists('flow_log_repo')) {
            return flow_app_errors_raw();
        }
        if (function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'json') {
            $tail = [];
        } else {
            $tail = flow_log_repo($pdo)->appErrorTail(min(2000, max(400, $limit * 2)));
        }
    } catch (Throwable) {
        return flow_app_errors_raw();
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $lines = [];
    $seen = [];
    foreach (array_reverse($tail) as $payload) { // äldst först, som råtexten
        $row = json_decode($payload, true);
        if (!is_array($row)) {
            continue;
        }
        $line = json_encode($row, $flags | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
        if (!is_string($line)) {
            continue;
        }
        $seen[trim((string) ($row['fingerprint'] ?? '')) . '|' . trim((string) ($row['time'] ?? '')) . '|' . trim((string) ($row['message'] ?? ''))] = true;
        $lines[] = $line;
    }
    if (flow_fellogg_tenant() === 1) {
        $mergeFile = true;
        if (function_exists('flow_remain_sql_mode') && flow_remain_sql_mode('app_errors') === 'sql' && function_exists('flow_log_flag')) {
            try {
                $mergeFile = !flow_log_flag($pdo, 'app_error');
            } catch (Throwable) {
            }
        }
        if ($mergeFile) {
            // shortcut: filraden kan dubbelräknas mot SQL bara för kund 1 innan importflaggan är satt, när fingeravtrycket/tiden/texten skiljer; upgrade: när flaggan alltid sätts vid import.
            foreach (preg_split("/\n/", flow_app_errors_file_own(@file_get_contents(flow_app_errors_path()))) ?: [] as $extra) {
                $extra = trim((string) $extra);
                $row = $extra === '' ? null : json_decode($extra, true);
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['fingerprint'] ?? '')) . '|' . trim((string) ($row['time'] ?? '')) . '|' . trim((string) ($row['message'] ?? ''));
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $lines[] = $extra;
                }
            }
        }
    }

    return $lines === [] ? '' : implode("\n", $lines) . "\n";
}

function flow_app_errors_read(int $limit = 200): array
{
    try {
        $raw = flow_app_errors_raw_tail($limit);
        if (trim($raw) === '') {
            return [];
        }
        $lines = preg_split("/\n/", $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($lines)) {
            return [];
        }
        // Aggregera samma fingerprint → en rad (count / first / last). Senaste först.
        $byFp = [];
        $order = [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $row = json_decode((string) $lines[$i], true);
            if (!is_array($row)) {
                continue;
            }
            $surface = flow_log_mask_text((string) ($row['surface'] ?? $row['kind'] ?? ''));
            $message = flow_log_mask_text((string) ($row['message'] ?? ''));
            $file = flow_log_mask_text((string) ($row['file'] ?? ''));
            $time = flow_log_mask_text((string) ($row['time'] ?? ''));
            $fp = trim((string) ($row['fingerprint'] ?? ''));
            if ($fp === '') {
                $fp = flow_log_app_error_fingerprint($surface, $message, $file);
            }
            $stored = max(1, (int) ($row['count'] ?? 1));
            if (!isset($byFp[$fp])) {
                $byFp[$fp] = [
                    'time' => $time,
                    'first' => $time,
                    'last' => $time,
                    'surface' => $surface,
                    'message' => $message,
                    'file' => $file,
                    'fingerprint' => $fp,
                    'count' => $stored,
                ];
                $lvl = strtolower(trim((string) ($row['level'] ?? '')));
                if (in_array($lvl, ['info', 'debug', 'validation'], true)) {
                    $byFp[$fp]['level'] = $lvl; // sidan klassar som steget (flow_log_severity)
                }
                if (isset($row['last_seen'])) {
                    $byFp[$fp]['last_seen'] = (int) $row['last_seen'];
                }
                foreach (flow_log_row_diag($row) as $key => $value) {
                    $byFp[$fp][$key] = $value;
                }
                foreach (flow_app_error_row_bits($row) as $key => $value) {
                    $byFp[$fp][$key] = $value;
                }
                $order[] = $fp;
            } else {
                $byFp[$fp]['count'] += $stored;
                if ($time !== '' && ($byFp[$fp]['first'] === '' || strcmp($time, $byFp[$fp]['first']) < 0)) {
                    $byFp[$fp]['first'] = $time;
                }
                if ($time !== '' && ($byFp[$fp]['last'] === '' || strcmp($time, $byFp[$fp]['last']) > 0)) {
                    $byFp[$fp]['last'] = $time;
                    $byFp[$fp]['time'] = $time;
                    $byFp[$fp]['message'] = $message;
                    $byFp[$fp]['surface'] = $surface;
                    if ($file !== '') {
                        $byFp[$fp]['file'] = $file;
                    }
                    foreach (flow_log_row_diag($row) as $key => $value) {
                        $byFp[$fp][$key] = $value;
                    }
                    foreach (flow_app_error_row_bits($row) as $key => $value) {
                        $byFp[$fp][$key] = $value;
                    }
                }
            }
        }
        $out = [];
        foreach ($order as $fp) {
            if (count($out) >= $limit) {
                break;
            }
            $out[] = $byFp[$fp];
        }
        return $out;
    } catch (Throwable) {
        return [];
    }
}

/** Fil, rad, kort stack och det sidan redan visar i detaljen. */
function flow_app_error_row_bits(array $row): array
{
    $bits = [];
    $lineNo = (int) ($row['line'] ?? 0);
    if ($lineNo > 0 && $lineNo < 1000000) {
        $bits['line'] = $lineNo;
    }
    if ((int) ($row['order_id'] ?? 0) > 0) {
        $bits['order_id'] = (int) $row['order_id'];
    }
    // Äldre rader kan ha order (adress) och user_name (namn): persondata, visas inte.
    foreach (['action' => 80, 'path' => 300] as $key => $max) {
        $value = trim((string) ($row[$key] ?? ''));
        if ($value === '') {
            continue;
        }
        $value = flow_log_mask_text($value);
        if (strlen($value) > $max) {
            $value = function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
        }
        if ($value !== '') {
            $bits[$key] = $value;
        }
    }
    $stack = trim((string) ($row['stack'] ?? ''));
    if ($stack !== '') {
        $stack = flow_log_mask_text($stack);
        if (strlen($stack) > 1200) {
            $stack = substr($stack, 0, 1200);
        }
        if ($stack !== '') {
            $bits['stack'] = $stack;
        }
    }

    return $bits;
}

function flow_fel_normalize_flik(string $raw): string
{
    $flik = strtolower(trim($raw));

    return in_array($flik, ['bugg', 'db'], true) ? $flik : 'logg';
}

function flow_fel_active_flik(string $page): string
{
    if ($page === 'bugg') {
        return 'bugg';
    }
    if ($page === 'logg') {
        return 'logg';
    }

    return flow_fel_normalize_flik((string) ($_GET['flik'] ?? 'logg'));
}

/**
 * @param array<string, mixed> $get
 * @return array{typ:string,tid:string,dub:string,q:string,niva:string}
 */
function flow_fel_query_from_request(array $get): array
{
    $typ = trim((string) ($get['typ'] ?? ''));
    $typ = preg_replace('/[^\p{L}\p{N}._:-]/u', '', $typ) ?? '';
    if (strlen($typ) > 64) {
        $typ = '';
    }
    $tid = (string) ($get['tid'] ?? '');
    if (!in_array($tid, ['', '1h', '24h', '7d', '30d'], true)) {
        $tid = '';
    }
    $dub = (string) ($get['dub'] ?? '');
    if ($dub !== '0' && $dub !== '1') {
        $dub = '';
    }
    $niva = (string) ($get['niva'] ?? 'rod'); // standard: bara röda
    if (!in_array($niva, ['rod', 'gul', 'gron', 'alla'], true)) {
        $niva = 'rod';
    }
    $q = trim((string) ($get['q'] ?? ''));
    if (function_exists('mb_substr')) {
        $q = mb_substr($q, 0, 80, 'UTF-8');
    } elseif (strlen($q) > 80) {
        $q = substr($q, 0, 80);
    }

    return ['typ' => $typ, 'tid' => $tid, 'dub' => $dub, 'q' => $q, 'niva' => $niva];
}

function flow_fel_time_ok(string $time, string $tid, int $now): bool
{
    if ($tid === '') {
        return true;
    }
    $span = ['1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000][$tid] ?? 0;
    if ($span === 0) {
        return true;
    }
    $stamp = strtotime($time);
    if ($stamp === false) {
        return false;
    }

    return $stamp >= ($now - $span) && $stamp <= ($now + 120);
}

function flow_fel_search_blob(array $row): string
{
    $parts = [];
    foreach (['message', 'surface', 'file', 'url', 'reason', 'stack', 'action', 'path', 'curl_error'] as $key) {
        $parts[] = (string) ($row[$key] ?? '');
    }
    $text = implode(' ', $parts);

    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

/**
 * @param array<string, mixed> $query
 */
function flow_fel_entry_matches(array $row, array $query, ?int $now = null): bool
{
    $now = $now ?? time();
    $typ = (string) ($query['typ'] ?? '');
    if ($typ !== '' && (string) ($row['surface'] ?? '') !== $typ) {
        return false;
    }
    $niva = (string) ($query['niva'] ?? 'alla');
    if (in_array($niva, ['rod', 'gul', 'gron'], true) && flow_log_severity($row) !== $niva) {
        return false;
    }
    $count = max(1, (int) ($row['count'] ?? 1));
    $dub = (string) ($query['dub'] ?? '');
    if ($dub === '1' && $count < 2) {
        return false;
    }
    if ($dub === '0' && $count > 1) {
        return false;
    }
    $when = trim((string) ($row['time'] ?? $row['last'] ?? ''));
    if (!flow_fel_time_ok($when, (string) ($query['tid'] ?? ''), $now)) {
        return false;
    }
    $q = trim((string) ($query['q'] ?? ''));
    if ($q === '') {
        return true;
    }
    $needle = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);

    return str_contains(flow_fel_search_blob($row), $needle);
}

/**
 * Antal fel (summa av count) per nivå, samma enhet som «N fel» i rubriken.
 *
 * @param list<array<string, mixed>> $entries
 * @return array{rod:int,gul:int,gron:int}
 */
function flow_fel_niva_counts(array $entries): array
{
    $n = ['rod' => 0, 'gul' => 0, 'gron' => 0];
    foreach ($entries as $row) {
        if (is_array($row)) {
            $n[flow_log_severity($row)] += max(1, (int) ($row['count'] ?? 1));
        }
    }

    return $n;
}

/**
 * @param list<array<string, mixed>> $entries
 * @return list<string>
 */
function flow_fel_types(array $entries): array
{
    $types = [];
    foreach ($entries as $row) {
        if (!is_array($row)) {
            continue;
        }
        $surface = trim((string) ($row['surface'] ?? ''));
        if ($surface !== '') {
            $types[$surface] = $surface;
        }
    }
    $list = array_values($types);
    sort($list, SORT_STRING);

    return $list;
}

/**
 * @param array<string, mixed> $extra
 */
function flow_fel_url(array $extra = []): string
{
    $flik = flow_fel_normalize_flik((string) ($extra['flik'] ?? 'logg'));
    $q = ['p' => 'fel', 'flik' => $flik];
    $company = trim((string) ($extra['co'] ?? ''));
    if ($company === '' && function_exists('flow_selected_company')) {
        $company = flow_selected_company();
    }
    if ($company !== '') {
        $q['co'] = $company;
    }
    if ($flik === 'logg') {
        foreach (flow_fel_query_from_request($extra) as $key => $value) {
            if ($value !== '' && !($key === 'niva' && $value === 'rod')) { // rod är standard och behöver inte stå i adressen
                $q[$key] = $value;
            }
        }
    }
    $flash = trim((string) ($extra['flash'] ?? ''));
    if ($flash !== '') {
        $q['flash'] = $flash;
    }

    return flow_url('index.php?' . http_build_query($q));
}

function flow_fel_should_redirect(string $page): bool
{
    if ($page !== 'logg' && $page !== 'bugg') {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    if ($page === 'bugg' && trim((string) ($_GET['file'] ?? '')) !== '') {
        return false;
    }
    if ((string) ($_SERVER['HTTP_X_FLOW_PARTIAL'] ?? '') === '1') {
        return false;
    }

    return true;
}

function flow_fel_legacy_target(string $page): string
{
    $extra = ['flik' => $page === 'bugg' ? 'bugg' : 'logg'];
    foreach (['co', 'flash', 'typ', 'tid', 'dub', 'q'] as $key) {
        if (isset($_GET[$key])) {
            $extra[$key] = (string) $_GET[$key];
        }
    }

    return flow_fel_url($extra);
}

function flow_require_csrf(): void
{
    if (flow_csrf_ok()) {
        return;
    }
    // Bara fellogg. Avvisningen är kvar; ingen utloggning och ingen annan åtgärd.
    flow_log_app_error('csrf', 'Ogiltig session.', flow_csrf_log_context());
    if (flow_wants_json()) {
        flow_json(['ok' => false, 'error' => 'Ogiltig session. Ladda om sidan.'], 419);
    }
    http_response_code(419);
    header('Content-Type: text/html; charset=utf-8');
    $href = function_exists('flow_url') ? flow_url('index.php?p=reminders') : 'index.php?p=reminders';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>FLOW</title><p>Ogiltig session.</p><p><a href="' . e($href) . '">Ladda om sidan</a></p>';
    exit;
}

function flow_reject_get_webhook_token(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        return;
    }
    if (trim((string) ($_GET['token'] ?? '')) === '') {
        return;
    }
    http_response_code(405);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'error' => 'Token tas inte emot via GET.']);
    exit;
}

function flow_incoming_body_token(): string
{
    $posted = trim((string) ($_POST['token'] ?? ''));
    if ($posted !== '') {
        return $posted;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return '';
    }
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (!str_contains($type, 'json')) {
        return '';
    }
    if (!isset($GLOBALS['_FLOW_RAW_BODY']) || !is_string($GLOBALS['_FLOW_RAW_BODY'])) {
        $raw = file_get_contents('php://input');
        $GLOBALS['_FLOW_RAW_BODY'] = is_string($raw) ? $raw : '';
    }
    $decoded = json_decode($GLOBALS['_FLOW_RAW_BODY'], true);
    if (!is_array($decoded)) {
        return '';
    }
    return trim((string) ($decoded['token'] ?? ''));
}

function flow_incoming_token_ok(string $expected): bool
{
    if ($expected === '') {
        return false;
    }
    // Övriga ingångar: bara POST (Authorization, X-Webhook-Token eller body).
    // Query-token hör bara till tick.php och sms-cron.php, via flow_cron_token_matches.
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return false;
    }
    // Flows nycklar gäller bara tenant 1. Kundens token godtas aldrig här (bara på den generella vägen i hook.php).
    if (function_exists('flow_tenant_webhook_auth') && flow_tenant_webhook_auth() === false) {
        return false;
    }
    $candidates = [];
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        $candidates[] = trim($m[1]);
    }
    $candidates[] = trim((string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));
    $candidates[] = flow_incoming_body_token();

    foreach ($candidates as $given) {
        if ($given !== '' && hash_equals($expected, $given)) {
            return true;
        }
    }
    return false;
}

/**
 * Tar bort cron-token från query, REQUEST_URI och QUERY_STRING innan något loggas.
 * Värdet sparas bara i minnet tills jämförelsen är klar.
 */
function flow_cron_capture_query_token(): void
{
    if (!empty($GLOBALS['_FLOW_CRON_QUERY_TOKEN_READY'])) {
        return;
    }
    $GLOBALS['_FLOW_CRON_QUERY_TOKEN'] = trim((string) ($_GET['token'] ?? ''));
    $GLOBALS['_FLOW_CRON_QUERY_TOKEN_READY'] = true;
    unset($_GET['token']);
    if (isset($_REQUEST['token'])) {
        unset($_REQUEST['token']);
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($uri !== '') {
        $_SERVER['REQUEST_URI'] = flow_log_safe_path($uri);
    }
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    if ($qs !== '') {
        parse_str($qs, $q);
        if (is_array($q)) {
            unset($q['token']);
            $_SERVER['QUERY_STRING'] = http_build_query($q);
        }
    }
}

/**
 * Egen cron-token för tick.php eller sms-cron.php. Inte webbshopens nyckel
 * och inte hookens token: anroparen skickar den hemlighet just den ingången äger.
 * GET ?token= (cron kan ofta bara sätta en URL) och POST (Authorization,
 * X-Webhook-Token eller body). Jämförelsen är hash_equals. Värdet loggas inte
 * och skrivs inte tillbaka i svaret.
 */
function flow_cron_token_matches(string $expected): bool
{
    flow_cron_capture_query_token();
    if ($expected === '') {
        unset($GLOBALS['_FLOW_CRON_QUERY_TOKEN']);

        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    if ($method === 'GET') {
        $given = (string) ($GLOBALS['_FLOW_CRON_QUERY_TOKEN'] ?? '');
        unset($GLOBALS['_FLOW_CRON_QUERY_TOKEN']);

        return $given !== '' && hash_equals($expected, $given);
    }
    unset($GLOBALS['_FLOW_CRON_QUERY_TOKEN']);
    if ($method !== 'POST') {
        return false;
    }

    return flow_incoming_token_ok($expected);
}

function flow_cron_send_headers(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || headers_sent()) {
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

/** @return list<string> */
function flow_cron_allow_ips(): array
{
    if (array_key_exists('_FLOW_CRON_ALLOW_IPS', $GLOBALS)) {
        $raw = $GLOBALS['_FLOW_CRON_ALLOW_IPS'];
    } else {
        $env = getenv('FLOW_CRON_ALLOW_IPS');
        if (is_string($env) && trim($env) !== '') {
            $raw = explode(',', $env);
        } else {
            $cfg = function_exists('flow_config') ? (flow_config()['cron_allow_ips'] ?? []) : [];
            $raw = is_array($cfg) ? $cfg : [];
        }
    }
    if (is_string($raw)) {
        $raw = trim($raw) === '' ? [] : explode(',', $raw);
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $ip) {
        $ip = trim((string) $ip);
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $out[] = $ip;
        }
    }

    return $out;
}

function flow_cron_client_ip(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return '';
    }

    return $ip;
}

function flow_cron_rate_limit(): int
{
    if (array_key_exists('_FLOW_CRON_RATE_LIMIT', $GLOBALS)) {
        return max(0, (int) $GLOBALS['_FLOW_CRON_RATE_LIMIT']);
    }
    $env = getenv('FLOW_CRON_RATE_LIMIT');
    if (is_string($env) && $env !== '') {
        return max(0, (int) $env);
    }
    $cfg = function_exists('flow_config') ? (flow_config()['cron_rate_limit'] ?? 0) : 0;

    return max(0, (int) $cfg);
}

function flow_cron_rate_window(): int
{
    $window = (int) ($GLOBALS['_FLOW_CRON_RATE_WINDOW'] ?? 60);

    return $window > 0 ? $window : 60;
}

function flow_cron_rate_dir(): string
{
    $override = $GLOBALS['_FLOW_CRON_RATE_DIR'] ?? getenv('FLOW_CRON_RATE_DIR');
    if (is_string($override) && $override !== '') {
        return rtrim($override, '/');
    }

    return rtrim(sys_get_temp_dir(), '/') . '/flow-cron-rate';
}

/**
 * Tom tillåtelista och tak 0 betyder av, så webbhotellet inte behöver ändras. Taket räknas per adress och ingång.
 * REMOTE_ADDR används, inte X-Forwarded-For. Returnerar ip, rate eller null.
 * Skriver aldrig token.
 */
function flow_cron_access_block(): ?string
{
    $allow = flow_cron_allow_ips();
    $ip = flow_cron_client_ip();
    if ($allow !== []) {
        $listed = false;
        foreach ($allow as $item) {
            if (hash_equals($item, $ip)) {
                $listed = true;
                break;
            }
        }
        if (!$listed) {
            return 'ip';
        }
    }
    $limit = flow_cron_rate_limit();
    if ($limit <= 0) {
        return null;
    }
    $dir = flow_cron_rate_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return null;
    }
    // Ett tak per adress och ingång (tick.php, sms-cron.php, jobb.php). Med en cron-rad per jobb ska en extra rad
    // från samma adress inte äta av tickens eller sms-cronens tak och ge dem 429.
    $entry = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? '')));
    $file = $dir . '/' . hash('sha256', ($ip === '' ? 'none' : $ip) . '|' . $entry);
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return null;
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return null;
        }
        $now = time();
        $window = flow_cron_rate_window();
        $raw = stream_get_contents($fh);
        $times = [];
        foreach (preg_split('/\s+/', trim((string) $raw)) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            $stamp = (int) $part;
            if ($stamp > 0 && ($now - $stamp) < $window) {
                $times[] = $stamp;
            }
        }
        if (count($times) >= $limit) {
            return 'rate';
        }
        $times[] = $now;
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, implode(' ', $times));
        fflush($fh);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    return null;
}

/**
 * HTTP-grind för de två cron-ingångarna. false betyder att svaret redan är skickat.
 * Feltexten är fast och innehåller inte token.
 */
function flow_cron_http_gate(callable $tokenOk): bool
{
    flow_cron_send_headers();
    flow_cron_capture_query_token();
    $block = flow_cron_access_block();
    if ($block !== null) {
        unset($GLOBALS['_FLOW_CRON_QUERY_TOKEN']);
        http_response_code($block === 'rate' ? 429 : 403);
        echo json_encode([
            'ok' => false,
            'error' => $block === 'rate' ? 'För många anrop.' : 'Otillåten adress.',
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        return false;
    }
    if (!$tokenOk()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.'], JSON_INVALID_UTF8_SUBSTITUTE);

        return false;
    }

    return true;
}
