<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('webhook');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Amazon SNS -> Inkorg: mejl till adresser på app.example.com (SES, Irland). Se docs/ses-inbound.md.
 * Bara POST. Signaturen, TopicArn och bucket kontrolleras i src/ses_inbound.php före varje åtgärd.
 * Svaret är bara {"ok":true|false}: inga detaljer om varför, till vem eller vad.
 */

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
require __DIR__ . '/src/bootstrap.php';
flow_background_reject_cron();
require_once __DIR__ . '/src/ses_inbound.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

// Saknad konfiguration: 503 före allt annat, ingen läsning av kroppen.
if (flow_ses_inbound_config() === []) {
    http_response_code(503);
    echo json_encode(['ok' => false]);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, FLOW_SES_INBOUND_MAX_NOTIFICATION + 1);
$res = flow_ses_inbound_handle(is_string($raw) ? $raw : '');
http_response_code($res['status']);
echo json_encode(['ok' => $res['status'] === 200]);
