<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utbytbar transport för offertutskick.
 * live anropar samma flow_auto_send_quote som tidigare, efter send_guard_check.
 * off och test skickar inget.
 * Testskript, demo och FLOW_ISOLATION är av före varje override.
 * auto_prepend låser när sökvägen innehåller katalogen tests, även om filen
 * inte själv är tests/*_test.php. FLOW_TEST låser inte.
 * send_guard.php rörs inte.
 */

interface FlowQuoteTransport
{
    public function mode(): string;

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function send(array $input): array;
}

final class FlowQuoteTransportOff implements FlowQuoteTransport
{
    public function mode(): string
    {
        return 'off';
    }

    public function send(array $input): array
    {
        unset($input);

        return flow_quote_transport_halted();
    }
}

final class FlowQuoteTransportTest implements FlowQuoteTransport
{
    public function mode(): string
    {
        return 'test';
    }

    public function send(array $input): array
    {
        $log = $GLOBALS['_FLOW_QUOTE_TRANSPORT_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = $input;
        $GLOBALS['_FLOW_QUOTE_TRANSPORT_LOG'] = $log;

        return flow_quote_transport_halted();
    }
}

final class FlowQuoteTransportLive implements FlowQuoteTransport
{
    public function mode(): string
    {
        return 'real';
    }

    public function send(array $input): array
    {
        if (flow_quote_transport_locked()) {
            return flow_quote_transport_halted();
        }
        $target = trim((string) ($input['thread_id'] ?? ''));
        if (function_exists('send_guard_check')) {
            $decision = send_guard_check(
                'email',
                $target,
                'offert',
                'auto',
                'auto',
                'system',
                '',
                [
                    'body' => '',
                    'handler' => 'quote',
                    'job' => ['input' => $input],
                ]
            );
            if (empty($decision['send'])) {
                $queued = !empty($decision['queued']);

                return [
                    'ok' => $queued,
                    'sent' => 0,
                    'queued' => $queued ? 1 : 0,
                    'action' => $queued ? 'waiting' : 'skip',
                    'why' => (string) ($decision['reason'] ?? 'guard'),
                    'would_send' => false,
                    'skipped' => !$queued,
                ];
            }
        }
        if (!function_exists('flow_auto_send_quote')) {
            return ['ok' => false, 'sent' => 0, 'error' => 'not_found'];
        }

        return flow_auto_send_quote($input);
    }
}

function flow_quote_transport_prepend_is_test(): bool
{
    $prepend = ini_get('auto_prepend_file');
    if (!is_string($prepend) || trim($prepend) === '') {
        return false;
    }
    $prepend = str_replace('\\', '/', $prepend);

    return preg_match('#(?:^|/)tests(?:/|$)#', $prepend) === 1;
}

function flow_quote_transport_locked(): bool
{
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (flow_quote_transport_script_is_test() || flow_quote_transport_prepend_is_test()) {
        return true;
    }

    return false;
}

/** Sant när startskriptet är ett test under tests/. */
function flow_quote_transport_script_is_test(): bool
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

function flow_quote_transport_mode(): string
{
    if (flow_quote_transport_locked()) {
        return 'off';
    }
    $forced = $GLOBALS['_FLOW_QUOTE_TRANSPORT'] ?? null;
    if (is_string($forced)) {
        $forced = strtolower(trim($forced));
        if (in_array($forced, ['real', 'off', 'test'], true)) {
            return $forced;
        }
    }
    $env = getenv('FLOW_QUOTE_TRANSPORT');
    if (is_string($env) && $env !== '') {
        $env = strtolower(trim($env));
        if (in_array($env, ['real', 'off', 'test'], true)) {
            return $env;
        }
    }
    if (function_exists('flow_config')) {
        try {
            $cfg = flow_config();
        } catch (Throwable) {
            $cfg = [];
        }
        $block = is_array($cfg['quotes'] ?? null) ? $cfg['quotes'] : [];
        $provider = strtolower(trim((string) ($block['integrations'] ?? 'live')));
        if ($provider === 'off' || $provider === 'test') {
            return $provider;
        }
    }

    return 'real';
}

function flow_quote_transport(): FlowQuoteTransport
{
    if (flow_quote_transport_locked()) {
        return new FlowQuoteTransportOff();
    }
    $mode = flow_quote_transport_mode();
    $set = $GLOBALS['_FLOW_QUOTE_TRANSPORT_PORT'] ?? null;
    if ($set instanceof FlowQuoteTransport && !($set->mode() === 'real' && ($mode === 'off' || $mode === 'test'))) {
        return $set;
    }
    if ($mode === 'test') {
        return new FlowQuoteTransportTest();
    }
    if ($mode === 'off') {
        return new FlowQuoteTransportOff();
    }

    return new FlowQuoteTransportLive();
}

function flow_quote_transport_halt(): bool
{
    return flow_quote_transport_locked() || flow_quote_transport_mode() !== 'real';
}

/** @return array<string, mixed> */
function flow_quote_transport_halted(): array
{
    return [
        'ok' => false,
        'sent' => 0,
        'action' => 'skip',
        'why' => 'offertutskick är av',
        'skipped' => true,
        'would_send' => false,
    ];
}
