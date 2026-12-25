<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('webhook');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Microsoft Graph → Inkorg. Validering: ?validationToken= ekas som text/plain.
 * Notiser: clientState måste stämma; meddelandet hämtas från Graph på servern.
 */

if (isset($_GET['validationToken'])) {
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(200);
    echo substr((string) $_GET['validationToken'], 0, 2048);
    exit;
}

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
require __DIR__ . '/src/bootstrap.php';
flow_background_reject_cron();

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

$raw = file_get_contents('php://input');
$unreadable = !is_string($raw) || trim($raw) === '';
$payload = null;
if (!$unreadable) {
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        $unreadable = true;
    }
}
if ($unreadable) {
    $res = [
        'ok' => false,
        'unreadable' => true,
        'accepted' => 0,
        'rejected' => 0,
        'auth_failed' => 0,
        'jobs' => [],
        'reset' => [],
        'renew' => [],
        'removed' => [],
    ];
    try {
        flow_graph_hook_remember($res);
    } catch (Throwable) {
    }
    $status = flow_graph_hook_http_status($res);
} else {
    // Delad värd (app.example.com): clientState avgör kund. Kön före 202, annars 503 så Graph försöker igen.
    $done = flow_graph_notifications_dispatch($payload);
    $status = (int) $done['status'];
    if ($status === 503 && function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'Graph-hook kö: notisen kunde inte köas');
    }
}
if ($status === 503) {
    http_response_code(503);
    echo json_encode(['ok' => false]);
    exit;
}
// Svaret först: Graph får 202 innan intaget körs. Längd, stängning och spolning bara utan gzip/zlib-komprimering
// (annars blir Content-Length fel och ob_end_flush kan hänga, se flow_response_release_enabled i src/bootstrap.php).
$body = json_encode(['ok' => $status === 202]);
$zlibOn = !in_array(strtolower(trim((string) ini_get('zlib.output_compression'))), ['', '0', 'off', 'false', 'no'], true);
$release = function_exists('flow_client_accepts_gzip') && !flow_client_accepts_gzip() && !$zlibOn;
if ($release) {
    header('Content-Length: ' . strlen($body));
}
http_response_code($status);
echo $body;
if ($release) {
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
}
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
if (!$release && $status === 202 && isset($done) && is_array($done) && !empty($done['res']['jobs']) && function_exists('fastcgi_finish_request')) {
    flow_graph_hook_direct_note($zlibOn ? 'zlib' : ((function_exists('flow_client_accepts_gzip') && flow_client_accepts_gzip()) ? 'gzip' : 'nej'));
}
// Direktintaget bara när svaret är frigivet. Övriga lämnas till ticken (reserven).
if ($release && $status === 202 && isset($done) && is_array($done) && function_exists('fastcgi_finish_request')) {
    try {
        flow_graph_hook_ingest_now($done);
    } catch (Throwable) {
    }
}
