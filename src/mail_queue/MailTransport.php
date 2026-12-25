<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utskick från mejlkön.
 * live anropar flow_send_guard_replay, samma väg som tidigare.
 * off och test skickar inget.
 * Satt FLOW_ISOLATION låser även när värdet inte är 1.
 * Under lås får bara av- och testklassen användas. mode() räcker inte.
 * Live vägrar själv när låset är på, så new FlowMailQueueTransportLive()
 * inte anropar replay.
 * Den befintliga kroken _FLOW_MAIL_QUEUE_SEND ligger kvar i domänen och vinner,
 * så tester som redan sätter den får samma svar och inget riktigt utskick.
 */

interface FlowMailQueueTransport
{
    public function mode(): string;

    /** @param array<string, mixed> $job @return array<string, mixed> */
    public function deliver(array $job): array;
}

final class FlowMailQueueTransportOff implements FlowMailQueueTransport
{
    public function mode(): string
    {
        return 'off';
    }

    public function deliver(array $job): array
    {
        unset($job);

        return ['ok' => false, 'error' => 'Mejlkön är av.', 'skipped' => true, 'reason' => 'off'];
    }
}

final class FlowMailQueueTransportTest implements FlowMailQueueTransport
{
    public function mode(): string
    {
        return 'test';
    }

    public function deliver(array $job): array
    {
        $log = $GLOBALS['_FLOW_MAIL_QUEUE_TRANSPORT_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = $job;
        $GLOBALS['_FLOW_MAIL_QUEUE_TRANSPORT_LOG'] = $log;
        $scripted = $GLOBALS['_FLOW_MAIL_QUEUE_TRANSPORT_RESULT'] ?? null;
        if (is_array($scripted)) {
            return $scripted;
        }

        return ['ok' => true, 'test' => true, 'sent' => 0];
    }
}

final class FlowMailQueueTransportLive implements FlowMailQueueTransport
{
    public function mode(): string
    {
        return 'real';
    }

    public function deliver(array $job): array
    {
        if (flow_mail_queue_transport_locked()) {
            return (new FlowMailQueueTransportOff())->deliver($job);
        }
        if (!function_exists('flow_send_guard_replay')) {
            return ['ok' => false, 'error' => 'replay saknas'];
        }

        return flow_send_guard_replay($job);
    }
}

function flow_mail_queue_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

function flow_mail_queue_transport_locked(): bool
{
    if (flow_mail_queue_env_present('FLOW_ISOLATION')) {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return true;
    }
    if (function_exists('flow_integration_script_is_test') && flow_integration_script_is_test()) {
        return true;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

    return $script !== '' && preg_match('#(?:^|/)tests/[^/]+_test\.php$#', $script) === 1;
}

function flow_mail_queue_transport_is_safe(FlowMailQueueTransport $port): bool
{
    $class = $port::class;

    return $class === FlowMailQueueTransportOff::class || $class === FlowMailQueueTransportTest::class;
}

function flow_mail_queue_transport_port(): FlowMailQueueTransport
{
    $injected = $GLOBALS['_FLOW_MAIL_QUEUE_TRANSPORT'] ?? null;
    if ($injected instanceof FlowMailQueueTransport) {
        if (flow_mail_queue_transport_locked() && !flow_mail_queue_transport_is_safe($injected)) {
            return new FlowMailQueueTransportOff();
        }

        return $injected;
    }
    if (flow_mail_queue_transport_locked()) {
        return new FlowMailQueueTransportOff();
    }

    return new FlowMailQueueTransportLive();
}
