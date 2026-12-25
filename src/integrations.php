<?php

declare(strict_types=1);

/**
 * Utbytbart integrationslager. Sidor och domän anropar klienten.
 * real kör den befintliga transporten oförändrat.
 * off är no-op, fail-closed, och loggar avslaget.
 * test sparar anropet i minnet och svarar deterministiskt.
 *
 * Läget väljs i config['integrations'], env FLOW_INTEGRATION_MODE
 * eller FLOW_INTEGRATION_<NAMN>. Under FLOW_ISOLATION och i tester
 * blir real aldrig valt: uttryckligt test eller off gäller, annars off.
 */

interface FlowReplaceableClient
{
    public function name(): string;

    public function exchange(string $op, string $target, callable $real, mixed $refused = false): mixed;
}

interface FlowFortnoxClient extends FlowReplaceableClient
{
}

interface FlowSpirisClient extends FlowReplaceableClient
{
}

interface FlowWixClient extends FlowReplaceableClient
{
}

interface FlowGraphClient extends FlowReplaceableClient
{
}

interface FlowSmsClient extends FlowReplaceableClient
{
}

interface FlowMailClient extends FlowReplaceableClient
{
}

interface FlowLantmaterietClient extends FlowReplaceableClient
{
}

interface FlowEllevioClient extends FlowReplaceableClient
{
}

interface FlowXaiClient extends FlowReplaceableClient
{
}

/** @return list<string> */
function flow_integration_names(): array
{
    return ['fortnox', 'wix', 'graph', 'sms', 'mail', 'lantmateriet', 'ellevio', 'xai', 'spiris', 'google'];
}

function flow_integration_canon(string $name): string
{
    $name = strtolower(trim($name));
    return match ($name) {
        'ses', 'smtp' => 'mail',
        'lantmäteriet', 'lm' => 'lantmateriet',
        default => $name,
    };
}

function flow_integration_normalize_mode(mixed $mode): ?string
{
    if (!is_string($mode)) {
        return null;
    }
    $mode = strtolower(trim($mode));

    return in_array($mode, ['real', 'off', 'test'], true) ? $mode : null;
}

function flow_integration_script_is_test(): bool
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($script !== '' && !str_starts_with($script, '/')) {
        $cwd = str_replace('\\', '/', (string) getcwd());
        if ($cwd !== '') {
            $script = rtrim($cwd, '/') . '/' . $script;
        }
    }

    return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', $script) === 1;
}

function flow_integration_locked(): bool
{
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }

    return flow_integration_script_is_test();
}

function flow_integration_configured_mode(string $name): ?string
{
    $perName = $GLOBALS['_FLOW_INTEGRATION_MODES'] ?? null;
    if (is_array($perName) && array_key_exists($name, $perName)) {
        return flow_integration_normalize_mode($perName[$name]);
    }
    $envName = getenv('FLOW_INTEGRATION_' . strtoupper($name));
    if (is_string($envName) && $envName !== '') {
        return flow_integration_normalize_mode($envName);
    }
    if (empty($GLOBALS['_FLOW_INTEGRATION_CONFIG_BUSY']) && function_exists('flow_config')) {
        $GLOBALS['_FLOW_INTEGRATION_CONFIG_BUSY'] = true;
        try {
            $cfg = flow_config();
        } finally {
            unset($GLOBALS['_FLOW_INTEGRATION_CONFIG_BUSY']);
        }
        $block = is_array($cfg['integrations'] ?? null) ? $cfg['integrations'] : null;
        if (is_array($block)) {
            if (array_key_exists($name, $block)) {
                return flow_integration_normalize_mode($block[$name]);
            }
            if (array_key_exists('mode', $block)) {
                return flow_integration_normalize_mode($block['mode']);
            }
        }
    }
    if (isset($GLOBALS['_FLOW_INTEGRATION_MODE'])) {
        return flow_integration_normalize_mode($GLOBALS['_FLOW_INTEGRATION_MODE']);
    }
    $env = getenv('FLOW_INTEGRATION_MODE');
    if (is_string($env) && $env !== '') {
        return flow_integration_normalize_mode($env);
    }

    return null;
}

function flow_integration_mode(string $name): string
{
    $name = flow_integration_canon($name);
    $set = flow_integration_configured_mode($name);
    if (flow_integration_locked()) {
        return $set === 'test' || $set === 'off' ? $set : 'off';
    }

    return $set ?? 'real';
}

function flow_integration_safe_target(string $target): string
{
    $target = trim($target);
    if ($target === '') {
        return '';
    }
    $parts = parse_url($target);
    if (!is_array($parts) || !isset($parts['host'])) {
        $clean = preg_replace('/[^a-z0-9_.:\/-]/i', '', $target) ?? '';

        return substr($clean, 0, 160);
    }
    $scheme = is_string($parts['scheme'] ?? null) && $parts['scheme'] !== '' ? $parts['scheme'] : 'https';
    $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';

    return $scheme . '://' . strtolower((string) $parts['host']) . $path;
}

function flow_integration_note_real(string $name): void
{
    $hits = $GLOBALS['_FLOW_INTEGRATION_REAL_HITS'] ?? [];
    if (!is_array($hits)) {
        $hits = [];
    }
    $hits[$name] = (int) ($hits[$name] ?? 0) + 1;
    $GLOBALS['_FLOW_INTEGRATION_REAL_HITS'] = $hits;
}

/** @return array<string, int> */
function flow_integration_real_hits(): array
{
    $hits = $GLOBALS['_FLOW_INTEGRATION_REAL_HITS'] ?? [];

    return is_array($hits) ? $hits : [];
}

function flow_integration_refuse(string $name, string $op, string $target): void
{
    $row = [
        'integration' => $name,
        'op' => $op,
        'target' => flow_integration_safe_target($target),
    ];
    $rows = $GLOBALS['_FLOW_INTEGRATION_REFUSALS'] ?? [];
    if (!is_array($rows)) {
        $rows = [];
    }
    $rows[] = $row;
    if (count($rows) > 80) {
        $rows = array_slice($rows, -80);
    }
    $GLOBALS['_FLOW_INTEGRATION_REFUSALS'] = $rows;
    if (!flow_integration_script_is_test()) {
        error_log('flow integration refused ' . $name . ' ' . $op);
    }
}

/** @return list<array{integration:string,op:string,target:string}> */
function flow_integration_refusals(): array
{
    $rows = $GLOBALS['_FLOW_INTEGRATION_REFUSALS'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'integration' => (string) ($row['integration'] ?? ''),
            'op' => (string) ($row['op'] ?? ''),
            'target' => (string) ($row['target'] ?? ''),
        ];
    }

    return $out;
}

function flow_integration_record(string $name, string $op, string $target): void
{
    $rows = $GLOBALS['_FLOW_INTEGRATION_CALLS'] ?? [];
    if (!is_array($rows)) {
        $rows = [];
    }
    $rows[] = [
        'integration' => $name,
        'op' => $op,
        'target' => flow_integration_safe_target($target),
    ];
    if (count($rows) > 200) {
        $rows = array_slice($rows, -200);
    }
    $GLOBALS['_FLOW_INTEGRATION_CALLS'] = $rows;
}

/** @return list<array{integration:string,op:string,target:string}> */
function flow_integration_calls(): array
{
    $rows = $GLOBALS['_FLOW_INTEGRATION_CALLS'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'integration' => (string) ($row['integration'] ?? ''),
            'op' => (string) ($row['op'] ?? ''),
            'target' => (string) ($row['target'] ?? ''),
        ];
    }

    return $out;
}

function flow_integration_fake(string $name, string $op, string $target): mixed
{
    if ($name === 'graph' && str_contains($target, '/oauth2/')) {
        return [
            'init' => true,
            'raw' => '{"access_token":"graph-test-token","expires_in":3600}',
            'code' => 200,
            'errno' => 0,
            'error' => '',
            'ms' => 1,
            'test' => true,
        ];
    }

    return match ($name . ':' . $op) {
        'fortnox:oauth' => [
            'raw' => '{"access_token":"test-access","refresh_token":"test-refresh","expires_in":3600}',
            'code' => 200,
            'errno' => 0,
            'error' => '',
            'test' => true,
        ],
        'fortnox:api' => ['raw' => '{}', 'code' => 200, 'error' => '', 'test' => true],
        'spiris:oauth' => [
            'raw' => '{"access_token":"test-access","refresh_token":"test-refresh","expires_in":3600}',
            'code' => 200,
            'errno' => 0,
            'error' => '',
            'test' => true,
        ],
        'spiris:api' => ['raw' => '{}', 'code' => 200, 'error' => '', 'test' => true],
        'google:http' => false, // testläge: inget svar, flow_google_http ger code 0
        'wix:request' => ['raw' => '{"orders":[]}', 'code' => 200, 'test' => true],
        'graph:http' => [
            'init' => true,
            'raw' => '{"value":[]}',
            'code' => 200,
            'errno' => 0,
            'error' => '',
            'ms' => 1,
            'test' => true,
        ],
        'sms:deliver' => ['raw' => 'OK', 'code' => 200, 'error' => '', 'test' => true],
        'mail:deliver' => ['ok' => true, 'id' => 'mail-test-1', 'path' => 'test', 'error' => null, 'test' => true],
        'lantmateriet:kalkyl' => '{"error":"not_found"}',
        'ellevio:notify' => true,
        'xai:complete' => [
            'status' => 200,
            'body' => '{"choices":[{"message":{"content":"{}"}}]}',
            'errno' => 0,
            'error' => '',
            'curl' => true,
            'test' => true,
        ],
        'xai:responses' => '{"output_text":"{\"postal\":\"17700\",\"city\":\"Hq\",\"confidence\":0.9}"}',
        default => ['ok' => true, 'test' => true],
    };
}

function flow_integration_reset(): void
{
    $GLOBALS['_FLOW_INTEGRATION_CALLS'] = [];
    $GLOBALS['_FLOW_INTEGRATION_REFUSALS'] = [];
    $GLOBALS['_FLOW_INTEGRATION_REAL_HITS'] = [];
}

final class FlowIntegrationReal implements FlowFortnoxClient, FlowWixClient, FlowGraphClient, FlowSmsClient, FlowMailClient, FlowLantmaterietClient, FlowEllevioClient, FlowXaiClient, FlowSpirisClient
{
    public function __construct(private string $integration)
    {
    }

    public function name(): string
    {
        return $this->integration;
    }

    public function exchange(string $op, string $target, callable $real, mixed $refused = false): mixed
    {
        if (flow_integration_mode($this->integration) !== 'real') {
            flow_integration_refuse($this->integration, $op, $target);

            return $refused;
        }
        flow_integration_note_real($this->integration);

        return $real();
    }
}

final class FlowIntegrationOff implements FlowFortnoxClient, FlowWixClient, FlowGraphClient, FlowSmsClient, FlowMailClient, FlowLantmaterietClient, FlowEllevioClient, FlowXaiClient, FlowSpirisClient
{
    public function __construct(private string $integration)
    {
    }

    public function name(): string
    {
        return $this->integration;
    }

    public function exchange(string $op, string $target, callable $real, mixed $refused = false): mixed
    {
        unset($real);
        flow_integration_refuse($this->integration, $op, $target);

        return $refused;
    }
}

final class FlowIntegrationTest implements FlowFortnoxClient, FlowWixClient, FlowGraphClient, FlowSmsClient, FlowMailClient, FlowLantmaterietClient, FlowEllevioClient, FlowXaiClient, FlowSpirisClient
{
    public function __construct(private string $integration)
    {
    }

    public function name(): string
    {
        return $this->integration;
    }

    public function exchange(string $op, string $target, callable $real, mixed $refused = false): mixed
    {
        unset($real, $refused);
        flow_integration_record($this->integration, $op, $target);

        return flow_integration_fake($this->integration, $op, flow_integration_safe_target($target));
    }
}

function flow_integration(string $name): FlowReplaceableClient
{
    $name = flow_integration_canon($name);
    if (!in_array($name, flow_integration_names(), true)) {
        throw new InvalidArgumentException('Okänd integration.');
    }
    $mode = flow_integration_mode($name);
    if ($mode === 'real') {
        return new FlowIntegrationReal($name);
    }
    if ($mode === 'test') {
        return new FlowIntegrationTest($name);
    }

    return new FlowIntegrationOff($name);
}

const FLOW_EXT_OPS_MAX = 8;

/**
 * Utgående anrop per integration (väggtid ms, antal). Bara siffror och sanerat namn.
 * Op (typ av anrop, t.ex. 'free' eller 'delta') räknas per integration, högst FLOW_EXT_OPS_MAX olika.
 * Tom op tar hinten $GLOBALS['_FLOW_EXT_OP_HINT'] om den är satt (graph sätter sin op till 'http', som ignoreras).
 */
function flow_ext_add(string $name, float $ms, string $op = ''): void
{
    $n = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($name)) ?? '', 0, 16);
    if ($n === '') {
        return;
    }
    $hint = $GLOBALS['_FLOW_EXT_OP_HINT'] ?? '';
    unset($GLOBALS['_FLOW_EXT_OP_HINT']);
    if ($op === 'http') {
        $op = '';
    }
    if ($op === '' && is_string($hint) && $hint !== '') {
        $op = $hint;
    }
    $op = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($op)) ?? '', 0, 12);
    $GLOBALS['_FLOW_EXT_MS'][$n] = (int) ($GLOBALS['_FLOW_EXT_MS'][$n] ?? 0) + (int) round($ms);
    $GLOBALS['_FLOW_EXT_N'][$n] = (int) ($GLOBALS['_FLOW_EXT_N'][$n] ?? 0) + 1;
    if ($op !== '') {
        $seen = (array) ($GLOBALS['_FLOW_EXT_OPS'][$n] ?? []);
        if (isset($seen[$op]) || count($seen) < FLOW_EXT_OPS_MAX) {
            $GLOBALS['_FLOW_EXT_OPS'][$n][$op] = (int) ($seen[$op] ?? 0) + 1;
        }
    }
}

/** ' xai=<ms>,n=<n>(<op>:<n>,…) ext=<namn>:<ms>/<n>,…' (xai ur samma räknare, aldrig dubbelräknat). Tom utan anrop. */
function flow_ext_note(): string
{
    $ms = (array) ($GLOBALS['_FLOW_EXT_MS'] ?? []);
    if ($ms === []) {
        return '';
    }
    $out = '';
    if (isset($ms['xai'])) {
        $out = ' xai=' . (int) $ms['xai'] . ',n=' . (int) ($GLOBALS['_FLOW_EXT_N']['xai'] ?? 0);
        // Vilken sorts xAI-anrop: complete = klassning/svar, responses = Grok-adress. Skiljer n=2 i en klassningsrad.
        $xaiOps = (array) ($GLOBALS['_FLOW_EXT_OPS']['xai'] ?? []);
        if ($xaiOps !== []) {
            arsort($xaiOps);
            $bits = [];
            foreach (array_slice($xaiOps, 0, 3, true) as $op => $c) {
                $bits[] = $op . ':' . (int) $c;
            }
            $out .= '(' . implode(',', $bits) . ')';
        }
        unset($ms['xai']);
    }
    arsort($ms);
    $parts = [];
    foreach (array_slice($ms, 0, 3, true) as $k => $v) {
        $part = $k . ':' . (int) $v . '/' . (int) ($GLOBALS['_FLOW_EXT_N'][$k] ?? 0);
        $ops = (array) ($GLOBALS['_FLOW_EXT_OPS'][$k] ?? []);
        if ($ops !== []) {
            arsort($ops);
            $bits = [];
            foreach (array_slice($ops, 0, 3, true) as $op => $c) {
                $bits[] = $op . ':' . (int) $c;
            }
            $part .= '(' . implode(',', $bits) . ')';
        }
        $parts[] = $part;
    }

    return $out . ($parts !== [] ? ' ext=' . implode(',', $parts) : '');
}

function flow_integration_run(string $name, string $op, string $target, callable $real, mixed $refused): mixed
{
    $t0 = microtime(true);
    try {
        return flow_integration($name)->exchange($op, flow_integration_safe_target($target), $real, $refused);
    } finally {
        flow_ext_add($name, (microtime(true) - $t0) * 1000, $op);
    }
}

/**
 * SES/SMTP finns inte i den här kärnan. Systemmejl går via Graph.
 * Anropet skickar inget i real: det svarar att transporten saknas.
 *
 * @param array<string, mixed> $message
 * @return array<string, mixed>
 */
function flow_mail_ses_deliver(array $message): array
{
    unset($message);
    $result = flow_integration_run('mail', 'deliver', 'ses', static function (): array {
        return ['ok' => false, 'error' => 'Ingen SES-transport är kopplad.', 'id' => '', 'path' => ''];
    }, ['ok' => false, 'error' => 'avslaget', 'id' => '', 'path' => '', 'refused' => true]);

    return is_array($result) ? $result : ['ok' => false, 'error' => 'avslaget', 'id' => '', 'path' => ''];
}
