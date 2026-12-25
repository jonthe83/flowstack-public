<?php

declare(strict_types=1);

/**
 * WhatsApp Business Cloud API — webhook-ingång.
 *
 * GET: hub.mode/hub.verify_token/hub.challenge → ekar challenge.
 * POST: inkommande meddelanden och leveransstatus med HMAC-SHA256-signaturkontroll.
 *
 * Bakom feature-flagga module_whatsapp (default av).
 * Tenant-isolerat: phone_number_id pekar ut kund.
 */

if (getenv('FLOW_ISOLATION') === '1' && is_file(__DIR__ . '/src/isolation.php')) {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('webhook');
}

if (is_file(__DIR__ . '/src/deploy_guard.php')) {
    require_once __DIR__ . '/src/deploy_guard.php';
    flow_deploy_guard();
}

// GET: webhook-verifiering (före bootstrap — inget SQL behövs om verify_token ligger i config)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $mode = (string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '');
    $token = (string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
    $challenge = (string) ($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');

    // Bootstrap krävs för att läsa tenant_secrets
    $GLOBALS['FLOW_NO_SESSION'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    if (is_file(__DIR__ . '/src/bootstrap.php')) {
        require __DIR__ . '/src/bootstrap.php';
    }
    if (is_file(__DIR__ . '/src/whatsapp/WhatsappDomain.php') && !function_exists('flow_whatsapp_handle_challenge')) {
        require_once __DIR__ . '/src/whatsapp/WhatsappDomain.php';
    }

    if (function_exists('flow_whatsapp_handle_challenge')) {
        $resp = flow_whatsapp_handle_challenge($mode, $token, $challenge);
    } else {
        $resp = null;
    }

    if ($resp !== null) {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(200);
        echo $resp;
    } else {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"verification_failed"}';
    }
    exit;
}

// POST: inkommande meddelanden / status
$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
if (is_file(__DIR__ . '/src/bootstrap.php')) {
    require __DIR__ . '/src/bootstrap.php';
}
if (is_file(__DIR__ . '/src/whatsapp/WhatsappDomain.php') && !function_exists('flow_whatsapp_verify_signature')) {
    require_once __DIR__ . '/src/whatsapp/WhatsappDomain.php';
}
if (is_file(__DIR__ . '/src/whatsapp/WhatsappTransport.php') && !function_exists('flow_whatsapp_transport_mode')) {
    require_once __DIR__ . '/src/whatsapp/WhatsappTransport.php';
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo '{"ok":false}';
    exit;
}

$raw = $GLOBALS['_FLOW_RAW_BODY'] ?? file_get_contents('php://input');
if (!is_string($raw) || trim($raw) === '') {
    http_response_code(400);
    echo '{"ok":false,"error":"empty_body"}';
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo '{"ok":false,"error":"invalid_json"}';
    exit;
}

// Kunden avgörs av payloadens phone_number_id och signaturen prövas mot just den kundens app_secret
// (inte värdnamnets tenant). Okänt id, tvetydigt id och fel signatur ger samma 401: inget läcker om vilka id som finns.
$sig = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$tenants = function_exists('flow_whatsapp_route_payload')
    ? flow_whatsapp_route_payload($payload, $raw, $sig, flow_whatsapp_tenant_configs())
    : null;
if ($tenants === null) {
    http_response_code(401);
    echo '{"ok":false,"error":"signature_invalid"}';
    exit;
}

$accepted = 0;
$statusUpdates = 0;

foreach ($tenants as $tid) {
    // Egen kund per anslutning: flaggan, inkorgen och tabellerna gäller bara den kunden.
    flow_tenant_enter($tid, static function () use ($payload, $tid, &$accepted, &$statusUpdates): void {
        // Flaggan per kund: av betyder 200 så att Meta inte retry-loopar mot en avaktiverad webhook.
        if (!flow_whatsapp_enabled()) {
            return;
        }
        $mine = static fn (array $row): bool => flow_whatsapp_tenant_for_phone_id((string) $row['tenant_phone_id'], [$tid => flow_whatsapp_config()]) === $tid;
        foreach (flow_whatsapp_parse_messages($payload) as $msg) {
            if (!$mine($msg)) {
                continue; // tillhör en annan kund i samma payload
            }
            try {
                $result = flow_whatsapp_ingest_message($msg);
                if (!empty($result['ok'])) {
                    $accepted++;
                }
                flow_whatsapp_store_inbound(flow_store()->pdo(), $tid, $msg);
            } catch (Throwable) {
                // Svälj — vi svarar 200 för att Meta inte ska försöka igen i onödan
            }
        }
        foreach (flow_whatsapp_parse_statuses($payload) as $st) {
            if (!$mine($st)) {
                continue;
            }
            try {
                flow_whatsapp_update_status(flow_store()->pdo(), $tid, $st['wa_message_id'], $st['status']);
                $statusUpdates++;
            } catch (Throwable) {
            }
        }
    });
}

http_response_code(200);
echo json_encode(['ok' => true, 'accepted' => $accepted, 'status_updates' => $statusUpdates]);
