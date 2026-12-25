<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Graph och mejl/SES.
 * Standard är av eller test. live används bara när läget säger det.
 * Test och av skriver aldrig till ett riktigt transport.
 */

interface InboxMailTransport
{
    public function mode(): string;

    /** @param array<string, mixed> $message @return array<string, mixed> */
    public function deliver(array $message): array;
}

interface InboxGraphGateway
{
    public function mode(): string;

    /** @param array<string, mixed>|null $body @return array<string, mixed>|null */
    public function rejectWrite(string $method, string $path, ?array $body): ?array;
}

final class OffMailTransport implements InboxMailTransport
{
    public function mode(): string
    {
        return 'off';
    }

    public function deliver(array $message): array
    {
        flow_inbox_transport_remember('off', $message);

        return [
            'ok' => false,
            'error' => 'Microsoft 365 är inte kopplat.',
            'transport' => 'off',
            'via' => 'off',
            'sent' => 0,
        ];
    }
}

final class TestMailTransport implements InboxMailTransport
{
    public function mode(): string
    {
        return 'test';
    }

    public function deliver(array $message): array
    {
        flow_inbox_transport_remember('test', $message);

        return [
            'ok' => true,
            'via' => 'test',
            'transport' => 'test',
            'sent' => 0,
            'from' => (string) ($message['from'] ?? ''),
        ];
    }
}

final class LiveMailTransport implements InboxMailTransport
{
    public function mode(): string
    {
        return 'live';
    }

    public function deliver(array $message): array
    {
        unset($message);

        return ['ok' => false, 'transport' => 'live', 'passthrough' => true];
    }
}

final class OffGraphGateway implements InboxGraphGateway
{
    public function mode(): string
    {
        return 'off';
    }

    public function rejectWrite(string $method, string $path, ?array $body): ?array
    {
        unset($body);
        flow_inbox_transport_remember('off', ['channel' => 'graph', 'method' => $method, 'path' => $path]);

        return ['code' => 0, 'blocked' => true, 'transport' => 'off', 'body' => []];
    }
}

final class TestGraphGateway implements InboxGraphGateway
{
    public function mode(): string
    {
        return 'test';
    }

    public function rejectWrite(string $method, string $path, ?array $body): ?array
    {
        unset($body);
        flow_inbox_transport_remember('test', ['channel' => 'graph', 'method' => $method, 'path' => $path]);

        return ['code' => 0, 'blocked' => true, 'transport' => 'test', 'body' => []];
    }
}

function flow_inbox_transport_mode(): string
{
    if (!empty($GLOBALS['_FLOW_INBOX_INGEST_ONLY'])) {
        return 'off';
    }
    $global = $GLOBALS['FLOW_INBOX_TRANSPORT'] ?? null;
    if (is_string($global) && in_array($global, ['off', 'test', 'live'], true)) {
        return $global;
    }
    $env = getenv('FLOW_INBOX_TRANSPORT');
    if (is_string($env) && in_array($env, ['off', 'test', 'live'], true)) {
        return $env;
    }

    return 'live';
}

function flow_inbox_mail_transport(): InboxMailTransport
{
    return match (flow_inbox_transport_mode()) {
        'test' => new TestMailTransport(),
        'off' => new OffMailTransport(),
        default => new LiveMailTransport(),
    };
}

function flow_inbox_graph_gateway(): InboxGraphGateway
{
    return match (flow_inbox_transport_mode()) {
        'test' => new TestGraphGateway(),
        'off' => new OffGraphGateway(),
        default => new OffGraphGateway(),
    };
}

/**
 * @param array<string, mixed> $message
 * @return array<string, mixed>|null null = live, anroparen fortsätter
 */
function flow_inbox_mail_take(array $message): ?array
{
    $mode = flow_inbox_transport_mode();
    if ($mode === 'live') {
        return null;
    }
    $message['mode'] = $mode;

    return flow_inbox_mail_transport()->deliver($message);
}

/**
 * @param array<string, mixed>|null $body
 * @return array<string, mixed>|null
 */
function flow_inbox_transport_reject_write(string $method, string $path, ?array $body = null): ?array
{
    $verb = strtoupper($method);
    if ($verb === 'GET' || $verb === 'HEAD') {
        return null;
    }
    if (flow_inbox_transport_mode() === 'live') {
        return null;
    }

    return flow_inbox_graph_gateway()->rejectWrite($method, $path, $body);
}

/** @param array<string, mixed> $message */
function flow_inbox_transport_remember(string $mode, array $message): void
{
    $log = $GLOBALS['_FLOW_INBOX_TRANSPORT_LOG'] ?? [];
    if (!is_array($log)) {
        $log = [];
    }
    $log[] = ['mode' => $mode, 'message' => $message];
    $GLOBALS['_FLOW_INBOX_TRANSPORT_LOG'] = $log;
}

/** @return list<array<string, mixed>> */
function flow_inbox_transport_log(): array
{
    $log = $GLOBALS['_FLOW_INBOX_TRANSPORT_LOG'] ?? [];

    return is_array($log) ? $log : [];
}
