<?php
declare(strict_types=1);
if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('schedule');
}

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
require __DIR__ . '/src/bootstrap.php';
date_default_timezone_set((string) (flow_config()['timezone'] ?? '') ?: FLOW_TZ);
flow_background_reject_cron();
header('Content-Type: application/json; charset=utf-8');
flow_reject_get_webhook_token();
try {
    $store = flow_store();
    if (!flow_sms_tick_token_ok()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Fel token.']);
        exit;
    }
    echo json_encode(flow_sms_tick($store), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Något gick fel.'], JSON_INVALID_UTF8_SUBSTITUTE);
}
