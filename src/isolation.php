<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/orders/OrderRepository.php';

/**
 * Isolerad körning. Nätspärren är en Linux-nätverksnamespace utan
 * default-route, skapad av scripts/isolation-launch innan kommandot startar.
 *
 * FLOW_ISOLATION=1 och curl-/HTTP-hjälparna är inte nätspärr.
 * Saknas namespacen, eller är runtime ofullständig, avbryts starten.
 * Avstängd isolering anropar curl_exec och file_get_contents oförändrat.
 *
 * Syntetisk SQLite här är inte en sanerad live-kopia och inte en
 * jämförelse mot app.example.com.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

const FLOW_ISOLATION_MARKER = 'flowstack-isolation-v1';
const FLOW_ISOLATION_PLACEHOLDER = 'isolation-local-not-a-secret';

final class FlowIsolationDenyStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        unset($mode, $options, $opened_path);
        if (function_exists('flow_isolation_note')) {
            flow_isolation_note('network', flow_isolation_channel_for_url($path));
        }

        return false;
    }

    public function stream_read(int $count): string
    {
        unset($count);

        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_write(string $data): int
    {
        unset($data);

        return 0;
    }

    public function stream_close(): void
    {
    }

    public function stream_flush(): bool
    {
        return false;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        unset($offset, $whence);

        return false;
    }

    /** @return array<int|string, mixed>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        unset($path, $flags);

        return false;
    }
}

function flow_isolation_active(): bool
{
    $state = $GLOBALS['_FLOW_ISOLATION'] ?? null;

    return is_array($state) && !empty($state['active']);
}

function flow_isolation_root(): string
{
    $state = $GLOBALS['_FLOW_ISOLATION'] ?? null;
    if (!is_array($state)) {
        return '';
    }

    return is_string($state['root'] ?? null) ? $state['root'] : '';
}

function flow_isolation_repo_roots(): array
{
    $roots = [dirname(__DIR__)];
    if (defined('FLOW_ROOT')) {
        $roots[] = (string) FLOW_ROOT;
    }

    return $roots;
}

function flow_isolation_reject_repo(string $real): void
{
    foreach (flow_isolation_repo_roots() as $root) {
        $repo = realpath($root);
        if (!is_string($repo) || $repo === '') {
            continue;
        }
        if ($real === $repo || str_starts_with($real, $repo . '/')) {
            throw new RuntimeException('isolation root refused');
        }
    }
}

function flow_isolation_reject_symlinks(string $root): void
{
    if (is_link($root)) {
        throw new RuntimeException('isolation root refused');
    }
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
    } catch (UnexpectedValueException $e) {
        throw new RuntimeException('isolation root refused', 0, $e);
    }
    foreach ($iterator as $file) {
        if ($file->isLink()) {
            throw new RuntimeException('isolation root refused');
        }
    }
}

function flow_isolation_register_streams(): void
{
    if (!flow_isolation_active() || !empty($GLOBALS['_FLOW_ISOLATION_STREAMS'])) {
        return;
    }
    foreach (['http', 'https'] as $scheme) {
        if (in_array($scheme, stream_get_wrappers(), true)) {
            stream_wrapper_unregister($scheme);
        }
        stream_wrapper_register($scheme, FlowIsolationDenyStream::class);
    }
    $GLOBALS['_FLOW_ISOLATION_STREAMS'] = true;
}

function flow_isolation_note(string $layer, string $channel): void
{
    if (!isset($GLOBALS['_FLOW_ISOLATION']) || !is_array($GLOBALS['_FLOW_ISOLATION'])) {
        return;
    }
    $clean = strtolower($channel);
    if (str_contains($clean, '://')) {
        $clean = flow_isolation_channel_for_url($clean);
    }
    $clean = preg_replace('/[^a-z0-9_-]/', '', $clean) ?? '';
    if ($clean === '') {
        $clean = 'http';
    }
    $denials = $GLOBALS['_FLOW_ISOLATION']['denials'] ?? [];
    if (!is_array($denials)) {
        $denials = [];
    }
    $denials[] = ['layer' => $layer, 'channel' => $clean];
    if (count($denials) > 80) {
        $denials = array_slice($denials, -80);
    }
    $GLOBALS['_FLOW_ISOLATION']['denials'] = $denials;
}

/** @return list<array{layer:string,channel:string}> */
function flow_isolation_denials(): array
{
    $state = $GLOBALS['_FLOW_ISOLATION'] ?? null;
    if (!is_array($state) || !is_array($state['denials'] ?? null)) {
        return [];
    }
    $out = [];
    foreach ($state['denials'] as $row) {
        if (is_array($row)) {
            $out[] = [
                'layer' => (string) ($row['layer'] ?? ''),
                'channel' => (string) ($row['channel'] ?? ''),
            ];
        }
    }

    return $out;
}

function flow_isolation_channel_for_url(string $url): string
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $known = [
        'graph.microsoft.com' => 'graph',
        'login.microsoftonline.com' => 'graph',
        'apps.fortnox.se' => 'fortnox',
        'api.fortnox.se' => 'fortnox',
        'identity.vismaonline.com' => 'spiris',
        'eaccountingapi.vismaonline.com' => 'spiris',
        'www.wixapis.com' => 'wix',
        'api.x.ai' => 'xai',
        'api.suresms.com' => 'sms',
        'oauth2.googleapis.com' => 'google',
        'gmail.googleapis.com' => 'google',
        'www.googleapis.com' => 'google',
        'people.googleapis.com' => 'google',
    ];
    if (isset($known[$host])) {
        return $known[$host];
    }
    if ($host !== '' && str_contains($host, 'ellevio')) {
        return 'ellevio';
    }
    if ($host !== '' && (str_contains($host, 'lantmateriet') || str_contains($host, 'kalkyl'))) {
        return 'lantmateriet';
    }
    if ($host !== '' && str_contains($host, 'smtp')) {
        return 'smtp';
    }
    if ($host !== '' && str_contains($host, 'solkoll')) {
        return 'solkoll';
    }

    return 'http';
}

/**
 * En /0, eller halvorna 0.0.0.0/1 och 128.0.0.0/1, är en användbar default.
 * Mask och destination i /proc/net/route är little-endian.
 *
 * @param list<string> $cols
 */
function flow_isolation_ipv4_route_is_egress(array $cols): bool
{
    $dest = strtolower($cols[1] ?? '');
    $mask = strtolower($cols[7] ?? '');
    if ($mask === '00000000') {
        return true;
    }
    if ($mask === '00000080' && ($dest === '00000000' || $dest === '00000080')) {
        return true;
    }

    return $dest === '00000000' && $mask === '';
}

/**
 * ::/0, ::/1 och 8000::/1 är en användbar default. RTF_REJECT räknas inte.
 *
 * @param list<string> $cols
 */
function flow_isolation_ipv6_route_is_egress(array $cols): bool
{
    if (count($cols) < 9) {
        return false;
    }
    $flags = hexdec($cols[8]);
    if (($flags & 0x0200) !== 0) {
        return false;
    }
    $dest = strtolower($cols[0]);
    $prefix = strtolower($cols[1]);
    $zeros = str_repeat('0', 32);
    $high = '8' . str_repeat('0', 31);
    if ($prefix === '00' && $dest === $zeros) {
        return true;
    }

    return $prefix === '01' && ($dest === $zeros || $dest === $high);
}

/**
 * null när tabellerna är läsbara och saknar användbar default-route.
 * Tom eller oläsbar IPv4-tabell är inte ett bevis. $v6 null betyder oläsbar.
 */
function flow_isolation_route_block_from_tables(?string $v4, ?string $v6): ?string
{
    if (!is_string($v4) || trim($v4) === '' || !str_starts_with($v4, 'Iface')) {
        return 'ipv4 route table is missing or empty';
    }
    $lines = preg_split("/\n/", $v4) ?: [];
    foreach ($lines as $i => $line) {
        if ($i === 0 || trim($line) === '') {
            continue;
        }
        $cols = preg_split('/\s+/', trim($line)) ?: [];
        if (flow_isolation_ipv4_route_is_egress($cols)) {
            return 'ipv4 default route is present';
        }
    }
    if (!is_string($v6)) {
        return 'ipv6 route table is unreadable';
    }
    foreach (preg_split("/\n/", $v6) ?: [] as $line) {
        if (trim($line) === '') {
            continue;
        }
        $cols = preg_split('/\s+/', trim($line)) ?: [];
        if (flow_isolation_ipv6_route_is_egress($cols)) {
            return 'ipv6 default route is present';
        }
    }

    return null;
}

/**
 * null när routingtabellen är läsbar och saknar användbar default-route.
 * Tom eller oläsbar tabell är inte ett bevis.
 */
function flow_isolation_route_block(): ?string
{
    $v4 = @file_get_contents('/proc/net/route');
    $v6 = @file_get_contents('/proc/net/ipv6_route');

    return flow_isolation_route_block_from_tables(is_string($v4) ? $v4 : null, is_string($v6) ? $v6 : null);
}

function flow_isolation_kernel_enforced(): bool
{
    return flow_isolation_route_block() === null;
}

/** @return array<string, mixed> */
function flow_isolation_status(): array
{
    $state = $GLOBALS['_FLOW_ISOLATION'] ?? null;
    $flag = is_array($state) && !empty($state['fail_closed']);

    return [
        'active' => flow_isolation_active(),
        'root_set' => flow_isolation_root() !== '',
        'schedules' => flow_isolation_schedules_enabled(),
        'kernel_enforced' => flow_isolation_kernel_enforced(),
        'network_denied' => flow_isolation_kernel_enforced(),
        'fail_closed' => flow_isolation_active() && (flow_isolation_root() === '' || $flag),
        'sanitized_live_copy' => false,
        'same_data_comparison' => false,
        'baseline' => 'current-app.example.com-not-compared',
    ];
}

function flow_isolation_schedules_enabled(): bool
{
    if (!flow_isolation_active()) {
        return true;
    }

    return false;
}

function flow_isolation_write(string $path, string $contents): void
{
    if (is_link($path) || is_link(dirname($path))) {
        throw new RuntimeException('isolation root refused');
    }
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        throw new RuntimeException('isolation root refused');
    }
    @chmod($path, 0600);
}

function flow_isolation_materialize(string $root): string
{
    $root = rtrim($root, '/');
    if ($root === '' || $root[0] !== '/' || str_contains($root, "\0") || is_link($root)) {
        throw new RuntimeException('isolation root refused');
    }
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('isolation root refused');
    }
    if (is_link($root)) {
        throw new RuntimeException('isolation root refused');
    }
    $real = realpath($root);
    if ($real === false || !is_dir($real)) {
        throw new RuntimeException('isolation root refused');
    }
    flow_isolation_reject_repo($real);
    if (is_file($real . '/isolation.json')) {
        $existing = json_decode((string) file_get_contents($real . '/isolation.json'), true);
        if (!is_array($existing) || ($existing['marker'] ?? '') !== FLOW_ISOLATION_MARKER) {
            throw new RuntimeException('isolation root refused');
        }
    }
    foreach (['db', 'queue', 'secrets', 'cron', 'webhooks', 'baseline', 'data'] as $dir) {
        $path = $real . '/' . $dir;
        if (is_link($path)) {
            throw new RuntimeException('isolation root refused');
        }
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('isolation root refused');
        }
        if (is_link($path)) {
            throw new RuntimeException('isolation root refused');
        }
        @chmod($path, 0700);
    }
    $secretPath = $real . '/secrets/suresms.json';
    if (is_file($secretPath)) {
        $old = json_decode((string) file_get_contents($secretPath), true);
        if (!is_array($old) || ($old['password'] ?? '') !== FLOW_ISOLATION_PLACEHOLDER) {
            throw new RuntimeException('isolation root refused');
        }
    }
    flow_isolation_reject_symlinks($real);
    $tick = bin2hex(random_bytes(16));
    $hook = bin2hex(random_bytes(16));
    flow_isolation_write($real . '/cron/tick.token', $tick);
    flow_isolation_write($real . '/webhooks/hook.token', $hook);
    $secret = json_encode([
        'password' => FLOW_ISOLATION_PLACEHOLDER,
        'tick_token' => $tick,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $marker = json_encode([
        'marker' => FLOW_ISOLATION_MARKER,
        'schedules' => false,
        'synthetic' => true,
        'sanitized_live_copy' => false,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($secret) || !is_string($marker)) {
        throw new RuntimeException('isolation root refused');
    }
    flow_isolation_write($secretPath, $secret);
    flow_isolation_write($real . '/isolation.json', $marker);
    flow_isolation_reject_symlinks($real);

    return $real;
}

function flow_isolation_validate_root(string $given): ?string
{
    if ($given === '' || $given[0] !== '/' || str_contains($given, "\0") || is_link($given)) {
        return null;
    }
    $real = realpath($given);
    if ($real === false || !is_dir($real) || is_link($given)) {
        return null;
    }
    try {
        flow_isolation_reject_repo($real);
        flow_isolation_reject_symlinks($real);
    } catch (Throwable) {
        return null;
    }
    $markerPath = $real . '/isolation.json';
    if (!is_file($markerPath) || is_link($markerPath)) {
        return null;
    }
    $json = json_decode((string) file_get_contents($markerPath), true);
    if (!is_array($json) || ($json['marker'] ?? '') !== FLOW_ISOLATION_MARKER) {
        return null;
    }
    if (($json['schedules'] ?? true) !== false || ($json['synthetic'] ?? false) !== true || ($json['sanitized_live_copy'] ?? true) !== false) {
        return null;
    }
    $secretPath = $real . '/secrets/suresms.json';
    if (!is_file($secretPath) || is_link($secretPath)) {
        return null;
    }
    $secret = json_decode((string) file_get_contents($secretPath), true);
    if (!is_array($secret) || ($secret['password'] ?? '') !== FLOW_ISOLATION_PLACEHOLDER) {
        return null;
    }
    foreach (['db', 'queue', 'secrets', 'cron', 'webhooks', 'baseline', 'data'] as $dir) {
        if (!is_dir($real . '/' . $dir) || is_link($real . '/' . $dir)) {
            return null;
        }
    }

    return $real;
}

function flow_isolation_activate(string $real): void
{
    $GLOBALS['_FLOW_ISOLATION'] = [
        'active' => true,
        'root' => $real,
        'fail_closed' => false,
        'denials' => [],
    ];
    $GLOBALS['_FLOW_DATA_DIR'] = $real . '/data';
    $GLOBALS['_FLOW_TICK_TOKEN_FILE'] = $real . '/cron/tick.token';
    flow_isolation_register_streams();
}

function flow_isolation_refuse(string $message): never
{
    $line = 'BLOCKER: ' . $message;
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        fwrite(STDERR, $line . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }
    echo $line . "\n";
    exit(1);
}

function flow_isolation_require_startup(): void
{
    if (getenv('FLOW_ISOLATION') !== '1') {
        return;
    }
    if (flow_isolation_active() && flow_isolation_root() !== '' && empty($GLOBALS['_FLOW_ISOLATION']['fail_closed'])) {
        $block = flow_isolation_route_block();
        if ($block !== null) {
            flow_isolation_refuse('isolation refused: ' . $block . '. The isolation env flag and transport wrappers are not network denial.');
        }

        return;
    }
    $block = flow_isolation_route_block();
    if ($block !== null) {
        flow_isolation_refuse('isolation refused: ' . $block . '. The isolation env flag and transport wrappers are not network denial.');
    }
    $given = getenv('FLOW_ISOLATION_ROOT');
    $real = flow_isolation_validate_root(is_string($given) ? $given : '');
    if ($real === null) {
        flow_isolation_refuse('isolation refused: runtime is missing, incomplete, a symlink, or not this runtime. Schedules stay off.');
    }
    flow_isolation_activate($real);
}

function flow_isolation_guard_entry(string $mode): void
{
    if (getenv('FLOW_ISOLATION') !== '1') {
        return;
    }
    flow_isolation_require_startup();
    if ($mode === 'schedule') {
        $json = json_encode([
            'ok' => false,
            'isolation' => true,
            'schedules' => false,
            'sent' => 0,
            'sent_email' => 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = is_string($json) ? $json : '{"ok":false,"isolation":true,"schedules":false,"sent":0}';
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            fwrite(STDOUT, $json . PHP_EOL);
            exit(0);
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo $json;
        exit(0);
    }
    if ($mode === 'webhook') {
        $json = json_encode(flow_isolation_webhook_denial(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = is_string($json) ? $json : '{"ok":false,"isolation":true}';
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo $json;
        exit(0);
    }
}

/** @return array<string, mixed> */
function flow_isolation_boot(string $root): array
{
    if (flow_isolation_route_block() !== null) {
        throw new RuntimeException('isolation refused: network namespace is not enforced');
    }
    $real = flow_isolation_materialize($root);
    flow_isolation_activate($real);

    return flow_isolation_status();
}

function flow_isolation_guard_path(string $path): void
{
    if (!flow_isolation_active()) {
        return;
    }
    $root = flow_isolation_root();
    if ($root === '' || str_contains($path, "\0")) {
        throw new RuntimeException('isolation refuses path');
    }
    if (is_link($path)) {
        $real = realpath($path);
        if (!is_string($real) || !str_starts_with($real, $root . '/')) {
            throw new RuntimeException('isolation refuses path');
        }

        return;
    }
    $real = realpath($path);
    if (is_string($real)) {
        if (!str_starts_with($real, $root . '/')) {
            throw new RuntimeException('isolation refuses path');
        }

        return;
    }
    $cursor = $path;
    for ($guard = 0; $guard < 20; $guard++) {
        $parent = dirname($cursor);
        if ($parent === $cursor) {
            throw new RuntimeException('isolation refuses path');
        }
        if (is_link($parent)) {
            $realParent = realpath($parent);
            if (!is_string($realParent) || ($realParent !== $root && !str_starts_with($realParent, $root . '/'))) {
                throw new RuntimeException('isolation refuses path');
            }

            return;
        }
        if (is_dir($parent)) {
            $realParent = realpath($parent);
            if (!is_string($realParent) || ($realParent !== $root && !str_starts_with($realParent, $root . '/'))) {
                throw new RuntimeException('isolation refuses path');
            }

            return;
        }
        $cursor = $parent;
    }
    throw new RuntimeException('isolation refuses path');
}

function flow_isolation_queue_file(): string
{
    if (!flow_isolation_active()) {
        return '';
    }
    $root = flow_isolation_root();
    if ($root === '') {
        return '';
    }

    return $root . '/queue/external-queue.json';
}

function flow_isolation_tick_token_file(): string
{
    if (!flow_isolation_active()) {
        return '';
    }
    $root = flow_isolation_root();
    if ($root === '') {
        return '';
    }

    return $root . '/cron/tick.token';
}

/** @return array<string, mixed> */
function flow_isolation_webhook_denial(): array
{
    return [
        'ok' => false,
        'isolation' => true,
        'schedules' => false,
        'error' => 'isolation',
    ];
}

/**
 * @param callable():mixed $send
 */
function flow_isolation_transport(string $channel, callable $send): mixed
{
    if (!flow_isolation_active()) {
        return $send();
    }
    flow_isolation_note('transport', $channel);

    return ['ok' => false, 'isolation' => true, 'channel' => $channel, 'sent' => false];
}

/**
 * Avstängd isolering anropar curl_exec oförändrat.
 * Anslutningen ligger kvar: anroparen sparar svaret.
 * flow_pdo_release_if_idle hör till anroparen, inte hit.
 *
 * @param CurlHandle|resource $ch
 */
function flow_isolation_curl_exec($ch, string $channel = ''): string|bool
{
    unset($GLOBALS['_FLOW_CURL_LAST_TIMING']);
    $GLOBALS['_FLOW_CURL_EXEC_CALLS'] = (int) ($GLOBALS['_FLOW_CURL_EXEC_CALLS'] ?? 0) + 1;
    if (flow_isolation_active()) {
        $url = '';
        if ($ch instanceof CurlHandle || is_resource($ch)) {
            $url = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        }
        $label = $channel !== '' ? $channel : flow_isolation_channel_for_url($url);
        flow_isolation_note('transport', $label);
        flow_isolation_note('network', $url !== '' ? flow_isolation_channel_for_url($url) : $label);

        return false;
    }
    // Anslutningen ligger kvar: avstängd isolering anropar curl_exec oförändrat.
    // flow_pdo_release_if_idle hör till anroparen, inte hit.
    $out = flow_isolation_curl_run($ch);
    $GLOBALS['_FLOW_CURL_LAST_TIMING'] = flow_isolation_curl_timing($ch);

    return $out;
}

/** @param CurlHandle|resource $ch */
function flow_isolation_curl_run($ch): string|bool
{
    if (flow_http_ipv4_only()) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }

    return curl_exec($ch);
}

/** Config `http_ipv4_only` (standard true): utgående anrop använder bara IPv4, Loopias IPv6-väg hänger. */
function flow_http_ipv4_only(): bool
{
    if (!function_exists('flow_config')) {
        return true;
    }
    $cfg = flow_config();

    return !array_key_exists('http_ipv4_only', $cfg) || (bool) $cfg['http_ipv4_only'];
}

/** Tidsuppdelning för felrader. Inga rubriker, ingen nyckel, ingen kropp. */
function flow_isolation_curl_timing($ch): string
{
    if (!($ch instanceof CurlHandle) && !is_resource($ch)) {
        return '';
    }
    $ms = static fn (int $const): int => (int) round(((float) curl_getinfo($ch, $const)) * 1000);
    $ip = (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP);
    $port = (int) curl_getinfo($ch, CURLINFO_PRIMARY_PORT);

    return 'dns_ms=' . $ms(CURLINFO_NAMELOOKUP_TIME)
        . ' connect_ms=' . $ms(CURLINFO_CONNECT_TIME)
        . ' tls_ms=' . $ms(CURLINFO_APPCONNECT_TIME)
        . ' ttfb_ms=' . $ms(CURLINFO_STARTTRANSFER_TIME)
        . ' ip=' . ($ip !== '' ? $ip . ':' . $port : '-')
        . ' v6=' . (str_contains($ip, ':') ? 1 : 0);
}

/**
 * file_get_contents lyder default_socket_timeout. Kontextens timeout räcker inte,
 * och jobb.php sätter PHP-taket till budget+15 (klassning: 37 s), förbi Loopias 25 s.
 * Taket är kvarvarande tid till den väggen, minst 1 s, så anropet återvänder och nästa tick tar vid.
 */
function flow_isolation_http_budget($context): int
{
    $asked = 0;
    if (is_resource($context)) {
        $opts = stream_context_get_options($context);
        $asked = max(0, (int) ($opts['http']['timeout'] ?? 0));
    }
    $left = null;
    if (defined('FLOW_PHP_HARD_LIMIT_SEC')) {
        $started = null;
        if (function_exists('flow_tick_request_started')) {
            $started = flow_tick_request_started();
        } else {
            $override = $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] ?? null;
            if (is_float($override) || is_int($override)) {
                $started = (float) $override;
            }
        }
        if ($started !== null) {
            $left = (int) floor($started + (float) FLOW_PHP_HARD_LIMIT_SEC - microtime(true) - 3.0);
            if ($left < 1) {
                $left = 1;
            }
        }
    }
    if ($left !== null && $asked > 0) {
        return min($asked, $left);
    }
    if ($left !== null) {
        return $left;
    }

    return $asked;
}

function flow_isolation_http_get(string $url, bool $useIncludePath, $context, string $channel, ?bool &$sawResponseHeaders = null, ?array &$responseHeaders = null): string|false
{
    unset($GLOBALS['_FLOW_CURL_LAST_TIMING']);
    if (flow_isolation_active()) {
        $label = $channel !== '' ? $channel : flow_isolation_channel_for_url($url);
        flow_isolation_note('transport', $label);
        flow_isolation_note('network', flow_isolation_channel_for_url($url));

        return false;
    }
    if (is_resource($context) && flow_http_ipv4_only()) {
        stream_context_set_option($context, 'socket', 'bindto', '0:0');
    }
    $budget = flow_isolation_http_budget($context);
    $prevSocket = $budget > 0 ? ini_get('default_socket_timeout') : false;
    if ($budget > 0) {
        ini_set('default_socket_timeout', (string) $budget);
        if (is_resource($context)) {
            stream_context_set_option($context, 'http', 'timeout', $budget);
        }
    }
    try {
        if (function_exists('http_get_last_response_headers')) {
            http_clear_last_response_headers();
            $raw = @file_get_contents($url, $useIncludePath, $context);
            $headers = http_get_last_response_headers();
        } else {
            require_once __DIR__ . '/isolation_http_legacy.php';
            [$raw, $headers] = flow_isolation_fgc_legacy($url, $useIncludePath, $context);
        }
    } finally {
        if (is_string($prevSocket)) {
            ini_set('default_socket_timeout', $prevSocket);
        }
    }
    $responseHeaders = is_array($headers) ? $headers : [];
    // Huvuden utan kropp är fortfarande ett svar. Anroparen ser det via flaggan.
    if ($headers !== null) {
        $sawResponseHeaders = true;
    }

    return is_string($raw) ? $raw : false;
}

function flow_isolation_assert_dsn(string $dsn): void
{
    if (!flow_isolation_active()) {
        return;
    }
    $root = flow_isolation_root();
    if ($root === '') {
        throw new RuntimeException('isolation refuses database');
    }
    if (!str_starts_with(strtolower($dsn), 'sqlite:')) {
        throw new RuntimeException('isolation refuses non-sqlite database');
    }
    $path = substr($dsn, 7);
    if ($path === '' || str_contains($path, "\0") || str_contains($path, '..')) {
        throw new RuntimeException('isolation refuses database');
    }
    $dbDir = $root . '/db';
    $realDir = realpath($dbDir);
    $parent = realpath(dirname($path));
    if (!is_string($realDir) || !is_string($parent) || $parent !== $realDir) {
        throw new RuntimeException('isolation refuses database outside the runtime');
    }
    if (is_link($path) || is_link(dirname($path))) {
        throw new RuntimeException('isolation refuses database symlink');
    }
}

function flow_isolation_assert_secret_path(string $path): void
{
    if (!flow_isolation_active()) {
        return;
    }
    $root = flow_isolation_root();
    if ($root === '' || is_link($path)) {
        throw new RuntimeException('isolation refuses secret path');
    }
    $real = realpath($path);
    if (!is_string($real) || !str_starts_with($real, $root . '/secrets/')) {
        throw new RuntimeException('isolation refuses secret path');
    }
}

/**
 * @param array<string, list<array<string, mixed>>> $tables
 * @return array<string, mixed>
 */
function flow_isolation_sanitize_rows(array $tables): array
{
    $secretKeys = ['client_secret', 'password', 'api_key', 'token', 'refresh_token', 'authorization', 'access_token'];
    $out = [];
    foreach ($tables as $table => $rows) {
        if (!is_array($rows)) {
            throw new RuntimeException('isolation sanitize refused');
        }
        $cleanRows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('isolation sanitize refused');
            }
            foreach ($secretKeys as $key) {
                if (array_key_exists($key, $row) && trim((string) $row[$key]) !== '') {
                    throw new RuntimeException('isolation sanitize refused secret');
                }
            }
            $next = $row;
            foreach (['email', 'customer_email', 'owner_email'] as $key) {
                if (isset($next[$key]) && is_string($next[$key]) && $next[$key] !== '') {
                    $id = (string) ($next['id'] ?? $next['contact_id'] ?? 'row');
                    $next[$key] = preg_replace('/[^a-z0-9_-]/i', '', $id) . '@example.test';
                }
            }
            if (isset($next['phone']) && is_string($next['phone']) && $next['phone'] !== '') {
                $next['phone'] = '0700000000';
            }
            if (isset($next['personnummer'])) {
                $next['personnummer'] = '';
            }
            $cleanRows[] = $next;
        }
        $out[(string) $table] = $cleanRows;
    }

    return [
        'tables' => $out,
        'sanitized_live_copy' => false,
        'synthetic_substitute' => true,
        'same_data_comparison' => false,
    ];
}

function flow_isolation_synthetic_schema(PDO $pdo): void
{
    if (!class_exists(ContactRepository::class, false)) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    if (!function_exists('flow_booking_repository')) {
        require_once __DIR__ . '/bookings/repository.php';
    }
    flow_contacts_repo($pdo)->installIsolationSchema();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS reminders (
            id TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            contact_id TEXT NOT NULL DEFAULT \'\'
        )'
    );
    flow_booking_repository($pdo)->ensureIsolationProbeTable();
    if (!function_exists('flow_order_repository')) {
        require_once __DIR__ . '/orders/OrderRepository.php';
    }
    flow_order_repository()->isolationCreatePurchases($pdo);
}

/** @return array{contact:string,reminder:string,booking:string,purchase:string} */
function flow_isolation_synthetic_seed(PDO $pdo): array
{
    if (!function_exists('flow_booking_repository')) {
        require_once __DIR__ . '/bookings/repository.php';
    }
    $contact = 'kt_synthetic_1';
    $reminder = 'rm_synthetic_1';
    $booking = 'bk_synthetic_1';
    $purchase = 'po_synthetic_1';
    if (!class_exists(ContactRepository::class, false)) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    flow_contacts_repo($pdo)->isolationInsertContact($contact, 'nora.synthetic@example.test', '0700000001');
    // Isoleringsmiljön är syntetisk och har bara tenant 1 (rba56bde9ed har talet 1, src/db.php laddas inte).
    ReminderRepository::prepare($pdo, 'rba56bde9ed')->execute([$reminder, $contact]);
    flow_booking_repository($pdo)->isolationInsert($booking, $contact);
    if (!function_exists('flow_order_repository')) {
        require_once __DIR__ . '/orders/OrderRepository.php';
    }
    flow_order_repository()->isolationInsertPurchase($pdo, $purchase, $contact);

    return [
        'contact' => $contact,
        'reminder' => $reminder,
        'booking' => $booking,
        'purchase' => $purchase,
    ];
}

/** @return array<string, mixed> */
function flow_isolation_baseline(PDO $pdo): array
{
    if (!function_exists('flow_booking_repository')) {
        require_once __DIR__ . '/bookings/repository.php';
    }
    $samples = [];
    for ($i = 0; $i < 5; $i++) {
        $started = hrtime(true);
        if (!class_exists(ContactRepository::class, false)) {
            require_once __DIR__ . '/contacts/ContactRepository.php';
        }
        flow_contacts_repo($pdo)->isolationJoinSample();
        flow_order_repository()->isolationBaselineRows($pdo);
        $samples[] = (hrtime(true) - $started) / 1e6;
    }
    sort($samples);
    $median = $samples[2];
    $html = '<article data-contact="kt_synthetic_1"><p>Nora Synthetic</p><p>nora.synthetic@example.test</p></article>';
    $hash = hash('sha256', $html);
    $root = flow_isolation_root();
    if ($root !== '') {
        flow_isolation_write($root . '/baseline/perf.json', (string) json_encode([
            'median_ms' => $median,
            'samples_ms' => $samples,
            'appearance_sha256' => $hash,
            'compared_to_flow_eu' => false,
            'sanitized_live_copy' => false,
        ], JSON_UNESCAPED_UNICODE));
        flow_isolation_write($root . '/baseline/appearance.html', $html);
    }

    return [
        'median_ms' => $median,
        'samples_ms' => $samples,
        'appearance_sha256' => $hash,
        'compared_to_flow_eu' => false,
        'sanitized_live_copy' => false,
    ];
}

/** @param list<string> $argv */
function flow_isolation_cli(array $argv): never
{
    $cmd = $argv[1] ?? '';
    if ($cmd === '--route-check') {
        $block = flow_isolation_route_block();
        if ($block !== null) {
            fwrite(STDERR, 'BLOCKER: ' . $block . PHP_EOL);
            exit(78);
        }
        exit(0);
    }
    if ($cmd !== '--materialize') {
        fwrite(STDERR, "usage: php src/isolation.php --materialize /absolute/path\n");
        exit(2);
    }
    try {
        $real = flow_isolation_materialize((string) ($argv[2] ?? ''));
    } catch (Throwable $e) {
        fwrite(STDERR, 'BLOCKER: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    fwrite(STDOUT, $real . PHP_EOL);
    exit(0);
}

require_once __DIR__ . '/integrations.php';

if ((PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    flow_isolation_cli($argv ?? []);
}
