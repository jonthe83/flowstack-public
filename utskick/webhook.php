<?php

declare(strict_types=1);

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_UTSKICK_PUBLIC'] = true;
$GLOBALS['_FLOW_WEBHOOK_TENANT'] = true; // tenant från värdnamnet (src/tenant.php), aldrig från anropet
require dirname(__DIR__) . '/src/bootstrap.php';
flow_background_reject_cron();

$headers = [];
if (function_exists('getallheaders')) {
    foreach (getallheaders() ?: [] as $name => $value) {
        $headers[(string) $name] = (string) $value;
    }
}
foreach ($_SERVER as $name => $value) {
    if (!is_string($name) || !str_starts_with($name, 'HTTP_') || !is_string($value)) {
        continue;
    }
    $headers[str_replace('_', '-', substr($name, 5))] = $value;
}
flow_utskick_public_emit(flow_utskick_public_webhook([
    'headers' => $headers,
    'body' => (string) file_get_contents('php://input'),
    'provider' => (string) ($_GET['provider'] ?? ''),
]));
