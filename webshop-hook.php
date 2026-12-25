<?php

declare(strict_types=1);

if (isset($_GET['k']) && is_string($_GET['k'])) {
    $GLOBALS['_FLOW_WEBSHOP_QUERY_KEY'] = trim($_GET['k']);
} else {
    $GLOBALS['_FLOW_WEBSHOP_QUERY_KEY'] = '';
}
$GLOBALS['_FLOW_WEBSHOP_QUERY_KEY_READY'] = true;
unset($_GET['k']);
if (isset($_REQUEST['k'])) {
    unset($_REQUEST['k']);
}
$flowWebshopUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
if ($flowWebshopUri !== '') {
    $flowWebshopParts = parse_url($flowWebshopUri);
    $flowWebshopPath = is_array($flowWebshopParts) ? (string) ($flowWebshopParts['path'] ?? '') : '';
    $flowWebshopQuery = is_array($flowWebshopParts) ? (string) ($flowWebshopParts['query'] ?? '') : '';
    parse_str($flowWebshopQuery, $flowWebshopQ);
    if (is_array($flowWebshopQ)) {
        unset($flowWebshopQ['k']);
        $flowWebshopQs = http_build_query($flowWebshopQ);
        $flowWebshopPath = $flowWebshopPath !== '' ? $flowWebshopPath : (string) (strtok($flowWebshopUri, '?') ?: $flowWebshopUri);
        $_SERVER['REQUEST_URI'] = $flowWebshopQs === '' ? $flowWebshopPath : $flowWebshopPath . '?' . $flowWebshopQs;
    }
}
$flowWebshopRawQs = (string) ($_SERVER['QUERY_STRING'] ?? '');
if ($flowWebshopRawQs !== '') {
    parse_str($flowWebshopRawQs, $flowWebshopQ);
    if (is_array($flowWebshopQ)) {
        unset($flowWebshopQ['k']);
        $_SERVER['QUERY_STRING'] = http_build_query($flowWebshopQ);
    }
}
unset($flowWebshopUri, $flowWebshopParts, $flowWebshopPath, $flowWebshopQuery, $flowWebshopQ, $flowWebshopQs, $flowWebshopRawQs);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('webhook');
}

require_once __DIR__ . '/src/deploy_guard.php';
flow_deploy_guard();

/**
 * Wix «order lagd» och «order betald» → flowstack.example.test. Egen låg-privilegierad nyckel
 * som bara kan trigga hämtning av en order från Wix API. Orderinnehåll i anropet används aldrig.
 * URL: https://flowstack.example.test/webshop-hook.php?site=hq&k=<nyckel>
 *      https://flowstack.example.test/webshop-hook.php?site=branch&k=<nyckel>
 * Samma nyckel godtas också som X-Webshop-Key, Authorization: Bearer eller body.key.
 * ?k= läses och tas bort ur query innan något loggas. Värdet skrivs inte i svaret.
 */

$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
$GLOBALS['_FLOW_WEBHOOK_TENANT'] = true; // tenant från värdnamnet eller kundens token (src/tenant.php); ?site= är sajt inom kunden
require __DIR__ . '/src/bootstrap.php';
flow_background_reject_cron();

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

$raw = file_get_contents('php://input') ?: '';
$input = json_decode($raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

if (function_exists('flow_tenant_mode') && flow_tenant_mode()) {
    // Brytaren på: tenant väljs innan nyckeln prövas, så flows nyckel inte gäller för en annan kund.
    try {
        flow_boot();
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['ok' => false]);
        exit;
    }
}

if (!flow_ext_http_hook_allowed('webshop-hook.php')) {
    flow_ext_not_found();
}

// Handlern (nyckel, ids, ingest) är kundkod: kunder/flow/webshop_hook.php via kroken http_hooks. Tenant utan den fick 404 ovan.
$flowHttpHooks = flow_ext('http_hooks');
$flowHttpRun = is_array($flowHttpHooks) ? ($flowHttpHooks['webshop-hook.php'] ?? null) : null;
if (!is_callable($flowHttpRun)) {
    flow_ext_not_found();
}
$flowHttpRun($input);
