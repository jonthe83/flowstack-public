<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';

/**
 * Drivern laddas först när den väljs. Graf, Postmark och de andra
 * ligger inte i minnet på sidor som bara visar listan.
 */
function flow_mail_transport(): FlowMailTransport
{
    $injected = $GLOBALS['FLOW_UTSKICK_TRANSPORT'] ?? null;
    if ($injected instanceof FlowMailTransport) {
        return $injected;
    }
    // Kampanjer går alltid via Amazon SES. Andra värden i utskick_transport ignoreras.
    // Bara 'stub' (tester och tools) får ligga kvar; det går inte att välja i UI.
    $name = function_exists('flow_utskick_setting') ? strtolower(trim(flow_utskick_setting('utskick_transport', 'ses'))) : 'ses';

    return flow_mail_transport_make($name === 'stub' ? 'stub' : 'ses');
}

function flow_mail_transport_make(string $name): FlowMailTransport
{
    flow_mail_transport_load($name);

    return match ($name) {
        'postmark' => new FlowPostmarkTransport(),
        'ses' => new FlowSesTransport(),
        'sendora' => new FlowSendoraTransport(),
        'mailjet' => new FlowMailjetTransport(),
        'smtp' => new FlowSmtpTransport(),
        'stub' => new FlowStubTransport(),
        default => new FlowGraphTransport(),
    };
}

function flow_mail_webhook(string $provider): ?FlowMailWebhookNormalizer
{
    $provider = strtolower(trim($provider));
    if ($provider === '' || $provider === 'postmark') {
        flow_mail_transport_load('postmark');

        return new FlowPostmarkWebhook();
    }
    if ($provider === 'ses') {
        flow_mail_transport_load('ses');

        return new FlowSesWebhook();
    }
    if ($provider === 'sendora') {
        flow_mail_transport_load('sendora');

        return new FlowSendoraWebhook();
    }
    if ($provider === 'mailjet') {
        flow_mail_transport_load('mailjet');

        return new FlowMailjetWebhook();
    }

    return null;
}

function flow_mail_transport_load(string $name): void
{
    $file = match ($name) {
        'postmark' => 'postmark.php',
        'ses' => 'ses.php',
        'sendora' => 'sendora.php',
        'mailjet' => 'mailjet.php',
        'smtp' => 'smtp.php',
        'stub' => 'stub.php',
        default => 'graph.php',
    };
    require_once __DIR__ . '/' . $file;
}
